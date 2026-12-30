<?php

	/*
	/* Reads, saves and accepts the times on a call, for the web GOAT's server. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-enter-times.
	/*
	/* It writes what update-call-times.php, accept-call-times.php, reject-no-show.php and
	/* update-crew-status.php (to 8) write for the desktop. The hours are worked out by the
	/* web GOAT: this only checks that they make sense.
	/*
	/* POST {"action": "read", "call_id": 1}   CHANGES NOTHING
	/* 200 {"ok":true,"seen":"64 hex","call":{"id":1,"name":"...","booking_id":2,"booking":"...","venue":"...",
	/*        "date":"2027-01-13","start":"08:00","hours":4 or null,"accepted":false,"cancelled":false,
	/*        "pay":false,"charge":false,"started":true,"holiday":false,"holiday_next":false,"blocked":null or {"code":"...","error":"..."}},
	/*      "crew":[{"user_id":3,"name":"...","last":"...","state":"open|waiting|reported|placeholder|settled|no_show",
	/*        "on":"08:00","off":"12:00","break_day":30,"break_night":0,"grade":5,"usual_grade":5,"late":false,"note":"",
	/*        "sent":null or SENT}],
	/*      "extra":[SENT with "name"],"grades":[{"id":5,"name":"..."}]}
	/*   SENT  {"id":9,"no_show":false,"on":"07:55","off":"12:07","next_day":false,"note":"","by":"...","own":false,
	/*          "at":"2027-01-13T12:30:00","breaks":[{"start":"10:00","next_day":false,"mins":15}]}
	/*   state open: their times can be saved. waiting: promoted, hasn't accepted. reported: the crew
	/*     boss says no-show. settled: stood down, and times aren't kept for them.
	/*   on and off are "" when nothing is saved. grade 0 is none.
	/*   extra: times sent for somebody who isn't confirmed on the call.
	/*
	/* POST {"action": "save", "call_id": 1, "seen": "...", "accept": true, "rows": [
	/*        {"user_id":3,"on":"08:00","off":"12:00","break_day":30,"break_night":0,"grade":5,"late":false,"note":""}]}
	/*   One row for everybody who is "open", no more and no fewer. "" for both times takes them out.
	/* 200 {"ok":true,"saved":true,"accepted":true,"checked":false}
	/*   checked: a stood-down call's times are now marked as checked, as on the desktop.
	/* POST {"action": "no_show", "call_id": 1, "seen": "...", "user_id": 3}      open or reported -> no-show
	/* POST {"action": "worked", "call_id": 1, "seen": "...", "user_id": 3}       takes the crew boss's report away
	/* 200 {"ok":true,"saved":true}
	/*
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 locked | invoiced | paid | early | nobody | reported | waiting | state | busy | changed
	/*   422 blank | times | breaks | grade | characters | long
	/* 500 without "saved": some of it may have been saved. SENDING THE SAME REQUEST AGAIN finishes it.
	/*
	/* Unlike the desktop: all the rows or none; refused if anything changed since it was read; can't be
	/* accepted with somebody's times blank; not before the call has started, unless it was stood down.
	/* NEVER WRITES call_locked: that starts SmartStaff's accounting. No pay rate leaves here or is logged.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('callout.php');
	include_once('ops-call-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* "08:30:00" as "08:30". Both at midnight means nothing was saved, as goat_times_keyed(). */
	function goat_ct_clock($t)
	{
		return substr((string) $t, 0, 5);
	}

	function goat_ct_mins($t)
	{
		$p = explode(':', (string) $t);

		return count($p) < 2 ? 0 : (int) $p[0] * 60 + (int) $p[1];
	}

	/* Minutes in a day from "08:30", or null. */
	function goat_ct_read($t)
	{
		return (is_string($t) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]\z/', $t)) ? goat_ct_mins($t) : null;
	}

	/* What was sent and still stands: array(userID => row), and those sent for nobody we know under 'extra'. */
	function goat_ct_sent($pdo, $call)
	{
		$rows  = array();
		$later = array();
		$out   = array('people' => array(), 'extra' => array());
		$q     = $pdo->query('SELECT s.*, u.firstname, u.lastname, p.firstname AS p_first, p.lastname AS p_last FROM call_time_submissions s
		                        LEFT JOIN users u ON u.id = s.submitted_by LEFT JOIN users p ON p.id = s.userID
		                       WHERE s.voided = 0 AND s.callID = ' . (int) $call . ' ORDER BY s.id');

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s)
		{
			$rows[(int) $s['id']] = $s;
			$later[(int) $s['supersedes_id']] = true;
		}

		$breaks = array();

		if (count($rows) > 0)
		{
			$q = $pdo->query('SELECT * FROM call_time_submission_breaks WHERE submission_id IN (' . implode(',', array_keys($rows)) . ') ORDER BY seq, id');

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b)
				$breaks[(int) $b['submission_id']][] = array('start' => goat_ct_clock($b['start_time']), 'next_day' => (int) $b['start_next_day'] === 1, 'mins' => (int) $b['duration_mins']);
		}

		foreach ($rows as $id => $s)
		{
			$one = array('id' => $id, 'no_show' => (int) $s['no_show'] === 1, 'on' => goat_ct_clock($s['on_time']), 'off' => goat_ct_clock($s['off_time']),
			             'next_day' => (int) $s['off_next_day'] === 1, 'note' => goat_cc_plain($s['note']), 'by' => goat_cc_plain($s['firstname'] . ' ' . $s['lastname']),
			             'own' => isset($s['source']) && $s['source'] === 'self', 'at' => str_replace(' ', 'T', (string) $s['submitted_at']),
			             'breaks' => isset($breaks[$id]) ? $breaks[$id] : array());

			if (isset($later[$id]))
				continue;
			if ((int) $s['userID'] > 0)
				$out['people'][(int) $s['userID']] = $one + array('name' => goat_cc_plain($s['p_first'] . ' ' . $s['p_last']));
			else
				$out['extra'][] = $one + array('name' => goat_cc_plain($s['unbooked_name']));
		}

		return $out;
	}

	/* Everything about the call's times, or null if there is no such call. */
	function goat_ct_look($pdo, $call)
	{
		$info = goat_cc_calls($pdo, array($call));

		if (!isset($info[$call]))
			return null;

		$c     = $info[$call];
		$words = goat_cc_words();
		$no    = (int) $c['call_locked'] !== 0 ? 'locked' : ((int) $c['invoice_generated'] !== 0 || (int) $c['invoiceID'] > 0 ? 'invoiced' : ((int) $c['payslips_generated'] !== 0 ? 'paid' : ''));
		$down  = (int) $c['cancelled_at'] > 0;
		$sent  = goat_ct_sent($pdo, $call);
		$crew  = array();
		$raw   = array();
		$q     = $pdo->query('SELECT m.*, u.firstname, u.lastname, u.paygradeID AS usual, ' . goat_ccm_cancel_editable_sql('m', 'c') . ' AS keep,
		                             EXISTS (SELECT 1 FROM call_promo_ack p WHERE p.callID = m.callID AND p.userID = m.userID AND p.acked_at IS NULL) AS promoted
		                        FROM call_crew_map m JOIN calls c ON c.id = m.callID LEFT JOIN users u ON u.id = m.userID
		                       WHERE m.status IN (5, 8, 9) AND m.callID = ' . (int) $call . ' ORDER BY m.status, u.lastname, u.firstname, m.crewmapID');

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m)
		{
			$user   = (int) $m['userID'];
			$status = (int) $m['status'];
			$theirs = isset($sent['people'][$user]) ? $sent['people'][$user] : null;
			$raw[]  = array($user, $status, $m['on'], $m['off'], $m['break'], $m['break_night'], (int) $m['callpaygradeID'], (string) $m['late'], (string) $m['goat_note'], (int) $m['keep'], (int) $m['promoted']);

			if (isset($crew[$user]))   /* two rows for one place: the first one holds it */
				continue;

			if ($user === GOAT_OPS_PLACEHOLDER)
				$state = 'placeholder';
			else if ($status === 8)
				$state = 'no_show';
			else if ($status === 9)
				$state = (int) $m['keep'] === 1 ? 'open' : 'settled';
			else if ((int) $m['promoted'] === 1)
				$state = 'waiting';
			else
				$state = ($theirs !== null && $theirs['no_show']) ? 'reported' : 'open';

			$keyed = $m['on'] !== '00:00:00' || $m['off'] !== '00:00:00';
			$crew[$user] = array('user_id' => $user, 'name' => goat_cc_plain($m['firstname'] . ' ' . $m['lastname']), 'last' => goat_cc_plain($m['lastname']), 'state' => $state, 'status' => $status,
			                     'on' => $keyed ? goat_ct_clock($m['on']) : '', 'off' => $keyed ? goat_ct_clock($m['off']) : '', 'break_day' => goat_ct_mins($m['break']),
			                     'break_night' => goat_ct_mins($m['break_night']), 'grade' => (int) $m['callpaygradeID'], 'usual_grade' => (int) $m['usual'], 'late' => $m['late'] === '1',
			                     'note' => (string) $m['goat_note'], 'sent' => $theirs);
			unset($sent['people'][$user]);
		}

		foreach ($sent['people'] as $one)
			if (!$one['no_show'])
				$sent['extra'][] = $one;

		$ids = array();

		foreach ($crew as $p)
			$ids[] = $p['sent'] === null ? 0 : $p['sent']['id'];
		foreach ($sent['extra'] as $one)
			$ids[] = $one['id'];

		$seen = hash('sha256', json_encode(array($raw, $ids, $c['start_date'], $c['start_time'], $c['est_length'], (int) $c['times_filled'], (int) $c['cancelled_at'], $no)));

		return array('seen' => $seen, 'no' => $no === '' ? null : array('code' => $no, 'error' => $words[$no]), 'info' => $c, 'crew' => $crew, 'extra' => $sent['extra'],
		             'call' => array('id' => $call, 'name' => goat_cc_plain($c['call_name']), 'booking_id' => (int) $c['bookingID'], 'booking' => goat_cc_plain($c['booking']), 'venue' => goat_cc_plain($c['venue']),
		                             'date' => date('Y-m-d', (int) $c['start_date']), 'start' => goat_ct_clock($c['start_time']), 'hours' => (float) $c['est_length'] > 0 ? (float) $c['est_length'] : null,
		                             'accepted' => (int) $c['times_filled'] === 1, 'cancelled' => $down, 'pay' => $down && (int) $c['cancel_pay'] === 1, 'charge' => $down && (int) $c['cancel_charge'] === 1,
		                             'started' => $c['past'], 'holiday' => $c['is_pubhol'] === '1', 'holiday_next' => $c['is_pubhol_tomorrow'] === '1'));
	}

	/* The rows that were sent, checked one by one: array(userID => row), or null if they aren't rows at all. */
	function goat_ct_rows($rows)
	{
		$keys = array('user_id', 'on', 'off', 'break_day', 'break_night', 'grade', 'late', 'note');
		$out  = array();

		if (!is_array($rows) || count($rows) < 1 || count($rows) > 300 || $rows !== array_values($rows))
			return null;

		foreach ($rows as $r)
		{
			if (!is_array($r) || count($r) !== count($keys) || count(array_diff($keys, array_keys($r))) > 0)
				return null;
			if (!is_int($r['user_id']) || $r['user_id'] <= 0 || isset($out[$r['user_id']]) || !is_int($r['break_day']) || !is_int($r['break_night'])
			    || !is_int($r['grade']) || $r['grade'] < 0 || !is_bool($r['late']) || !is_string($r['note']) || !is_string($r['on']) || !is_string($r['off']))
				return null;

			$out[$r['user_id']] = $r;
		}

		ksort($out);

		return $out;
	}

	function goat_ct_hhmm($mins)
	{
		return sprintf('%02d:%02d:00', (int) floor($mins / 60), $mins % 60);
	}

	/* A row as it goes into call_crew_map, in the order of the UPDATE below. */
	function goat_ct_values($r)
	{
		return array($r['on'] === '' ? '00:00:00' : $r['on'] . ':00', $r['off'] === '' ? '00:00:00' : $r['off'] . ':00', goat_ct_hhmm($r['break_day']), goat_ct_hhmm($r['break_night']), $r['late'] ? '1' : '0', $r['note']);
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = isset($body['action']) ? $body['action'] : '';
	$call   = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
	$size   = array('read' => 2, 'save' => 5, 'no_show' => 4, 'worked' => 4);
	$fine   = is_string($action) && isset($size[$action]) && $call > 0 && count($body) === $size[$action];

	if ($fine && $action !== 'read')
		$fine = isset($body['seen']) && is_string($body['seen']) && preg_match('/^[0-9a-f]{64}\z/', $body['seen']);

	$rows   = ($fine && $action === 'save' && isset($body['rows'])) ? goat_ct_rows($body['rows']) : null;
	$accept = isset($body['accept']) && $body['accept'] === true;
	$user   = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;

	if ($fine && $action === 'save')
		$fine = $rows !== null && isset($body['accept']) && is_bool($body['accept']);
	else if ($fine && $action !== 'read')
		$fine = $user > 0;

	if (!$fine)
		goat_ops_refuse(400, 'body', 'action, call_id, and to change anything what was seen and the rows or the person, required');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_ct_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	try
	{
		$look = goat_ct_look($pdo, $call);

		if ($look === null)
			goat_ops_refuse(404, 'missing', 'Call not found');

		/* ---- read ---- */

		if ($action === 'read')
		{
			$crew   = array();
			$grades = array();

			foreach ($look['crew'] as $p)
			{
				unset($p['status']);
				$crew[] = $p;
			}

			foreach ($pdo->query('SELECT id, day_desc FROM paygrades ORDER BY `order`, id')->fetchAll(PDO::FETCH_ASSOC) as $g)
				$grades[] = array('id' => (int) $g['id'], 'name' => trim($g['day_desc']) === '' ? 'Grade ' . $g['id'] : goat_cc_plain($g['day_desc']));

			$out = json_encode(array('ok' => true, 'seen' => $look['seen'], 'call' => $look['call'] + array('blocked' => $look['no']), 'crew' => $crew, 'extra' => $look['extra'], 'grades' => $grades));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}

		/* ---- locks, then everything read again ---- */

		$log   = 'times.' . $action;
		$after = json_encode($action === 'save' ? array('seen' => $body['seen'], 'accept' => $accept, 'rows' => array_values($rows)) : array('seen' => $body['seen'], 'user' => $user));

		if ($after === false)
			goat_ops_refuse(400, 'body', 'The rows could not be read');

		$got  = goat_cc_lock($pdo, array($look['info']));
		$prev = goat_ops_seen($pdo, $caller, $log, $call, $after);

		if ($action === 'no_show')
			$got = goat_capacity_lock(5) && $got;

		if ($prev !== null && $prev['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		if ($prev !== null && $prev['state'] === 'done')
			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true) + ($action === 'save' ? array('accepted' => $look['call']['accepted'], 'checked' => false) : array())));

		$again = ($prev !== null);

		if (!$got)
			goat_ct_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$look = goat_ct_look($pdo, $call);

		if ($look === null)
			goat_ct_refuse(404, 'missing', 'Call not found');
		if ($look['no'] !== null)
			goat_ct_refuse(409, $look['no']['code'], $look['no']['error']);

		$names = array();

		foreach ($look['crew'] as $id => $p)
			$names[$id] = $p['name'];

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = json_decode((string) $q->fetchColumn(), true);
		}
		else if ($look['seen'] !== $body['seen'])
			goat_ops_refuse(409, 'changed', 'Somebody has changed this call or its times since you opened it');

		if ($action === 'save')
		{
			$open = array();

			foreach ($look['crew'] as $id => $p)
				if ($p['state'] === 'open')
					$open[$id] = $p;

			ksort($open);

			if (!$again)
			{
				if (count($open) === 0)
					goat_ops_refuse(409, 'nobody', 'Nobody on this call can have times entered');
				if (!$look['call']['cancelled'] && !$look['call']['started'])
					goat_ops_refuse(409, 'early', 'This call hasn\'t started yet');
			}

			if (array_keys($open) !== array_keys($rows))
				goat_ct_refuse(409, 'changed', 'The crew on this call have changed');

			$grades = array();

			foreach ($pdo->query('SELECT * FROM paygrades')->fetchAll(PDO::FETCH_ASSOC) as $g)
				$grades[(int) $g['id']] = $g;

			foreach ($rows as $id => $r)
			{
				$on    = goat_ct_read($r['on']);
				$off   = goat_ct_read($r['off']);
				$blank = $r['on'] === '' && $r['off'] === '';

				if (!$blank && ($on === null || $off === null || $on === $off))
					goat_ct_refuse(422, 'times', $names[$id] . ' needs a start and a finish that differ');
				if ($blank && $accept)
					goat_ct_refuse(422, 'blank', $names[$id] . ' has no times');
				if ($r['break_day'] < 0 || $r['break_night'] < 0 || ($blank ? $r['break_day'] + $r['break_night'] > 0 : $r['break_day'] + $r['break_night'] >= ($off - $on + 1440) % 1440))
					goat_ct_refuse(422, 'breaks', $names[$id] . '\'s breaks are longer than the shift');
				if ($r['grade'] === 0 ? (!$blank || $open[$id]['grade'] !== 0) : !isset($grades[$r['grade']]))
					goat_ct_refuse(422, 'grade', $names[$id] . ' needs a pay grade');
				if (!$again && $r['note'] !== $open[$id]['note'])
					goat_ops_fits($pdo, 'call_crew_map', 'goat_note', $r['note'], $names[$id] . '\'s note');
			}

			if ($accept)
				foreach ($look['crew'] as $p)
				{
					if ($p['state'] === 'reported')
						goat_ct_refuse(409, 'reported', $p['name'] . ' is reported as a no-show. Settle that first');
					if ($p['state'] === 'waiting')
						goat_ct_refuse(409, 'waiting', $p['name'] . ' was promoted and hasn\'t accepted yet');
				}

			$now = array();

			foreach ($open as $id => $p)
				$now[] = array($id, $p['on'], $p['off'], $p['break_day'], $p['break_night'], $p['grade'], $p['late'], $p['note']);

			if ($again)
			{
				/* Go on only while every row is as it was, or as this change makes it. */
				foreach ($now as $i => $n)
				{
					$r = $rows[$n[0]];

					if ($n !== $was['rows'][$i] && $n !== array($n[0], $r['on'], $r['off'], $r['break_day'], $r['break_night'], $r['grade'], $r['late'], $r['note']))
						goat_ct_refuse(409, 'changed', 'Somebody has changed these times meanwhile');
				}
			}
			else
				goat_ops_log_start($pdo, $caller, $log, $call, json_encode(array('accepted' => $look['call']['accepted'], 'rows' => $now)), $after);
		}
		else
		{
			$p    = isset($look['crew'][$user]) ? $look['crew'][$user] : null;
			$done = $again && $p !== null && ($action === 'no_show' ? $p['state'] === 'no_show' : ($p['sent'] === null || $p['sent']['id'] !== $was['sent']));

			if (!$done && ($p === null || ($p['state'] !== 'reported' && ($action === 'worked' || $p['state'] !== 'open')) || $p['status'] !== 5))
				goat_ct_refuse(409, 'state', $p === null ? 'This person isn\'t on the call' : ($action === 'worked' ? $p['name'] . ' isn\'t reported as a no-show' : $p['name'] . ' can\'t be made a no-show'));
			if ($action === 'no_show' && !$look['call']['started'])
				goat_ct_refuse(409, 'early', 'This call hasn\'t started yet');
			if (!$again)
				goat_ops_log_start($pdo, $caller, $log, $call, json_encode(array('status' => $p['status'], 'sent' => $p['sent'] === null ? 0 : $p['sent']['id'])), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-times: before saving, ' . $e->getCode());

		if ($action !== 'read' && ((string) $e->getCode() === '23000' || $again))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		$answer = array('ok' => true, 'saved' => true) + ($again ? array('repeat' => true) : array());

		if ($action === 'no_show')
		{
			if (!$done)
			{
				$q = $pdo->prepare('UPDATE call_crew_map SET status = 8 WHERE status = 5 AND callID = ? AND userID = ?');
				$q->execute(array($call, $user));
			}
		}
		else if ($action === 'worked')
		{
			if (!$done)
			{
				$q = $pdo->prepare('UPDATE call_time_submissions SET voided = 1 WHERE no_show = 1 AND callID = ? AND userID = ? AND id = ?');
				$q->execute(array($call, $user, $p['sent']['id']));
			}
		}
		else
		{
			/* The grade's rates go with it, as SmartStaff's own page writes them. */
			$put   = $pdo->prepare('UPDATE call_crew_map SET `on` = ?, `off` = ?, `break` = ?, break_night = ?, late = ?, goat_note = ? WHERE status = ? AND callID = ? AND userID = ?');
			$rate  = $pdo->prepare('UPDATE call_crew_map SET callpaygradeID = ?, callrate = ?, callrate_night = ?, callchargeout = ?, callchargeout_night = ? WHERE status = ? AND callID = ? AND userID = ?');
			$check = $pdo->prepare('SELECT `on`, `off`, `break`, break_night, late, goat_note, callpaygradeID FROM call_crew_map WHERE status = ? AND callID = ? AND userID = ?');

			foreach ($rows as $id => $r)
			{
				$at = array($open[$id]['status'], $call, $id);

				/* The grade first: hours are never there without it. */
				if ($r['grade'] !== 0)
				{
					$g = $grades[$r['grade']];
					$rate->execute(array_merge(array($r['grade'], $g['rate'], $g['night_rate'], $g['co_rate'], $g['night_co_rate']), $at));
				}

				$put->execute(array_merge(goat_ct_values($r), $at));
				$check->execute($at);
				$got = $check->fetch(PDO::FETCH_NUM);

				if ($got === false || array_map('strval', array_slice($got, 0, 6)) !== goat_ct_values($r) || (int) $got[6] !== $r['grade'])
					throw new PDOException('not as written');
			}

			$checked = false;

			if ($look['call']['cancelled'] && (int) $look['info']['cancel_times_confirmed_at'] === 0 && !in_array('', array_map(function ($r) { return $r['on']; }, $rows), true))
			{
				$q = $pdo->prepare('UPDATE calls SET cancel_times_confirmed_at = ? WHERE cancel_times_confirmed_at IS NULL AND id = ?');
				$q->execute(array(time(), $call));
				$checked = true;
			}

			if ($accept)
			{
				$q = $pdo->prepare("UPDATE calls SET times_filled = '1' WHERE call_locked = 0 AND id = ?");
				$q->execute(array($call));
			}

			$filled = (int) $pdo->query('SELECT times_filled FROM calls WHERE id = ' . $call)->fetchColumn() === 1;

			if ($accept && !$filled)
				throw new PDOException('not accepted');

			$answer += array('accepted' => $filled, 'checked' => $checked);
		}

		if ($action !== 'save')
		{
			$now = goat_ct_look($pdo, $call);
			$now = isset($now['crew'][$user]) ? $now['crew'][$user] : null;

			/* An older report can come back to life under the one that was taken away: still settled. */
			if ($now === null || ($action === 'no_show' ? $now['state'] !== 'no_show' : (!$done && $now['sent'] !== null && $now['sent']['id'] === $p['sent']['id'])))
				throw new PDOException('not as written');
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-times: call ' . $call . ', ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode($answer);

?>
