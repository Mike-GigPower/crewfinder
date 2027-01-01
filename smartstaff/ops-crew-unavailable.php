<?php

	/*
	/* When a crew member can't work: read, add and remove, for the web GOAT. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-unavailable.
	/*
	/* POST {"action": "list",   "user_id": 5925}
	/*      {"action": "add",    "user_id": 5925, "start": "2027-01-13 09:00",
	/*                           "end": "2027-01-13 23:59", "reason": "", "sure": false}
	/*      {"action": "remove", "user_id": 5925, "id": 40122}
	/*
	/* list    200 {"ok":true,"rows":[{"id","start","end","reason"}],"more":false}: the ones
	/*         not over yet, then the newest finished ones. Changes nothing, isn't logged.
	/* others  200 {"ok":true,"saved":true,"id":40122}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew (not a crew record)   404 missing
	/*   409 booked (they're on a call then; "say" names each one. Send it again with sure
	/*       true and a NEW request number)   already | busy | changed
	/*   422 dates | reason | characters | long
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* It writes the same row add-event.php does: calendars, type 1. Everything that asks if
	/* somebody is free reads those. Adding one takes nobody off a call.
	/*
	/* DIFFERENT FROM add-event.php AND delete-event.php, on purpose:
	/*   the end must really be after the start (they compare only the year)
	/*   a shift's row can't be removed: type 1 only, and only this person's
	/*
	/* A reason can be private, so the log says "not kept" (as in ops-crew-edit.php).
	/* "check" tells two requests apart without giving it away.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	define('GOAT_CU_PAST', 50);    /* finished ones the list goes back */
	define('GOAT_CU_DAYS', 400);   /* Crew Hub takes a longer one for a mistake and skips it */

	/* Seconds as if Melbourne were UTC, for a real "YYYY-MM-DD HH:MM", or null. */
	function goat_cu_time($text)
	{
		if (!is_string($text) || !preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2}) ([01][0-9]|2[0-3]):([0-5][0-9])\z/', $text, $m)
		    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		return gmmktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[3], (int) $m[1]);
	}

	$shapes = array(
		'list'   => array('action', 'user_id'),
		'add'    => array('action', 'user_id', 'start', 'end', 'reason', 'sure'),
		'remove' => array('action', 'user_id', 'id')
	);

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$do     = (isset($body['action']) && is_string($body['action'])) ? $body['action'] : '';

	if (!isset($shapes[$do]) || count($body) !== count($shapes[$do]) || count(array_diff($shapes[$do], array_keys($body))) > 0
	    || !is_int($body['user_id']) || $body['user_id'] <= 0
	    || ($do === 'add' && (!is_string($body['reason']) || !is_bool($body['sure'])))
	    || ($do === 'remove' && (!is_int($body['id']) || $body['id'] <= 0)))
		goat_ops_refuse(400, 'body', 'action, user_id and its fields required');

	$userID = $body['user_id'];
	$reason = $do === 'add' ? trim($body['reason']) : '';
	$from   = $do === 'add' ? goat_cu_time($body['start']) : 0;
	$to     = $do === 'add' ? goat_cu_time($body['end']) : 0;

	if ($do === 'add')
	{
		if ($from === null || $to === null || $to <= $from || $to - $from > GOAT_CU_DAYS * 86400)
			goat_ops_refuse(422, 'dates', 'The end must be after the start, and within ' . GOAT_CU_DAYS . ' days of it');
		if ($reason === '' || preg_match('/[\x00-\x1f<>]/', $reason) || preg_match_all('/./su', $reason) > 200)
			goat_ops_refuse(422, 'reason', 'A reason is one line of 1 to 200 characters, without < or >');
	}

	$start = gmdate('Y-m-d H:i:s', $from);
	$end   = gmdate('Y-m-d H:i:s', $to);
	$pdo   = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* Is this person crew? */
	function goat_cu_crew($pdo, $userID)
	{
		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($userID));
		$group = $q->fetchColumn();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Crew member not found');
		if ((int) $group !== 3 || $userID === GOAT_OPS_PLACEHOLDER)
			goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');
	}

	if ($do === 'list')
	{
		try
		{
			goat_cu_crew($pdo, $userID);

			$rows = array();
			$now  = date('Y-m-d H:i:s');

			foreach (array('end >= ? ORDER BY start, id LIMIT 500', 'end < ? ORDER BY start DESC, id DESC LIMIT ' . (GOAT_CU_PAST + 1)) as $which)
			{
				$q = $pdo->prepare('SELECT id, start, end, title FROM calendars WHERE user = ? AND type = 1 AND ' . $which);
				$q->execute(array($userID, $now));
				$some = $q->fetchAll(PDO::FETCH_ASSOC);
				$more = count($some) > GOAT_CU_PAST;   /* the second query's answer is what counts */

				foreach ($which[4] === '<' ? array_slice($some, 0, GOAT_CU_PAST) : $some as $r)
					$rows[] = array('id' => (int) $r['id'], 'start' => substr($r['start'], 0, 16), 'end' => substr($r['end'], 0, 16), 'reason' => (string) $r['title']);
			}
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-unavailable: list, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');
		}

		die(json_encode(array('ok' => true, 'rows' => $rows, 'more' => $more), JSON_UNESCAPED_UNICODE));
	}

	$action = 'crew.unavailable.' . $do;
	$set    = include(goat_ops_settings_file());
	$after  = json_encode($do === 'add'
		? array('start' => $start, 'end' => $end, 'reason' => 'not kept', 'sure' => $body['sure'], 'check' => substr(hash_hmac('sha256', $reason, $set['key_sha256']), 0, 8))
		: array('id' => $body['id']));

	try
	{
		/* One change at a time for each person, so two clicks can't make two entries. */
		$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_crew_unavailable_' . $userID));

		$got  = ((string) $q->fetchColumn() === '1');
		$seen = goat_ops_seen($pdo, $caller, $action, $userID, $after);

		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if ($seen !== null && $seen['state'] === 'done')
			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true)));
		if (!$got && $seen !== null)
			goat_ops_unknown('The same change is already being made');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'This person\'s times are being changed right now');

		$before = '';

		if ($do === 'add')
		{
			/* The same entry, byte for byte. */
			$q = $pdo->prepare('SELECT id FROM calendars WHERE user = ? AND type = 1 AND start = ? AND end = ?
			                       AND BINARY CONVERT(title USING utf8mb4) = BINARY ? ORDER BY id DESC LIMIT 1');
			$q->execute(array($userID, $start, $end, $reason));
			$same = $q->fetchColumn();

			if ($same !== false && $seen !== null)   /* an earlier try got that far */
			{
				goat_ops_log_end($pdo, $caller, 'done');
				die(json_encode(array('ok' => true, 'saved' => true, 'id' => (int) $same)));
			}
			if ($seen === null)
			{
				goat_cu_crew($pdo, $userID);

				if ($same !== false)
					goat_ops_refuse(409, 'already', 'That is on their calendar already');

				goat_ops_fits($pdo, 'calendars', 'title', $reason, 'The reason');
			}

			if (!$body['sure'] && $seen === null)
			{
				$q = $pdo->prepare('SELECT DISTINCT k.start, c.call_name, b.name, m.status
				                      FROM calendars k JOIN call_crew_map m ON m.callID = k.`call` AND m.userID = k.user AND m.status IN (5, 7)
				                      JOIN calls c ON c.id = k.`call` LEFT JOIN bookings b ON b.id = c.bookingID
				                     WHERE k.user = ? AND k.type = 2 AND k.start < ? AND k.end > ? ORDER BY k.start LIMIT 20');
				$q->execute(array($userID, $end, $start));
				$say = array();

				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
					$say[] = gmdate('D j M, H:i', strtotime($r['start'] . ' UTC')) . ': '
					       . trim(html_entity_decode($r['name'] . ' - ' . $r['call_name'], ENT_QUOTES, 'UTF-8'), ' -')
					       . ((int) $r['status'] === 7 ? ' (backup)' : ' (confirmed)');

				if (count($say) > 0)
				{
					http_response_code(409);
					die(json_encode(array('saved' => false, 'code' => 'booked', 'error' => 'They are on a call then', 'say' => $say), JSON_UNESCAPED_UNICODE));
				}
			}
		}
		else
		{
			$q = $pdo->prepare('SELECT start, end FROM calendars WHERE id = ? AND user = ? AND type = 1');
			$q->execute(array($body['id'], $userID));
			$row = $q->fetch(PDO::FETCH_ASSOC);

			if ($row === false && $seen === null)
				goat_ops_refuse(404, 'missing', 'That entry was not found');

			$before = json_encode($row);
		}

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, $action, $userID, $before, $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-unavailable: before saving, ' . $e->getCode());

		if (isset($seen) && $seen !== null)
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if ($do === 'add')
		{
			/* As add-event.php: the other columns are left to the database. */
			$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
			$q = $pdo->prepare('INSERT INTO calendars (user, title, start, end, type) VALUES (?, ?, ?, ?, 1)');
			$q->execute(array($userID, $reason, $start, $end));
			$id = (int) $pdo->lastInsertId();
		}
		else
		{
			$id = $body['id'];
			$q  = $pdo->prepare('DELETE FROM calendars WHERE id = ? AND user = ? AND type = 1');
			$q->execute(array($id, $userID));
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-unavailable: saving, ' . $e->getCode());
		goat_ops_unknown('It may not have been saved');
	}

	goat_ops_log_end($pdo, $caller, 'done');
	echo json_encode(array('ok' => true, 'saved' => true, 'id' => $id));

?>
