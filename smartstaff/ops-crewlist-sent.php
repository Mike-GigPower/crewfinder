<?php

	/*
	/* Records that crew lists were sent, or takes one of those marks back, for the
	/* web GOAT's server. Read ops-write-lib.php first. GOAT 27 project doc:
	/* DESIGN-web-crew-lists.
	/*
	/* POST {"action": "mark", "booking_id": 12380, "calls": [
	/*        {"call_id": 40446, "crew_ids": [9734], "start_date": 1799758800,
	/*         "start_time": "08:00:00", "est_length": 4.5}]}
	/*   What was ON THE LIST, not what is stored now: if somebody dropped out in
	/*   between, the call should read as changed at once. crew_ids are the CONFIRMED
	/*   people, GOAT_OPS_PLACEHOLDER too although no list prints him, because
	/*   crewlist-sent-lib.php compares them with everybody confirmed on the call.
	/* POST {"action": "undo", "booking_id": 12380, "call_id": 40446, "sent_at": 1798600000}
	/*   sent_at: the mark the person saw. Never takes back a newer one.
	/*
	/* 200 {"ok":true,"saved":true,"booking_id":1,"call_ids":[...]}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 cancelled | changed (undo: there is a newer mark, or none)
	/* 500 without "saved": it may have been done. SENDING THE SAME REQUEST AGAIN
	/*     finishes it, and never marks a call twice.
	/*
	/* The same rows as mark-crewlist-sent.php and undo-crewlist-sent.php write;
	/* change both or neither. All the calls must be on the one booking.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	define('GOAT_CS_MAX', 200);

	function goat_cls_id($v)
	{
		return is_int($v) && $v > 0;
	}

	/* One call as it is stored, or null when it isn't one. */
	function goat_cls_row($c)
	{
		if (!is_array($c) || count($c) !== 5 || !isset($c['call_id'], $c['crew_ids'], $c['start_date'], $c['start_time'], $c['est_length'])
		    || !goat_cls_id($c['call_id']) || !goat_cls_id($c['start_date']) || !is_array($c['crew_ids']) || count($c['crew_ids']) > 2000
		    || !is_string($c['start_time']) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $c['start_time'])
		    || (!is_int($c['est_length']) && !is_float($c['est_length'])) || $c['est_length'] < 0 || $c['est_length'] > 9999.99)
			return null;

		$crew = array();

		foreach ($c['crew_ids'] as $id)
		{
			if (!goat_cls_id($id))
				return null;

			$crew[$id] = true;
		}

		$crew = array_keys($crew);
		sort($crew, SORT_NUMERIC);

		return array('call_id' => $c['call_id'], 'crew_ids' => implode(',', $crew), 'start_date' => $c['start_date'],
		             'start_time' => $c['start_time'], 'est_length' => sprintf('%.2f', round((float) $c['est_length'], 2)));
	}

	$caller    = goat_ops_write_caller();
	$body      = goat_ops_body();
	$action    = isset($body['action']) ? $body['action'] : '';
	$bookingID = isset($body['booking_id']) ? $body['booking_id'] : 0;
	$rows      = array();   /* call id => row */
	$good      = goat_cls_id($bookingID);

	if ($action === 'mark')
	{
		$calls = isset($body['calls']) ? $body['calls'] : null;
		$good  = $good && count($body) === 3 && is_array($calls) && count($calls) > 0 && count($calls) <= GOAT_CS_MAX;

		foreach ($good ? $calls : array() as $c)
		{
			$row = goat_cls_row($c);

			if ($row === null || isset($rows[$row['call_id']]))
			{
				$good = false;
				break;
			}

			$rows[$row['call_id']] = $row;
		}
	}
	else
		$good = $good && $action === 'undo' && count($body) === 4 && isset($body['call_id'], $body['sent_at'])
		        && goat_cls_id($body['call_id']) && goat_cls_id($body['sent_at']);

	if (!$good)
		goat_ops_refuse(400, 'body', 'action, booking_id and what it needs required');

	ksort($rows);

	$ids   = ($action === 'mark') ? array_keys($rows) : array($body['call_id']);
	$after = json_encode($action === 'mark' ? array_values($rows) : array('call_id' => $body['call_id'], 'sent_at' => $body['sent_at']));
	$log   = 'crewlist.' . $action;
	$pdo   = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$done = json_encode(array('ok' => true, 'saved' => true, 'booking_id' => $bookingID, 'call_ids' => $ids));

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $log, $bookingID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if ($seen !== null && $seen['state'] === 'done')
			die($done);

		if ($seen !== null)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = json_decode((string) $q->fetchColumn(), true);
		}
		else if ($action === 'mark')
		{
			$q = $pdo->prepare('SELECT id, cancelled_at FROM calls WHERE bookingID = ? AND id IN (' . implode(',', $ids) . ')');
			$q->execute(array($bookingID));
			$found = $q->fetchAll(PDO::FETCH_ASSOC);

			if (count($found) !== count($ids))
				goat_ops_refuse(404, 'missing', 'A call is no longer on this booking');

			foreach ($found as $c)
				if ($c['cancelled_at'] !== null)
					goat_ops_refuse(409, 'cancelled', 'A call has been stood down');

			$was = array('at' => time());
		}
		else
		{
			$q = $pdo->prepare('SELECT id, sent_at FROM call_crewlist_sent WHERE callID = ? AND bookingID = ? AND undone_at IS NULL ORDER BY id DESC LIMIT 1');
			$q->execute(array($body['call_id'], $bookingID));
			$mark = $q->fetch(PDO::FETCH_ASSOC);

			if ($mark === false || (int) $mark['sent_at'] !== $body['sent_at'])
				goat_ops_refuse(409, 'changed', 'This mark has already been taken back, or there is a newer one');

			$was = array('id' => (int) $mark['id']);
		}

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, $log, $bookingID, json_encode($was), $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crewlist-sent: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if ($action === 'undo')
		{
			$q = $pdo->prepare('UPDATE call_crewlist_sent SET undone_at = ?, undone_by = ? WHERE id = ? AND undone_at IS NULL');
			$q->execute(array(time(), $caller['user'], $was['id']));

			/* 0 rows: somebody else took the same mark back first, which is what was asked. */
		}
		else
		{
			/* Marks this request already made, if an earlier try stopped part way. */
			$mine = $pdo->prepare('SELECT callID, crew_ids, start_date, start_time, est_length FROM call_crewlist_sent
			                        WHERE bookingID = ? AND sent_by = ? AND sent_at = ? AND callID IN (' . implode(',', $ids) . ')');
			$args = array($bookingID, $caller['user'], $was['at']);
			$mine->execute($args);

			$todo = $rows;

			foreach ($mine->fetchAll(PDO::FETCH_ASSOC) as $m)
				unset($todo[(int) $m['callID']]);

			$values = array();

			foreach ($todo as $r)
				array_push($values, $r['call_id'], $bookingID, $r['crew_ids'], $r['start_date'], $r['start_time'], $r['est_length'], $caller['user'], $was['at']);

			if (count($todo) > 0)
			{
				$q = $pdo->prepare('INSERT INTO call_crewlist_sent (callID, bookingID, crew_ids, start_date, start_time, est_length, sent_by, sent_at)
				                    VALUES ' . implode(', ', array_fill(0, count($todo), '(?, ?, ?, ?, ?, ?, ?, ?)')));
				$q->execute($values);
			}

			$mine->execute($args);
			$right = 0;

			foreach ($mine->fetchAll(PDO::FETCH_ASSOC) as $m)
			{
				$r = $rows[(int) $m['callID']];

				if ($m['crew_ids'] === $r['crew_ids'] && (int) $m['start_date'] === $r['start_date'] && $m['start_time'] === $r['start_time']
				    && abs($m['est_length'] - $r['est_length']) < 0.005)
					$right++;
			}

			if ($right !== count($rows))
				throw new PDOException('stored differently');
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crewlist-sent: booking ' . $bookingID . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while saving the marks');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $done;

?>