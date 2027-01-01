<?php

	/*
	/* Puts somebody on the Paid elsewhere list for the web GOAT, or takes them off: crew
	/* who work our calls and are paid by another company. Read ops-write-lib.php first.
	/* GOAT 27 project doc: DESIGN-web-accounting, section 14.
	/*
	/* THE RULES ARE THE DESKTOP'S: set-paid-elsewhere.php. Change both or neither.
	/*   anyone with Payroll may, and nobody else: accounting-access-lib.php decides
	/*   one live entry each. A new company is a remove and an add, so the list shows both
	/*   a removed entry stays, with who removed it and when
	/*
	/* POST {"action": "add", "user_id": 5925, "paid_by": "Sample Co", "note": ""}
	/*      {"action": "remove", "user_id": 5925, "entry_id": 12}
	/*
	/* 200 {"ok":true,"saved":true,"id":12}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 payroll   404 person | entry   409 already | removed | busy
	/*   422 company | note | line | characters | long
	/* 500 without "saved": it may have been changed. The SAME request again is safe.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('accounting-access-lib.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$caller = goat_ops_write_caller();

	try
	{
		$areas = goat_accounting_areas_for($caller['user']);
	}
	catch (Exception $e)
	{
		error_log('ops-paid-elsewhere: areas, ' . $e->getCode());
		goat_ops_refuse(503, 'database', 'Accounting access could not be checked');
	}

	if (!in_array('payroll', $areas, true))
		goat_ops_refuse(403, 'payroll', 'This person does not have Payroll');

	$body = goat_ops_body();
	$add  = isset($body['action']) && $body['action'] === 'add';
	$want = $add ? array('action', 'user_id', 'paid_by', 'note') : array('action', 'user_id', 'entry_id');

	if (count($body) !== count($want) || count(array_diff($want, array_keys($body))) > 0
	    || (!$add && $body['action'] !== 'remove') || !is_int($body['user_id']) || $body['user_id'] <= 0
	    || ($add ? (!is_string($body['paid_by']) || !is_string($body['note'])) : (!is_int($body['entry_id']) || $body['entry_id'] <= 0)))
		goat_ops_refuse(400, 'body', 'action, user_id and its fields required');

	$userID = $body['user_id'];
	$words  = array('paid_by' => $add ? trim($body['paid_by']) : '', 'note' => $add ? trim($body['note']) : '');

	foreach ($words as $w)
		if (preg_match('/[\x00-\x1f<>]/', $w))
			goat_ops_refuse(422, 'line', 'One line each, without < or >');

	/* Characters, not bytes, and without mb_strlen(): mbstring isn't on every server. */
	if ($add && ($words['paid_by'] === '' || preg_match_all('/./su', $words['paid_by']) > 40))
		goat_ops_refuse(422, 'company', 'The company needs 1 to 40 characters');
	if (preg_match_all('/./su', $words['note']) > 200)
		goat_ops_refuse(422, 'note', 'The note has at most 200 characters');

	$action = 'paid_elsewhere.' . ($add ? 'add' : 'remove');
	$after  = json_encode($add ? $words : array('entry_id' => $body['entry_id']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		/* One change at a time for each person, so two clicks can't make two entries. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_paid_elsewhere_' . $userID));

		$got  = ((string) $q->fetchColumn() === '1');
		$seen = goat_ops_seen($pdo, $caller, $action, $userID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if (!$got && $seen !== null)
			goat_ops_unknown('The same change is already being made');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'This person\'s entry is being changed right now');

		$q = $pdo->prepare('SELECT id, paid_by, note, added_by, added_at FROM goat_paid_elsewhere
		                     WHERE user_id = ? AND removed_at IS NULL ORDER BY id DESC LIMIT 1');
		$q->execute(array($userID));
		$live = $q->fetch(PDO::FETCH_ASSOC);

		/*
		/* Sent before. The change is one statement, so the list itself says whether it was
		/* made: an entry by this person with these words, or this entry gone.
		*/
		if ($seen !== null)
		{
			$made = $add
				? ($live !== false && (int) $live['added_by'] === $caller['user'] && $live['paid_by'] === $words['paid_by'] && (string) $live['note'] === $words['note'])
				: ($live === false || (int) $live['id'] !== $body['entry_id']);

			if ($made)
			{
				goat_ops_log_end($pdo, $caller, 'done');
				die(json_encode(array('ok' => true, 'saved' => true, 'id' => $add ? (int) $live['id'] : $body['entry_id'])));
			}

			/* Made, and since undone by somebody. Doing it again would undo them. */
			if ($seen['state'] === 'done')
				goat_ops_refuse(409, 'changed', 'This was done, and has been changed since');
		}

		if ($add)
		{
			$q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
			$q->execute(array($userID));

			if ((int) $q->fetchColumn() === 0)
				goat_ops_refuse(404, 'person', 'SmartStaff has nobody with that number');
			if ($live !== false)
				goat_ops_refuse(409, 'already', 'That person is already on the list');

			goat_ops_fits($pdo, 'goat_paid_elsewhere', 'paid_by', $words['paid_by'], 'The company');
			goat_ops_fits($pdo, 'goat_paid_elsewhere', 'note', $words['note'], 'The note');
		}
		else if ($live === false || (int) $live['id'] !== $body['entry_id'])
		{
			$q = $pdo->prepare('SELECT COUNT(*) FROM goat_paid_elsewhere WHERE id = ? AND user_id = ?');
			$q->execute(array($body['entry_id'], $userID));

			if ((int) $q->fetchColumn() === 0)
				goat_ops_refuse(404, 'entry', 'That entry was not found');

			goat_ops_refuse(409, 'removed', 'That entry has already been removed');
		}

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, $action, $userID, $live === false ? '' : json_encode($live, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-paid-elsewhere: before saving, ' . $e->getCode());

		if (isset($seen) && $seen !== null)
			goat_ops_unknown('SmartStaff could not check this');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	try
	{
		$now = date('Y-m-d H:i:s');

		if ($add)
		{
			$q = $pdo->prepare('INSERT INTO goat_paid_elsewhere (user_id, paid_by, note, added_by, added_at) VALUES (?, ?, ?, ?, ?)');
			$q->execute(array($userID, $words['paid_by'], $words['note'] === '' ? null : $words['note'], $caller['user'], $now));
			$id = (int) $pdo->lastInsertId();
		}
		else
		{
			$id = $body['entry_id'];
			$q  = $pdo->prepare('UPDATE goat_paid_elsewhere SET removed_by = ?, removed_at = ? WHERE id = ? AND user_id = ? AND removed_at IS NULL');
			$q->execute(array($caller['user'], $now, $id, $userID));
		}

		$q = $pdo->prepare('SELECT user_id, paid_by, note, added_by, removed_by FROM goat_paid_elsewhere WHERE id = ?');
		$q->execute(array($id));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		if ($row === false || ($add
			? ($row['paid_by'] !== $words['paid_by'] || (string) $row['note'] !== $words['note'] || $row['removed_by'] !== null)
			: (int) $row['removed_by'] !== $caller['user']))
			throw new PDOException('stored differently');
	}
	catch (PDOException $e)
	{
		error_log('ops-paid-elsewhere: ' . $action . ', ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while changing the list');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode(array('ok' => true, 'saved' => true, 'id' => $id));

?>
