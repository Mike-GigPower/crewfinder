<?php

	/*
	/* Can we move a table out of SmartStaff safely? Two questions:
	/*
	/*   1. LOCK: do triggers on an old table refuse every kind of change?
	/*   2. REACH: can this server's PHP call the web GOAT over HTTPS, with the
	/*      certificate checked, and how long does it take?
	/*
	/* CLI ONLY, from cPanel Terminal, on the DEV COPY:
	/*   php prove-table-move.php /home/smartst/test.goat27.smartstaffsolutions.com
	/*
	/* It refuses to run anywhere else. It makes its own two small tables with
	/* made-up rows, tries to change them, and drops them. No existing table is
	/* read or changed. The web check asks for the sign-in page only and sends
	/* nothing about anyone.
	/*
	/* Exit: 0 all as needed, 1 something is not, 2 refused to run.
	/* PHP 5.6 to 8.3.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$root   = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$failed = 0;
	$link   = null;
	$made   = array();
	$done   = false;

	function refuse($why)
	{
		global $done;
		$done = true;
		echo 'REFUSED: ' . $why . "\n";
		exit(2);
	}

	function finish()
	{
		global $link, $made, $done;
		if ($link instanceof mysqli)
		{
			foreach ($made as $t)
				echo (@mysqli_query($link, 'DROP TABLE IF EXISTS `' . $t . '`') ? 'dropped ' : 'COULD NOT DROP ') . $t . "\n";
		}
		$made = array();
		$e = error_get_last();
		if (!$done)
			echo 'STOPPED: ' . ($e ? strtok($e['message'], "\n") : 'no reason given') . "\n";
	}
	register_shutdown_function('finish');

	function line($ok, $what, $note)
	{
		global $failed;
		if (!$ok)
			$failed++;
		echo ($ok ? 'ok    ' : 'NOT OK ') . str_pad($what, 34) . $note . "\n";
	}

	function need($sql)
	{
		global $link;
		if (!mysqli_query($link, $sql))
			refuse('a set-up step failed: ' . mysqli_error($link));
	}

	function rows_of($t)
	{
		global $link;
		$r = mysqli_query($link, 'SELECT id, user_id, body, origin_key FROM `' . $t . '` ORDER BY id');
		$out = array();
		while ($r && ($x = mysqli_fetch_row($r)))
			$out[] = implode('|', $x);
		return $r ? implode("\n", $out) : 'unreadable';
	}

	if ($root === '' || basename((string) realpath($root)) !== 'test.goat27.smartstaffsolutions.com' || !is_file($root . '/global.php'))
		refuse('usage: php prove-table-move.php <the dev copy\'s folder>');

	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	chdir($root . '/ajax/crew');
	define('SS_NO_SMARTY', true);
	include($root . '/global.php');
	ini_set('display_errors', '0');

	$link = db::getInstance()->connection;
	if (!($link instanceof mysqli))
		refuse('no database connection');
	mysqli_report(MYSQLI_REPORT_OFF);

	$r  = mysqli_query($link, 'SELECT DATABASE(), VERSION()');
	$db = $r ? mysqli_fetch_row($r) : array('', '');
	if ($db[0] !== 'smartst_goat27')
		refuse('the database is not the dev copy\'s');

	echo 'PHP ' . PHP_VERSION . ', database ' . $db[1] . "\n\n1. LOCK\n";

	foreach (array('InnoDB', 'MyISAM') as $engine)
	{
		$t = 'g27_proof_' . strtolower($engine) . '_' . getmypid();
		need('CREATE TABLE `' . $t . '` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, body TEXT NOT NULL, origin_key VARCHAR(80) NULL, UNIQUE KEY uq (user_id, origin_key)) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4');
		$made[] = $t;
		need("INSERT INTO `$t` (user_id, body, origin_key) VALUES (999999, 'made up one', 'k1'), (999999, 'made up two', 'k2')");

		foreach (array('INSERT', 'UPDATE', 'DELETE') as $act)
		{
			if (!mysqli_query($link, 'CREATE TRIGGER `' . $t . '_' . strtolower($act) . '` BEFORE ' . $act . ' ON `' . $t . "` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'This table has moved to GOAT 27'"))
				refuse('could not make the ' . $act . ' lock: ' . mysqli_error($link));
		}

		$before = rows_of($t);
		$tries  = array(
			'insert'                    => "INSERT INTO `$t` (user_id, body) VALUES (999999, 'x')",
			'insert ignore'             => "INSERT IGNORE INTO `$t` (user_id, body, origin_key) VALUES (999999, 'x', 'k3')",
			'insert or update'          => "INSERT INTO `$t` (user_id, body, origin_key) VALUES (999999, 'x', 'k1') ON DUPLICATE KEY UPDATE body = 'x'",
			'replace'                   => "REPLACE INTO `$t` (id, user_id, body) VALUES (1, 999999, 'x')",
			'update'                    => "UPDATE `$t` SET body = 'x' WHERE id = 1",
			'update ignore'             => "UPDATE IGNORE `$t` SET body = 'x' WHERE id = 1",
			'delete'                    => "DELETE FROM `$t` WHERE id = 1",
			'delete ignore'             => "DELETE IGNORE FROM `$t` WHERE id = 1"
		);
		foreach ($tries as $name => $sql)
		{
			$ran   = mysqli_query($link, $sql);
			$errno = mysqli_errno($link);
			$same  = (rows_of($t) === $before);
			line($ran === false && $same, $engine . ' ' . $name,
				($ran === false ? 'refused (' . $errno . ')' : 'NO ERROR GIVEN') . ($same ? ', rows unchanged' : ', ROWS CHANGED'));
		}
		line(rows_of($t) === $before && $before !== 'unreadable' && $before !== '', $engine . ' still readable', '2 rows');

		/* Triggers are not expected to stop this one. Reported, not counted. */
		$ran = mysqli_query($link, "TRUNCATE TABLE `$t`");
		echo 'note  ' . str_pad($engine . ' truncate', 34) . ($ran ? "not stopped (expected; nothing of ours should use it)\n" : "refused\n");
	}

	echo "\n2. REACH\n";
	if (!function_exists('curl_init'))
	{
		line(false, 'curl', 'not available in this PHP');
	}
	else
	{
		for ($i = 1; $i <= 3; $i++)
		{
			$c = curl_init('https://goat.gigpower.com/login');
			curl_setopt_array($c, array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT        => 15,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2
			));
			$body = curl_exec($c);
			$code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
			line($body !== false && $code === 200, 'web GOAT try ' . $i,
				'HTTP ' . $code . ', ' . round(curl_getinfo($c, CURLINFO_TOTAL_TIME) * 1000) . ' ms' . ($body === false ? ', ' . curl_error($c) : ''));
			unset($c);
		}
	}

	$done = true;
	echo "\n" . ($failed === 0 ? 'ALL AS NEEDED' : $failed . ' NOT AS NEEDED') . "\n";
	exit($failed === 0 ? 0 : 1);
