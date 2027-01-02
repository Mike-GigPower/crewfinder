<?php

	/*
	/* ACCOUNTING, FOR THE WEB GOAT. CHANGES NOTHING. GOAT 27 project doc:
	/* DESIGN-web-accounting.
	/*
	/* It runs one of the desktop's own accounting files, UNCHANGED, for a person the web
	/* GOAT names. So the web and the desktop get the same rows, and who may see them is
	/* still decided in one place: goat_accounting_gate(), in each of those files.
	/*
	/* POST {"what": "invoices", "with": {"q": "...", "p": 0}}  ->  what that file answers
	/*
	/* A KEY OF ITS OWN, in X-Goat-Accounting-Key. The read key and the write key open no
	/* pay and no invoices. THE SWITCH is the server-only file
	/* goat-accounting-settings.php, in .gitignore:
	/*
	/*   no such file, or a bad one     everything here is refused
	/*   return array('key_sha256' => '64 hex characters');
	/*
	/* WHO is a SmartStaff users.id in X-Goat-Ops-User. The web GOAT has checked the
	/* person's own sign-in; here they must be an admin, now, like everybody else.
	/*
	/* HOW IT STANDS IN FOR A SIGN-IN. cohort.php defines goat_user_cohort() only when
	/* nothing has yet, which run-report-as-admin.php uses too. The two functions below
	/* take its place FOR THIS REQUEST ONLY. The person goes into $_SESSION in memory,
	/* after the session global.php opened has been destroyed: nothing is left on the
	/* server that could be used as a sign-in, and no cookie is sent.
	/*
	/* ONLY A FILE THAT READS MAY BE LISTED IN $files, and only with the settings it
	/* takes. Nothing else that is sent reaches it.
	/*
	/* EVERY REFUSAL MADE HERE has a "code". Without one, the answer is the file's own.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	function goat_oa_refuse($status, $code, $message)
	{
		http_response_code((int) $status);
		die(json_encode(array('code' => $code, 'error' => $message)));
	}

	/* The rule is cohort.php's: usergroupID 1 is an admin. Nobody else gets anything here. */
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
			$_SESSION = array(SITE_KEY => array('userID' => GOAT_OA_USER));
			$cohort   = goat_cohort_for_user(GOAT_OA_USER);
		}

		return $cohort;
	}

	/* what => array(file, setting => what it must look like). */
	$goatOaFiles = array(
		'areas'     => array('get-accounting-access.php'),
		'invoices'  => array('list-invoices.php', 'q' => '/^.{0,100}\z/su', 'p' => '/^\d{1,6}\z/'),
		'invoice'   => array('get-invoice.php', 'id' => '/^\d{1,9}\z/'),
		'ready'     => array('list-ready-to-invoice.php', 'all' => '/^[01]\z/'),
		'payruns'   => array('list-pay-runs.php', 'p' => '/^\d{1,6}\z/', 'start' => '/^\d{4}-\d\d-\d\d\z/', 'end' => '/^\d{4}-\d\d-\d\d\z/'),
		'payrun'    => array('get-pay-run.php', 'week_ending' => '/^\d{1,10}\z/', 'next' => '/^1\z/'),
		'elsewhere' => array('get-paid-elsewhere.php', 'all' => '/^1\z/'),
		'performance' => array('get-performance.php', 'weeks' => '/^\d{1,3}\z/'),
		/* Pay, person by person but never by name. The file asks for more than an admin: its
		   own list of who may see margin. The web asks for 'performance' first, so the
		   dashboard's list counts too, as on the desktop. */
		'margin'    => array('get-performance-cost.php', 'weeks' => '/^\d{1,3}\z/', 'inputs' => '/^1\z/'),
		/* One booking: its calls, who was on them, what was invoiced and what crew were paid in
		   all. For any admin, as on the desktop: that file has no list of its own. */
		'figures'   => array('get-booking-figures.php', 'id' => '/^[1-9]\d{0,8}\z/'),
		/* Past invoices as SmartStaff first wrote them, and as they are now. No names. */
		'drafts'    => array('get-invoice-drafts.php', 'from' => '/^\d{4}-\d\d-\d\d\z/', 'to' => '/^\d{4}-\d\d-\d\d\z/'),
		/* What a pay run was worked out from, or what the next would be: no names and no rates. */
		'paycheck'  => array('get-pay-inputs.php', 'week_ending' => '/^[1-9]\d{0,9}\z/', 'next' => '/^1\z/')
	);

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
		goat_oa_refuse(405, 'method', 'POST only');

	$goatOaSet = file_exists(dirname(__FILE__) . '/goat-accounting-settings.php') ? include(dirname(__FILE__) . '/goat-accounting-settings.php') : null;

	if (!is_array($goatOaSet) || !isset($goatOaSet['key_sha256']) || !is_string($goatOaSet['key_sha256'])
	    || !preg_match('/^[0-9a-f]{64}\z/', $goatOaSet['key_sha256']))
		goat_oa_refuse(503, 'off', 'Accounting for the web is switched off');

	$goatOaKey = isset($_SERVER['HTTP_X_GOAT_ACCOUNTING_KEY']) ? (string) $_SERVER['HTTP_X_GOAT_ACCOUNTING_KEY'] : '';

	if (strlen($goatOaKey) < 32 || !hash_equals($goatOaSet['key_sha256'], hash('sha256', $goatOaKey)))
		goat_oa_refuse(401, 'key', 'Not permitted');

	$goatOaWho = isset($_SERVER['HTTP_X_GOAT_OPS_USER']) ? (string) $_SERVER['HTTP_X_GOAT_OPS_USER'] : '';

	if (!preg_match('/^[1-9]\d{0,8}\z/', $goatOaWho))
		goat_oa_refuse(400, 'person', 'Nobody was named');

	define('GOAT_OA_USER', (int) $goatOaWho);

	$goatOaBody = json_decode(file_get_contents('php://input'), true);
	$goatOaWhat = (is_array($goatOaBody) && isset($goatOaBody['what']) && is_string($goatOaBody['what'])) ? $goatOaBody['what'] : '';
	$goatOaWith = (is_array($goatOaBody) && isset($goatOaBody['with'])) ? $goatOaBody['with'] : array();

	if (!isset($goatOaFiles[$goatOaWhat]) || !is_array($goatOaWith))
		goat_oa_refuse(400, 'what', 'That is not something this can answer');

	$_GET = $_POST = $_REQUEST = $_COOKIE = array();

	foreach ($goatOaWith as $goatOaName => $goatOaValue)
	{
		if (is_int($goatOaValue))
			$goatOaValue = (string) $goatOaValue;

		if (!is_string($goatOaName) || $goatOaName === '0' || !isset($goatOaFiles[$goatOaWhat][$goatOaName]) || !is_string($goatOaValue)
		    || !preg_match($goatOaFiles[$goatOaWhat][$goatOaName], $goatOaValue))
			goat_oa_refuse(400, 'with', 'One of the settings is not right');

		$_GET[$goatOaName] = $goatOaValue;
	}

	$goatOaFile = $goatOaFiles[$goatOaWhat][0];
	unset($goatOaSet, $goatOaKey, $goatOaBody);

	include(dirname(__FILE__) . '/' . $goatOaFile);

?>
