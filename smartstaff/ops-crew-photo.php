<?php

	/*
	/* Replaces a crew member's picture, for the web GOAT. Read ops-write-lib.php first. GOAT 27
	/* project doc: DESIGN-web-small-jobs.
	/*
	/* POST, multipart: "file", a 125 x 138 JPEG, and "what", which is JSON: {"user_id": 5925}
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   403 crew   422 file | big
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE OLD PICTURE IS ALWAYS KEPT beside it, as crewimg_<user>_<time>.jpg, under a name nobody
	/* has. As admin-set-crew-photo.php, which the desktop uses.
	/*
	/* A PICTURE COMES READY MADE: PHP 8.3 here has its image functions switched off, which is why
	/* that file is held on PHP 5.6. See ops-crew-file.php.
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

	$caller = goat_ops_write_caller();
	$what   = isset($_POST['what']) && is_string($_POST['what']) ? json_decode($_POST['what'], true) : null;

	if (!is_array($what) || count($what) !== 1 || !isset($what['user_id']) || !is_int($what['user_id']) || $what['user_id'] < 1)
		goat_ops_refuse(400, 'body', 'user_id required');

	$user = $what['user_id'];
	$tmp  = goat_cf_sent('file', 'The photo');

	if ($tmp === null)
		goat_ops_refuse(400, 'body', 'file required');

	$info = @getimagesize($tmp);

	if ($info === false || (int) $info[2] !== IMAGETYPE_JPEG || $info[0] !== 125 || $info[1] !== 138)
		goat_ops_refuse(422, 'file', 'The photo is not a 125 x 138 JPEG');

	$hash  = hash_file('sha256', $tmp);
	$dir   = BASEPATH . 'images/crewpics/';
	$photo = $dir . 'crewimg_' . $user . '.jpg';
	$after = json_encode(array('file' => $hash));
	$pdo   = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$seen = null;

	try
	{
		$seen = goat_ops_seen($pdo, $caller, 'crew.photo', $user, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');

		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($user));
		$group = $q->fetchColumn();
		$q->closeCursor();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Crew member not found');
		if ((int) $group !== 3 || $user === GOAT_OPS_PLACEHOLDER)
			goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');

		/* One at a time for each person, until this connection closes. ops-crew-file.php takes it too. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_crew_file_' . $user));

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('Another file is being added to this record');
			goat_ops_refuse(409, 'busy', 'Another file is being added to this record');
		}

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, 'crew.photo', $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-photo: before saving, ' . $e->getCode());

		if ($seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	clearstatcache();

	/* There already: an earlier try got this far, or it's the same picture again. */
	if (!is_file($photo) || hash_file('sha256', $photo) !== $hash)
	{
		$part = $photo . '.' . $caller['request'] . '.part';
		$kept = !is_file($photo);

		for ($n = 1; !$kept && $n <= 100; $n++)
		{
			$back = $dir . 'crewimg_' . $user . '_' . time() . ($n > 1 ? '_' . $n : '') . '.jpg';
			$fh   = @fopen($back, 'x');

			if ($fh === false)
				continue;

			fclose($fh);
			$kept = @copy($photo, $back) && hash_file('sha256', $back) === hash_file('sha256', $photo);

			if (!$kept)
				@unlink($back);
			break;
		}

		/* Whole before it gets its name, so nobody is ever shown half a picture. */
		if (!$kept || !@copy($tmp, $part) || hash_file('sha256', $part) !== $hash || !@rename($part, $photo))
		{
			@unlink($part);
			error_log('ops-crew-photo: ' . $user . ', ' . ($kept ? 'could not be put in place' : 'the old one could not be kept'));
			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_refuse(500, 'disk', 'SmartStaff could not save the picture');
		}
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
