<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/accounting-access-lib.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* CREW PAID BY ANOTHER COMPANY -- THE READ
	/* (BRIEF-accounting-paid-elsewhere.md §4).
	/*
	/*   (no parameters)  -> {entries:[...active only...]}
	/*   ?all=1           -> {entries:[...active and removed...]}
	/*
	/* Each entry: id, user_id, firstname, lastname, ein, paid_by, note,
	/* added_by (+ names), added_at, removed_by (+ names), removed_at, active.
	/* Newest first.
	/*
	/* WHO: anyone with Payroll (D6) -- goat_accounting_gate('payroll'). The
	/* owners, and anyone an owner has given Payroll under Accounting > Access.
	/* Everyone else, other admins included, gets 403. THE GOAT's pay run routes
	/* call this too, and they are Payroll-gated already, so the two agree.
	/*
	/* READ ONLY. Adding and removing are set-paid-elsewhere.php.
	/*
	/* KEYED ON users.id, NEVER AN EIN (D7). The EIN is returned only so the
	/* screen can show it beside the name.
	/*
	/* NAMES COME BACK AS STORED -- HTML-ENCODED. THE GOAT runs decodeEntities()
	/* then escapeHtml(); decoding here as well would decode twice.
	/*
	/* NEVER A PARTIAL BODY: the query is checked, the whole response is
	/* assembled in memory, and only then is anything echoed. A failed query is
	/* a 500 NAMING the query label, never the SQL.
	/*
	/* ACCESSOR: PDO via goat_pdo(), never mysql_* and never mysqli_.
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax, tabs. */

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function gpe_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	/* A failed query is a 500 naming the LABEL, never the SQL. */
	function gpe_query_failed($label, $e)
	{
		error_log('get-paid-elsewhere: ' . $label . ' failed: ' . $e->getMessage());
		gpe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere read failed', 'query' => $label));
	}

	/* ---- Payroll access (D6) ---- */

	$gate = goat_accounting_gate('payroll');

	if ($gate !== null)
	{
		gpe_fail($gate['code'], $gate['status'], array('error' => $gate['error']));
	}

	$wantAll = isset($_GET['all']) && (string) $_GET['all'] === '1';

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		error_log('get-paid-elsewhere: goat_pdo() could not resolve the database');
		gpe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere read failed', 'query' => 'connect'));
	}

	/*
	/* LEFT JOIN on all three: users is MyISAM with no foreign key to this
	/* table, so a row whose account was deleted must still list -- with null
	/* names -- rather than vanishing.
	*/
	try
	{
		$sql = 'SELECT p.id, p.user_id, p.paid_by, p.note,'
		     . ' p.added_by, p.added_at, p.removed_by, p.removed_at,'
		     . ' u.firstname AS firstname, u.lastname AS lastname, u.ein AS ein,'
		     . ' a.firstname AS added_by_firstname, a.lastname AS added_by_lastname,'
		     . ' r.firstname AS removed_by_firstname, r.lastname AS removed_by_lastname'
		     . ' FROM goat_paid_elsewhere p'
		     . ' LEFT JOIN users u ON u.id = p.user_id'
		     . ' LEFT JOIN users a ON a.id = p.added_by'
		     . ' LEFT JOIN users r ON r.id = p.removed_by'
		     . ($wantAll ? '' : ' WHERE p.removed_at IS NULL')
		     . ' ORDER BY p.id DESC';

		$st   = $pdo->query($sql);
		$rows = $st->fetchAll();
	}
	catch (Exception $e)
	{
		gpe_query_failed('entries', $e);
	}

	$entries = array();

	foreach ($rows as $row)
	{
		$entries[] = array(
			'id'                   => (int) $row['id'],
			'user_id'              => (int) $row['user_id'],
			'firstname'            => $row['firstname'],
			'lastname'             => $row['lastname'],
			'ein'                  => $row['ein'],
			'paid_by'              => $row['paid_by'],
			'note'                 => $row['note'],
			'added_by'             => (int) $row['added_by'],
			'added_at'             => $row['added_at'],
			'added_by_firstname'   => $row['added_by_firstname'],
			'added_by_lastname'    => $row['added_by_lastname'],
			'removed_by'           => $row['removed_by'] === null ? null : (int) $row['removed_by'],
			'removed_at'           => $row['removed_at'],
			'removed_by_firstname' => $row['removed_by_firstname'],
			'removed_by_lastname'  => $row['removed_by_lastname'],
			'active'               => ($row['removed_at'] === null)
		);
	}

	/* ---- one response, assembled, then echoed ---- */

	$body = json_encode(array('entries' => $entries, 'all' => $wantAll));

	if ($body === false)
	{
		error_log('get-paid-elsewhere: json_encode failed');
		gpe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere read failed', 'query' => 'encode'));
	}

	echo $body;

?>
