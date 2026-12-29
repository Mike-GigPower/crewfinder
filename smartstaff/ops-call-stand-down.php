<?php

	/*
	/* Stands a call down, changes the two answers given then, or brings the call
	/* back, for the web GOAT's server. Read ops-write-lib.php first. GOAT 27 project
	/* doc: DESIGN-web-stand-down.
	/*
	/* POST {"action": "down", "call_id": 40446, "reason": "Show cancelled",
	/*       "pay": true, "charge": false, "feeds": [40447]}
	/*   pay, charge  Joe's decisions. BOTH REQUIRED: there is no default.
	/*   feeds        the live calls that take crew from this one, as the person was
	/*                shown them. They are not stood down with it.
	/* POST {"action": "answers", "call_id": 40446,
	/*       "from": {"pay": true, "charge": false}, "to": {"pay": false, "charge": false}}
	/* POST {"action": "back", "call_id": 40446}
	/*
	/* 200 {"ok":true,"saved":true,"call_id":1,"booking_id":2,"name":"...","start":"...","end":"...",
	/*      "told":{"cancelled":[ids],"withdrawn":[ids],"reinstated":[ids]}}
	/*     start and end are "" when the call has no usable date.
	/*     told: who the caller should now notify. Always empty for "answers".
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 closed | cancelled | live | old | locked | invoiced | paid | started | feeds | times | changed | busy
	/*   422 reason | characters | long
	/* 500 without "saved": part of it may have been done. SENDING THE SAME REQUEST
	/*     AGAIN finishes it: every step is safe to repeat, and the call itself is
	/*     written last.
	/*
	/* "down" and "back" are cancel-call.php and uncancel-call.php, step for step;
	/* change both or neither. They differ in this: the booking must be open, a reason
	/* is required, and GOAT_OPS_PLACEHOLDER is stood down but never paid, charged for,
	/* given times or told. Nothing on the desktop does what "answers" does:
	/*
	/*   no to both -> yes to either   times are filled in, as "down" does
	/*   yes to either -> no to both   those times are taken out, but only while they
	/*                                 are still exactly what was filled in ("times")
	/*
	/* NEVER WRITES call_locked: that starts SmartStaff's accounting. No notification
	/* is sent from here.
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

	define('GOAT_SD_PREFIX', 'CANCELLED - ');   /* as cancel-call.php */

	function goat_sd_call($pdo, $callID)
	{
		$q = $pdo->prepare('SELECT * FROM calls WHERE id = ?');
		$q->execute(array($callID));

		return $q->fetch(PDO::FETCH_ASSOC);
	}

	function goat_sd_crew($pdo, $callID)
	{
		$q = $pdo->prepare('SELECT crewmapID, userID, status, prev_status, `on`, `off`, `break`, break_night
		                      FROM call_crew_map WHERE callID = ? ORDER BY crewmapID');
		$q->execute(array($callID));

		return $q->fetchAll(PDO::FETCH_ASSOC);
	}

	function goat_sd_is_down($call)
	{
		return $call['cancelled_at'] !== null && (int) $call['cancelled_at'] > 0;
	}

	/* Does the stored call have these answers? */
	function goat_sd_answered($call, $a)
	{
		return ((int) $call['cancel_pay'] === 1) === $a['pay'] && ((int) $call['cancel_charge'] === 1) === $a['charge'];
	}

	/* {"pay": bool, "charge": bool} and nothing else. */
	function goat_sd_pair($v)
	{
		return is_array($v) && count($v) === 2 && isset($v['pay'], $v['charge']) && is_bool($v['pay']) && is_bool($v['charge']);
	}

	/* The live calls that take their crew from this one, in number order. */
	function goat_sd_feeds($pdo, $callID)
	{
		$q = $pdo->prepare('SELECT DISTINCT c.id FROM call_feeds f JOIN calls c ON c.id = f.target_call
		                     WHERE f.source_call = ? AND (c.cancelled_at IS NULL OR c.cancelled_at = 0) ORDER BY c.id');
		$q->execute(array($callID));

		return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
	}

	/*
	/* Writes the answers on one stood-down row, with its times: null leaves them
	/* alone, true fills in blank ones, false blanks them if they are still $win.
	*/
	function goat_sd_answer_row($pdo, $callID, $row, $a, $times, $win)
	{
		$real = (int) $row['userID'] !== GOAT_OPS_PLACEHOLDER;
		$was5 = (int) $row['prev_status'] === 5;

		if ($times === false && $was5 && $real && !goat_ccm_times_blank($row['on'], $row['off']))
		{
			$q = $pdo->prepare("UPDATE call_crew_map SET `on` = '00:00:00', `off` = '00:00:00'
			                     WHERE crewmapID = ? AND status = 9 AND `on` = ? AND `off` = ? AND `break` = '00:00:00' AND break_night = '00:00:00'");
			$q->execute(array($row['crewmapID'], $win['on'], $win['off']));

			if ($q->rowCount() !== 1)
				throw new PDOException('times changed meanwhile');
		}

		$q = $pdo->prepare('UPDATE call_crew_map SET cancel_pay = ?, cancel_charge = ? WHERE crewmapID = ? AND status = 9');
		$q->execute(array($real && $a['pay'] ? 1 : 0, $real && $a['charge'] ? 1 : 0, $row['crewmapID']));

		if ($times === true && $was5 && $real && $win !== null && goat_ccm_times_blank($row['on'], $row['off'])
		    && is_string($e = goat_cancel_prefill_row($callID, (int) $row['userID'], $win)))
			throw new PDOException($e);
	}

	/* Read from what is stored, so that a repeat gives the same answer. $ids = who a
	/* "back" restored; anyone put on the call since the stand-down isn't in it. */
	function goat_sd_answer($pdo, $callID, $action, $ids, $repeat)
	{
		$call = goat_sd_call($pdo, $callID);
		$down = goat_sd_is_down($call);
		$told = array();

		foreach (goat_sd_crew($pdo, $callID) as $r)
		{
			$id = (int) $r['userID'];
			$st = (int) $r['status'];

			if ($id <= 0 || $id === GOAT_OPS_PLACEHOLDER)
				continue;

			if ($action === 'down' && $down && $st === 9 && $r['prev_status'] !== null)
			{
				if (in_array((int) $r['prev_status'], array(5, 7), true))
					$told[$id] = 'cancelled';
				else if (in_array((int) $r['prev_status'], array(0, 1), true) && !isset($told[$id]))
					$told[$id] = 'withdrawn';
			}
			else if ($action === 'back' && !$down && in_array($st, array(0, 1, 7), true) && in_array($id, $ids, true))
				$told[$id] = 'reinstated';
		}

		$out = array('cancelled' => array(), 'withdrawn' => array(), 'reinstated' => array());
		ksort($told);

		foreach ($told as $id => $kind)
			$out[$kind][] = $id;

		$from = strtotime(date('Y-m-d', (int) $call['start_date']) . ' ' . $call['start_time']);
		$iso  = ((int) $call['start_date'] > 0 && $from !== false);
		$name = html_entity_decode((string) $call['call_name'], ENT_QUOTES, 'UTF-8');
		$name = (strpos($name, GOAT_SD_PREFIX) === 0) ? substr($name, strlen(GOAT_SD_PREFIX)) : $name;

		return json_encode(array('ok' => true, 'saved' => true, 'call_id' => $callID, 'booking_id' => (int) $call['bookingID'],
		                         'name'  => trim($name),
		                         'start' => $iso ? date('Y-m-d\TH:i:s', $from) : '',
		                         'end'   => $iso ? date('Y-m-d\TH:i:s', $from + (int) round($call['est_length'] * 3600)) : '',
		                         'told'  => $out) + ($repeat ? array('repeat' => true) : array()));
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = isset($body['action']) ? $body['action'] : '';
	$callID = (isset($body['call_id']) && is_int($body['call_id'])) ? $body['call_id'] : 0;
	$good   = $callID > 0;

	if ($action === 'down')
	{
		$feeds = isset($body['feeds']) ? $body['feeds'] : null;
		$good  = $good && count($body) === 6 && isset($body['reason'], $body['pay'], $body['charge']) && is_string($body['reason'])
		         && strpos($body['reason'], "\0") === false && is_bool($body['pay']) && is_bool($body['charge'])
		         && is_array($feeds) && count($feeds) <= 200 && $feeds === array_values(array_filter($feeds, 'is_int'));
	}
	else if ($action === 'answers')
		$good = $good && count($body) === 4 && isset($body['from'], $body['to']) && goat_sd_pair($body['from']) && goat_sd_pair($body['to'])
		        && $body['from'] != $body['to'];
	else
		$good = $good && $action === 'back' && count($body) === 2;

	if (!$good)
		goat_ops_refuse(400, 'body', 'action, call_id and what it needs required');

	$json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
	$want = null;   /* the answers the call should end with */

	if ($action === 'down')
	{
		$reason = trim($body['reason']);
		sort($feeds);

		if ($reason === '')
			goat_ops_refuse(422, 'reason', 'Standing a call down needs a reason');

		$want  = array('pay' => $body['pay'], 'charge' => $body['charge']);
		$after = json_encode($want + array('reason' => $reason, 'feeds' => $feeds), $json);
	}
	else if ($action === 'answers')
	{
		$from  = array('pay' => $body['from']['pay'], 'charge' => $body['from']['charge']);
		$want  = array('pay' => $body['to']['pay'], 'charge' => $body['to']['charge']);
		$after = json_encode($want, $json);
	}
	else
		$after = '{}';

	$log = 'call.' . $action;
	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$again = false;   /* an earlier try with this number may have done part of it */

	function goat_sd_refuse($status, $code, $message)
	{
		global $again;

		if ($again)
			goat_ops_unknown('An earlier try did not finish. Now: ' . $message);

		goat_ops_refuse($status, $code, $message);
	}

	try
	{
		$call = goat_sd_call($pdo, $callID);

		if ($call === false)
			goat_ops_refuse(404, 'missing', 'Call not found');

		$bookingID = (int) $call['bookingID'];

		/* The lock generate-invoice.php holds; the name must stay the same as there. */
		$db30 = substr(preg_replace('/[^a-z0-9_]/i', '', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 30);
		$q    = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_gen_inv_' . $db30 . '_' . $bookingID));
		$got  = ((string) $q->fetchColumn() === '1');
		$seen = goat_ops_seen($pdo, $caller, $log, $callID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');

		$again = ($seen !== null);

		if (!$got)
			goat_sd_refuse(409, 'busy', 'This booking is being invoiced or changed right now');

		$call = goat_sd_call($pdo, $callID);   /* again, now that nobody else is saving */

		if ($call === false)
			goat_sd_refuse(404, 'missing', 'Call not found');

		$crew = goat_sd_crew($pdo, $callID);
		$down = goat_sd_is_down($call);
		$ids  = array();

		if ($again)
		{
			$q = $pdo->prepare('SELECT before_text FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$was = json_decode((string) $q->fetchColumn(), true);
			$ids = $was['ids'];

			/* The call is written last: once it is as asked, everything was done. */
			if ($seen['state'] === 'done'
			    || ($action === 'down' && $down && (int) $call['cancelled_by'] === $caller['user'] && goat_sd_answered($call, $want))
			    || ($action === 'answers' && $down && goat_sd_answered($call, $want))
			    || ($action === 'back' && !$down))
			{
				goat_ops_log_end($pdo, $caller, 'done');
				die(goat_sd_answer($pdo, $callID, $action, $ids, true));
			}
		}

		$q = $pdo->prepare('SELECT status FROM bookings WHERE id = ?');
		$q->execute(array($bookingID));
		$open = $q->fetchColumn();

		if ($open === false || (int) $open !== 0)
			goat_sd_refuse(409, 'closed', 'This booking is closed');
		if ($action === 'down' && $down)
			goat_sd_refuse(409, 'cancelled', 'This call has already been stood down');
		if ($action !== 'down' && !$down)
			goat_sd_refuse(409, 'live', 'This call isn\'t stood down');
		if ((int) $call['call_locked'] !== 0)
			goat_sd_refuse(409, 'locked', 'This call is locked for accounting');
		if ((int) $call['invoice_generated'] !== 0 || (int) $call['invoiceID'] > 0)
			goat_sd_refuse(409, 'invoiced', 'This call is on an invoice');
		if ((int) $call['payslips_generated'] !== 0)
			goat_sd_refuse(409, 'paid', 'This call has been paid');

		$win   = goat_cancel_prefill_window((object) $call);
		$times = null;   /* see goat_sd_answer_row() */

		if ($action === 'down')
		{
			$name = (strpos($call['call_name'], GOAT_SD_PREFIX) === 0) ? $call['call_name'] : GOAT_SD_PREFIX . $call['call_name'];

			if ($feeds !== goat_sd_feeds($pdo, $callID))
				goat_sd_refuse(409, 'feeds', 'The calls that take crew from this one have changed');

			foreach (array('calls', 'call_crew_map') as $table)
				goat_ops_fits($pdo, $table, 'cancel_reason', $reason, 'The reason');

			goat_ops_fits($pdo, 'calls', 'call_name', $name, 'The call\'s name with "CANCELLED" in front');

			$times = ($want['pay'] || $want['charge']) ? true : null;
		}
		else if ($action === 'answers')
		{
			/* Stood down before the two questions existed: cohort.php, "settled under the old rule". */
			if ($call['cancel_times_confirmed_at'] !== null && (int) $call['cancel_times_confirmed_at'] === (int) $call['cancelled_at'])
				goat_sd_refuse(409, 'old', 'This call was stood down before pay and charge were asked separately');
			if (!goat_sd_answered($call, $from))
				goat_sd_refuse(409, 'changed', 'The answers have changed since they were read');

			$yes = ($want['pay'] || $want['charge']);

			if ($yes !== ($from['pay'] || $from['charge']))
				$times = $yes;

			foreach ($times === false ? $crew : array() as $r)
				if ((int) $r['status'] === 9 && (int) $r['prev_status'] === 5 && (int) $r['userID'] !== GOAT_OPS_PLACEHOLDER
				    && !goat_ccm_times_blank($r['on'], $r['off'])
				    && ($win === null || $r['on'] !== $win['on'] || $r['off'] !== $win['off'] || $r['break'] !== '00:00:00' || $r['break_night'] !== '00:00:00'))
					goat_sd_refuse(409, 'times', 'Somebody has changed the times on this call');
		}
		else
		{
			$starts = strtotime(date('Y-m-d', (int) $call['start_date']) . ' ' . $call['start_time']);

			if ($starts === false || $starts <= time())
				goat_sd_refuse(409, 'started', 'This call\'s start has passed');
		}

		if (!$again)
		{
			$before = array('ids' => array(), 'crew' => array(), 'pay' => (int) $call['cancel_pay'], 'charge' => (int) $call['cancel_charge'],
			                'reason' => (string) $call['cancel_reason']);

			foreach ($crew as $r)
			{
				$before['crew'][] = array((int) $r['userID'], (int) $r['status'], $r['prev_status'] === null ? null : (int) $r['prev_status'], $r['on'], $r['off']);

				if ($action === 'back' && (int) $r['status'] === 9)
					$ids[] = (int) $r['userID'];
			}

			$before['ids'] = $ids;
			goat_ops_log_start($pdo, $caller, $log, $callID, json_encode($before, $json), $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-call-stand-down: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || $again)
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	/* ---- the crew first, the call last ---- */

	try
	{
		foreach ($crew as $r)
		{
			$st = (int) $r['status'];

			if ($action === 'down')
			{
				if ($st !== 9)
				{
					$q = $pdo->prepare('UPDATE call_crew_map SET prev_status = status, status = 9, cancel_reason = ? WHERE crewmapID = ? AND status <> 9');
					$q->execute(array($reason, $r['crewmapID']));
					$r['prev_status'] = $st;
				}

				$sss->removeFromCalendar($callID, (int) $r['userID']);
				goat_sd_answer_row($pdo, $callID, $r, $want, $times, $win);
			}
			else if ($st === 9 && $action === 'answers')
				goat_sd_answer_row($pdo, $callID, $r, $want, $times, $win);
			else if ($st === 9)
			{
				/* uncancel-call.php's map: confirmed people must accept again, and
				/* anybody it can't place comes back unconfirmed. */
				$prev  = ($r['prev_status'] === null || (int) $r['prev_status'] === 9) ? 0 : (int) $r['prev_status'];
				$paid  = goat_ccm_cancel_paid_sql('');
				$blank = '';

				/* Before the answers are cleared: SET works from left to right. */
				foreach (array('on', 'off', 'break', 'break_night') as $column)
					$blank .= '`' . $column . '` = IF(' . $paid . ", '00:00:00', `" . $column . '`), ';

				$q = $pdo->prepare('UPDATE call_crew_map SET ' . $blank . "status = ?, prev_status = NULL, cancel_reason = '', cancel_charge = 0, cancel_pay = 0
				                     WHERE crewmapID = ? AND status = 9");
				$q->execute(array($prev === 5 ? 0 : $prev, $r['crewmapID']));
			}
		}

		if ($action === 'down')
		{
			/* removeFromCalendar() doesn't say when it fails, so look. */
			$q = $pdo->prepare('SELECT COUNT(*) FROM calendars k JOIN call_crew_map m ON m.callID = k.`call` AND m.userID = k.`user` WHERE k.`call` = ? AND m.status = 9');
			$q->execute(array($callID));

			if ((int) $q->fetchColumn() !== 0)
				throw new PDOException('calendar not cleared');

			$set  = 'cancelled_at = ?, cancelled_by = ?, cancel_reason = ?, cancel_pay = ?, cancel_charge = ?, cancel_times_confirmed_at = NULL, call_name = ?';
			$args = array(time(), $caller['user'], $reason, $want['pay'] ? 1 : 0, $want['charge'] ? 1 : 0, $name);
		}
		else if ($action === 'answers')
		{
			/* Times just filled in or taken out put the call back on, or off, Times outstanding. */
			$set  = 'cancel_pay = ?, cancel_charge = ?' . ($times === null ? '' : ', cancel_times_confirmed_at = NULL');
			$args = array($want['pay'] ? 1 : 0, $want['charge'] ? 1 : 0);
		}
		else
		{
			$set  = "cancelled_at = NULL, cancelled_by = NULL, cancel_reason = '', cancel_pay = 0, cancel_charge = 0, cancel_times_confirmed_at = NULL, call_name = ?";
			$args = array((strpos($call['call_name'], GOAT_SD_PREFIX) === 0) ? substr($call['call_name'], strlen(GOAT_SD_PREFIX)) : $call['call_name']);
		}

		$q = $pdo->prepare('UPDATE calls SET ' . $set . ' WHERE id = ? AND call_locked = 0 AND invoice_generated = 0 AND COALESCE(invoiceID, 0) = 0
		                      AND payslips_generated = 0 AND COALESCE(cancelled_at, 0) ' . ($action === 'down' ? '= 0' : '> 0'));
		$q->execute(array_merge($args, array($callID)));

		if ($q->rowCount() !== 1)
			throw new PDOException('the call changed meanwhile');

		$answer = goat_sd_answer($pdo, $callID, $action, $ids, false);
	}
	catch (PDOException $e)
	{
		error_log('ops-call-stand-down: call ' . $callID . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped part way');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo $answer;

?>