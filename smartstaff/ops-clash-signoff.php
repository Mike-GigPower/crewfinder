<?php

	/*
	/* Signing off a rest or travel warning about one crew member and two of their calls, or taking
	/* the sign-off back, for the web GOAT's Planner. Read ops-write-lib.php first. GOAT 27 project
	/* doc: DESIGN-web-clash-sign-off.
	/*
	/* POST, JSON.
	/*   {"kind": "sign", "user_id": 5925, "call_a": 38201, "call_b": 38202, "rule": 2,
	/*    "fingerprint": "40 hex", "note": ""}
	/*      rule: 2 (rest after a long shift) or 3 (time to change venue). An overlap has to be
	/*      fixed, and the 24-hour limit isn't about a pair, so neither can be signed off.
	/*      fingerprint: get-booked-crew-bulk.php's times for both, as ack-clash.php makes it
	/*   {"kind": "undo", "user_id": ..., "call_a": ..., "call_b": ..., "rule": ..., "at": 1798800000}
	/*      at: acked_at of the sign-off the person was looking at
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing (not confirmed on both calls)   409 times (a call has moved since)
	/*   409 signed (somebody has, already)   409 changed (undo: it's a newer one)   422 long | characters
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE SAME ROWS AND RULES AS ack-clash.php, which the desktop uses. Change both or neither. One
	/* difference: that one writes over somebody else's sign-off, and this one doesn't.
	/*
	/* THE LOG says who, whose, which calls and which rule, and never the note.
	/*
	/* call_clash_ack is MyISAM, so a transaction does nothing for it: each change is ONE statement.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$caller = goat_ops_write_caller();
	$what   = goat_ops_body();
	$sign   = isset($what['kind']) && $what['kind'] === 'sign';
	$fields = $sign ? array('fingerprint', 'note') : array('at');

	if ((!$sign && (!isset($what['kind']) || $what['kind'] !== 'undo')) || count($what) !== count($fields) + 5)
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	foreach (array('user_id', 'call_a', 'call_b', 'rule') as $f)
		if (!isset($what[$f]) || !is_int($what[$f]) || $what[$f] < 1)
			goat_ops_refuse(400, 'body', $f . ' is not right');

	if ($what['call_a'] === $what['call_b'] || ($what['rule'] !== 2 && $what['rule'] !== 3))
		goat_ops_refuse(400, 'body', 'Only rule 2 or 3, about two calls, can be signed off');
	if ($sign && (!isset($what['fingerprint']) || !is_string($what['fingerprint']) || !preg_match('/^[0-9a-f]{40}\z/', $what['fingerprint']) || !isset($what['note']) || !is_string($what['note'])))
		goat_ops_refuse(400, 'body', 'fingerprint or note is not right');
	if (!$sign && (!isset($what['at']) || !is_int($what['at']) || $what['at'] < 1))
		goat_ops_refuse(400, 'body', 'at is not right');

	$user = $what['user_id'];
	$rule = $what['rule'];
	$lo   = min($what['call_a'], $what['call_b']);
	$hi   = max($what['call_a'], $what['call_b']);
	$key  = array($user, $lo, $hi, $rule);
	$note = $sign ? trim($what['note']) : '';

	if (!preg_match('/^.{0,255}\z/su', $note))
		goat_ops_refuse(422, 'long', 'The note is longer than 255 characters');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$action = $sign ? 'clash.sign' : 'clash.undo';
	$after  = json_encode(array('calls' => array($lo, $hi), 'rule' => $rule, 'mark' => hash('sha256', $caller['request'] . json_encode($what))));
	$seen   = null;

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $action, $user, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This was already refused');

		/* Two people on the same warning go one after the other. Let go when this ends. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 10)');
		$q->execute(array('goat_clash_' . implode('_', $key)));
		$q->closeCursor();

		$q = $pdo->prepare('SELECT fingerprint, acked_at, acked_by, note FROM call_clash_ack WHERE userID = ? AND callID_a = ? AND callID_b = ? AND rule_no = ?');
		$q->execute($key);
		$row = $q->fetch(PDO::FETCH_ASSOC);

		$code = '';
		$why  = '';
		$done = false;   /* it's as they want it already */

		if ($sign)
		{
			/* The times as get-booked-crew-bulk.php sends them, so both make the same fingerprint. */
			$q = $pdo->prepare('SELECT cal.start AS a, cal.end AS b FROM calendars cal WHERE cal.type = 2 AND cal.user = ? AND cal.call = ? LIMIT 1');
			$canon = $user;

			foreach (array($lo, $hi) as $call)
			{
				$q->execute(array($user, $call));
				$shift = $q->fetch(PDO::FETCH_ASSOC);
				$q->closeCursor();

				if ($shift === false)
				{
					$code = 'missing';
					$why  = 'They are not confirmed on both calls now';
					break;
				}

				$canon .= '|' . $call . '|' . date('Y-m-d\TH:i:s', strtotime($shift['a'])) . '|' . date('Y-m-d\TH:i:s', strtotime($shift['b']));
			}

			if ($code === '' && sha1($canon . '|' . $rule) !== $what['fingerprint'])
			{
				$code = 'times';
				$why  = 'One of the calls has moved since this was read';
			}

			/* One whose times have moved since has lapsed, and is written over. */
			if ($code === '' && $row !== false && $row['fingerprint'] === $what['fingerprint'])
			{
				$done = $seen !== null && (int) $row['acked_by'] === $caller['user'] && (string) $row['note'] === $note;

				if (!$done)
				{
					$code = 'signed';
					$why  = 'Somebody has signed this off already';
				}
			}
		}
		else
		{
			$done = $row === false;

			if (!$done && (int) $row['acked_at'] !== $what['at'])
			{
				$code = 'changed';
				$why  = 'It has been signed off again since this was read';
			}
		}

		if ($code !== '')
		{
			if ($seen !== null)
				goat_ops_log_end($pdo, $caller, 'refused');

			goat_ops_refuse($code === 'missing' ? 404 : 409, $code, $why);
		}

		if ($note !== '')
			goat_ops_fits($pdo, 'call_clash_ack', 'note', $note, 'The note');

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, $action, $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-clash-signoff: before saving, ' . $e->getCode());

		if ($seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not read, check or log this');
	}

	try
	{
		if (!$done && $sign)
		{
			$q = $pdo->prepare('INSERT INTO call_clash_ack (userID, callID_a, callID_b, rule_no, fingerprint, acked_at, acked_by, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
			                    ON DUPLICATE KEY UPDATE fingerprint = VALUES(fingerprint), acked_at = VALUES(acked_at), acked_by = VALUES(acked_by), note = VALUES(note)');
			$q->execute(array_merge($key, array($what['fingerprint'], time(), $caller['user'], $note === '' ? null : $note)));
		}

		if (!$done && !$sign)
		{
			$q = $pdo->prepare('DELETE FROM call_clash_ack WHERE userID = ? AND callID_a = ? AND callID_b = ? AND rule_no = ? AND acked_at = ?');
			$q->execute(array_merge($key, array($what['at'])));
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-clash-signoff: ' . $action . ' for ' . $user . ', ' . $e->getCode());   /* a message can repeat the note */
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
