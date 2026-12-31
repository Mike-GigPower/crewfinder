<?php

	/*
	/* SMARTSTAFF'S OWN ACCOUNTING DOCUMENTS, FOR THE WEB GOAT. CHANGES NOTHING. GOAT 27
	/* project doc: DESIGN-web-accounting, section 12.
	/*
	/* POST {"doc": "invoice", "id": 34332}                 the invoice PDF
	/*      {"doc": "wages",   "id": 1798700000}            a pay run's Employment Hero file
	/*      {"doc": "print",   "id": 1798700000}            everybody's workslips, to print
	/*      {"doc": "slip",    "id": 1798700000, "crew": 7} one person's workslip PDF
	/*
	/* The answer is the document's own bytes, never changed. Anything else is JSON.
	/*
	/* THE SAME KEY, SWITCH AND PERSON AS ops-accounting.php (read its top first), and the
	/* same goat_accounting_gate(): invoicing for an invoice, payroll for the rest.
	/*
	/* WHY IT SIGNS IN. invoice.php and workslips.php open only for a signed-in admin. So,
	/* AFTER every check has passed, this makes a sign-in for the person asking, fetches the
	/* one address below with it, and ends it. A few seconds, on this server only:
	/*
	/*   - its number is 40 random characters. It's never sent to anybody, logged or printed
	/*   - it's ended as soon as the page has answered, and again if this file is cut short
	/*   - the address is one of the first three in $goatOdPages. Those two pages can also email an
	/*     invoice and CLOSE A PAY WEEK: never add an address that isn't only to look
	/*   - it goes to 'site' in the settings file, never to the address in the request, which
	/*     whoever is asking chooses. No 'site', no documents:
	/*
	/*   return array('key_sha256' => '64 hex characters', 'site' => 'https://...');
	/*
	/* "slip" NEEDS NO SIGN-IN: get-workslip.php is fetched as Crew Hub fetches it, with the
	/* server's own service key (goat-service-key.php), which goes nowhere else. It's fetched
	/* and not run from here because it stays on PHP 5.6 for its PDF library (ajax/crew's
	/* .htaccess), and this file doesn't.
	/*
	/* PHP 7 or later (random_bytes).
	*/

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	function goat_od_refuse($status, $code, $message)
	{
		http_response_code((int) $status);
		header('Content-Type: application/json');
		die(json_encode($code === null ? array('error' => $message) : array('code' => $code, 'error' => $message)));
	}

	/* These two stand in for cohort.php's, for this request only. */
	function goat_cohort_for_user($userID)
	{
		$userID = (int) $userID;

		if ($userID <= 0)
			return 'crew';

		$res = mysqli_query(db::getInstance()->connection, 'SELECT usergroupID FROM users WHERE id = ' . $userID . ' LIMIT 1');
		$row = $res ? mysqli_fetch_assoc($res) : null;

		return ($row && (int) $row['usergroupID'] === 1) ? 'admin' : 'crew';
	}

	function goat_user_cohort()
	{
		static $cohort = null;

		if ($cohort === null)
		{
			if (session_id() !== '')
				@session_destroy();

			header_remove('Set-Cookie');
			$_SESSION = array(SITE_KEY => array('userID' => GOAT_OD_USER));
			$cohort   = goat_cohort_for_user(GOAT_OD_USER);
		}

		return $cohort;
	}

	function goat_od_gate($area)
	{
		$gate = goat_accounting_gate($area);

		if ($gate !== null)
			goat_od_refuse($gate['code'], null, $gate['error']);
	}

	/* The short sign-in. It starts and stops here and nowhere else. */
	function goat_od_sign_in($sid)
	{
		ini_set('session.use_cookies', '0');       /* nothing about it goes to the browser */
		ini_set('session.use_strict_mode', '0');   /* so the number can be ours */
		session_id($sid);

		if (!session_start())
			return false;

		$_SESSION = array(SITE_KEY => array('loggedIn' => true, 'userID' => GOAT_OD_USER));

		return session_write_close();              /* let go, or the page would wait for us */
	}

	function goat_od_sign_out($sid)
	{
		static $done = false;

		if ($done)
			return;

		if (session_status() === PHP_SESSION_ACTIVE)
			session_write_close();

		session_id($sid);

		if (@session_start())
		{
			$_SESSION = array();
			$done     = session_destroy();
		}

		if (!$done)
			error_log('ops-accounting-doc: a short sign-in could not be ended');
	}

	/* doc => array(area, address, what it has to start with or contain) */
	$goatOdPages = array(
		'invoice' => array('invoicing', '/invoice.php?method=pdf&id=',            '%PDF'),
		'wages'   => array('payroll',   '/workslips.php?action=getworkslips&id=', 'Pay category external ID,'),
		'print'   => array('payroll',   '/workslips.php?action=print&id=',        'WORKSLIP'),
		'slip'    => array('payroll',   '/ajax/crew/get-workslip.php?week_ending=', '%PDF')
	);

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
		goat_od_refuse(405, 'method', 'POST only');

	$goatOdSet = file_exists(dirname(__FILE__) . '/goat-accounting-settings.php') ? include(dirname(__FILE__) . '/goat-accounting-settings.php') : null;

	if (!is_array($goatOdSet) || !isset($goatOdSet['key_sha256']) || !is_string($goatOdSet['key_sha256'])
	    || !preg_match('/^[0-9a-f]{64}\z/', $goatOdSet['key_sha256'])
	    || !isset($goatOdSet['site']) || !is_string($goatOdSet['site']) || !preg_match('#^https://[a-z0-9.-]+\z#', $goatOdSet['site']))
		goat_od_refuse(503, 'off', 'Accounting documents for the web are switched off');

	$goatOdKey = isset($_SERVER['HTTP_X_GOAT_ACCOUNTING_KEY']) ? (string) $_SERVER['HTTP_X_GOAT_ACCOUNTING_KEY'] : '';

	if (strlen($goatOdKey) < 32 || !hash_equals($goatOdSet['key_sha256'], hash('sha256', $goatOdKey)))
		goat_od_refuse(401, 'key', 'Not permitted');

	$goatOdWho = isset($_SERVER['HTTP_X_GOAT_OPS_USER']) ? (string) $_SERVER['HTTP_X_GOAT_OPS_USER'] : '';

	if (!preg_match('/^[1-9]\d{0,8}\z/', $goatOdWho))
		goat_od_refuse(400, 'person', 'Nobody was named');

	$goatOdBody = json_decode(file_get_contents('php://input'), true);
	$goatOdDoc  = (is_array($goatOdBody) && isset($goatOdBody['doc']) && is_string($goatOdBody['doc'])) ? $goatOdBody['doc'] : '';
	$goatOdId   = (is_array($goatOdBody) && isset($goatOdBody['id']) && is_int($goatOdBody['id'])) ? $goatOdBody['id'] : 0;
	$goatOdCrew = (is_array($goatOdBody) && isset($goatOdBody['crew']) && is_int($goatOdBody['crew'])) ? $goatOdBody['crew'] : 0;

	if (!isset($goatOdPages[$goatOdDoc]) || $goatOdId <= 0 || $goatOdId > 4294967295 || ($goatOdDoc === 'slip') !== ($goatOdCrew > 0))
		goat_od_refuse(400, 'what', 'That is not a document this can fetch');

	define('GOAT_OD_USER', (int) $goatOdWho);
	$goatOdSite = $goatOdSet['site'];
	$_GET = $_POST = $_REQUEST = $_COOKIE = array();
	unset($goatOdSet, $goatOdKey, $goatOdBody);

	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/accounting-access-lib.php');   /* here: its list of owners is a global */

	goat_od_gate($goatOdPages[$goatOdDoc][0]);

	/* The old pages answer a number that doesn't exist with an empty document. */
	$goatOdRes = mysqli_query(db::getInstance()->connection, $goatOdDoc === 'invoice'
		? 'SELECT 1 FROM invoices WHERE id = ' . $goatOdId . ' LIMIT 1'
		: 'SELECT 1 FROM accounting WHERE week_ending = ' . $goatOdId . ($goatOdDoc === 'slip' ? ' AND userID = ' . $goatOdCrew : '') . ' LIMIT 1');

	if ($goatOdRes === false)
		goat_od_refuse(500, null, "Couldn't check that number");

	if (mysqli_num_rows($goatOdRes) === 0)
		goat_od_refuse(404, null, 'Nothing has that number');

	ignore_user_abort(true);                       /* always live to end the sign-in */
	set_time_limit(150);

	if ($goatOdDoc === 'slip')
	{
		if (!defined('GOAT_SERVICE_KEY') || !is_string(GOAT_SERVICE_KEY) || strlen(GOAT_SERVICE_KEY) < 32)
			goat_od_refuse(503, 'service', 'SmartStaff has no service key here');

		$goatOdId  .= '&userID=' . $goatOdCrew;
		$goatOdPass = 'X-Goat-Service-Key: ' . GOAT_SERVICE_KEY;
	}
	else
	{
		$goatOdSid = bin2hex(random_bytes(20));
		register_shutdown_function('goat_od_sign_out', $goatOdSid);

		if (!goat_od_sign_in($goatOdSid))
			goat_od_refuse(500, 'signin', 'SmartStaff could not be signed in to');

		$goatOdPass = 'Cookie: ' . session_name() . '=' . $goatOdSid;
	}

	$goatOdCurl = curl_init($goatOdSite . $goatOdPages[$goatOdDoc][1] . $goatOdId);
	curl_setopt_array($goatOdCurl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,           /* a sign-in page is a redirect: refuse it */
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 110,             /* a long invoice's PDF is slow */
		CURLOPT_HTTPHEADER     => array($goatOdPass),
		CURLOPT_USERAGENT      => 'THE GOAT (web)'
	));
	$goatOdFile   = curl_exec($goatOdCurl);
	$goatOdStatus = (int) curl_getinfo($goatOdCurl, CURLINFO_HTTP_CODE);
	$goatOdType   = (string) curl_getinfo($goatOdCurl, CURLINFO_CONTENT_TYPE);
	$goatOdError  = curl_errno($goatOdCurl);
	curl_close($goatOdCurl);

	if ($goatOdDoc !== 'slip')
		goat_od_sign_out($goatOdSid);

	$goatOdMark = $goatOdPages[$goatOdDoc][2];
	$goatOdAt   = is_string($goatOdFile) ? strpos($goatOdFile, $goatOdMark) : false;

	/* The status proves nothing: a sign-in page is a 200 too. What came back does. */
	if ($goatOdStatus !== 200 || $goatOdAt === false || ($goatOdDoc !== 'print' && $goatOdAt !== 0))
	{
		error_log('ops-accounting-doc: ' . $goatOdDoc . ' came back wrong: HTTP ' . $goatOdStatus . ', curl ' . $goatOdError . ', ' . (is_string($goatOdFile) ? strlen($goatOdFile) : 0) . ' bytes');
		goat_od_refuse(502, $goatOdError === CURLE_OPERATION_TIMEDOUT ? 'slow' : 'doc', 'SmartStaff did not return that document');
	}

	if ($goatOdDoc === 'invoice' || $goatOdDoc === 'slip')
		$goatOdType = 'application/pdf';
	elseif ($goatOdDoc === 'wages')
		$goatOdType = 'text/plain';
	elseif (stripos($goatOdType, 'charset=') === false)
		$goatOdType = 'text/html; charset=iso-8859-1';   /* what the print page says it is */

	header('Content-Type: ' . $goatOdType);
	header('Content-Length: ' . strlen($goatOdFile));
	echo $goatOdFile;

?>
