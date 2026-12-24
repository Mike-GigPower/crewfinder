<?php

	/*
	/* Do the office notes files still give the same answers? READ-ONLY.
	/*
	/* CLI ONLY, from cPanel Terminal. Keep it OUTSIDE every docroot.
	/*   php check-office-notes.php <docroot> bulk     everyone who has a note, in one call
	/*   php check-office-notes.php <docroot> 1        the person with the most notes
	/*   php check-office-notes.php <docroot> 2        the person with the next most, and so on
	/*
	/* Runs the site's REAL endpoint as an admin and prints counts, size, time and
	/* a fingerprint. Never a name, an id or a word of a note. The same
	/* fingerprint before and after a change means the same answer.
	/*
	/* Whom to ask about comes from the OLD table, which stays readable after the
	/* move, so the same people are compared on both sides of it.
	/*
	/* cohort.php skips its own goat_user_cohort() when one exists already; that
	/* is how this stands in for a login (as run-report-as-admin.php does).
	/* PHP 5.6 to 8.3.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$cnRoot = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$cnWhat = isset($argv[2]) ? $argv[2] : '';

	if (!is_file($cnRoot . '/ajax/crew/office-notes-get.php') || ($cnWhat !== 'bulk' && !preg_match('/^[1-9][0-9]?$/', $cnWhat)))
	{
		fwrite(STDERR, "usage: php check-office-notes.php <docroot> bulk | <1 to 99>\n");
		exit(2);
	}

	/* The endpoint reads its request from php://input, which a shell can't fill. */
	class CnInput
	{
		public static $text = '';
		public $context;
		private $at = 0;
		private $real = null;

		public function stream_open($path, $mode, $options, &$opened)
		{
			if ($path === 'php://input')
				return true;
			stream_wrapper_restore('php');
			$this->real = fopen($path, $mode);
			stream_wrapper_unregister('php');
			stream_wrapper_register('php', 'CnInput');
			return $this->real !== false;
		}
		public function stream_read($n)
		{
			if ($this->real)
				return fread($this->real, $n);
			$s = substr(self::$text, $this->at, $n);
			$this->at += strlen($s);
			return $s;
		}
		public function stream_write($s) { return $this->real ? fwrite($this->real, $s) : 0; }
		public function stream_eof()     { return $this->real ? feof($this->real) : $this->at >= strlen(self::$text); }
		public function stream_stat()    { return array(); }
		public function stream_set_option($a, $b, $c) { return false; }
	}

	/* Mike's own SmartStaff user, as in run-report-as-admin.php. */
	function goat_cohort_for_user($userID) { return 'admin'; }
	/*
	/* Every endpoint asks this once global.php has connected and before it reads
	/* its request, so this is where the request is filled in, on the site's own
	/* connection.
	*/
	function goat_user_cohort()
	{
		global $cnWhat, $cnAsked, $cnStart;

		$_SESSION[SITE_KEY]['userID'] = 10261;
		if ($cnAsked)
			return 'admin';
		$cnAsked = true;

		$r = mysqli_query(db::getInstance()->connection, 'SELECT user_id FROM crew_record_notes WHERE deleted_at IS NULL GROUP BY user_id ORDER BY COUNT(*) DESC, user_id LIMIT '
			. ($cnWhat === 'bulk' ? '3000' : ((int) $cnWhat - 1) . ', 1'));
		$ids = array();
		while ($r && ($row = mysqli_fetch_row($r)))
			$ids[] = (int) $row[0];
		if (count($ids) === 0)
		{
			echo '{"error":"found nobody with a note to ask about"}';
			exit;
		}
		CnInput::$text   = json_encode(array('user_ids' => $ids));
		$_GET['subject'] = (string) $ids[0];
		$cnStart = microtime(true);
		return 'admin';
	}

	/* Same answer, whatever order the keys come in. */
	function cn_plain($v)
	{
		if (!is_array($v))
			return json_encode($v);
		$list = ($v === array() || array_keys($v) === range(0, count($v) - 1));
		if (!$list)
			ksort($v);
		$out = array();
		foreach ($v as $k => $x)
			$out[] = ($list ? '' : $k . ':') . cn_plain($x);
		return '[' . implode(',', $out) . ']';
	}

	function cn_report()
	{
		global $cnWhat, $cnStart, $cnRoot;

		$ms   = round((microtime(true) - $cnStart) * 1000);
		$body = '';
		while (ob_get_level() > 0)
			$body = ob_get_clean() . $body;
		$json  = json_decode($body, true);
		$code  = http_response_code();
		$store = file_exists($cnRoot . '/ajax/crew/goat-notes-settings.php') ? 'web GOAT ' : 'old table';
		echo str_pad($cnWhat, 5) . 'PHP ' . PHP_VERSION . '  ' . $store . '  HTTP ' . (is_int($code) ? $code : 200) . '  ';

		if (!is_array($json) || empty($json['ok']) || !isset($json['notes']))
		{
			$e = error_get_last();
			echo 'NOT AN ANSWER: ' . (isset($json['error']) ? $json['error'] : ($e ? strtok($e['message'], "\n") : strlen($body) . ' bytes')) . "\n";
			return;
		}

		$notes = count($json['notes']);
		if ($cnWhat === 'bulk')
		{
			$people = $notes;
			$notes  = 0;
			foreach ($json['notes'] as $n)
				$notes += $n['count'];
			echo $people . ' people, ';
		}
		echo $notes . ' notes, ' . round(strlen($body) / 1024) . ' KB, ' . $ms . ' ms, ' . substr(sha1(cn_plain($json)), 0, 16) . "\n";
	}

	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST']   = 'localhost';
	$_SERVER['REQUEST_METHOD'] = ($cnWhat === 'bulk') ? 'POST' : 'GET';
	chdir($cnRoot . '/ajax/crew');
	ini_set('display_errors', '0');

	if ($cnWhat === 'bulk')
	{
		stream_wrapper_unregister('php');
		stream_wrapper_register('php', 'CnInput');
	}
	else
	{
		$_GET = array('subject' => '0');
	}

	$cnAsked = false;
	$cnStart = microtime(true);
	register_shutdown_function('cn_report');
	ob_start();
	include($cnRoot . '/ajax/crew/office-notes-' . ($cnWhat === 'bulk' ? 'bulk' : 'get') . '.php');
