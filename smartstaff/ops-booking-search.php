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
	/* POST {"kind": "call", "call_id": 40446} -> {"ok":true,"booking_id":1,"call":{...},
	/*     "blocked":"","started":false,"people":{"confirmed":4,"backup":1,"offered":0},
	/*     "list_sent":true,"linked":0}
	/*     One call as ops-call-save.php wants it back in "from", why it can't be changed
	/*     ("" when it can: the codes are that file's), and who a new time would touch.
	/*
	/* POST {"kind": "clash", "call_id": 40446, "date": "2027-01-13", "time": "08:00", "hours": 4}
	/*     -> {"ok":true,"results":[{"user_id":5,"name":"...","as":"confirmed","with":"Gig - Load in",
	/*         "start":"2027-01-13 09:00","end":"2027-01-13 13:00"}],"more":false}
	/*     People on the call whose other CONFIRMED live calls, or unavailable time ("with" is
	/*     then ""), would overlap the time asked about. Finishing as the other starts is fine.
	/*
	/* POST {"kind": "stand", "call_id": 40446} -> {"ok":true,"booking_id":1,
	/*     "blocked":"","started":false,"people":{"confirmed":4,"backup":1,"offered":0},
	/*     "feeds":[{"id":2,"name":"...","confirmed":4}],"fill":{"on":"08:00","off":"12:00"},
	/*     "down":null | {"at":1799758800,"by":"...","reason":"...","pay":true,"charge":false,
	/*         "answers_at":0,"answers_by":"","old":false,"times":"filled","back":{...as people}}}
	/*     What ops-call-stand-down.php needs, and what it would do. "blocked" is closed,
	/*     locked, invoiced, paid or "". "fill" is null when the call has no usable start.
	/*     "times": the paid people's times are "none", "filled" (exactly what "fill" says)
	/*     or "other". "back" counts who bringing it back would tell. "answers_by" is empty
	/*     until the answers are changed from the web.
	/*
	/* POST {"kind": "dietary", "booking_id": 12380, "call_ids": [40446]}
	/*     -> {"ok":true,"labels":["Vegetarian",...],"people":[{"user_id":5,"needs":["Vegan"],
	/*         "note":""}],"waiting":[6]}
	/*     For the client's crew list. ONLY what somebody declared AND agreed to share.
	/*     "waiting": declared, not agreed: who, never what. For a count; the web keeps
	/*     the numbers on its server. "labels" is every need, in the order lists use.
	/*
	/* POST {"kind": "crew", "user_id": 5925} -> {"ok":true,"ein":"5925",
	/*     "person":{"firstname":"...",...,"dob":315493200,"rating":5,"active":true},
	/*     "groups":[{"id":4,"name":"Audio","in":true}]}
	/*     One crew member as ops-crew-edit.php wants them back in "from". HOLDS PRIVATE
	/*     DETAILS (date of birth, address, emergency contact): only for that edit page.
	/*
	/* POST {"kind": "crew-check", "user_id": 5925, "mobile": "0400 000 000", "email": "a@b.c", "calls": true}
	/*     -> {"ok":true,"shared":[{"user_id":5,"name":"...","crew":true,"by":"mobile"}],
	/*         "calls":[{"call_id":1,"booking_id":2,"name":"Gig - Load in","date":"2027-01-13",
	/*                   "time":"09:00","as":"confirmed"}],"more":false}
	/*     What a change would touch. "shared": other active people with that mobile or email;
	/*     Crew Hub's password reset goes to whichever lookup-user.php finds first. "calls":
	/*     live calls from today on, only when asked for. Leave out what isn't being changed.
	/*
	/* POST {"kind": "grade", "user_id": 5925, "to": 26, "wef": "2026-12-29"}
	/*     -> {"ok":true,"grade":10,"grade_name":"T1 / T2","active":true,"ein":5925,"behind":0,"to":26,"wef":"2026-12-29",
	/*         "earliest":"2026-12-29","today":"2026-12-30","ladder":[{"id":10,"name":"T1 / T2"},...],
	/*         "rows":[{"call_id":1,"booking_id":2,"booking":"...","call":"...","date":"2027-01-13",
	/*                  "time":"22:30","as":"confirmed","from":"T1 / T2","to":"T1B / T2B","up":true}],
	/*         "locked":[...the same],"before":[...the same]}
	/*     What ops-crew-grade.php would do, by the same grade-ladder-lib.php. Leave out "to"
	/*     for the next step up (their own grade at the top), and "wef" for today. "behind"
	/*     counts unlocked calls from today that are still below their own grade. No rates.
	/*
	/* GOAT_OPS_PLACEHOLDER is left out of every count and list of people.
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

	if ($kind === 'call' || $kind === 'clash')
	{
		$id    = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
		$day   = goat_ops_date(isset($body['date']) ? $body['date'] : null);
		$time  = (isset($body['time']) && is_string($body['time'])) ? $body['time'] : '';
		$hours = isset($body['hours']) ? $body['hours'] : null;

		if ($id <= 0 || ($kind === 'clash' && ($day === null || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]\z/', $time)
		                                       || (!is_int($hours) && !is_float($hours)) || $hours < 0 || $hours > 99)))
			goat_ops_refuse(400, 'body', 'call_id required, and date, time and hours for a clash');

		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$st = $pdo->prepare('SELECT c.*, b.status AS booking_status FROM calls c JOIN bookings b ON b.id = c.bookingID WHERE c.id = ?');
			$st->execute(array($id));
			$c = $st->fetch(PDO::FETCH_ASSOC);

			if ($c === false)
				goat_ops_refuse(404, 'missing', 'Call not found');

			$as = array(0 => 'offered', 1 => 'offered', 5 => 'confirmed', 7 => 'backup');

			if ($kind === 'call')
			{
				$people = array('confirmed' => 0, 'backup' => 0, 'offered' => 0);
				$st     = $pdo->prepare('SELECT status, COUNT(DISTINCT userID) AS n FROM call_crew_map
				                          WHERE callID = ? AND userID > 0 AND userID <> ' . GOAT_OPS_PLACEHOLDER . '
				                            AND status IN (0, 1, 5, 7) GROUP BY status');
				$st->execute(array($id));

				foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
					$people[$as[(int) $r['status']]] += (int) $r['n'];

				$st = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM call_crewlist_sent WHERE callID = ? AND undone_at IS NULL) AS sent,
				                            (SELECT COUNT(*) FROM (SELECT target_call AS other FROM call_feeds WHERE source_call = ?
				                                                   UNION SELECT source_call FROM call_feeds WHERE target_call = ?
				                                                   UNION SELECT id FROM calls WHERE link_group = ? AND bookingID = ? AND id <> ?) x) AS linked');
				$st->execute(array($id, $id, $id, $c['link_group'], (int) $c['bookingID'], $id));
				$more = $st->fetch(PDO::FETCH_ASSOC);

				/* The order is ops-call-save.php's. */
				$blocked = '';

				if ((int) $c['booking_status'] !== 0)
					$blocked = 'closed';
				else if ($c['cancelled_at'] !== null)
					$blocked = 'cancelled';
				else if ((int) $c['call_locked'] !== 0)
					$blocked = 'locked';
				else if ((int) $c['invoice_generated'] !== 0 || (int) $c['invoiceID'] > 0)
					$blocked = 'invoiced';
				else if ((int) $c['payslips_generated'] !== 0)
					$blocked = 'paid';

				$out = json_encode(array(
					'ok'         => true,
					'booking_id' => (int) $c['bookingID'],
					'call'       => array(
						'name'            => (string) $c['call_name'],
						'date'            => (int) $c['start_date'],
						'time'            => (string) $c['start_time'],
						'hours'           => (float) $c['est_length'],
						'crew'            => (int) $c['required'],
						'notes'           => (string) $c['notes'],
						'pubhol'          => (string) $c['is_pubhol'] === '1',
						'pubhol_tomorrow' => (string) $c['is_pubhol_tomorrow'] === '1'
					),
					'blocked'    => $blocked,
					'started'    => strtotime(date('Y-m-d', (int) $c['start_date']) . ' ' . $c['start_time']) <= time(),
					'people'     => $people,
					'list_sent'  => (int) $more['sent'] === 1,
					'linked'     => (int) $more['linked']
				));

				if ($out === false)
					goat_ops_refuse(500, 'names', 'The call could not be read');

				die($out);
			}

			/*
			/* Clock times are compared as if they were UTC, so a night when the clocks
			/* change is out by the same hour on both sides. */

			$wall  = function ($day, $time) { return strtotime(date('Y-m-d', (int) $day) . ' ' . $time . ' UTC'); };
			$start = $wall($day, $time . ':00');
			$end   = $start + (int) round($hours * 3600);
			$busy  = array();

			$on = 'FROM call_crew_map m JOIN users u ON u.id = m.userID';
			$st = $pdo->prepare('SELECT DISTINCT m.userID, m.status, u.firstname, u.lastname, b.name AS booking, c.call_name,
			                            c.start_date, c.start_time, c.est_length ' . $on . '
			                       JOIN call_crew_map o ON o.userID = m.userID AND o.status = 5 AND o.callID <> m.callID
			                       JOIN calls c ON c.id = o.callID AND c.cancelled_at IS NULL
			                       JOIN bookings b ON b.id = c.bookingID
			                      WHERE m.callID = ? AND m.userID <> ' . GOAT_OPS_PLACEHOLDER . ' AND m.status IN (0, 1, 5, 7) AND c.start_date BETWEEN ? AND ?');
			$st->execute(array($id, $day - 6 * 86400, $day + 6 * 86400));

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
				$s      = $wall($r['start_date'], $r['start_time']);
				$busy[] = array($r, $s, $s + (int) round($r['est_length'] * 3600), $r['booking'] . ' - ' . $r['call_name']);
			}

			$st = $pdo->prepare('SELECT DISTINCT m.userID, m.status, u.firstname, u.lastname, k.start, k.end ' . $on . '
			                       JOIN calendars k ON k.user = m.userID AND k.type = 1
			                      WHERE m.callID = ? AND m.userID <> ' . GOAT_OPS_PLACEHOLDER . ' AND m.status IN (0, 1, 5, 7) AND k.start < ? AND k.end > ?');
			$st->execute(array($id, gmdate('Y-m-d H:i:s', $end), gmdate('Y-m-d H:i:s', $start)));

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
				$busy[] = array($r, strtotime($r['start'] . ' UTC'), strtotime($r['end'] . ' UTC'), '');

			$found = array();

			foreach ($busy as $x)
				if ($x[1] < $end && $x[2] > $start)
					$found[] = array(
						'user_id' => (int) $x[0]['userID'],
						'name'    => trim(html_entity_decode($x[0]['firstname'] . ' ' . $x[0]['lastname'], ENT_QUOTES, 'UTF-8')),
						'as'      => $as[(int) $x[0]['status']],
						'with'    => trim(html_entity_decode($x[3], ENT_QUOTES, 'UTF-8')),
						'start'   => gmdate('Y-m-d H:i', $x[1]),
						'end'     => gmdate('Y-m-d H:i', $x[2])
					);

			usort($found, function ($a, $b) { return strcmp($a['name'] . $a['start'], $b['name'] . $b['start']); });
			$out = json_encode(array('ok' => true, 'results' => array_slice($found, 0, 200), 'more' => count($found) > 200));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	if ($kind === 'stand')
	{
		$id  = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
		$pdo = goat_pdo();

		if ($id <= 0)
			goat_ops_refuse(400, 'body', 'call_id required');
		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		$plain = function ($s) { return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8')); };

		try
		{
			$st = $pdo->prepare('SELECT c.*, b.status AS booking_status, u.firstname, u.lastname FROM calls c
			                       JOIN bookings b ON b.id = c.bookingID LEFT JOIN users u ON u.id = c.cancelled_by WHERE c.id = ?');
			$st->execute(array($id));
			$c = $st->fetch(PDO::FETCH_ASSOC);

			if ($c === false)
				goat_ops_refuse(404, 'missing', 'Call not found');

			/* The order is ops-call-stand-down.php's. */
			$blocked = '';

			if ((int) $c['booking_status'] !== 0)
				$blocked = 'closed';
			else if ((int) $c['call_locked'] !== 0)
				$blocked = 'locked';
			else if ((int) $c['invoice_generated'] !== 0 || (int) $c['invoiceID'] > 0)
				$blocked = 'invoiced';
			else if ((int) $c['payslips_generated'] !== 0)
				$blocked = 'paid';

			$win  = goat_cancel_prefill_window((object) $c);
			$as   = array(0 => 'offered', 1 => 'offered', 5 => 'confirmed', 7 => 'backup');
			$none = array('confirmed' => array(), 'backup' => array(), 'offered' => array());
			$now  = $none;
			$back = $none;   /* by what they were */
			$times = 'none';

			$st = $pdo->prepare('SELECT userID, status, prev_status, `on`, `off`, `break`, break_night, ' . goat_ccm_cancel_paid_sql('') . ' AS paid
			                       FROM call_crew_map WHERE callID = ? AND userID > 0 AND userID <> ' . GOAT_OPS_PLACEHOLDER);
			$st->execute(array($id));

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
				$is  = (int) $r['status'];
				$was = ($r['prev_status'] === null || (int) $r['prev_status'] === 9) ? 0 : (int) $r['prev_status'];

				if (isset($as[$is]))
					$now[$as[$is]][(int) $r['userID']] = true;
				if ($is === 9 && isset($as[$was]))
					$back[$as[$was]][(int) $r['userID']] = true;

				if ((int) $r['paid'] === 1 && !goat_ccm_times_blank($r['on'], $r['off']) && $times !== 'other')
					$times = ($win !== null && $r['on'] === $win['on'] && $r['off'] === $win['off']
					          && $r['break'] === '00:00:00' && $r['break_night'] === '00:00:00') ? 'filled' : 'other';
			}

			$st = $pdo->prepare('SELECT DISTINCT c.id, c.call_name,
			                            (SELECT COUNT(DISTINCT m.userID) FROM call_crew_map m
			                              WHERE m.callID = c.id AND m.status = 5 AND m.userID <> ' . GOAT_OPS_PLACEHOLDER . ') AS confirmed
			                       FROM call_feeds f JOIN calls c ON c.id = f.target_call
			                      WHERE f.source_call = ? AND (c.cancelled_at IS NULL OR c.cancelled_at = 0) ORDER BY c.id');
			$st->execute(array($id));
			$feeds = array();

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
				$feeds[] = array('id' => (int) $r['id'], 'name' => $plain($r['call_name']), 'confirmed' => (int) $r['confirmed']);

			$down = null;

			if ((int) $c['cancelled_at'] > 0)
			{
				$st = $pdo->prepare("SELECT w.created_at, u.firstname, u.lastname FROM goat_web_changes w LEFT JOIN users u ON u.id = w.user_id
				                      WHERE w.action = 'call.answers' AND w.subject_id = ? AND w.state = 'done' AND w.created_at >= ?
				                      ORDER BY w.id DESC LIMIT 1");
				$st->execute(array($id, date('Y-m-d H:i:s', (int) $c['cancelled_at'])));
				$last = $st->fetch(PDO::FETCH_ASSOC);
				$down = array(
					'at'         => (int) $c['cancelled_at'],
					'by'         => $plain($c['firstname'] . ' ' . $c['lastname']),
					'reason'     => $plain($c['cancel_reason']),
					'pay'        => (int) $c['cancel_pay'] === 1,
					'charge'     => (int) $c['cancel_charge'] === 1,
					'answers_at' => ($last === false) ? 0 : (int) strtotime($last['created_at']),
					'answers_by' => ($last === false) ? '' : $plain($last['firstname'] . ' ' . $last['lastname']),
					'old'        => $c['cancel_times_confirmed_at'] !== null && (int) $c['cancel_times_confirmed_at'] === (int) $c['cancelled_at'],
					'times'      => $times,
					'back'       => array_map('count', $back)
				);
			}

			$out = json_encode(array(
				'ok'         => true,
				'booking_id' => (int) $c['bookingID'],
				'blocked'    => $blocked,
				'started'    => strtotime(date('Y-m-d', (int) $c['start_date']) . ' ' . $c['start_time']) <= time(),
				'people'     => array_map('count', $now),
				'feeds'      => $feeds,
				'fill'       => ($win === null) ? null : array('on' => substr($win['on'], 0, 5), 'off' => substr($win['off'], 0, 5)),
				'down'       => $down
			));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'The call could not be read');

			die($out);
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	if ($kind === 'dietary')
	{
		$id   = (isset($body['booking_id']) && is_int($body['booking_id'])) ? $body['booking_id'] : 0;
		$ids  = isset($body['call_ids']) ? $body['call_ids'] : null;
		$good = $id > 0 && is_array($ids) && count($ids) > 0 && count($ids) <= 200;

		foreach ($good ? $ids : array() as $c)
			$good = $good && is_int($c) && $c > 0;

		if (!$good)
			goat_ops_refuse(400, 'body', 'booking_id and call_ids required');

		include_once('dietary-lib.php');
		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$st = $pdo->prepare("SELECT d.user_id, d.options, d.note, d.consent_at FROM crew_dietary d
			                      WHERE d.state = 'declared' AND d.user_id <> " . GOAT_OPS_PLACEHOLDER . '
			                        AND d.user_id IN (SELECT m.userID FROM call_crew_map m JOIN calls c ON c.id = m.callID
			                                           WHERE c.bookingID = ? AND c.id IN (' . implode(',', $ids) . '))
			                      ORDER BY d.user_id');
			$st->execute(array($id));
			$labels  = goat_dietary_options();
			$people  = array();
			$waiting = array();

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
				if ($r['consent_at'] === null)
				{
					$waiting[] = (int) $r['user_id'];
					continue;
				}

				$needs = array();

				foreach (goat_dietary_split($r['options']) as $code)
					$needs[] = $labels[$code];

				$people[] = array('user_id' => (int) $r['user_id'], 'needs' => $needs, 'note' => (string) $r['note']);
			}

			$out = json_encode(array('ok' => true, 'labels' => array_values($labels), 'people' => $people, 'waiting' => $waiting));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'The dietary needs could not be read');

			die($out);
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	if ($kind === 'crew' || $kind === 'crew-check')
	{
		$id     = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
		$mobile = isset($body['mobile']) ? $body['mobile'] : '';
		$email  = isset($body['email']) ? $body['email'] : '';

		if ($id <= 0 || !is_string($mobile) || !is_string($email) || strlen($mobile) > 255 || strlen($email) > 255)
			goat_ops_refuse(400, 'body', 'user_id required');

		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		$plain = function ($s) { return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8')); };

		try
		{
			$text = array('firstname', 'lastname', 'mobile', 'phone', 'email', 'address', 'suburb', 'state', 'postcode',
			              'emergency_contact', 'emergency_phone');
			$st   = $pdo->prepare('SELECT ein, dob, rating, active, ' . implode(', ', $text) . ' FROM users
			                        WHERE id = ? AND usergroupID = 3 AND id <> ' . GOAT_OPS_PLACEHOLDER);
			$st->execute(array($id));
			$u = $st->fetch(PDO::FETCH_ASSOC);

			if ($u === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');

			if ($kind === 'crew')
			{
				$person = array();

				foreach ($text as $f)
					$person[$f] = (string) $u[$f];

				$person += array('dob' => (int) $u['dob'], 'rating' => (int) $u['rating'], 'active' => (string) $u['active'] === '1');

				$groups = array();
				$st     = $pdo->prepare('SELECT g.id, g.group_name, EXISTS (SELECT 1 FROM crew_groups_map m
				                                 WHERE m.groupID = g.id AND m.userID = ?) AS member
				                           FROM crew_groups g ORDER BY g.group_name, g.id');
				$st->execute(array($id));

				foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g)
					$groups[] = array('id' => (int) $g['id'], 'name' => $plain($g['group_name']), 'in' => (int) $g['member'] === 1);

				$out = json_encode(array('ok' => true, 'ein' => (string) $u['ein'], 'person' => $person, 'groups' => $groups));

				if ($out === false)
					goat_ops_refuse(500, 'names', 'The details could not be read');

				die($out);
			}

			/* The last nine digits, so +61 400 and 0400 are the same number. */
			$digits = preg_replace('/[^0-9]/', '', $mobile);
			$shared = array();
			$looks  = array();

			if (strlen($digits) >= 9)
				$looks['mobile'] = array("RIGHT(REPLACE(REPLACE(REPLACE(mobile, ' ', ''), '-', ''), '+', ''), 9) = ?", substr($digits, -9));
			if (trim($email) !== '')
				$looks['email'] = array('TRIM(email) = ?', trim($email));

			foreach ($looks as $by => $look)
			{
				/* usergroupID 1 can't be reset from Crew Hub: the same rule as lookup-user.php. */
				$st = $pdo->prepare("SELECT id, usergroupID, firstname, lastname FROM users
				                      WHERE active = '1' AND usergroupID <> 1 AND id <> ? AND " . $look[0] . ' ORDER BY id LIMIT 10');
				$st->execute(array($id, $look[1]));

				foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
					$shared[] = array('user_id' => (int) $r['id'], 'name' => $plain($r['firstname'] . ' ' . $r['lastname']),
					                  'crew' => (int) $r['usergroupID'] === 3, 'by' => $by);
			}

			$calls = array();

			if (isset($body['calls']) && $body['calls'] === true)
			{
				$as = array(0 => 'offered', 1 => 'offered', 5 => 'confirmed', 7 => 'backup');
				$st = $pdo->prepare('SELECT DISTINCT c.id, c.bookingID, c.call_name, c.start_date, c.start_time, b.name AS booking, m.status
				                       FROM call_crew_map m JOIN calls c ON c.id = m.callID JOIN bookings b ON b.id = c.bookingID
				                      WHERE m.userID = ? AND m.status IN (0, 1, 5, 7) AND c.cancelled_at IS NULL AND c.start_date >= ?
				                      ORDER BY c.start_date, c.start_time, c.id LIMIT 51');
				$st->execute(array($id, strtotime('today')));

				foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
					$calls[] = array('call_id' => (int) $r['id'], 'booking_id' => (int) $r['bookingID'],
					                 'name' => $plain($r['booking'] . ' - ' . $r['call_name']), 'date' => date('Y-m-d', (int) $r['start_date']),
					                 'time' => substr((string) $r['start_time'], 0, 5), 'as' => $as[(int) $r['status']]);
			}

			$out = json_encode(array('ok' => true, 'shared' => $shared, 'calls' => array_slice($calls, 0, 50), 'more' => count($calls) > 50));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}
	}

	if ($kind === 'grade')
	{
		include_once('grade-ladder-lib.php');

		$id    = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
		$to    = isset($body['to']) ? $body['to'] : null;
		$today = goat_today_iso();
		$first = goat_pay_period_start($today);
		$wef   = isset($body['wef']) ? $body['wef'] : $today;

		if ($id <= 0 || ($to !== null && !in_array($to, goat_grade_ladder(), true)))
			goat_ops_refuse(400, 'body', 'user_id required, and one of the three crew grades');
		if (!goat_valid_iso_date($wef) || $wef < $first || $wef > $today)
			goat_ops_refuse(422, 'wef', 'The start date must be from the start of this pay week to today');

		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$ladder = goat_grade_ladder_map($pdo);

			if (!$ladder['ok'])
			{
				error_log('ops-booking-search: ' . $ladder['error']);
				goat_ops_refuse(500, 'ladder', 'SmartStaff\'s pay grades are not set up as expected');
			}

			$map = $ladder['map'];
			$st  = $pdo->prepare('SELECT u.paygradeID, u.active, u.ein, p.day_desc, p.night_desc FROM users u
			                        LEFT JOIN paygrades p ON p.id = u.paygradeID
			                       WHERE u.id = ? AND u.usergroupID = 3 AND u.id <> ' . GOAT_OPS_PLACEHOLDER);
			$st->execute(array($id));
			$u = $st->fetch(PDO::FETCH_ASSOC);

			if ($u === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');

			$grade = (int) $u['paygradeID'];
			$steps = goat_grade_ladder();

			if ($to === null)
			{
				$at = array_search($grade, $steps, true);
				$to = ($at === false) ? $steps[0] : $steps[min($at + 1, count($steps) - 1)];
			}

			$plain = function ($s) { return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8')); };
			$split = goat_grade_change_rows($pdo, $id, $to, $wef, $map, null);
			$as    = array(0 => 'unconfirmed', 1 => 'offered', 5 => 'confirmed', 7 => 'backup', 9 => 'cancelled');
			$ids   = array();

			foreach ($split as $list)
				foreach ($list as $r)
					$ids[] = (int) $r['call_id'];

			/* The library's own call_time comes from the date, so it is always 00:00. */
			$times = array();

			if (count($ids) > 0)
				foreach ($pdo->query('SELECT id, start_time FROM calls WHERE id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC) as $r)
					$times[(int) $r['id']] = substr((string) $r['start_time'], 0, 5);

			$rows = function ($list) use ($as, $times)
			{
				$out = array();

				foreach ($list as $r)
					$out[] = array('call_id' => $r['call_id'], 'booking_id' => $r['booking_id'], 'booking' => $r['booking_name'],
					               'call' => $r['call_name'], 'date' => $r['call_date'],
					               'time' => isset($times[$r['call_id']]) ? $times[$r['call_id']] : '', 'as' => $as[$r['status']],
					               'from' => $r['from_name'], 'to' => $r['to_name'], 'up' => $r['direction'] === 'up');

				return $out;
			};

			/* Calls from today still below their own grade. */
			$behind = 0;

			if (in_array($grade, $steps, true))
			{
				$own = goat_grade_change_rows($pdo, $id, $grade, $today, $map, null);

				foreach ($own['rows'] as $r)
					$behind += ($r['direction'] === 'up') ? 1 : 0;
			}

			$names = array();

			foreach ($steps as $s)
				$names[] = array('id' => $s, 'name' => goat_grade_name($s, $map));

			$name = goat_grade_name($grade, $map);

			if ($name === '')
				$name = $plain($u['day_desc'] . ($u['night_desc'] !== '' && $u['night_desc'] !== $u['day_desc'] ? ' / ' . $u['night_desc'] : ''));

			$out = json_encode(array(
				'ok' => true, 'grade' => $grade, 'grade_name' => $name, 'active' => (string) $u['active'] === '1',
				'ein' => (int) $u['ein'] > 0 ? (int) $u['ein'] : null, 'behind' => $behind, 'to' => $to, 'wef' => $wef, 'earliest' => $first, 'today' => $today, 'ladder' => $names,
				'rows' => $rows($split['rows']), 'locked' => $rows($split['locked']), 'before' => $rows($split['before_wef'])
			));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}
		catch (PDOException $e)
		{
			error_log('ops-booking-search: ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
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
