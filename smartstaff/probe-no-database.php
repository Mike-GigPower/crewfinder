<?php

	/*
	/* What does an endpoint answer when the database refuses the connection?
	/*
	/* CLI ONLY, from cPanel Terminal, one endpoint per run:
	/*   php probe-no-database.php <docroot> <endpoint.php>
	/*
	/* Runs the REAL endpoint and the REAL global.php from <docroot>, with the
	/* connection settings pointed at a closed port, in this process only. The
	/* site is not touched and no database is contacted, so nothing can be read
	/* or written. Keep this file OUTSIDE the docroot.
	/*
	/* Prints the HTTP status, the error text, and how many rows each list held.
	/* Never prints a body. If the settings did not take and the endpoint reached
	/* a database after all, it says so and prints nothing else.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$probeAllowed = array(
		'list-crew-bulk.php', 'list-venues-bulk.php', 'get-calls-bulk.php',
		'get-bookings-bulk.php', 'get-open-offers-bulk.php',
		'get-pending-acks-bulk.php', 'get-induction-exceptions-bulk.php',
		'whoami.php'
	);

	$probeRoot = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$probeFile = isset($argv[2]) ? $argv[2] : '';

	if (!in_array($probeFile, $probeAllowed, true) || !is_file($probeRoot . '/global.php'))
	{
		fwrite(STDERR, "usage: php probe-no-database.php <docroot> <one of: " . implode(' ', $probeAllowed) . ">\n");
		exit(2);
	}

	/* First define() wins, so config.php's own values are ignored. */
	ini_set('mysqli.default_port', '1');
	define('DB_HOST', '127.0.0.1');
	define('DB_USERNAME', 'probe');
	define('DB_PASSWORD', 'probe');
	define('DB_DATABASE', 'probe');

	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_GET = array('start' => date('Y-m-d'), 'end' => date('Y-m-d', time() + 7 * 86400));

	/* The same key Crew Hub sends, so a gate is not what stops us. Not printed. */
	$probeKey = $probeRoot . '/ajax/crew/goat-service-key.php';
	if (is_file($probeKey))
		include($probeKey);
	if (defined('GOAT_SERVICE_KEY'))
		$_SERVER['HTTP_X_GOAT_SERVICE_KEY'] = GOAT_SERVICE_KEY;

	function probe_report()
	{
		global $probeFile;

		$body = '';
		while (ob_get_level() > 0)
			$body = ob_get_clean() . $body;

		$code = http_response_code();
		$out  = str_pad($probeFile, 36) . 'HTTP ' . (is_int($code) ? $code : 200) . '  ';

		if (class_exists('db', false) && db::getInstance()->connection instanceof mysqli)
		{
			echo $out . "STOP: this reached a database. Result ignored.\n";
			return;
		}

		/* PHP warnings can come before the JSON. */
		$json = null;
		for ($at = strpos($body, '{'); $at !== false && $json === null; $at = strpos($body, '{', $at + 1))
			$json = json_decode(substr($body, $at), true);

		if (!is_array($json))
			$out .= 'no JSON (' . strlen($body) . ' bytes)';
		else if (!empty($json['error']))
			$out .= 'error: ' . $json['error'];
		else
		{
			$out .= 'SUCCESS with';
			foreach ($json as $k => $v)
				if (is_array($v))
					$out .= ' ' . $k . '=' . count($v);
		}

		echo $out . "\n";
	}

	ini_set('display_errors', '0');
	ini_set('log_errors', '0');
	register_shutdown_function('probe_report');
	chdir($probeRoot . '/ajax/crew');
	ob_start();
	include($probeRoot . '/ajax/crew/' . $probeFile);

?>
