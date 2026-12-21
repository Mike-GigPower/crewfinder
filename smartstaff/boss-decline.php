<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include('call-graph.php');
	include_once('supervision-graph.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* CREW BOSS MARKS SOMEONE DECLINED — Mike, 21 Dec 2026
	/* (claude/DESIGN-checkin-action-log.md, Part B).
	/*
	/* A crew member rings the crew boss outside office hours to say they can't
	/* make it. Since 27 Nov 2026 confirmed crew can't decline in Crew Hub
	/* themselves (respond-to-change.php refuses it), so the boss is their only
	/* way. The boss marks them Declined on the Check In sheet and Crew Hub calls
	/* this endpoint.
	/*
	/* IT IS THE CREW MEMBER'S DECLINE, RELAYED. So it follows the crew rules in
	/* respond-to-call.php rather than THE GOAT's single-row admin decline
	/* (update-crew-status.php):
	/*
	/*   - status 6 on each call the boss ticked, AND on every call the person
	/*     is confirmed or backup on UPSTREAM of it over a locked edge
	/*     (goat_decline_scope) — their commitment there is broken by this
	/*     decline, exactly as when crew decline themselves;
	/*   - the calendar entry of every row taken from 5 is removed.
	/*
	/* Two deliberate differences from the crew path:
	/*
	/*   - ONLY rows at 5 (Confirmed) or 7 (Backup) change. 6, 8 (no-show), 9
	/*     (cancelled), 14 (moved) and offers (0/1) are left exactly as they
	/*     are. respond-to-call.php's break-commitment path rewrites 8 to 6
	/*     (a known backlog item); this one doesn't.
	/*   - An UPSTREAM call that has already started is NOT withdrawn: the
	/*     person may have worked it, and taking it back would take their pay
	/*     record with it. It is reported as `kept_started`. The ticked calls
	/*     themselves may have started (a call can be declined until it ends;
	/*     Crew Hub enforces the end and that nobody signed on).
	/*
	/* WHO MAY. The acting user (the boss, asserted by Crew Hub behind the
	/* service key, never by the browser) must have every TICKED call in
	/* goat_boss_scope(), or be admin/operations. Locked upstream calls come
	/* with the decline whoever bosses them — that is what "locked" means.
	/*
	/* ALL OR NOTHING. If any ticked call is refused, nothing is written and the
	/* answer lists why (409).
	/*
	/*   POST userID (acting boss, via the service key)
	/*        personID  the crew member declining
	/*        calls     comma-separated ticked call ids (1..20)
	/*        dry_run   1 = say what would change, write nothing
	/*
	/*   200 {ok:true, dry_run, person_id,
	/*        calls:[{call_id, call_name, start, booking_id, status,
	/*                why:'chosen'|'locked', change:bool, note}],
	/*        changed:[call ids written]   (apply only)}
	/*   409 {ok:false, error, refused:[{call_id, why}]}
	/*
	/* No SMS, no push, no email from here: Crew Hub tells Ops and the crew
	/* member. Nothing is logged here either: Crew Hub records who, when and
	/* why in its own check-in log (checkin_taps kind 'decline').
	/*
	/* PHP 5.x: array() syntax, no ??, mysqli via db::getInstance(). */

	$actorID = (int) goat_acting_user_id();

	if ($_SERVER['REQUEST_METHOD'] !== 'POST')
	{
		goat_json_error(405, 'POST only');
	}

	$personID = isset($_POST['personID']) ? (int) $_POST['personID'] : 0;
	$dryRun   = (isset($_POST['dry_run']) && (string) $_POST['dry_run'] === '1') ? true : false;

	$ticked = array();
	$rawCalls = isset($_POST['calls']) ? (string) $_POST['calls'] : '';
	foreach (explode(',', $rawCalls) as $c)
	{
		$c = (int) trim($c);
		if ($c > 0 && !in_array($c, $ticked))
			$ticked[] = $c;
	}

	if ($personID <= 0)
		goat_json_error(400, 'personID required');

	if (count($ticked) < 1 || count($ticked) > 20)
		goat_json_error(400, 'calls must list 1 to 20 call ids');

	if ($personID === $actorID)
		goat_json_error(400, 'A crew boss cannot decline themselves here');

	$cohort = goat_cohort_for_user($actorID);
	$isOps  = ($cohort === 'admin' || $cohort === 'operations') ? true : false;
	$scope  = $isOps ? array() : goat_boss_scope($actorID);

	/* ---- helpers ---- */

	$melTz = new DateTimeZone('Australia/Melbourne');
	$nowTs = time();

	function bd_call_info($cid, $melTz)
	{
		global $db;

		$row = $db->selectFirst('id, bookingID, call_name, start_date, start_time', 'calls', 'id=' . $db->sc((int) $cid));

		if (!$row)
			return null;

		$startTs = false;
		try {
			$dt = new DateTime(date('Y-m-d', (int) $row->start_date) . ' ' . $row->start_time, $melTz);
			$startTs = $dt->getTimestamp();
		} catch (Exception $e) {
			$startTs = false;
		}

		return array(
			'call_id'    => (int) $row->id,
			'booking_id' => (int) $row->bookingID,
			'call_name'  => (string) $row->call_name,
			'start'      => $startTs !== false ? date('c', $startTs) : null,
			'start_ts'   => $startTs
		);
	}

	function bd_status($personID, $cid)
	{
		global $db;

		$row = $db->selectFirst('status', 'call_crew_map', 'userID=' . $db->sc((int) $personID) . ' AND callID=' . $db->sc((int) $cid));

		return $row ? (int) $row->status : null;
	}

	/* ---- the ticked calls: every one must pass, or nothing is written ---- */

	$refused  = array();
	$entries  = array();   /* call_id => entry */
	$bookings = array();

	foreach ($ticked as $cid)
	{
		$info = bd_call_info($cid, $melTz);

		if (!$info)
		{
			$refused[] = array('call_id' => $cid, 'why' => 'no_such_call');
			continue;
		}

		$bookings[$info['booking_id']] = true;

		if (!$isOps && !in_array($cid, $scope))
		{
			$refused[] = array('call_id' => $cid, 'why' => 'not_your_call');
			continue;
		}

		$st = bd_status($personID, $cid);

		if ($st !== 5 && $st !== 7)
		{
			$refused[] = array('call_id' => $cid, 'why' => 'not_confirmed', 'status' => $st);
			continue;
		}

		/* A sanity bound only. Crew Hub refuses once the call has ENDED. */
		if ($info['start_ts'] !== false && $info['start_ts'] < $nowTs - 36 * 3600)
		{
			$refused[] = array('call_id' => $cid, 'why' => 'too_old');
			continue;
		}

		$entries[$cid] = array_merge($info, array('status' => $st, 'why' => 'chosen', 'change' => true, 'note' => ''));
	}

	/* One booking per request: the Check In sheet is one booking. */
	if (count($bookings) > 1)
	{
		$refused[] = array('call_id' => 0, 'why' => 'several_bookings');
	}

	if (count($refused))
	{
		http_response_code(409);
		echo json_encode(array('ok' => false, 'error' => 'Some of those calls cannot be declined here.', 'refused' => $refused));
		die();
	}

	/* ---- the locked calls that come with it (goat_decline_scope) ---- */

	foreach ($ticked as $cid)
	{
		foreach (goat_decline_scope($personID, $cid) as $sc => $scSt)
		{
			$sc = (int) $sc;

			if (isset($entries[$sc]))
				continue;

			$info = bd_call_info($sc, $melTz);

			if (!$info)
				continue;

			$st = bd_status($personID, $sc);

			if ($st !== 5 && $st !== 7)
				continue;   /* nothing to take back; not shown */

			$started = ($info['start_ts'] !== false && $info['start_ts'] <= $nowTs) ? true : false;

			$entries[$sc] = array_merge($info, array(
				'status' => $st,
				'why'    => 'locked',
				'change' => $started ? false : true,
				'note'   => $started ? 'kept_started' : 'locked_upstream'
			));
		}
	}

	/* Earliest first, for the panel. */
	$list = array_values($entries);
	usort($list, function($a, $b) {
		return ((int) $a['start_ts']) - ((int) $b['start_ts']);
	});
	foreach ($list as &$e)
	{
		unset($e['start_ts']);
	}
	unset($e);

	if ($dryRun)
	{
		echo json_encode(array('ok' => true, 'dry_run' => true, 'person_id' => $personID, 'calls' => $list));
		die();
	}

	/* ---- apply: downstream-most first (respond-to-call.php §4.3) ---- */

	$toWrite = array();
	foreach ($entries as $cid => $e)
	{
		if ($e['change'])
			$toWrite[] = (int) $cid;
	}

	$depthOf = array();
	foreach ($toWrite as $cid)
	{
		$depthOf[$cid] = count(goat_calls_downstream($cid));
	}
	usort($toWrite, function($a, $b) use ($depthOf) {
		return $depthOf[$a] - $depthOf[$b];
	});

	$changed = array();

	foreach ($toWrite as $cid)
	{
		$was = $entries[$cid]['status'];

		/* Guarded on the status we read, so a row that moved in between (Ops
		/* changed it in THE GOAT) is left alone rather than overwritten. */
		$db->update(
			'call_crew_map',
			array('status' => $db->sc(6)),
			'userID=' . $db->sc($personID) . ' AND callID=' . $db->sc($cid) . ' AND status=' . $db->sc($was)
		);

		if (mysqli_error(db::getInstance()->connection))
		{
			goat_json_error(500, 'call status update failed: ' . mysqli_error(db::getInstance()->connection));
		}

		if ($db->affected_rows > 0)
		{
			if ($was === 5)
			{
				$sss->removeFromCalendar($cid, $personID);
			}
			$changed[] = $cid;
		}
	}

	echo json_encode(array(
		'ok'        => true,
		'dry_run'   => false,
		'person_id' => $personID,
		'calls'     => $list,
		'changed'   => $changed
	));
