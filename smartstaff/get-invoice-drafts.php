<?php

	/*
	/* WHAT SMARTSTAFF FIRST WROTE ON PAST INVOICES, beside what's on them now. READ ONLY. For the
	/* web GOAT's Invoicing > What's changed by hand. GOAT 27 project doc: DESIGN-invoice-engine.
	/*
	/*   ?from=2026-05-01&to=2026-05-31, the days they were made, 62 at most
	/*
	/* 200 {"invoices":[...], "cut":false}   oldest first, 300 at most
	/*   invoice: id, booking, generated, calls (how many it lists), sure, draft:[LINE], lines:[LINE]
	/*   LINE:    call, date, start, end, hours, rate, qty, flat, pause, words
	/*            On lines also id. start and end are as stored: see get-invoice.php's top.
	/*
	/* THE DRAFT is worked out again from `accounting`, which is what the invoice was made from and
	/* is kept: the same query and the same lines as generateAccountingData() in
	/* classes/class.accounting.php, without writing any. Never tidy it: it's only any use while it
	/* gives what that gives. sure is false when it can't be: no list of calls, pay rows gone, or
	/* rows from before 2015 that hold only day and night hours.
	/*
	/* Spacer lines are left out of both. NOBODY'S NAME IS IN HERE: a line is a call's name and how
	/* many crew. Anything typed by hand comes back as it is.
	/*
	/* WHO: the invoicing area, by goat_accounting_gate(), as get-invoice.php.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/accounting-access-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	define('INVD_MOST', 300);

	function invd_fail($status, $message)
	{
		http_response_code((int) $status);
		die(json_encode(array('error' => $message)));
	}

	/* The start of a real day in Melbourne, or null. */
	function invd_day($name)
	{
		$v = isset($_GET[$name]) ? $_GET[$name] : '';

		if (!is_string($v) || !preg_match('/^(20\d\d)-(\d\d)-(\d\d)\z/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		return mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
	}

	/* generateAccountingData()'s getTimeOfDay(). */
	function invd_part($at)
	{
		$hour = (int) date('G', $at);

		return ($hour >= 8 && $hour < 20) ? 'Day' : 'Night';
	}

	$gate = goat_accounting_gate('invoicing');

	if ($gate !== null)
		invd_fail($gate['code'], $gate['error']);

	$from = invd_day('from');
	$to   = invd_day('to');

	if ($from === null || $to === null || $to < $from || $to - $from > 62 * 86400)
		invd_fail(400, 'from and to must be days, 62 apart at most');

	$to  = strtotime('+1 day', $to);
	$pdo = goat_pdo();

	if ($pdo === null)
		invd_fail(500, 'Database unavailable');

	try
	{
		$q = $pdo->prepare('SELECT id, bookingID, invoice_generated, call_list FROM invoices WHERE invoice_generated >= ? AND invoice_generated < ? ORDER BY id LIMIT ' . (INVD_MOST + 1));
		$q->execute(array($from, $to));
		$found = $q->fetchAll(PDO::FETCH_ASSOC);
		$cut   = count($found) > INVD_MOST;
		$out   = array();

		$lines = $pdo->prepare('SELECT id, callID, start_date, start_time, end_time, hours, chargeout_rate, description, qty, flatrate, break_time
		                          FROM invoice_lines WHERE invoiceID = ? ORDER BY id');

		foreach (array_slice($found, 0, INVD_MOST) as $inv)
		{
			$calls = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $inv['call_list'])))));
			$sure  = count($calls) > 0;
			$draft = array();

			if ($sure)
			{
				/* Its own query, word for word but for the columns. GROUP BY picks one row of each
				   group, as it does there. */
				$q = $pdo->query('
					SELECT count(*) AS noOfCrew, accounting.calculated, calls.call_name, calls.id AS callID
					  FROM accounting
					  LEFT JOIN bookings ON accounting.bookingID=bookings.id
					  LEFT JOIN calls ON accounting.callID=calls.id
					  LEFT JOIN call_crew_map ON call_crew_map.crewmapID=accounting.callcrewmapID
					  LEFT JOIN paygrades ON paygrades.id=accounting.paygradeID
					 WHERE calls.id IN (' . implode(',', $calls) . ') AND calls.call_locked=1
					   AND (call_crew_map.status=5 OR (call_crew_map.status=9 AND call_crew_map.prev_status=5 AND (call_crew_map.cancel_pay=1 OR call_crew_map.cancel_charge=1)))
					   AND accounting.bookingID=' . (int) $inv['bookingID'] . '
					 GROUP BY accounting.callID,
					       call_crew_map.on, call_crew_map.off, CONCAT(call_crew_map.on, call_crew_map.off, call_crew_map.break, call_crew_map.break_night),
					       accounting.day_hours, accounting.day_chargeout');
				$rows = $q->fetchAll(PDO::FETCH_ASSOC);
				$sure = count($rows) > 0;

				foreach ($rows as $r)
				{
					$parts = $r['calculated'] === null ? null : json_decode($r['calculated'], true);

					if (!is_array($parts))
					{
						$sure = false;
						continue;
					}

					foreach ($parts as $p)
					{
						if (!is_array($p) || !isset($p['timeTotal']) || (float) $p['timeTotal'] == 0)
							continue;

						$break   = isset($p['timeBreak']) ? intval($p['timeBreak']) : 0;
						$draft[] = array('call' => (int) $r['callID'], 'date' => (int) $p['timeStart'], 'start' => date('H:i', $p['timeStart']), 'end' => date('H:i', $p['timeEnd']),
						                 'hours' => (float) $p['timeTotal'], 'rate' => (float) $p['chargeout'], 'qty' => (int) $r['noOfCrew'], 'flat' => 0.0,
						                 'pause' => $break > 0 ? gmdate('H:i', $break) : '00:00',
						                 'words' => $r['call_name'] . ' (' . invd_part($p['timeStart']) . '/' . $p['description'] . ')');
					}
				}
			}

			$now = array();
			$lines->execute(array((int) $inv['id']));

			while ($l = $lines->fetch(PDO::FETCH_ASSOC))
			{
				if (trim((string) $l['description']) === '<< BLANK_LINE >>')
					continue;

				$now[] = array('id' => (int) $l['id'], 'call' => (int) $l['callID'], 'date' => (int) $l['start_date'], 'start' => (string) $l['start_time'], 'end' => (string) $l['end_time'],
				               'hours' => (float) $l['hours'], 'rate' => (float) $l['chargeout_rate'], 'qty' => (int) $l['qty'], 'flat' => (float) $l['flatrate'],
				               'pause' => (string) $l['break_time'], 'words' => (string) $l['description']);
			}

			$out[] = array('id' => (int) $inv['id'], 'booking' => (int) $inv['bookingID'], 'generated' => (int) $inv['invoice_generated'], 'calls' => count($calls), 'sure' => $sure,
			               'draft' => $sure ? $draft : array(), 'lines' => $now);
		}
	}
	catch (PDOException $e)
	{
		error_log('get-invoice-drafts: ' . $e->getMessage());
		invd_fail(500, 'The invoices could not be read');
	}

	$json = json_encode(array('invoices' => $out, 'cut' => $cut));

	if ($json === false)
		invd_fail(500, 'The invoices could not be encoded');

	echo $json;

?>
