<?php

	/*
	/* Changes a booking's details for the web GOAT's server. Read ops-write-lib.php
	/* first. GOAT 27 project doc: DESIGN-web-edit-booking.
	/*
	/* POST {"booking_id": 12380, "changes": {
	/*        "reference":   {"from": "",         "to": "PO 77"},
	/*        "venue_id":    {"from": 803,        "to": 12},
	/*        "date":        {"from": 1799758800, "to": "2027-01-14"}}}
	/*
	/*   ONLY the fields that were changed. Nothing else on the booking is written.
	/*   from   the value as get-booking.php gave it, untouched
	/*   to     name, reference, notes: text. customer_id, contact_id, venue_id: an
	/*          active record. onsite_id: the same, or 0 for the Gig Power office.
	/*          date: YYYY-MM-DD; the calls don't move.
	/*
	/* ALL OR NOTHING: one UPDATE of one row.
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 closed | invoiced | busy | changed
	/*   422 name | date | line | record | characters | long
	/* 500 without "saved": it may have been changed.
	/*
	/* ONCE INVOICED, the fields an invoice prints (name, reference, customer,
	/* contact, venue) are refused: the invoice screens read them live. "Invoiced"
	/* is a row in `invoices`, or any call on one: some invoices carry no booking.
	/* This holds the lock that generate-invoice.php holds while it works. The
	/* UPDATE asks again, because SmartStaff's own Generate button takes no lock.
	/*
	/* NEVER WRITES status: closing a booking starts SmartStaff's accounting.
	/* Bound values, never $db->sc(): that would store "00123" as "123".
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

	define('GOAT_BE_OFFICE', 8051);   /* as GP_OFFICE_CONTACT_ID in update-booking.php */

	/* name sent => column, kind, printed on the invoice. The order is the log's. */
	$fields = array(
		'name'        => array('name',          'text',     true),
		'reference'   => array('reference',     'text',     true),
		'customer_id' => array('customerID',    'customer', true),
		'contact_id'  => array('userID',        'contact',  true),
		'onsite_id'   => array('onsiteUserID',  'contact',  false),
		'venue_id'    => array('venueID',       'venue',    true),
		'date'        => array('creation_date', 'date',     false),
		'notes'       => array('notes',         'text',     false)
	);

	/* "Is it on an invoice", for a booking id bound twice. */
	$invoicedSql = '(EXISTS (SELECT 1 FROM invoices WHERE invoices.bookingID = ?)
	              OR EXISTS (SELECT 1 FROM calls WHERE calls.bookingID = ? AND calls.invoiceID > 0))';

	function goat_be_same($column, $kind)
	{
		/* Byte for byte: the column may be latin1, and = ignores capitals. */
		return ($kind === 'text')
			? 'BINARY CONVERT(COALESCE(' . $column . ", '') USING utf8mb4) = BINARY ?"
			: 'COALESCE(' . $column . ', 0) = ?';
	}

	function goat_be_value($raw, $kind)
	{
		return ($kind === 'text') ? (string) $raw : (int) $raw;
	}

	/* Local midnight of a real YYYY-MM-DD date, or null. */
	function goat_be_date($text)
	{
		if (!is_string($text) || !preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
		    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		return mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = 'booking.edit';

	$bookingID = (isset($body['booking_id']) && is_int($body['booking_id'])) ? $body['booking_id'] : 0;
	$sent      = (isset($body['changes']) && is_array($body['changes'])) ? $body['changes'] : array();

	if ($bookingID <= 0 || count($sent) < 1 || count(array_diff_key($sent, $fields)) > 0)
		goat_ops_refuse(400, 'body', 'booking_id and known changes required');

	$from    = array();
	$to      = array();
	$printed = false;

	foreach ($fields as $name => $f)
	{
		if (!array_key_exists($name, $sent))
			continue;

		$c = $sent[$name];

		if (!is_array($c) || !array_key_exists('from', $c) || !array_key_exists('to', $c))
			goat_ops_refuse(400, 'body', $name . ' needs from and to');

		$old = $c['from'];
		$new = $c['to'];

		if ($f[1] === 'text')
		{
			if (!is_string($old) || !is_string($new) || strpos($new, "\0") !== false)
				goat_ops_refuse(400, 'body', $name . ' must be text');
			if ($name === 'name' && trim($new) === '')
				goat_ops_refuse(422, 'name', 'A booking needs a name');
			if ($name !== 'notes' && preg_match('/[\r\n\t]/', $new))
				goat_ops_refuse(422, 'line', 'The ' . $name . ' must be a single line');
		}
		else
		{
			if (!is_int($old))
				goat_ops_refuse(400, 'body', $name . ' from must be a number');

			if ($f[1] === 'date')
			{
				$new = goat_be_date($new);

				if ($new === null)
					goat_ops_refuse(422, 'date', 'A real date is required');
			}
			else if ($name === 'onsite_id' && $new === 0)
				$new = GOAT_BE_OFFICE;
			else if (!is_int($new) || $new <= 0)
				goat_ops_refuse(400, 'body', $name . ' must be a record number');
		}

		$from[$name] = $old;
		$to[$name]   = $new;
		$printed     = $printed || $f[2];
	}

	$before = json_encode($from, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$after  = json_encode($to, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		/*
		/* The name is built exactly as in generate-invoice.php; change both or
		/* neither. MariaDB lets go of it when this request's connection closes.
		*/

		$db30 = substr(preg_replace('/[^a-z0-9_]/i', '', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 30);
		$q    = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_gen_inv_' . $db30 . '_' . $bookingID));

		$got = ((string) $q->fetchColumn() === '1');

		/* Asked after the wait, so a twin of this request has finished by now. */
		$seen = goat_ops_seen($pdo, $caller, $action, $bookingID, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'started')
			goat_ops_unknown('An earlier try at this change did not finish');
		if ($seen !== null)
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		if (!$got)
			goat_ops_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$q = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$booking = $q->fetch(PDO::FETCH_ASSOC);

		if ($booking === false)
			goat_ops_refuse(404, 'missing', 'Booking not found');
		if ((int) $booking['status'] !== 0)
			goat_ops_refuse(409, 'closed', 'This booking is closed');

		foreach ($from as $name => $old)
			if (goat_be_value($booking[$fields[$name][0]], $fields[$name][1]) !== $old)
				goat_ops_refuse(409, 'changed', 'The booking has changed since it was read');

		if ($printed)
		{
			$q = $pdo->prepare('SELECT ' . $invoicedSql);
			$q->execute(array($bookingID, $bookingID));

			if ((int) $q->fetchColumn() !== 0)
				goat_ops_refuse(409, 'invoiced', 'This booking has an invoice, so what it prints can\'t be changed here');
		}

		foreach ($to as $name => $new)
		{
			$kind = $fields[$name][1];

			if ($kind === 'date')
				continue;

			/* The office is always allowed, as in update-booking.php. */
			if ($name === 'onsite_id' && $new === GOAT_BE_OFFICE)
				continue;

			if ($kind !== 'text')
			{
				/* users.active is text. Contacts are user group 4. */
				$sql = array(
					'customer' => 'SELECT active FROM customers WHERE id = ?',
					'venue'    => 'SELECT active FROM venues WHERE id = ?',
					'contact'  => 'SELECT active FROM users WHERE id = ? AND usergroupID = 4'
				);
				$q = $pdo->prepare($sql[$kind]);
				$q->execute(array($new));

				if ((int) $q->fetchColumn() !== 1)
					goat_ops_refuse(422, 'record', 'That ' . $kind . ' is not in SmartStaff\'s active list');

				continue;
			}

			/* Would the column hold these words exactly? See ops-booking-notes.php. */

			$q = $pdo->prepare("SELECT CHARACTER_SET_NAME AS cs, CHARACTER_OCTET_LENGTH AS max_bytes
			                      FROM information_schema.COLUMNS
			                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = ?");
			$q->execute(array($fields[$name][0]));
			$col = $q->fetch(PDO::FETCH_ASSOC);

			if ($col === false || !preg_match('/^[a-z0-9]+\z/', (string) $col['cs']))
				goat_ops_refuse(500, 'column', 'The ' . $name . ' column could not be checked');

			$q = $pdo->prepare('SELECT BINARY CONVERT(CONVERT(? USING ' . $col['cs'] . ') USING utf8mb4) = BINARY ? AS same,
			                           LENGTH(CONVERT(? USING ' . $col['cs'] . ')) AS bytes');
			$q->execute(array($new, $new, $new));
			$fit = $q->fetch(PDO::FETCH_ASSOC);

			if ((int) $fit['same'] !== 1)
				goat_ops_refuse(422, 'characters', 'The ' . $name . ' has a character SmartStaff can\'t store');
			if ((int) $fit['bytes'] > (int) $col['max_bytes'])
				goat_ops_refuse(422, 'long', 'The ' . $name . ' is too long for SmartStaff');
		}

		goat_ops_log_start($pdo, $caller, $action, $bookingID, $before, $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-edit: before saving, ' . $e->getCode());

		/* Duplicate request number: its twin got in first and may have saved. */
		if ((string) $e->getCode() === '23000')
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		/* Every check again, inside the UPDATE, so nothing can slip in between. */

		$set   = array();
		$where = array('id = ?', 'status = 0');
		$args  = array_values($to);
		$args[] = $bookingID;

		foreach ($to as $name => $new)
		{
			$set[]   = $fields[$name][0] . ' = ?';
			$where[] = goat_be_same($fields[$name][0], $fields[$name][1]);
			$args[]  = $from[$name];
		}

		if ($printed)
		{
			$where[] = 'NOT ' . $invoicedSql;
			$args[]  = $bookingID;
			$args[]  = $bookingID;
		}

		$q = $pdo->prepare('UPDATE bookings SET ' . join(', ', $set) . ' WHERE ' . join(' AND ', $where));
		$q->execute($args);
		$changed = $q->rowCount();   /* 0 also when nothing was different */

		$q = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$now = $q->fetch(PDO::FETCH_ASSOC);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-edit: while saving, ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	$stored = ($now !== false);

	foreach ($to as $name => $new)
		$stored = $stored && goat_be_value($now[$fields[$name][0]], $fields[$name][1]) === $new;

	if (!$stored)
	{
		/* Saved, then different: somebody else saved straight after. Left 'started'. */
		if ($changed > 0)
			goat_ops_unknown('The booking was saved, then changed again');

		goat_ops_log_end($pdo, $caller, 'refused');
		goat_ops_refuse(409, 'changed', 'The booking has changed since it was read');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
