<?php

	/*
	/* Puts a crew member on calls, for the web GOAT's server: offered, or booked
	/* outright. Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-add-crew.
	/*
	/* POST {"action": "check", "call_ids": [40446], "user_ids": [5925]}   CHANGES NOTHING
	/* 200 {"ok":true,
	/*      "calls":[{"id":40446,"booking_id":1,"name":"Load In","booking":"Gig","start":"2027-01-13 08:00",
	/*                "end":"2027-01-13 12:00","required":4,"confirmed":2,"offered":1,"blocked":"","started":false}],
	/*      "links":[[40446,40447,"locked"]],
	/*      "people":[{"user_id":5925,"name":"...","on":{"40447":"declined"},
	/*                 "clashes":[{"call_id":40446,"with":"Gig - Show","start":"...","end":"..."}]}]}
	/*   calls   those asked about, then every live call they lead to by a link of either
	/*           kind. links = [from, to, "locked" | "recommended"], between those calls.
	/*   blocked closed | cancelled | locked | invoiced | paid, or "".
	/*   on      where they already have a place: offered, confirmed, declined, backup, other.
	/*   clashes what SmartStaff would refuse: a CONFIRMED shift or unavailable time ("with"
	/*           is then ""). "start" to "end" is that shift. Never one of "on".
	/*   People who aren't active crew are left out.
	/*
	/* POST {"action": "offer" | "book", "user_id": 5925, "call_ids": [40446, 40447], "over": [40446]}
	/*   ONE PERSON, ALL OF THESE CALLS OR NONE. Every live call that a listed one leads to
	/*   by a LOCKED link must be listed too ("links"). Where they already have a place it is
	/*   left alone, unless they declined.
	/*   over   "book" only: calls that may go over their number. Any other full call: "full".
	/*
	/* 200 {"ok":true,"saved":true,"user_id":5925,"calls":[{"id":...,"name":...,"booking":...,"venue":...,"start":...,"end":...}]}
	/*     The calls they were put on and are still on: what the caller should tell them about.
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing | crew   409 closed | cancelled | locked | invoiced | paid | started (offer)
	/*                            links | already | clash | held (book) | full (book) | busy | changed
	/* 500 without "saved": they may be on some of them. SENDING THE SAME REQUEST AGAIN finishes it.
	/*
	/* THE WRITING IS SMARTSTAFF'S OWN: $sss->addToCall and addToCalendar, as add-call.php's
	/* "addcrew" and "confcrew" do, "phone" included (it keeps the booking out of the response
	/* times). addToCall also sets the Sunday and holiday grade. The clash test here is only a
	/* copy, so that nobody ends up on half of a linked pair; change both or neither.
	/*
	/* What add-call.php doesn't do: all or none; refuse blocked calls and full ones; take the
	/* capacity lock; close a call-out that this fills (as update-crew-status.php does).
	/* No notification is sent from here.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('callout.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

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

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = isset($body['action']) ? $body['action'] : '';
	$calls  = goat_cc_ids(isset($body['call_ids']) ? $body['call_ids'] : null, 40, 1);
	$pdo    = goat_pdo();

	/* ---- check ---- */

	if ($action === 'check')
	{
		$users = goat_cc_ids(isset($body['user_ids']) ? $body['user_ids'] : null, 300, 1);

		if ($calls === null || $users === null || count($body) !== 3)
			goat_ops_refuse(400, 'body', 'call_ids and user_ids required');
		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$links = goat_cc_links($pdo, $calls, false);
			$all   = $calls;

			foreach ($links as $l)
				if (!in_array($l[1], $all, true))
					$all[] = $l[1];

			$info = goat_cc_calls($pdo, $all);

			foreach ($calls as $id)
				if (!isset($info[$id]))
					goat_ops_refuse(404, 'missing', 'Call not found');

			$ids   = array_keys($info);
			$count = array();

			foreach ($pdo->query('SELECT callID, SUM(status = 5) AS confirmed, SUM(status IN (0, 1, 2)) AS offered FROM call_crew_map
			                       WHERE callID IN (' . implode(',', $ids) . ') GROUP BY callID')->fetchAll(PDO::FETCH_ASSOC) as $r)
				$count[(int) $r['callID']] = $r;

			$list = array();
			$from = null;
			$to   = null;

			foreach ($info as $id => $c)
			{
				$from   = ($from === null || $c['from'] < $from) ? $c['from'] : $from;
				$to     = ($to === null || $c['to'] > $to) ? $c['to'] : $to;
				$list[] = array(
					'id'         => $id,
					'booking_id' => (int) $c['bookingID'],
					'name'       => goat_cc_plain($c['call_name']),
					'booking'    => goat_cc_plain($c['booking']),
					'start'      => substr($c['from'], 0, 16),
					'end'        => substr($c['to'], 0, 16),
					'required'   => (int) $c['required'],
					'confirmed'  => isset($count[$id]) ? (int) $count[$id]['confirmed'] : 0,
					'offered'    => isset($count[$id]) ? (int) $count[$id]['offered'] : 0,
					'blocked'    => $c['blocked'],
					'started'    => $c['past']
				);
			}

			$as     = array(0 => 'offered', 1 => 'offered', 2 => 'offered', 5 => 'confirmed', 6 => 'declined', 7 => 'backup');
			$places = goat_cc_places($pdo, $users, $ids);
			$people = array();

			foreach ($pdo->query('SELECT id, firstname, lastname FROM users WHERE id IN (' . implode(',', $users) . ") AND usergroupID = 3 AND active = '1'
			                       ORDER BY lastname, firstname, id")->fetchAll(PDO::FETCH_ASSOC) as $u)
			{
				$on = array();

				foreach ($places[(int) $u['id']] as $call => $st)
					$on[$call] = isset($as[$st]) ? $as[$st] : 'other';

				$people[(int) $u['id']] = array('user_id' => (int) $u['id'], 'name' => goat_cc_plain($u['firstname'] . ' ' . $u['lastname']),
				                                'on' => (object) $on, 'clashes' => array());
			}

			foreach (goat_cc_busy($pdo, $users, $from, $to) as $k)
				foreach (isset($people[(int) $k['user']]) ? $info : array() as $id => $c)
					if ($k['start'] < $c['to'] && $k['end'] > $c['from'] && (!isset($places[(int) $k['user']][$id]) || $places[(int) $k['user']][$id] === 6)
					    && !((int) $k['type'] === 2 && (int) $k['call'] === $id))
						$people[(int) $k['user']]['clashes'][] = array(
							'call_id' => $id,
							'with'    => ((int) $k['type'] === 2) ? goat_cc_plain($k['booking'] . ' - ' . $k['call_name']) : '',
							'start'   => substr($k['start'], 0, 16),
							'end'     => substr($k['end'], 0, 16)
						);
		}
		catch (PDOException $e)
		{
			error_log('ops-call-crew: check, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not look that up');
		}

		$out = json_encode(array('ok' => true, 'calls' => $list, 'links' => $links, 'people' => array_values($people)));

		if ($out === false)
			goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

		die($out);
	}

	/* ---- offer and book ---- */

	$book = ($action === 'book');
	$user = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
	$over = goat_cc_ids(isset($body['over']) ? $body['over'] : null, 40, 0);

	if ((!$book && $action !== 'offer') || $calls === null || $user <= 0 || $over === null || count($body) !== 4
	    || count(array_diff($over, $calls)) > 0 || (!$book && count($over) > 0))
		goat_ops_refuse(400, 'body', 'action, user_id, call_ids and over required');
	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$log   = 'crew.' . $action;
	$after = json_encode(array('calls' => $calls, 'over' => $over));
	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_cc_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	/* Read from what is stored: only where they are still offered, or still confirmed. */
	function goat_cc_answer($pdo, $user, $add, $book, $repeat)
	{
		$places = goat_cc_places($pdo, array($user), $add);
		$out    = array();

		foreach (goat_cc_calls($pdo, $add) as $id => $c)
			if (isset($places[$user][$id]) && in_array($places[$user][$id], $book ? array(5) : array(0, 1), true))
				$out[] = array('id' => $id, 'name' => goat_cc_plain($c['call_name']), 'booking' => goat_cc_plain($c['booking']),
				               'venue' => goat_cc_plain($c['venue']), 'start' => str_replace(' ', 'T', $c['from']), 'end' => str_replace(' ', 'T', $c['to']));

		return json_encode(array('ok' => true, 'saved' => true, 'user_id' => $user, 'calls' => $out) + ($repeat ? array('repeat' => true) : array()));
	}

	try
	{
		$q = $pdo->prepare('SELECT active, usergroupID FROM users WHERE id = ?');
		$q->execute(array($user));
		$u = $q->fetch(PDO::FETCH_ASSOC);

		if ($u === false || (int) $u['usergroupID'] !== 3)
			goat_ops_refuse(404, 'crew', 'Crew member not found');

		$info = goat_cc_calls($pdo, $calls);

		if (count($info) !== count($calls))
			goat_ops_refuse(404, 'missing', 'Call not found');

		/* The locks generate-invoice.php holds, in number order; the name must stay the same
		/* as there. Then the one every change to who has a place takes. */
		$db30  = substr(preg_replace('/[^a-z0-9_]/i', '', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 30);
		$jobs  = array();
		$got   = true;

		foreach ($info as $c)
			$jobs[(int) $c['bookingID']] = true;

		ksort($jobs);

		foreach (array_keys($jobs) as $job)
		{
			$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
			$q->execute(array('goat_gen_inv_' . $db30 . '_' . $job));
			$got = $got && ((string) $q->fetchColumn() === '1');
		}

		$seen = goat_ops_seen($pdo, $caller, $log, $user, $after);
		$got  = goat_capacity_lock(5) && $got;

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		$again = ($seen !== null);

		if (!$got)
			goat_cc_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$info   = goat_cc_calls($pdo, $calls);   /* again, now that nobody else is saving */
		$places = goat_cc_places($pdo, array($user), $calls);
		$places = $places[$user];
		$add    = array();   /* the calls to put them on */
		$was    = array();   /* callID => their status there before this request, or null */

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));

			foreach (json_decode((string) $q->fetchColumn(), true) as $r)
				$was[$r[0]] = $r[1];

			$add = array_keys($was);

			if ($seen['state'] === 'done')
				die(goat_cc_answer($pdo, $user, $add, $book, true));
		}
		else
		{
			if ((string) $u['active'] !== '1')
				goat_ops_refuse(404, 'crew', 'This person isn\'t active');

			foreach ($calls as $id)
				if (!isset($places[$id]) || $places[$id] === 6)
				{
					$add[]    = $id;
					$was[$id] = isset($places[$id]) ? 6 : null;
				}

			if (count($add) === 0)
				goat_ops_refuse(409, 'already', 'They already have a place on this');
		}

		$words = array('closed' => 'This booking is closed', 'cancelled' => 'This call has been stood down', 'locked' => 'This call is locked for accounting',
		               'invoiced' => 'This call is on an invoice', 'paid' => 'This call has been paid');
		$links = goat_cc_links($pdo, $calls, true);

		foreach ($links as $l)
			if (!in_array($l[1], $calls, true))
				goat_cc_refuse(409, 'links', 'The links between these calls have changed');

		foreach ($links as $l)
			if ($book && !in_array($l[1], $add, true) && in_array($l[0], $add, true) && $places[$l[1]] !== 5)
				goat_cc_refuse(409, 'held', 'They\'re on ' . goat_cc_plain($info[$l[1]]['call_name']) . ', which comes with this, but not confirmed');

		/* What is left to write: "add" for no place yet, "confirm" for a place not confirmed yet. */
		$todo = array();

		foreach ($add as $id)
		{
			$now = isset($places[$id]) ? $places[$id] : null;

			if ($now === null || ($now === 6 && $was[$id] === 6))
				$todo[$id] = 'add';
			else if ($book && $now === 0)
				$todo[$id] = 'confirm';
			else if ($book && $now === 5)
				$todo[$id] = 'calendar';
			else if ($book)
				goat_cc_refuse(409, 'changed', 'Their place has changed meanwhile');
		}

		foreach ($todo as $id => $step)
		{
			$c = $info[$id];

			if ($c['blocked'] !== '')
				goat_cc_refuse(409, $c['blocked'], $words[$c['blocked']]);
			if (!$book && $c['past'])
				goat_cc_refuse(409, 'started', 'This call has started');

			foreach ($step === 'calendar' ? array() : goat_cc_busy($pdo, array($user), $c['from'], $c['to']) as $k)
				if ((int) $k['type'] !== 2 || (int) $k['call'] !== $id)
					goat_cc_refuse(409, 'clash', goat_cc_plain($c['call_name']) . ' clashes with ' . ((int) $k['type'] !== 2 ? 'time they\'re unavailable'
					                             : goat_cc_plain($k['booking'] . ' - ' . $k['call_name'])));

			/* Two of these calls at once: SmartStaff would book one and refuse the other. */
			foreach ($book ? $todo : array() as $other => $x)
				if ($other !== $id && $info[$other]['from'] < $c['to'] && $info[$other]['to'] > $c['from'])
					goat_cc_refuse(409, 'clash', goat_cc_plain($c['call_name']) . ' clashes with ' . goat_cc_plain($info[$other]['call_name']));

			if ($book && $step !== 'calendar' && !in_array($id, $over, true))
			{
				$n = (int) $pdo->query('SELECT COUNT(*) FROM call_crew_map WHERE status = 5 AND callID = ' . $id)->fetchColumn();

				if ($n >= (int) $c['required'])
					goat_cc_refuse(409, 'full', goat_cc_plain($c['call_name']) . ' is full: ' . $n . ' confirmed for ' . (int) $c['required']);
			}
		}

		if (!$again)
		{
			$before = array();

			foreach ($was as $id => $st)
				$before[] = array($id, $st);

			goat_ops_log_start($pdo, $caller, $log, $user, json_encode($before), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-crew: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || $again)
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		foreach (goat_cc_order(array_keys($todo), $links) as $id)
		{
			if ($todo[$id] === 'add' && $sss->addToCall($id, $user) !== true)
				throw new PDOException('addToCall refused');

			if ($book)
			{
				$q = $pdo->prepare("UPDATE call_crew_map SET status = 5, responded_src = 'phone' WHERE callID = ? AND userID = ? AND status = 0");
				$q->execute(array($id, $user));
				$sss->addToCalendar($id, $user);
			}

			/* Neither of SmartStaff's two says when its database refused, so look. */
			$q = $pdo->prepare('SELECT COUNT(*) AS n, SUM(status = ?) AS good, (SELECT COUNT(*) FROM calendars k WHERE k.`call` = ? AND k.user = ?) AS cal
			                      FROM call_crew_map WHERE callID = ? AND userID = ?');
			$q->execute(array($book ? 5 : 0, $id, $user, $id, $user));
			$r = $q->fetch(PDO::FETCH_ASSOC);

			if ((int) $r['n'] !== 1 || (int) $r['good'] !== 1 || ($book && (int) $r['cal'] !== 1))
				throw new PDOException('not as written');
		}

		if ($book)
			goat_callout_close_if_full($add);

		$answer = goat_cc_answer($pdo, $user, $add, $book, $again);
	}
	catch (PDOException $e)
	{
		error_log('ops-call-crew: user ' . $user . ', ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $answer;

?>
