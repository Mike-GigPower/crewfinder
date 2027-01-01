<?php

	/*
	/* A crew member's licences and inductions: read, open, add, change, remove and sort, for
	/* the web GOAT. Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-papers.
	/*
	/* POST, multipart: "what", which is JSON, and "file", a PDF, where one is taken.
	/*
	/* Changes nothing, isn't logged:
	/*   {"kind": "list", "user_id": 5925}
	/*      {"ok":true,"licences":[{"id","type","code","certified","expiry","file"}],
	/*       "inductions":[{"venue_id","venue","day","file"}],
	/*       "types":[{"code","name","group","expires","months","needs_certified"}],
	/*       "courses":[{"name","venues":[{"id","name"}]}]}
	/*      file: "pdf", "image" or null. courses: what can be recorded, by induction; a venue
	/*      that no induction covers is one by itself. months is null when there's no period.
	/*   {"kind": "queue"}
	/*      {"ok":true,"rows":[{...a licence, "user_id","name","ein","has":[codes]}],"types":[...]}
	/*      active crew's licences that nobody has sorted, as list-licence-triage.php
	/*   {"kind": "open", "licence_id": 7}  or  {"kind": "open", "user_id": 5925, "venue_id": 12}
	/*      the file's own bytes, never changed. Anything else is JSON.
	/*
	/* Changes:
	/*   {"kind": "add",    "user_id": 5925, "code": "CI", "certified": "", "expiry": ""}   + file, or none
	/*   {"kind": "change", "licence_id": 7, "was": {"type","code","certified","expiry"},
	/*                      "code": "CI", "certified": "", "expiry": ""}                    + file, or none
	/*   {"kind": "remove", "licence_id": 7, "was": {...}}
	/*   {"kind": "sort",   "licence_id": 7, "codes": ["LF","WP"], "certified": "", "expiry": ""}
	/*   {"kind": "induct", "user_id": 5925, "venues": [12, 13], "completed": "2026-11-20", "sure": false} + file
	/*   Dates are YYYY-MM-DD. "" = none; in sort, "" leaves the one that's there.
	/*   was = what the person was looking at, as list gave it.
	/*   No codes in sort = can't tell: out of the queue, with no type.
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew   404 missing   409 already | changed | sorted | later | busy
	/*   422 file | big | type | date | venue
	/*   later: there is a later induction on record. Send it again with sure true.
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE RULES ARE THE DESKTOP'S: admin-add-license.php, admin-edit-license.php,
	/* admin-delete-license.php, save-licence-triage.php and add-my-induction.php. Change both or
	/* neither. DIFFERENT, on purpose:
	/*   A FILE IS DELETED ONLY WHEN NOTHING ELSE USES IT. Sorting one card into two licences
	/*     gives both rows the same PDF; the desktop's files delete it with the first of them.
	/*   an add that finds one there already is refused, not skipped
	/*   a date that isn't real, or a certificate dated ahead, is refused, not dropped
	/*   an expiry can't be before the day it was certified
	/*
	/* A LICENCE ROW CAN NEVER BE AN INDUCTION'S: those have a venue.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('licence-catalogue-lib.php');
	include_once('ops-write-lib.php');
	include_once('ops-file-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* A real YYYY-MM-DD, or "". $past: not after today in Melbourne. */
	function goat_cp_date($text, $past)
	{
		if ($text === '')
			return true;

		$today = new DateTime('now', new DateTimeZone('Australia/Melbourne'));

		return is_string($text) && preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
		    && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (!$past || $text <= $today->format('Y-m-d'));
	}

	/* Different ids, all above 0, in order, or null. */
	function goat_cp_ids($list)
	{
		if (!is_array($list) || count($list) < 1 || count($list) > 30)
			return null;

		foreach ($list as $id)
			if (!is_int($id) || $id <= 0)
				return null;

		$list = array_values(array_unique($list));
		sort($list);

		return $list;
	}

	function goat_cp_words($text)
	{
		return trim(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'));
	}

	/* A licence row as list gives it. 0000-00-00 is stored in places and means none. */
	function goat_cp_licence($r)
	{
		$date = function ($d) { return ($d === null || $d === '0000-00-00') ? '' : (string) $d; };

		return array(
			'id'        => (int) $r['id'],
			'type'      => (string) $r['type'],
			'code'      => ($r['type_canonical'] === null || $r['type_canonical'] === '') ? null : $r['type_canonical'],
			'certified' => $date($r['date_certified']),
			'expiry'    => $date($r['date_expiry']),
			'file'      => ($r['pdf_file'] !== null && $r['pdf_file'] !== '') ? 'pdf' : ((int) $r['has_image'] === 1 ? 'image' : null)
		);
	}

	define('GOAT_CP_COLUMNS', 'l.id, l.`user`, l.type, l.type_canonical, l.type_triaged, l.venue, l.pdf_file, CAST(l.has_image AS CHAR) + 0 AS has_image, l.date_certified, l.date_expiry');
	define('GOAT_CP_LICENCE', "(l.venue IS NULL OR l.venue = 0 OR l.venue = '') AND l.type <> 'Induction Certificate'");

	/* One licence, never an induction. */
	function goat_cp_row($pdo, $id)
	{
		$q = $pdo->prepare('SELECT ' . GOAT_CP_COLUMNS . ' FROM user_licenses l WHERE l.id = ? AND ' . GOAT_CP_LICENCE);
		$q->execute(array($id));

		return $q->fetch(PDO::FETCH_ASSOC);
	}

	function goat_cp_crew($pdo, $user)
	{
		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($user));
		$group = $q->fetchColumn();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Crew member not found');
		if ((int) $group !== 3 || $user === GOAT_OPS_PLACEHOLDER)
			goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');
	}

	/* Another licence of theirs with this code: by its code; by what was typed only while nobody has sorted it. */
	function goat_cp_holds($pdo, $user, $code, $but)
	{
		$q = $pdo->prepare('SELECT COUNT(*) FROM user_licenses WHERE `user` = ? AND id <> ? AND (type_canonical = ? OR (type_canonical IS NULL AND type = ?))');
		$q->execute(array($user, $but, $code, $code));

		return (int) $q->fetchColumn() > 0;
	}

	/* Deletes a licence's file, unless anything else uses the same one. Call it once the row has let go. */
	function goat_cp_drop($pdo, $row)
	{
		$pdf = basename((string) $row['pdf_file']);

		if (preg_match('/^[0-9]+_[0-9]+\.pdf\z/', $pdf))
		{
			$q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM user_licenses WHERE pdf_file = ?) + (SELECT COUNT(*) FROM crew_venue_induction WHERE file = ?)
			                         + (SELECT COUNT(*) FROM user_documents WHERE pdf_file = ?)');
			$q->execute(array($pdf, $pdf, $pdf));

			if ((int) $q->fetchColumn() === 0 && is_file(BASEPATH . 'user_uploads/' . $pdf))
				@unlink(BASEPATH . 'user_uploads/' . $pdf);
		}

		if ((int) $row['has_image'] === 1)
			foreach (array('licenseimg_', 'licenseimg_large_') as $n)
				if (is_file(BASEPATH . 'images/licensepics/' . $n . (int) $row['id'] . '.jpg'))
					@unlink(BASEPATH . 'images/licensepics/' . $n . (int) $row['id'] . '.jpg');
	}

	/* Venue => the latest day they completed it, in Melbourne. */
	function goat_cp_days($pdo, $user)
	{
		$q = $pdo->prepare('SELECT venue_id, MAX(complete_date) AS at FROM crew_venue_induction WHERE crew_id = ? AND complete_date > 0 GROUP BY venue_id');
		$q->execute(array($user));
		$days = array();

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
		{
			$d = new DateTime('@' . (int) $r['at']);
			$d->setTimezone(new DateTimeZone('Australia/Melbourne'));
			$days[(int) $r['venue_id']] = $d->format('Y-m-d');
		}

		return $days;
	}

	$shapes = array(
		'list'   => array('user_id' => 'id'),
		'queue'  => array(),
		'open'   => null,
		'add'    => array('user_id' => 'id', 'code' => 'text', 'certified' => 'text', 'expiry' => 'text'),
		'change' => array('licence_id' => 'id', 'was' => 'was', 'code' => 'text', 'certified' => 'text', 'expiry' => 'text'),
		'remove' => array('licence_id' => 'id', 'was' => 'was'),
		'sort'   => array('licence_id' => 'id', 'codes' => 'codes', 'certified' => 'text', 'expiry' => 'text'),
		'induct' => array('user_id' => 'id', 'venues' => 'venues', 'completed' => 'text', 'sure' => 'bool')
	);

	$caller = goat_ops_write_caller();
	$what   = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;
	$kind   = is_array($what) && isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';

	if (!array_key_exists($kind, $shapes))
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	$shape = $kind === 'open' ? (isset($what['licence_id']) ? array('licence_id' => 'id') : array('user_id' => 'id', 'venue_id' => 'id')) : $shapes[$kind];

	if (count($what) !== count($shape) + 1)
		goat_ops_refuse(400, 'body', 'Something is missing, or is not known');

	foreach ($shape as $field => $is)
	{
		$v    = isset($what[$field]) ? $what[$field] : null;
		$fits = $is === 'id' ? (is_int($v) && $v > 0) : ($is === 'text' ? is_string($v) : ($is === 'bool' ? is_bool($v) : is_array($v)));

		if ($is === 'venues')
			$fits = goat_cp_ids($v) !== null;
		if ($is === 'codes')
			$fits = $fits && count($v) <= 20 && count($v) === count(array_filter($v, 'is_string')) && count($v) === count(array_unique($v));
		if ($is === 'was')
			$fits = $fits && count($v) === 4 && isset($v['type'], $v['certified'], $v['expiry']) && array_key_exists('code', $v);
		if (!$fits)
			goat_ops_refuse(400, 'body', $field . ' is not right');
	}

	$tmp    = goat_cf_sent('file', 'The file');
	$writes = in_array($kind, array('add', 'change', 'remove', 'sort', 'induct'), true);

	if ($tmp !== null && !in_array($kind, array('add', 'change', 'induct'), true))
		goat_ops_refuse(400, 'body', 'that takes no file');
	if ($tmp === null && $kind === 'induct')
		goat_ops_refuse(422, 'file', 'An induction needs its certificate');
	if ($tmp !== null && file_get_contents($tmp, false, null, 0, 5) !== '%PDF-')
		goat_ops_refuse(422, 'file', 'That is not a PDF');

	foreach (array('certified' => true, 'completed' => true, 'expiry' => false) as $field => $past)
		if (isset($what[$field]) && !goat_cp_date($what[$field], $past))
			goat_ops_refuse(422, 'date', $past ? 'That date is not real, or has not come yet' : 'That expiry date is not real');

	if (isset($what['certified'], $what['expiry']) && $what['certified'] !== '' && $what['expiry'] !== '' && $what['expiry'] < $what['certified'])
		goat_ops_refuse(422, 'date', 'It expires before it was certified');
	if ($kind === 'induct' && $what['completed'] === '')
		goat_ops_refuse(422, 'date', 'An induction needs its date');

	$types = goat_licence_catalogue_rows(false);

	if ($types === false)
		goat_ops_refuse(503, 'database', 'The licence list could not be read');

	$codes = array();

	foreach ($types as $t)
		$codes[] = $t['code'];

	foreach ($kind === 'sort' ? $what['codes'] : (isset($what['code']) ? array($what['code']) : array()) as $c)
		if (!in_array($c, $codes, true))
			goat_ops_refuse(422, 'type', 'SmartStaff has no licence type by that name');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* ============================ READING ============================ */

	if (!$writes)
	{
		try
		{
			if ($kind === 'open')
			{
				if (isset($what['licence_id']))
				{
					$r    = goat_cp_row($pdo, $what['licence_id']);
					$name = $r === false ? '' : basename((string) $r['pdf_file']);
				}
				else
				{
					$q = $pdo->prepare('SELECT file FROM crew_venue_induction WHERE crew_id = ? AND venue_id = ? ORDER BY complete_date DESC LIMIT 1');
					$q->execute(array($what['user_id'], $what['venue_id']));
					$r    = false;
					$name = basename((string) $q->fetchColumn());
				}

				$path = preg_match('/^[0-9]+_[0-9]+\.pdf\z/', $name) ? BASEPATH . 'user_uploads/' . $name : '';
				$mime = 'application/pdf';

				if ($path === '' && $r !== false && (int) $r['has_image'] === 1)
				{
					$path = BASEPATH . 'images/licensepics/licenseimg_large_' . (int) $r['id'] . '.jpg';
					$mime = 'image/jpeg';
				}

				if ($path === '' || !is_file($path))
					goat_ops_refuse(404, 'missing', 'There is no file');

				header('Content-Type: ' . $mime);
				header('Content-Length: ' . filesize($path));
				header('X-Content-Type-Options: nosniff');
				readfile($path);
				exit;
			}

			$out = array('ok' => true, 'types' => array());

			foreach ($types as $t)
				$out['types'][] = array('code' => $t['code'], 'name' => goat_cp_words($t['name']), 'group' => goat_cp_words($t['grp']),
				                        'expires' => $t['expiry_mode'] !== 'none', 'months' => $t['validity_months'], 'needs_certified' => $t['require_certified']);

			if ($kind === 'queue')
			{
				$rows = $pdo->query('SELECT ' . GOAT_CP_COLUMNS . ', u.ein, u.firstname, u.lastname
				                       FROM user_licenses l JOIN users u ON u.id = l.`user`
				                      WHERE u.usergroupID = 3 AND u.active = \'1\' AND ' . GOAT_CP_LICENCE . ' AND l.type_canonical IS NULL AND l.type_triaged = 0
				                      ORDER BY l.type, l.id')->fetchAll(PDO::FETCH_ASSOC);
				$has  = array();

				foreach ($pdo->query("SELECT `user`, type_canonical FROM user_licenses WHERE type_canonical IS NOT NULL AND type_canonical <> '' ORDER BY type_canonical")->fetchAll(PDO::FETCH_ASSOC) as $r)
					$has[(int) $r['user']][$r['type_canonical']] = true;

				$out['rows'] = array();

				foreach ($rows as $r)
					$out['rows'][] = goat_cp_licence($r) + array('user_id' => (int) $r['user'], 'name' => goat_cp_words($r['firstname'] . ' ' . $r['lastname']), 'ein' => (string) $r['ein'],
					                                             'has' => isset($has[(int) $r['user']]) ? array_map('strval', array_keys($has[(int) $r['user']])) : array());
			}
			else
			{
				goat_cp_crew($pdo, $what['user_id']);

				$q = $pdo->prepare('SELECT ' . GOAT_CP_COLUMNS . ' FROM user_licenses l WHERE l.`user` = ? AND ' . GOAT_CP_LICENCE . ' ORDER BY COALESCE(l.type_canonical, l.type), l.id');
				$q->execute(array($what['user_id']));
				$out['licences'] = array_map('goat_cp_licence', $q->fetchAll(PDO::FETCH_ASSOC));

				$days = goat_cp_days($pdo, $what['user_id']);
				$q    = $pdo->prepare('SELECT i.venue_id, v.venue, MAX(i.file) AS file FROM crew_venue_induction i LEFT JOIN venues v ON v.id = i.venue_id
				                        WHERE i.crew_id = ? GROUP BY i.venue_id, v.venue ORDER BY v.venue, i.venue_id');
				$q->execute(array($what['user_id']));
				$out['inductions'] = array();

				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
					$out['inductions'][] = array('venue_id' => (int) $r['venue_id'], 'venue' => goat_cp_words($r['venue']),
					                             'day' => isset($days[(int) $r['venue_id']]) ? $days[(int) $r['venue_id']] : '', 'file' => (string) $r['file'] !== '');

				$courses = array();

				foreach ($pdo->query('SELECT v.id, v.venue, c.id AS course, c.title FROM venues v
				                        LEFT JOIN venue_induction_covers o ON o.venue_id = v.id LEFT JOIN venue_induction_catalogue c ON c.id = o.catalogue_id
				                       WHERE v.active = 1 AND v.has_induction = 1 ORDER BY v.venue, v.id')->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
					$key = $r['course'] === null ? 'v' . $r['id'] : 'c' . $r['course'];

					if (!isset($courses[$key]))
						$courses[$key] = array('name' => goat_cp_words($r['course'] === null ? $r['venue'] : $r['title']), 'venues' => array());

					$courses[$key]['venues'][] = array('id' => (int) $r['id'], 'name' => goat_cp_words($r['venue']));
				}

				$out['courses'] = array_values($courses);
			}
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-papers: ' . $kind . ', ' . $e->getCode() . ' ' . $e->getMessage());
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');
		}

		$json = json_encode($out, JSON_UNESCAPED_UNICODE);

		if ($json === false)
			goat_ops_refuse(500, 'names', 'The record could not be read');

		die($json);
	}

	/* ============================ CHANGING ============================ */

	$row    = null;
	$user   = isset($what['user_id']) ? $what['user_id'] : 0;
	$action = 'crew.papers.' . $kind;
	$venues = $kind === 'induct' ? goat_cp_ids($what['venues']) : array();
	$after  = json_encode(array_diff_key($what, array('kind' => 1, 'was' => 1)) + array('file' => $tmp === null ? null : hash_file('sha256', $tmp)), JSON_UNESCAPED_UNICODE);

	try
	{
		$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

		if ($user === 0)
		{
			$row  = goat_cp_row($pdo, $what['licence_id']);
			$user = $row === false ? 0 : (int) $row['user'];
		}

		/* The log is about the licence where there is one: a removed one has no person to go by. */
		$about = isset($what['licence_id']) ? $what['licence_id'] : $user;
		$seen  = goat_ops_seen($pdo, $caller, $action, $about, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This was already refused');
		if ($user === 0 && $kind === 'remove' && $seen !== null)   /* an earlier try got that far */
		{
			goat_ops_log_end($pdo, $caller, 'done');
			die('{"ok":true,"saved":true}');
		}
		if ($user === 0)
			goat_ops_refuse(404, 'missing', 'That licence was not found');
		if ($seen === null)
			goat_cp_crew($pdo, $user);

		/* One file at a time for each person, as ops-crew-file.php, until this connection closes. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_crew_file_' . $user));

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('This record is being changed right now');
			goat_ops_refuse(409, 'busy', 'This record is being changed right now');
		}

		if ($row !== null)   /* again, now nobody else is changing it */
		{
			$row = goat_cp_row($pdo, $what['licence_id']);

			if ($row === false && !($kind === 'remove' && $seen !== null))
				goat_ops_refuse(404, 'missing', 'That licence was not found');

			$now = $row === false ? null : array_diff_key(goat_cp_licence($row), array('id' => 1, 'file' => 1));
		}

		if ($seen === null)
		{
			if (isset($what['was']))
			{
				ksort($now);
				ksort($what['was']);

				if ($now !== $what['was'])
					goat_ops_refuse(409, 'changed', 'The licence has changed since it was read');
			}
			if ($kind === 'sort' && ($now['code'] !== null || (int) $row['type_triaged'] !== 0))
				goat_ops_refuse(409, 'sorted', 'Somebody has sorted that one already');
			if (($kind === 'add' && goat_cp_holds($pdo, $user, $what['code'], 0))
			    || ($kind === 'change' && $what['code'] !== $now['code'] && goat_cp_holds($pdo, $user, $what['code'], $what['licence_id'])))
				goat_ops_refuse(409, 'already', 'They have a licence of that type already');

			if ($kind === 'induct')
			{
				$q = $pdo->query('SELECT COUNT(*) FROM venues WHERE active = 1 AND has_induction = 1 AND id IN (' . implode(',', $venues) . ')');

				if ((int) $q->fetchColumn() !== count($venues))
					goat_ops_refuse(422, 'venue', 'One of those venues has no induction');

				if (!$what['sure'])
					foreach (array_intersect_key(goat_cp_days($pdo, $user), array_flip($venues)) as $day)
						if ($day > $what['completed'])
							goat_ops_refuse(409, 'later', 'There is a later one on their record');
			}

			goat_ops_log_start($pdo, $caller, $action, $about, $row === null ? '' : json_encode(array('user' => $user) + $now + array('pdf' => $row['pdf_file']), JSON_UNESCAPED_UNICODE), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-papers: before saving, ' . $e->getCode() . ' ' . $e->getMessage());

		if (isset($seen) && $seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	/*
	/* Each of these can be run again after stopping anywhere. A PDF kept by a try that stopped
	/* may be left with no row naming it. It does no harm.
	*/
	try
	{
		$date = function ($d) { return $d === '' ? null : $d; };

		if ($kind === 'add' && !($seen !== null && goat_cp_holds($pdo, $user, $what['code'], 0)))
		{
			$q = $pdo->prepare('INSERT INTO user_licenses (`user`, type, type_canonical, type_triaged, pdf_file, has_image, date_certified, date_expiry)
			                    VALUES (?, ?, ?, 1, ?, 0, ?, ?)');
			$q->execute(array($user, $what['code'], $what['code'], $tmp === null ? null : goat_cf_keep($user, $tmp), $date($what['certified']), $date($what['expiry'])));
		}
		else if ($kind === 'change')
		{
			$args = array($what['code'], $what['code'], $date($what['certified']), $date($what['expiry']));

			if ($tmp !== null)
				$args[] = goat_cf_keep($user, $tmp);

			$args[] = $what['licence_id'];
			$q      = $pdo->prepare('UPDATE user_licenses SET type = ?, type_canonical = ?, type_triaged = 1, date_certified = ?, date_expiry = ?'
			                        . ($tmp === null ? '' : ', pdf_file = ?, has_image = 0') . ' WHERE id = ?');
			$q->execute($args);

			if ($tmp !== null)
				goat_cp_drop($pdo, $row);
		}
		else if ($kind === 'remove' && $row !== false)
		{
			$q = $pdo->prepare('DELETE FROM user_licenses WHERE id = ?');
			$q->execute(array($what['licence_id']));
			goat_cp_drop($pdo, $row);
		}
		else if ($kind === 'sort' && count($what['codes']) === 0)
		{
			$q = $pdo->prepare('UPDATE user_licenses SET type_triaged = 2 WHERE id = ?');
			$q->execute(array($what['licence_id']));
		}
		else if ($kind === 'sort')
		{
			/* The copies first and the row itself last, so a try that stops leaves it in the queue. */
			$old = goat_cp_licence($row);
			$set = array($date($what['certified'] !== '' ? $what['certified'] : $old['certified']), $date($what['expiry'] !== '' ? $what['expiry'] : $old['expiry']));

			foreach (array_slice($what['codes'], 1) as $c)
			{
				$q = $pdo->prepare('INSERT INTO user_licenses (`user`, type, type_canonical, type_triaged, pdf_file, has_image, date_certified, date_expiry)
				                    SELECT ?, ?, ?, 1, ?, ?, ?, ? FROM DUAL WHERE NOT EXISTS
				                      (SELECT 1 FROM user_licenses WHERE `user` = ? AND type = ? AND type_canonical = ? AND pdf_file <=> ? AND id > ?)');
				$q->execute(array($user, $row['type'], $c, $row['pdf_file'], (int) $row['has_image'], $set[0], $set[1],
				                  $user, $row['type'], $c, $row['pdf_file'], $what['licence_id']));

				/* An old photo is kept under the licence's own number, so each copy needs one. */
				if ($q->rowCount() > 0 && (int) $row['has_image'] === 1)
					foreach (array('licenseimg_', 'licenseimg_large_') as $n)
						if (is_file(BASEPATH . 'images/licensepics/' . $n . (int) $row['id'] . '.jpg'))
							@copy(BASEPATH . 'images/licensepics/' . $n . (int) $row['id'] . '.jpg', BASEPATH . 'images/licensepics/' . $n . (int) $pdo->lastInsertId() . '.jpg');
			}

			$q = $pdo->prepare('UPDATE user_licenses SET type_canonical = ?, type_triaged = 1, date_certified = ?, date_expiry = ? WHERE id = ?');
			$q->execute(array($what['codes'][0], $set[0], $set[1], $what['licence_id']));
		}
		else if ($kind === 'induct')
		{
			$day  = new DateTime($what['completed'] . ' 00:00:00', new DateTimeZone('Australia/Melbourne'));
			$kept = goat_cf_keep($user, $tmp);

			foreach ($venues as $v)
			{
				$q = $pdo->prepare("INSERT INTO user_licenses (`user`, venue, type, pdf_file, has_image) VALUES (?, ?, 'Induction Certificate', ?, 0)");
				$q->execute(array($user, $v, $kept));
				$q = $pdo->prepare('DELETE FROM crew_venue_induction WHERE crew_id = ? AND venue_id = ?');
				$q->execute(array($user, $v));
				$q = $pdo->prepare('INSERT INTO crew_venue_induction (crew_id, venue_id, complete_date, file) VALUES (?, ?, ?, ?)');
				$q->execute(array($user, $v, $day->getTimestamp(), $kept));
			}

			if (count(array_filter(array_intersect_key(goat_cp_days($pdo, $user), array_flip($venues)), function ($d) use ($what) { return $d === $what['completed']; })) !== count($venues))
				throw new RuntimeException('it is not on the record');
		}
	}
	catch (Exception $e)
	{
		error_log('ops-crew-papers: ' . $kind . ' for ' . $user . ', ' . $e->getCode() . ' ' . $e->getMessage());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
