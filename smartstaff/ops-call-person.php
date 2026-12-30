<?php

	/*
	/* Changes where one crew member stands on a call, for the web GOAT's server.
	/* Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-crew-on-a-call.
	/*
	/* A MOVE says what happened. Some take linked calls with them (locked links only):
	/*   confirm   they said yes to somebody here: confirmed, here and on every call that
	/*             comes with this one
	/*   promote   a backup is booked and must still accept: the same calls
	/*   said_yes  a promoted person told somebody here: nothing left to accept
	/*   backup    to backup, here and on the calls that need this one
	/*   decline   they can't do it: here and on the calls that need this one
	/*   remove    as decline, but their row is deleted
	/*   reoffer   asked again, here and on linked calls they also turned down
	/*   resend    CHANGES NOTHING: names the calls to tell them about again
	/*   "too": true, for decline and remove only, also takes the calls that come with this
	/*   one, and whatever needs those.
	/*
	/* POST {"action": "plan", "call_id": 1, "user_id": 2, "move": "decline", "too": false}   CHANGES NOTHING
	/* 200 {"ok":true,"user_id":2,"name":"...","move":"decline",
	/*      "calls":[{"id":1,"booking_id":9,"name":"...","booking":"...","venue":"...","start":"2027-01-13T08:00:00","end":"...",
	/*                "required":4,"confirmed":3,"was":"confirmed","becomes":"declined","clashes":[{"with":"...","start":"...","end":"..."}]}],
	/*      "stays":[{"id":3,"name":"...","start":"...","was":"confirmed"}],
	/*      "refused":null or {"code":"...","error":"..."}}
	/*   calls    every place that would change, by start. becomes is "gone" for remove.
	/*   clashes  what gets in the way, for the moves that ask or book them. "with" is ""
	/*            for time they're unavailable. Booking them is refused; asking isn't.
	/*   stays    decline and remove without "too": where they'd still have a place.
	/*
	/* POST the same with "action": "save", "with": [1], "over": []
	/*   ALL OF IT OR NONE. "with" is every id in the plan's calls. If it would now be
	/*   different calls: "changed". "over" = calls that may go over their number.
	/* 200 {"ok":true,"saved":true, ...the plan's fields but "stays" and "refused"}   the calls as they are now
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing | crew   409 state | held | closed | cancelled | locked | invoiced | paid | started | times | clash | full | busy | changed
	/* 500 without "saved": some of it may be done. SENDING THE SAME REQUEST AGAIN finishes it.
	/*
	/* The same as the desktop does (update-crew-status.php, reoffer-declined.php,
	/* dismiss-promo-ack.php, add-call.php's "remove"), but for:
	/*   confirm goes by the links, the clashes and the number, not only promote
	/*   decline takes the calls that need this one, as crew's own does in Crew Hub, and
	/*     like that takes a confirmed shift out of their calendar
	/*   nobody with times on a call is taken off it
	/*   an unanswered promotion is closed when they move, or it would come back later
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
	include_once('ops-call-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* move => what they may be now, and what they become (null: gone). */
	$MOVES = array(
		'confirm'  => array(array(0, 1, 2, 6, 7, 10, 11, 12, 13), 5),
		'promote'  => array(array(7), 5),
		'said_yes' => array(array(5), 5),
		'backup'   => array(array(0, 1, 2, 5), 7),
		'decline'  => array(array(0, 1, 2, 5, 7), 6),
		'remove'   => array(array(0, 1, 2, 5, 6, 7, 10, 11, 12, 13), null),
		'reoffer'  => array(array(6, 10, 13), 0),
		'resend'   => array(array(0, 1), 0)
	);

	function goat_cp_word($status)
	{
		$w = array(0 => 'offered', 1 => 'offered', 2 => 'offered', 5 => 'confirmed', 6 => 'declined', 7 => 'backup', 8 => 'no_show', 9 => 'stood_down',
		           10 => 'no_response', 11 => 'no_response', 12 => 'no_response', 13 => 'left_standby', 14 => 'moved');

		return $status === null ? 'gone' : (isset($w[$status]) ? $w[$status] : 'other');
	}

	/* The calls these lead to by locked links, or that lead to them. Stood-down ones are not looked past. */
	function goat_cp_reach($pdo, $ids, $down)
	{
		$seen = array_fill_keys($ids, true);
		$next = $ids;
		$a    = $down ? 'source_call' : 'target_call';
		$b    = $down ? 'target_call' : 'source_call';

		while (count($next) > 0)
		{
			$q = $pdo->query('SELECT DISTINCT f.' . $b . ' FROM call_feeds f JOIN calls c ON c.id = f.' . $b . '
			                   WHERE f.' . $a . ' IN (' . implode(',', $next) . ") AND f.mode = 'locked' AND COALESCE(c.cancelled_at, 0) = 0");
			$next = array();

			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id)
				if (!isset($seen[(int) $id]))
				{
					$seen[(int) $id] = true;
					$next[]          = (int) $id;
				}
		}

		return array_values(array_diff(array_keys($seen), $ids));
	}

	/* callID => status on every call of theirs. */
	function goat_cp_places($pdo, $user)
	{
		$q = $pdo->prepare('SELECT DISTINCT callID FROM call_crew_map WHERE userID = ?');
		$q->execute(array($user));
		$ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));

		if (count($ids) === 0)
			return array();

		$all = goat_cc_places($pdo, array($user), $ids);

		return $all[$user];
	}

	function goat_cp_name($pdo, $id)
	{
		$c = goat_cc_calls($pdo, array($id));

		return isset($c[$id]) ? goat_cc_plain($c[$id]['call_name']) : 'call ' . $id;
	}

	/*
	/* Which places the move changes: array('was' => callID => status, 'stays' => ids,
	/* 'refused' => null or array(code, message)).
	*/
	function goat_cp_scope($pdo, $user, $call, $move, $too)
	{
		global $MOVES;

		$held  = goat_cp_places($pdo, $user);
		$may   = $MOVES[$move][0];
		$was   = array();
		$stays = array();

		if (!isset($held[$call]))
			return array('was' => array(), 'stays' => array(), 'refused' => array('state', 'They aren\'t on this call any more'));
		if (!in_array($held[$call], $may, true))
			return array('was' => array(), 'stays' => array(), 'refused' => array('state', 'They\'re now ' . str_replace('_', ' ', goat_cp_word($held[$call])) . ' on this call'));

		$was[$call] = $held[$call];

		if ($move === 'confirm' || $move === 'promote')
		{
			foreach (goat_cp_reach($pdo, array($call), true) as $id)
			{
				if (!isset($held[$id]))
					return array('was' => $was, 'stays' => array(), 'refused' => array('held', 'They aren\'t on ' . goat_cp_name($pdo, $id) . ', which comes with this'));
				if ($held[$id] === 5)
					continue;
				if (!in_array($held[$id], $may, true))
					return array('was' => $was, 'stays' => array(), 'refused' => array('held', 'They\'re ' . str_replace('_', ' ', goat_cp_word($held[$id])) . ' on ' . goat_cp_name($pdo, $id) . ', which comes with this'));

				$was[$id] = $held[$id];
			}
		}
		else if ($move === 'said_yes')
		{
			/* One promotion is one answer: every row with the same promoted_at. */
			$q = $pdo->prepare('SELECT b.callID FROM call_promo_ack a JOIN call_promo_ack b ON b.userID = a.userID AND b.promoted_at = a.promoted_at AND b.acked_at IS NULL
			                     WHERE a.callID = ? AND a.userID = ? AND a.acked_at IS NULL');
			$q->execute(array($call, $user));
			$group = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));

			if (count($group) === 0)
				return array('was' => array(), 'stays' => array(), 'refused' => array('state', 'They\'ve already answered'));

			foreach ($group as $id)
				if (isset($held[$id]) && $held[$id] === 5)
					$was[$id] = 5;
		}
		else if ($move === 'reoffer' || $move === 'resend')
		{
			/* Linked either way, through places in the same state, as goat_reoffer_scope(). */
			$next = array($call);

			while (count($next) > 0)
			{
				$in   = implode(',', $next);
				$q    = $pdo->query("SELECT target_call FROM call_feeds WHERE mode = 'locked' AND source_call IN (" . $in . ")
				                     UNION SELECT source_call FROM call_feeds WHERE mode = 'locked' AND target_call IN (" . $in . ')');
				$next = array();

				foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id)
					if (!isset($was[(int) $id]) && isset($held[(int) $id]) && in_array($held[(int) $id], $may, true))
					{
						$was[(int) $id] = $held[(int) $id];
						$next[]         = (int) $id;
					}
			}
		}
		else
		{
			$have = ($move === 'backup') ? array(0, 1, 2, 5) : array(0, 1, 2, 5, 7);
			$down = ($move === 'backup') ? array() : goat_cp_reach($pdo, array($call), true);
			$off  = array($call);

			foreach ($down as $id)
				if ($too)
					$off[] = $id;

			foreach (array_merge($off, goat_cp_reach($pdo, $off, false)) as $id)
				if ($id !== $call && isset($held[$id]) && in_array($held[$id], $have, true))
					$was[$id] = $held[$id];

			foreach ($down as $id)
				if (!isset($was[$id]) && isset($held[$id]) && in_array($held[$id], $have, true))
					$stays[] = $id;
		}

		return array('was' => $was, 'stays' => $stays, 'refused' => null);
	}

	/* callID => what gets in the way there. The calls in $ids never count against each other here. */
	function goat_cp_clashes($pdo, $user, $ids, $info)
	{
		$out = array_fill_keys($ids, array());

		foreach ($ids as $id)
			foreach (goat_cc_busy($pdo, array($user), $info[$id]['from'], $info[$id]['to']) as $k)
				if ((int) $k['type'] !== 2 || !in_array((int) $k['call'], $ids, true))
					$out[$id][] = array('with' => ((int) $k['type'] === 2) ? goat_cc_plain($k['booking'] . ' - ' . $k['call_name']) : '',
					                    'start' => substr($k['start'], 0, 16), 'end' => substr($k['end'], 0, 16));

		return $out;
	}

	/* Why these places can't change, or null. $over null: don't mind the numbers. */
	function goat_cp_refusal($pdo, $user, $move, $ids, $info, $clashes, $over)
	{
		global $MOVES;

		$words = goat_cc_words();
		$to    = $MOVES[$move][1];

		foreach ($ids as $id)
		{
			$c    = $info[$id];
			$name = goat_cc_plain($c['call_name']);

			if ($c['blocked'] !== '')
				return array($c['blocked'], $name . ': ' . $words[$c['blocked']]);
			if ($c['past'] && in_array($move, array('promote', 'reoffer', 'resend'), true))
				return array('started', $name . ' has started');

			if (in_array($move, array('backup', 'decline', 'remove'), true))
			{
				$q = $pdo->prepare('SELECT `on`, `off` FROM call_crew_map WHERE callID = ? AND userID = ?');
				$q->execute(array($id, $user));
				$times = false;

				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
					$times = $times || !goat_ccm_times_blank($r['on'], $r['off']);

				$q = $pdo->prepare('SELECT COUNT(*) FROM call_time_submissions WHERE callID = ? AND userID = ? AND voided = 0');
				$q->execute(array($id, $user));

				if ($times || (int) $q->fetchColumn() > 0)
					return array('times', 'They have times on ' . $name);
			}

			if ($to !== 5 || $move === 'said_yes')
				continue;

			foreach ($clashes[$id] as $k)
				return array('clash', $name . ' clashes with ' . ($k['with'] === '' ? 'time they\'re unavailable' : $k['with']));

			foreach ($ids as $other)
				if ($other !== $id && $info[$other]['from'] < $c['to'] && $info[$other]['to'] > $c['from'])
					return array('clash', $name . ' clashes with ' . goat_cc_plain($info[$other]['call_name']));

			if ($over !== null && !in_array($id, $over, true))
			{
				$n = (int) $pdo->query('SELECT COUNT(*) FROM call_crew_map WHERE status = 5 AND callID = ' . $id)->fetchColumn();

				if ($n >= (int) $c['required'])
					return array('full', $name . ' is full: ' . $n . ' confirmed for ' . (int) $c['required']);
			}
		}

		return null;
	}

	/* The "calls" of an answer. */
	function goat_cp_calls($pdo, $was, $to, $info, $clashes)
	{
		$out = array();

		foreach ($info as $id => $c)
			if (array_key_exists($id, $was))
				$out[] = array(
					'id'         => $id,
					'booking_id' => (int) $c['bookingID'],
					'name'       => goat_cc_plain($c['call_name']),
					'booking'    => goat_cc_plain($c['booking']),
					'venue'      => goat_cc_plain($c['venue']),
					'start'      => str_replace(' ', 'T', $c['from']),
					'end'        => str_replace(' ', 'T', $c['to']),
					'required'   => (int) $c['required'],
					'confirmed'  => (int) $pdo->query('SELECT COUNT(*) FROM call_crew_map WHERE status = 5 AND callID = ' . $id)->fetchColumn(),
					'was'        => goat_cp_word($was[$id]),
					'becomes'    => goat_cp_word($to),
					'clashes'    => isset($clashes[$id]) ? $clashes[$id] : array()
				);

		return $out;
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$save   = (isset($body['action']) && $body['action'] === 'save');
	$move   = (isset($body['move']) && is_string($body['move']) && isset($MOVES[$body['move']])) ? $body['move'] : '';
	$call   = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
	$user   = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
	$too    = isset($body['too']) ? $body['too'] : null;
	$with   = $save ? goat_cc_ids(isset($body['with']) ? $body['with'] : null, 40, 1) : array($call);
	$over   = $save ? goat_cc_ids(isset($body['over']) ? $body['over'] : null, 40, 0) : array();

	if ((!$save && (!isset($body['action']) || $body['action'] !== 'plan')) || $move === '' || $call <= 0 || $user <= 0 || !is_bool($too)
	    || ($too && $move !== 'decline' && $move !== 'remove') || $with === null || $over === null || !in_array($call, $with, true)
	    || count(array_diff($over, $with)) > 0 || count($body) !== ($save ? 7 : 5))
		goat_ops_refuse(400, 'body', 'action, call_id, user_id, move, too, and to save with and over, required');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$to    = $MOVES[$move][1];
	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_cp_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	try
	{
		$q = $pdo->prepare('SELECT firstname, lastname FROM users WHERE id = ? AND usergroupID = 3');
		$q->execute(array($user));
		$u = $q->fetch(PDO::FETCH_ASSOC);

		if ($u === false)
			goat_ops_refuse(404, 'crew', 'Crew member not found');

		$head = array('ok' => true, 'user_id' => $user, 'name' => goat_cc_plain($u['firstname'] . ' ' . $u['lastname']), 'move' => $move);
		$info = goat_cc_calls($pdo, $with);

		if (count($info) !== count($with))
			goat_ops_refuse(404, 'missing', 'Call not found');

		/* ---- plan ---- */

		if (!$save)
		{
			$s       = goat_cp_scope($pdo, $user, $call, $move, $too);
			$ids     = array_keys($s['was']);
			$info    = goat_cc_calls($pdo, array_merge($ids, $s['stays']));
			$clashes = in_array($move, array('confirm', 'promote', 'reoffer', 'resend'), true) && count($ids) > 0 ? goat_cp_clashes($pdo, $user, $ids, $info) : array();
			$no      = $s['refused'] !== null ? $s['refused'] : goat_cp_refusal($pdo, $user, $move, $ids, $info, $clashes, null);
			$held    = goat_cp_places($pdo, $user);
			$stays   = array();

			foreach ($info as $id => $c)
				if (in_array($id, $s['stays'], true))
					$stays[] = array('id' => $id, 'name' => goat_cc_plain($c['call_name']), 'start' => str_replace(' ', 'T', $c['from']), 'was' => goat_cp_word($held[$id]));

			$out = json_encode($head + array('calls' => goat_cp_calls($pdo, $s['was'], $to, $info, $clashes), 'stays' => $stays,
			                                 'refused' => $no === null ? null : array('code' => $no[0], 'error' => $no[1])));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}

		/* ---- save: locks, then everything read again ---- */

		$log   = 'crew.' . $move;
		$after = json_encode(array('call' => $call, 'too' => $too, 'with' => $with, 'over' => $over));
		$got   = goat_cc_lock($pdo, $info);
		$seen  = goat_ops_seen($pdo, $caller, $log, $user, $after);
		$got   = goat_capacity_lock(5) && $got;

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		$again = ($seen !== null);

		if (!$got)
			goat_cp_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$info = goat_cc_calls($pdo, $with);

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = array();

			foreach (json_decode((string) $q->fetchColumn(), true) as $r)
				$was[$r[0]] = $r[1];

			$held = goat_cp_places($pdo, $user);
			$left = array();   /* not changed yet */

			foreach ($was as $id => $st)
			{
				$now = isset($held[$id]) ? $held[$id] : null;

				if ($seen['state'] === 'done' && goat_cp_word($now) === goat_cp_word($to))
					$left[$id] = $st;
				else if ($seen['state'] !== 'done' && $now !== $to && $now === $st)
					$left[$id] = $st;
				else if ($seen['state'] !== 'done' && $now !== $to)
					goat_cp_refuse(409, 'changed', 'Their place has changed meanwhile');
			}

			if ($seen['state'] === 'done')   /* only where it is still so: what to tell them about */
				die(json_encode($head + array('saved' => true, 'repeat' => true, 'calls' => goat_cp_calls($pdo, $left, $to, $info, array()))));
		}
		else
		{
			$s = goat_cp_scope($pdo, $user, $call, $move, $too);

			if ($s['refused'] !== null)
				goat_ops_refuse(409, $s['refused'][0], $s['refused'][1]);

			$was  = $s['was'];
			$left = $was;
			$ids  = array_keys($was);
			sort($ids);

			if ($ids !== $with)
				goat_ops_refuse(409, 'changed', 'Their linked calls have changed. Look again');
		}

		$ids     = array_keys($left);
		$clashes = ($to === 5 && $move !== 'said_yes' && count($ids) > 0) ? goat_cp_clashes($pdo, $user, $ids, $info) : array();
		$no      = goat_cp_refusal($pdo, $user, $move, $ids, $info, $clashes, $over);

		if ($no !== null)
			goat_cp_refuse(409, $no[0], $no[1]);

		if (!$again)
		{
			$before = array();

			foreach ($was as $id => $st)
				$before[] = array($id, $st);

			goat_ops_log_start($pdo, $caller, $log, $user, json_encode($before), $after);
		}

		/* The calls that others need go first on the way up and last on the way down, so
		/* stopping part way never leaves them on a load in without its load out. */
		$order = goat_cc_order(array_keys($was), goat_cc_links($pdo, array_keys($was), true));

		if ($to !== 5)
			$order = array_reverse($order);
	}
	catch (PDOException $e)
	{
		error_log('ops-call-person: before saving, ' . $e->getCode());

		if ($save && ((string) $e->getCode() === '23000' || $again))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		$now = time();   /* one for the whole promotion: it is what groups the rows */

		foreach ($move === 'resend' ? array() : $order as $id)
		{
			$me = array($id, $user);

			if ($move === 'promote')
			{
				if (isset($left[$id]))
				{
					$q = $pdo->prepare('DELETE FROM call_promo_ack WHERE callID = ? AND userID = ?');
					$q->execute($me);
				}
			}
			else if ($move === 'remove')
			{
				$q = $pdo->prepare('DELETE FROM call_promo_ack WHERE callID = ? AND userID = ?');
				$q->execute($me);
			}
			else
			{
				$q = $pdo->prepare("UPDATE call_promo_ack SET acked_at = ?, acked_src = 'ops' WHERE callID = ? AND userID = ? AND acked_at IS NULL");
				$q->execute(array($now, $id, $user));
			}

			if ($move === 'remove' || $move === 'decline')
			{
				$q = $pdo->prepare('DELETE FROM call_change_ack WHERE callID = ? AND userID = ?');
				$q->execute($me);
			}

			if ($move === 'said_yes')
				continue;

			if ($move === 'remove')
			{
				$q = $pdo->prepare('DELETE FROM call_crew_map WHERE callID = ? AND userID = ?');
				$q->execute($me);
			}
			else if (isset($left[$id]))
			{
				/* "ops", as update-crew-status.php: how long the office took isn't how long they took. */
				$src = (in_array($was[$id], array(0, 1), true) && $to !== 0) ? ", responded_src = 'ops'" : '';
				$q   = $pdo->prepare('UPDATE call_crew_map SET status = ?' . $src . ' WHERE callID = ? AND userID = ? AND status = ?');
				$q->execute(array($to, $id, $user, $was[$id]));
			}

			if ($to === 5)
				$sss->addToCalendar($id, $user);
			else if ($move !== 'reoffer')
				$sss->removeFromCalendar($id, $user);

			if ($move === 'promote')
			{
				$q = $pdo->prepare('INSERT IGNORE INTO call_promo_ack (callID, userID, promoted_at) VALUES (?, ?, ?)');
				$q->execute(array($id, $user, $now));
			}

			/* SmartStaff's own two never say when its database refused, so look. */
			$held = goat_cp_places($pdo, $user);
			$q    = $pdo->prepare('SELECT COUNT(*) FROM calendars WHERE `call` = ? AND `user` = ?');
			$q->execute($me);
			$cal  = (int) $q->fetchColumn();

			if ((isset($held[$id]) ? $held[$id] : null) !== $to || ($to === 5 && $cal !== 1) || ($to !== 5 && $move !== 'reoffer' && $cal !== 0))
				throw new PDOException('not as written');
		}

		if ($to === 5)
			goat_callout_close_if_full(array_keys($was));

		$answer = json_encode($head + array('saved' => true, 'calls' => goat_cp_calls($pdo, $was, $to, $info, array())) + ($again ? array('repeat' => true) : array()));
	}
	catch (PDOException $e)
	{
		error_log('ops-call-person: user ' . $user . ', ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $answer;

?>
