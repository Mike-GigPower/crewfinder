<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* PAY RUNS -- ONE PAGE (BRIEF-accounting-slice-c1.md §3.1).
	/*
	/*   ?p=<0-based page>&start=YYYY-MM-DD&end=YYYY-MM-DD
	/*     -> {page, per_page, total, runs:[{week_ending, rows, crew}]}
	/*
	/* READ ONLY. Nothing in this file writes to any table. It answers one
	/* question: which pay runs exist in `accounting`, and how big is each one.
	/* Generating a pay run, and closing the pay week, stay in SmartStaff
	/* (slice C2); this endpoint only LISTS.
	/*
	/* A PAY RUN IS A `week_ending` VALUE, and it is NOT a week-ending day:
	/* generateWorkslips() (class.accounting.php l. 955) stamps every row it
	/* takes with strtotime('now'), so the number is the MOMENT Generate was
	/* clicked. That is why the list is ordered by it and never rounded to a
	/* day, and why THE GOAT labels a run with a date AND a time.
	/*
	/* WHO: admin cohort AND one of $GOAT_ACCOUNTING_USERS -- today 10261,
	/* Mike's admin login. The same set is ACCOUNTING_USERS in THE GOAT's
	/* app.py and in get-pay-run.php; ALL THREE MUST CHANGE TOGETHER. Checked
	/* here as well as in Flask because an admin logged straight into
	/* SmartStaff could otherwise open this URL in a browser.
	/*
	/* TWO SCANS, ONE RESPONSE, AND THEY ARE FULL SCANS ON PURPOSE (P1, 3 Dec):
	/* `accounting` has ONLY a PRIMARY key on `id` -- `week_ending`, `userID`
	/* and `callID` are not indexed, over about 232,500 rows. So both queries
	/* below read the whole table:
	/*
	/*   1. the page itself -- GROUP BY week_ending, measured at 0.52 s (P1a)
	/*   2. COUNT(DISTINCT week_ending) on the same WHERE, so the pager can say
	/*      how many runs there really are
	/*
	/* About a second per page, ONCE PER REQUEST. That is the whole reason this
	/* endpoint exists as a list rather than as a count per run: a scan per run
	/* or per person would be minutes. DO NOT add an index to fix it -- the
	/* table is MyISAM and the ALTER locks it for the duration (P1).
	/*
	/* DATES ARE TURNED INTO TIMESTAMPS HERE, IN MELBOURNE (§3.1), not by
	/* MySQL. SmartStaff's own page writes week_ending >= UNIX_TIMESTAMP('...'),
	/* which resolves in the MYSQL SERVER's time zone -- a different clock from
	/* the one the rest of this feature uses, and one nobody can see from the
	/* app. `end` covers the WHOLE day: it becomes the following Melbourne
	/* midnight and the comparison is strictly less than.
	/*
	/* NEVER A PARTIAL BODY: both queries are checked, the whole response is
	/* assembled in memory, and only then is anything echoed. A failed query is
	/* a 500 NAMING the query label, never the SQL -- a pay-run list quietly
	/* missing runs is worse than an error.
	/*
	/* `rows` IS A RESERVED WORD and is backtick-quoted. PDO returns STRINGS
	/* for numerics even with emulation off (goat-db.php), so every integer is
	/* cast with (int) on the way out.
	/*
	/* ACCESSOR: PDO via goat_pdo() (standing rule, 3 Dec), never mysql_* and
	/* never mysqli_ on the class connection.
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax, tabs. */

	$GOAT_ACCOUNTING_USERS = array(10261);   /* = ACCOUNTING_USERS in app.py; change both together */

	$GOAT_PAY_RUN_PAGE_SIZE = 26;

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function payruns_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	/*
	/* A YYYY-MM-DD in MELBOURNE, as a unix timestamp, optionally $plus_days
	/* later. null if the string is not a real date.
	/*
	/* createFromFormat is given an explicit 00:00:00 because without a time
	/* part it fills the gaps from NOW, which would make "today" mean "this
	/* moment" and put the boundary in the middle of a day. It also ACCEPTS
	/* 2026-02-31 and rolls it forward into March, so the result is formatted
	/* back and compared: a typed date is never silently a different day.
	/*
	/* Melbourne's DST changes at 2am/3am, so midnight always exists and the
	/* +1 day step never lands on a missing hour.
	*/
	function payruns_day_ts($ymd, $plus_days)
	{
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd))
			return null;

		$tz = new DateTimeZone('Australia/Melbourne');
		$dt = DateTime::createFromFormat('Y-m-d H:i:s', $ymd . ' 00:00:00', $tz);

		if ($dt === false)
			return null;

		if ($dt->format('Y-m-d') !== $ymd)
			return null;

		if ($plus_days > 0)
			$dt->modify('+' . (int) $plus_days . ' day');

		return (int) $dt->format('U');
	}

	/* ---- admin cohort, then the accounting users only ---- */

	if (goat_user_cohort() !== 'admin')
	{
		payruns_fail(403, 'Forbidden', array('error' => 'Admin only'));
	}

	$sessionUser = (int) $_SESSION[SITE_KEY]['userID'];

	if (!in_array($sessionUser, $GOAT_ACCOUNTING_USERS, true))
	{
		payruns_fail(403, 'Forbidden', array('error' => 'Not enabled for this account'));
	}

	/* ---- parameters ---- */

	$page = isset($_GET['p']) ? (int) $_GET['p'] : 0;

	if ($page < 0)
		$page = 0;

	$startRaw = isset($_GET['start']) ? trim((string) $_GET['start']) : '';
	$endRaw   = isset($_GET['end'])   ? trim((string) $_GET['end'])   : '';

	$where = array('week_ending > 0');
	$ints  = array();

	if ($startRaw !== '')
	{
		$startTs = payruns_day_ts($startRaw, 0);

		if ($startTs === null)
			payruns_fail(400, 'Bad Request', array('error' => 'start must be YYYY-MM-DD'));

		$where[] = 'week_ending >= :start_ts';
		$ints[':start_ts'] = $startTs;
	}

	if ($endRaw !== '')
	{
		/* +1 day, compared with <, so the whole of `end` is included. */
		$endTs = payruns_day_ts($endRaw, 1);

		if ($endTs === null)
			payruns_fail(400, 'Bad Request', array('error' => 'end must be YYYY-MM-DD'));

		$where[] = 'week_ending < :end_ts';
		$ints[':end_ts'] = $endTs;
	}

	$whereSql = implode(' AND ', $where);

	/* ---- the handle ---- */

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		payruns_fail(500, 'Internal Server Error', array('error' => 'Database unavailable'));
	}

	/* ---- query 1: the page ---- */

	$runs = array();

	$sql = "
		SELECT week_ending,
		       COUNT(*)                AS `rows`,
		       COUNT(DISTINCT userID)  AS crew
		  FROM accounting
		 WHERE " . $whereSql . "
		 GROUP BY week_ending
		 ORDER BY week_ending DESC
		 LIMIT :offset, " . (int) $GOAT_PAY_RUN_PAGE_SIZE;

	try
	{
		$stmt = $pdo->prepare($sql);

		foreach ($ints as $k => $v)
			$stmt->bindValue($k, $v, PDO::PARAM_INT);

		/* PARAM_INT, not a string: with EMULATE_PREPARES off the offset is sent
		/* as a real parameter and MySQL rejects a quoted LIMIT. */
		$stmt->bindValue(':offset', $page * (int) $GOAT_PAY_RUN_PAGE_SIZE, PDO::PARAM_INT);

		$stmt->execute();

		while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
		{
			$runs[] = array(
				'week_ending' => (int) $r['week_ending'],
				'rows'        => (int) $r['rows'],
				'crew'        => (int) $r['crew']
			);
		}
	}
	catch (PDOException $e)
	{
		error_log('list-pay-runs: query "pay run page" failed: ' . $e->getMessage());
		payruns_fail(500, 'Internal Server Error',
			array('error' => 'The pay run list query failed', 'query' => 'pay run page'));
	}

	/* ---- query 2: how many runs there are in all ---- */

	$total = 0;

	$countSql = "
		SELECT COUNT(DISTINCT week_ending) AS total
		  FROM accounting
		 WHERE " . $whereSql;

	try
	{
		$cstmt = $pdo->prepare($countSql);

		foreach ($ints as $k => $v)
			$cstmt->bindValue($k, $v, PDO::PARAM_INT);

		$cstmt->execute();

		$crow = $cstmt->fetch(PDO::FETCH_ASSOC);

		/* A COUNT always returns a row; an empty table returns 0, not false. */
		if ($crow === false)
		{
			error_log('list-pay-runs: query "pay run count" returned no row');
			payruns_fail(500, 'Internal Server Error',
				array('error' => 'The pay run count query failed', 'query' => 'pay run count'));
		}

		$total = (int) $crow['total'];
	}
	catch (PDOException $e)
	{
		error_log('list-pay-runs: query "pay run count" failed: ' . $e->getMessage());
		payruns_fail(500, 'Internal Server Error',
			array('error' => 'The pay run count query failed', 'query' => 'pay run count'));
	}

	/* ---- output ---- */

	$body = json_encode(array(
		'page'     => $page,
		'per_page' => (int) $GOAT_PAY_RUN_PAGE_SIZE,
		'total'    => $total,
		'start'    => ($startRaw !== '' ? $startRaw : null),
		'end'      => ($endRaw   !== '' ? $endRaw   : null),
		'runs'     => $runs
	));

	if ($body === false)
	{
		error_log('list-pay-runs: json_encode failed: ' . json_last_error_msg());
		payruns_fail(500, 'Internal Server Error',
			array('error' => 'The pay run list could not be encoded'));
	}

	echo $body;

?>
