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
	/* ADD AND REMOVE CREW PAID BY ANOTHER COMPANY
	/* (BRIEF-accounting-paid-elsewhere.md §4).
	/*
	/*   POST {"action":"add", "user_id":n, "paid_by":"Pro Stage", "note":"..."|null}
	/*     -> 200 {ok:true, entry:{...}}
	/*   POST {"action":"remove", "id":n}
	/*     -> 200 {ok:true, entry:{...}}
	/*
	/* WHO: anyone with Payroll (D6, Mike 10 Dec) -- goat_accounting_gate
	/* ('payroll'). Owners, and anyone given Payroll under Accounting > Access.
	/*
	/* added_by AND removed_by ALWAYS COME FROM THE SESSION, NEVER THE BODY.
	/*
	/* KEYED ON users.id, NEVER AN EIN (D7). An add is refused if the id is not
	/* a real users row.
	/*
	/* ONE ACTIVE ENTRY PER PERSON. A second add for somebody already on the
	/* list is refused (400), not a replace: changing the company is a Remove
	/* and an Add, so the history shows what changed. The check and the insert
	/* run in ONE TRANSACTION with the check's rows locked (InnoDB), so two
	/* clicks at once cannot leave two active rows.
	/*
	/* SUCCESS IS THE READ-BACK, NEVER rowCount(). PDO is in ERRMODE_EXCEPTION
	/* (goat-db.php), so a failed statement throws; after the write the row is
	/* SELECTed by id and returned.
	/*
	/* WHAT IS REFUSED (400 unless noted, each worded for a person):
	/*   unknown action
	/*   no user_id / not a real user
	/*   blank paid_by, or over 40 characters (VARCHAR(40))
	/*   note over 200 characters (VARCHAR(200))
	/*   the person already has an active entry
	/*   remove: no id; 404 not found; 409 already removed
	/*
	/* NEVER A PARTIAL BODY: every statement is checked, the response is
	/* assembled in memory, and only then is anything echoed.
	/*
	/* ACCESSOR: PDO via goat_pdo(), never mysql_* and never mysqli_.
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax, tabs. */

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function spe_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	function spe_bad($message)
	{
		spe_fail(400, 'Bad Request', array('error' => $message));
	}

	/* A failed statement is a 500 naming the LABEL, never the SQL. */
	function spe_query_failed($label, $e)
	{
		error_log('set-paid-elsewhere: ' . $label . ' failed: ' . $e->getMessage());
		spe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere write failed', 'query' => $label));
	}

	/* Characters, not bytes: an em dash or an emoji is one. */
	function spe_len($s)
	{
		return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
	}

	/*
	/* One entry, read back by id, in the shape get-paid-elsewhere.php returns
	/* -- so THE GOAT has one row shape.
	*/
	function spe_read_back($pdo, $id)
	{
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
			     . ' WHERE p.id = :id LIMIT 1';

			$st = $pdo->prepare($sql);
			$st->execute(array(':id' => (int) $id));
			$row = $st->fetch();
		}
		catch (Exception $e)
		{
			spe_query_failed('read_back', $e);
		}

		if (!$row)
		{
			error_log('set-paid-elsewhere: read-back found no row ' . (int) $id);
			spe_fail(500, 'Internal Server Error',
				array('error' => 'The paid-elsewhere write failed', 'query' => 'read_back'));
		}

		return array(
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

	/* ---- POST only ---- */

	if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST')
	{
		header('Allow: POST');
		spe_fail(405, 'Method Not Allowed',
			array('error' => 'Changing the paid-elsewhere list is POST only'));
	}

	/* ---- Payroll access (D6) ---- */

	$gate = goat_accounting_gate('payroll');

	if ($gate !== null)
	{
		spe_fail($gate['code'], $gate['status'], array('error' => $gate['error']));
	}

	$sessionUser = (int) $_SESSION[SITE_KEY]['userID'];

	/* ---- the body ---- */

	$raw  = file_get_contents('php://input');
	$body = json_decode($raw, true);

	if (!is_array($body))
	{
		spe_bad('The request body was not JSON');
	}

	$action = isset($body['action']) ? (string) $body['action'] : '';

	if ($action !== 'add' && $action !== 'remove')
	{
		spe_bad('Unknown action');
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		error_log('set-paid-elsewhere: goat_pdo() could not resolve the database');
		spe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere write failed', 'query' => 'connect'));
	}

	/* ===================== ADD ===================== */

	if ($action === 'add')
	{
		$userID = isset($body['user_id']) ? (int) $body['user_id'] : 0;

		if ($userID <= 0)
		{
			spe_bad('No crew member was named');
		}

		$paidBy = isset($body['paid_by']) && $body['paid_by'] !== null
			? trim((string) $body['paid_by']) : '';

		if ($paidBy === '')
		{
			spe_bad('Say which company pays them');
		}

		if (spe_len($paidBy) > 40)
		{
			spe_bad('The company name is longer than 40 characters');
		}

		$note = null;

		if (isset($body['note']) && $body['note'] !== null)
		{
			$note = trim((string) $body['note']);

			if (spe_len($note) > 200)
			{
				spe_bad('The note is longer than 200 characters');
			}

			if ($note === '')
				$note = null;
		}

		/* ---- a real user (D7) ---- */

		try
		{
			$st = $pdo->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
			$st->execute(array(':id' => $userID));
			$user = $st->fetch();
		}
		catch (Exception $e)
		{
			spe_query_failed('user_lookup', $e);
		}

		if (!$user)
		{
			spe_bad('There is no crew member with that id');
		}

		/* ---- no second active entry, ONE TRANSACTION ---- */

		$newID = 0;
		$dup   = false;

		try
		{
			$pdo->beginTransaction();

			$st = $pdo->prepare(
				'SELECT id FROM goat_paid_elsewhere'
				. ' WHERE user_id = :uid AND removed_at IS NULL'
				. ' LIMIT 1 FOR UPDATE');
			$st->execute(array(':uid' => $userID));

			if ($st->fetch())
			{
				$dup = true;
				$pdo->rollBack();
			}
			else
			{
				/* added_at is MELBOURNE LOCAL (D8): global.php sets
				/* Australia/Melbourne as the default zone, so date() is local. */
				$st = $pdo->prepare(
					'INSERT INTO goat_paid_elsewhere'
					. ' (user_id, paid_by, note, added_by, added_at)'
					. ' VALUES (:uid, :paid_by, :note, :by, :at)');
				$st->execute(array(
					':uid'     => $userID,
					':paid_by' => $paidBy,
					':note'    => $note,
					':by'      => $sessionUser,
					':at'      => date('Y-m-d H:i:s')
				));

				$newID = (int) $pdo->lastInsertId();

				$pdo->commit();
			}
		}
		catch (Exception $e)
		{
			if ($pdo->inTransaction())
				$pdo->rollBack();

			spe_query_failed('add', $e);
		}

		if ($dup)
		{
			spe_bad('That person is already on the paid-elsewhere list');
		}

		$out = array('entry' => spe_read_back($pdo, $newID));
	}

	/* ===================== REMOVE ===================== */

	else
	{
		$id = isset($body['id']) ? (int) $body['id'] : 0;

		if ($id <= 0)
		{
			spe_bad('No entry was named');
		}

		try
		{
			$st = $pdo->prepare(
				'SELECT id, removed_at FROM goat_paid_elsewhere WHERE id = :id LIMIT 1');
			$st->execute(array(':id' => $id));
			$row = $st->fetch();
		}
		catch (Exception $e)
		{
			spe_query_failed('remove_lookup', $e);
		}

		if (!$row)
		{
			spe_fail(404, 'Not Found', array('error' => 'That entry was not found'));
		}

		if ($row['removed_at'] !== null)
		{
			spe_fail(409, 'Conflict', array('error' => 'That entry has already been removed'));
		}

		try
		{
			$st = $pdo->prepare(
				'UPDATE goat_paid_elsewhere'
				. ' SET removed_by = :by, removed_at = :at'
				. ' WHERE id = :id AND removed_at IS NULL');
			$st->execute(array(':by' => $sessionUser, ':at' => date('Y-m-d H:i:s'),
			                   ':id' => $id));
		}
		catch (Exception $e)
		{
			spe_query_failed('remove', $e);
		}

		/* The read-back is the proof, never rowCount(). */
		$entry = spe_read_back($pdo, $id);

		if ($entry['removed_at'] === null)
		{
			error_log('set-paid-elsewhere: row ' . $id . ' still active after remove');
			spe_fail(500, 'Internal Server Error',
				array('error' => 'The paid-elsewhere write failed', 'query' => 'remove'));
		}

		$out = array('entry' => $entry);
	}

	/* ---- one response, assembled, then echoed ---- */

	$out['ok'] = true;

	$bodyOut = json_encode($out);

	if ($bodyOut === false)
	{
		error_log('set-paid-elsewhere: json_encode failed');
		spe_fail(500, 'Internal Server Error',
			array('error' => 'The paid-elsewhere write failed', 'query' => 'encode'));
	}

	echo $bodyOut;

?>
