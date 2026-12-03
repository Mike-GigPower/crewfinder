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
	/* WHO MAY USE ACCOUNTING -- THE READ (BRIEF-accounting-slice-c0.md §4.3).
	/*
	/*   (no parameters)
	/*     -> {user_id, owner, areas:[...]}
	/*   ?all=1   OWNERS ONLY
	/*     -> the above PLUS {grants:[...], admins:[...], owners:[...], today}
	/*
	/* `owner` and `areas` are about THE SESSION USER and are unchanged.
	/* `owners` is the whole owner list, each {id, firstname, lastname}, and is
	/* only in the ?all=1 answer.
	/*
	/* READ ONLY. Nothing in this file writes to any table. Granting and
	/* removing are set-accounting-access.php.
	/*
	/* WHO: admin cohort for the plain call -- EVERY admin may ask what THEY
	/* themselves have, which is what THE GOAT's whoami needs and what it
	/* caches for 60 seconds. ?all=1 is the Access tab's own data (who has
	/* what, and who a grant could go to) and is OWNERS ONLY: a delegate
	/* cannot delegate (C0-6) and has no business reading the roster either.
	/*
	/* THE PLAIN CALL IS NOT GATED ON AN AREA, deliberately. It is the call
	/* that ANSWERS which areas you have, so gating it on having one would be
	/* circular -- an admin with no grant must be able to learn that, and get
	/* `areas: []`, rather than a 403 THE GOAT would have to guess at.
	/*
	/* `state` IS COMPUTED HERE, not in Python, because it depends on today's
	/* MELBOURNE date and PHP is where that is known (goat_accounting_today(),
	/* never CURDATE()). Three values: active, expired, removed. `removed`
	/* wins over `expired` -- if somebody took it away, that is the story of
	/* the row, whatever its end date said.
	/*
	/* NAMES COME BACK AS STORED -- HTML-ENCODED (SmartStaff writes them that
	/* way). THE GOAT runs decodeEntities() then escapeHtml() on them; decoding
	/* here as well would decode twice. Flask decodes nothing either.
	/*
	/* NO PAGING, on purpose: this table is tens of rows and the Access tab
	/* shows all of them, active above and past below.
	/*
	/* NEVER A PARTIAL BODY: every query is checked, the whole response is
	/* assembled in memory, and only then is anything echoed. A failed query is
	/* a 500 NAMING the query label, never the SQL.
	/*
	/* ACCESSOR: PDO via goat_pdo() (standing rule, 3 Dec), never mysql_* and
	/* never mysqli_ on the class connection.
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax, tabs. */

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function gaccess_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	/* A failed query is a 500 naming the LABEL, never the SQL. */
	function gaccess_query_failed($label, $e)
	{
		error_log('get-accounting-access: ' . $label . ' failed: ' . $e->getMessage());
		gaccess_fail(500, 'Internal Server Error',
			array('error' => 'The accounting access read failed', 'query' => $label));
	}

	/* ---- admin cohort ---- */

	if (goat_user_cohort() !== 'admin')
	{
		gaccess_fail(403, 'Forbidden', array('error' => 'Admin only'));
	}

	$sessionUser = (int) $_SESSION[SITE_KEY]['userID'];
	$isOwner     = goat_accounting_is_owner($sessionUser);
	$today       = goat_accounting_today();

	/* ---- always: what the session user has ---- */

	/*
	/* A lookup failure is a 500, NEVER an empty areas list: "I could not find
	/* out" and "you have nothing" are different answers, and THE GOAT turns
	/* the first into a 503 that says to sign in again (S6).
	*/
	try
	{
		$areas = goat_accounting_areas_for($sessionUser);
	}
	catch (Exception $e)
	{
		error_log('get-accounting-access: areas lookup failed: ' . $e->getMessage());
		gaccess_fail(500, 'Internal Server Error',
			array('error' => "Couldn't check Accounting access"));
	}

	$out = array(
		'user_id' => $sessionUser,
		'owner'   => $isOwner,
		'areas'   => $areas
	);

	/* ---- ?all=1: the Access tab's data. OWNERS ONLY ---- */

	$wantAll = isset($_GET['all']) && (string) $_GET['all'] === '1';

	if ($wantAll && !$isOwner)
	{
		gaccess_fail(403, 'Forbidden', array('error' => 'Only an owner can see this'));
	}

	if ($wantAll)
	{
		$pdo = goat_pdo();

		if ($pdo === null)
		{
			error_log('get-accounting-access: goat_pdo() could not resolve the database');
			gaccess_fail(500, 'Internal Server Error',
				array('error' => "Couldn't check Accounting access"));
		}

		/*
		/* 1. every grant, newest first, with the three names each row needs.
		/*
		/* LEFT JOIN on all three: users is MyISAM with no foreign key to this
		/* table (there cannot be one across engines), so a row whose account
		/* was deleted must still list -- with null names -- rather than
		/* vanishing from the history.
		*/
		try
		{
			$sql = 'SELECT a.id, a.user_id, a.area, a.granted_by, a.granted_at,'
			     . ' a.expires_on, a.revoked_by, a.revoked_at, a.note,'
			     . ' u.firstname  AS user_firstname,  u.lastname  AS user_lastname,'
			     . ' g.firstname  AS granted_by_firstname, g.lastname AS granted_by_lastname,'
			     . ' r.firstname  AS revoked_by_firstname, r.lastname AS revoked_by_lastname'
			     . ' FROM goat_accounting_access a'
			     . ' LEFT JOIN users u ON u.id = a.user_id'
			     . ' LEFT JOIN users g ON g.id = a.granted_by'
			     . ' LEFT JOIN users r ON r.id = a.revoked_by'
			     . ' ORDER BY a.id DESC';

			$st   = $pdo->query($sql);
			$rows = $st->fetchAll();
		}
		catch (Exception $e)
		{
			gaccess_query_failed('grants', $e);
		}

		$grants = array();

		foreach ($rows as $row)
		{
			/* removed beats expired: if somebody took it away, that is the
			/* story of the row whatever its end date said. */
			if ($row['revoked_at'] !== null)
				$state = 'removed';
			else if ($row['expires_on'] !== null && $row['expires_on'] < $today)
				$state = 'expired';
			else
				$state = 'active';

			$grants[] = array(
				'id'          => (int) $row['id'],
				'user_id'     => (int) $row['user_id'],
				'area'        => $row['area'],
				'granted_by'  => (int) $row['granted_by'],
				'granted_at'  => $row['granted_at'],
				'expires_on'  => $row['expires_on'],
				'revoked_by'  => $row['revoked_by'] === null ? null : (int) $row['revoked_by'],
				'revoked_at'  => $row['revoked_at'],
				'note'        => $row['note'],
				'state'       => $state,
				'user_firstname'       => $row['user_firstname'],
				'user_lastname'        => $row['user_lastname'],
				'granted_by_firstname' => $row['granted_by_firstname'],
				'granted_by_lastname'  => $row['granted_by_lastname'],
				'revoked_by_firstname' => $row['revoked_by_firstname'],
				'revoked_by_lastname'  => $row['revoked_by_lastname']
			);
		}

		/*
		/* 2. the accounts a grant may go to.
		/*
		/* usergroupID = 1 AND active = 1 is the house test for a live admin
		/* account (emergency-scope-test.php l. 139). Owners are taken out
		/* because they already have everything and a grant to one is refused
		/* anyway (C0-5). Sorted by surname, which is how the picker reads.
		*/
		try
		{
			$sql = 'SELECT id, firstname, lastname, username FROM users'
			     . ' WHERE usergroupID = 1 AND active = 1'
			     . ' ORDER BY lastname, firstname';

			$st    = $pdo->query($sql);
			$admins = $st->fetchAll();
		}
		catch (Exception $e)
		{
			gaccess_query_failed('admins', $e);
		}

		$owners = goat_accounting_owners();
		$picker = array();

		foreach ($admins as $row)
		{
			if (in_array((int) $row['id'], $owners, true))
				continue;

			$picker[] = array(
				'id'        => (int) $row['id'],
				'firstname' => $row['firstname'],
				'lastname'  => $row['lastname'],
				'username'  => $row['username']
			);
		}

		/*
		/* 3. the owners, WITH THEIR NAMES.
		/*
		/* The ids alone used to be enough because the page could find a name
		/* on any grant row, but an owner makes grants and never holds one, so
		/* the Access tab drew Mike as "#10261". One lookup by id, in the order
		/* the lib declares them.
		/*
		/* AN OWNER IS NEVER DROPPED FOR WANT OF A ROW. If users has no record
		/* for the id -- deleted, or a typo in the lib -- the entry still comes
		/* back with null names, because the owner list is the authority on who
		/* owns Accounting and this query is only looking up how to spell them.
		*/
		$ownerRows = array();

		if (count($owners) > 0)
		{
			try
			{
				$marks = implode(',', array_fill(0, count($owners), '?'));

				$st = $pdo->prepare('SELECT id, firstname, lastname FROM users'
				                   . ' WHERE id IN (' . $marks . ')');
				$st->execute(array_map('intval', $owners));

				$found = array();

				foreach ($st->fetchAll() as $row)
					$found[(int) $row['id']] = $row;
			}
			catch (Exception $e)
			{
				gaccess_query_failed('owners', $e);
			}

			foreach ($owners as $oid)
			{
				$oid = (int) $oid;
				$row = isset($found[$oid]) ? $found[$oid] : null;

				$ownerRows[] = array(
					'id'        => $oid,
					'firstname' => $row === null ? null : $row['firstname'],
					'lastname'  => $row === null ? null : $row['lastname']
				);
			}
		}

		$out['grants'] = $grants;
		$out['admins'] = $picker;
		$out['owners'] = $ownerRows;
		$out['today']  = $today;
	}

	/* ---- one response, assembled, then echoed ---- */

	$body = json_encode($out);

	if ($body === false)
	{
		error_log('get-accounting-access: json_encode failed');
		gaccess_fail(500, 'Internal Server Error',
			array('error' => 'The accounting access read failed', 'query' => 'encode'));
	}

	echo $body;

?>
