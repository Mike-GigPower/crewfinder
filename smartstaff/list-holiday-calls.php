<?php

	/*
	/* CALLS THAT TOUCH A PUBLIC HOLIDAY, and their two ticks. READ ONLY. For the web GOAT, which
	/* says which ticks look wrong. GOAT 27 project doc: DESIGN-web-holiday-ticks.
	/*
	/* SmartStaff pays and charges holiday hours by calls.is_pubhol, and by is_pubhol_tomorrow for
	/* the hours after midnight. Nothing sets them on a call made by hand.
	/*
	/*   ?from=2026-12-01&to=2027-12-31&days=2026-12-25,2026-12-26
	/*     days: every holiday, AND the day before each. Not worked out here: the holiday list is
	/*     the Estimator's.
	/*
	/* 200 {"calls":[{"call_id","booking_id","call_name","booking_name","date","time","hours",
	/*       "holiday","tomorrow","locked","confirmed","over"}]}
	/*   Calls on one of those days, and any call in the window with a tick.
	/*   over: somebody's entered times run past midnight. confirmed leaves the placeholder out.
	/*   Left out: stood down, hidden, and calls already in a pay run.
	/*
	/* WHO: a SmartStaff admin, or the web GOAT's read key. No crew names and no rates.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	function goat_hc_fail($status, $message)
	{
		http_response_code((int) $status);
		die(json_encode(array('error' => $message)));
	}

	if (!goat_can_read_all())
		goat_hc_fail(403, 'Not permitted');

	/* Midnight in Melbourne on a real day, or null. */
	function goat_hc_day($v)
	{
		if (!is_string($v) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)\z/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		return strtotime($v . ' 00:00:00');
	}

	$from = goat_hc_day(isset($_GET['from']) ? $_GET['from'] : null);
	$to   = goat_hc_day(isset($_GET['to']) ? $_GET['to'] : null);
	$days = (isset($_GET['days']) && is_string($_GET['days'])) ? explode(',', $_GET['days']) : array();

	if ($from === null || $to === null || $to < $from || $to - $from > 86400 * 500 || count($days) < 1 || count($days) > 120)
		goat_hc_fail(400, 'from, to and days are needed');

	$on = array();

	foreach ($days as $d)
	{
		$at = goat_hc_day($d);

		if ($at === null)
			goat_hc_fail(400, 'days must be dates');

		$on[] = $at;   /* digits only: our own sum */
	}

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_hc_fail(503, 'SmartStaff\'s database did not answer');

	try
	{
		$q = $pdo->prepare("
			SELECT c.id, c.bookingID, c.call_name, c.start_date, c.start_time, c.est_length, c.call_locked, b.name AS booking_name,
			       c.is_pubhol = '1' AS holiday, c.is_pubhol_tomorrow = '1' AS tomorrow,
			       COUNT(m.crewmapID) AS confirmed, COALESCE(MAX(m.off < m.`on` AND m.off <> '00:00:00'), 0) AS past_midnight
			  FROM calls c
			  JOIN bookings b ON b.id = c.bookingID AND (b.hidden IS NULL OR b.hidden = 0)
			  LEFT JOIN call_crew_map m ON m.callID = c.id AND m.status = 5 AND m.userID <> 5227
			 WHERE c.start_date BETWEEN ? AND ?
			   AND (c.start_date IN (" . implode(',', $on) . ") OR c.is_pubhol = '1' OR c.is_pubhol_tomorrow = '1')
			   AND c.cancelled_at IS NULL
			   AND (c.payslips_generated IS NULL OR c.payslips_generated = 0)
			 GROUP BY c.id
			 ORDER BY c.start_date, c.start_time, c.id");
		$q->execute(array($from, $to));
		$out = array();

		while ($r = $q->fetch(PDO::FETCH_ASSOC))
			$out[] = array(
				'call_id' => (int) $r['id'], 'booking_id' => (int) $r['bookingID'], 'call_name' => $r['call_name'], 'booking_name' => $r['booking_name'],
				'date' => date('Y-m-d', (int) $r['start_date']), 'time' => substr((string) $r['start_time'], 0, 5), 'hours' => (float) $r['est_length'],
				'holiday' => (int) $r['holiday'] === 1, 'tomorrow' => (int) $r['tomorrow'] === 1, 'locked' => (int) $r['call_locked'] === 1,
				'confirmed' => (int) $r['confirmed'], 'over' => (int) $r['past_midnight'] === 1
			);
	}
	catch (PDOException $e)
	{
		error_log('list-holiday-calls: ' . $e->getMessage());
		goat_hc_fail(503, 'The calls could not be read');
	}

	$body = json_encode(array('calls' => $out));

	if ($body === false)
		goat_hc_fail(500, 'The calls could not be encoded');

	echo $body;

?>
