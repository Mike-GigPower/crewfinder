<?php

	/*
	/* Runs the REAL leave-standby.php and reoffer-declined.php on made-up crew
	/* and calls, and checks what they wrote.
	/*
	/* CLI ONLY, from cPanel Terminal, on the TEST docroot, one check at a time:
	/*   php test-standby-reoffer.php <docroot> <folder holding the two files> <check>
	/* Checks: leave already promoted nobody | dryrun reoffer cancelled
	/*
	/* NO REAL ROW IS READ OR WRITTEN. Every table they use is shadowed by an
	/* empty TEMPORARY table of the same name on the one connection both files
	/* share, and vanishes when this ends. It refuses to run unless every shadow
	/* is in place, the file opens no connection of its own, and the database is
	/* the test one. No trigger runs: temporary tables have none.
	/*
	/* The made-up tables are created inside goat_user_cohort() /
	/* goat_acting_user_id(), which each file calls before it touches a table.
	/* cohort.php skips its own copies when these exist (run-report-as-admin.php).
	/*
	/* Exit: 0 passed, 1 failed, 2 refused.   PHP 5.x -- array(), no ??, tabs.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$tsRoot  = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$tsDir   = isset($argv[2]) ? rtrim($argv[2], '/') : '';
	$tsCheck = isset($argv[3]) ? $argv[3] : '';
	$tsFile  = in_array($tsCheck, array('leave', 'already', 'promoted', 'nobody'), true) ? 'leave-standby.php'
	         : (in_array($tsCheck, array('dryrun', 'reoffer', 'cancelled'), true) ? 'reoffer-declined.php' : '');
	$tsReady = false;
	$tsOver  = false;

	define('TS_ME', 990001);
	define('TS_OTHER', 990002);
	define('TS_NAME', "Load Out \xC3\xA9");      /* an accent must survive the trip */

	function ts_refuse($why)
	{
		global $tsOver;
		$tsOver = true;
		while (ob_get_level() > 0)
			ob_end_clean();
		echo 'REFUSED: ' . $why . "\n";
		exit(2);
	}

	if ($tsFile === '' || !is_file($tsRoot . '/global.php') || !is_file($tsDir . '/' . $tsFile))
		ts_refuse('usage: php test-standby-reoffer.php <docroot> <folder> leave|already|promoted|nobody|dryrun|reoffer|cancelled');
	if (basename(realpath($tsRoot)) !== 'test.smartstaffsolutions.com')
		ts_refuse('the docroot is not the test site');
	if (preg_match('/mysqli_connect\s*\(|new\s+mysqli/', file_get_contents($tsDir . '/' . $tsFile)))
		ts_refuse($tsFile . ' opens its own connection, so it would reach the real tables');

	function ts_q($sql)
	{
		$link = db::getInstance()->connection;
		$r    = mysqli_query($link, $sql);
		if ($r === false)
			ts_refuse(mysqli_error($link) . ' in: ' . $sql);
		return $r;
	}

	function ts_rows($sql)
	{
		$out = array();
		$r   = ts_q($sql);
		while ($row = mysqli_fetch_row($r))
			$out[] = implode(':', $row);
		return $out;
	}

	function ts_setup()
	{
		global $tsReady, $tsCheck;

		if ($tsReady)
			return;

		$name = ts_rows('SELECT DATABASE()');
		if ($name[0] !== 'smartst_test')
			ts_refuse('the database is ' . $name[0] . ', not smartst_test');

		ts_q("SET SESSION sql_mode = ''");

		foreach (array('call_crew_map', 'calls', 'call_feeds', 'call_change_ack', 'call_standby_leave', 'calendars', 'bookings', 'venues') as $t)
		{
			ts_q('CREATE TEMPORARY TABLE `g27_shadow` LIKE `' . $t . '`');
			ts_q('ALTER TABLE `g27_shadow` RENAME TO `' . $t . '`');
			$create = ts_rows('SHOW CREATE TABLE `' . $t . '`');
			$count  = ts_rows('SELECT COUNT(*) FROM `' . $t . '`');
			if (strpos($create[0], 'CREATE TEMPORARY TABLE') === false || $count[0] !== '0')
				ts_refuse('no temporary copy of ' . $t);
		}

		/* 2 and 3 feed 1 (locked), 4 feeds 1 (recommended only), 1 feeds 6
		/* (locked), 5 is another job at the same time as 1. */
		$day = strtotime(date('Y-m-d', time() + 10 * 86400));
		for ($i = 1; $i <= 6; $i++)
			ts_q("INSERT INTO calls (id, bookingID, call_name, start_date, start_time, est_length, required)
			      VALUES ($i, " . ($i === 5 ? 2 : 1) . ", '" . ($i === 1 ? TS_NAME : 'Call ' . $i) . "', $day, '"
			      . (($i === 1 || $i === 5) ? '18' : ($i === 6 ? '23' : ($i === 3 ? '13' : '08'))) . ":00:00', 4, 2)");
		ts_q("INSERT INTO bookings (id, name, venueID) VALUES (1, 'Show A', 1), (2, 'Show B', 1)");
		ts_q("INSERT INTO call_feeds (source_call, target_call, mode)
		      VALUES (2, 1, 'locked'), (3, 1, 'locked'), (4, 1, 'recommended'), (1, 6, 'locked')");
		ts_q('INSERT INTO call_change_ack (callID, userID) VALUES (1, ' . TS_ME . '), (5, ' . TS_ME . '), (1, ' . TS_OTHER . ')');
		ts_q('INSERT INTO calendars (user, type, start, end, title) VALUES (' . TS_ME . ", 1, '"
		   . date('Y-m-d', $day) . " 19:00:00', '" . date('Y-m-d', $day) . " 20:00:00', 'Dentist \xC3\xA9')");

		$mine = array(
			'leave'     => array(1 => 7, 2 => 7, 3 => 5, 4 => 7, 5 => 7, 6 => 7),
			'already'   => array(1 => 13, 2 => 7),
			'promoted'  => array(1 => 5, 2 => 7),
			'nobody'    => array(2 => 7),
			'dryrun'    => array(1 => 6, 2 => 13, 3 => 5, 4 => 6, 5 => 5),
			'reoffer'   => array(1 => 6, 2 => 13, 3 => 5, 4 => 6, 5 => 5),
			'cancelled' => array(1 => 6, 2 => 13)
		);
		foreach ($mine[$tsCheck] as $call => $status)
			ts_q("INSERT INTO call_crew_map (callID, userID, status) VALUES ($call, " . TS_ME . ", $status)");
		ts_q('INSERT INTO call_crew_map (callID, userID, status) VALUES (1, ' . TS_OTHER . ', ' . ($tsCheck === 'leave' ? 7 : 6) . ')');
		if ($tsCheck === 'cancelled')
			ts_q('UPDATE calls SET cancelled_at = ' . time() . ' WHERE id = 1');

		$tsReady = true;
	}

	function ts_same($what, $got, $want)
	{
		if ($got === $want)
			return 0;
		echo '   ' . $what . ': got ' . json_encode($got) . ', wanted ' . json_encode($want) . "\n";
		return 1;
	}

	function ts_pick($json, $keys)
	{
		$out = array();
		foreach ($keys as $k)
			$out[$k] = isset($json[$k]) ? $json[$k] : null;
		return $out;
	}

	function ts_report()
	{
		global $tsOver, $tsReady, $tsCheck, $tsFile;

		if ($tsOver)
			return;
		$tsOver = true;
		$body   = '';
		while (ob_get_level() > 0)
			$body = ob_get_clean() . $body;
		$json = json_decode($body, true);
		$code = http_response_code();
		$code = is_int($code) ? $code : 200;
		$e    = error_get_last();

		echo $tsCheck . ' (' . $tsFile . ', PHP ' . PHP_VERSION . ")\n";
		if (!$tsReady || !is_array($json))
		{
			echo '   FAILED: no usable answer, HTTP ' . $code . ' ' . substr($body, 0, 200)
				. ($e ? ' | ' . strtok($e['message'], "\n") . ' line ' . $e['line'] : '') . "\n";
			exit(1);
		}

		/* what is in the tables afterwards */
		$status  = ts_rows('SELECT callID, status FROM call_crew_map WHERE userID = ' . TS_ME . ' ORDER BY callID');
		$other   = ts_rows('SELECT callID, status FROM call_crew_map WHERE userID = ' . TS_OTHER);
		$acks    = ts_rows('SELECT callID, userID FROM call_change_ack ORDER BY callID, userID');
		$history = ts_rows('SELECT callID, userID, src FROM call_standby_leave ORDER BY callID');
		$allAcks = array('1:' . TS_ME, '1:' . TS_OTHER, '5:' . TS_ME);
		$bad     = 0;

		$want = array(
			'leave'     => array(200, array('1:13', '2:13', '3:5', '4:7', '5:7', '6:7')),
			'already'   => array(200, array('1:13', '2:7')),
			'promoted'  => array(200, array('1:5', '2:7')),
			'nobody'    => array(200, array('2:7')),
			'dryrun'    => array(200, array('1:6', '2:13', '3:5', '4:6', '5:5')),
			'reoffer'   => array(200, array('1:0', '2:0', '3:5', '4:6', '5:5')),
			'cancelled' => array(409, array('1:6', '2:13'))
		);
		$bad += ts_same('HTTP', $code, $want[$tsCheck][0]);
		$bad += ts_same('statuses', $status, $want[$tsCheck][1]);
		$bad += ts_same('other person', $other, array($tsCheck === 'leave' ? '1:7' : '1:6'));
		$bad += ts_same('acks', $acks, $tsCheck === 'leave' ? array('1:' . TS_OTHER, '5:' . TS_ME) : $allAcks);
		$bad += ts_same('history', $history, $tsCheck === 'leave'
			? array('1:' . TS_ME . ':crew', '2:' . TS_ME . ':cascade') : array());

		if ($tsCheck === 'leave')
		{
			$calls = $json['changed_calls'];
			sort($calls);
			$bad += ts_same('answer', ts_pick($json, array('ok', 'changed', 'history')), array('ok' => true, 'changed' => true, 'history' => true));
			$bad += ts_same('changed_calls', $calls, array(1, 2));
			$bad += ts_same('call name', $json['changed_names'][1], TS_NAME);
		}
		else if ($tsFile === 'leave-standby.php')
		{
			$answer = array(
				'already'  => array('ok' => true, 'error' => null, 'current_status' => null),
				'promoted' => array('ok' => false, 'error' => 'not_on_standby', 'current_status' => 5),
				'nobody'   => array('ok' => false, 'error' => 'not_on_call', 'current_status' => null)
			);
			$bad += ts_same('answer', ts_pick($json, array('ok', 'error', 'current_status')), $answer[$tsCheck]);
			$bad += ts_same('changed', $json['changed'], false);
		}
		else if ($tsCheck === 'cancelled')
			$bad += ts_same('answer', ts_pick($json, array('ok', 'error')), array('ok' => false, 'error' => 'cancelled'));
		else
		{
			$bad += ts_same('answer', ts_pick($json, array('ok', 'dry_run', 'refused')),
				array('ok' => true, 'dry_run' => $tsCheck === 'dryrun', 'refused' => null));
			$names = array();
			foreach ($json['calls'] as $c)
				$names[$c['call_id']] = $c['call_name'];
			ksort($names);
			$bad += ts_same('calls', $names, array(1 => TS_NAME, 2 => 'Call 2'));
			$bad += ts_same('booked elsewhere', count($json['clashes']) . ' ' . $json['clashes'][0]['call_id'] . ' ' . $json['clashes'][0]['booking_name'], '1 5 Show B');
			$bad += ts_same('unavailable', count($json['unavailable']) . ' ' . $json['unavailable'][0]['title'], "1 Dentist \xC3\xA9");
			if ($tsCheck === 'reoffer')
			{
				$open = $json['reopened'];
				sort($open);
				$bad += ts_same('reopened', $open, array(1, 2));
			}
		}

		if ($e && !in_array($e['type'], array(E_DEPRECATED, E_USER_DEPRECATED), true))
			echo '   note, last PHP message: ' . strtok($e['message'], "\n") . ' (' . basename($e['file']) . ' line ' . $e['line'] . ")\n";
		echo $bad ? "   FAILED\n" : "   passed\n";
		exit($bad ? 1 : 0);
	}

	/* reoffer-declined.php reads its JSON from php://input, empty in a terminal. */
	class TsInput
	{
		public $context;
		public static $body = '';
		private $at = 0;
		function stream_open($path, $mode, $options, &$opened) { return $path === 'php://input'; }
		function stream_read($n) { $s = substr(self::$body, $this->at, $n); $this->at += strlen($s); return $s === false ? '' : $s; }
		function stream_eof() { return $this->at >= strlen(self::$body); }
		function stream_stat() { return array(); }
	}

	function goat_cohort_for_user($userID) { return 'admin'; }
	function goat_user_cohort() { ts_setup(); return 'admin'; }
	function goat_acting_user_id() { ts_setup(); return TS_ME; }

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_POST = array('callID' => '1');
	$_GET  = array('id' => '1');
	TsInput::$body = json_encode(array('userID' => TS_ME, 'dry_run' => $tsCheck === 'dryrun'));
	if ($tsFile === 'reoffer-declined.php')
	{
		stream_wrapper_unregister('php');
		stream_wrapper_register('php', 'TsInput');
	}

	chdir($tsRoot . '/ajax/crew');
	ini_set('display_errors', '0');
	register_shutdown_function('ts_report');
	ob_start();
	include($tsDir . '/' . $tsFile);

?>
