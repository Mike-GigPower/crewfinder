<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');

	header('Content-Type: application/json');

	/*
	/* ADMIN endpoint — every shift (call assignment) ever made to one crew
	/* member, with its current status, newest first. Powers the Shifts tab in
	/* the GOAT admin Edit Crew Member modal. Admin-gated.
	/*
	/* Source of truth is call_crew_map (one row per crew-member-per-call),
	/* joined to the call for date/time and the booking/venue for context. This
	/* also covers OFFERED calls (status 0/1), which never reach the calendars
	/* table, so it is a superset of my-shifts.php (which is confirmed-only).
	/*
	/* call_crew_map.status:  0 Unconfirmed, 1 SMS Sent (both "offered"),
	/*                        5 Confirmed, 6 Declined.
	/*
	/* Schema (verified against live DB, see get-calls-bulk.php):
	/*   call_crew_map : crewmapID, userID, callID, status, is_call_boss
	/*   calls         : id, bookingID, call_name, start_date (INT unix at local
	/*                   midnight), start_time (TIME), est_length (DOUBLE hours)
	/*   bookings      : id, name, venueID
	/*   venues        : id, venue
	*/

	/* An admin signed in to SmartStaff (THE GOAT), or the web GOAT's server with its
	/* read key: it has checked the person itself. Not goat_can_read_all(), which would
	/* also open this to anybody signed in to SmartStaff as leadership or operations. */

	if (goat_user_cohort() !== 'admin'
	    && !goat_service_key_ok(isset($_SERVER['HTTP_X_GOAT_SERVICE_KEY']) ? $_SERVER['HTTP_X_GOAT_SERVICE_KEY'] : '', 'read_all'))
	{
		http_response_code(403);
		die('{"error":"Admin only"}');
	}

	$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

	if ($id <= 0)
	{
		http_response_code(400);
		die('{"error":"id required"}');
	}

	$sql = "
		SELECT
			ccm.crewmapID    AS map_id,
			ccm.status       AS status,
			ccm.is_call_boss AS is_call_boss,
			ccm.late         AS late,
			c.id             AS call_id,
			c.call_name      AS call_name,
			c.start_date     AS start_date,
			c.start_time     AS start_time,
			c.est_length     AS est_length,
			b.id             AS booking_id,
			b.name           AS booking_name,
			v.venue          AS venue_name,
			cpa.id           AS promo_id,
			cpa.acked_at     AS promo_acked_at
		FROM call_crew_map ccm
		LEFT JOIN calls    c ON c.id  = ccm.callID
		LEFT JOIN bookings b ON b.id  = c.bookingID
		LEFT JOIN venues   v ON v.id  = b.venueID
		LEFT JOIN call_promo_ack cpa ON cpa.callID = ccm.callID
		                            AND cpa.userID = ccm.userID
		WHERE ccm.userID = " . $id . "
		  AND c.id IS NOT NULL
		ORDER BY c.start_date DESC, c.start_time DESC
	";

	$res = mysqli_query(db::getInstance()->connection, $sql);

	if ($res === false)
	{
		http_response_code(500);
		die('{"error":"query failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
	}

	$labels = array(
		0 => 'Unconfirmed',
		1 => 'SMS Sent',
		5 => 'Confirmed',
		6 => 'Declined',
		7 => 'Backup',
		8 => 'No-show',
		9 => 'Cancelled',
		10 => 'No response',
		11 => 'Not delivered',
		12 => 'Withdrawn',
		/* 13: without this the fallback at the bottom of this file renders a
		/* literal "Status 13" in THE GOAT's crew record Calls tab. */
		13 => 'Left standby',
		/* 14: moved to another call on the check-in sheet (Mike, 25 Nov 2026). */
		14 => 'Moved'
	);

	$shifts = array();

	while ($row = mysqli_fetch_object($res))
	{
		$date_i  = (int) $row->start_date;
		$time_hm = substr($row->start_time, 0, 5);
		if (!preg_match('/^\d{2}:\d{2}$/', $time_hm)) $time_hm = '00:00';

		list($hh, $mm) = array_map('intval', explode(':', $time_hm));
		/* Wall-clock date and time resolved TOGETHER, so PHP applies the UTC
		/* offset in force on that date. The old "$date_i + $hh * 3600" added
		/* seconds to midnight, which comes out an hour wrong on the two
		/* daylight-saving changeover Sundays (a 23- or 25-hour day) -- e.g. an
		/* 08:00 call on 4 Oct 2026 read 09:00. Same idiom as offer-clash.php.
		/* The fallback keeps the old arithmetic only if strtotime refuses. */
		$start_unix = strtotime(date('Y-m-d', $date_i) . ' ' . $time_hm . ':00');
		if ($start_unix === false) $start_unix = $date_i + ($hh * 3600) + ($mm * 60);
		$len        = (float) $row->est_length;
		$end_unix   = $start_unix + (int) round($len * 3600);

		$st = (int) $row->status;
		$status_label = isset($labels[$st]) ? $labels[$st] : ('Status ' . $st);

		/* call_crew_map flag columns are not reliably typed — is_call_boss is
		/* binary(50), where a `= 1` comparison does not match. Test the first
		/* byte in PHP instead: correct for tinyint, varchar and binary alike.
		/* Semantics deliberately mirror list-crew-bulk.php §4 (late = '1'). */
		$late_raw = ($row->late === null) ? '' : (string) $row->late;
		$is_late  = (substr($late_raw, 0, 1) === '1') ? 1 : 0;

		$shifts[] = array(
			'map_id'       => (int) $row->map_id,
			'call_id'      => (int) $row->call_id,
			'booking_id'   => (int) $row->booking_id,
			'call_name'    => $row->call_name,
			'booking_name' => $row->booking_name,
			'venue'        => $row->venue_name,
			'date_iso'     => date('Y-m-d',         $date_i),
			'date'         => date('D d M Y',       $date_i),
			'time'         => $time_hm,
			'length'       => $len,
			'start_iso'    => date('Y-m-d\TH:i:s',  $start_unix),
			'end_iso'      => date('Y-m-d\TH:i:s',  $end_unix),
			'status'       => $st,
			'status_label' => $status_label,
			'is_call_boss' => (int) $row->is_call_boss,
			'is_late'      => $is_late,
			/* Promoted off standby, not yet answered — the same guard as
			/* get-booking.php and get-calls-bulk.php. status and status_label
			/* are left as they were so an older GOAT keeps working; the
			/* client relabels (promotion brief §2.2, §3.5). */
			'promo_pending' => ($st === 5 && $row->promo_id !== null && $row->promo_acked_at === null) ? 1 : 0
		);
	}

	echo json_encode(array('shifts' => $shifts));

?>
