<?php

	/*
	/* Runs the REAL invoicing class on made-up bookings, and checks it.
	/*
	/* CLI ONLY, from cPanel Terminal, on the TEST docroot:
	/*   php test-invoice-regenerate.php <docroot> <class.accounting.php to test>
	/*
	/* NO REAL ROW IS READ OR WRITTEN in the six tables below. Each is shadowed by
	/* an empty TEMPORARY table of the same name on this script's own connection,
	/* which is the one connection the class uses. They vanish when it ends. It
	/* refuses to run unless every shadow is in place and the database is the test
	/* one. paygrades is read for rates and never written.
	/*
	/* Exit: 0 all passed, 1 a check failed, 2 refused to run. A PHP fatal prints
	/* STOPPED and exits 255.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$root      = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$classFile = isset($argv[2]) ? realpath($argv[2]) : false;
	$shadowed  = array('invoices', 'invoice_lines', 'calls', 'accounting', 'call_crew_map', 'bookings');
	$failed    = 0;
	$finished  = false;

	function refuse($why)
	{
		global $finished;
		$finished = true;
		echo 'REFUSED: ' . $why . "\n";
		exit(2);
	}

	function stopped()
	{
		global $finished;
		$e = error_get_last();
		if (!$finished)
			echo 'STOPPED: ' . ($e ? strtok($e['message'], "\n") . ' (' . basename($e['file']) . ' line ' . $e['line'] . ')' : 'no reason given') . "\n";
	}
	register_shutdown_function('stopped');

	if ($classFile === false || !is_file($root . '/global.php'))
		refuse('usage: php test-invoice-regenerate.php <docroot> <class.accounting.php>');
	if (basename(realpath($root)) !== 'test.smartstaffsolutions.com')
		refuse('the docroot is not the test site');

	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	$_SERVER['HTTP_HOST']   = 'localhost';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	chdir($root . '/ajax/crew');
	define('SS_NO_SMARTY', true);
	include_once($classFile);   /* before global.php, whose autoloader would load the site's own copy */
	include($root . '/global.php');
	ini_set('display_errors', '0');

	$link = db::getInstance()->connection;
	if (!($link instanceof mysqli))
		refuse('no database connection');

	function q($sql)
	{
		global $link;
		$r = mysqli_query($link, $sql);
		if ($r === false)
			refuse(mysqli_error($link) . ' in: ' . $sql);
		return $r;
	}

	function rows($sql)
	{
		$out = array();
		$r   = q($sql);
		while ($row = mysqli_fetch_row($r))
			$out[] = implode(' | ', $row);
		return $out;
	}

	$name = rows('SELECT DATABASE()');
	if ($name[0] !== 'smartst_test')
		refuse('the database is ' . $name[0] . ', not smartst_test');

	$used = new ReflectionClass('accounting');
	if ($used->getFileName() !== $classFile)
		refuse('a different accounting class was loaded: ' . $used->getFileName());

	q("SET SESSION sql_mode = ''");

	/* Fresh, empty shadows for every scenario. */
	function shadows()
	{
		global $shadowed;

		foreach ($shadowed as $t)
		{
			q('DROP TEMPORARY TABLE IF EXISTS `' . $t . '`');
			q('CREATE TEMPORARY TABLE `g27_shadow` LIKE `' . $t . '`');
			q('ALTER TABLE `g27_shadow` RENAME TO `' . $t . '`');

			$create = rows('SHOW CREATE TABLE `' . $t . '`');
			$count  = rows('SELECT COUNT(*) FROM `' . $t . '`');
			if (strpos($create[0], 'CREATE TEMPORARY TABLE') === false || $count[0] !== '0')
				refuse('no temporary copy of ' . $t);
		}
	}

	/* A call with two crew. $withPay false = closed, but no pay rows. */
	function call($id, $date, $locked, $pubhol = 0, $withPay = true)
	{
		global $acct;

		q("INSERT INTO calls (id, bookingID, call_name, start_date, start_time, est_length, call_locked, invoiceID, invoice_generated, is_pubhol, is_pubhol_tomorrow)
		   VALUES ($id, 1, 'Call $id', " . strtotime($date) . ", '08:00:00', 14, $locked, 0, 0, $pubhol, 0)");

		foreach (array(1, 2) as $n)
			q("INSERT INTO call_crew_map (crewmapID, callID, userID, status, `on`, `off`, `break`, break_night, callrate, callrate_night, callchargeout, callchargeout_night, callpaygradeID)
			   VALUES (" . ($id * 10 + $n) . ", $id, " . (900000000 + $n) . ", 5, '08:00:00', '22:00:00', '00:30:00', '00:00:00', 30.15, 33.35, 50.35, 60.45, 10)");

		if ($withPay)
			$acct->generateCallData($id);
	}

	function lines()
	{
		return rows("SELECT CONCAT('invoice ', invoiceID, ', call ', callID), COUNT(*), ROUND(SUM(hours * qty * chargeout_rate), 2)
		               FROM invoice_lines GROUP BY invoiceID, callID ORDER BY invoiceID, callID");
	}

	function marks()
	{
		return rows("SELECT CONCAT('call ', id), invoiceID, invoice_generated FROM calls ORDER BY id");
	}

	function check($what, $ok)
	{
		global $failed;
		echo ($ok ? 'ok    ' : 'FAIL  ') . $what . "\n";
		if (!$ok)
			$failed++;
	}

	/* Invoice 1 = calls 1 and 2. Invoice 2 = call 3. Call 4 closed, not invoiced. */
	function staged()
	{
		global $acct;

		shadows();
		q("INSERT INTO bookings (id, name) VALUES (1, 'Made up')");
		call(1, '2026-12-21', 1);
		call(2, '2026-12-20', 1);
		$acct->generateAccountingData(1, 0);
		call(3, '2026-12-25', 1, 1);
		$acct->generateAccountingData(1, 0);
		call(4, '2026-12-22', 1);
	}

	$acct = accounting::getInstance();
	echo 'PHP ' . PHP_VERSION . ', class ' . substr(hash_file('sha256', $classFile), 0, 16) . "\n";

	/* ---- crashes on PHP 8 before the count() fix ---- */
	shadows();
	call(1, '2026-12-21', 1, 0, false);
	$acct->generateAccountingData(1, 0);
	check('a closed call with no pay rows does not crash', count(rows('SELECT id FROM invoices')) === 1);

	shadows();
	$acct->generateAccountingData(1, 0);
	check('a booking with no closed calls does not crash', count(rows('SELECT id FROM invoices')) === 1);

	$acct->deleteInvoice(1);
	check('an invoice with no lines can be deleted', count(rows('SELECT id FROM invoices')) === 0);

	/* ---- a booking invoiced in two stages ---- */
	staged();
	$lines = lines();
	$marks = marks();
	echo "--- made-up booking, invoiced in two stages\n" . implode("\n", $lines) . "\n" . implode("\n", $marks) . "\n";
	echo "--- every invoice line\n" . implode("\n", rows('SELECT invoiceID, callID, start_date, start_time, end_time, hours, chargeout_rate, qty, break_time, description FROM invoice_lines ORDER BY id')) . "\n---\n";
	check('two invoices, three calls charged', count($lines) === 3 && $lines[0] !== '' && strpos($lines[2], 'invoice 2, call 3') === 0);

	$acct->generateAccountingData(1, 1);
	check('Generate on invoice 1 keeps to its own calls', lines() === $lines);
	check('call 4 is still waiting to be invoiced', marks() === $marks);

	$acct->generateAccountingData(1, 2);
	check('Generate on invoice 2 keeps to its own calls', lines() === $lines && marks() === $marks);

	q("UPDATE call_crew_map SET `off` = '14:00:00' WHERE callID = 2");
	$acct->generateCallData(2);
	$acct->generateAccountingData(1, 1);
	$after = lines();
	check('Generate picks up corrected times on call 2, and nothing else',
		count($after) === 3 && $after[0] === $lines[0] && $after[1] !== $lines[1] && $after[2] === $lines[2]);

	staged();
	q("UPDATE invoices SET call_list = '' WHERE id = 1");
	$acct->generateAccountingData(1, 1);
	check('an invoice with no record of its calls is left alone', lines() === $lines && marks() === $marks);

	$finished = true;
	echo $failed ? $failed . " FAILED\n" : "ALL PASSED\n";
	exit($failed ? 1 : 0);

?>
