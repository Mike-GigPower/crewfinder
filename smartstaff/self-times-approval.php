<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/time-submission-graph.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* HAS OPS APPROVED THESE CALLS' TIMES? — slice D of BRIEF-crew-self-times
	/* (§5.4). Read by the Supabase nightly job that starts the 90-day clock on
	/* self-submitted timesheet photos (D8) and restarts it when times are
	/* re-opened, AND by the Crew Hub check-in sheet, which reads the tick and
	/* keyed_user_ids to stop a correction to times SmartStaff already holds.
	/*
	/* WHY THE JOB ASKS SMARTSTAFF: approval can be made in SmartStaff's own
	/* call screens, which THE GOAT never sees (D19). times_filled is the tick
	/* both routes set.
	/*
	/*   POST {callIDs: [int, ...]}     at most 500
	/*
	/*   200 {ok: true, by_call: {callID: {times_filled: 0|1,
	/*                                     accepted_at: 'Y-m-d H:i:s' | null,
	/*                                     keyed_user_ids: [int, ...]}}}
	/*
	/* accepted_at IS THE LATEST accepted_at AMONG THE CALL'S LIVE SUBMISSIONS
	/* (not voided, not superseded by a live row), or null. The job uses it as
	/* the exact approval time when present and the night it first sees
	/* times_filled = 1 otherwise. times_filled is 1 whenever the column holds
	/* any non-zero value.
	/*
	/* NOTHING WRITES accepted_at TODAY. At ac00bfd no file in smartstaff/ and
	/* nothing in app.py sets call_time_submissions.accepted_at or accepted_by,
	/* so this returns null for every call until THE GOAT's accept starts
	/* writing it, and the job falls back to the night it first sees the tick.
	/* Carried in the response now so the job needs no change when it does.
	/*
	/* keyed_user_ids IS WHO ON THE CALL HAS TIMES IN SMARTSTAFF: the user ids
	/* whose call_crew_map row passes goat_times_keyed() (time-submission-
	/* graph.php) — `on` OR `off` holds a real, non-zero time. That function is
	/* the single implementation of the keyed test; there is no second copy
	/* here. EVERY STATUS COUNTS, not only confirmed crew: a row with times in
	/* it is locked on the check-in sheet whatever its status, and that
	/* includes the paid cancellations cancel-call.php pre-fills. Always an
	/* array, [] when nobody is keyed, ids as ints in ascending order, each
	/* once. The nightly job ignores it.
	/*
	/* Ids that are not in `calls` are absent from by_call. A failed lookup is
	/* a 500, never a partial answer: the job reads a missing call as "not
	/* approved yet", and a broken query must not be able to say that.
	/*
	/* SERVICE KEY ONLY. No session path; nothing here is for a person.
	/*
	/* DATABASE: goat_pdo() (goat-db.php), prepared statements only, per the
	/* house rule for new endpoints. Errors are logged in full server-side and
	/* reported through goat_json_error() without the driver's text.
	/*
	/* PHP 5.x — array(), no ??, no short array syntax.
	*/

	$goat_key = isset($_SERVER['HTTP_X_GOAT_SERVICE_KEY'])
	          ? $_SERVER['HTTP_X_GOAT_SERVICE_KEY'] : '';

	if (!goat_service_key_ok($goat_key))
	{
		goat_json_error(403, 'service key required');
	}

	$payload = json_decode(file_get_contents('php://input'));

	if (!$payload || !isset($payload->callIDs) || !is_array($payload->callIDs))
	{
		goat_json_error(422, 'callIDs must be an array of call ids');
	}

	if (count($payload->callIDs) > 500)
	{
		goat_json_error(422, 'at most 500 callIDs per request');
	}

	$ids = array();

	foreach ($payload->callIDs as $cid)
	{
		$cid = (int) $cid;

		if ($cid > 0)
		{
			$ids[$cid] = true;
		}
	}

	if (count($ids) === 0)
	{
		echo json_encode(array('ok' => true, 'by_call' => new stdClass()));
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(500, 'database unavailable');
	}

	$idVals = array_keys($ids);
	$marks  = implode(',', array_fill(0, count($idVals), '?'));

	$out = array();

	try
	{
		/* ---- the tick. Cast in PHP, never "= 1" in SQL: SmartStaff writes it.
		   ANY NON-ZERO VALUE IS APPROVED and is reported as 1 — the same rule
		   submit-my-times.php and my-shifts.php apply (review R8), so the
		   nightly job never disagrees with the button about an approval. ---- */

		$cs = $pdo->prepare("SELECT `id`, `times_filled` FROM `calls` WHERE `id` IN (" . $marks . ")");
		$cs->execute($idVals);

		foreach ($cs->fetchAll() as $row)
		{
			$out[(int) $row['id']] = array(
				'times_filled'   => ((int) $row['times_filled'] !== 0) ? 1 : 0,
				'accepted_at'    => null,
				'keyed_user_ids' => array()
			);
		}

		/* ---- latest accepted_at among LIVE submissions ---- */

		if (count($out) > 0)
		{
			$found = array_keys($out);

			$ss = $pdo->prepare("SELECT s.`callID` AS call_id, MAX(s.`accepted_at`) AS accepted_at
			                     FROM `call_time_submissions` s
			                     WHERE s.`callID` IN (" . implode(',', array_fill(0, count($found), '?')) . ")
			                       AND s.`voided` = 0
			                       AND s.`accepted_at` IS NOT NULL
			                       AND NOT EXISTS (
			                         SELECT 1
			                         FROM `call_time_submissions` n
			                         WHERE n.`supersedes_id` = s.`id`
			                           AND n.`voided` = 0
			                       )
			                     GROUP BY s.`callID`");
			$ss->execute($found);

			foreach ($ss->fetchAll() as $srow)
			{
				$cid = (int) $srow['call_id'];

				if (isset($out[$cid]) && $srow['accepted_at'] !== null)
				{
					$out[$cid]['accepted_at'] = (string) $srow['accepted_at'];
				}
			}

			/* ---- who has times keyed. ONE statement for every found call.
			   No status filter, deliberately (see the header). The keyed test
			   is goat_times_keyed(), applied in PHP because it is a PHP rule
			   over the two columns, not SQL. `on` and `off` are reserved
			   words and stay backtick-quoted. ---- */

			$ks = $pdo->prepare("SELECT m.`callID` AS call_id, m.`userID` AS user_id,
			                            m.`on` AS on_time, m.`off` AS off_time
			                     FROM `call_crew_map` m
			                     WHERE m.`callID` IN (" . implode(',', array_fill(0, count($found), '?')) . ")");
			$ks->execute($found);

			$keyed = array();

			foreach ($ks->fetchAll() as $krow)
			{
				$cid = (int) $krow['call_id'];
				$uid = (int) $krow['user_id'];

				if ($uid <= 0 || !isset($out[$cid]))
				{
					continue;
				}

				if (goat_times_keyed($krow['on_time'], $krow['off_time']))
				{
					/* keyed by user id, so a person with two rows on a call
					   is listed once */

					$keyed[$cid][$uid] = true;
				}
			}

			foreach ($keyed as $cid => $uids)
			{
				$list = array_keys($uids);
				sort($list, SORT_NUMERIC);

				/* array_keys() + sort() leave a 0..n-1 list, so json_encode()
				   emits a JSON array, never an object */

				$out[$cid]['keyed_user_ids'] = $list;
			}
		}
	}
	catch (PDOException $e)
	{
		error_log('self-times-approval: ' . $e->getMessage());
		goat_json_error(500, 'lookup failed');
	}

	/* json_encode() emits an OBJECT for by_call because call ids are never the
	   list 0..n-1; the empty case is forced to {} so the shape never flips to
	   [] when nothing matched */

	echo json_encode(array('ok' => true, 'by_call' => (count($out) ? $out : new stdClass())));

?>
