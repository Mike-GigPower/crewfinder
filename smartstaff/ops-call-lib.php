<?php

	/*
	/* What the web GOAT's files for putting people on calls share: ops-call-crew.php,
	/* ops-call-person.php and ops-callout.php. include() it after ops-write-lib.php.
	/* Changes nothing itself.
	/*
	/* Every function that reads THROWS when the database doesn't answer. That is why
	/* call-graph.php isn't used here: there, a failed read looks like "no links".
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	/* A list of 1 to $max different ids, or null. $min 0 allows an empty one. */
	function goat_cc_ids($v, $max, $min)
	{
		if (!is_array($v) || count($v) < $min || count($v) > $max || $v !== array_values($v) || count($v) !== count(array_unique($v, SORT_REGULAR)))
			return null;

		foreach ($v as $id)
			if (!is_int($id) || $id <= 0)
				return null;

		sort($v);

		return $v;
	}

	function goat_cc_plain($s)
	{
		return trim(html_entity_decode((string) $s, ENT_QUOTES, 'UTF-8'));
	}

	/* The calls with these ids, by id. from and to are worked out as addToCall does. */
	function goat_cc_calls($pdo, $ids)
	{
		$out = array();

		if (count($ids) === 0)
			return $out;

		$q = $pdo->query('SELECT c.*, TIME_TO_SEC(c.start_time) AS secs, b.name AS booking, b.status AS booking_status, v.venue
		                    FROM calls c JOIN bookings b ON b.id = c.bookingID LEFT JOIN venues v ON v.id = b.venueID WHERE c.id IN (' . implode(',', $ids) . ') ORDER BY c.start_date, c.start_time, c.id');

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c)
		{
			$from = (int) $c['start_date'] + (int) $c['secs'];
			$c['from'] = date('Y-m-d H:i:s', $from);
			$c['to']   = date('Y-m-d H:i:s', $from + (int) round($c['est_length'] * 3600));
			$c['past'] = strtotime(date('Y-m-d', (int) $c['start_date']) . ' ' . $c['start_time']) <= time();

			/* The order is ops-call-save.php's. */
			if ((int) $c['booking_status'] !== 0)
				$c['blocked'] = 'closed';
			else if ((int) $c['cancelled_at'] > 0)
				$c['blocked'] = 'cancelled';
			else if ((int) $c['call_locked'] !== 0)
				$c['blocked'] = 'locked';
			else if ((int) $c['invoice_generated'] !== 0 || (int) $c['invoiceID'] > 0)
				$c['blocked'] = 'invoiced';
			else if ((int) $c['payslips_generated'] !== 0)
				$c['blocked'] = 'paid';
			else
				$c['blocked'] = '';

			$out[(int) $c['id']] = $c;
		}

		return $out;
	}

	/*
	/* Every link that starts at one of these calls, or at a call they lead to:
	/* array(from, to, mode). Stood-down calls are left out and not looked past.
	*/
	function goat_cc_links($pdo, $ids, $lockedOnly)
	{
		$links = array();
		$seen  = array_fill_keys($ids, true);
		$next  = $ids;

		while (count($next) > 0)
		{
			$q = $pdo->query('SELECT f.source_call, f.target_call, f.mode FROM call_feeds f JOIN calls c ON c.id = f.target_call
			                   WHERE f.source_call IN (' . implode(',', $next) . ') AND COALESCE(c.cancelled_at, 0) = 0'
			                 . ($lockedOnly ? " AND f.mode = 'locked'" : '') . ' ORDER BY f.source_call, f.target_call');
			$next = array();

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $f)
			{
				$to      = (int) $f['target_call'];
				$links[] = array((int) $f['source_call'], $to, $f['mode']);

				if (!isset($seen[$to]))
				{
					$seen[$to] = true;
					$next[]    = $to;
				}
			}
		}

		return $links;
	}

	/* The calls in the order they are written: those that lead nowhere first, as the desktop. */
	function goat_cc_order($ids, $links)
	{
		$depth = array();

		foreach ($ids as $id)
		{
			$seen = array($id => true);
			$next = array($id);

			while (count($next) > 0)
			{
				$at = array_pop($next);

				foreach ($links as $l)
					if ($l[0] === $at && !isset($seen[$l[1]]))
					{
						$seen[$l[1]] = true;
						$next[]      = $l[1];
					}
			}

			$depth[$id] = count($seen);
		}

		usort($ids, function ($a, $b) use ($depth) { return $depth[$a] === $depth[$b] ? $a - $b : $depth[$a] - $depth[$b]; });

		return $ids;
	}

	/* Everything in these people's calendars that addToCall would refuse for, between two times. */
	function goat_cc_busy($pdo, $users, $from, $to)
	{
		$q = $pdo->prepare('SELECT k.user, k.type, k.`call`, k.start, k.end, b.name AS booking, c.call_name
		                      FROM calendars k LEFT JOIN calls c ON c.id = k.`call` AND k.type = 2 LEFT JOIN bookings b ON b.id = c.bookingID
		                     WHERE k.user IN (' . implode(',', $users) . ') AND k.start < ? AND k.end > ?
		                       AND (k.type <> 2 OR EXISTS (SELECT 1 FROM call_crew_map m WHERE m.callID = k.`call` AND m.userID = k.user AND m.status = 5))
		                     ORDER BY k.start, k.id');
		$q->execute(array($to, $from));

		return $q->fetchAll(PDO::FETCH_ASSOC);
	}

	/* userID => array(callID => status). Of two rows for one place, the one that holds it. */
	function goat_cc_places($pdo, $users, $calls)
	{
		$out = array_fill_keys($users, array());
		$q   = $pdo->query('SELECT userID, callID, status FROM call_crew_map WHERE userID IN (' . implode(',', $users) . ')
		                       AND callID IN (' . implode(',', $calls) . ') ORDER BY status = 5, status <> 6, crewmapID');

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
			$out[(int) $r['userID']][(int) $r['callID']] = (int) $r['status'];

		return $out;
	}

	/* What each of goat_cc_calls()'s "blocked" says to a person. */
	function goat_cc_words()
	{
		return array('closed' => 'This booking is closed', 'cancelled' => 'This call has been stood down', 'locked' => 'This call is locked for accounting',
		             'invoiced' => 'This call is on an invoice', 'paid' => 'This call has been paid');
	}

	/*
	/* The locks generate-invoice.php holds, in number order, for the bookings of these
	/* calls; the name must stay the same as there. True if it got them all. Take the one
	/* in callout.php, for every change to who has a place, after goat_ops_seen().
	*/
	function goat_cc_lock($pdo, $info)
	{
		$db30 = substr(preg_replace('/[^a-z0-9_]/i', '', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 30);
		$jobs = array();
		$got  = true;

		foreach ($info as $c)
			$jobs[(int) $c['bookingID']] = true;

		ksort($jobs);

		foreach (array_keys($jobs) as $job)
		{
			$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
			$q->execute(array('goat_gen_inv_' . $db30 . '_' . $job));
			$got = $got && ((string) $q->fetchColumn() === '1');
		}

		return $got;
	}

?>
