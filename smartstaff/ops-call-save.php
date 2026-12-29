<?php

	/*
	/* Adds a call to a booking, or changes one, for the web GOAT's server. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-add-edit-call.
	/*
	/* POST {"action": "add", "booking_id": 12380,
	/*       "call": {"name": "Load in", "date": "2027-01-13", "time": "08:00",
	/*                "hours": 4, "crew": 6, "notes": "",
	/*                "pubhol": false, "pubhol_tomorrow": false}}      all eight, no other
	/* POST {"action": "edit", "call_id": 40446, "changes": {
	/*        "time": {"from": "08:00:00", "to": "09:30"},
	/*        "date": {"from": 1799758800, "to": "2027-01-14"}}}
	/*   ONLY the fields that were changed. from: as ops-booking-search.php's kind
	/*   "call" gave it, untouched.
	/*
	/* 200 {"ok":true,"saved":true,"call_id":1,"booking_id":2}, and after an edit also
	/*     "timing": true|false   the date, start or hours changed
	/*     "name", "start", "end", "told": {"reconfirm": [ids], "standby": [ids], "info": [ids]}
	/*                            who the caller should now notify, as update-call.php
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 closed | cancelled | locked | invoiced | paid | started | busy | changed
	/*   422 name | date | time | number | line | characters | long | past
	/*   500 failed: a new call was stored wrongly and was taken out again
	/* 500 without "saved": it may have been saved. SENDING THE SAME REQUEST AGAIN
	/*     finishes an edit that stopped part way: every crew step is safe to repeat.
	/*
	/* WHEN THE TIME CHANGES, the crew steps are update-call.php's; change both or
	/* neither. Everyone on the call gets their calendar entry rewritten, by
	/* SmartStaff's own addToCalendar(). Confirmed and backup crew get a row in
	/* call_change_ack, which keeps the time they last agreed to (INSERT IGNORE).
	/* It differs from update-call.php in two ways: the calendar is left alone when
	/* neither the time nor the name changed, and a call that has started keeps its
	/* date, start and hours.
	/*
	/* NEVER WRITES call_locked: that starts SmartStaff's accounting. No notification
	/* is sent from here. Nobody's status or pay grade changes.
	/*
	/* Bound values, never $db->sc(): that would store "007" as "7".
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

	/* name sent => column, kind. The order is the log's. */
	$fields = array(
		'name'            => array('call_name',          'text'),
		'date'            => array('start_date',         'date'),
		'time'            => array('start_time',         'time'),
		'hours'           => array('est_length',         'number'),
		'crew'            => array('required',           'whole'),
		'notes'           => array('notes',              'text'),
		'pubhol'          => array('is_pubhol',          'tick'),
		'pubhol_tomorrow' => array('is_pubhol_tomorrow', 'tick')
	);

	/* The value to store, or the request ends. */
	function goat_cs_new($name, $kind, $v)
	{
		if (($kind === 'text' && (!is_string($v) || strpos($v, "\0") !== false))
		    || ($kind === 'number' && !is_int($v) && !is_float($v))
		    || ($kind === 'whole' && !is_int($v)) || ($kind === 'tick' && !is_bool($v)))
			goat_ops_refuse(400, 'body', 'Wrong kind of value for ' . $name);

		if ($name === 'name' && trim($v) === '')
			goat_ops_refuse(422, 'name', 'A call needs a name');
		if ($name === 'name' && preg_match('/[\r\n\t]/', $v))
			goat_ops_refuse(422, 'line', 'The name must be a single line');
		if ($name === 'hours' && ($v < 0 || $v > 99))
			goat_ops_refuse(422, 'number', 'The hours are out of range');
		if ($name === 'crew' && ($v < 0 || $v > 999))
			goat_ops_refuse(422, 'number', 'The crew number is out of range');

		if ($kind === 'date')
		{
			$day = goat_ops_date($v);

			if ($day === null)
				goat_ops_refuse(422, 'date', 'The call needs a real date');

			return $day;
		}
		if ($kind === 'time')
		{
			if (!is_string($v) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]\z/', $v))
				goat_ops_refuse(422, 'time', 'The call needs a 24-hour start time');

			return $v . ':00';
		}

		return ($kind === 'number') ? round((float) $v, 2) : (($kind === 'tick') ? ($v ? '1' : '0') : $v);
	}

	/* A stored or sent value in the form it is compared in. */
	function goat_cs_plain($kind, $v)
	{
		if ($kind === 'number')
			return round((float) $v, 2);
		if ($kind === 'date' || $kind === 'whole')
			return (int) $v;
		if ($kind === 'tick')
			return ($v === true || (string) $v === '1') ? '1' : '0';

		return (string) $v;
	}

	function goat_cs_call($pdo, $callID)
	{
		$q = $pdo->prepare('SELECT * FROM calls WHERE id = ?');
		$q->execute(array($callID));

		return $q->fetch(PDO::FETCH_ASSOC);
	}

	/* Does the stored call hold these values (name sent => value)? */
	function goat_cs_holds($row, $want, $fields)
	{
		if ($row === false)
			return false;

		foreach ($want as $name => $v)
			if (goat_cs_plain($fields[$name][1], $row[$fields[$name][0]]) !== goat_cs_plain($fields[$name][1], $v))
				return false;

		return true;
	}

	/* The instant a call starts. */
	function goat_cs_start($day, $time)
	{
		return strtotime(date('Y-m-d', (int) $day) . ' ' . $time);
	}

	/* The calendar steps and the "please accept the new time" rows. Safe to repeat. */
	function goat_cs_crew($pdo, $sss, $callID, $call, $was)
	{
		$q = $pdo->prepare('SELECT DISTINCT userID, status FROM call_crew_map WHERE callID = ? AND userID > 0');
		$q->execute(array($callID));
		$crew = $q->fetchAll(PDO::FETCH_ASSOC);

		foreach ($crew as $c)
			$sss->addToCalendar($callID, (int) $c['userID']);

		if ($was !== null)
		{
			$q = $pdo->prepare('INSERT IGNORE INTO call_change_ack
			                      (callID, userID, prev_start_date, prev_start_time, prev_est_length, changed_at)
			                    VALUES (?, ?, ?, ?, ?, ?)');

			foreach ($crew as $c)
				if ((int) $c['status'] === 5 || (int) $c['status'] === 7)
					$q->execute(array($callID, (int) $c['userID'], $was['date'], $was['time'], $was['hours'], time()));
		}

		/* addToCalendar() doesn't say when it fails, so look. Same sums as its own. */
		$time = strtotime('1970-01-01 ' . $call['start_time'] . ' UTC');
		$at   = array();

		foreach (array(0, (int) round($call['est_length'] * 3600)) as $add)
			$at[] = gmdate('Y-m-d H:i:s', strtotime(date('Y-m-d H:i:s', (int) $call['start_date'] + $add) . ' UTC') + $time);

		$q = $pdo->prepare('SELECT COUNT(DISTINCT m.userID) FROM call_crew_map m
		                     WHERE m.callID = ? AND m.userID > 0
		                       AND NOT EXISTS (SELECT 1 FROM calendars k WHERE k.`call` = m.callID AND k.`user` = m.userID
		                                          AND k.type = 2 AND k.start = ? AND k.end = ?)');
		$q->execute(array($callID, $at[0], $at[1]));

		if ((int) $q->fetchColumn() !== 0)
			throw new PDOException('calendar not written');
	}

	/* What the caller needs to tell people. Read from what is stored, so that a
	/* repeat gives the same answer. Anyone who has answered already is left out. */
	function goat_cs_answer($pdo, $callID, $timing, $repeat)
	{
		$call = goat_cs_call($pdo, $callID);
		$out  = array('ok' => true, 'saved' => true, 'call_id' => $callID, 'booking_id' => (int) $call['bookingID'],
		              'timing' => $timing);

		if ($repeat)
			$out['repeat'] = true;

		if ($timing)
		{
			$told  = array('reconfirm' => array(), 'standby' => array(), 'info' => array());
			$start = goat_cs_start($call['start_date'], $call['start_time']);
			$q     = $pdo->prepare('SELECT DISTINCT m.userID, m.status, a.id AS ack FROM call_crew_map m
			                          LEFT JOIN call_change_ack a ON a.callID = m.callID AND a.userID = m.userID
			                         WHERE m.callID = ? AND m.userID > 0 AND m.userID <> ' . GOAT_OPS_PLACEHOLDER . '
			                          AND m.status IN (0, 1, 5, 7) ORDER BY m.userID');
			$q->execute(array($callID));

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c)
			{
				$st = (int) $c['status'];

				if ($st < 5)
					$told['info'][] = (int) $c['userID'];
				else if ($c['ack'] !== null)
					$told[$st === 5 ? 'reconfirm' : 'standby'][] = (int) $c['userID'];
			}

			$out['name']  = trim(html_entity_decode((string) $call['call_name'], ENT_QUOTES, 'UTF-8'));
			$out['start'] = date('Y-m-d\TH:i:s', $start);
			$out['end']   = date('Y-m-d\TH:i:s', $start + (int) round($call['est_length'] * 3600));
			$out['told']  = $told;
		}

		return json_encode($out);
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$adding = isset($body['action']) && $body['action'] === 'add';
	$idName = $adding ? 'booking_id' : 'call_id';
	$sent   = $adding ? 'call' : 'changes';

	if (count($body) !== 3 || (!$adding && (!isset($body['action']) || $body['action'] !== 'edit'))
	    || !isset($body[$idName]) || !is_int($body[$idName]) || $body[$idName] <= 0
	    || !isset($body[$sent]) || !is_array($body[$sent]) || count($body[$sent]) < 1
	    || count(array_diff_key($body[$sent], $fields)) > 0 || ($adding && count($body[$sent]) !== count($fields)))
		goat_ops_refuse(400, 'body', 'action, ' . $idName . ' and ' . $sent . ' required');

	$sent = $body[$sent];
	$from = array();
	$to   = array();

	foreach ($fields as $name => $f)
	{
		if (!array_key_exists($name, $sent))
			continue;

		$v = $sent[$name];

		if (!$adding)
		{
			if (!is_array($v) || count($v) !== 2 || !array_key_exists('from', $v) || !array_key_exists('to', $v))
				goat_ops_refuse(400, 'body', $name . ' needs from and to');

			$old  = $v['from'];
			$good = array('text' => is_string($old), 'time' => is_string($old), 'date' => is_int($old), 'whole' => is_int($old),
			              'number' => is_int($old) || is_float($old), 'tick' => is_bool($old));

			if (!$good[$f[1]])
				goat_ops_refuse(400, 'body', 'Wrong kind of old value for ' . $name);

			$from[$name] = $old;
			$v           = $v['to'];
		}

		$to[$name] = goat_cs_new($name, $f[1], $v);
	}

	$json   = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
	$action = $adding ? 'call.add' : 'call.edit';
	$after  = json_encode($adding ? array('booking_id' => $body['booking_id'], 'call' => $to) : $to, $json);
	$callID = $adding ? 0 : $body['call_id'];
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$resume = false;   /* an earlier try saved the call, but may not have finished the crew steps */
	$timing = false;
	$was    = null;

	try
	{
		$call = $adding ? false : goat_cs_call($pdo, $callID);

		if (!$adding && $call === false)
			goat_ops_refuse(404, 'missing', 'Call not found');

		$bookingID = $adding ? $body['booking_id'] : (int) $call['bookingID'];

		/* The lock generate-invoice.php holds; the name must stay the same as there. */
		$db30 = substr(preg_replace('/[^a-z0-9_]/i', '', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 30);
		$q    = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_gen_inv_' . $db30 . '_' . $bookingID));
		$got  = ((string) $q->fetchColumn() === '1');

		$seen = goat_ops_seen($pdo, $caller, $action, $adding ? null : $callID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if ($seen !== null && !$got)
			goat_ops_unknown('This booking is being invoiced or changed right now');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		if (!$adding)
			$call = goat_cs_call($pdo, $callID);   /* again, now that nobody else is saving */

		if ($adding && $seen !== null)
		{
			$id = (int) $seen['subject_id'];

			if ($seen['state'] !== 'done' && !goat_cs_holds(goat_cs_call($pdo, $id), $to, $fields))
				goat_ops_unknown('An earlier try at adding this call did not finish');

			goat_ops_log_end($pdo, $caller, 'done');
			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true, 'call_id' => $id, 'booking_id' => $bookingID)));
		}

		if (!$adding)
		{
			if ($seen !== null)
			{
				$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
				$q->execute(array($caller['request']));
				$log    = json_decode((string) $q->fetchColumn(), true);
				$was    = $log['was'];
				$resume = goat_cs_holds($call, $to, $fields);

				/* Not saved at all that time: carry on and save it now. */
				if ($seen['state'] === 'started' && !$resume && !goat_cs_holds($call, $from, $fields))
					goat_ops_unknown('An earlier try at this change did not finish, and the call is different now');
			}
			else if ($call !== false)
				$was = array('date' => (int) $call['start_date'], 'time' => (string) $call['start_time'],
				             'hours' => (float) $call['est_length']);

			foreach (array('date', 'time', 'hours') as $name)
				if (isset($to[$name]) && goat_cs_plain($fields[$name][1], $was[$name]) !== goat_cs_plain($fields[$name][1], $to[$name]))
					$timing = true;

			if ($seen !== null && $seen['state'] === 'done')
			{
				if ($call === false)
					goat_ops_unknown('The call was changed, and has since gone');

				/* Changed again since: tell nobody about a time that is no longer right. */
				die(goat_cs_answer($pdo, $callID, $timing && $resume, true));
			}
		}

		$q = $pdo->prepare('SELECT status, hidden FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$booking = $q->fetch(PDO::FETCH_ASSOC);

		if (!$resume)
		{
			if ($booking === false || (!$adding && $call === false) || ($adding && (int) $booking['hidden'] !== 0))
				goat_ops_refuse(404, 'missing', $adding ? 'Booking not found' : 'Call not found');
			if ((int) $booking['status'] !== 0)
				goat_ops_refuse(409, 'closed', 'This booking is closed');

			if (!$adding)
			{
				if ($call['cancelled_at'] !== null)
					goat_ops_refuse(409, 'cancelled', 'This call has been stood down');
				if ((int) $call['call_locked'] !== 0)
					goat_ops_refuse(409, 'locked', 'This call is locked for accounting');
				if ((int) $call['invoice_generated'] !== 0 || (int) $call['invoiceID'] > 0)
					goat_ops_refuse(409, 'invoiced', 'This call is on an invoice');
				if ((int) $call['payslips_generated'] !== 0)
					goat_ops_refuse(409, 'paid', 'This call has been paid');
				if (!goat_cs_holds($call, $from, $fields))
					goat_ops_refuse(409, 'changed', 'The call has changed since it was read');

				if ($timing)
				{
					if (goat_cs_start($call['start_date'], $call['start_time']) <= time())
						goat_ops_refuse(409, 'started', 'This call has started, so its date, start and hours can\'t change');
					if (goat_cs_start(isset($to['date']) ? $to['date'] : $call['start_date'],
					                  isset($to['time']) ? $to['time'] : $call['start_time']) <= time())
						goat_ops_refuse(422, 'past', 'The new start has already passed');
				}
			}

			foreach (array('name', 'notes') as $name)
				if (isset($to[$name]))
					goat_ops_fits($pdo, 'calls', $fields[$name][0], $to[$name], 'The call\'s ' . $name);

			if ($seen === null)
				goat_ops_log_start($pdo, $caller, $action, $callID, $adding ? '' : json_encode($from + array('was' => $was), $json), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-save: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	/* ---- add ---- */

	if ($adding)
	{
		$values = array('bookingID' => $bookingID);

		foreach ($to as $name => $v)
			$values[$fields[$name][0]] = $v;

		$values += array('booked' => 0, 'ordered' => 0, 'call_locked' => 0, 'times_filled' => '0', 'users_can_edit_times' => '0');

		try
		{
			$q = $pdo->prepare('INSERT INTO calls (' . join(', ', array_keys($values)) . ')
			                    VALUES (' . join(', ', array_fill(0, count($values), '?')) . ')');
			$q->execute(array_values($values));
			$callID = (int) $pdo->lastInsertId();

			$q = $pdo->prepare('UPDATE goat_web_changes SET subject_id = ? WHERE request_id = ?');
			$q->execute(array($callID, $caller['request']));

			$row = goat_cs_call($pdo, $callID);

			if (!goat_cs_holds($row, $to, $fields) || (int) $row['bookingID'] !== $bookingID)
				throw new PDOException('stored differently');
		}
		catch (PDOException $e)
		{
			error_log('ops-call-save: adding ' . $callID . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));

			$gone = ($callID === 0);

			try
			{
				if (!$gone)
				{
					$q = $pdo->prepare('DELETE FROM calls WHERE id = ? AND bookingID = ?');
					$q->execute(array($callID, $bookingID));
					$gone = (goat_cs_call($pdo, $callID) === false);
				}
			}
			catch (PDOException $e2)
			{
			}

			if (!$gone)
				goat_ops_unknown('SmartStaff stopped while adding the call');

			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_refuse(500, 'failed', 'SmartStaff could not add the call');
		}

		goat_ops_log_end($pdo, $caller, 'done');
		die(json_encode(array('ok' => true, 'saved' => true, 'call_id' => $callID, 'booking_id' => $bookingID)));
	}

	/* ---- edit ---- */

	try
	{
		if (!$resume)
		{
			/* Every check again, inside the UPDATE, so nothing can slip in between. */

			$set   = array();
			$where = array('id = ?', 'cancelled_at IS NULL', 'call_locked = 0', 'invoice_generated = 0', 'COALESCE(invoiceID, 0) = 0',
			               'payslips_generated = 0', 'EXISTS (SELECT 1 FROM bookings WHERE bookings.id = calls.bookingID AND bookings.status = 0)');
			$args   = array_values($to);
			$args[] = $callID;

			foreach ($to as $name => $v)
			{
				$column = $fields[$name][0];
				$kind   = $fields[$name][1];
				$set[]  = $column . ' = ?';

				if ($kind === 'text')
					$where[] = 'BINARY CONVERT(COALESCE(' . $column . ", '') USING utf8mb4) = BINARY ?";
				else if ($kind === 'number')
					$where[] = 'ABS(' . $column . ' - ?) < 0.005';
				else if ($kind === 'tick')
					$where[] = '(' . $column . " = '1') = ?";
				else
					$where[] = $column . ' = ?';

				$args[] = ($kind === 'tick') ? ($from[$name] ? 1 : 0) : $from[$name];
			}

			$q = $pdo->prepare('UPDATE calls SET ' . join(', ', $set) . ' WHERE ' . join(' AND ', $where));
			$q->execute($args);
			$changed = $q->rowCount();   /* 0 also when nothing was different */
			$call    = goat_cs_call($pdo, $callID);

			if (!goat_cs_holds($call, $to, $fields))
			{
				if ($changed > 0)
					goat_ops_unknown('The call was saved, then changed again');

				goat_ops_log_end($pdo, $caller, 'refused');
				goat_ops_refuse(409, 'changed', 'The call has changed since it was read');
			}
		}

		if ($timing || isset($to['name']))
			goat_cs_crew($pdo, $sss, $callID, $call, $timing ? $was : null);

		$answer = goat_cs_answer($pdo, $callID, $timing, $resume);
	}
	catch (PDOException $e)
	{
		error_log('ops-call-save: call ' . $callID . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while saving the call');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $answer;

?>
