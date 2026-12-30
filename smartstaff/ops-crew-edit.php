<?php

	/*
	/* Changes one crew member's details for the web GOAT's server. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-edit-crew.
	/*
	/* POST {"user_id": 5925,
	/*       "changes": {"mobile": {"from": "0400 000 000", "to": "0400 000 001"},
	/*                   "dob":    {"from": 315493200,      "to": "1980-01-02"},
	/*                   "active": {"from": true,           "to": false}},
	/*       "groups":  {"add": [4], "remove": [9]}}
	/*
	/*   ONLY what was changed. Nothing else on the record is written.
	/*   from   the value as ops-booking-search.php's "crew" gave it, untouched
	/*   to     text, one line. dob: YYYY-MM-DD, or "" for none. rating: 0 to 10.
	/*          active: true or false.
	/*   groups crew_groups ids to put them in or take them out of. Being in, or out,
	/*          already is fine.
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew (not a crew record)   404 missing   409 busy | changed
	/*   422 name | mobile | email | postcode | date | rating | line | group | characters | long
	/* 500 without "saved": some of it may have been saved. Sending the same request
	/* number and "to" again finishes it; "from" may be read again first.
	/*
	/* The person's own row is ONE UPDATE, all or nothing. Groups come after it, one
	/* statement each way, and are safe to repeat. update-crew.php clears them all and
	/* puts back what an old window held; this never does.
	/*
	/* THE LOG says only "changed" for GOAT_CE_PRIVATE, not the values (Mike, 30 Dec
	/* 2026). "check" tells two different requests apart without giving them away.
	/*
	/* Bound values, never $db->sc(): that would store "0400" as "400". The password,
	/* EIN, username and pay grade can't be changed here. Making somebody inactive takes
	/* them off NO calls, as in update-crew.php.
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

	/* users column (the same name is sent) => kind, private. The order is the log's. */
	$fields = array(
		'firstname'         => array('text',   false),
		'lastname'          => array('text',   false),
		'mobile'            => array('text',   false),
		'phone'             => array('text',   true),
		'email'             => array('text',   false),
		'dob'               => array('date',   true),
		'address'           => array('text',   true),
		'suburb'            => array('text',   true),
		'state'             => array('text',   true),
		'postcode'          => array('text',   true),
		'emergency_contact' => array('text',   true),
		'emergency_phone'   => array('text',   true),
		'rating'            => array('number', false),
		'active'            => array('flag',   false)
	);

	$labels = array('firstname' => 'First name', 'lastname' => 'Last name', 'phone' => 'Other phone',
	                'emergency_contact' => 'Emergency contact', 'emergency_phone' => 'Emergency phone');

	/* A stored value as it is compared. Anything but '1' is inactive. */
	function goat_ce_value($raw, $kind)
	{
		if ($kind === 'flag')
			return (string) $raw === '1';

		return ($kind === 'text') ? (string) $raw : (int) $raw;
	}

	/* Melbourne midnight of a real past date, 0 for "", or null. Not goat_ops_date():
	/* that one starts in 2000. */
	function goat_ce_dob($text)
	{
		if ($text === '')
			return 0;
		if (!is_string($text) || !preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
		    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		$d = new DateTime($text . ' 00:00:00', new DateTimeZone('Australia/Melbourne'));

		return ($d->getTimestamp() < time() && $d->getTimestamp() !== 0) ? $d->getTimestamp() : null;
	}

	/* Different group ids, in order, or null. */
	function goat_ce_ids($list)
	{
		if (!is_array($list) || count($list) > 200)
			return null;

		foreach ($list as $id)
			if (!is_int($id) || $id <= 0)
				return null;

		$list = array_values(array_unique($list));
		sort($list);

		return $list;
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = 'crew.edit';

	$userID = (isset($body['user_id']) && is_int($body['user_id'])) ? $body['user_id'] : 0;
	$sent   = (isset($body['changes']) && is_array($body['changes'])) ? $body['changes'] : array();
	$groups = isset($body['groups']) ? $body['groups'] : array('add' => array(), 'remove' => array());
	$add    = is_array($groups) && isset($groups['add']) ? goat_ce_ids($groups['add']) : null;
	$remove = is_array($groups) && isset($groups['remove']) ? goat_ce_ids($groups['remove']) : null;

	if ($userID <= 0 || $add === null || $remove === null || count(array_intersect($add, $remove)) > 0
	    || count($sent) + count($add) + count($remove) < 1 || count(array_diff_key($sent, $fields)) > 0)
		goat_ops_refuse(400, 'body', 'user_id and known changes required');

	$from = array();
	$to   = array();
	$was  = array();   /* for the log */
	$now  = array();

	foreach ($fields as $name => $f)
	{
		if (!array_key_exists($name, $sent))
			continue;

		$c = $sent[$name];

		if (!is_array($c) || !array_key_exists('from', $c) || !array_key_exists('to', $c))
			goat_ops_refuse(400, 'body', $name . ' needs from and to');

		$old = $c['from'];
		$new = $c['to'];

		if ($f[0] === 'text')
		{
			if (!is_string($old) || !is_string($new) || strpos($new, "\0") !== false)
				goat_ops_refuse(400, 'body', $name . ' must be text');

			$new = trim($new);

			if (preg_match('/[\r\n\t]/', $new))
				goat_ops_refuse(422, 'line', 'Each detail must be a single line');
			if ($new === '' && ($name === 'firstname' || $name === 'lastname'))
				goat_ops_refuse(422, 'name', 'First and last name are required');
			if ($name === 'mobile' && $new !== '' && !preg_match('/^\+?[0-9](?: ?[0-9]){7,14}\z/', $new))
				goat_ops_refuse(422, 'mobile', 'That is not a mobile number');
			if ($name === 'email' && $new !== '' && !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+\z/', $new))
				goat_ops_refuse(422, 'email', 'That is not an email address');
			if ($name === 'postcode' && $new !== '' && !preg_match('/^[0-9]{4}\z/', $new))
				goat_ops_refuse(422, 'postcode', 'A postcode has four digits');
		}
		else if ($f[0] === 'flag')
		{
			if (!is_bool($old) || !is_bool($new))
				goat_ops_refuse(400, 'body', $name . ' must be true or false');
		}
		else
		{
			if (!is_int($old))
				goat_ops_refuse(400, 'body', $name . ' from must be a number');

			if ($f[0] === 'date')
			{
				$new = goat_ce_dob($new);

				if ($new === null)
					goat_ops_refuse(422, 'date', 'That is not a real date of birth');
			}
			else if (!is_int($new) || $new < 0 || $new > 10)
				goat_ops_refuse(422, 'rating', 'Stars go from 0 to 10');
		}

		$from[$name] = $old;
		$to[$name]   = $new;
		$was[$name]  = $f[1] ? 'not kept' : $old;
		$now[$name]  = $f[1] ? 'changed' : $new;
	}

	if (count($add) > 0)
		$now['groups_added'] = $add;
	if (count($remove) > 0)
		$now['groups_removed'] = $remove;

	$set = include(goat_ops_settings_file());
	$now['check'] = substr(hash_hmac('sha256', json_encode($to), $set['key_sha256']), 0, 8);

	$before = json_encode($was, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$after  = json_encode($now, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* Do the stored values equal these? */
	$holds = function ($row, $values) use ($fields)
	{
		foreach ($values as $name => $v)
			if (goat_ce_value($row[$name], $fields[$name][0]) !== $v)
				return false;

		return true;
	};

	$read = 'SELECT id, usergroupID, ' . implode(', ', array_keys($fields)) . ' FROM users WHERE id = ?';

	try
	{
		$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_crew_edit_' . $userID));

		$got = ((string) $q->fetchColumn() === '1');

		/* Asked after the wait, so a twin of this request has finished by now. */
		$seen = goat_ops_seen($pdo, $caller, $action, $userID, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] !== 'started')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if (!$got && $seen !== null)
			goat_ops_unknown('This person\'s details are being changed right now');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'This person\'s details are being changed right now');

		$q = $pdo->prepare($read);
		$q->execute(array($userID));
		$person = $q->fetch(PDO::FETCH_ASSOC);

		$saved = ($seen !== null && $person !== false && $holds($person, $to));   /* by an earlier try */

		if ($seen !== null && !$saved && ($person === false || !$holds($person, $from)))
			goat_ops_unknown('The details have changed since the first try');

		if ($seen === null)
		{
			if ($person === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');
			if ((int) $person['usergroupID'] !== 3 || $userID === GOAT_OPS_PLACEHOLDER)
				goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');
			if (!$holds($person, $from))
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');

			foreach ($to as $name => $new)
				if ($fields[$name][0] === 'text')
					goat_ops_fits($pdo, 'users', $name, $new, isset($labels[$name]) ? $labels[$name] : ucfirst($name));

			if (isset($to['dob']) && $to['dob'] < 0)
			{
				$q = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
				                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'dob'");

				if (stripos((string) $q->fetchColumn(), 'unsigned') !== false)
					goat_ops_refuse(422, 'date', 'SmartStaff can\'t store a date of birth before 1970');
			}

			if (count($add) > 0)
			{
				$q = $pdo->query('SELECT COUNT(*) FROM crew_groups WHERE id IN (' . implode(',', $add) . ')');

				if ((int) $q->fetchColumn() !== count($add))
					goat_ops_refuse(422, 'group', 'One of those groups no longer exists');
			}

			goat_ops_log_start($pdo, $caller, $action, $userID, $before, $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-edit: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if (count($to) > 0 && !$saved)
		{
			/* Every check again, inside the UPDATE, so nothing can slip in between. */

			$cols  = array();
			$where = array('id = ?', 'usergroupID = 3');
			$args  = array();
			$last  = array($userID);

			foreach ($to as $name => $new)
			{
				$cols[] = $name . ' = ?';
				$args[] = ($fields[$name][0] === 'flag') ? ($new ? '1' : '0') : $new;

				if ($fields[$name][0] === 'flag')
					$where[] = 'COALESCE(' . $name . ", '') " . ($from[$name] ? '=' : '<>') . " '1'";
				else
				{
					/* Text byte for byte: the column may be latin1, and = ignores capitals. */
					$where[] = ($fields[$name][0] === 'text')
						? 'BINARY CONVERT(COALESCE(' . $name . ", '') USING utf8mb4) = BINARY ?"
						: 'CAST(COALESCE(' . $name . ", '0') AS SIGNED) = ?";
					$last[]  = $from[$name];
				}
			}

			$q = $pdo->prepare('UPDATE users SET ' . implode(', ', $cols) . ' WHERE ' . implode(' AND ', $where));
			$q->execute(array_merge($args, $last));
			$changed = $q->rowCount();   /* 0 also when nothing was different */

			$q = $pdo->prepare($read);
			$q->execute(array($userID));
			$person = $q->fetch(PDO::FETCH_ASSOC);

			if ($person === false || !$holds($person, $to))
			{
				/* Saved, then different: somebody else saved straight after. Left 'started'. */
				if ($changed > 0)
					goat_ops_unknown('The details were saved, then changed again');

				goat_ops_log_end($pdo, $caller, 'refused');
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');
			}
		}

		if (count($remove) > 0)
		{
			$q = $pdo->prepare('DELETE FROM crew_groups_map WHERE userID = ? AND groupID IN (' . implode(',', $remove) . ')');
			$q->execute(array($userID));
		}

		if (count($add) > 0)
		{
			$q = $pdo->prepare('INSERT INTO crew_groups_map (userID, groupID)
			                    SELECT ?, g.id FROM crew_groups g WHERE g.id IN (' . implode(',', $add) . ')
			                       AND NOT EXISTS (SELECT 1 FROM crew_groups_map m WHERE m.userID = ? AND m.groupID = g.id)');
			$q->execute(array($userID, $userID));
		}

		if (count($add) + count($remove) > 0)
		{
			$q = $pdo->prepare('SELECT DISTINCT groupID FROM crew_groups_map WHERE userID = ?');
			$q->execute(array($userID));
			$in = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));

			if (count(array_diff($add, $in)) > 0 || count(array_intersect($remove, $in)) > 0)
				goat_ops_unknown('The groups were not all saved');
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-edit: user ' . $userID . ', ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
