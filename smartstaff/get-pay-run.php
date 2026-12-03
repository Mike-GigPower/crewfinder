<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/accounting-access-lib.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* ONE PAY RUN, OR THE NEXT ONE (BRIEF-accounting-slice-c1.md §3.2).
	/*
	/*   ?week_ending=<unix int>
	/*     -> {mode:"run",  week_ending:<int>, rows:[...], calls_without_pay_rows:null}
	/*   ?next=1
	/*     -> {mode:"next", week_ending:null,  rows:[...], calls_without_pay_rows:[ids]}
	/*
	/* READ ONLY. Nothing in this file writes to any table, and it never calls
	/* generateWorkslips(). ?next=1 is a PREVIEW of what SmartStaff's Generate
	/* would take if it were clicked now; clicking it stays in SmartStaff until
	/* slice C2.
	/*
	/* ONE ROW SHAPE FOR BOTH MODES, so THE GOAT has one summariser
	/* (accounting_payroll.pay_run_summary) and the pay run dialog and the Next
	/* pay run preview cannot drift apart.
	/*
	/* THE COLUMNS ARE SmartStaff's OWN SELECT (workslips.php l. 40 and
	/* get-workslip.php l. 36), with ONE deliberate change: `accounting.*` is
	/* replaced by the eleven columns actually used (P5, 3 Dec). The table has
	/* seventeen, and callcrewmapID, day_chargeout, night_chargeout, exported,
	/* break_day and break_night are not among them -- chargeout is what the
	/* CUSTOMER is billed and has no business in a payroll response.
	/*
	/* WHO: admin cohort AND the `payroll` area, decided by
	/* goat_accounting_gate('payroll') in accounting-access-lib.php -- the ONE
	/* gate (C0). Owners ($GOAT_ACCOUNTING_OWNERS in that lib, today 10261) have
	/* every area; anybody else needs a live grant in goat_accounting_access,
	/* which an owner makes from Accounting > Access. THERE IS NO LIST IN THIS
	/* FILE ANY MORE, and none in app.py either: THE GOAT asks
	/* get-accounting-access.php and caches the answer for 60 seconds, so a
	/* removal takes effect within a minute and this gate is immediate. Checked
	/* here as well as in Flask because an admin logged straight into SmartStaff
	/* could otherwise open this URL in a browser (the get-performance-cost.php
	/* two-step gate).
	/*
	/* `calculated` COMES BACK AS THE RAW STORED STRING, never decoded here
	/* (§3). It is the one column whose decoding RULE DIFFERS between the two
	/* things that read it (F1):
	/*
	/*   workslips.php (the wages file) uses the buckets when the decoded value
	/*     is NOT NULL, and falls back to day/night only when it is null;
	/*   workslips.tpl (the PDF) uses the buckets when the decoded value is
	/*     TRUTHY, so it also falls back on [], 0, false and "".
	/*
	/* Decoding here would have to pick one of those, and picking is exactly
	/* what this endpoint must not do. Python decodes it ONCE
	/* (accounting_payroll.parse_calculated) and applies both rules, so a row
	/* where they disagree is flagged rather than silently resolved.
	/*
	/* MONEY AND HOURS COME BACK UNROUNDED, AS STRINGS. day_hours, night_hours,
	/* day_rate and night_rate are FLOAT columns; PDO returns them as strings
	/* and they are passed through untouched. All arithmetic happens once, in
	/* Python, in Decimal -- `float` is never in the path. No arithmetic is
	/* done in SQL either, for the reason list-invoices.php fix 1 documents:
	/* a float summed inside MySQL accumulates single-precision error.
	/*
	/* NAMES COME BACK AS STORED -- HTML-ENCODED (SmartStaff writes them that
	/* way). THE GOAT runs decodeEntities() then escapeHtml() on them; decoding
	/* here as well would decode twice.
	/*
	/* NEVER A PARTIAL BODY: every query is checked, the whole response is
	/* assembled in memory, and only then is anything echoed. A failed query is
	/* a 500 NAMING the query label, never the SQL.
	/*
	/* ACCESSOR: PDO via goat_pdo() (standing rule, 3 Dec), never mysql_* and
	/* never mysqli_ on the class connection.
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax, tabs. */

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function payrun_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	/* ---- the one accounting gate: admin cohort, then this area ---- */

	/*
	/* Three answers, and they are not the same thing: 403 'Admin only',
	/* 403 'Not enabled for this account', and 500 "Couldn't check
	/* Accounting access" when the lookup itself failed. A FAILURE NEVER
	/* GRANTS and never reads as 'not enabled' either, which would send
	/* somebody looking for a grant that is already there. The lib returns
	/* the answer and THIS file sends it, with its own fail function.
	*/
	$gate = goat_accounting_gate('payroll');

	if ($gate !== null)
	{
		payrun_fail($gate['code'], $gate['status'], array('error' => $gate['error']));
	}

	/* ---- parameters ---- */

	$wantNext = (isset($_GET['next']) && (string) $_GET['next'] === '1');

	$weekEnding = isset($_GET['week_ending']) ? (int) $_GET['week_ending'] : 0;

	if (!$wantNext && $weekEnding <= 0)
	{
		payrun_fail(400, 'Bad Request',
			array('error' => 'week_ending must be a positive unix timestamp, or pass next=1'));
	}

	/* ---- the handle ---- */

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		payrun_fail(500, 'Internal Server Error', array('error' => 'Database unavailable'));
	}

	/*
	/* ---- the shared SELECT ----
	/*
	/* The joins, and the order, are SmartStaff's. LEFT JOIN on all four is
	/* deliberate and is copied, not improved: an `accounting` row whose call,
	/* booking, user or paygrade has been deleted STILL PRINTS on the workslip
	/* PDF, with a blank date and a bare " - " where the call name goes. An
	/* INNER JOIN here would hide exactly the rows worth seeing, and would make
	/* THE GOAT's totals disagree with the PDF's.
	/*
	/* `name` is aliased to booking_name: the template calls it $row->name,
	/* which is fine in Smarty and ambiguous in JSON.
	/*
	/* THE ORDER adds users.firstname and accounting.id to SmartStaff's
	/* `users.lastname, accounting.userID, calls.start_date` (N3). firstname
	/* puts two people who share a surname in a stable, readable order, and id
	/* breaks the remaining ties so two requests for the same run never come
	/* back in a different order. Neither can change the WAGES FILE, which THE
	/* GOAT does not build -- it streams SmartStaff's own (§4.2). The
	/* hand-written wages_lines fixture follows SmartStaff's order instead, and
	/* says why.
	*/
	$selectSql = "
		SELECT accounting.id          AS id,
		       accounting.userID      AS userID,
		       accounting.callID      AS callID,
		       accounting.bookingID   AS bookingID,
		       accounting.paygradeID  AS paygradeID,
		       accounting.week_ending AS week_ending,
		       accounting.calculated  AS calculated,
		       accounting.day_hours   AS day_hours,
		       accounting.night_hours AS night_hours,
		       accounting.day_rate    AS day_rate,
		       accounting.night_rate  AS night_rate,
		       calls.start_date       AS start_date,
		       calls.call_name        AS call_name,
		       users.ein              AS ein,
		       users.firstname        AS firstname,
		       users.lastname         AS lastname,
		       bookings.name          AS booking_name,
		       paygrades.day_desc     AS day_desc,
		       paygrades.night_desc   AS night_desc,
		       paygrades.day_myob     AS day_myob,
		       paygrades.night_myob   AS night_myob,
		       paygrades.specialrate  AS specialrate
		  FROM accounting
	";

	$orderSql = "
		 ORDER BY users.lastname, users.firstname, accounting.userID,
		          calls.start_date ASC, accounting.id
	";

	$tailSql = "
		  LEFT JOIN bookings  ON accounting.bookingID  = bookings.id
		  LEFT JOIN users     ON accounting.userID     = users.id
		  LEFT JOIN paygrades ON accounting.paygradeID = paygrades.id
	";

	if ($wantNext)
	{
		/*
		/* WHAT GENERATE WOULD TAKE. generateWorkslips() selects every call
		/* with call_locked = 1 AND payslips_generated = 0 and stamps every
		/* `accounting` row of those calls.
		/*
		/* Written as a JOIN ON the calls PRIMARY KEY, not IN (subquery) and
		/* not EXISTS: `accounting`.callID is NOT INDEXED (P1), so anything
		/* that asks a question per call is a full table scan per call. This
		/* way is one scan of `accounting` with a primary-key lookup per row.
		/*
		/* An INNER JOIN, because a row whose callID matches no call cannot be
		/* taken by Generate either -- its callID is not in the candidate list.
		*/
		$rowsSql = $selectSql . "
		  JOIN calls ON calls.id = accounting.callID
		            AND calls.call_locked        = 1
		            AND calls.payslips_generated = 0
		" . $tailSql . $orderSql;
	}
	else
	{
		$rowsSql = $selectSql . "
		  LEFT JOIN calls ON accounting.callID = calls.id
		" . $tailSql . "
		 WHERE accounting.week_ending = :we
		" . $orderSql;
	}

	/* ---- query 1: the rows ---- */

	$rows    = array();
	$callIDs = array();

	try
	{
		$stmt = $pdo->prepare($rowsSql);

		if (!$wantNext)
			$stmt->bindValue(':we', $weekEnding, PDO::PARAM_INT);

		$stmt->execute();

		while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
		{
			$callID = (int) $r['callID'];

			if ($callID > 0)
				$callIDs[$callID] = true;

			$rows[] = array(
				/* integers, cast because PDO hands back strings */
				'id'           => (int) $r['id'],
				'userID'       => (int) $r['userID'],
				'callID'       => $callID,
				'bookingID'    => (int) $r['bookingID'],
				'paygradeID'   => (int) $r['paygradeID'],
				'week_ending'  => (int) $r['week_ending'],
				'start_date'   => ($r['start_date'] === null ? null : (int) $r['start_date']),

				/* the raw stored JSON, or null. NEVER decoded here (F1). */
				'calculated'   => $r['calculated'],

				/* floats, as strings, unrounded. Decimal in Python, never float. */
				'day_hours'    => $r['day_hours'],
				'night_hours'  => $r['night_hours'],
				'day_rate'     => $r['day_rate'],
				'night_rate'   => $r['night_rate'],

				/* strings, AS STORED (HTML-encoded); THE GOAT decodes */
				'call_name'    => $r['call_name'],
				'booking_name' => $r['booking_name'],
				'firstname'    => $r['firstname'],
				'lastname'     => $r['lastname'],

				/* an employee number, not a quantity: kept as text so a
				/* leading zero survives */
				'ein'          => $r['ein'],

				'day_desc'     => $r['day_desc'],
				'night_desc'   => $r['night_desc'],
				'day_myob'     => $r['day_myob'],
				'night_myob'   => $r['night_myob'],
				'specialrate'  => $r['specialrate']
			);
		}
	}
	catch (PDOException $e)
	{
		error_log('get-pay-run: query "pay run rows" failed: ' . $e->getMessage());
		payrun_fail(500, 'Internal Server Error',
			array('error' => 'The pay run query failed', 'query' => 'pay run rows'));
	}

	/*
	/* A RUN WITH NO ROWS DOES NOT EXIST -- but an EMPTY NEXT RUN IS A REAL
	/* ANSWER ("Nothing is waiting for the next pay run", §5.4), so the 404 is
	/* only for ?week_ending=.
	*/
	if (!$wantNext && count($rows) === 0)
	{
		payrun_fail(404, 'Not Found', array('error' => 'No pay run with that number'));
	}

	/* ---- query 2 (next mode only): locked calls with NO pay rows ---- */

	$callsWithoutPayRows = null;

	if ($wantNext)
	{
		/*
		/* Generate stamps these calls' payslips_generated too, so they ARE
		/* part of what it would do -- they just add nothing to the wages file
		/* or the PDF, because there is no `accounting` row to stamp.
		/*
		/* COMPUTED BY SUBTRACTION, in PHP: the candidate ids, minus the
		/* callIDs query 1 already returned. The obvious NOT EXISTS against
		/* `accounting` would be a full table scan PER CALL (P1: callID is not
		/* indexed), which is the one shape this feature cannot afford.
		*/
		$candidates = array();

		try
		{
			$cstmt = $pdo->prepare("
				SELECT id
				  FROM calls
				 WHERE call_locked        = 1
				   AND payslips_generated = 0
				 ORDER BY id
			");

			$cstmt->execute();

			while ($c = $cstmt->fetch(PDO::FETCH_ASSOC))
				$candidates[] = (int) $c['id'];
		}
		catch (PDOException $e)
		{
			error_log('get-pay-run: query "locked calls" failed: ' . $e->getMessage());
			payrun_fail(500, 'Internal Server Error',
				array('error' => 'The locked call query failed', 'query' => 'locked calls'));
		}

		$callsWithoutPayRows = array();

		foreach ($candidates as $cid)
		{
			if (!isset($callIDs[$cid]))
				$callsWithoutPayRows[] = $cid;
		}
	}

	/* ---- output ---- */

	$body = json_encode(array(
		'mode'                   => ($wantNext ? 'next' : 'run'),
		'week_ending'            => ($wantNext ? null : $weekEnding),
		'rows'                   => $rows,
		'calls_without_pay_rows' => $callsWithoutPayRows
	));

	if ($body === false)
	{
		error_log('get-pay-run: json_encode failed: ' . json_last_error_msg());
		payrun_fail(500, 'Internal Server Error',
			array('error' => 'The pay run could not be encoded'));
	}

	echo $body;

?>
