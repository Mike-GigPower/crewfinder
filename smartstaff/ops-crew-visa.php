<?php

	/*
	/* A crew member's visa, for the web GOAT: the register, one person's record, its two
	/* documents, and the VEVO check. Read ops-write-lib.php first. GOAT 27 project doc:
	/* DESIGN-web-crew-visas.
	/*
	/* POST, multipart: "what", which is JSON, and the PDFs "visa" and "vevo" where taken.
	/*
	/* Changes nothing, isn't logged here. The web GOAT records who looked at whose:
	/*   {"kind": "list"}
	/*      {"ok":true,"rows":[{"user_id","ein","name","roster","crew","status","subclass","granted",
	/*       "expiry","conditions","limited","checked_at","checked_by","visa","vevo"}]}
	/*      roster: "active", "inactive" or "unflagged", as list-visa-workers.php: not only the
	/*      active, because somebody whose flag is wrong is who must be seen. visa, vevo: is there
	/*      a file. NEVER a passport, grant or transaction number.
	/*   {"kind": "get", "user_id": 5925}
	/*      {"ok":true,"visa":{"status","passport","country","subclass","grant_number","trn",
	/*       "granted","expiry","conditions","limited","checked_at","checked_by","visa","vevo",
	/*       "seen"}}, or "visa": null when there's no record
	/*   {"kind": "open", "user_id": 5925, "doc": "visa"}    the PDF itself, or "vevo"
	/*
	/* Changes:
	/*   {"kind": "save", "user_id": 5925, "seen": "...", "status": "working_visa", "passport": "",
	/*    "country": "", "subclass": "500", "grant_number": "", "trn": "", "granted": "2026-01-31",
	/*    "expiry": "", "conditions": "", "limited": null, "checked": null}     + visa, vevo or none
	/*      Every field, as it should be. "" is none. limited: true, false, or null for unclear.
	/*      checked: when VEVO was asked, READ FROM THE VEVO PDF BY THE WEB GOAT'S SERVER and sent
	/*      with that PDF: "2026-12-15 14:05:33". A check is never moved back to an older one.
	/*   {"kind": "check", "user_id": 5925, "seen": "...", "on": true}
	/*      The person asking has looked in VEVO just now. false takes the check off.
	/*   seen: as get gave it, or "" for no record. If the record has changed since, it's refused.
	/*
	/* 200 {"ok":true,"saved":true}, with "kept":true when a later check was there and stays
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew   404 missing   409 changed | busy   422 file | big | date | characters | long
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE LOG SAYS WHO, WHOSE AND WHICH KIND, and none of the details.
	/*
	/* WHO MAY DO THIS is decided by the web GOAT (recruitment.visa: Joe and Rich). Here it's any
	/* SmartStaff admin, as for the desktop's admin-get-visa.php and admin-set-visa.php. The rules
	/* are theirs: change both or neither.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('ops-file-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* field => array(column, what to call it) */
	$words = array(
		'passport'     => array('passport_number', 'The passport number'),
		'country'      => array('passport_country', 'The passport country'),
		'subclass'     => array('visa_subclass', 'The subclass'),
		'grant_number' => array('visa_grant_number', 'The grant number'),
		'trn'          => array('trn', 'The transaction number'),
		'conditions'   => array('visa_conditions', 'The conditions')
	);

	/* A real YYYY-MM-DD, or "". */
	function goat_cv_date($t)
	{
		return $t === '' || (is_string($t) && preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $t, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]));
	}

	function goat_cv_time($t)
	{
		return is_string($t) && preg_match('/^(.{10}) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z/', $t, $m) && $m[1] !== '' && goat_cv_date($m[1]);
	}

	function goat_cv_row($pdo, $user)
	{
		$q = $pdo->prepare('SELECT work_eligibility_status, passport_number, passport_country, visa_subclass, visa_grant_number, trn, visa_grant_date, visa_expiry,
		                           visa_conditions, has_work_limitation, vevo_verified_at, vevo_verified_by, visa_pdf, vevo_pdf, updated_ts
		                      FROM user_visa WHERE `user` = ?');
		$q->execute(array($user));

		return $q->fetch(PDO::FETCH_ASSOC);
	}

	/* Changes whenever anything in the record does. */
	function goat_cv_seen($row)
	{
		if ($row === false)
			return '';

		foreach ($row as $k => $v)
			$row[$k] = $v === null ? null : (string) $v;

		return hash('sha256', json_encode($row, JSON_PARTIAL_OUTPUT_ON_ERROR));
	}

	/* 0000-00-00 means none. */
	function goat_cv_day($d)
	{
		return ($d === null || strpos((string) $d, '0000') === 0) ? '' : (string) $d;
	}

	function goat_cv_limited($v)
	{
		return $v === null ? null : (int) $v === 1;
	}

	/* The stored name, if it's the shape that document has. Neither can open the other, or a licence. */
	function goat_cv_path($name, $doc)
	{
		$name = basename((string) $name);

		return preg_match($doc === 'vevo' ? '/^[0-9]+_[0-9]+_vevo\.pdf\z/' : '/^[0-9]+_[0-9]+\.pdf\z/', $name) ? BASEPATH . 'user_uploads/' . $name : '';
	}

	/* As goat_cf_keep(), which has no room for the "_vevo" that the desktop's files look for. */
	function goat_cv_keep($user, $tmp, $doc)
	{
		if ($doc === 'visa')
			return goat_cf_keep($user, $tmp);

		for ($t = time(), $n = 0; $n < 60; $n++)
		{
			$name = $user . '_' . ($t + $n) . '_vevo.pdf';
			$fh   = @fopen(BASEPATH . 'user_uploads/' . $name, 'x');

			if ($fh === false)
				continue;

			fclose($fh);

			if (@copy($tmp, BASEPATH . 'user_uploads/' . $name) && filesize(BASEPATH . 'user_uploads/' . $name) === filesize($tmp))
				return $name;

			@unlink(BASEPATH . 'user_uploads/' . $name);
			break;
		}

		throw new RuntimeException('the file could not be kept');
	}

	/* Once the record has let go of it, and only if nothing else has the same file. */
	function goat_cv_drop($pdo, $name, $doc)
	{
		$path = goat_cv_path($name, $doc);

		if ($path === '' || !is_file($path))
			return;

		$q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM user_visa WHERE visa_pdf = ? OR vevo_pdf = ?) + (SELECT COUNT(*) FROM user_licenses WHERE pdf_file = ?)
		                         + (SELECT COUNT(*) FROM crew_venue_induction WHERE file = ?) + (SELECT COUNT(*) FROM user_documents WHERE pdf_file = ?)');
		$q->execute(array_fill(0, 5, basename($path)));

		if ((int) $q->fetchColumn() === 0)
			@unlink($path);
	}

	$shapes = array(
		'list'  => array(),
		'get'   => array('user_id'),
		'open'  => array('user_id', 'doc'),
		'save'  => array_merge(array('user_id', 'seen', 'status', 'granted', 'expiry', 'limited', 'checked'), array_keys($words)),
		'check' => array('user_id', 'seen', 'on')
	);

	$caller = goat_ops_write_caller();
	$what   = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;
	$kind   = is_array($what) && isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';

	if (!isset($shapes[$kind]) || count($what) !== count($shapes[$kind]) + 1)
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	foreach ($shapes[$kind] as $f)
	{
		$v    = array_key_exists($f, $what) ? $what[$f] : array();   /* never fits */
		$fits = $f === 'user_id' ? (is_int($v) && $v > 0) : ($f === 'on' ? is_bool($v) : ($f === 'limited' ? ($v === null || is_bool($v))
		        : ($f === 'checked' ? ($v === null || goat_cv_time($v)) : is_string($v))));

		if ($f === 'doc')
			$fits = $v === 'visa' || $v === 'vevo';
		if ($f === 'status')
			$fits = $v === 'citizen_pr' || $v === 'working_visa';
		if ($f === 'seen')
			$fits = is_string($v) && ($v === '' || preg_match('/^[0-9a-f]{64}\z/', $v));
		if (!$fits)
			goat_ops_refuse(400, 'body', $f . ' is not right');
	}

	$files = array();

	foreach (array('visa' => 'The visa', 'vevo' => 'The VEVO check') as $doc => $label)
	{
		$tmp = goat_cf_sent($doc, $label);

		if ($tmp === null)
			continue;
		if ($kind !== 'save')
			goat_ops_refuse(400, 'body', 'that takes no file');
		if (file_get_contents($tmp, false, null, 0, 5) !== '%PDF-')
			goat_ops_refuse(422, 'file', $label . ' is not a PDF');

		$files[$doc] = $tmp;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* ============================ READING ============================ */

	if ($kind === 'list' || $kind === 'get' || $kind === 'open')
	{
		try
		{
			if ($kind === 'list')
			{
				$rows = array();

				foreach ($pdo->query('SELECT v.`user`, u.ein, u.firstname, u.lastname, u.active, u.usergroupID, v.work_eligibility_status, v.visa_subclass, v.visa_grant_date, v.visa_expiry, v.visa_conditions,
				                             v.has_work_limitation, v.vevo_verified_at, v.vevo_verified_by, v.visa_pdf, v.vevo_pdf
				                        FROM user_visa v JOIN users u ON u.id = v.`user`')->fetchAll(PDO::FETCH_ASSOC) as $r)
					$rows[] = array(
						'user_id'    => (int) $r['user'],
						'ein'        => (string) $r['ein'],
						'name'       => trim(html_entity_decode($r['firstname'] . ' ' . $r['lastname'], ENT_QUOTES, 'UTF-8')),
						'roster'     => $r['active'] === '1' ? 'active' : ($r['active'] === '0' ? 'inactive' : 'unflagged'),
						'crew'       => (int) $r['usergroupID'] === 3,
						'status'     => (string) $r['work_eligibility_status'],
						'subclass'   => (string) $r['visa_subclass'],
						'granted'    => goat_cv_day($r['visa_grant_date']),
						'expiry'     => goat_cv_day($r['visa_expiry']),
						'conditions' => (string) $r['visa_conditions'],
						'limited'    => goat_cv_limited($r['has_work_limitation']),
						'checked_at' => goat_cv_day($r['vevo_verified_at']),
						'checked_by' => (string) $r['vevo_verified_by'],
						'visa'       => (string) $r['visa_pdf'] !== '',
						'vevo'       => (string) $r['vevo_pdf'] !== ''
					);

				die(json_encode(array('ok' => true, 'rows' => $rows)));
			}

			$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
			$q->execute(array($what['user_id']));

			if ($q->fetchColumn() === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');

			$r = goat_cv_row($pdo, $what['user_id']);

			if ($kind === 'open')
			{
				$path = $r === false ? '' : goat_cv_path($r[$what['doc'] . '_pdf'], $what['doc']);

				if ($path === '' || !is_file($path))
					goat_ops_refuse(404, 'missing', 'There is no file');

				header('Content-Type: application/pdf');
				header('Content-Length: ' . filesize($path));
				header('X-Content-Type-Options: nosniff');
				readfile($path);
				exit;
			}

			if ($r === false)
				die('{"ok":true,"visa":null}');

			$out = array('status' => (string) $r['work_eligibility_status'], 'granted' => goat_cv_day($r['visa_grant_date']), 'expiry' => goat_cv_day($r['visa_expiry']),
			             'limited' => goat_cv_limited($r['has_work_limitation']), 'checked_at' => goat_cv_day($r['vevo_verified_at']), 'checked_by' => (string) $r['vevo_verified_by'],
			             'visa' => (string) $r['visa_pdf'] !== '', 'vevo' => (string) $r['vevo_pdf'] !== '', 'seen' => goat_cv_seen($r));

			foreach ($words as $f => $c)
				$out[$f] = (string) $r[$c[0]];

			die(json_encode(array('ok' => true, 'visa' => $out)));
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-visa: reading, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not read this');
		}
	}

	/* ============================ CHANGING ============================ */

	$user = $what['user_id'];

	if ($kind === 'save')
	{
		if (!goat_cv_date($what['granted']) || !goat_cv_date($what['expiry']))
			goat_ops_refuse(422, 'date', 'One of the dates is not real');
		if ($what['granted'] !== '' && $what['expiry'] !== '' && $what['expiry'] < $what['granted'])
			goat_ops_refuse(422, 'date', 'It ends before it was granted');
		if ($what['checked'] !== null && !isset($files['vevo']))
			goat_ops_refuse(400, 'body', 'A check read from a document needs the document');

		$now = new DateTime('tomorrow', new DateTimeZone('Australia/Melbourne'));   /* VEVO prints Canberra's time */

		if ($what['checked'] !== null && $what['checked'] >= $now->format('Y-m-d H:i:s'))
			goat_ops_refuse(422, 'date', 'The VEVO check is dated in the future');
	}

	/* What is logged says nothing about them. The number of this request goes in, so that the same
	   details for somebody else can't be told from it. */
	$mark   = hash('sha256', $caller['request'] . json_encode($what) . (isset($files['visa']) ? hash_file('sha256', $files['visa']) : '') . (isset($files['vevo']) ? hash_file('sha256', $files['vevo']) : ''));
	$after  = json_encode(array('kind' => $kind, 'files' => array_keys($files), 'mark' => $mark));
	$action = 'crew.visa.' . $kind;
	$seen   = null;

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $action, $user, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This was already refused');

		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($user));
		$group = $q->fetchColumn();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Crew member not found');
		if ((int) $group !== 3 || $user === GOAT_OPS_PLACEHOLDER)
			goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');

		foreach ($kind === 'save' ? $words : array() as $f => $c)
			if ($what[$f] !== '')
				goat_ops_fits($pdo, 'user_visa', $c[0], $what[$f], $c[1]);

		/* One at a time for each person, as ops-crew-file.php, until this connection closes. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_crew_file_' . $user));

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('This record is being changed right now');
			goat_ops_refuse(409, 'busy', 'This record is being changed right now');
		}

		$row = goat_cv_row($pdo, $user);

		if ($kind === 'check' && $row === false)
			goat_ops_refuse(404, 'missing', 'They have no visa record');

		if ($seen === null)
		{
			if (goat_cv_seen($row) !== $what['seen'])
				goat_ops_refuse(409, 'changed', 'The record has changed since it was read');

			goat_ops_log_start($pdo, $caller, $action, $user, '', $after);
		}

		$q = $pdo->prepare('SELECT firstname, lastname FROM users WHERE id = ?');
		$q->execute(array($caller['user']));
		$me = $q->fetch(PDO::FETCH_ASSOC);
		$by = trim(html_entity_decode($me['firstname'] . ' ' . $me['lastname'], ENT_QUOTES, 'UTF-8'));
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-visa: before saving, ' . $e->getCode());

		if ($seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	$kept = false;

	try
	{
		$none = function ($v) { return $v === '' ? null : $v; };

		if ($kind === 'check')
		{
			$now = new DateTime('now', new DateTimeZone('Australia/Melbourne'));
			$q   = $pdo->prepare('UPDATE user_visa SET vevo_verified_at = ?, vevo_verified_by = ?, updated_ts = ? WHERE `user` = ?');
			$q->execute(array($what['on'] ? $now->format('Y-m-d H:i:s') : null, $what['on'] ? $by : null, time(), $user));
		}
		else
		{
			$set = array(
				'work_eligibility_status' => $what['status'],
				'is_visa_worker'          => $what['status'] === 'working_visa' ? 1 : 0,
				'visa_grant_date'         => $none($what['granted']),
				'visa_expiry'             => $none($what['expiry']),
				'has_work_limitation'     => $what['limited'] === null ? null : ($what['limited'] ? 1 : 0),
				'updated_ts'              => time()
			);

			foreach ($words as $f => $c)
				$set[$c[0]] = $none($what[$f]);

			if ($what['checked'] !== null)
			{
				$kept = $row !== false && goat_cv_day($row['vevo_verified_at']) !== '' && $row['vevo_verified_at'] > $what['checked'];

				if (!$kept)
				{
					$set['vevo_verified_at'] = $what['checked'];
					$set['vevo_verified_by'] = $by;
				}
			}

			foreach ($files as $doc => $tmp)
				$set[$doc . '_pdf'] = goat_cv_keep($user, $tmp, $doc);

			$cols = array_keys($set);

			if ($row === false)
			{
				$q = $pdo->prepare('INSERT INTO user_visa (`user`, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')');
				$q->execute(array_merge(array($user), array_values($set)));
			}
			else
			{
				$q = $pdo->prepare('UPDATE user_visa SET ' . implode(' = ?, ', $cols) . ' = ? WHERE `user` = ?');
				$q->execute(array_merge(array_values($set), array($user)));
			}

			$q = $pdo->prepare('UPDATE users SET is_visa_worker = ? WHERE id = ?');
			$q->execute(array($set['is_visa_worker'], $user));

			foreach ($files as $doc => $tmp)
				if ($row !== false)
					goat_cv_drop($pdo, $row[$doc . '_pdf'], $doc);
		}
	}
	catch (Exception $e)
	{
		error_log('ops-crew-visa: ' . $kind . ' for ' . $user . ', ' . $e->getCode());   /* a message can repeat the details */
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $kept ? '{"ok":true,"saved":true,"kept":true}' : '{"ok":true,"saved":true}';

?>
