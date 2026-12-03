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
	/* GIVE AND REMOVE ACCOUNTING ACCESS (BRIEF-accounting-slice-c0.md §4.4).
	/*
	/*   POST {"action":"grant",  "user_id":n, "area":"payroll",
	/*         "expires_on":"YYYY-MM-DD"|null, "note":"..."|null}
	/*     -> 200 {grant:{...}, replaced_id:n|null}
	/*   POST {"action":"revoke", "id":n}
	/*     -> 200 {grant:{...}}
	/*
	/* OWNERS ONLY (C0-6). A delegate cannot delegate: only the people in
	/* $GOAT_ACCOUNTING_OWNERS may grant or remove, and that list is in code so
	/* that widening it takes a deploy.
	/*
	/* granted_by AND revoked_by ALWAYS COME FROM THE SESSION, NEVER THE BODY.
	/* A client that could name its own granter makes this table worthless --
	/* the same rule as _keypay_acting_user_id and _write_audit in app.py.
	/*
	/* ONE ACTIVE GRANT PER PERSON PER AREA (C0-4). Granting an area somebody
	/* already has REPLACES the live row: revoke it, insert the new one, ONE
	/* TRANSACTION, so "who has access" stays one line per person per area and
	/* a failure half way through cannot leave two live rows or none. Changing
	/* an end date is the same operation (C0-3) -- there is no UPDATE path for
	/* expires_on on purpose, so the history shows what changed and when.
	/*
	/* SUCCESS IS THE READ-BACK, NEVER rowCount(). PDO is in ERRMODE_EXCEPTION
	/* (goat-db.php), so a failed statement throws; and after the commit the
	/* row is SELECTed by id and returned. rowCount() on an UPDATE that set a
	/* column to the value it already held is 0 on this server, which would
	/* read as "nothing happened" when something did.
	/*
	/* WHAT IS REFUSED, AND WHY EACH ONE SEPARATELY (every message is shown to
	/* a person, so none of them is a generic "bad request"):
	/*   unknown area                  -- the list is goat_accounting_area_names()
	/*                                    (invoicing, payroll and, from 3 Dec
	/*                                    2026, dashboard); read from the lib and
	/*                                    never spelled out here, so a fourth
	/*                                    area is one edit in one file
	/*   user_id not an admin account  -- a grant to a crew id would be a lie;
	/*                                    areas_for() would ignore it anyway
	/*   user_id is an owner           -- they already have every area (C0-5)
	/*   user_id is the caller         -- a self-grant is meaningless (C0-5)
	/*   expires_on malformed/past     -- a grant that is already over
	/*   note over 200 characters      -- the column is VARCHAR(200)
	/*
	/* NEVER A PARTIAL BODY: every statement is checked, the response is
	/* assembled in memory, and only then is anything echoed.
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

	function saccess_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	function saccess_bad($message)
	{
		saccess_fail(400, 'Bad Request', array('error' => $message));
	}

	/* A failed statement is a 500 naming the LABEL, never the SQL. */
	function saccess_query_failed($label, $e)
	{
		error_log('set-accounting-access: ' . $label . ' failed: ' . $e->getMessage());
		saccess_fail(500, 'Internal Server Error',
			array('error' => 'The accounting access write failed', 'query' => $label));
	}

	/*
	/* One grant row, read back by id, in the shape get-accounting-access.php
	/* returns -- so THE GOAT has one row shape and the table and the dialog
	/* cannot drift apart.
	*/
	function saccess_read_back($pdo, $id, $today)
	{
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
			     . ' WHERE a.id = :id LIMIT 1';

			$st = $pdo->prepare($sql);
			$st->execute(array(':id' => (int) $id));
			$row = $st->fetch();
		}
		catch (Exception $e)
		{
			saccess_query_failed('read_back', $e);
		}

		if (!$row)
		{
			error_log('set-accounting-access: read-back found no row ' . (int) $id);
			saccess_fail(500, 'Internal Server Error',
				array('error' => 'The accounting access write failed',
				      'query' => 'read_back'));
		}

		if ($row['revoked_at'] !== null)
			$state = 'removed';
		else if ($row['expires_on'] !== null && $row['expires_on'] < $today)
			$state = 'expired';
		else
			$state = 'active';

		return array(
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

	/* ---- POST only ---- */

	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST')
	{
		header('Allow: POST');
		saccess_fail(405, 'Method Not Allowed',
			array('error' => 'Changing access is POST only'));
	}

	/* ---- owners only ---- */

	if (goat_user_cohort() !== 'admin')
	{
		saccess_fail(403, 'Forbidden', array('error' => 'Admin only'));
	}

	$sessionUser = (int) $_SESSION[SITE_KEY]['userID'];

	if (!goat_accounting_is_owner($sessionUser))
	{
		saccess_fail(403, 'Forbidden', array('error' => 'Only an owner can change access'));
	}

	/* ---- the body ---- */

	$raw  = file_get_contents('php://input');
	$body = json_decode($raw, true);

	if (!is_array($body))
	{
		saccess_bad('The request body was not JSON');
	}

	$action = isset($body['action']) ? (string) $body['action'] : '';

	if ($action !== 'grant' && $action !== 'revoke')
	{
		saccess_bad('Unknown action');
	}

	$today = goat_accounting_today();
	$pdo   = goat_pdo();

	if ($pdo === null)
	{
		error_log('set-accounting-access: goat_pdo() could not resolve the database');
		saccess_fail(500, 'Internal Server Error',
			array('error' => "Couldn't check Accounting access"));
	}

	/* ===================== GRANT ===================== */

	if ($action === 'grant')
	{
		/* ---- area ---- */

		$area = isset($body['area']) ? (string) $body['area'] : '';

		if (!in_array($area, goat_accounting_area_names(), true))
		{
			saccess_bad('That is not an Accounting area');
		}

		/* ---- who it is for ---- */

		$userID = isset($body['user_id']) ? (int) $body['user_id'] : 0;

		if ($userID <= 0)
		{
			saccess_bad('No account was named');
		}

		if ($userID === $sessionUser)
		{
			saccess_bad('You already have every area; a grant to yourself does nothing');
		}

		if (goat_accounting_is_owner($userID))
		{
			saccess_bad('That person is an owner and already has every area');
		}

		/*
		/* The grant has to be to an ADMIN account. A grant to a crew id would
		/* be a lie in the table -- areas_for() checks the cohort too and would
		/* ignore it -- and the picker never offers one.
		*/
		if (goat_cohort_for_user($userID) !== 'admin')
		{
			saccess_bad('Accounting access can only be given to an admin account');
		}

		/* ---- the end date ---- */

		$expires = null;

		if (isset($body['expires_on']) && $body['expires_on'] !== null
		    && (string) $body['expires_on'] !== '')
		{
			$expires = (string) $body['expires_on'];

			if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires))
			{
				saccess_bad('The end date has to be YYYY-MM-DD');
			}

			/*
			/* A SHAPE IS NOT A DATE: 2026-02-31 matches the pattern above.
			/* Round-tripping through DateTime is what rejects it.
			*/
			$parts = explode('-', $expires);

			if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]))
			{
				saccess_bad('That is not a real date');
			}

			/* Melbourne days, inclusive: today is allowed and means "all of
			/* today" (C0-2). Yesterday is a grant that is already over. */
			if ($expires < $today)
			{
				saccess_bad('That end date has already passed');
			}
		}

		/* ---- the note ---- */

		$note = null;

		if (isset($body['note']) && $body['note'] !== null && (string) $body['note'] !== '')
		{
			$note = trim((string) $body['note']);

			/* The column is VARCHAR(200). Counted in CHARACTERS, not bytes, so
			/* an em dash or an emoji is one -- strlen() would refuse a note
			/* that fits. */
			$len = function_exists('mb_strlen') ? mb_strlen($note, 'UTF-8') : strlen($note);

			if ($len > 200)
			{
				saccess_bad('The note is longer than 200 characters');
			}

			if ($note === '')
				$note = null;
		}

		/*
		/* ---- revoke the live one, insert the new one, ONE TRANSACTION ----
		/*
		/* InnoDB, so this is a real transaction (the migration's §1 comment).
		/* Either the replacement happened or nothing did: two live rows for
		/* one person and area is the state this must never leave behind.
		*/
		$replacedID = null;

		try
		{
			$pdo->beginTransaction();

			$sql = 'SELECT id FROM goat_accounting_access'
			     . ' WHERE user_id = :uid AND area = :area'
			     . ' AND revoked_at IS NULL'
			     . ' AND (expires_on IS NULL OR expires_on >= :today)'
			     . ' ORDER BY id DESC LIMIT 1';

			$st = $pdo->prepare($sql);
			$st->execute(array(':uid' => $userID, ':area' => $area, ':today' => $today));
			$live = $st->fetch();

			if ($live)
			{
				$replacedID = (int) $live['id'];

				$st = $pdo->prepare(
					'UPDATE goat_accounting_access'
					. ' SET revoked_by = :by, revoked_at = :at'
					. ' WHERE id = :id');
				$st->execute(array(':by' => $sessionUser,
				                   ':at' => date('Y-m-d H:i:s'),
				                   ':id' => $replacedID));
			}

			/* granted_at is MELBOURNE LOCAL, like crew_record_notes (S8).
			/* global.php sets Australia/Melbourne as the default zone, so
			/* date() is already local; the format is MySQL's DATETIME. */
			$st = $pdo->prepare(
				'INSERT INTO goat_accounting_access'
				. ' (user_id, area, granted_by, granted_at, expires_on, note)'
				. ' VALUES (:uid, :area, :by, :at, :exp, :note)');
			$st->execute(array(
				':uid'  => $userID,
				':area' => $area,
				':by'   => $sessionUser,
				':at'   => date('Y-m-d H:i:s'),
				':exp'  => $expires,
				':note' => $note
			));

			$newID = (int) $pdo->lastInsertId();

			$pdo->commit();
		}
		catch (Exception $e)
		{
			if ($pdo->inTransaction())
				$pdo->rollBack();

			saccess_query_failed('grant', $e);
		}

		$out = array(
			'grant'       => saccess_read_back($pdo, $newID, $today),
			'replaced_id' => $replacedID
		);
	}

	/* ===================== REVOKE ===================== */

	else
	{
		$id = isset($body['id']) ? (int) $body['id'] : 0;

		if ($id <= 0)
		{
			saccess_bad('No access row was named');
		}

		try
		{
			$st = $pdo->prepare(
				'SELECT id, revoked_at, expires_on FROM goat_accounting_access'
				. ' WHERE id = :id LIMIT 1');
			$st->execute(array(':id' => $id));
			$row = $st->fetch();
		}
		catch (Exception $e)
		{
			saccess_query_failed('revoke_lookup', $e);
		}

		if (!$row)
		{
			saccess_fail(404, 'Not Found', array('error' => 'That access was not found'));
		}

		/*
		/* 409, not 404 and not a silent success: the row is there but it is
		/* already over -- removed earlier, or expired on its own. Saying so
		/* is how two owners clicking Remove at once get a straight answer.
		*/
		$isActive = ($row['revoked_at'] === null)
		         && ($row['expires_on'] === null || $row['expires_on'] >= $today);

		if (!$isActive)
		{
			saccess_fail(409, 'Conflict',
				array('error' => 'That access has already ended'));
		}

		try
		{
			$st = $pdo->prepare(
				'UPDATE goat_accounting_access'
				. ' SET revoked_by = :by, revoked_at = :at'
				. ' WHERE id = :id AND revoked_at IS NULL');
			$st->execute(array(':by' => $sessionUser, ':at' => date('Y-m-d H:i:s'),
			                   ':id' => $id));
		}
		catch (Exception $e)
		{
			saccess_query_failed('revoke', $e);
		}

		/* The read-back is the proof, never rowCount(). */
		$grant = saccess_read_back($pdo, $id, $today);

		if ($grant['revoked_at'] === null)
		{
			error_log('set-accounting-access: row ' . $id . ' still live after revoke');
			saccess_fail(500, 'Internal Server Error',
				array('error' => 'The accounting access write failed',
				      'query' => 'revoke'));
		}

		$out = array('grant' => $grant);
	}

	/* ---- one response, assembled, then echoed ---- */

	$out['ok'] = true;

	$bodyOut = json_encode($out);

	if ($bodyOut === false)
	{
		error_log('set-accounting-access: json_encode failed');
		saccess_fail(500, 'Internal Server Error',
			array('error' => 'The accounting access write failed', 'query' => 'encode'));
	}

	echo $bodyOut;

?>
