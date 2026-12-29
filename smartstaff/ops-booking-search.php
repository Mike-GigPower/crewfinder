<?php

	/*
	/* Finds a customer, contact or venue by name, for the web GOAT's booking form.
	/* CHANGES NOTHING. It uses the write key and the admin check in
	/* ops-write-lib.php because these lists are admin-only.
	/*
	/* POST {"kind": "customer" | "contact" | "venue", "q": "arena", "customer_id": 12}
	/*
	/*   q            every word must match part of the name; a contact also matches
	/*                on their customer's name. Two characters or more, unless
	/*                customer_id is given.
	/*   customer_id  contacts only, optional: that customer's contacts come first,
	/*                and with an empty q only they are listed.
	/*
	/* 200 {"ok":true,"results":[{"id":1,"name":"...","customer":"..."}],"more":false}
	/*     Active records only, 20 at most. `customer` is on contacts only, and
	/*     `induction` (true or false) on venues only. No phones, emails or addresses.
	/*
	/* POST {"kind": "invoiced", "booking_id": 12380} -> {"ok":true,"invoiced":false}
	/*     The test ops-booking-edit.php makes before changing what an invoice
	/*     prints; change both or neither.
	/*
	/* POST {"kind": "same", "venue_id": 5, "date": "2027-01-13"}
	/*     -> {"ok":true,"results":[{"id":1,"name":"..."}],"more":false}
	/*     Bookings already at that venue on that date, open or closed.
	/*
	/* POST {"kind": "used", "reference": "GP-1", "booking_ids": [12380]}
	/*     -> {"ok":true,"results":[{"id":1,"name":"...","closed":false}],"more":false}
	/*     Bookings with exactly that reference, or one of those numbers: has an estimate
	/*     already been made into a booking?
	/*
	/* POST {"kind": "request", "request": "<number>"} -> {"ok":true,"state":"done","booking_id":1}
	/*     How the caller's own earlier request to make a booking ended: done, refused,
	/*     started (not known), or "none" when it never got here.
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

	define('GOAT_BS_MAX', 20);

	$caller = goat_ops_write_caller();
	$body = goat_ops_body();

	$kind     = isset($body['kind']) ? $body['kind'] : '';

	if ($kind === 'invoiced')
	{
		$id  = (isset($body['booking_id']) && is_int($body['booking_id'])) ? $body['booking_id'] : 0;
		$pdo = goat_pdo();

		if ($id <= 0)
			goat_ops_refuse(400, 'body', 'booking_id required');
		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$st = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM invoices WHERE invoices.bookingID = ?)
			                         OR EXISTS (SELECT 1 FROM calls WHERE calls.bookingID = ? AND calls.invoiceID > 0)');
			$st->execute(array($id, $id));
			die(json_encode(array('ok' => true, 'invoiced' => (int) $st->fetchColumn() !== 0)));
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not check for an invoice');
		}
	}

	if ($kind === 'used')
	{
		$reference = (isset($body['reference']) && is_string($body['reference'])) ? trim($body['reference']) : '';
		$ids       = isset($body['booking_ids']) ? $body['booking_ids'] : null;
		$good      = is_array($ids) && count($ids) <= GOAT_BS_MAX;

		foreach ($good ? $ids : array() as $id)
			$good = $good && is_int($id) && $id > 0;

		if ($reference === '' || strlen($reference) > 255 || !$good)
			goat_ops_refuse(400, 'body', 'reference and booking_ids required');

		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$ids[] = 0;   /* IN () may not be empty */
			$st    = $pdo->prepare('SELECT id, name, status FROM bookings
			                         WHERE hidden = 0 AND (reference = ? OR id IN (' . join(',', array_fill(0, count($ids), '?')) . '))
			                         ORDER BY id DESC LIMIT ' . (GOAT_BS_MAX + 1));
			$st->execute(array_merge(array($reference), array_values($ids)));
			$rows  = $st->fetchAll(PDO::FETCH_ASSOC);
			$found = array();

			foreach (array_slice($rows, 0, GOAT_BS_MAX) as $r)
				$found[] = array('id' => (int) $r['id'], 'name' => trim(html_entity_decode((string) $r['name'], ENT_QUOTES, 'UTF-8')),
				                 'closed' => (int) $r['status'] !== 0);

			die(json_encode(array('ok' => true, 'results' => $found, 'more' => count($rows) > GOAT_BS_MAX)));
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	if ($kind === 'same' || $kind === 'request')
	{
		$venue = (isset($body['venue_id']) && is_int($body['venue_id'])) ? $body['venue_id'] : 0;
		$day   = goat_ops_date(isset($body['date']) ? $body['date'] : null);
		$asked = (isset($body['request']) && is_string($body['request'])) ? $body['request'] : '';
		$pdo   = goat_pdo();

		if ($kind === 'same' ? ($venue <= 0 || $day === null) : $asked === '')
			goat_ops_refuse(400, 'body', 'venue_id and date, or request, required');
		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			if ($kind === 'request')
			{
				$st = $pdo->prepare("SELECT state, subject_id FROM goat_web_changes
				                      WHERE request_id = ? AND user_id = ? AND action = 'booking.create'");
				$st->execute(array($asked, $caller['user']));
				$row = $st->fetch(PDO::FETCH_ASSOC);
				die(json_encode(array(
					'ok'         => true,
					'state'      => ($row === false) ? 'none' : $row['state'],
					'booking_id' => ($row === false) ? 0 : (int) $row['subject_id']
				)));
			}

			$st = $pdo->prepare('SELECT id, name FROM bookings
			                      WHERE venueID = ? AND hidden = 0 AND creation_date >= ? AND creation_date < ?
			                      ORDER BY id DESC LIMIT ' . (GOAT_BS_MAX + 1));
			$st->execute(array($venue, $day, strtotime('+1 day', $day)));
			$rows  = $st->fetchAll(PDO::FETCH_ASSOC);
			$found = array();

			foreach (array_slice($rows, 0, GOAT_BS_MAX) as $r)
				$found[] = array('id' => (int) $r['id'], 'name' => trim(html_entity_decode((string) $r['name'], ENT_QUOTES, 'UTF-8')));

			die(json_encode(array('ok' => true, 'results' => $found, 'more' => count($rows) > GOAT_BS_MAX)));
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	$q        = (isset($body['q']) && is_string($body['q'])) ? trim($body['q']) : null;
	$customer = isset($body['customer_id']) ? $body['customer_id'] : 0;

	if (!in_array($kind, array('customer', 'contact', 'venue'), true) || $q === null || strlen($q) > 200
	    || !is_int($customer) || $customer < 0 || ($customer > 0 && $kind !== 'contact'))
		goat_ops_refuse(400, 'body', 'kind and q required');

	if (preg_match('/^.{0,1}\z/us', $q) && !($q === '' && $customer > 0))
		die('{"ok":true,"results":[],"more":false}');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* LIKE pattern: %, _ and the escape sign itself are ordinary letters here. */
	function goat_bs_like($word)
	{
		return '%' . str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), $word) . '%';
	}

	$columns = array(
		'customer' => array('c.customer_name'),
		'venue'    => array('v.venue'),
		'contact'  => array('u.firstname', 'u.lastname', "COALESCE(c.customer_name, '')")
	);

	$where = array();
	$args  = array();

	foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $word)
	{
		$any = array();

		/* Some names are stored as HTML (O&#039;Brien), some aren't: try both. */
		$forms = array_unique(array($word, htmlspecialchars($word, ENT_QUOTES, 'UTF-8'),
		                            str_replace("'", '&#39;', $word)));

		foreach ($columns[$kind] as $column)
			foreach ($forms as $form)
			{
				$any[]  = 'CONVERT(' . $column . " USING utf8mb4) LIKE ? ESCAPE '!'";
				$args[] = goat_bs_like($form);
			}

		$where[] = '(' . join(' OR ', $any) . ')';
	}

	if ($kind === 'customer')
		$sql = 'SELECT c.id, c.customer_name AS name FROM customers c
		         WHERE c.active = 1 AND ' . join(' AND ', $where) . ' ORDER BY c.customer_name, c.id';
	else if ($kind === 'venue')
		$sql = 'SELECT v.id, v.venue AS name, v.has_induction FROM venues v
		         WHERE v.active = 1 AND ' . join(' AND ', $where) . ' ORDER BY v.venue, v.id';
	else
	{
		/*
		/* One row per contact, with their default customer, or any other: contacts
		/* added on SmartStaff's own page have no default. users.active is text.
		/* customer_map is read ONCE, in the joins: it has no index to rely on, and
		/* a subquery per contact took over 12 seconds on the test site.
		*/

		$own = 'u.id IN (SELECT o.userID FROM customer_map o WHERE o.customerID = ' . $customer . ')';

		if ($q === '')
			$where[] = $own;

		$sql = "SELECT u.id, u.firstname, u.lastname, c.customer_name AS customer
		          FROM users u
		          LEFT JOIN (SELECT userID, COALESCE(MIN(IF(`default` = 1, customerID, NULL)), MIN(customerID)) AS customerID
		                       FROM customer_map GROUP BY userID) d ON d.userID = u.id
		          LEFT JOIN customers c ON c.id = d.customerID
		         WHERE u.usergroupID = 4 AND u.active = '1' AND " . join(' AND ', $where) . '
		         ORDER BY ' . ($customer > 0 ? $own . ' DESC, ' : '') . 'u.lastname, u.firstname, u.id';
	}

	try
	{
		$st = $pdo->prepare($sql . ' LIMIT ' . (GOAT_BS_MAX + 1));
		$st->execute($args);
		$rows = $st->fetchAll(PDO::FETCH_ASSOC);
	}
	catch (PDOException $e)
	{
		error_log('ops-booking-search: ' . $e->getCode());
		goat_ops_refuse(503, 'database', 'SmartStaff could not search');
	}

	$plain   = function ($s) { return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8')); };
	$results = array();

	foreach (array_slice($rows, 0, GOAT_BS_MAX) as $r)
	{
		$one = array('id' => (int) $r['id']);

		if ($kind === 'contact')
		{
			$one['name']     = trim($plain($r['firstname']) . ' ' . $plain($r['lastname']));
			$one['customer'] = $plain($r['customer']);
		}
		else
			$one['name'] = $plain($r['name']);

		if ($kind === 'venue')
			$one['induction'] = ((int) $r['has_induction'] === 1);

		$results[] = $one;
	}

	$out = json_encode(array('ok' => true, 'results' => $results, 'more' => count($rows) > GOAT_BS_MAX));

	if ($out === false)
		goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

	echo $out;

?>
