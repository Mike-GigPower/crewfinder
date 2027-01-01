<?php

	/*
	/* One crew member's workslips, for the web GOAT. CHANGES NOTHING. Read ops-write-lib.php
	/* first: the same key, switch and person. GOAT 27 project doc: DESIGN-web-crew-workslips.
	/*
	/* POST {"kind": "list", "user_id": 5925}
	/*        {"ok":true,"weeks":[1798700000]}   newest first, as my-workslips.php
	/*      {"kind": "open", "user_id": 5925, "week_ending": 1798700000}
	/*        the PDF's own bytes, never changed. Anything else is JSON.
	/*
	/* Refused: {"saved":false,"code":...,"error":...}
	/*   403 crew    that person is not crew. Nobody can look up an office person's pay here
	/*   404 missing no such person, or nothing for that week
	/*   502 doc | slow    503 service | site
	/*
	/* The PDF is get-workslip.php's, fetched as Crew Hub fetches it, with the server's own
	/* service key (goat-service-key.php). Fetched and not run from here because it stays on
	/* PHP 5.6 for its PDF library (ajax/crew's .htaccess), and this file doesn't.
	/*
	/* THE KEY ONLY EVER GOES TO $goatCwSites: this folder's own site, over https. Never to the
	/* address in the request, which whoever is asking chooses.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$goatCwSites = array(
		'/home/smartst/public_html/ajax/crew'                     => 'https://smartstaffsolutions.com',
		'/home/smartst/test.smartstaffsolutions.com/ajax/crew'    => 'https://test.smartstaffsolutions.com'
	);

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$kind   = isset($body['kind']) ? $body['kind'] : null;
	$userID = isset($body['user_id']) ? $body['user_id'] : null;
	$week   = isset($body['week_ending']) ? $body['week_ending'] : null;

	if (!in_array($kind, array('list', 'open'), true) || !is_int($userID) || $userID <= 0
	    || ($kind === 'open' && (!is_int($week) || $week <= 0 || $week > 4294967295)))
		goat_ops_refuse(400, 'body', 'That is not something this can look up');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(500, 'database', 'The database could not be reached');

	try
	{
		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($userID));
		$group = $q->fetchColumn();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Nobody has that number');

		if ((int) $group !== 3)
			goat_ops_refuse(403, 'crew', 'That person is not crew');

		$q = $pdo->prepare('SELECT DISTINCT week_ending FROM accounting WHERE userID = ? AND week_ending > 0 ORDER BY week_ending DESC');
		$q->execute(array($userID));
		$weeks = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-workslips: ' . $e->getCode());
		goat_ops_refuse(500, 'database', 'The workslips could not be read');
	}

	if ($kind === 'list')
		die(json_encode(array('ok' => true, 'weeks' => $weeks)));

	if (!in_array($week, $weeks, true))
		goat_ops_refuse(404, 'missing', 'There is no workslip for that week');

	$folder = realpath(dirname(__FILE__));

	if (!isset($goatCwSites[$folder]))
		goat_ops_refuse(503, 'site', 'This copy does not know its own address');

	if (!defined('GOAT_SERVICE_KEY') || !is_string(GOAT_SERVICE_KEY) || strlen(GOAT_SERVICE_KEY) < 32)
		goat_ops_refuse(503, 'service', 'SmartStaff has no service key here');

	$curl = curl_init($goatCwSites[$folder] . '/ajax/crew/get-workslip.php?week_ending=' . $week . '&userID=' . $userID);
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 50,
		CURLOPT_HTTPHEADER     => array('X-Goat-Service-Key: ' . GOAT_SERVICE_KEY),
		CURLOPT_USERAGENT      => 'THE GOAT (web)'
	));
	$file   = curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
	$error  = curl_errno($curl);
	curl_close($curl);

	/* The status proves nothing: an error page can be a 200 too. What came back does. */
	if ($status !== 200 || !is_string($file) || strpos($file, '%PDF') !== 0)
	{
		error_log('ops-crew-workslips: came back wrong: HTTP ' . $status . ', curl ' . $error . ', ' . (is_string($file) ? strlen($file) : 0) . ' bytes');
		goat_ops_refuse(502, $error === CURLE_OPERATION_TIMEDOUT ? 'slow' : 'doc', 'SmartStaff did not return the workslip');
	}

	header('Content-Type: application/pdf');
	header('Content-Length: ' . strlen($file));
	echo $file;

?>
