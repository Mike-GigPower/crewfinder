<?php

	/*
	/* Changes ONE field, bookings.notes, for the web GOAT's server. First file to
	/* use ops-write-lib.php; read that first.
	/*
	/* POST {"booking_id": 12380, "expected": "...", "notes": "..."}
	/*
	/*   expected   the notes as get-booking.php gave them, untouched. If they have
	/*              changed since, nothing is saved.
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 closed | changed   422 characters | long
	/* 500 without "saved": it may have been changed.
	/*
	/* NO OTHER FIELD, on purpose. The booking reference prints on invoices, and
	/* closing a booking starts SmartStaff's accounting.
	/*
	/* Bound values, never $db->sc(): that leaves numeric text unquoted, so "007"
	/* would be stored as "7".
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();

	$bookingID = (isset($body['booking_id']) && is_int($body['booking_id'])) ? $body['booking_id'] : 0;

	if ($bookingID <= 0 || !isset($body['expected']) || !is_string($body['expected'])
	    || !isset($body['notes']) || !is_string($body['notes']) || strpos($body['notes'], "\0") !== false)
		goat_ops_refuse(400, 'body', 'booking_id, expected and notes required');

	$expected = $body['expected'];
	$notes    = $body['notes'];
	$action   = 'booking.notes';

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $action, $bookingID, $notes);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'started')
			goat_ops_unknown('An earlier try at this change did not finish');
		if ($seen !== null)
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		$q = $pdo->prepare('SELECT status, notes FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$booking = $q->fetch(PDO::FETCH_ASSOC);

		if ($booking === false)
			goat_ops_refuse(404, 'missing', 'Booking not found');
		if ((int) $booking['status'] !== 0)
			goat_ops_refuse(409, 'closed', 'This booking is closed');
		if ((string) $booking['notes'] !== $expected)
			goat_ops_refuse(409, 'changed', 'The notes have changed since they were read');

		/*
		/* Will the column hold these words exactly? Asked before saving, because
		/* without strict mode MariaDB would store "?" or cut the text short and
		/* call it a success.
		*/

		$col = $pdo->query("SELECT CHARACTER_SET_NAME AS cs, CHARACTER_OCTET_LENGTH AS max_bytes
		                      FROM information_schema.COLUMNS
		                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'notes'")
		           ->fetch(PDO::FETCH_ASSOC);

		if ($col === false || !preg_match('/^[a-z0-9]+\z/', (string) $col['cs']))
			goat_ops_refuse(500, 'column', 'The notes column could not be checked');

		$q = $pdo->prepare('SELECT BINARY CONVERT(CONVERT(? USING ' . $col['cs'] . ') USING utf8mb4) = BINARY ? AS same,
		                           LENGTH(CONVERT(? USING ' . $col['cs'] . ')) AS bytes');
		$q->execute(array($notes, $notes, $notes));
		$fit = $q->fetch(PDO::FETCH_ASSOC);

		if ((int) $fit['same'] !== 1)
			goat_ops_refuse(422, 'characters', 'The notes have a character SmartStaff can\'t store');
		if ((int) $fit['bytes'] > (int) $col['max_bytes'])
			goat_ops_refuse(422, 'long', 'The notes are too long for SmartStaff');

		goat_ops_log_start($pdo, $caller, $action, $bookingID, $expected, $notes);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-notes: before saving, ' . $e->getCode());

		/* Duplicate request number: its twin got in first and may have saved. */
		if ((string) $e->getCode() === '23000')
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		/*
		/* The checks again, inside the UPDATE, so nothing can slip in between.
		/* Compared byte for byte in one character set: the column may be latin1,
		/* and an ordinary = would ignore capitals and trailing spaces.
		*/

		$q = $pdo->prepare("UPDATE bookings SET notes = ?
		                     WHERE id = ? AND status = 0
		                       AND BINARY CONVERT(COALESCE(notes, '') USING utf8mb4) = BINARY ?");
		$q->execute(array($notes, $bookingID, $expected));
		$changed = $q->rowCount();   /* 0 also when the words were the same already */

		$q = $pdo->prepare('SELECT notes FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$now = $q->fetch(PDO::FETCH_ASSOC);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-notes: while saving, ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	if ($now === false || (string) $now['notes'] !== $notes)
	{
		/* Saved, then different: somebody else saved straight after. Left 'started'. */
		if ($changed > 0)
			goat_ops_unknown('The notes were saved, then changed again');

		goat_ops_log_end($pdo, $caller, 'refused');
		goat_ops_refuse(409, 'changed', 'The notes have changed since they were read');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
