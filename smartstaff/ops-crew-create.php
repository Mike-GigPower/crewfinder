<?php

	/*
	/* Makes the crew record for one applicant, or takes back somebody who has worked for us
	/* before on the record they had, for the web GOAT's server. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-conversion.
	/*
	/* POST {"candidate": "the applicant's id in Crew Hub",
	/*       "fields": {"firstname": "", "lastname": "", "mobile": "", "email": "",
	/*                  "dob": "1998-03-14", "address": "", "suburb": "", "state": "",
	/*                  "postcode": "", "emergency_contact": "", "emergency_phone": ""},
	/*       "seen": [5925]}
	/*
	/*   Every field is required, blank or not, and no other is taken. dob may be "".
	/*   seen   crew the person was shown as possibly the same, and said aren't.
	/*
	/* POST {"candidate": "...", "user_id": 5925,
	/*       "changes": {"mobile": {"from": "0400 000 000", "to": "0400 000 001"}}}
	/*     SOMEBODY RETURNING. Changes only those details, makes them active, and sets their
	/*     username back to their employee number, which is what the welcome email says it is.
	/*     Their name, pay grade, stars, groups and password stay. No detail can be emptied.
	/*     from   as ops-booking-search.php's "crew" gave it, untouched. dob is a time there.
	/*     Refused besides those below: 404 missing   409 crew | changed | username
	/*     Same answer as below, and the same rule: one applicant, one record, ever.
	/*
	/* POST {"candidate": "...", "find": true}
	/*     -> {"ok":true,"id":10400,"ein":6400}, or id and ein null when they have none from
	/*     here. Changes nothing.
	/*
	/* 200 {"ok":true,"saved":true,"id":10400,"ein":6400}
	/*     with "repeat":true when this applicant already had a record from here. It is
	/*     left as it is.
	/* Refused, nothing made: {"saved":false,"code":...,"error":...}
	/*   409 same (with "ids")   409 busy | number | failed
	/*   422 name | email | postcode | date | line | characters | long
	/* 500 without "saved": it may have been made. Ask again for the same applicant: that
	/* finds it or makes it, never two.
	/*
	/* ONE APPLICANT, ONE RECORD, EVER. Before the INSERT, the log holds the applicant, the
	/* number they'll get and a mark of the record's own salt. So a try that broke off
	/* anywhere can be looked up: a record with that number and that salt is theirs.
	/*
	/* THE SAME AS add-crew.php: T1, active, one star, usergroupID 3, a new employee, no
	/* groups. DIFFERENT, on purpose:
	/*   the password  random and not kept. They choose their own from the welcome email.
	/*   the number    the INSERT itself checks that nobody has it, so two at once can't
	/*                 share one. add-crew.php asks first and inserts afterwards.
	/*   words         < and > are refused, not stripped, and quotes are kept as typed.
	/*
	/* THE LOG never holds the applicant's details (Mike, 30 Dec 2026), only a check of them.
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

	define('GOAT_CC_GRADE', 10);   /* T1, as DEFAULT_NEW_CREW_PAYGRADE in the desktop's app.py */

	$labels = array(
		'firstname' => 'First name', 'lastname' => 'Last name', 'mobile' => 'Mobile', 'email' => 'Email', 'dob' => 'Date of birth',
		'address' => 'Address', 'suburb' => 'Suburb', 'state' => 'State', 'postcode' => 'Postcode',
		'emergency_contact' => 'Emergency contact', 'emergency_phone' => 'Emergency phone'
	);

	/* Melbourne midnight of a real past date, 0 for "", or null. As in ops-crew-edit.php. */
	function goat_cc_dob($text)
	{
		if ($text === '')
			return 0;
		if (!preg_match('/^((?:19|20)[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
			return null;

		$d = new DateTime($text . ' 00:00:00', new DateTimeZone('Australia/Melbourne'));

		return ($d->getTimestamp() < time() && $d->getTimestamp() !== 0) ? $d->getTimestamp() : null;
	}

	/*
	/* Every try for this applicant that may have made a record. */
	function goat_cc_tries($pdo, $action, $who)
	{
		$q = $pdo->prepare("SELECT id, subject_id, before_text, after_text, state FROM goat_web_changes
		                     WHERE action = ? AND state <> 'refused' AND after_text LIKE ? ORDER BY id");
		$q->execute(array($action, '{"candidate":"' . $who . '"%'));

		$rows = $q->fetchAll(PDO::FETCH_ASSOC);

		/* Taking somebody back that broke off part way counts for nothing: it is done again,
		/* and doing it twice does no harm. It stays 'started', which is the truth. */
		foreach ($rows as $k => $row)
			if ($row['state'] === 'started' && strpos($row['after_text'], '"returning":true') !== false)
				unset($rows[$k]);

		return $rows;
	}

	/* The record an earlier try made, or null. By its id once the log has it: choosing a
	/* password gives a record a new salt. The mark is for a try that broke off before that.
	*/
	function goat_cc_made($pdo, $try)
	{
		if ((int) $try['subject_id'] > 0)
		{
			$q = $pdo->prepare('SELECT id, ein FROM users WHERE id = ? AND usergroupID = 3');
			$q->execute(array((int) $try['subject_id']));
			$u = $q->fetch(PDO::FETCH_ASSOC);

			return ($u === false) ? null : array('id' => (int) $u['id'], 'ein' => (int) $u['ein']);
		}

		$plan = json_decode($try['before_text'], true);

		if (!is_array($plan) || !isset($plan['ein']) || !isset($plan['mark']))
			return null;

		$q = $pdo->prepare('SELECT id, ein, salt FROM users WHERE ein = ? AND usergroupID = 3');
		$q->execute(array((int) $plan['ein']));

		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $u)
			if (sha1((string) $u['salt']) === $plan['mark'])
				return array('id' => (int) $u['id'], 'ein' => (int) $u['ein']);

		return null;
	}

	function goat_cc_answer($made, $repeat)
	{
		die(json_encode(array('ok' => true, 'saved' => true, 'id' => $made['id'], 'ein' => $made['ein']) + ($repeat ? array('repeat' => true) : array())));
	}

	/* Does this row hold what was asked for? $to is column => value. Text byte for byte. */
	function goat_cc_holds($row, $to)
	{
		foreach ($to as $name => $value)
			if ($row === false || (string) $row[$name] !== (string) $value)
				return false;

		return true;
	}

	/* Somebody returning. Always ends the request. */
	function goat_cc_take_back($caller, $action, $who, $body, $labels)
	{
		$user = $body['user_id'];
		$ask  = isset($body['changes']) ? $body['changes'] : null;

		if (count($body) !== 3 || !is_int($user) || $user <= 0 || !is_array($ask) || count(array_diff_key($ask, $labels)) > 0
		    || isset($ask['firstname']) || isset($ask['lastname']))
			goat_ops_refuse(400, 'body', 'candidate, user_id and changes required');

		$from = array();
		$to   = array();

		foreach ($ask as $name => $c)
		{
			if (!is_array($c) || count($c) !== 2 || !isset($c['from']) || !isset($c['to']) || !is_string($c['to'])
			    || ($name === 'dob' ? !is_int($c['from']) : !is_string($c['from'])) || strpos($c['to'], "\0") !== false)
				goat_ops_refuse(400, 'body', $name . ' needs a from and a to');

			$from[$name] = $c['from'];
			$to[$name]   = trim($c['to']);

			if ($to[$name] === '')
				goat_ops_refuse(400, 'body', $name . ' can\'t be emptied');
			if (preg_match('/[\r\n\t<>]/', $to[$name]))
				goat_ops_refuse(422, 'line', $labels[$name] . ' must be one line, without < or >');
		}

		if (isset($to['email']) && !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+\z/', $to['email']))
			goat_ops_refuse(422, 'email', 'An email address is needed for their welcome email');
		if (isset($to['postcode']) && !preg_match('/^[0-9]{4}\z/', $to['postcode']))
			goat_ops_refuse(422, 'postcode', 'A postcode has four digits');

		$set   = include(goat_ops_settings_file());
		$check = substr(hash_hmac('sha256', json_encode(array($user, $to)), $set['key_sha256']), 0, 8);
		$after = json_encode(array('candidate' => $who, 'check' => $check, 'returning' => true));

		if (isset($to['dob']))
			$to['dob'] = goat_cc_dob($to['dob']);
		if (array_key_exists('dob', $to) && !$to['dob'])
			goat_ops_refuse(422, 'date', 'That is not a real date of birth');

		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		$read = 'SELECT * FROM users WHERE id = ?';

		try
		{
			$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

			$seen = goat_ops_seen($pdo, $caller, $action, $user, $after);
			$q    = $pdo->query("SELECT GET_LOCK('goat_ops_crew_create', 10)");

			if ((string) $q->fetchColumn() !== '1')
			{
				if ($seen !== null)
					goat_ops_unknown('Another crew record is being made right now');
				goat_ops_refuse(409, 'busy', 'Another crew record is being made right now');
			}

			foreach (goat_cc_tries($pdo, $action, $who) as $row)
			{
				$made = goat_cc_made($pdo, $row);

				if ($made !== null)
					goat_cc_answer($made, true);
				if ($row['state'] === 'done' || (int) $row['subject_id'] > 0)
					goat_ops_unknown('This applicant had a crew record that can\'t be found');
			}

			$q = $pdo->prepare($read);
			$q->execute(array($user));
			$now = $q->fetch(PDO::FETCH_ASSOC);
			$ein = ($now === false) ? 0 : (int) $now['ein'];
			$to += array('active' => '1', 'username' => (string) $ein);

			if ($seen !== null)
			{
				if ($seen['state'] === 'started' && goat_cc_holds($now, $to))
				{
					goat_ops_log_end($pdo, $caller, 'done');
					goat_cc_answer(array('id' => $user, 'ein' => $ein), true);
				}

				goat_ops_unknown('That try did not finish. Send it again as a new one');
			}

			if ($now === false)
				goat_ops_refuse(404, 'missing', 'Crew member not found');
			if ((int) $now['usergroupID'] !== 3 || $user === GOAT_OPS_PLACEHOLDER || $ein <= 0)
				goat_ops_refuse(409, 'crew', 'That is not a crew record with an employee number');
			if (!goat_cc_holds($now, $from))
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');

			$q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?');
			$q->execute(array((string) $ein, $user));

			if ((int) $q->fetchColumn() > 0)
				goat_ops_refuse(409, 'username', 'Somebody else signs in with that employee number');

			foreach ($to as $name => $words)
				if (isset($labels[$name]) && $name !== 'dob')
					goat_ops_fits($pdo, 'users', $name, $words, $labels[$name]);

			goat_ops_log_start($pdo, $caller, $action, $user, json_encode(array('active' => (string) $now['active'] === '1', 'fields' => array_keys($from))), $after);
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-create: before taking back ' . $user . ', ' . $e->getCode());

			if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
				goat_ops_unknown('An earlier try could not be checked');

			goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
		}

		try
		{
			/* What was there is checked again inside the UPDATE, so nothing can slip in between. */
			$where = array('id = ?', 'usergroupID = 3', 'ein = ?');
			$args  = array($user, $ein);

			foreach ($from as $name => $old)
			{
				$where[] = ($name === 'dob') ? "CAST(COALESCE(dob, '0') AS SIGNED) = ?" : 'BINARY CONVERT(COALESCE(`' . $name . "`, '') USING utf8mb4) = BINARY ?";
				$args[]  = $old;
			}

			$q = $pdo->prepare('UPDATE users SET `' . implode('` = ?, `', array_keys($to)) . '` = ? WHERE ' . implode(' AND ', $where));
			$q->execute(array_merge(array_values($to), $args));
			$changed = $q->rowCount();   /* 0 also when nothing was different */

			$q = $pdo->prepare($read);
			$q->execute(array($user));

			if (!goat_cc_holds($q->fetch(PDO::FETCH_ASSOC), $to))
			{
				if ($changed > 0)
					goat_ops_unknown('The details were saved, then changed again');

				goat_ops_log_end($pdo, $caller, 'refused');
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');
			}
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-create: taking back ' . $user . ', ' . $e->getCode());
			goat_ops_unknown('SmartStaff stopped while saving');
		}

		goat_ops_log_end($pdo, $caller, 'done');
		goat_cc_answer(array('id' => $user, 'ein' => $ein), false);
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$action = 'crew.create';
	$who    = (isset($body['candidate']) && is_string($body['candidate'])) ? $body['candidate'] : '';
	$f      = isset($body['fields']) ? $body['fields'] : null;
	$ok     = isset($body['seen']) ? $body['seen'] : null;

	$isID   = preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $who);

	if ($isID && count($body) === 2 && isset($body['find']) && $body['find'] === true)
	{
		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$made = null;

			foreach (goat_cc_tries($pdo, $action, $who) as $row)
			{
				$made = goat_cc_made($pdo, $row);

				if ($made !== null)
					break;
				if ($row['state'] === 'done' || (int) $row['subject_id'] > 0)
					goat_ops_refuse(409, 'lost', 'This applicant had a crew record that can\'t be found');
			}
		}
		catch (PDOException $e)
		{
			error_log('ops-crew-create: find, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not check this applicant');
		}

		die(json_encode(array('ok' => true, 'id' => $made ? $made['id'] : null, 'ein' => $made ? $made['ein'] : null)));
	}

	if ($isID && isset($body['user_id']))
		goat_cc_take_back($caller, $action, $who, $body, $labels);

	if (count($body) !== 3 || !$isID || !is_array($ok) || count($ok) > 200
	    || !is_array($f) || count($f) !== count($labels) || count(array_diff_key($f, $labels)) > 0)
		goat_ops_refuse(400, 'body', 'candidate, seen and every field required');

	foreach ($ok as $id)
		if (!is_int($id) || $id <= 0)
			goat_ops_refuse(400, 'body', 'seen must be user ids');

	$values = array();

	foreach ($labels as $name => $label)
	{
		if (!is_string($f[$name]) || strpos($f[$name], "\0") !== false)
			goat_ops_refuse(400, 'body', $name . ' must be text');

		$values[$name] = trim($f[$name]);

		if (preg_match('/[\r\n\t<>]/', $values[$name]))
			goat_ops_refuse(422, 'line', $label . ' must be one line, without < or >');
	}

	if ($values['firstname'] === '' || $values['lastname'] === '')
		goat_ops_refuse(422, 'name', 'First and last name are required');
	if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+\z/', $values['email']))
		goat_ops_refuse(422, 'email', 'An email address is needed for their welcome email');
	if ($values['postcode'] !== '' && !preg_match('/^[0-9]{4}\z/', $values['postcode']))
		goat_ops_refuse(422, 'postcode', 'A postcode has four digits');

	$set   = include(goat_ops_settings_file());
	$check = substr(hash_hmac('sha256', json_encode($values), $set['key_sha256']), 0, 8);
	$after = json_encode(array('candidate' => $who, 'check' => $check));

	$values['dob'] = goat_cc_dob($values['dob']);

	if ($values['dob'] === null)
		goat_ops_refuse(422, 'date', 'That is not a real date of birth');

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$tried = false;   /* has this applicant been tried before, with no known end? */

	try
	{
		$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

		$seen = goat_ops_seen($pdo, $caller, $action, null, $after);

		/* One at a time, until this connection closes. */
		$q = $pdo->query("SELECT GET_LOCK('goat_ops_crew_create', 10)");

		if ((string) $q->fetchColumn() !== '1')
		{
			if ($seen !== null)
				goat_ops_unknown('Another crew record is being made right now');
			goat_ops_refuse(409, 'busy', 'Another crew record is being made right now');
		}

		foreach (goat_cc_tries($pdo, $action, $who) as $row)
		{
			$tried = true;
			$made  = goat_cc_made($pdo, $row);

			if ($made !== null)
			{
				$u = $pdo->prepare("UPDATE goat_web_changes SET state = 'done', subject_id = ?, finished_at = COALESCE(finished_at, ?) WHERE id = ?");
				$u->execute(array($made['id'], date('Y-m-d H:i:s'), (int) $row['id']));
				goat_cc_answer($made, true);
			}

			/* Said to be made, and it isn't there: somebody must look. */
			if ($row['state'] === 'done' || (int) $row['subject_id'] > 0)
				goat_ops_unknown('This applicant had a crew record that can\'t be found');

			/* Broke off before the INSERT, or the INSERT failed: nothing was made. */
			$u = $pdo->prepare("UPDATE goat_web_changes SET state = 'refused', finished_at = ? WHERE id = ?");
			$u->execute(array(date('Y-m-d H:i:s'), (int) $row['id']));
		}

		$tried = false;

		if ($seen !== null)
			goat_ops_refuse(409, 'failed', 'That try made nothing. Send it again as a new one');

		foreach ($values as $name => $words)
			if ($name !== 'dob')
				goat_ops_fits($pdo, 'users', $name, $words, $labels[$name]);

		if ($values['dob'] < 0)
		{
			$q = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
			                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'dob'");

			if (stripos((string) $q->fetchColumn(), 'unsigned') !== false)
				goat_ops_refuse(422, 'date', 'SmartStaff can\'t store a date of birth before 1970');
		}

		/* The page finds near misses. This is the last word on exact ones, active or not.
		/* Names may be stored as HTML (O&#39;Brien). */
		$html = array();

		foreach (array('firstname', 'lastname') as $name)
			$html[$name] = str_replace("'", '&#39;', htmlspecialchars($values[$name], ENT_COMPAT, 'UTF-8'));

		$q = $pdo->prepare('SELECT id FROM users WHERE usergroupID = 3 AND id <> ' . GOAT_OPS_PLACEHOLDER . '
		                       AND (TRIM(email) = ? OR (TRIM(firstname) IN (?, ?) AND TRIM(lastname) IN (?, ?))) ORDER BY id LIMIT 50');
		$q->execute(array($values['email'], $values['firstname'], $html['firstname'], $values['lastname'], $html['lastname']));
		$same = array_values(array_diff(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), $ok));

		if (count($same) > 0)
		{
			http_response_code(409);
			die(json_encode(array('saved' => false, 'code' => 'same', 'ids' => $same, 'error' => 'SmartStaff already has somebody with that name or email')));
		}

		$salt    = sha1(openssl_random_pseudo_bytes(20));
		$values += array(
			'phone' => '', 'phone_work' => '', 'notes' => '', 'info_hash' => '',
			'password'     => sha1(bin2hex(openssl_random_pseudo_bytes(20)) . $salt),
			'salt'         => $salt,
			'active'       => '1',
			'rating'       => 1,
			'paygradeID'   => GOAT_CC_GRADE,
			'usergroupID'  => 3,
			'new_employee' => 'TRUE',
			'updated'      => 1,
			'start_date'   => time()
		);

		$q   = $pdo->query('SELECT COALESCE(MAX(ein), 0) FROM users');
		$ein = (int) $q->fetchColumn() + 1;

		if ($ein < 2)
			goat_ops_refuse(503, 'database', 'SmartStaff could not give the next employee number');

		goat_ops_log_start($pdo, $caller, $action, 0, json_encode(array('ein' => $ein, 'mark' => sha1($salt))), $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-create: before saving, ' . $e->getCode());

		if ($tried || (string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	/* One statement, so nobody can take the number between the look and the INSERT. */
	$cols = array_merge($values, array('ein' => $ein, 'username' => (string) $ein));
	$sql  = 'INSERT INTO users (`' . join('`, `', array_keys($cols)) . '`)
	         SELECT ' . join(', ', array_fill(0, count($cols), '?')) . ' FROM DUAL
	          WHERE NOT EXISTS (SELECT 1 FROM users WHERE ein = ? OR username = ?)';
	$id   = 0;

	try
	{
		$q = $pdo->prepare($sql);
		$q->execute(array_merge(array_values($cols), array($ein, (string) $ein)));

		if ($q->rowCount() !== 1)
		{
			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_refuse(409, 'number', 'Somebody else was given that employee number first');
		}

		$id = (int) $pdo->lastInsertId();
		$q  = $pdo->prepare('UPDATE goat_web_changes SET subject_id = ? WHERE request_id = ?');
		$q->execute(array($id, $caller['request']));

		$q = $pdo->prepare('SELECT * FROM users WHERE id = ?');
		$q->execute(array($id));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		foreach ($cols as $column => $value)
			if ($row === false || (string) $row[$column] !== (string) $value)
				throw new PDOException('stored differently: ' . $column);

		$q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE (ein = ? OR username = ?) AND id <> ?');
		$q->execute(array($ein, (string) $ein, $id));

		if ((int) $q->fetchColumn() !== 0)
			throw new PDOException('the number is shared');
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-create: user ' . $id . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while making the crew record');
	}

	goat_ops_log_end($pdo, $caller, 'done');
	goat_cc_answer(array('id' => $id, 'ein' => $ein), false);

?>
