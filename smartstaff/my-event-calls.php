<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('supervision-graph.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* A CREW BOSS SEES THE REST OF THEIR EVENT (Dec 2026, Mike's ask).
	/*
	/*   GET ?userID=<actor>&bookingIDs=1,2,3&start=YYYY-MM-DD&end=YYYY-MM-DD
	/*
	/* "Event" is THE GOAT's grouping of bookings (5.81.0). It lives in
	/* Supabase (events, booking_event), NOT in this database, so this endpoint
	/* cannot tell which bookings share an event. Crew Hub works that out and
	/* sends the event's booking ids. What this endpoint DOES check, itself:
	/*
	/*   the actor is confirmed (status 5) on a LIVE Crew Boss call, inside
	/*   the window, on at least one of the bookings sent.
	/*
	/* Mike's rule (9 Dec 2026): "anyone confirmed on a crew boss call" counts
	/* as a crew boss for this. So a caller who is not running some part of
	/* the group gets a 403, whatever ids are sent.
	/*
	/* SERVICE KEY ONLY, like submit-my-times.php. The event check lives in
	/* Crew Hub, so a session path here would be a way round it. The actor is
	/* the userID the backend asserts, read directly.
	/*
	/* WHAT COMES BACK, AND WHAT DOES NOT (Mike, 9 Dec: "calls and times and
	/* the other crew bosses"):
	/*
	/*   per booking: name, venue, its calls (name, start, end), and the
	/*   names and mobiles of its crew bosses (everyone confirmed on a live
	/*   Crew Boss call, plus Crew Boss pill holders) — mobiles added at
	/*   Mike's request, 9 Dec 2026, so bosses can ring each other.
	/*
	/*   NO crew lists, NO other mobiles, NO EINs, NO rates. If you add a column,
	/*   it has to be something every crew boss on the event may see about
	/*   every booking in it.
	/*
	/* Cancelled calls are left out. A failed query is a 500, never an empty
	/* list: "nothing else on this event" must only ever mean exactly that.
	/*
	/* PHP 5.x — mysqli for new queries, no ??, no short array syntax.
	*/

	/* ---- trust: the Crew Hub backend, and only it ---- */

	$goat_key = isset($_SERVER['HTTP_X_GOAT_SERVICE_KEY'])
	          ? $_SERVER['HTTP_X_GOAT_SERVICE_KEY'] : '';

	if (!goat_service_key_ok($goat_key))
	{
		goat_json_error(403, 'service key required');
	}

	$actor = isset($_GET['userID']) ? (int) $_GET['userID'] : 0;

	if ($actor <= 0)
	{
		goat_json_error(400, 'userID required');
	}

	/* ---- input ---- */

	$bookingIDs = array();

	foreach (explode(',', isset($_GET['bookingIDs']) ? (string) $_GET['bookingIDs'] : '') as $raw)
	{
		$raw = trim($raw);

		if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0)
		{
			$bookingIDs[(int) $raw] = true;
		}
	}

	$bookingIDs = array_keys($bookingIDs);

	if (count($bookingIDs) === 0)
	{
		goat_json_error(422, 'bookingIDs required');
	}

	if (count($bookingIDs) > 60)
	{
		goat_json_error(422, 'at most 60 bookingIDs per request');
	}

	$start_raw = isset($_GET['start']) ? $_GET['start'] : '';
	$end_raw   = isset($_GET['end'])   ? $_GET['end']   : '';

	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_raw) ||
	    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_raw))
	{
		goat_json_error(400, 'start and end must be YYYY-MM-DD');
	}

	$start_ts = strtotime($start_raw . ' 00:00:00');
	$end_ts   = strtotime($end_raw   . ' 00:00:00');

	if ($start_ts === false || $end_ts === false || $end_ts <= $start_ts)
	{
		goat_json_error(400, 'invalid date range');
	}

	if (($end_ts - $start_ts) > (120 * 86400))
	{
		goat_json_error(400, 'window exceeds 120 days');
	}

	/* calls.start_date is an INT unix timestamp at local midnight: compare ints */

	$start_i = (int) $start_ts;
	$end_i   = (int) $end_ts;

	/*
	/* ---- QUERY 1 — every call on those bookings in the window ----
	/*
	/* Through goat_sg_rows() (mysqli, supervision-graph.php), not mysql_*:
	/* new PHP is written to survive the PHP 8 move (goat-release). Every
	/* value in the SQL is (int)-cast. The shared helpers this file calls
	/* (goat_sg_confirmed_roster etc.) keep their own mysql_* for now.
	*/

	$callRows = goat_sg_rows("
		SELECT
			c.id          AS call_id,
			c.call_name   AS call_name,
			c.start_date  AS start_date,
			c.start_time  AS start_time,
			c.est_length  AS est_length,
			c.bookingID   AS booking_id,
			" . goat_sg_cancelled_sql('c') . " AS cancelled_at,
			b.name        AS booking_name,
			v.venue       AS venue_name
		FROM calls c
		LEFT JOIN bookings b ON b.id = c.bookingID
		LEFT JOIN venues   v ON v.id = b.venueID
		WHERE c.bookingID IN (" . implode(',', array_map('intval', $bookingIDs)) . ")
		  AND c.start_date >= " . (int) $start_i . "
		  AND c.start_date <  " . (int) $end_i . "
		ORDER BY c.start_date ASC, c.start_time ASC, c.id ASC
	", $err);

	if ($callRows === false)
	{
		goat_json_error(500, 'call query failed: ' . $err);
	}

	$bookings = array();   /* bookingID -> assembled booking */
	$callIDs  = array();
	$bossLive = array();   /* callID -> true for live Crew Boss calls */
	$callBkg  = array();   /* callID -> bookingID */

	foreach ($callRows as $r)
	{
		$row = (object) $r;   /* goat_call_window() reads ->start_date etc. */
		$cid = (int) $row->call_id;
		$bid = (int) $row->booking_id;

		if ($cid <= 0 || $bid <= 0)
		{
			continue;
		}

		if ($row->cancelled_at !== null && (int) $row->cancelled_at > 0)
		{
			continue;   /* cancelled calls are not shown */
		}

		if (!isset($bookings[$bid]))
		{
			$bookings[$bid] = array(
				'booking_id'   => $bid,
				'booking_name' => html_entity_decode((string) $row->booking_name, ENT_QUOTES),
				'venue'        => html_entity_decode((string) $row->venue_name, ENT_QUOTES),
				'is_mine'      => 0,
				'calls'        => array(),
				'crew_bosses'  => array()
			);
		}

		$win    = goat_call_window($row);
		$isBoss = goat_boss_call_is_live($row->call_name, $row->cancelled_at);

		$bookings[$bid]['calls'][] = array(
			'call_id'      => $cid,
			'call_name'    => html_entity_decode((string) $row->call_name, ENT_QUOTES),
			'start'        => date('Y-m-d H:i', $win['start']),
			'end'          => date('Y-m-d H:i', $win['end']),
			'is_boss_call' => $isBoss ? 1 : 0
		);

		$callIDs[]     = $cid;
		$callBkg[$cid] = $bid;

		if ($isBoss)
		{
			$bossLive[$cid] = true;
		}
	}

	/* ---- QUERY 2 — confirmed rosters, for the boss names and the gate ---- */

	$roster = goat_sg_confirmed_roster($callIDs);

	if (!$roster['ok'])
	{
		goat_json_error(500, $roster['error']);
	}

	$bossIDsByBooking = array();   /* bookingID -> userID -> true */
	$actorIsBoss      = false;

	foreach ($roster['by_call'] as $cid => $members)
	{
		$bid = isset($callBkg[$cid]) ? $callBkg[$cid] : 0;

		if ($bid <= 0)
		{
			continue;
		}

		foreach ($members as $uid => $m)
		{
			/* a crew boss: anyone confirmed on a live Crew Boss call, or a
			   Crew Boss pill holder on any call */

			if (isset($bossLive[$cid]) || $m['crew_boss'] === 1)
			{
				$bossIDsByBooking[$bid][(int) $uid] = true;

				if ((int) $uid === $actor && isset($bossLive[$cid]))
				{
					$actorIsBoss               = true;
					$bookings[$bid]['is_mine'] = 1;
				}
			}
		}
	}

	/*
	/* THE GATE. goat_sg_confirmed_roster() leaves out promo-pending rows,
	/* so someone whose promotion onto the Crew Boss call is unanswered does
	/* not pass yet — the same rule time entry uses.
	*/

	if (!$actorIsBoss)
	{
		goat_json_error(403, 'You are not on a Crew Boss call in this group');
	}

	/* ---- names, then assemble ---- */

	$allIDs = array();

	foreach ($bossIDsByBooking as $bid => $set)
	{
		foreach ($set as $uid => $ignored)
		{
			$allIDs[$uid] = true;
		}
	}

	/*
	/* Names AND MOBILES of the crew bosses (Mike, 9 Dec 2026: "the Crew Boss
	/* names should also include their phone number as a clickable link",
	/* because bosses read this on their phones). Mobiles of crew bosses only,
	/* never anyone else on the event. Display data, so a failed lookup
	/* degrades to no names rather than failing the page.
	*/

	$names   = array();
	$mobiles = array();
	$uids    = array_map('intval', array_keys($allIDs));

	if (count($uids) > 0)
	{
		$userRows = goat_sg_rows("SELECT id, firstname, lastname, mobile FROM users
		                          WHERE id IN (" . implode(',', $uids) . ")", $err);

		if ($userRows !== false)
		{
			foreach ($userRows as $u)
			{
				$names[(int) $u['id']]   = trim(trim(html_entity_decode((string) $u['firstname'], ENT_QUOTES))
				                           . ' ' . trim(html_entity_decode((string) $u['lastname'], ENT_QUOTES)));
				$mobiles[(int) $u['id']] = trim((string) $u['mobile']);
			}
		}
	}

	$out = array();

	foreach ($bookings as $bid => $b)
	{
		$list = array();

		if (isset($bossIDsByBooking[$bid]))
		{
			foreach ($bossIDsByBooking[$bid] as $uid => $ignored)
			{
				$list[] = array(
					'user_id' => (int) $uid,
					'name'    => isset($names[$uid]) ? $names[$uid] : '',
					'mobile'  => isset($mobiles[$uid]) ? $mobiles[$uid] : '',
					'is_me'   => ((int) $uid === $actor) ? 1 : 0
				);
			}
		}

		$b['crew_bosses'] = $list;
		$out[]            = $b;
	}

	echo json_encode(array(
		'ok'       => true,
		'window'   => array('start' => $start_raw, 'end' => $end_raw),
		'bookings' => $out
	));

?>
