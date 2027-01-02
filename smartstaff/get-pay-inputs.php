<?php

	/*
	/* WHAT A PAY RUN WAS WORKED OUT FROM, beside what was stored. READ ONLY. For the web
	/* GOAT's Payroll > Check. GOAT 27 project doc: DESIGN-pay-engine.
	/*
	/*   ?week_ending=<unix int>, the pay run's number, as in get-pay-run.php
	/*   ?next=1, what a pay run made now would take, as in get-pay-run.php. It can have no rows
	/*
	/* 200 {"rows":[...], "grades":[...]}
	/*   row:   id, user, ein (their crew number, as in the wages file), call, grade (as paid),
	/*          own (their own grade now), date, on, off,
	/*          break_day, break_night, holiday, tomorrow, stood (null | "pay" | "charge"),
	/*          detail (false: only day and night hours were stored),
	/*          stored: [{"code","seconds"}], what the wages file goes by
	/*   grade: id, day, night (their codes), day_name, night_name, other, monday (their links)
	/*
	/* NO NAMES AND NO RATES. People are users.id. The stored lines hold pay and charge rates, and
	/* those are left out here.
	/*
	/* The rows come in the wages file's own order (workslips.php), so that a file made from them
	/* can be compared with it line by line.
	/*
	/* on is null when the person's place on the call has gone since.
	/*
	/* WHO: the payroll area, by goat_accounting_gate(), as get-pay-run.php.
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

	function payin_fail($status, $message)
	{
		http_response_code((int) $status);
		die(json_encode(array('error' => $message)));
	}

	/* Stored as HTML, like every name in SmartStaff. */
	function payin_plain($v)
	{
		return trim(html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'));
	}

	$gate = goat_accounting_gate('payroll');

	if ($gate !== null)
		payin_fail($gate['code'], $gate['error']);

	$next = isset($_GET['next']) && $_GET['next'] === '1';
	$run  = (isset($_GET['week_ending']) && is_string($_GET['week_ending']) && preg_match('/^[1-9]\d{0,9}\z/', $_GET['week_ending'])) ? (int) $_GET['week_ending'] : 0;

	if ($next === ($run > 0))
		payin_fail(400, 'week_ending must be a pay run\'s number, or next=1');

	$pdo = goat_pdo();

	if ($pdo === null)
		payin_fail(500, 'Database unavailable');

	try
	{
		$q      = $pdo->query('SELECT id, day_myob, night_myob, day_desc, night_desc, ot_paygrade, monday_paygrade FROM paygrades ORDER BY id');
		$grades = array();
		$codes  = array();

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $g)
		{
			$codes[(int) $g['id']] = array((string) $g['day_myob'], (string) $g['night_myob']);
			$grades[] = array('id' => (int) $g['id'], 'day' => (string) $g['day_myob'], 'night' => (string) $g['night_myob'],
			                  'day_name' => payin_plain($g['day_desc']), 'night_name' => payin_plain($g['night_desc']),
			                  'other' => (int) $g['ot_paygrade'] > 0 ? (int) $g['ot_paygrade'] : null,
			                  'monday' => (int) $g['monday_paygrade'] > 0 ? (int) $g['monday_paygrade'] : null);
		}

		/* accounting first, by its run: the other tables are then read by their own keys. */
		$q = $pdo->prepare('
			SELECT a.id, a.userID, a.callID, a.paygradeID, a.calculated, a.day_hours, a.night_hours,
			       u.paygradeID AS own, u.ein, c.start_date, c.is_pubhol, c.is_pubhol_tomorrow,
			       m.`on` AS time_on, m.off AS time_off, m.break AS break_day, m.break_night, m.status, m.cancel_pay
			  FROM accounting a
			  ' . ($next ? 'JOIN' : 'LEFT JOIN') . ' calls c ON c.id = a.callID
			  LEFT JOIN users u         ON u.id = a.userID
			  LEFT JOIN call_crew_map m ON m.crewmapID = a.callcrewmapID AND m.callID = a.callID AND m.userID = a.userID
			 WHERE ' . ($next ? 'c.call_locked = 1 AND c.payslips_generated = 0' : 'a.week_ending = ?') . '
			 ORDER BY u.lastname, a.userID, c.start_date, a.id');
		$q->execute($next ? array() : array($run));
		$rows = array();

		while ($r = $q->fetch(PDO::FETCH_ASSOC))
		{
			$lines  = is_string($r['calculated']) ? json_decode($r['calculated'], true) : null;
			$grade  = (int) $r['paygradeID'];
			$stored = array();

			if (is_array($lines))
			{
				foreach ($lines as $l)
					if (is_array($l) && isset($l['timeTotal']) && is_numeric($l['timeTotal']) && (float) $l['timeTotal'] != 0)
						$stored[] = array('code' => isset($l['myobCode']) ? trim((string) $l['myobCode']) : '', 'seconds' => round((float) $l['timeTotal'] * 3600, 1));
			}
			else if ($lines === null)
			{
				foreach (array('day_hours', 'night_hours') as $i => $part)
					if ((float) $r[$part] > 0)
						$stored[] = array('code' => isset($codes[$grade]) ? $codes[$grade][$i] : '', 'seconds' => round((float) $r[$part] * 3600, 1));
			}

			$rows[] = array(
				'id' => (int) $r['id'], 'user' => (int) $r['userID'], 'ein' => (string) $r['ein'], 'call' => (int) $r['callID'], 'grade' => $grade,
				'own' => $r['own'] === null ? null : (int) $r['own'],
				'date' => $r['start_date'] === null ? null : date('Y-m-d', (int) $r['start_date']),
				'on' => $r['time_on'], 'off' => $r['time_off'], 'break_day' => $r['break_day'], 'break_night' => $r['break_night'],
				'holiday' => (int) $r['is_pubhol'] === 1, 'tomorrow' => (int) $r['is_pubhol_tomorrow'] === 1,
				'stood' => (int) $r['status'] !== 9 ? null : ((int) $r['cancel_pay'] === 1 ? 'pay' : 'charge'),
				'detail' => $lines !== null, 'stored' => $stored
			);
		}
	}
	catch (PDOException $e)
	{
		error_log('get-pay-inputs: ' . $e->getMessage());
		payin_fail(500, 'The pay run could not be read');
	}

	if (!$next && count($rows) === 0)
		payin_fail(404, 'No pay run with that number');

	$out = json_encode(array('rows' => $rows, 'grades' => $grades));

	if ($out === false)
		payin_fail(500, 'The pay run could not be encoded');

	echo $out;

?>
