<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include('call-graph.php');

	header('Content-Type: application/json');

	/*
	/* Maintain directional call dependencies ("feeds").
	/*
	/* An edge source_call -> target_call means crew booked on source are also
	/* booked on target. This endpoint only maintains `call_feeds` — it never
	/* touches call_crew_map, calendars or accounting.
	/*
	/*   action = "add"    : {action, source_call, target_calls:[>=1], confirm?}
	/*                       All calls must be in the SAME booking. Warns (and
	/*                       requires confirm:true) if the edge would
	/*                       over-subscribe a target, or if source and target
	/*                       overlap in time.
	/*   action = "remove" : {action, source_call, target_calls:[>=1]}
	/*   action = "list"   : {action, booking_id}
	/*
	/* Admin-only (same gate as link-calls.php / update-call.php).
	/* PHP 5.x — no null-coalescing, no short array syntax.
	*/

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	/* ---- ADMIN ONLY ---- */

	if (goat_user_cohort() !== 'admin')
	{
		send_status(403, 'Forbidden');
		die('{"error":"Admin only"}');
	}

	/* ---- parse body ---- */

	$raw     = file_get_contents('php://input');
	$payload = json_decode($raw);

	if (!$payload || !isset($payload->action))
	{
		send_status(400, 'Bad Request');
		die('{"error":"Invalid or missing JSON body"}');
	}

	$action = $payload->action;

	/* ======================= LIST ======================= */

	if ($action === 'list')
	{
		$bookingID = isset($payload->booking_id) ? (int) $payload->booking_id : 0;

		if ($bookingID <= 0)
		{
			send_status(422, 'Unprocessable Entity');
			die('{"error":"booking_id required"}');
		}

		/* Read path, so the same capability guard as get-booking.php: before the
		/* migration an outright `mode` select fails and this would report NO
		/* edges for a booking that has them. Falling back to the literal
		/* 'locked' is also the correct answer pre-migration — every edge is.
		/* (The `add` WRITE below is deliberately left unguarded: there is no
		/* sensible fallback for a write, and it should fail loudly.) */

		$modeSel = goat_feeds_have_mode() ? 'mode' : "'locked' AS mode";

		$res   = mysqli_query(db::getInstance()->connection, "SELECT source_call, target_call, " . $modeSel . "
		                      FROM call_feeds WHERE booking_id = " . $bookingID);
		$edges = array();

		if ($res !== false)
		{
			while ($row = mysqli_fetch_object($res))
			{
				$edges[] = array(
					'source_call' => (int) $row->source_call,
					'target_call' => (int) $row->target_call,
					'mode'        => $row->mode
				);
			}
		}

		echo json_encode(array('ok' => true, 'booking_id' => $bookingID, 'edges' => $edges));
		die();
	}

	/* ---- add / remove share source + targets parsing ---- */

	$source = isset($payload->source_call) ? (int) $payload->source_call : 0;

	if ($source <= 0)
	{
		send_status(422, 'Unprocessable Entity');
		die('{"error":"source_call required"}');
	}

	$targets = array();

	if (isset($payload->target_calls) && is_array($payload->target_calls))
	{
		foreach ($payload->target_calls as $v)
		{
			$n = (int) $v;

			if ($n > 0 && $n !== $source && !in_array($n, $targets))
			{
				$targets[] = $n;
			}
		}
	}

	if (!count($targets))
	{
		send_status(422, 'Unprocessable Entity');
		die('{"error":"target_calls must contain at least one call id other than source_call"}');
	}

	/* Anything other than the exact string 'recommended' is treated as locked.
	/* An unrecognised value must never silently produce a WEAKER edge. */

	$mode = 'locked';

	if (isset($payload->mode) && $payload->mode === 'recommended')
	{
		$mode = 'recommended';
	}

	/* ======================= ADD ======================= */

	if ($action === 'add')
	{
		$confirm = (isset($payload->confirm) && $payload->confirm) ? true : false;

		/* all calls must exist and share one booking */

		$all  = array_merge(array($source), $targets);
		$res  = mysqli_query(db::getInstance()->connection, "SELECT id, bookingID, start_date, start_time, est_length, call_name
		                     FROM calls WHERE id IN (" . implode(',', $all) . ")");

		if ($res === false)
		{
			send_status(500, 'Internal Server Error');
			die('{"error":"calls lookup failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
		}

		$info      = array();
		$bookingID = null;
		$errors    = array();

		while ($row = mysqli_fetch_object($res))
		{
			$info[(int) $row->id] = $row;

			if ($bookingID === null)
			{
				$bookingID = (int) $row->bookingID;
			}
			else if ((int) $row->bookingID !== $bookingID)
			{
				$errors[] = 'All calls must belong to the same booking';
			}
		}

		if (count($info) !== count($all))
		{
			$errors[] = 'One or more calls were not found';
		}

		$errors = array_values(array_unique($errors));

		if (count($errors))
		{
			send_status(422, 'Unprocessable Entity');
			echo json_encode(array('error' => 'add rejected', 'errors' => $errors));
			die();
		}

		/*
		/* WARNINGS — overridable with confirm:true.
		/*
		/* 1. Time overlap. addToCall rejects on calendar clash, and confcrew
		/*    writes a calendar row per confirmed call, so a package containing
		/*    two overlapping calls can never be fully confirmed (DESIGN §5.9).
		/* 2. Over-subscription: the target's free_to_fill would go negative
		/*    once this feeder's unfilled slots are reserved (DESIGN §3.6).
		*/

		$warnings = array();
		/* Wall-clock date and time resolved TOGETHER, so PHP applies the UTC
		/* offset in force on that date. The old "$date_i + $hh * 3600" added
		/* seconds to midnight, which comes out an hour wrong on the two
		/* daylight-saving changeover Sundays (a 23- or 25-hour day) -- e.g. an
		/* 08:00 call on 4 Oct 2026 read 09:00. Same idiom as offer-clash.php.
		/* The fallback keeps the old arithmetic only if strtotime refuses. */
		$srcStart = strtotime(date('Y-m-d', (int) $info[$source]->start_date) . ' ' . substr($info[$source]->start_time, 0, 8));
		if ($srcStart === false) $srcStart = (int) $info[$source]->start_date + goat_time_to_secs($info[$source]->start_time);
		$srcEnd   = $srcStart + (int) round(((double) $info[$source]->est_length) * 3600);

		/* Which of these targets already have an edge from this source. The
		/* redundancy warning below applies only to NEW edges: re-saving an
		/* existing edge, or changing its mode, is a deliberate act and warning
		/* about it trains ops to click through the interstitial that also carries
		/* the over-subscription and overlap warnings. */
		$existing = array();
		$eres = mysqli_query(db::getInstance()->connection, "SELECT target_call FROM call_feeds
		                     WHERE source_call = " . $source . "
		                       AND target_call IN (" . implode(',', $targets) . ")");
		if ($eres !== false)
		{
			while ($erow = mysqli_fetch_object($eres))
			{
				$existing[(int) $erow->target_call] = true;
			}
		}
		/* Hoisted out of the target loop — depends on $source and $mode only. */
		$existingDown = ($mode === 'recommended')
			? goat_calls_downstream($source, 'any')
			: goat_calls_downstream($source, 'locked');

		foreach ($targets as $t)
		{
			/* Wall-clock date and time resolved TOGETHER, so PHP applies the UTC
			/* offset in force on that date. The old "$date_i + $hh * 3600" added
			/* seconds to midnight, which comes out an hour wrong on the two
			/* daylight-saving changeover Sundays (a 23- or 25-hour day) -- e.g. an
			/* 08:00 call on 4 Oct 2026 read 09:00. Same idiom as offer-clash.php.
			/* The fallback keeps the old arithmetic only if strtotime refuses. */
			$tStart = strtotime(date('Y-m-d', (int) $info[$t]->start_date) . ' ' . substr($info[$t]->start_time, 0, 8));
			if ($tStart === false) $tStart = (int) $info[$t]->start_date + goat_time_to_secs($info[$t]->start_time);
			$tEnd   = $tStart + (int) round(((double) $info[$t]->est_length) * 3600);

			if ($srcStart < $tEnd && $tStart < $srcEnd)
			{
				$warnings[] = array(
					'type'      => 'overlap',
					'call_id'   => $t,
					'call_name' => $info[$t]->call_name,
					'message'   => ($mode === 'recommended')
						? 'These calls overlap in time, so crew can work one or the other but not both.'
						: 'These calls overlap in time, so crew can never be confirmed for both.'
				);
			}

			/*
			/* Compute reserved AS IT WOULD BE with this edge, using the same
			/* maximal-feeder rule, rather than subtracting the source's gap
			/* unconditionally. A redundant edge adds no bodies; an edge whose
			/* source displaces an existing feeder changes reserved by the
			/* difference, not the whole gap.
			/*
			/* Warn only if THIS edge makes things worse. A call that is
			/* already over-subscribed stays flagged persistently in the
			/* booking dialog and Finder (DESIGN §3.6) — nagging about it here
			/* would train ops to click through the warning.
			*/

			$before = goat_call_feed_counts($t);
			$after  = goat_call_feed_counts_with($t, $source, $mode);

			if ($after['free_to_fill'] < 0 && $after['free_to_fill'] < $before['free_to_fill'])
			{
				$warnings[] = array(
					'type'      => 'oversubscribed',
					'call_id'   => $t,
					'call_name' => $info[$t]->call_name,
					'shortfall' => -$after['free_to_fill'],
					'message'   => 'This call would be over-subscribed by ' . (-$after['free_to_fill']) . '.'
				);
			}

			/* Redundant edge — the source already reaches this target through
			/* another feed, so the edge commits nobody who is not already
			/* committed. Harmless once reserved() ignores it, but it muddies
			/* the graph and is almost always a mistake.
			/*
			/* A LOCKED edge is redundant only if the source already reaches the
			/* target through a LOCKED path. A locked edge duplicating a
			/* recommended path is NOT redundant — it strengthens a preference
			/* into a commitment, which is a deliberate act.
			/*
			/* A RECOMMENDED edge is redundant if the source already reaches the
			/* target by ANY path: a locked path already commits them (strictly
			/* stronger), and a recommended path already prefers them. */

			if (!isset($existing[$t]) && in_array($t, $existingDown))
			{
				$warnings[] = array(
					'type'      => 'redundant',
					'call_id'   => $t,
					'call_name' => $info[$t]->call_name,
					'message'   => 'Crew from this call already reach ' . $info[$t]->call_name
					             . ' through another feed — this edge adds nothing.'
				);
			}
		}

		if (count($warnings) && !$confirm)
		{
			send_status(409, 'Conflict');
			echo json_encode(array('ok' => false, 'needs_confirm' => true, 'warnings' => $warnings));
			die();
		}

		/* Upsert. uniq_edge (source_call, target_call) still holds — an edge is
		/* locked OR recommended, never both — so re-saving the same pair with a
		/* different mode must CHANGE it rather than fail. $mode is already
		/* constrained to two literals above, so the escape is belt and braces
		/* rather than the actual guard. */

		$added = array();
		$now   = time();

		foreach ($targets as $t)
		{
			mysqli_query(db::getInstance()->connection, "INSERT INTO call_feeds
			             (booking_id, source_call, target_call, mode, created)
			             VALUES (" . $bookingID . ", " . $source . ", " . $t . ",
			                     '" . mysqli_real_escape_string(db::getInstance()->connection, $mode) . "', " . $now . ")
			             ON DUPLICATE KEY UPDATE mode = VALUES(mode)");

			if (mysqli_error(db::getInstance()->connection))
			{
				send_status(500, 'Internal Server Error');
				die('{"error":"feed insert failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
			}

			$added[] = $t;
		}

		echo json_encode(array(
			'ok'          => true,
			'action'      => 'add',
			'booking_id'  => $bookingID,
			'source_call' => $source,
			'mode'        => $mode,
			'targets'     => $added,
			'warnings'    => $warnings
		));
		die();
	}

	/* ======================= REMOVE ======================= */

	if ($action === 'remove')
	{
		mysqli_query(db::getInstance()->connection, "DELETE FROM call_feeds
		             WHERE source_call = " . $source . "
		               AND target_call IN (" . implode(',', $targets) . ")");

		if (mysqli_error(db::getInstance()->connection))
		{
			send_status(500, 'Internal Server Error');
			die('{"error":"feed delete failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
		}

		echo json_encode(array(
			'ok'          => true,
			'action'      => 'remove',
			'source_call' => $source,
			'targets'     => $targets
		));
		die();
	}

	send_status(422, 'Unprocessable Entity');
	die('{"error":"Unknown action"}');

?>
