<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/crew-hours-lib.php');   /* goat_crew_hours_date_iso() */

	header('Content-Type: application/json');

	/*
	/* ADMIN endpoint — EVERYONE's last worked shift, in one query, for the Last
	/* shift column on Crew › Records (BRIEF-records-last-shift.md). Bulk sibling
	/* of get-crew-hours.php, so Records does not make one SmartStaff call per
	/* crew member (per-session PHP lock — they queue).
	/*
	/* "Last shift" is the Hours tab rule exactly (D1): call_crew_map.status = 5,
	/* booking not hidden, start_date > 0 and <= today's local midnight. Calls
	/* still awaiting times count. Paid cancellations (9), no-shows (8),
	/* declines (6) and offers (0/1) never do. Do not widen to 9 — see the D18
	/* note in get-crew-hours.php.
	/*
	/* ?user=<id> returns that one person and ?active=1 the active crew only, for
	/* the web GOAT. Without either, everyone there has ever been, as before.
	/*
	/* HOW IT STAYS QUICK (23 Dec 2026). One query over every shift since the start
	/* took 5 to 6.5 s on production. Nearly everyone on the roster has worked in
	/* the last 400 days, and someone with a shift in that time has their last one
	/* in it, so those calls are read first and older ones only for whoever is
	/* left. Each read keeps one sortable key per person ("date time call id"),
	/* then the winning calls are read once for their names. The join order is
	/* spelled out (STRAIGHT_JOIN): start from the calls for a date range, from
	/* the crew member for a list of people.
	/*
	/* No users join: a few non-crew ids come back when nobody is asked for by
	/* name, and are harmless. :from and :to each appear ONCE: goat_pdo() runs
	/* with EMULATE_PREPARES off, which rejects a reused named placeholder.
	/*
	/* Two calls on the same last date: later start_time wins, tie -> higher
	/* call_id.
	/*
	/* Response: {"ok":true,"last_shifts":{"<user id>":{date_iso, start_time,
	/*   call_id, booking_id, call_name, booking_name}},"timing_ms":N}
	/*   - keyed by user id; someone with no qualifying shift is simply absent
	/*   - names pass through RAW (SmartStaff HTML-encodes them); the UI decodes
	/*   - (object) on emit so an empty result is {} not []
	/*
	/* Read-only. PHP 5.x — array(), no ??, no short arrays, tabs. PDO via
	/* goat_pdo().
	*/

	$t0 = microtime(true);

	/*
	/* admin sign-in, or a server that holds a read-all service key: the web
	/* GOAT's People page, whose server has already checked who is asking.
	/* Leadership and operations sign-ins are still refused.
	*/

	$goat_key = isset($_SERVER['HTTP_X_GOAT_SERVICE_KEY']) ? $_SERVER['HTTP_X_GOAT_SERVICE_KEY'] : '';

	if (goat_user_cohort() !== 'admin' && !goat_service_key_ok($goat_key, 'read_all'))
	{
		goat_json_error(403, 'Admin only');
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Database handle unavailable');
		exit;
	}

	$one = 0;

	if (isset($_GET['user']) && $_GET['user'] !== '')
	{
		if (!is_string($_GET['user']) || !preg_match('/^[1-9]\d{0,9}$/', $_GET['user']))
		{
			goat_json_error(400, 'user must be a user id');
			exit;
		}

		$one = (int) $_GET['user'];
	}

	$active_only = isset($_GET['active']) && $_GET['active'] === '1';

	$today_ts  = strtotime('today');   /* one clock — same as get-crew-hours.php */
	$recent_ts = strtotime('-400 days', $today_ts);

	/*
	/* Each person's latest qualifying call after $from, up to and including $to,
	/* as array(user id => call id). $ids limits it to those people; null is
	/* everyone. The key sorts by date, then start time, then call id.
	*/
	$latest = function ($from, $to, $ids) use ($pdo)
	{
		$calls = 'calls c STRAIGHT_JOIN bookings b ON b.id = c.bookingID AND b.hidden = 0';

		$tables = ($ids === null)
			? $calls . ' STRAIGHT_JOIN call_crew_map ccm ON ccm.callID = c.id'
			: 'call_crew_map ccm STRAIGHT_JOIN ' . str_replace('calls c', 'calls c ON c.id = ccm.callID', $calls);

		$stmt = $pdo->prepare("
			SELECT ccm.userID AS user_id,
			       MAX(CONCAT(LPAD(c.start_date, 11, '0'), ' ', COALESCE(c.start_time, ''), ' ', LPAD(c.id, 10, '0'))) AS latest
			FROM " . $tables . "
			WHERE ccm.status    = 5
			  AND c.start_date  > :from
			  AND c.start_date <= :to"
			. ($ids === null ? '' : ' AND ccm.userID IN (' . implode(',', array_map('intval', $ids)) . ')') . "
			GROUP BY ccm.userID
		");
		$stmt->execute(array(':from' => $from, ':to' => $to));

		$found = array();
		while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
			$found[(int) $r['user_id']] = (int) substr($r['latest'], -10);

		$stmt->closeCursor();
		return $found;
	};

	$last = array();

	try
	{
		if ($one > 0)
		{
			$call_of = $latest(0, $today_ts, array($one));
		}
		else
		{
			$call_of = $latest($recent_ts, $today_ts, null);

			if ($active_only)
			{
				$roster = array();
				$stmt = $pdo->query("SELECT id FROM users WHERE usergroupID = 3 AND active = '1'");
				while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
					$roster[(int) $r['id']] = true;
				$stmt->closeCursor();

				$call_of = array_intersect_key($call_of, $roster);
				$left    = array_keys(array_diff_key($roster, $call_of));

				if (count($left) > 0)
					$call_of += $latest(0, $recent_ts, $left);
			}
			else
			{
				/* + keeps the recent call for anyone already found. */
				$call_of += $latest(0, $recent_ts, null);
			}
		}

		$call = array();

		if (count($call_of) > 0)
		{
			$stmt = $pdo->query("
				SELECT c.id         AS call_id,
				       c.bookingID  AS booking_id,
				       c.call_name  AS call_name,
				       b.name       AS booking_name,
				       c.start_date AS start_date,
				       c.start_time AS start_time
				FROM calls c
				JOIN bookings b ON b.id = c.bookingID
				WHERE c.id IN (" . implode(',', array_unique(array_values($call_of))) . ")
			");

			while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
			{
				$call[(int) $r['call_id']] = array(
					'date_iso'     => goat_crew_hours_date_iso((int) $r['start_date']),
					'start_time'   => $r['start_time'],
					'call_id'      => (int) $r['call_id'],
					'booking_id'   => (int) $r['booking_id'],
					'call_name'    => $r['call_name'],
					'booking_name' => $r['booking_name']
				);
			}

			$stmt->closeCursor();
		}

		foreach ($call_of as $uid => $call_id)
			if (isset($call[$call_id]))
				$last[$uid] = $call[$call_id];
	}
	catch (PDOException $e)
	{
		error_log('admin-list-last-shift-bulk: ' . $e->getMessage());
		goat_json_error(500, 'last shift query failed');
		exit;
	}

	echo json_encode(array(
		'ok'          => true,
		'last_shifts' => (object) $last,
		'timing_ms'   => (int) round((microtime(true) - $t0) * 1000)
	));

?>
