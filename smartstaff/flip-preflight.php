<?php

	/*
	/* READ-ONLY. Is <docroot>/ajax/crew ready for PHP 8.3 (G27-36)?
	/*
	/* CLI ONLY, from cPanel Terminal, with the 8.3 binary:
	/*   /opt/alt/php83/usr/bin/php flip-preflight.php <docroot>
	/* It reads code with the comments stripped. Prints file names, never contents.
	/* Exit: 0 ready, 1 not ready, 2 wrong usage.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	ini_set('display_errors', '1');   /* off here by default, which hides a crash */

	$root = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	if (PHP_VERSION_ID < 80300 || !is_dir($root . '/ajax/crew'))
	{
		fwrite(STDERR, "usage: /opt/alt/php83/usr/bin/php flip-preflight.php <docroot>\n");
		exit(2);
	}

	/* Decided 15 Dec 2026: these load an old library and stay on 5.6. */
	$pinned = array('admin-set-crew-photo.php', 'get-workslip.php', 'send-sms.php');
	$bad    = 0;

	function check($what, $got, $want)
	{
		global $bad;
		sort($got);
		sort($want);
		$ok = ($got === $want);
		$bad += $ok ? 0 : 1;
		echo ($ok ? 'ok     ' : 'STOP   ') . $what . ': ' . (count($got) ? implode(' ', $got) : 'none') . "\n";
	}

	$files = glob($root . '/ajax/crew/*.php');
	$lib = $full = $mysql = $charset = $nullCount = array();

	foreach ($files as $f)
	{
		$name = basename($f);
		$code = php_strip_whitespace($f);

		if (preg_match('#\b(include|require)(_once)?\b[^;]*\blib/#', $code))
			$lib[] = $name;
		if (preg_match('#\b(include|require)(_once)?\b[^;]*\.\./global\.php#', $code) && strpos($code, 'SS_NO_SMARTY') === false)
			$full[] = $name;
		if (preg_match('/(?<![\w>:$\'"])mysql_\w+\s*\(/', $code))
			$mysql[] = $name;
		if (preg_match('/mysqli_connect\s*\(|new\s+mysqli\b/', $code) && strpos($code, 'set_charset') === false)
			$charset[] = $name;

		/* $db->select() gives NULL for no rows; count(NULL) is fatal on 8. */
		if (!in_array($name, $pinned, true) && preg_match_all('/(\$\w+)\s*=\s*\$db->select\(/', $code, $m))
			foreach (array_unique($m[1]) as $var)
				if (preg_match('/\bcount\(\s*' . preg_quote($var, '/') . '\s*\)/', $code) && !preg_match('/is_array\(\s*' . preg_quote($var, '/') . '\s*\)/', $code))
					$nullCount[] = $name;
	}

	$syntax = array();
	foreach (array_merge($files, array($root . '/global.php'), glob($root . '/classes/*.php')) as $f)
	{
		/* exec() is switched off on this host, so no "php -l". */
		try
		{
			token_get_all(file_get_contents($f), TOKEN_PARSE);
		}
		catch (ParseError $e)
		{
			$syntax[] = basename($f);
		}
	}

	$class = php_strip_whitespace($root . '/classes/class.accounting.php');

	echo date('D j M H:i') . '  ' . $root . '  ' . count($files) . " files\n";
	check('load an old library', $lib, $pinned);
	check('full SmartStaff start-up', array_diff($full, $pinned), array());
	check('old mysql_ calls', $mysql, array());
	check('own database link, no charset', $charset, array());
	check('count() of an empty result', array_unique($nullCount), array());
	check('syntax errors on 8.3', $syntax, array());
	check('invoicing fix missing', preg_match('/\bcount\(\s*\$(calls|callInfo|invoiceLines|callsUsed)\s*\)/', $class) ? array('class.accounting.php') : array(), array());

	$ht = $root . '/ajax/crew/.htaccess';
	echo 'info   .htaccess: ' . (is_file($ht) ? filesize($ht) . ' bytes, ' . (strpos(file_get_contents($ht), 'alt-php') === false ? 'no PHP version line' : 'HAS a PHP version line') : 'none') . "\n";
	$log = $root . '/ajax/crew/error_log';
	echo 'info   fatal errors in the log so far: ' . (is_file($log) ? substr_count(file_get_contents($log), 'PHP Fatal') : 0) . "\n";
	echo $bad ? "NOT READY\n" : "READY\n";
	exit($bad ? 1 : 0);

?>
