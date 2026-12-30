<?php

	/*
	/* Customers, for the web GOAT's Customers pages. CHANGES NOTHING. It uses the write
	/* key and the admin check in ops-write-lib.php because it holds contacts' phones and
	/* what customers were invoiced. GOAT 27 project doc: DESIGN-web-customers.
	/*
	/* "Year" is the 12 months up to yesterday, "before" the 12 months before that.
	/*
	/* POST {"kind": "list"} -> {"ok":true,"today":"2026-12-30","customers":[{"id":1,"name":"...",
	/*     "active":true,"last":"2026-11-02","next":"","year":4,"before":6,"contact":"..."}]}
	/*     Every customer. Dates are "" for none. year and before count events that started
	/*     then. contact: whoever their latest booking names.
	/*
	/* POST {"kind": "one", "customer_id": 1} -> {"ok":true,"today":"...","customer":{...},
	/*     "billing":{...} | null,"contacts":[{...}],"events":[{...}],"work":[["Load In",12]],
	/*     "hours":{"all":120.5,"sunday_holiday":20}}
	/*     customer and contacts exactly as stored: ops-customer-edit.php wants them back in
	/*     "from". events: newest first. calls: those going ahead; 0 means it isn't counted
	/*     as an event. hours: as booked (places x length), never as worked. invoiced: "no",
	/*     "part" or "yes". work and hours: calls in the last two years.
	/*
	/* POST {"kind": "money"} -> {"ok":true,"allowed":true,"customers":[[1,yearCents,beforeCents]]}
	/* POST {"kind": "money", "customer_id": 1} -> {"ok":true,"allowed":true,"year":1,"before":1,
	/*     "months":[["2026-11",cents]],"bookings":[[id,cents]],
	/*     "invoices":null | [{"id":1,"booking_id":2,"booking":"...","date":"...","cents":1,"sent":true}],
	/*     "more":false}
	/*     Whole cents, ex GST, by event date: customer-money-lib.php. WHO SEES IT is the
	/*     desktop's own Accounting list, asked here every time: "allowed" is false without
	/*     the dashboard area, and "invoices" is null without the invoicing area. An
	/*     invoice's date is when it was generated, and its amount is the whole invoice.
	/*
	/* A CALL ISN'T GOING AHEAD when it has been stood down, or its name says CANCEL: how
	/* it was done before August 2026, and get-performance.php's rule too.
	/*
	/* customer_map is read once, never once per customer: it has no index to rely on.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('accounting-access-lib.php');
	include_once('customer-money-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	define('GOAT_CR_INVOICES', 50);

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$kind   = isset($body['kind']) ? $body['kind'] : '';
	$id     = isset($body['customer_id']) ? $body['customer_id'] : 0;

	if (!in_array($kind, array('list', 'one', 'money'), true) || !is_int($id) || $id < 0 || ($kind === 'one' && $id === 0))
		goat_ops_refuse(400, 'body', 'kind required, and customer_id for one');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$today = strtotime('today');
	$year  = strtotime('-1 year', $today);
	$two   = strtotime('-2 years', $today);
	$iso   = function ($t) { return $t > 0 ? date('Y-m-d', $t) : ''; };
	$plain = function ($s) { return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8')); };
	$live  = "(c.cancelled_at IS NULL OR c.cancelled_at = 0) AND c.call_name NOT LIKE '%CANCEL%' AND c.start_date > 0";

	function goat_cr_send($out)
	{
		$json = json_encode(array('ok' => true) + $out);

		if ($json === false)
			goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

		die($json);
	}

	try
	{
		if ($kind === 'list')
		{
			$all = array();

			foreach ($pdo->query('SELECT id, customer_name, active FROM customers ORDER BY customer_name, id')->fetchAll(PDO::FETCH_ASSOC) as $r)
				$all[(int) $r['id']] = array('id' => (int) $r['id'], 'name' => $plain($r['customer_name']), 'active' => (int) $r['active'] === 1,
				                             'last' => 0, 'next' => 0, 'year' => 0, 'before' => 0, 'contact' => '', 'at' => 0);

			$q = $pdo->prepare('SELECT b.customerID, MIN(c.start_date) AS first, MAX(c.start_date) AS latest,
			                           MAX(IF(c.start_date < ?, c.start_date, 0)) AS last, MIN(IF(c.start_date >= ?, c.start_date, NULL)) AS next,
			                           u.firstname, u.lastname
			                      FROM bookings b JOIN calls c ON c.bookingID = b.id LEFT JOIN users u ON u.id = b.userID AND u.usergroupID = 4
			                     WHERE b.hidden = 0 AND b.customerID > 0 AND ' . $live . '
			                     GROUP BY b.id, b.customerID, u.firstname, u.lastname');
			$q->execute(array($today, $today));

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
				$c = (int) $r['customerID'];

				if (!isset($all[$c]))
					continue;   /* a booking whose customer was deleted */

				$first = (int) $r['first'];
				$next  = (int) $r['next'];

				$all[$c]['last']    = max($all[$c]['last'], (int) $r['last']);
				$all[$c]['next']    = ($next > 0 && ($all[$c]['next'] === 0 || $next < $all[$c]['next'])) ? $next : $all[$c]['next'];
				$all[$c]['year']   += ($first >= $year && $first < $today) ? 1 : 0;
				$all[$c]['before'] += ($first >= $two && $first < $year) ? 1 : 0;

				if ((int) $r['latest'] > $all[$c]['at'] && $r['firstname'] . $r['lastname'] !== '')
				{
					$all[$c]['at']      = (int) $r['latest'];
					$all[$c]['contact'] = $plain($r['firstname'] . ' ' . $r['lastname']);
				}
			}

			$out = array();

			foreach ($all as $c)
			{
				$c['last'] = $iso($c['last']);
				$c['next'] = $iso($c['next']);
				unset($c['at']);
				$out[] = $c;
			}

			goat_cr_send(array('today' => $iso($today), 'customers' => $out));
		}

		if ($kind === 'money')
		{
			/* A failed look-up is an error, never "not allowed". */
			try
			{
				$areas = goat_accounting_areas_for($caller['user']);
			}
			catch (Exception $e)
			{
				error_log('ops-customer-read: accounting areas, ' . $e->getCode());
				goat_ops_refuse(503, 'database', 'SmartStaff could not check who may see this');
			}

			if (!in_array('dashboard', $areas, true))
				goat_cr_send(array('allowed' => false));

			if ($id === 0)
			{
				$sums = array();

				foreach (goat_cm_rows($pdo, 0, $two, $today) as $r)
				{
					$c = (int) $r['customer'];

					if (!isset($sums[$c]))
						$sums[$c] = array(0, 0);

					$sums[$c][(int) $r['day'] >= $year ? 0 : 1] += (int) $r['units'];
				}

				$out = array();

				foreach ($sums as $c => $s)
					$out[] = array($c, goat_cm_cents($s[0]), goat_cm_cents($s[1]));

				goat_cr_send(array('allowed' => true, 'customers' => $out));
			}

			$y        = 0;
			$b        = 0;
			$months   = array();
			$bookings = array();

			/* Up to the end of today + 10 years: work can be invoiced before it happens. */
			foreach (goat_cm_rows($pdo, $id, 1, strtotime('+10 years', $today)) as $r)
			{
				$day   = (int) $r['day'];
				$units = (int) $r['units'];
				$m     = date('Y-m', $day);
				$k     = (int) $r['booking'];

				$y           += ($day >= $year && $day < $today) ? $units : 0;
				$b           += ($day >= $two && $day < $year) ? $units : 0;
				$months[$m]   = (isset($months[$m]) ? $months[$m] : 0) + $units;
				$bookings[$k] = (isset($bookings[$k]) ? $bookings[$k] : 0) + $units;
			}

			ksort($months);

			$pairs = function ($list)
			{
				$out = array();

				foreach ($list as $key => $units)
					$out[] = array($key, goat_cm_cents($units));

				return $out;
			};

			$invoices = null;
			$more     = false;

			if (in_array('invoicing', $areas, true))
			{
				/* Some invoices carry no booking number: their calls name them instead. */
				$q = $pdo->prepare('SELECT x.id, x.booking, b.name, inv.invoice_generated, inv.invoice_sent
				                      FROM (SELECT inv.id, inv.bookingID AS booking FROM invoices inv JOIN bookings b ON b.id = inv.bookingID
				                             WHERE b.customerID = ? AND b.hidden = 0
				                            UNION
				                            SELECT inv.id, MIN(c.bookingID) FROM calls c JOIN bookings b ON b.id = c.bookingID
				                              JOIN invoices inv ON inv.id = c.invoiceID AND (inv.bookingID IS NULL OR inv.bookingID = 0)
				                             WHERE b.customerID = ? AND b.hidden = 0 GROUP BY inv.id) x
				                      JOIN invoices inv ON inv.id = x.id JOIN bookings b ON b.id = x.booking
				                     ORDER BY inv.invoice_generated DESC, x.id DESC LIMIT ' . (GOAT_CR_INVOICES + 1));
				$q->execute(array($id, $id));
				$rows     = $q->fetchAll(PDO::FETCH_ASSOC);
				$more     = count($rows) > GOAT_CR_INVOICES;
				$rows     = array_slice($rows, 0, GOAT_CR_INVOICES);
				$invoices = array();
				$sums     = array();
				$ids      = array(0);

				foreach ($rows as $r)
					$ids[] = (int) $r['id'];

				foreach ($pdo->query('SELECT il.invoiceID, CAST(ROUND(SUM(' . goat_cm_amount('il') . ') * 10000) AS SIGNED) AS units
				                        FROM invoice_lines il WHERE il.invoiceID IN (' . implode(',', $ids) . ') GROUP BY il.invoiceID')->fetchAll(PDO::FETCH_ASSOC) as $r)
					$sums[(int) $r['invoiceID']] = (int) $r['units'];

				foreach ($rows as $r)
					$invoices[] = array('id' => (int) $r['id'], 'booking_id' => (int) $r['booking'], 'booking' => $plain($r['name']),
					                    'date' => $iso((int) $r['invoice_generated']), 'sent' => (int) $r['invoice_sent'] > 0,
					                    'cents' => goat_cm_cents(isset($sums[(int) $r['id']]) ? $sums[(int) $r['id']] : 0));
			}

			goat_cr_send(array('allowed' => true, 'year' => goat_cm_cents($y), 'before' => goat_cm_cents($b), 'months' => $pairs($months),
			                   'bookings' => $pairs($bookings), 'invoices' => $invoices, 'more' => $more));
		}

		/* ---- one customer ---- */

		$q = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
		$q->execute(array($id));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		if ($row === false)
			goat_ops_refuse(404, 'missing', 'Customer not found');

		$customer = array('id' => $id, 'active' => (int) $row['active'] === 1);

		foreach (array('customer_name', 'phone', 'email', 'address', 'suburb', 'state', 'postcode') as $f)
			$customer[$f] = (string) $row[$f];

		/* Invoices print this address when it has a street line, and the main one when not. */
		$billing = null;

		if (isset($row['address_billing']) && trim((string) $row['address_billing']) !== '')
			$billing = array('address' => (string) $row['address_billing'], 'suburb' => (string) $row['suburb_billing'],
			                 'state' => (string) $row['state_billing'], 'postcode' => (string) $row['postcode_billing']);

		$contacts = array();
		/* Also anybody named on their bookings: SmartStaff links only some contacts to their
		/* customer (30 Dec 2026: one with 765 events had none linked). */
		$q = $pdo->prepare('SELECT u.id, u.firstname, u.lastname, u.mobile, u.phone, u.email, u.notes, u.active 
		                      FROM (SELECT m.userID FROM customer_map m WHERE m.customerID = ?
		                            UNION SELECT b.userID FROM bookings b WHERE b.customerID = ? AND b.hidden = 0) x
		                      JOIN users u ON u.id = x.userID WHERE u.usergroupID = 4
		                     ORDER BY u.lastname, u.firstname, u.id');
		$q->execute(array($id, $id));

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
		{
			$one = array('id' => (int) $r['id'], 'active' => (string) $r['active'] === '1');

			foreach (array('firstname', 'lastname', 'mobile', 'phone', 'email', 'notes') as $f)
				$one[$f] = (string) $r[$f];

			$contacts[] = $one;
		}

		$events = array();
		$q = $pdo->prepare('SELECT b.id, b.name, b.reference, b.status, b.creation_date, b.userID, v.venue,
		                           EXISTS (SELECT 1 FROM invoices i WHERE i.bookingID = b.id) AS has_invoice
		                      FROM bookings b LEFT JOIN venues v ON v.id = b.venueID WHERE b.customerID = ? AND b.hidden = 0');
		$q->execute(array($id));

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
			$events[(int) $r['id']] = array(
				'id' => (int) $r['id'], 'name' => $plain($r['name']), 'reference' => $plain($r['reference']), 'closed' => (int) $r['status'] !== 0,
				'venue' => $plain($r['venue']), 'contact_id' => (int) $r['userID'], 'first' => 0, 'last' => 0, 'calls' => 0, 'off' => 0,
				'hours' => 0, 'billed' => 0, 'has_invoice' => (int) $r['has_invoice'] === 1, 'day' => (int) $r['creation_date']);

		$work  = array();
		$hours = array('all' => 0, 'sunday_holiday' => 0);
		$q = $pdo->prepare('SELECT c.bookingID, c.call_name, c.start_date, c.required, c.est_length, c.is_pubhol, c.invoiceID, (' . $live . ') AS live
		                      FROM calls c JOIN bookings b ON b.id = c.bookingID WHERE b.customerID = ? AND b.hidden = 0');
		$q->execute(array($id));

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c)
		{
			$e   = &$events[(int) $c['bookingID']];
			$day = (int) $c['start_date'];

			$e['billed'] += (int) $c['invoiceID'] > 0 ? 1 : 0;

			if ((int) $c['live'] !== 1)
			{
				$e['off']++;
				continue;
			}

			$h           = max(0, (int) $c['required']) * max(0, (float) $c['est_length']);
			$e['first']  = $e['first'] === 0 ? $day : min($e['first'], $day);
			$e['last']   = max($e['last'], $day);
			$e['hours'] += $h;
			$e['calls']++;

			if ($day >= $two && $day < $today)
			{
				$hours['all']            += $h;
				$hours['sunday_holiday'] += ((string) $c['is_pubhol'] === '1' || date('w', $day) === '0') ? $h : 0;

				$name = trim(preg_replace('/\s+/', ' ', strip_tags($plain($c['call_name']))));
				$key  = strtolower($name);

				if (preg_match('/[\p{L}\p{N}]/u', $key))   /* some calls are named "-" */
				{
					if (!isset($work[$key]))
						$work[$key] = array($name, 0);

					$work[$key][1]++;
				}
			}
		}

		unset($e);

		$out = array();

		foreach ($events as $e)
		{
			$e['invoiced'] = $e['billed'] === 0 ? ($e['has_invoice'] ? 'yes' : 'no') : ($e['billed'] < $e['calls'] ? 'part' : 'yes');
			$e['first']    = $iso($e['calls'] > 0 ? $e['first'] : $e['day']);
			$e['last']     = $iso($e['calls'] > 0 ? $e['last'] : $e['day']);
			$e['hours']    = round($e['hours'], 2);
			unset($e['billed'], $e['has_invoice'], $e['day']);
			$out[] = $e;
		}

		usort($out, function ($a, $b) { return strcmp($b['first'], $a['first']) ?: $b['id'] - $a['id']; });
		usort($work, function ($a, $b) { return ($b[1] - $a[1]) ?: strcmp($a[0], $b[0]); });

		goat_cr_send(array('today' => $iso($today), 'customer' => $customer, 'billing' => $billing, 'contacts' => $contacts, 'events' => $out,
		                   'work' => array_slice($work, 0, 8), 'hours' => array_map(function ($h) { return round($h, 2); }, $hours)));
	}
	catch (PDOException $e)
	{
		error_log('ops-customer-read: ' . $kind . ', ' . $e->getCode());
		goat_ops_refuse(503, 'database', 'SmartStaff could not read that');
	}

?>
