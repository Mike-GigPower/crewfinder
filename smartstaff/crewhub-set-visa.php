<?php

	/*
	/* Puts an applicant's visa on the crew record that ops-crew-create.php made for them.
	/* CREW HUB SENDS IT ITSELF: visa details are for Joe, so the web GOAT never carries them,
	/* and its key doesn't open this. GOAT 27 project doc: DESIGN-web-conversion.
	/*
	/* THE KEY is its own, in X-Goat-Visa-Key, and opens only this file. Its SHA-256 is in the
	/* server-only goat-visa-settings.php: return array('key_sha256' => '64 hex characters');
	/* No such file, or a bad one: everything is refused.
	/*
	/* X-Goat-Ops-User is the SmartStaff users.id of whoever asked, who must be an admin now.
	/* X-Goat-Request-Id is a new number for each try.
	/*
	/* POST, multipart: "visa_pdf" (may be left out) and "what", which is JSON:
	/*   {"candidate": "...", "user_id": 10400, "fields": {every name in $most, as words}}
	/*   "" = not known. has_work_limitation is "1", "0" or "". A date that isn't one is
	/*   stored as not known. Without a recorded VEVO check nothing is saved.
	/*
	/* 200 {"ok":true,"saved":true}, with "repeat":true when they have a visa record already,
	/*   which is never changed: somebody may have corrected it. Somebody RETURNING is the
	/*   exception: the visa they left behind is replaced by this one, once.
	/* Refused, nothing saved: {"saved":false,"code":...,"error":...}
	/*   404 person   409 busy | failed   422 file | big | vevo | characters | long
	/* 500 without "saved": send it again.
	/*
	/* The log says that it was done and by whom, and none of the details.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('ops-file-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
		goat_ops_refuse(405, 'method', 'POST only');

	$set  = dirname(__FILE__) . '/goat-visa-settings.php';
	$set  = file_exists($set) ? include($set) : null;
	$hash = (is_array($set) && isset($set['key_sha256']) && is_string($set['key_sha256'])) ? $set['key_sha256'] : '';
	$key  = goat_ops_header('HTTP_X_GOAT_VISA_KEY');

	if (!preg_match('/^[0-9a-f]{64}\z/', $hash))
		goat_ops_refuse(503, 'off', 'Visas from Crew Hub are switched off');
	if (strlen($key) < 32 || !goat_hash_equals($hash, hash('sha256', $key)))
		goat_ops_refuse(401, 'key', 'Not permitted');

	$by      = goat_ops_header('HTTP_X_GOAT_OPS_USER');
	$request = goat_ops_header('HTTP_X_GOAT_REQUEST_ID');

	if (!preg_match('/^[1-9][0-9]{0,8}\z/', $by) || goat_cohort_for_user((int) $by) !== 'admin')
		goat_ops_refuse(403, 'admin', 'This person is not a SmartStaff admin');
	if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $request))
		goat_ops_refuse(400, 'request', 'Request number missing');

	$caller = array('user' => (int) $by, 'request' => $request);

	/* As admin-set-visa.php: the columns, and the most each holds. 0 = checked below. */
	$most = array('passport_number' => 64, 'passport_country' => 128, 'visa_subclass' => 32, 'visa_grant_number' => 64, 'trn' => 64,
	              'visa_grant_date' => 0, 'visa_expiry' => 0, 'visa_conditions' => 2000, 'has_work_limitation' => 0,
	              'vevo_verified_at' => 0, 'vevo_verified_by' => 255);

	$what = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;
	$who  = is_array($what) && isset($what['candidate']) && is_string($what['candidate']) ? $what['candidate'] : '';
	$user = is_array($what) && isset($what['user_id']) && is_int($what['user_id']) ? $what['user_id'] : 0;
	$sent = is_array($what) && isset($what['fields']) && is_array($what['fields']) ? $what['fields'] : array();

	if ($user <= 0 || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $who) || count($what) !== 3
	    || count($sent) !== count($most) || count(array_diff_key($most, $sent)) > 0 || count(array_filter($sent, 'is_string')) !== count($most))
		goat_ops_refuse(400, 'body', 'candidate, user_id and every field required');

	$tmp = goat_cf_sent('visa_pdf', 'The visa');

	if ($tmp !== null && file_get_contents($tmp, false, null, 0, 5) !== '%PDF-')
		goat_ops_refuse(422, 'file', 'The visa is not a PDF');

	$row = array();

	foreach ($most as $name => $n)
	{
		$v = trim($sent[$name]);

		if ($name === 'visa_grant_date' || $name === 'visa_expiry')
			$v = (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) ? $v : '';
		else if ($name === 'vevo_verified_at')
			$v = preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}/', $v, $m) && strtotime($m[0]) !== false ? str_replace('T', ' ', $m[0]) : '';
		else if ($name === 'has_work_limitation')
			$v = ($v === '1' || $v === '0') ? $v : '';

		$row[$name] = ($v === '') ? null : $v;
	}

	if ($row['vevo_verified_at'] === null)
		goat_ops_refuse(422, 'vevo', 'No VEVO check is recorded');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$after = json_encode(array('candidate' => $who, 'file' => $tmp !== null));

	try
	{
		$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

		if (!goat_cf_made_for($pdo, $user, $who))
			goat_ops_refuse(404, 'person', 'That crew record was not made from this application');

		foreach ($most as $name => $n)
			if ($n > 0 && $row[$name] !== null)
				goat_ops_fits($pdo, 'user_visa', $name, $row[$name], $name);

		$seen = goat_ops_seen($pdo, $caller, 'crew.visa', $user, $after);

		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_crew_file_' . $user));

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('Another file is being added to this record');
			goat_ops_refuse(409, 'busy', 'Another file is being added to this record');
		}

		$returning = goat_cf_returning($pdo, $user, $who);

		if ($returning ? in_array('visa', goat_cf_since($pdo, $user, $who), true) : goat_cf_has_visa($pdo, $user))
		{
			if ($seen !== null)
				goat_ops_log_end($pdo, $caller, 'done');
			die('{"ok":true,"saved":true,"repeat":true}');
		}

		if ($seen !== null)
		{
			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_unknown('That try did not finish. Send it again as a new one');
		}

		goat_ops_log_start($pdo, $caller, 'crew.visa', $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('crewhub-set-visa: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	try
	{
		/* One row for each person. A try that broke off before the flag has left it already. */
		$q = $pdo->prepare('SELECT COUNT(*) FROM user_visa WHERE `user` = ?');
		$q->execute(array($user));

		$has  = (int) $q->fetchColumn() > 0;
		$row += array('user' => $user, 'work_eligibility_status' => 'working_visa', 'is_visa_worker' => 1,
			              'visa_pdf' => ($tmp === null || ($has && !$returning)) ? null : goat_cf_keep($user, $tmp), 'updated_ts' => time());

		if ($has && $returning)
		{
			/* The old PDF stays on the server, as does the old VEVO check's. */
			$q = $pdo->prepare('UPDATE user_visa SET `' . implode('` = ?, `', array_keys($row)) . '` = ? WHERE `user` = ?');
			$q->execute(array_merge(array_values($row), array($user)));
		}
		else if (!$has)
		{
			$q = $pdo->prepare('INSERT INTO user_visa (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
			$q->execute(array_values($row));
		}

		$q = $pdo->prepare('UPDATE users SET is_visa_worker = 1 WHERE id = ?');
		$q->execute(array($user));

		if (!goat_cf_has_visa($pdo, $user))
			throw new RuntimeException('it is not on the record');
	}
	catch (Exception $e)
	{
		/* Codes only: a database message can repeat what was sent. */
		error_log('crewhub-set-visa: for ' . $user . ', ' . $e->getCode() . ' ' . ($e instanceof PDOException ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while adding the visa');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
