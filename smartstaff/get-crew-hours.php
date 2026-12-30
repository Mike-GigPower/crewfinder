<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/goat-db.php');
	include(dirname(__FILE__) . '/crew-hours-lib.php');

	header('Content-Type: application/json');

	/*
	/* ADMIN endpoint — one crew member's hours, worked vs scheduled, and their
	/* 144-hour probation runs. Powers the Hours tab on the GOAT crew record.
	/*
	/* Request:  GET ?id=<userID>[&times=1]
	/*
	/* times=1 is the web GOAT's: it adds `times`, the saved clock times of each
	/* recorded shift and what was sent from Crew Hub for it, so the web can say
	/* which shifts it knows the worked hours of. No figure here changes, and
	/* without it the answer is exactly what THE GOAT has always had.
	/*
	/* Every figure comes from goat_crew_hours_build() in crew-hours-lib.php — the
	/* SAME function list-probation-progress.php calls — so the tab and the Today
	/* lane cannot disagree about who crossed 144, or when
	/* (BRIEF-crew-hours-probation.md §3.4).
	/*
	/* This file's only jobs are the gate, the query and the output. Eligibility
	/* lives in the SQL (§2.1): confirmed (status 5), booking not hidden, a real
	/* call date, dated today or earlier. Recorded / awaiting / excluded is the
	/* library's call.
	/*
	/* Gate: admin only, the get-crew-shifts.php pattern. The crew record itself
	/* is admin-only (/api/admin/crew/<id>), and this is a tab on it.
	/*
	/* PHP 5.x — array(), no ??, no short arrays, tabs. PDO via goat_pdo(), never
	/* mysql_* (red-zone.php / list-licence-holders.php house pattern).
	*/

	/* An admin signed in to SmartStaff (THE GOAT), or the web GOAT's server with its
	/* read key: it has checked the person itself. Not goat_can_read_all(), which would
	/* also open this to anybody signed in to SmartStaff as leadership or operations. */

	if (goat_user_cohort() !== 'admin'
	    && !goat_service_key_ok(isset($_SERVER['HTTP_X_GOAT_SERVICE_KEY']) ? $_SERVER['HTTP_X_GOAT_SERVICE_KEY'] : '', 'read_all'))
	{
		goat_json_error(403, 'Admin only');
		exit;
	}

	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

	if ($id <= 0)
	{
		goat_json_error(400, 'id required');
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Database handle unavailable');
		exit;
	}

	/*
	/* status = 5 IS NOW LOAD-BEARING (D18, late-cancellation pay): a paid
	/* cancellation is status 9 WITH times, paid but never worked, and must
	/* never count toward probation or hours worked. Do not widen to 9.
	/*
	/* start_date is a unix timestamp at LOCAL midnight, so "today or earlier" is
	/* <= today's local midnight, built in PHP with strtotime() (one clock).
	/*
	/* `on`, `off`, `break` are reserved words — backticked, and aliased to plain
	/* names so nothing downstream has to quote them.
	*/
	$today_ts = strtotime('today');

	$sql = "
		SELECT
			c.id            AS call_id,
			c.bookingID     AS booking_id,
			c.call_name     AS call_name,
			b.name          AS booking_name,
			c.start_date    AS start_date,
			c.start_time    AS start_time,
			c.est_length    AS est_length,
			ccm.`on`        AS on_time,
			ccm.`off`       AS off_time,
			ccm.`break`     AS break_time,
			ccm.break_night AS break_night_time
		FROM call_crew_map ccm
		JOIN calls    c ON c.id = ccm.callID
		JOIN bookings b ON b.id = c.bookingID
		WHERE ccm.userID   = :uid
		  AND ccm.status   = 5
		  AND b.hidden     = 0
		  AND c.start_date > 0
		  AND c.start_date <= :today
	";

	$raw  = array();
	$last = array();   /* call => the sent row that counts */

	try
	{
		$stmt = $pdo->prepare($sql);
		$stmt->execute(array(':uid' => $id, ':today' => $today_ts));

		while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
		{
			$raw[] = array(
				'call_id'      => $r['call_id'],
				'booking_id'   => $r['booking_id'],
				'call_name'    => $r['call_name'],
				'booking_name' => $r['booking_name'],
				'start_date'   => $r['start_date'],
				'start_time'   => $r['start_time'],
				'est_length'   => $r['est_length'],
				'on'           => $r['on_time'],
				'off'          => $r['off_time'],
				'break'        => $r['break_time'],
				'break_night'  => $r['break_night_time']
			);
		}
	}
	catch (PDOException $e)
	{
		error_log('get-crew-hours: ' . $e->getMessage());
		goat_json_error(500, 'crew hours query failed');
		exit;
	}

	/*
	/* What was sent from Crew Hub's times form for this person, and still stands:
	/* not voided, not replaced by a later one. The same rule as goat_ct_sent() in
	/* ops-call-times.php. */

	$sent = array();

	if (isset($_GET['times']) && $_GET['times'] === '1')
	{
		try
		{
			$stmt = $pdo->prepare("
				SELECT s.id, s.callID, s.on_time, s.off_time, s.off_next_day, s.no_show
				  FROM call_time_submissions s
				 WHERE s.voided = 0
				   AND s.userID = :uid
				   AND NOT EXISTS (SELECT 1 FROM call_time_submissions n
				                    WHERE n.callID = s.callID AND n.voided = 0 AND n.supersedes_id = s.id)
				 ORDER BY s.id
			");
			$stmt->execute(array(':uid' => $id));

			$of = array();

			while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
			{
				$sent[(int) $r['callID']] = array(
					'on'       => substr((string) $r['on_time'], 0, 5),
					'off'      => substr((string) $r['off_time'], 0, 5),
					'next_day' => (int) $r['off_next_day'] === 1,
					'no_show'  => (int) $r['no_show'] === 1,
					'breaks'   => array()
				);
				$of[(int) $r['id']] = (int) $r['callID'];
				$last[(int) $r['callID']] = (int) $r['id'];
			}

			if (count($of) > 0)
			{
				$q = $pdo->query('SELECT submission_id, start_time, duration_mins FROM call_time_submission_breaks
				                   WHERE submission_id IN (' . implode(',', array_keys($of)) . ') ORDER BY seq, id');

				while ($b = $q->fetch(PDO::FETCH_ASSOC))
				{
					$call = $of[(int) $b['submission_id']];

					if ($last[$call] === (int) $b['submission_id'])
						$sent[$call]['breaks'][] = array('start' => substr((string) $b['start_time'], 0, 5), 'mins' => (int) $b['duration_mins']);
				}
			}
		}
		catch (PDOException $e)
		{
			error_log('get-crew-hours: sent times: ' . $e->getMessage());
			goat_json_error(500, 'crew hours query failed');
			exit;
		}
	}

	/* Lane group from the UNROUNDED figures — rounding first could lift 119.996
	   to 120.00 and put the tab at odds with the lane. Round once, after. */
	$exact = goat_crew_hours_build($raw);
	$lane  = goat_crew_hours_lane_group($exact, date('Y-m-d', $today_ts));
	$built = goat_crew_hours_round($exact);

	/*
	/* Names are returned AS STORED. SmartStaff keeps them HTML-encoded, and the
	/* client runs decodeEntities() before escapeHtml() on every SmartStaff
	/* string (house rule) — decoding here as well would double-decode.
	*/
	$answer = array(
		'ok'           => true,
		'generated_at' => date('Y-m-d\TH:i:s'),
		'as_at'        => date('Y-m-d', $today_ts),
		'user_id'      => $id,
		'constants'    => goat_crew_hours_constants(),
		'shifts'       => $built['shifts'],
		'runs'         => $built['runs'],
		'current_run'  => $built['current_run'],
		'lane_group'   => $lane,
		'totals'       => $built['totals'],
		'data_quality' => $built['data_quality']
	);

	if (isset($_GET['times']) && $_GET['times'] === '1')
	{
		$times = array();

		foreach ($raw as $r)
		{
			$times[] = array(
				'call_id'     => (int) $r['call_id'],
				'on'          => substr((string) $r['on'], 0, 5),
				'off'         => substr((string) $r['off'], 0, 5),
				'break_day'   => (int) round((int) goat_perf_hms_to_seconds($r['break']) / 60),
				'break_night' => (int) round((int) goat_perf_hms_to_seconds($r['break_night']) / 60),
				'sent'        => isset($sent[(int) $r['call_id']]) ? $sent[(int) $r['call_id']] : null
			);
		}

		$answer['times'] = $times;
	}

	$body = json_encode($answer);

	if ($body === false)
	{
		goat_json_error(500, 'could not encode response');
		exit;
	}

	echo $body;

?>
