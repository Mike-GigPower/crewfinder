<?php

	/*
	/* Puts one of an applicant's own files on the crew record that ops-crew-create.php made
	/* for them. For the web GOAT's server. Read ops-write-lib.php first. GOAT 27 project
	/* doc: DESIGN-web-conversion.
	/*
	/* POST, multipart: "file", and "what", which is JSON:
	/*   {"candidate": "...", "user_id": 10400, "kind": "photo"}
	/*   {..., "kind": "licence",   "type": "CI", "certified": "2025-01-31"}      "" = no date
	/*   {..., "kind": "induction", "venues": [12, 13], "completed": "2026-11-20"}
	/*   {..., "kind": "contract",  "signed_at": "2026-12-01 14:30:00", "version": "casual-v1"}
	/* Two answers from their application go the same way, with no file:
	/*   {..., "kind": "dietary",   "state": "none" | "declared", "options": ["halal"], "note": "",
	/*         "consent_at": "2026-12-01T03:04:05Z"}      as dietary-set.php, source 'apply'
	/*   {..., "kind": "transport", "has_vehicle": true}  as transport-set.php, source 'apply'
	/* A licence may come without a file, as on the desktop. Nothing else may.
	/*
	/* 200 {"ok":true,"saved":true}, with "repeat":true when it was there already
	/* Refused, nothing saved: {"saved":false,"code":...,"error":...}
	/*   404 person (no such record from here)   409 busy | failed
	/*   422 file | big | type | date | venue | dietary
	/* 500 without "saved": some of it may have been saved. Send it again: it only adds
	/* what's missing.
	/*
	/* POST the same way with "kind": "status" and no file. Changes nothing.
	/*   200 {"ok":true,"photo":true,"contract":false,"licences":["CI"],"inductions":[{"id":12,"day":"2026-11-20"}],
	/*        "visa":false,"dietary":false,"transport":false,"types":["CI",...],"venues":[{"id":12,"name":"..."}]}
	/*   dietary and transport are whether an answer is on record, whoever gave it. visa is
	/*   whether they're on record as a visa worker, and nothing more. The visa itself
	/*   comes from Crew Hub, through crewhub-set-visa.php.
	/*   "returning":false,"since":["photo","licence:CI"]   what has come from this application
	/*   types and venues are what SmartStaff would take: published licence codes, and active
	/*   venues that have an induction, by name.
	/*
	/* A PHOTO COMES READY MADE, as add-crew.php makes them: a 125 x 138 JPEG. PHP 8.3 here has
	/* its image functions switched off, and lib/phpThumb (2016) can't run on it, which is why
	/* admin-set-crew-photo.php is held on PHP 5.6. So the web GOAT makes it small first.
	/*
	/* FOR SOMEBODY NEW, IT NEVER REPLACES ANYTHING but an induction by a later one. What's on
	/* the record stays as it is.
	/*
	/* FOR SOMEBODY RETURNING, what they've just sent in takes over from what they left
	/* behind, once: the photo and the contract (the old files are kept), the dietary answer,
	/* and an induction that is older than the one sent. A licence they already have stays,
	/* and so does a transport answer, which is theirs to change in Crew Hub.
	/*
	/* ONLY records made by ops-crew-create.php for that very applicant, so a mix-up can't put
	/* one person's papers on another's record.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('licence-catalogue-lib.php');
	include_once('ops-write-lib.php');
	include_once('ops-file-lib.php');
	include_once('dietary-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* A real YYYY-MM-DD that isn't after today in Melbourne. */
	function goat_cf_past($text)
	{
		$today = new DateTime('now', new DateTimeZone('Australia/Melbourne'));

		return is_string($text) && preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
		    && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $text <= $today->format('Y-m-d');
	}

	$caller = goat_ops_write_caller();
	$what   = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;
	$kind   = is_array($what) && isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';
	$who    = is_array($what) && isset($what['candidate']) && is_string($what['candidate']) ? $what['candidate'] : '';
	$user   = is_array($what) && isset($what['user_id']) && is_int($what['user_id']) ? $what['user_id'] : 0;
	$needs  = array('status' => array(), 'photo' => array(), 'licence' => array('type', 'certified'),
	                'induction' => array('venues', 'completed'), 'contract' => array('signed_at', 'version'),
	                'dietary' => array('state', 'options', 'note', 'consent_at'), 'transport' => array('has_vehicle'));
	$shape  = array('venues' => 'is_array', 'options' => 'is_array', 'has_vehicle' => 'is_bool');   /* the rest are words */

	if (!isset($needs[$kind]) || $user <= 0 || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $who)
	    || count($what) !== 3 + count($needs[$kind]))
		goat_ops_refuse(400, 'body', 'candidate, user_id, kind and its details required');

	foreach ($needs[$kind] as $n)
		if (!isset($what[$n]) || !call_user_func(isset($shape[$n]) ? $shape[$n] : 'is_string', $what[$n]))
			goat_ops_refuse(400, 'body', $n . ' required');

	$tmp = goat_cf_sent('file', 'The file');

	$fileless = in_array($kind, array('status', 'dietary', 'transport'), true);

	if ($fileless ? $tmp !== null : ($tmp === null && $kind !== 'licence'))
		goat_ops_refuse(400, 'body', $fileless ? 'that takes no file' : 'file required');

	if ($kind === 'photo')
	{
		$info = @getimagesize($tmp);

		if ($info === false || (int) $info[2] !== IMAGETYPE_JPEG || $info[0] !== 125 || $info[1] !== 138)
			goat_ops_refuse(422, 'file', 'The photo is not a 125 x 138 JPEG');
	}
	else if ($tmp !== null && file_get_contents($tmp, false, null, 0, 5) !== '%PDF-')
		goat_ops_refuse(422, 'file', 'That is not a PDF');

	$types = goat_licence_allowed_types();

	if ($types === false)
		goat_ops_refuse(503, 'database', 'The licence list could not be read');
	if ($kind === 'licence' && !in_array($what['type'], $types, true))
		goat_ops_refuse(422, 'type', 'SmartStaff has no licence type by that name');
	if ($kind === 'licence' && $what['certified'] !== '' && !goat_cf_past($what['certified']))
		goat_ops_refuse(422, 'date', 'The licence has an impossible date');
	if ($kind === 'induction' && !goat_cf_past($what['completed']))
		goat_ops_refuse(422, 'date', 'The induction has an impossible date');
	if ($kind === 'contract' && (!preg_match('/^(20[0-9]{2}-[0-9]{2}-[0-9]{2}) ([01][0-9]|2[0-3])(:[0-5][0-9]){2}\z/', $what['signed_at'], $m)
	    || !goat_cf_past($m[1]) || strlen($what['version']) > 64 || preg_match('/[^ -~]/', $what['version'])))
		goat_ops_refuse(422, 'date', 'The contract has an impossible date or version');

	/* The rules in dietary-set.php. */
	if ($kind === 'dietary')
	{
		$vocab = goat_dietary_options();
		$ticks = array();

		foreach ($what['options'] as $o)
		{
			if (!is_string($o) || !isset($vocab[$o]))
				goat_ops_refuse(422, 'dietary', 'Unknown dietary option');
			$ticks[$o] = true;
		}

		$ticks = array_values(array_intersect(array_keys($vocab), array_keys($ticks)));   /* in their own order */
		$diet  = trim($what['note']);
		$given = $what['consent_at'] === '' ? null : strtotime($what['consent_at']);

		if (($what['state'] !== 'none' && $what['state'] !== 'declared') || $given === false || goat_dietary_len($diet) > 300
		    || ($what['state'] === 'declared' && (count($ticks) === 0
		        || ($diet === '' && count(array_intersect(goat_dietary_note_required(), $ticks)) > 0))))
			goat_ops_refuse(422, 'dietary', 'The dietary answer is not complete');
	}

	$venues = array();

	if ($kind === 'induction')
	{
		foreach ($what['venues'] as $v)
		{
			if (!is_int($v) || $v <= 0)
				goat_ops_refuse(400, 'body', 'venues must be venue ids');
			$venues[] = $v;
		}

		$venues = array_values(array_unique($venues));

		if (count($venues) < 1 || count($venues) > 20)
			goat_ops_refuse(400, 'body', 'venues must be venue ids');
	}

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$photo = BASEPATH . 'images/crewpics/crewimg_' . $user . '.jpg';

	/* Every venue on their record with a completion date => the latest day, in Melbourne. */
	$inducted = function () use ($pdo, $user)
	{
		$q = $pdo->prepare('SELECT venue_id, MAX(complete_date) AS at FROM crew_venue_induction WHERE crew_id = ? AND complete_date > 0 GROUP BY venue_id');
		$q->execute(array($user));
		$days = array();

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$d = new DateTime('@' . (int) $row['at']);
			$d->setTimezone(new DateTimeZone('Australia/Melbourne'));
			$days[(int) $row['venue_id']] = $d->format('Y-m-d');
		}

		return $days;
	};

	/* The venues in this request with no induction, or an older one. */
	$behind = function () use ($inducted, $venues, $what)
	{
		$days = $inducted();
		$left = array();

		foreach ($venues as $v)
			if (!isset($days[$v]) || $days[$v] < $what['completed'])
				$left[] = $v;

		return $left;
	};

	$returning = false;   /* set once the database has said */
	$since     = array();

	$hasContract = function () use ($pdo, $user)
	{
		$q = $pdo->prepare("SELECT COUNT(*) FROM user_documents WHERE `user` = ? AND doc_type = 'contract'");
		$q->execute(array($user));

		return (int) $q->fetchColumn() > 0;
	};

	/* An answer on record. No row, or a dietary row saying so, is no answer yet. */
	$answered = function ($table) use ($pdo, $user)
	{
		$q = $pdo->prepare($table === 'crew_dietary' ? "SELECT COUNT(*) FROM crew_dietary WHERE user_id = ? AND state <> 'not_answered'"
		                                             : 'SELECT COUNT(*) FROM crew_transport WHERE user_id = ?');
		$q->execute(array($user));

		return (int) $q->fetchColumn() > 0;
	};

	$there = function () use ($kind, $what, $venues, $photo, $pdo, $user, $behind, $hasContract, $answered, &$returning, &$since)
	{
		if ($returning && in_array($kind, array('photo', 'contract', 'dietary'), true))
			return in_array($kind, $since, true);
		if ($kind === 'dietary' || $kind === 'transport')
			return $answered('crew_' . $kind);
		if ($kind === 'photo')
			return is_file($photo);
		if ($kind === 'contract')
			return $hasContract();
		if ($kind === 'induction')
			return count($behind()) === 0;

		/* By its code; by what was typed only while nobody has sorted it. As admin-add-license.php. */
		$q = $pdo->prepare('SELECT COUNT(*) FROM user_licenses WHERE `user` = ? AND (type_canonical = ? OR (type_canonical IS NULL AND type = ?))');
		$q->execute(array($user, $what['type'], $what['type']));

		return (int) $q->fetchColumn() > 0;
	};

	$action = 'crew.file';
	$after  = json_encode(array('candidate' => $who, 'kind' => $kind)
	                      + array_intersect_key($what, array('type' => 1, 'venues' => 1))
	                      + array('file' => $tmp === null ? null : hash_file('sha256', $tmp)));

	try
	{
		$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

		if (!goat_cf_made_for($pdo, $user, $who))
			goat_ops_refuse(404, 'person', 'That crew record was not made from this application');

		$returning = goat_cf_returning($pdo, $user, $who);
		$since     = goat_cf_since($pdo, $user, $who);

		if ($kind === 'status')
		{
			$q = $pdo->prepare("SELECT DISTINCT COALESCE(type_canonical, type) FROM user_licenses WHERE `user` = ? AND type <> 'Induction Certificate'");
			$q->execute(array($user));
			$licences = $q->fetchAll(PDO::FETCH_COLUMN);
			$list     = array();
			$days     = array();

			foreach ($inducted() as $v => $day)
				$days[] = array('id' => $v, 'day' => $day);


			foreach ($pdo->query('SELECT id, venue FROM venues WHERE active = 1 AND has_induction = 1 ORDER BY venue, id')->fetchAll(PDO::FETCH_ASSOC) as $v)
				$list[] = array('id' => (int) $v['id'], 'name' => trim(html_entity_decode((string) $v['venue'], ENT_QUOTES, 'UTF-8')));

			$out = json_encode(array('ok' => true, 'photo' => is_file($photo), 'contract' => $hasContract(), 'licences' => $licences,
			                         'inductions' => $days, 'returning' => $returning, 'since' => $since, 'visa' => goat_cf_has_visa($pdo, $user),
			                         'dietary' => $answered('crew_dietary'), 'transport' => $answered('crew_transport'), 'types' => $types, 'venues' => $list));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'The record could not be read');

			die($out);
		}

		if ($kind === 'induction')
		{
			$q = $pdo->query('SELECT COUNT(*) FROM venues WHERE active = 1 AND has_induction = 1 AND id IN (' . implode(',', $venues) . ')');

			if ((int) $q->fetchColumn() !== count($venues))
				goat_ops_refuse(422, 'venue', 'One of those venues has no induction');
		}

		$seen = goat_ops_seen($pdo, $caller, $action, $user, $after);

		/* One file at a time for each person, until this connection closes. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_crew_file_' . $user));

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('Another file is being added to this record');
			goat_ops_refuse(409, 'busy', 'Another file is being added to this record');
		}

		$since = goat_cf_since($pdo, $user, $who);   /* again, now nobody else is adding */

		if ($there())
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

		goat_ops_log_start($pdo, $caller, $action, $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-file: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	$kept = null;   /* a PDF kept and not yet on the record */

	try
	{
		if ($kind === 'photo')
		{
			/* Whole before it gets its name, so nobody is ever shown half a picture. */
			$part = $photo . '.' . $caller['request'] . '.part';

			if (!@copy($tmp, $part) || filesize($part) !== filesize($tmp))
			{
				@unlink($part);
				throw new RuntimeException('the photo could not be copied');
			}

			/* Kept under a name nobody has, as admin-set-crew-photo.php does. */
			$old = !($returning && is_file($photo));

			for ($n = 1; !$old && $n <= 100; $n++)
			{
				$back = BASEPATH . 'images/crewpics/crewimg_' . $user . '_' . time() . ($n > 1 ? '_' . $n : '') . '.jpg';
				$fh   = @fopen($back, 'x');

				if ($fh === false)
					continue;

				fclose($fh);
				$old = @copy($photo, $back) && filesize($back) === filesize($photo);
				break;
			}

			if (!$old || (!$returning && is_file($photo)) || !rename($part, $photo))
			{
				@unlink($part);
				throw new RuntimeException('the photo could not be kept');
			}
		}
		else if ($kind === 'dietary')
		{
			/* Only over no answer: one they've given since, in Crew Hub, is newer than this. */
			$declared = $what['state'] === 'declared';
			$row      = array($what['state'], $declared ? implode(',', $ticks) : null, ($declared && $diet !== '') ? $diet : null,
			                  $given === null ? null : date('Y-m-d H:i:s', $given), date('Y-m-d H:i:s'), $caller['user'], $user);

			$q = $pdo->prepare("UPDATE crew_dietary SET state = ?, options = ?, note = ?, consent_at = ?, updated_at = ?, updated_by = ?, updated_source = 'apply'
			                     WHERE user_id = ?" . ($returning ? '' : " AND state = 'not_answered'"));
			$q->execute($row);
			$q = $pdo->prepare("INSERT IGNORE INTO crew_dietary (state, options, note, consent_at, updated_at, updated_by, user_id, updated_source)
			                    VALUES (?, ?, ?, ?, ?, ?, ?, 'apply')");
			$q->execute($row);
		}
		else if ($kind === 'transport')
		{
			$q = $pdo->prepare("INSERT IGNORE INTO crew_transport (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
			                    VALUES (?, ?, NULL, ?, ?, 'apply')");
			$q->execute(array($user, $what['has_vehicle'] ? 1 : 0, date('Y-m-d H:i:s'), $caller['user']));
		}
		else
		{
			$kept = ($tmp === null) ? null : goat_cf_keep($user, $tmp);

			if ($kind === 'licence')
			{
				$q = $pdo->prepare('INSERT INTO user_licenses (`user`, type, type_canonical, type_triaged, pdf_file, has_image, date_certified, date_expiry)
				                    VALUES (?, ?, ?, 1, ?, 0, ?, NULL)');
				$q->execute(array($user, $what['type'], $what['type'], $kept, $what['certified'] === '' ? null : $what['certified']));
			}
			else if ($kind === 'contract')
			{
				if ($returning)
				{
					$q = $pdo->prepare("UPDATE user_documents SET pdf_file = ?, signed_at = ?, version = ?, created_ts = ? WHERE `user` = ? AND doc_type = 'contract'");
					$q->execute(array($kept, $what['signed_at'], $what['version'] === '' ? null : $what['version'], time(), $user));
				}

				$q = $pdo->prepare("INSERT IGNORE INTO user_documents (`user`, doc_type, pdf_file, signed_at, version, created_ts) VALUES (?, 'contract', ?, ?, ?, ?)");
				$q->execute(array($user, $kept, $what['signed_at'], $what['version'] === '' ? null : $what['version'], time()));
			}
			else
			{
				$day  = new DateTime($what['completed'] . ' 00:00:00', new DateTimeZone('Australia/Melbourne'));
				$old  = $inducted();
				$left = $behind();

				foreach ($left as $v)
				{
					/* The certificate also shows with their licences. A try that broke off between
					/* the two rows has left that one behind already. */
					$q = $pdo->prepare("INSERT INTO user_licenses (`user`, venue, type, pdf_file, has_image)
					                    SELECT ?, ?, 'Induction Certificate', ?, 0 FROM DUAL
					                     WHERE NOT EXISTS (SELECT 1 FROM user_licenses WHERE `user` = ? AND venue = ? AND type = 'Induction Certificate')");
					$q->execute(array($user, $v, $kept, $user, isset($old[$v]) ? 0 : $v));   /* 0: a newer one, so always */

					$q = $pdo->prepare('DELETE FROM crew_venue_induction WHERE crew_id = ? AND venue_id = ?');
					$q->execute(array($user, $v));
					$q = $pdo->prepare('INSERT INTO crew_venue_induction (crew_id, venue_id, complete_date, file) VALUES (?, ?, ?, ?)');
					$q->execute(array($user, $v, $day->getTimestamp(), $kept));
				}
			}
		}

		/* What replaces something has to be looked at itself: something was there before. */
		if ($returning && $kind === 'photo')
			$landed = is_file($photo) && hash_file('sha256', $photo) === hash_file('sha256', $tmp);
		else if ($returning && $kind === 'contract')
		{
			$q = $pdo->prepare("SELECT COUNT(*) FROM user_documents WHERE `user` = ? AND doc_type = 'contract' AND pdf_file = ?");
			$q->execute(array($user, $kept));
			$landed = (int) $q->fetchColumn() === 1;
		}
		else if ($returning && $kind === 'dietary')
		{
			$q = $pdo->prepare("SELECT COUNT(*) FROM crew_dietary WHERE user_id = ? AND state = ? AND updated_source = 'apply'");
			$q->execute(array($user, $what['state']));
			$landed = (int) $q->fetchColumn() === 1;
		}
		else
			$landed = $there();

		if (!$landed)
			throw new RuntimeException('it is not on the record');
	}
	catch (Exception $e)
	{
		/* A kept PDF may be on a row already, so it stays. One that no row names does no harm. */
		error_log('ops-crew-file: ' . $kind . ' for ' . $user . ', ' . $e->getCode() . ' ' . ($e instanceof PDOException ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while adding the file');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
