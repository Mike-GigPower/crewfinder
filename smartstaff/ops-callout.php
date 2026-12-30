<?php

	/*
	/* Calls out the backups on a call, and closes a call-out, for the web GOAT's server.
	/* Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-crew-on-a-call.
	/*
	/* The same as open-callout.php and close-callout.php, which are for a signed-in
	/* admin on the desktop: every backup who also holds each call that comes with this
	/* one gets an open offer again, there and here. First to accept gets the place;
	/* whoever is left goes back to backup when it fills, starts or is closed.
	/*
	/* POST {"action": "plan", "call_id": 1}   CHANGES NOTHING
	/* 200 {"ok":true,"call":{"id":1,"name":"...","booking":"...","venue":"...","start":"2027-01-13T08:00:00","end":"...","required":4,"confirmed":3},
	/*      "places":1,"ask":[{"user_id":2,"name":"..."}],"skip":[{"user_id":3,"name":"...","reason":"not on Load Out"}],
	/*      "comes_with":[{"id":5,"name":"...","required":4,"confirmed":4}],
	/*      "open":null or {"id":7,"at":"2027-01-12T16:00:00","asked":5,"waiting":["..."]},
	/*      "refused":null or {"code":"...","error":"..."}}   about opening one now
	/* POST {"action": "open", "call_id": 1, "with": [2]}   "with" is every user_id in the plan's "ask"
	/* 200 {"ok":true,"saved":true,"callout_id":7,"call":{...},"asked":[{"user_id":2,"name":"..."}]}
	/* POST {"action": "close", "call_id": 1, "with": []}
	/* 200 {"ok":true,"saved":true,"back":3}   how many went back to backup; 0 if none was open
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 closed | cancelled | locked | invoiced | paid | started | open | full | nobody | busy | changed
	/* 500 without "saved": some may have been asked. SENDING THE SAME REQUEST AGAIN finishes it.
	/*
	/* Unlike open-callout.php: a call that comes with this but is stood down is ignored,
	/* and the member row is written before the place changes, so that nobody can be left
	/* on an offer that no close would take back.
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

	function goat_co_confirmed($pdo, $id)
	{
		return (int) $pdo->query('SELECT COUNT(*) FROM call_crew_map WHERE status = 5 AND callID = ' . (int) $id)->fetchColumn();
	}

	function goat_co_open($pdo, $id)
	{
		return $pdo->query('SELECT id, opened_at FROM call_callout WHERE callID = ' . (int) $id . ' AND closed_at IS NULL ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
	}

	/*
	/* array('ask' => user => ids of the calls to reopen, this one last, 'names' => user => name,
	/*       'skip' => rows, 'down' => the calls that come with this one)
	*/
	function goat_co_people($pdo, $call)
	{
		$down = array();

		foreach (goat_cc_links($pdo, array($call), true) as $l)
			if ($l[1] !== $call && !in_array($l[1], $down, true))
				$down[] = $l[1];

		$down = goat_cc_calls($pdo, $down);
		$out  = array('ask' => array(), 'names' => array(), 'skip' => array(), 'down' => $down);
		$q    = $pdo->query('SELECT DISTINCT m.userID, u.firstname, u.lastname FROM call_crew_map m LEFT JOIN users u ON u.id = m.userID
		                      WHERE m.callID = ' . (int) $call . ' AND m.status = 7 ORDER BY u.lastname, u.firstname, m.userID');

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $u)
			$out['names'][(int) $u['userID']] = goat_cc_plain($u['firstname'] . ' ' . $u['lastname']);

		if (count($out['names']) === 0)
			return $out;

		$held = goat_cc_places($pdo, array_keys($out['names']), array_merge(array($call), array_keys($down)));

		foreach ($out['names'] as $user => $name)
		{
			$why   = array();
			$reset = array();

			if ($held[$user][$call] !== 7)   /* two rows, and the other one holds the place */
				continue;

			foreach ($down as $id => $c)
			{
				$st = isset($held[$user][$id]) ? $held[$user][$id] : null;

				if ($st === 7)
					$reset[] = $id;
				else if ($st !== 5)
					$why[] = ($st === null ? 'not on ' : 'not booked on ') . goat_cc_plain($c['call_name']);
			}

			if (count($why) > 0)
				$out['skip'][] = array('user_id' => $user, 'name' => $name, 'reason' => implode('; ', $why));
			else
				$out['ask'][$user] = array_merge($reset, array($call));
		}

		return $out;
	}

	/* Why one can't be opened now, or null. */
	function goat_co_refusal($c, $open, $confirmed, $people)
	{
		$words = goat_cc_words();

		if ($c['blocked'] !== '')
			return array($c['blocked'], $words[$c['blocked']]);
		if ($c['past'])
			return array('started', 'This call has started');
		if ($open !== false)
			return array('open', 'The backups are already being asked');
		if ($confirmed >= (int) $c['required'])
			return array('full', 'This call is full');
		if (count($people['ask']) === 0)
			return array('nobody', 'There are no backups to ask');

		foreach ($people['down'] as $d)
			if ($d['blocked'] !== '')
				return array($d['blocked'], goat_cc_plain($d['call_name']) . ': ' . $words[$d['blocked']]);

		return null;
	}

	function goat_co_call($pdo, $id, $c)
	{
		return array('id' => $id, 'name' => goat_cc_plain($c['call_name']), 'booking' => goat_cc_plain($c['booking']), 'venue' => goat_cc_plain($c['venue']),
		             'start' => str_replace(' ', 'T', $c['from']), 'end' => str_replace(' ', 'T', $c['to']), 'required' => (int) $c['required'], 'confirmed' => goat_co_confirmed($pdo, $id));
	}

	/* Those in this call-out who are still waiting to answer on this call: user => name. */
	function goat_co_waiting($pdo, $calloutID, $call)
	{
		$q = $pdo->prepare('SELECT DISTINCT cm.userID, u.firstname, u.lastname FROM call_callout_member cm
		                      JOIN call_crew_map m ON m.callID = cm.callID AND m.userID = cm.userID AND m.status = 1 LEFT JOIN users u ON u.id = cm.userID
		                     WHERE cm.callout_id = ? AND cm.callID = ? ORDER BY u.lastname, u.firstname, cm.userID');
		$q->execute(array($calloutID, $call));
		$out = array();

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $u)
			$out[(int) $u['userID']] = goat_cc_plain($u['firstname'] . ' ' . $u['lastname']);

		return $out;
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = isset($body['action']) ? $body['action'] : '';
	$call   = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
	$with   = $action === 'plan' ? array() : goat_cc_ids(isset($body['with']) ? $body['with'] : null, 300, $action === 'open' ? 1 : 0);

	if (!in_array($action, array('plan', 'open', 'close'), true) || $call <= 0 || $with === null || ($action === 'close' && count($with) > 0)
	    || count($body) !== ($action === 'plan' ? 2 : 3))
		goat_ops_refuse(400, 'body', 'action, call_id, and to change anything with, required');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_co_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	try
	{
		$info = goat_cc_calls($pdo, array($call));

		if (!isset($info[$call]))
			goat_ops_refuse(404, 'missing', 'Call not found');

		/* ---- plan ---- */

		if ($action === 'plan')
		{
			$c      = goat_co_call($pdo, $call, $info[$call]);
			$people = goat_co_people($pdo, $call);
			$open   = goat_co_open($pdo, $call);
			$no     = goat_co_refusal($info[$call], $open, $c['confirmed'], $people);
			$ask    = array();
			$comes  = array();
			$now    = null;

			foreach ($people['ask'] as $user => $x)
				$ask[] = array('user_id' => $user, 'name' => $people['names'][$user]);
			foreach ($people['down'] as $id => $d)
				$comes[] = array('id' => $id, 'name' => goat_cc_plain($d['call_name']), 'required' => (int) $d['required'], 'confirmed' => goat_co_confirmed($pdo, $id));

			if ($open !== false)
			{
				$q = $pdo->prepare('SELECT COUNT(DISTINCT userID) FROM call_callout_member WHERE callout_id = ? AND callID = ?');
				$q->execute(array($open['id'], $call));
				$now = array('id' => (int) $open['id'], 'at' => date('Y-m-d\TH:i:s', (int) $open['opened_at']), 'asked' => (int) $q->fetchColumn(),
				             'waiting' => array_values(goat_co_waiting($pdo, (int) $open['id'], $call)));
			}

			$out = json_encode(array('ok' => true, 'call' => $c, 'places' => max(0, $c['required'] - $c['confirmed']), 'ask' => $ask, 'skip' => $people['skip'],
			                         'comes_with' => $comes, 'open' => $now, 'refused' => $no === null ? null : array('code' => $no[0], 'error' => $no[1])));

			if ($out === false)
				goat_ops_refuse(500, 'names', 'SmartStaff\'s names could not be read');

			die($out);
		}

		/* ---- open and close: locks, then everything read again ---- */

		$log   = 'callout.' . $action;
		$after = json_encode(array('with' => $with));
		$got   = goat_cc_lock($pdo, $info);
		$seen  = goat_ops_seen($pdo, $caller, $log, $call, $after);
		$got   = goat_capacity_lock(5) && $got;

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		$again = ($seen !== null);

		if (!$got)
			goat_co_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$info = goat_cc_calls($pdo, array($call));
		$open = goat_co_open($pdo, $call);
		$was  = array();

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = json_decode((string) $q->fetchColumn(), true);
		}

		if ($action === 'close')
		{
			if ($again && $seen['state'] === 'done')
				die(json_encode(array('ok' => true, 'saved' => true, 'back' => 0, 'repeat' => true)));
			if ($open === false && !$again)
				die(json_encode(array('ok' => true, 'saved' => true, 'back' => 0)));
			if ($again && $open !== false && (int) $open['id'] !== $was['callout'])
				goat_co_refuse(409, 'changed', 'Another call-out has been opened since');
			if (!$again)
				goat_ops_log_start($pdo, $caller, $log, $call, json_encode(array('callout' => (int) $open['id'])), $after);
		}
		else if ($again && $seen['state'] === 'done')
		{
			/* Only those still waiting: whom to tell. */
			$ask = array();

			foreach ($open === false || (int) $open['opened_at'] !== $was['at'] ? array() : goat_co_waiting($pdo, (int) $open['id'], $call) as $user => $name)
				$ask[] = array('user_id' => $user, 'name' => $name);

			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true, 'callout_id' => $open === false ? 0 : (int) $open['id'],
			                      'call' => goat_co_call($pdo, $call, $info[$call]), 'asked' => $ask)));
		}
		else if ($again)
		{
			/* Go on with it only while it is still this one, or none was opened yet. */
			$mine = ($open !== false && (int) $open['opened_at'] === $was['at']);

			if ($open !== false && !$mine)
				goat_co_refuse(409, 'changed', 'Another call-out has been opened since');
			if ($info[$call]['blocked'] !== '' || $info[$call]['past'] || goat_co_confirmed($pdo, $call) >= (int) $info[$call]['required'])
				goat_co_refuse(409, 'changed', 'This call has changed meanwhile');

			$q = $pdo->prepare('SELECT COUNT(*) FROM call_callout WHERE callID = ? AND opened_at = ? AND closed_at IS NOT NULL');
			$q->execute(array($call, $was['at']));

			if ((int) $q->fetchColumn() > 0)
				goat_co_refuse(409, 'changed', 'This call-out has been closed since');
		}
		else
		{
			$people = goat_co_people($pdo, $call);
			$no     = goat_co_refusal($info[$call], $open, goat_co_confirmed($pdo, $call), $people);

			if ($no !== null)
				goat_ops_refuse(409, $no[0], $no[1]);

			$ids = array_keys($people['ask']);
			sort($ids);

			if ($ids !== $with)
				goat_ops_refuse(409, 'changed', 'The backups have changed. Look again');

			$was = array('at' => time(), 'ask' => array());

			foreach ($people['ask'] as $user => $calls)
				$was['ask'][] = array($user, $calls);

			goat_ops_log_start($pdo, $caller, $log, $call, json_encode($was), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-callout: before saving, ' . $e->getCode());

		if ($action !== 'plan' && ((string) $e->getCode() === '23000' || $again))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if ($action === 'close')
		{
			$r = ($open === false) ? array('reverted' => 0) : goat_callout_close((int) $open['id'], 'ops');

			if ($r === false)
				throw new PDOException('close refused');

			$answer = json_encode(array('ok' => true, 'saved' => true, 'back' => (int) $r['reverted']) + ($again ? array('repeat' => true) : array()));
		}
		else
		{
			if ($open === false)
			{
				$q = $pdo->prepare('INSERT INTO call_callout (callID, opened_by, opened_at, places) VALUES (?, ?, ?, ?)');
				$q->execute(array($call, $caller['user'], $was['at'], (int) $info[$call]['required'] - goat_co_confirmed($pdo, $call)));
				$open = goat_co_open($pdo, $call);
			}

			$id     = (int) $open['id'];
			$member = $pdo->prepare('INSERT IGNORE INTO call_callout_member (callout_id, callID, userID) VALUES (?, ?, ?)');
			$reset  = $pdo->prepare('UPDATE call_crew_map SET status = 1 WHERE callID = ? AND userID = ? AND status = 7');

			/* This call last for each person, so nobody can accept it before the ones that come with it. */
			foreach ($was['ask'] as $a)
				foreach ($a[1] as $c)
				{
					$member->execute(array($id, $c, $a[0]));
					$reset->execute(array($c, $a[0]));
				}

			$ask = array();

			foreach (goat_co_waiting($pdo, $id, $call) as $user => $name)
				$ask[] = array('user_id' => $user, 'name' => $name);

			if (count($ask) !== count($was['ask']) && !$again)
				throw new PDOException('not as written');

			$answer = json_encode(array('ok' => true, 'saved' => true, 'callout_id' => $id, 'call' => goat_co_call($pdo, $call, $info[$call]), 'asked' => $ask)
			                      + ($again ? array('repeat' => true) : array()));
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-callout: call ' . $call . ', ' . ($e->getCode() ? $e->getCode() : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $answer;

?>
