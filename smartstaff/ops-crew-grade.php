<?php

	/*
	/* Changes a crew member's pay grade for the web GOAT's server, and moves their
	/* rows on the calls chosen. Read ops-write-lib.php first. GOAT 27 project doc:
	/* DESIGN-web-pay-grade.
	/*
	/* THE RULES ARE THE DESKTOP'S: grade-ladder-lib.php decides the three grades, which
	/* rows qualify, what each becomes and its rates. The order is
	/* apply-grade-change.php's too: rows first, the person LAST. Change both or neither.
	/*
	/* POST {"user_id": 5925, "from": 10, "to": 26, "wef": "2026-12-29", "call_ids": [40446]}
	/*   from      the grade the person was on when the page was read
	/*   to        10, 26 or 25. The same as from is fine when there are calls to move
	/*   wef       from the start of this pay week to today, Melbourne
	/*   call_ids  only these are looked at. One that no longer qualifies is left alone
	/*             and listed in "left"
	/*
	/* 200 {"ok":true,"saved":true,"id":5925,"moved":[{"call_id":40446,"from":10,"to":26}],
	/*      "left":[{"call_id":1,"why":"locked"}],"ein":5925,
	/*      "log":[{"call_id":40446,"from_grade":10,"to_grade":26,"action":"updated","reason":null}]}
	/*     why: locked | before | target (already on it) | gone | other
	/*     ein: null when they have none. Employment Hero is matched on it
	/*     log: every call the change moved or passed over, as THE GOAT's own log lists them
	/*          (updated | kept | skipped | before_wef | locked). The same on a second try
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew   404 missing   409 busy | changed   422 grade | wef   500 ladder
	/* 500 without "saved": some of it may have been saved. Sending the SAME request
	/* again finishes it.
	/*
	/* Employment Hero and Crew Hub's grade log are the web GOAT's job, afterwards.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('grade-ladder-lib.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = 'crew.grade';

	$userID = isset($body['user_id']) ? $body['user_id'] : null;
	$from   = isset($body['from']) ? $body['from'] : null;
	$to     = isset($body['to']) ? $body['to'] : null;
	$wef    = isset($body['wef']) ? $body['wef'] : null;
	$ids    = isset($body['call_ids']) ? $body['call_ids'] : null;
	$good   = count($body) === 5 && is_int($userID) && $userID > 0 && is_int($from) && $from >= 0 && is_int($to)
	          && is_string($wef) && is_array($ids) && count($ids) <= 500;

	foreach ($good ? $ids : array() as $id)
		$good = $good && is_int($id) && $id > 0;

	if (!$good || count(array_unique($ids)) !== count($ids) || ($from === $to && count($ids) === 0))
		goat_ops_refuse(400, 'body', 'user_id, from, to, wef and call_ids required');
	if (!in_array($to, goat_grade_ladder(), true))
		goat_ops_refuse(422, 'grade', 'That is not one of the three crew grades');
	if (!goat_valid_iso_date($wef) || !preg_match('/^[0-9-]{10}\z/', $wef))
		goat_ops_refuse(422, 'wef', 'A real start date is required');

	sort($ids);

	$after = json_encode(array('from' => $from, 'to' => $to, 'wef' => $wef, 'call_ids' => $ids));
	$pdo   = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* call id => grade, for the chosen calls this person is on. */
	$grades = function () use ($pdo, $userID, $ids)
	{
		if (count($ids) === 0)
			return array();

		$out = array();
		$q   = $pdo->prepare('SELECT callID, callpaygradeID FROM call_crew_map WHERE userID = ? AND callID IN (' . implode(',', $ids) . ')');
		$q->execute(array($userID));

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
			$out[(int) $r['callID']] = (int) $r['callpaygradeID'];

		return $out;
	};

	try
	{
		$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_crew_grade_' . $userID));

		$got  = ((string) $q->fetchColumn() === '1');
		$seen = goat_ops_seen($pdo, $caller, $action, $userID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if (!$got && $seen !== null)
			goat_ops_unknown('This person\'s pay grade is being changed right now');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'This person\'s pay grade is being changed right now');

		$ladder = goat_grade_ladder_map($pdo);

		if (!$ladder['ok'])
		{
			error_log('ops-crew-grade: ' . $ladder['error']);

			if ($seen !== null)
				goat_ops_unknown('SmartStaff\'s pay grades are not set up as expected');

			goat_ops_refuse(500, 'ladder', 'SmartStaff\'s pay grades are not set up as expected');
		}

		$map = $ladder['map'];

		$q = $pdo->prepare('SELECT paygradeID, usergroupID, ein FROM users WHERE id = ?');
		$q->execute(array($userID));
		$person = $q->fetch(PDO::FETCH_ASSOC);

		if ($seen === null)
		{
			if ($person === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');
			if ((int) $person['usergroupID'] !== 3 || $userID === GOAT_OPS_PLACEHOLDER)
				goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');
			if ((int) $person['paygradeID'] !== $from)
				goat_ops_refuse(409, 'changed', 'Their pay grade has changed since it was read');

			$today = goat_today_iso();

			if ($wef < goat_pay_period_start($today) || $wef > $today)
				goat_ops_refuse(422, 'wef', 'The start date must be from the start of this pay week to today');

			/* What each row was, and what was wrong with any that can't move: kept so
			/* that a second try can still say what the first one did. */
			$split = goat_grade_change_rows($pdo, $userID, $to, $wef, $map, $ids);
			$was   = array('grade' => $from, 'move' => array(), 'left' => array(), 'list' => array());

			foreach ($split['rows'] as $r)
				$was['move'][$r['call_id']] = $r['from_grade'];
			foreach ($split['locked'] as $r)
				$was['left'][$r['call_id']] = 'locked';
			foreach ($split['before_wef'] as $r)
				$was['left'][$r['call_id']] = 'before';

			$have = $grades();

			foreach ($ids as $id)
			{
				if (isset($was['move'][$id]) || isset($was['left'][$id]))
					continue;

				$was['left'][$id] = !isset($have[$id]) ? 'gone' : (goat_grade_target($have[$id], $to, $map) === $have[$id] ? 'target' : 'other');
			}

			if ($from === $to && count($was['move']) === 0)
				goat_ops_refuse(409, 'changed', 'None of those calls can be moved any more');

			/* Every call the change touches or passes over, for Crew Hub's grade log. Kept
			/* here so that a second try gives exactly the same list. */
			foreach (goat_grade_change_rows($pdo, $userID, $to, $wef, $map, null) as $kind => $list)
				foreach ($list as $r)
					$was['list'][] = array($r['call_id'], $r['from_grade'], $kind);

			goat_ops_log_start($pdo, $caller, $action, $userID, json_encode($was), $after);
		}
		else
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = json_decode((string) $q->fetchColumn(), true);

			if ($person === false || !is_array($was) || ($seen['state'] === 'started'
			    && (int) $person['paygradeID'] !== $from && (int) $person['paygradeID'] !== $to))
				goat_ops_unknown('Their pay grade has changed since the first try');
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-grade: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if ($seen === null || $seen['state'] === 'started')
		{
			/* As apply-grade-change.php: the grade and all four rates together, bound as
			/* the strings read from paygrades. call_locked is asked again here, which the
			/* desktop doesn't do: a call can be locked while this page is open. */
			$q = $pdo->prepare('UPDATE call_crew_map
			                       SET callpaygradeID = ?, callrate = ?, callrate_night = ?, callchargeout = ?, callchargeout_night = ?
			                     WHERE callID = ? AND userID = ? AND callpaygradeID = ?
			                       AND status IN (' . implode(',', array_map('intval', goat_grade_change_statuses())) . ')
			                       AND EXISTS (SELECT 1 FROM calls c WHERE c.id = call_crew_map.callID AND c.call_locked <> 1)');

			foreach ($was['move'] as $id => $old)
			{
				$new = goat_grade_target($old, $to, $map);
				$g   = $map[$new];
				$q->execute(array($new, $g['rate'], $g['night_rate'], $g['co_rate'], $g['night_co_rate'], $id, $userID, $old));
			}

			if ($from !== $to)
			{
				$q = $pdo->prepare('UPDATE users SET paygradeID = ? WHERE id = ? AND usergroupID = 3 AND paygradeID = ?');
				$q->execute(array($to, $userID, $from));

				$q = $pdo->prepare('SELECT paygradeID FROM users WHERE id = ?');
				$q->execute(array($userID));

				if ((int) $q->fetchColumn() !== $to)
					goat_ops_unknown('The calls were moved, but their pay grade changed at the same moment');
			}
		}

		/* What became of each, from the rows themselves. */
		$have  = $grades();
		$moved = array();
		$left  = array();

		foreach ($was['move'] as $id => $old)
		{
			$new = goat_grade_target($old, $to, $map);

			if (isset($have[$id]) && $have[$id] === $new)
				$moved[] = array('call_id' => (int) $id, 'from' => (int) $old, 'to' => $new);
			else
				$left[] = array('call_id' => (int) $id, 'why' => isset($have[$id]) ? 'other' : 'gone');
		}

		foreach ($was['left'] as $id => $why)
			$left[] = array('call_id' => (int) $id, 'why' => $why);

		/* As THE GOAT logs a change: one row for each call, and what became of it. */
		$became = array();

		foreach ($moved as $r)
			$became[$r['call_id']] = array('updated', null);
		foreach ($left as $r)
			$became[$r['call_id']] = array('skipped', $r['why']);

		$log = array();

		foreach (isset($was['list']) ? $was['list'] : array() as $r)
		{
			list($id, $old, $kind) = $r;
			$what  = $kind !== 'rows' ? array($kind, null) : (isset($became[$id]) ? $became[$id] : array('kept', null));
			$log[] = array('call_id' => $id, 'from_grade' => $old, 'to_grade' => goat_grade_target($old, $to, $map),
			               'action' => $what[0], 'reason' => $what[1]);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-grade: user ' . $userID . ', ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode(array('ok' => true, 'saved' => true, 'id' => $userID, 'moved' => $moved, 'left' => $left,
	                       'ein' => (int) $person['ein'] > 0 ? (int) $person['ein'] : null, 'log' => $log));

?>
