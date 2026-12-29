<?php

	/*
	/* Makes a booking and its calls for the web GOAT's server. Read ops-write-lib.php
	/* first. GOAT 27 project doc: DESIGN-web-create-booking.
	/*
	/* POST {"booking": {"name": "...", "date": "2027-01-13", "customer_id": 1,
	/*                   "contact_id": 20, "onsite_id": 0, "venue_id": 5,
	/*                   "reference": "", "notes": ""},
	/*       "calls": [{"name": "Load in", "date": "2027-01-13", "time": "08:00",
	/*                  "hours": 4, "crew": 6, "notes": "",
	/*                  "pubhol": false, "pubhol_tomorrow": false}]}
	/*
	/*   Every field is required, and no other is taken. onsite_id 0 is the Gig Power
	/*   office. No calls is allowed. customer, contact and venue must be active.
	/*
	/* 200 {"ok":true,"saved":true,"booking_id":1,"call_ids":[2]}   call_ids in the order sent
	/* Refused, nothing made: {"saved":false,"code":...,"error":...}
	/*   422 name | date | time | number | line | record | characters | long
	/*   500 failed: it went wrong part way and was taken out again
	/* 500 without "saved": part of it may be there.
	/*
	/* THE SAME REQUEST NUMBER makes ONE booking: sent again, it answers with the
	/* same booking_id. The log row gets that number before any call is added.
	/*
	/* NEVER HALF A BOOKING. These tables can't undo, so the booking is made hidden,
	/* its calls are added and read back, and only then is it shown. If anything
	/* fails, its rows are deleted: nobody else can have used them yet.
	/*
	/* The rate card and call types are not SmartStaff's: the web GOAT saves them
	/* afterwards. The columns are create-booking.php's, with 0 for the ones it
	/* leaves to the database. No crew, no calendar, no accounting.
	/*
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

	define('GOAT_BC_OFFICE', 8051);   /* as GP_OFFICE_CONTACT_ID in create-booking.php */
	define('GOAT_BC_MAX_CALLS', 100);

	/* $row must be an object with exactly these keys, each of the right type. */
	function goat_bc_shape($row, $types, $label)
	{
		if (!is_array($row) || count($row) !== count($types))
			goat_ops_refuse(400, 'body', $label . ' does not have the right fields');

		foreach ($types as $key => $type)
		{
			$ok = array_key_exists($key, $row);

			if ($ok && $type === 'text')
				$ok = is_string($row[$key]) && strpos($row[$key], "\0") === false;
			else if ($ok && $type === 'whole')
				$ok = is_int($row[$key]);
			else if ($ok && $type === 'number')
				$ok = is_int($row[$key]) || is_float($row[$key]);
			else if ($ok)
				$ok = is_bool($row[$key]);

			if (!$ok)
				goat_ops_refuse(400, 'body', $label . ' has a wrong or missing ' . $key);
		}
	}

	function goat_bc_line($words, $label)
	{
		if (preg_match('/[\r\n\t]/', $words))
			goat_ops_refuse(422, 'line', $label . ' must be a single line');
	}

	/* The booking's calls as stored, in the order they were added. */
	function goat_bc_calls($pdo, $bookingID)
	{
		$q = $pdo->prepare('SELECT * FROM calls WHERE bookingID = ? ORDER BY id');
		$q->execute(array($bookingID));

		return $q->fetchAll(PDO::FETCH_ASSOC);
	}

	/* Does this stored row hold what was asked for? */
	function goat_bc_holds($row, $want)
	{
		foreach ($want as $column => $value)
		{
			if (is_string($value) ? ((string) $row[$column] !== $value) : ((float) $row[$column] !== (float) $value))
				return false;
		}

		return true;
	}

	function goat_bc_insert($pdo, $table, $values)
	{
		$q = $pdo->prepare('INSERT INTO ' . $table . ' (' . join(', ', array_keys($values)) . ')
		                    VALUES (' . join(', ', array_fill(0, count($values), '?')) . ')');
		$q->execute(array_values($values));

		return (int) $pdo->lastInsertId();
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = 'booking.create';

	if (count($body) !== 2 || !isset($body['booking']) || !isset($body['calls']) || !is_array($body['calls'])
	    || array_values($body['calls']) !== $body['calls'])
		goat_ops_refuse(400, 'body', 'booking and calls required');
	if (count($body['calls']) > GOAT_BC_MAX_CALLS)
		goat_ops_refuse(422, 'number', 'A booking can be made with ' . GOAT_BC_MAX_CALLS . ' calls at most');

	$b = $body['booking'];

	goat_bc_shape($b, array(
		'name' => 'text', 'date' => 'text', 'customer_id' => 'whole', 'contact_id' => 'whole',
		'onsite_id' => 'whole', 'venue_id' => 'whole', 'reference' => 'text', 'notes' => 'text'
	), 'The booking');

	if (trim($b['name']) === '')
		goat_ops_refuse(422, 'name', 'A booking needs a name');

	goat_bc_line($b['name'], 'The name');
	goat_bc_line($b['reference'], 'The reference');

	$day = goat_ops_date($b['date']);

	if ($day === null)
		goat_ops_refuse(422, 'date', 'The booking needs a real date');

	$booking = array(
		'name'                   => $b['name'],
		'creation_date'          => $day,
		'status'                 => 0,
		'customerID'             => $b['customer_id'],
		'userID'                 => $b['contact_id'],
		'onsiteUserID'           => ($b['onsite_id'] === 0) ? GOAT_BC_OFFICE : $b['onsite_id'],
		'venueID'                => $b['venue_id'],
		'notes'                  => $b['notes'],
		'reference'              => $b['reference'],
		'invoice_sent_date'      => 0,
		'invoice_generated_date' => 0,
		'invoice_paid_date'      => 0,
		'hidden'                 => 1
	);

	$calls = array();

	foreach ($body['calls'] as $i => $c)
	{
		$label = 'Call ' . ($i + 1);

		goat_bc_shape($c, array(
			'name' => 'text', 'date' => 'text', 'time' => 'text', 'hours' => 'number', 'crew' => 'whole',
			'notes' => 'text', 'pubhol' => 'yes/no', 'pubhol_tomorrow' => 'yes/no'
		), $label);

		if (trim($c['name']) === '')
			goat_ops_refuse(422, 'name', $label . ' needs a name');

		goat_bc_line($c['name'], $label . '\'s name');

		$day = goat_ops_date($c['date']);

		if ($day === null)
			goat_ops_refuse(422, 'date', $label . ' needs a real date');
		if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]\z/', $c['time']))
			goat_ops_refuse(422, 'time', $label . ' needs a 24-hour start time');
		if ($c['hours'] < 0 || $c['hours'] > 99 || $c['crew'] < 0 || $c['crew'] > 999)
			goat_ops_refuse(422, 'number', $label . '\'s hours or crew number is out of range');

		$calls[] = array(
			'call_name'            => $c['name'],
			'start_date'           => $day,
			'start_time'           => $c['time'] . ':00',
			'est_length'           => round($c['hours'], 2),
			'notes'                => $c['notes'],
			'required'             => $c['crew'],
			'booked'               => 0,
			'ordered'              => 0,
			'call_locked'          => 0,
			'times_filled'         => '0',
			'users_can_edit_times' => '0',
			'is_pubhol'            => $c['pubhol'] ? '1' : '0',
			'is_pubhol_tomorrow'   => $c['pubhol_tomorrow'] ? '1' : '0'
		);
	}

	$after = json_encode(array('booking' => $b, 'calls' => $body['calls']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$pdo   = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $action, null, $after);

		if ($seen !== null && $seen['state'] === 'done')
		{
			/* call_ids only when they are still, in order, the calls that were made. */
			$ids = array();

			foreach (goat_bc_calls($pdo, (int) $seen['subject_id']) as $i => $row)
				if (isset($calls[$i]) && (string) $row['call_name'] === $calls[$i]['call_name'])
					$ids[] = (int) $row['id'];

			$out = array('ok' => true, 'saved' => true, 'repeat' => true, 'booking_id' => (int) $seen['subject_id']);

			if (count($ids) === count($calls))
				$out['call_ids'] = $ids;

			die(json_encode($out));
		}
		if ($seen !== null && $seen['state'] === 'started')
			goat_ops_unknown('An earlier try at this booking did not finish');
		if ($seen !== null)
			goat_ops_refuse(409, 'failed', 'This booking was already refused');

		/* users.active is text. Contacts are user group 4. The office is always allowed. */
		$records = array(
			array('customer', $booking['customerID'], 'SELECT active FROM customers WHERE id = ?'),
			array('venue', $booking['venueID'], 'SELECT active FROM venues WHERE id = ?'),
			array('contact', $booking['userID'], 'SELECT active FROM users WHERE id = ? AND usergroupID = 4')
		);

		if ($booking['onsiteUserID'] !== GOAT_BC_OFFICE)
			$records[] = array('on-site contact', $booking['onsiteUserID'], $records[2][2]);

		foreach ($records as $r)
		{
			$q = $pdo->prepare($r[2]);
			$q->execute(array($r[1]));

			if ((int) $q->fetchColumn() !== 1)
				goat_ops_refuse(422, 'record', 'That ' . $r[0] . ' is not in SmartStaff\'s active list');
		}

		foreach (array('name', 'reference', 'notes') as $column)
			goat_ops_fits($pdo, 'bookings', $column, $booking[$column], 'The booking\'s ' . $column);

		foreach ($calls as $i => $c)
		{
			goat_ops_fits($pdo, 'calls', 'call_name', $c['call_name'], 'Call ' . ($i + 1) . '\'s name');
			goat_ops_fits($pdo, 'calls', 'notes', $c['notes'], 'Call ' . ($i + 1) . '\'s notes');
		}

		goat_ops_log_start($pdo, $caller, $action, 0, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-create: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000')
			goat_ops_unknown('The same booking is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this booking');
	}

	$bookingID = 0;
	$callIDs   = array();
	$shown     = false;

	try
	{
		$bookingID = goat_bc_insert($pdo, 'bookings', $booking);

		if ($bookingID <= 0)
			throw new PDOException('no booking number');

		$q = $pdo->prepare('UPDATE goat_web_changes SET subject_id = ? WHERE request_id = ?');
		$q->execute(array($bookingID, $caller['request']));

		foreach ($calls as $c)
			$callIDs[] = goat_bc_insert($pdo, 'calls', array('bookingID' => $bookingID) + $c);

		$rows = goat_bc_calls($pdo, $bookingID);
		$good = (count($rows) === count($calls));

		foreach ($calls as $i => $c)
			$good = $good && (int) $rows[$i]['id'] === $callIDs[$i] && goat_bc_holds($rows[$i], $c);

		$q = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		if (!$good || $row === false || !goat_bc_holds($row, $booking))
			throw new PDOException('stored differently');

		$shown = true;   /* from here the booking may be in use, so it is never deleted */

		$q = $pdo->prepare('UPDATE bookings SET hidden = 0 WHERE id = ?');
		$q->execute(array($bookingID));
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-create: booking ' . $bookingID . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));

		if ($shown)
			goat_ops_unknown('SmartStaff stopped while showing the booking');

		/* Take it out again, and say so only when it has certainly gone. */
		try
		{
			$left = 0;

			if ($bookingID > 0)
			{
				foreach (array('DELETE FROM calls WHERE bookingID = ?', 'DELETE FROM bookings WHERE id = ? AND hidden = 1') as $sql)
				{
					$q = $pdo->prepare($sql);
					$q->execute(array($bookingID));
				}

				$q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM calls WHERE bookingID = ?) + (SELECT COUNT(*) FROM bookings WHERE id = ?)');
				$q->execute(array($bookingID, $bookingID));
				$left = (int) $q->fetchColumn();
			}
		}
		catch (PDOException $e2)
		{
			$left = 1;
		}

		if ($left > 0)
			goat_ops_unknown('SmartStaff stopped part way, and part of the booking may be there');

		goat_ops_log_end($pdo, $caller, 'refused');
		goat_ops_refuse(500, 'failed', 'SmartStaff could not make the booking, so it was taken out again');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode(array('ok' => true, 'saved' => true, 'booking_id' => $bookingID, 'call_ids' => $callIDs));

?>
