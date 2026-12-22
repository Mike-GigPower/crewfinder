<?php

	/*
	/* Runs one READ-ONLY report endpoint as if an admin had asked for it, and
	/* prints a fingerprint of the answer, never the answer. For checking that a
	/* changed file, or another PHP version, gives the same result on real data.
	/*
	/* CLI ONLY, from cPanel Terminal. Keep it OUTSIDE every docroot.
	/*   php run-report-as-admin.php <docroot> <folder holding the endpoint> <endpoint.php> [name=value]
	/*   php run-report-as-admin.php <docroot> accented        3 booking IDs whose call names have accents
	/*
	/* cohort.php skips its own goat_user_cohort() when one exists already; that is
	/* how this stands in for a login. It needs a shell on the server, so it opens
	/* nothing that the shell does not.
	/*
	/* PHP 5.x -- array(), no ??, tabs.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$rrRoot = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$rrDir  = isset($argv[2]) ? rtrim($argv[2], '/') : '';
	$rrFile = isset($argv[3]) ? $argv[3] : '';
	$rrFind = ($rrDir === 'accented');

	if (!is_file($rrRoot . '/global.php')
	 || (!$rrFind && !in_array($rrFile, array('get-booking-figures.php', 'get-performance.php', 'get-performance-cost.php'), true)))
	{
		fwrite(STDERR, "usage: php run-report-as-admin.php <docroot> <folder> <report.php> [name=value] | <docroot> accented\n");
		exit(2);
	}

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_GET = array();
	if (isset($argv[4]))
		parse_str($argv[4], $_GET);
	chdir($rrRoot . '/ajax/crew');

	if ($rrFind)
	{
		define('SS_NO_SMARTY', true);
		include($rrRoot . '/global.php');
		$r = mysqli_query(db::getInstance()->connection,
			"SELECT bookingID FROM calls WHERE HEX(CONVERT(call_name USING utf8mb4)) REGEXP '^(..)*[89A-F]'
			  GROUP BY bookingID ORDER BY bookingID DESC LIMIT 3");
		while ($r && $row = mysqli_fetch_row($r))
			echo (int) $row[0] . "\n";
		exit(0);
	}

	/* Mike's own SmartStaff user, already named in get-performance-cost.php. */
	function goat_cohort_for_user($userID) { return 'admin'; }
	function goat_user_cohort()
	{
		$_SESSION[SITE_KEY]['userID'] = 10261;
		return 'admin';
	}

	function rr_plain($v)
	{
		/* 5.6 and 8.3 print the same float differently; compare to 4 decimals. */
		if (is_array($v))
		{
			$out = array();
			foreach ($v as $k => $x)
				if ($k !== 'generated_at' && $k !== 'generated')
					$out[] = $k . '=' . rr_plain($x);
			return '{' . implode(',', $out) . '}';
		}
		if (is_int($v) || is_float($v))
			return sprintf('%.4f', $v);
		return is_string($v) ? '"' . $v . '"' : var_export($v, true);
	}

	function rr_report()
	{
		global $rrFile;

		$body = '';
		while (ob_get_level() > 0)
			$body = ob_get_clean() . $body;

		$code = http_response_code();
		$json = json_decode($body, true);
		echo str_pad($rrFile, 26) . 'PHP ' . PHP_VERSION . '  HTTP ' . (is_int($code) ? $code : 200) . '  ';

		if (!is_array($json))
		{
			$e = error_get_last();
			echo 'NOT JSON (' . strlen($body) . ' bytes)' . ($e ? ' ' . strtok($e['message'], "\n") : '') . "\n";
			return;
		}
		if (isset($json['error']))
		{
			echo 'error: ' . $json['error'] . "\n";
			return;
		}

		$plain = rr_plain($json);
		echo strlen($plain) . ' chars, accented ' . preg_match_all('/[^\x00-\x7F]/u', $plain, $m)
			. ', damaged ' . (substr_count($plain, "\xEF\xBF\xBD") + preg_match_all('/\?{2,}/', $plain, $m))
			. ', ' . substr(sha1($plain), 0, 12) . "\n";
	}

	ini_set('display_errors', '0');
	register_shutdown_function('rr_report');
	ob_start();
	include($rrDir . '/' . $rrFile);

?>
