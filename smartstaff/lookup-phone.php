<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/goat-db.php');

	header('Content-Type: application/json');

	/*
	/* ADMIN + OPERATIONS endpoint — who does this phone number belong to?
	/* (DESIGN-phone-lookup-v0_1.md §4.1, BRIEF-phone-lookup.md Step 2,
	/* addendum 1 §E/§F.) Searches people (crew, contacts, office staff) and
	/* customers. Applicants live in Supabase; app.py searches those itself.
	/*
	/* GET ?n=<a phone number, any format>
	/*
	/* MATCHING RULE (D4, §E) — written ONCE here, in lp_norm_sql(), and
	/* mirrored for the "which field matched" check by lp_norm_php():
	/*   - strip space + - ( ) .
	/*   - exactly 8 digits left  -> a Melbourne landline saved without its
	/*                               area code: '3' in front (9376 9500 ->
	/*                               393769500, as typed 03 9376 9500)
	/*   - otherwise              -> the last 9 characters
	/* The TYPED number is different: digits only, at least 9, last 9. The
	/* 8-digit rule never applies to input (open-by-#ID owns 1-8 digits).
	/*
	/* Fields (D2 + §F): users.mobile, users.phone, users.phone_work and
	/* customers.phone. NOT emergency_phone (D2), NOT fax (§F).
	/*
	/* Response:
	/*   {"n":"393769500","matches":[
	/*     {"kind":"crew","id":5177,"firstname":"Emil","lastname":"Camilleri",
	/*      "name":"Camilleri, Emil","ein":3315,"usergroupID":3,
	/*      "field":"mobile","active":true},
	/*     {"kind":"contact",...,"customers":[{"id":1618,"name":"..."}]},
	/*     {"kind":"staff",...},
	/*     {"kind":"customer","id":1618,"name":"...","field":"phone","active":true}]}
	/*   "field" is the first matching column; "fields" lists every one.
	/*
	/* kind: usergroupID 3 -> crew (list-crew-bulk.php), 4 -> contact
	/* (list-contacts.php, customers via customer_map, default first),
	/* anything else -> staff. userID 5227 (Casper the Ghost) never appears.
	/* Inactive rows are included, flagged active:false.
	/*
	/* Names are returned as stored (HTML-entity encoded); the client decodes.
	/*
	/* A failed query is a 500, never an empty list: "no match" must only ever
	/* mean no match.
	/*
	/* goat_pdo() runs with ATTR_EMULATE_PREPARES = false, so a named
	/* placeholder cannot appear twice in one statement: each column gets its
	/* own (:n0, :n1, ...), all bound to the same value.
	/*
	/* Read-only. PHP 5.x — array(), no ??, no short arrays, tabs. No mysql_*.
	*/

	/*
	/* 0. helpers */

	/* SQL expression: the normalised form of hard-coded column $col.
	/* $col is only ever a literal from this file, never input. */
	function lp_norm_sql($col)
	{
		$d = $col;
		$strip = array(' ', '+', '-', '(', ')', '.');
		foreach ($strip as $ch)
		{
			$d = "REPLACE(" . $d . ", '" . $ch . "', '')";
		}
		return "(CASE WHEN CHAR_LENGTH(" . $d . ") = 8 THEN CONCAT('3', " . $d . ")"
		     . " ELSE RIGHT(" . $d . ", 9) END)";
	}

	/* PHP twin of lp_norm_sql(), used only to say WHICH field matched. Must
	/* strip exactly what the SQL strips, not every non-digit. */
	function lp_norm_php($v)
	{
		$d = str_replace(array(' ', '+', '-', '(', ')', '.'), '', (string) $v);
		if (strlen($d) == 8)
			return '3' . $d;
		return substr($d, -9);
	}

	/* WHERE fragment: any of $cols matches. Each column gets its own
	/* placeholder (see the EMULATE_PREPARES note above). */
	function lp_where($cols, &$params, $n)
	{
		$parts = array();
		foreach ($cols as $i => $col)
		{
			$e = lp_norm_sql($col);
			$p = ':n' . $i;
			$parts[] = "(CHAR_LENGTH(" . $e . ") = 9 AND " . $e . " = " . $p . ")";
			$params[$p] = $n;
		}
		return '(' . implode(' OR ', $parts) . ')';
	}

	function lp_fields($row, $cols, $n)
	{
		$hit = array();
		foreach ($cols as $col)
		{
			if (isset($row[$col]) && lp_norm_php($row[$col]) === $n)
				$hit[] = $col;
		}
		return $hit;
	}

	/*
	/* 1. gate — admin + operations sessions only, GET only. Not
	/* goat_can_read_all(): leadership and the service key are out (D3). */

	$cohort = goat_user_cohort();

	if ($cohort !== 'admin' && $cohort !== 'operations')
	{
		goat_json_error(403, 'Admin or operations only');
		exit;
	}

	if ($_SERVER['REQUEST_METHOD'] !== 'GET')
	{
		goat_json_error(405, 'GET required');
		exit;
	}

	/*
	/* 2. input — digits only, at least 9, last 9. */

	$digits = preg_replace('/\D/', '', isset($_GET['n']) ? (string) $_GET['n'] : '');

	if (strlen($digits) < 9)
	{
		goat_json_error(400, 'need at least 9 digits');
		exit;
	}

	$n = substr($digits, -9);

	/*
	/* 3. handle */

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Database handle unavailable');
		exit;
	}

	/*
	/* 4. look up */

	$user_cols     = array('mobile', 'phone', 'phone_work');
	$customer_cols = array('phone');

	$people    = array();
	$customers = array();

	try
	{
		/* 4a. people */
		$params = array();
		$where  = lp_where($user_cols, $params, $n);
		$params[':casper'] = 5227;

		$stmt = $pdo->prepare("
			SELECT u.id, u.firstname, u.lastname, u.ein, u.usergroupID, u.active,
			       u.mobile, u.phone, u.phone_work
			FROM users u
			WHERE u.id <> :casper
			  AND " . $where . "
			ORDER BY u.lastname ASC, u.firstname ASC
		");
		$stmt->execute($params);

		$contact_ids = array();

		while ($row = $stmt->fetch(PDO::FETCH_ASSOC))
		{
			$ug   = (int) $row['usergroupID'];
			$kind = ($ug === 3) ? 'crew' : (($ug === 4) ? 'contact' : 'staff');
			$hit  = lp_fields($row, $user_cols, $n);

			$m = array(
				'kind'        => $kind,
				'id'          => (int) $row['id'],
				'firstname'   => $row['firstname'],
				'lastname'    => $row['lastname'],
				'name'        => trim($row['lastname'] . ', ' . $row['firstname'], ' ,'),
				'ein'         => (int) $row['ein'],
				'usergroupID' => $ug,
				'field'       => count($hit) ? $hit[0] : '',
				'fields'      => $hit,
				/* users.active is VARCHAR, customers.active INT: both go
				/* through (int) === 1, as list-contacts / list-customers do. */
				'active'      => ((int) $row['active'] === 1),
			);

			if ($kind === 'contact')
			{
				$m['customers'] = array();
				$contact_ids[]  = (int) $row['id'];
			}

			$people[] = $m;
		}

		/* 4b. contacts -> their customers (default link first) */
		if (count($contact_ids))
		{
			$ph   = implode(',', array_fill(0, count($contact_ids), '?'));
			$stmt = $pdo->prepare("
				SELECT cm.userID, c.id, c.customer_name, cm.`default` AS is_default
				FROM customer_map cm
				INNER JOIN customers c ON c.id = cm.customerID
				WHERE cm.userID IN (" . $ph . ")
				ORDER BY cm.`default` DESC, c.customer_name ASC
			");
			$stmt->execute($contact_ids);

			$by_user = array();
			while ($row = $stmt->fetch(PDO::FETCH_ASSOC))
			{
				$by_user[(int) $row['userID']][] = array(
					'id'      => (int) $row['id'],
					'name'    => $row['customer_name'],
					'default' => ((int) $row['is_default'] === 1),
				);
			}

			foreach ($people as $i => $m)
			{
				if ($m['kind'] === 'contact' && isset($by_user[$m['id']]))
					$people[$i]['customers'] = $by_user[$m['id']];
			}
		}

		/* 4c. customers */
		$params = array();
		$where  = lp_where($customer_cols, $params, $n);

		$stmt = $pdo->prepare("
			SELECT c.id, c.customer_name, c.active, c.phone
			FROM customers c
			WHERE " . $where . "
			ORDER BY c.customer_name ASC
		");
		$stmt->execute($params);

		while ($row = $stmt->fetch(PDO::FETCH_ASSOC))
		{
			$hit = lp_fields($row, $customer_cols, $n);
			$customers[] = array(
				'kind'   => 'customer',
				'id'     => (int) $row['id'],
				'name'   => $row['customer_name'],
				'field'  => count($hit) ? $hit[0] : '',
				'fields' => $hit,
				'active' => ((int) $row['active'] === 1),
			);
		}
	}
	catch (PDOException $e)
	{
		error_log('lookup-phone: ' . $e->getMessage());
		goat_json_error(500, 'query failed: ' . $e->getMessage());
		exit;
	}

	$body = json_encode(array(
		'n'       => $n,
		'matches' => array_merge($people, $customers),
	));

	if ($body === false)
	{
		goat_json_error(500, 'query failed: could not encode result');
		exit;
	}

	echo $body;
	exit;
