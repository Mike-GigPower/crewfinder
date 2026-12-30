<?php

	/*
	/* Who is Crew Boss and who is Team Lead on a call, for the web GOAT's server: reads it,
	/* and changes it for one person. Read ops-write-lib.php first.
	/* GOAT 27 project doc: DESIGN-web-crew-boss.
	/*
	/*   crew_boss  call_crew_map.is_crew_boss. Any number on a call. Crew see their number
	/*              first, and they send the call's times.
	/*   team_lead  call_crew_map.is_call_boss, whatever its name says. One on a call, or
	/*              several when it has a Crew Boss ("D17" in supervision-graph.php).
	/*
	/* POST {"action": "read", "booking_id": 9, "call_id": 1}   CHANGES NOTHING
	/* 200 {"ok":true,"by":"crew_boss","senders":["..."],"from_call":null or "...","ticked":true,
	/*      "marked":[{"user_id":2,"name":"...","crew_boss":true,"team_lead":false}]}
	/*   by         goat_call_tiers(): crew_boss | team_lead | self | ops
	/*   senders    who sends the call's times. Empty for self and ops
	/*   from_call  the linked Crew Boss call they're on, when it's a link that counts
	/*   ticked     false: a Crew Boss call with nobody chosen, so everybody on it may send them
	/*   marked     everybody with a mark on this call, wherever they stand on it now
	/*
	/* POST {"action": "plan", "booking_id": 9, "call_id": 1, "user_id": 2, "mark": "team_lead", "on": true}   CHANGES NOTHING
	/* 200 the same, and {"user_id":2,"name":"...","mark":"team_lead","on":true,"seen":"...",
	/*      "end":"2027-01-13T12:00:00","instead":["..."],"beside":["..."],"refused":null or {"code":"...","error":"..."}}
	/*   instead    Team Leads who stop being one, because there can only be one here
	/*   beside     the others who have this mark, and keep it
	/*
	/* POST the same with "action": "save" and the plan's "seen"
	/* 200 {"ok":true,"saved":true,"user_id":2,"crew_boss_grade":20,"calls":[{the call, as ops-call-person.php gives it}]}
	/*   crew_boss_grade   SmartStaff's "Crew Boss" pay grade, for the web GOAT's pricing record.
	/*                     NOBODY'S PAY GRADE IS CHANGED HERE.
	/*   "repeat":true     this request number was already saved. calls is empty if it's no longer so.
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing (or on another booking) | crew   409 state | waiting | same | leads | grade | placeholder | changed | busy
	/*   | closed | cancelled | locked | invoiced | paid
	/* 500 without "saved": some of it may be done. SENDING THE SAME REQUEST AGAIN finishes it.
	/*
	/* The same rules as set-crew-boss.php and set-team-lead.php, and writes what they and
	/* SmartStaff's own "makeboss" write. Different: refused once the call is locked, invoiced
	/* or paid, and moving the Team Lead checks the person is confirmed.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('callout.php');
	include_once('supervision-graph.php');
	include_once('ops-call-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* Every place on the call with its marks: user_id, name, status, crew_boss, team_lead, waiting. */
	function goat_cb_rows($pdo, $call)
	{
		$q = $pdo->prepare('SELECT m.userID, m.status, m.is_crew_boss, m.is_call_boss, u.firstname, u.lastname, a.id AS waiting
		                      FROM call_crew_map m LEFT JOIN users u ON u.id = m.userID
		                      LEFT JOIN call_promo_ack a ON a.callID = m.callID AND a.userID = m.userID AND a.acked_at IS NULL
		                     WHERE m.callID = ? ORDER BY u.lastname, u.firstname, m.userID, m.crewmapID');
		$q->execute(array($call));
		$out = array();

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
			$out[] = array('user_id' => (int) $r['userID'], 'name' => goat_cc_plain($r['firstname'] . ' ' . $r['lastname']), 'status' => (int) $r['status'],
			               'crew_boss' => (int) $r['is_crew_boss'] === 1, 'team_lead' => (int) $r['is_call_boss'] === 1, 'waiting' => $r['waiting'] !== null);

		return $out;
	}

	/* The call's tier. Throws when it can't be read. */
	function goat_cb_tier($call)
	{
		$t = goat_call_tier($call);

		if (!$t['ok'] || $t['tier'] === null)
			throw new PDOException('tier');

		return $t['tier'];
	}

	/* What "read" answers. */
	function goat_cb_now($pdo, $rows, $tier)
	{
		$names = array();
		$ids   = $tier['entry_user_ids'];

		if (count($ids) > 0)
			foreach ($pdo->query('SELECT firstname, lastname FROM users WHERE id IN (' . implode(',', $ids) . ') ORDER BY lastname, firstname, id')->fetchAll(PDO::FETCH_ASSOC) as $u)
				$names[] = goat_cc_plain($u['firstname'] . ' ' . $u['lastname']);

		$from   = goat_cc_calls($pdo, $tier['supervised_by'] > 0 ? array((int) $tier['supervised_by']) : array());
		$marked = array();

		foreach ($rows as $r)
			if ($r['crew_boss'] || $r['team_lead'])
			{
				$was = isset($marked[$r['user_id']]) ? $marked[$r['user_id']] : array('crew_boss' => false, 'team_lead' => false);
				$marked[$r['user_id']] = array('user_id' => $r['user_id'], 'name' => $r['name'], 'crew_boss' => $r['crew_boss'] || $was['crew_boss'], 'team_lead' => $r['team_lead'] || $was['team_lead']);
			}

		$call = reset($from);

		return array('ok' => true, 'by' => $tier['tier'], 'senders' => $names, 'from_call' => $call === false ? null : goat_cc_plain($call['call_name']),
		             'ticked' => !in_array('crew_boss_call_nobody_ticked', $tier['flags'], true), 'marked' => array_values($marked));
	}

	/*
	/* What the change would do: array('instead' => names, 'clear' => user_ids,
	/* 'beside' => names, 'refused' => null or array(code, message)). clear also holds those
	/* who aren't confirmed: an old tick would count again if they were.
	*/
	function goat_cb_change($pdo, $info, $rows, $tier, $user, $mark, $on)
	{
		$words   = goat_cc_words();
		$booked  = false;
		$waiting = false;
		$here    = false;
		$has     = false;   /* the mark, on any row */
		$counts  = false;   /* the mark, where it means something */
		$leads   = array();
		$ticked  = array();   /* everybody else with a Team Lead tick, wherever they stand */
		$beside  = array();
		$bosses  = 0;

		foreach ($rows as $r)
		{
			if ($r['user_id'] === $user)
			{
				$here    = true;
				$booked  = $booked || $r['status'] === 5;
				$waiting = $waiting || $r['waiting'];
				$has     = $has || $r[$mark];
				$counts  = $counts || ($r[$mark] && $r['status'] === 5);
			}
			else if ($r['status'] === 5)
			{
				if ($r[$mark])
					$beside[$r['user_id']] = $r['name'];
				if ($r['crew_boss'] && !$r['waiting'])
					$bosses++;
			}

			if ($r['user_id'] !== $user && $r['team_lead'])
				$ticked[$r['user_id']] = true;
			if ($r['status'] === 5 && $r['team_lead'])
				$leads[$r['user_id']] = $r['name'];
		}

		$only = ($mark === 'team_lead' && $on && !goat_tier_has_crew_boss($tier));   /* there can be one */
		$no   = null;

		if ($info['blocked'] !== '')
			$no = array($info['blocked'], $words[$info['blocked']]);
		else if (!$here)
			$no = array('state', 'They aren\'t on this call any more');
		else if ($on && $user === GOAT_OPS_PLACEHOLDER)
			$no = array('placeholder', 'Casper is a placeholder, not a person');
		else if ($on && !$booked)
			$no = array('state', 'They aren\'t confirmed on this call');
		else if ($on && $waiting)
			$no = array('waiting', 'They haven\'t accepted their promotion yet');
		else if ($on ? $counts : !$has)
			$no = array('same', $on ? 'They already are' : 'They aren\'t any more');
		else if ($mark === 'crew_boss' && !$on && $counts && !$waiting && $bosses === 0 && (int) $tier['supervised_by'] === 0 && count($leads) > 1)
			$no = array('leads', 'Without a Crew Boss the call can only have one Team Lead, and it has ' . count($leads) . ': ' . implode(', ', $leads) . '. Take the others off first');
		else if ($mark === 'crew_boss' && $on && goat_cb_grade($pdo) === null)
			$no = array('grade', 'SmartStaff doesn\'t have exactly one "Crew Boss" pay grade');

		$beside = array_values($beside);

		return array('instead' => $only ? $beside : array(), 'clear' => $only ? array_keys($ticked) : array(), 'beside' => $only ? array() : $beside, 'refused' => $no);
	}

	/* By its name, as the desktop finds it. null: none, or more than one. */
	function goat_cb_grade($pdo)
	{
		$ids = $pdo->query("SELECT id FROM paygrades WHERE LOWER(TRIM(day_desc)) = 'crew boss'")->fetchAll(PDO::FETCH_COLUMN);

		return count($ids) === 1 ? (int) $ids[0] : null;
	}

	function goat_cb_put($pdo, $call, $user, $mark, $on)
	{
		/* Team Lead is a binary(50): '1' and '0' as text, as "makeboss" writes them. */
		$set = $mark === 'crew_boss' ? 'is_crew_boss = ' . ($on ? 1 : 0) : "is_call_boss = '" . ($on ? 1 : 0) . "'";
		$q   = $pdo->prepare('UPDATE call_crew_map SET ' . $set . ' WHERE callID = ? AND userID = ?' . ($on ? ' AND status = 5' : ''));
		$q->execute(array($call, $user));
	}

	function goat_cb_has($rows, $user, $mark)
	{
		foreach ($rows as $r)
			if ($r['user_id'] === $user && $r[$mark])
				return true;

		return false;
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = (isset($body['action']) && in_array($body['action'], array('read', 'plan', 'save'), true)) ? $body['action'] : '';
	$call   = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
	$job    = (isset($body['booking_id']) && is_int($body['booking_id'])) ? $body['booking_id'] : 0;
	$user   = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
	$mark   = (isset($body['mark']) && in_array($body['mark'], array('crew_boss', 'team_lead'), true)) ? $body['mark'] : '';
	$on     = isset($body['on']) ? $body['on'] : null;
	$seen   = (isset($body['seen']) && is_string($body['seen']) && preg_match('/^[0-9a-f]{64}\z/', $body['seen'])) ? $body['seen'] : '';
	$fields = array('read' => 3, 'plan' => 6, 'save' => 7);

	if ($action === '' || $call <= 0 || $job <= 0 || count($body) !== $fields[$action] || ($action !== 'read' && ($user <= 0 || $mark === '' || !is_bool($on))) || ($action === 'save' && $seen === ''))
		goat_ops_refuse(400, 'body', 'action, booking_id, call_id, then user_id, mark and on, and to save seen, required');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_cb_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	try
	{
		$calls = goat_cc_calls($pdo, array($call));

		if (count($calls) !== 1 || (int) $calls[$call]['bookingID'] !== $job)
			goat_ops_refuse(404, 'missing', 'Call not found');

		if ($action === 'read')
			die(json_encode(goat_cb_now($pdo, goat_cb_rows($pdo, $call), goat_cb_tier($call))));

		$q = $pdo->prepare('SELECT firstname, lastname FROM users WHERE id = ? AND usergroupID = 3');
		$q->execute(array($user));
		$u = $q->fetch(PDO::FETCH_ASSOC);

		if ($u === false)
			goat_ops_refuse(404, 'crew', 'Crew member not found');

		$head = array('user_id' => $user, 'name' => goat_cc_plain($u['firstname'] . ' ' . $u['lastname']), 'mark' => $mark, 'on' => $on);

		/* ---- save: locks first, then everything read again ---- */

		$old = null;

		if ($action === 'save')
		{
			$log   = 'mark.' . $mark . ($on ? '.on' : '.off');
			$after = json_encode(array('booking' => $job, 'call' => $call, 'seen' => $seen));
			$got   = goat_cc_lock($pdo, $calls);
			$old   = goat_ops_seen($pdo, $caller, $log, $user, $after);
			$got   = goat_capacity_lock(5) && $got;
			$again = ($old !== null);

			if (!$got)
				goat_cb_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

			$calls = goat_cc_calls($pdo, array($call));
		}

		$rows = goat_cb_rows($pdo, $call);
		$tier = goat_cb_tier($call);
		$look = goat_cb_change($pdo, $calls[$call], $rows, $tier, $user, $mark, $on);
		$now  = hash('sha256', json_encode(array($rows, $tier['tier'], $tier['entry_user_ids'], (int) $tier['supervised_by'], $calls[$call]['call_name'], $user, $mark, $on)));

		if ($action === 'plan')
		{
			$out = json_encode(goat_cb_now($pdo, $rows, $tier) + $head + array('seen' => $now, 'end' => str_replace(' ', 'T', $calls[$call]['to']), 'instead' => $look['instead'], 'beside' => $look['beside'],
			                   'refused' => $look['refused'] === null ? null : array('code' => $look['refused'][0], 'error' => $look['refused'][1])));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}

		$c      = $calls[$call];
		$grade  = goat_cb_grade($pdo);
		$answer = array('ok' => true, 'saved' => true) + $head + ($grade === null ? array() : array('crew_boss_grade' => $grade))
		        + array('calls' => array(array('id' => $call, 'name' => goat_cc_plain($c['call_name']), 'booking' => goat_cc_plain($c['booking']), 'venue' => goat_cc_plain($c['venue']),
		                                       'start' => str_replace(' ', 'T', $c['from']), 'end' => str_replace(' ', 'T', $c['to']))));

		if ($again && $old['state'] === 'done')
			die(json_encode(array('repeat' => true) + (goat_cb_has($rows, $user, $mark) === $on ? $answer : array_merge($answer, array('calls' => array())))));

		if ($look['refused'] !== null && !($again && $look['refused'][0] === 'same'))
			goat_cb_refuse(409, $look['refused'][0], $look['refused'][1]);

		$clear = $look['clear'];

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$before = json_decode((string) $q->fetchColumn(), true);
			$clear  = $before['clear'];
		}
		else
		{
			if ($now !== $seen)
				goat_ops_refuse(409, 'changed', 'Somebody changed this call since you looked');

			$marks = array();

			foreach ($rows as $r)
				if ($r['crew_boss'] || $r['team_lead'])
					$marks[] = array($r['user_id'], $r['crew_boss'] ? 1 : 0, $r['team_lead'] ? 1 : 0);

			goat_ops_log_start($pdo, $caller, $log, $user, json_encode(array('marks' => $marks, 'clear' => $clear)), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-boss: before saving, ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));

		if ($action === 'save' && ((string) $e->getCode() === '23000' || $again))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		/* The new one first: stopping part way leaves two Team Leads, which is flagged, not none. */
		goat_cb_put($pdo, $call, $user, $mark, $on);

		foreach ($clear as $id)
			goat_cb_put($pdo, $call, (int) $id, 'team_lead', false);

		$rows = goat_cb_rows($pdo, $call);

		if (goat_cb_has($rows, $user, $mark) !== $on)
			throw new PDOException('not as written');

		foreach ($clear as $id)
			if (goat_cb_has($rows, (int) $id, 'team_lead'))
				throw new PDOException('not as written');
	}
	catch (PDOException $e)
	{
		error_log('ops-call-boss: user ' . $user . ', ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode($answer + ($again ? array('repeat' => true) : array()));

?>
