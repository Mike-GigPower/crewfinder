<?php

	/* Anything the site prints while loading would end up in front of the picture. */
	ob_start();

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');

	/*
	/* GET ?user=<id>: one crew member's SmartStaff photo (125 x 138), as a JPEG.
	/* For the web GOAT's People pages. The desktop GOAT reads the same file through
	/* its own SmartStaff sign-in (/api/crew-photo).
	/*
	/* Same readers as list-crew-bulk.php: admin, leadership and operations sign-ins,
	/* or a server holding a read-all service key, which has already checked who is
	/* asking. Only images/crewpics/crewimg_<id>.jpg, the current photo. The id is
	/* digits only, so no other file can be asked for.
	/*
	/* 404 when there is no photo. Read-only, no database access of its own.
	/* PHP 5.x: array(), no ??, tabs.
	*/

	header('Content-Type: application/json');

	if (!goat_can_read_all())
	{
		goat_json_error(403, 'Admin or Leadership only');
	}

	if ($_SERVER['REQUEST_METHOD'] !== 'GET')
	{
		goat_json_error(405, 'GET required');
	}

	$user_id = isset($_GET['user']) ? $_GET['user'] : '';

	if (!is_string($user_id) || !preg_match('/^[1-9]\d{0,9}$/D', $user_id))
	{
		goat_json_error(400, 'user must be a user id');
	}

	$path = BASEPATH . 'images/crewpics/crewimg_' . $user_id . '.jpg';

	if (!is_file($path))
	{
		goat_json_error(404, 'No photo');
	}

	$bytes = @file_get_contents($path);

	if ($bytes === false || substr($bytes, 0, 3) !== "\xFF\xD8\xFF")
	{
		error_log('get-crew-photo: unreadable or not a JPEG: user ' . $user_id);
		goat_json_error(500, 'photo could not be read');
	}

	while (ob_get_level() > 0)
	{
		ob_end_clean();
	}

	header('Content-Type: image/jpeg');
	header('Content-Length: ' . strlen($bytes));
	header('X-Content-Type-Options: nosniff');
	header('Cache-Control: private, max-age=600');
	echo $bytes;
	exit;
