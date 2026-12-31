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
	/* A licence may come without a file, as on the desktop. Nothing else may.
	/*
	/* 200 {"ok":true,"saved":true}, with "repeat":true when it was there already
	/* Refused, nothing saved: {"saved":false,"code":...,"error":...}
	/*   404 person (no such record from here)   409 busy | failed
	/*   422 file | big | type | date | venue
	/* 500 without "saved": some of it may have been saved. Send it again: it only adds
	/* what's missing.
	/*
	/* POST the same way with "kind": "status" and no file. Changes nothing.
	/*   200 {"ok":true,"photo":true,"contract":false,"licences":["CI"],"inductions":[12],
	/*        "types":["CI",...],"venues":[{"id":12,"name":"..."}]}
	/*   types and venues are what SmartStaff would take: published licence codes, and active
	/*   venues that have an induction, by name.
	/*
	/* NEVER REPLACES ANYTHING. What's already on the record stays as it is.
	/*
	/* ONLY records made by ops-crew-create.php for that very applicant, so a mix-up can't put
	/* one person's papers on another's record.
	/*
	/* FILE NAMES are <user>_<unix time>.pdf like everybody else's, but a name is claimed
	/* before it is written. The older files here would write over a PDF that came for the
	/* same person in the same second.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('licence-catalogue-lib.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	define('GOAT_CF_MOST', 10485760);   /* 10 MB, as the other files */

	/* A real YYYY-MM-DD that isn't after today in Melbourne. */
	function goat_cf_past($text)
	{
		$today = new DateTime('now', new DateTimeZone('Australia/Melbourne'));

		return is_string($text) && preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
		    && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && $text <= $today->format('Y-m-d');
	}

	/* Keeps an uploaded PDF under a name nobody has. Returns the name, or throws. */
	function goat_cf_keep($user, $tmp)
	{
		$dir = BASEPATH . 'user_uploads/';

		for ($t = time(), $n = 0; $n < 60; $n++)
		{
			$name = $user . '_' . ($t + $n) . '.pdf';
			$fh   = @fopen($dir . $name, 'x');   /* fails if it's there: two can't get one name */

			if ($fh === false)
				continue;

			fclose($fh);

			if (@copy($tmp, $dir . $name) && filesize($dir . $name) === filesize($tmp))
				return $name;

			@unlink($dir . $name);
			break;
		}

		throw new RuntimeException('the file could not be kept');
	}

	/*
	/* The picture add-crew.php makes: a 125 x 138 JPEG, cut evenly from the middle. Done
	/* here with GD because lib/phpThumb is from 2016 and stops PHP 8 dead, which is why
	/* admin-set-crew-photo.php is held on PHP 5.6.
	*/
	function goat_cf_small($from, $to)
	{
		$info = @getimagesize($from);

		if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40000000)
			return false;

		$big = ((int) $info[2] === IMAGETYPE_PNG) ? @imagecreatefrompng($from) : @imagecreatefromjpeg($from);

		if (!$big)
			return false;

		$scale = min($info[0] / 125, $info[1] / 138);
		$w     = max(1, (int) round(125 * $scale));
		$h     = max(1, (int) round(138 * $scale));
		$small = imagecreatetruecolor(125, 138);

		imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));   /* behind a see-through PNG */

		return imagecopyresampled($small, $big, 0, 0, (int) (($info[0] - $w) / 2), (int) (($info[1] - $h) / 2), 125, 138, $w, $h)
		    && imagejpeg($small, $to, 80) && filesize($to) > 0;
	}

	$caller = goat_ops_write_caller();
	$what   = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;
	$kind   = is_array($what) && isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';
	$who    = is_array($what) && isset($what['candidate']) && is_string($what['candidate']) ? $what['candidate'] : '';
	$user   = is_array($what) && isset($what['user_id']) && is_int($what['user_id']) ? $what['user_id'] : 0;
	$needs  = array('status' => array(), 'photo' => array(), 'licence' => array('type', 'certified'),
	                'induction' => array('venues', 'completed'), 'contract' => array('signed_at', 'version'));

	if (!isset($needs[$kind]) || $user <= 0 || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $who)
	    || count($what) !== 3 + count($needs[$kind]))
		goat_ops_refuse(400, 'body', 'candidate, user_id, kind and its details required');

	foreach ($needs[$kind] as $n)
		if (!isset($what[$n]) || ($n === 'venues' ? !is_array($what[$n]) : !is_string($what[$n])))
			goat_ops_refuse(400, 'body', $n . ' required');

	$tmp = null;

	if (isset($_FILES['file']))
	{
		$f = $_FILES['file'];

		if (is_array($f['error']) || $f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > GOAT_CF_MOST)
			goat_ops_refuse(422, 'big', 'The file is too big');
		if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] < 1)
			goat_ops_refuse(422, 'file', 'The file did not arrive whole');

		$tmp = $f['tmp_name'];
	}

	if ($kind === 'status' ? $tmp !== null : ($tmp === null && $kind !== 'licence'))
		goat_ops_refuse(400, 'body', $kind === 'status' ? 'status takes no file' : 'file required');

	if ($kind === 'photo')
	{
		$info = @getimagesize($tmp);

		if ($info === false || !in_array((int) $info[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG), true))
			goat_ops_refuse(422, 'file', 'The photo is not a JPEG or PNG');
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

	/* Every venue on their record with a completion date. */
	$inducted = function () use ($pdo, $user)
	{
		$q = $pdo->prepare('SELECT DISTINCT venue_id FROM crew_venue_induction WHERE crew_id = ? AND complete_date > 0');
		$q->execute(array($user));

		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	};

	$hasContract = function () use ($pdo, $user)
	{
		$q = $pdo->prepare("SELECT COUNT(*) FROM user_documents WHERE `user` = ? AND doc_type = 'contract'");
		$q->execute(array($user));

		return (int) $q->fetchColumn() > 0;
	};

	$there = function () use ($kind, $what, $venues, $photo, $pdo, $user, $inducted, $hasContract)
	{
		if ($kind === 'photo')
			return is_file($photo);
		if ($kind === 'contract')
			return $hasContract();
		if ($kind === 'induction')
			return count(array_diff($venues, $inducted())) === 0;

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

		$q = $pdo->prepare("SELECT COUNT(*) FROM goat_web_changes c JOIN users u ON u.id = c.subject_id AND u.usergroupID = 3
		                     WHERE c.action = 'crew.create' AND c.state = 'done' AND c.subject_id = ? AND c.after_text LIKE ?");
		$q->execute(array($user, '{"candidate":"' . $who . '"%'));

		if ((int) $q->fetchColumn() < 1)
			goat_ops_refuse(404, 'person', 'That crew record was not made from this application');

		if ($kind === 'status')
		{
			$q = $pdo->prepare("SELECT DISTINCT COALESCE(type_canonical, type) FROM user_licenses WHERE `user` = ? AND type <> 'Induction Certificate'");
			$q->execute(array($user));
			$licences = $q->fetchAll(PDO::FETCH_COLUMN);
			$list     = array();

			foreach ($pdo->query('SELECT id, venue FROM venues WHERE active = 1 AND has_induction = 1 ORDER BY venue, id')->fetchAll(PDO::FETCH_ASSOC) as $v)
				$list[] = array('id' => (int) $v['id'], 'name' => trim(html_entity_decode((string) $v['venue'], ENT_QUOTES, 'UTF-8')));

			$out = json_encode(array('ok' => true, 'photo' => is_file($photo), 'contract' => $hasContract(), 'licences' => $licences,
			                         'inductions' => $inducted(), 'types' => $types, 'venues' => $list));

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
			/* Finished before it gets its name. */
			$part = $photo . '.' . $caller['request'] . '.part';

			if (!goat_cf_small($tmp, $part))
			{
				@unlink($part);
				goat_ops_log_end($pdo, $caller, 'refused');
				goat_ops_refuse(422, 'file', 'The photo could not be made smaller');
			}

			if (is_file($photo) || !rename($part, $photo))
			{
				@unlink($part);
				throw new RuntimeException('the photo could not be kept');
			}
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
				$q = $pdo->prepare("INSERT INTO user_documents (`user`, doc_type, pdf_file, signed_at, version, created_ts) VALUES (?, 'contract', ?, ?, ?, ?)");
				$q->execute(array($user, $kept, $what['signed_at'], $what['version'] === '' ? null : $what['version'], time()));
			}
			else
			{
				$day  = new DateTime($what['completed'] . ' 00:00:00', new DateTimeZone('Australia/Melbourne'));
				$left = array_diff($venues, $inducted());

				foreach ($left as $v)
				{
					/* The certificate also shows with their licences. A try that broke off between
					/* the two rows has left that one behind already. */
					$q = $pdo->prepare("INSERT INTO user_licenses (`user`, venue, type, pdf_file, has_image)
					                    SELECT ?, ?, 'Induction Certificate', ?, 0 FROM DUAL
					                     WHERE NOT EXISTS (SELECT 1 FROM user_licenses WHERE `user` = ? AND venue = ? AND type = 'Induction Certificate')");
					$q->execute(array($user, $v, $kept, $user, $v));

					$q = $pdo->prepare('DELETE FROM crew_venue_induction WHERE crew_id = ? AND venue_id = ?');
					$q->execute(array($user, $v));
					$q = $pdo->prepare('INSERT INTO crew_venue_induction (crew_id, venue_id, complete_date, file) VALUES (?, ?, ?, ?)');
					$q->execute(array($user, $v, $day->getTimestamp(), $kept));
				}
			}
		}

		if (!$there())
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
