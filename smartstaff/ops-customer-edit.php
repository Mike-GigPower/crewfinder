<?php

	/*
	/* Changes one customer's or one customer contact's details, for the web GOAT's
	/* server. Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-customers.
	/*
	/* POST {"kind": "customer" | "contact", "id": 12,
	/*       "changes": {"phone": {"from": "03 9000 0000", "to": "03 9000 0001"},
	/*                   "active": {"from": true, "to": false}}}
	/*
	/*   ONLY what was changed. Nothing else on the record is written.
	/*   from   the value as ops-customer-read.php's "one" gave it, untouched
	/*   to     text on one line (a contact's notes may have several). active: true or false.
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 busy | changed | exists   422 name | mobile | email | postcode | line | characters | long
	/* 500 without "saved": it may have been saved. Sending it again under the same
	/* request number is safe.
	/*
	/* A CONTACT is a users row in group 4: crew and staff are never touched. Their
	/* username and password can't be changed here: contacts don't sign in (Mike, 29 Dec).
	/* Which customers a contact belongs to isn't changed here either.
	/*
	/* THE LOG says only "changed" for a contact's notes, not the words.
	/*
	/* Making either inactive changes NO booking, as in update-customer.php.
	/* Bound values, never $db->sc(): that would store "0812" as "812".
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

	/* kind => table, columns (the same names are sent). customers.active is a number,
	/* users.active is text: both hold 1 for active. */
	$kinds = array(
		'customer' => array('customers', array('customer_name', 'phone', 'email', 'address', 'suburb', 'state', 'postcode', 'active')),
		'contact'  => array('users', array('firstname', 'lastname', 'mobile', 'phone', 'email', 'notes', 'active'))
	);

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$kind   = (isset($body['kind']) && is_string($body['kind'])) ? $body['kind'] : '';
	$id     = (isset($body['id']) && is_int($body['id'])) ? $body['id'] : 0;
	$sent   = (isset($body['changes']) && is_array($body['changes'])) ? $body['changes'] : array();

	if (!isset($kinds[$kind]) || $id <= 0 || count($sent) < 1 || count(array_diff(array_keys($sent), $kinds[$kind][1])) > 0)
		goat_ops_refuse(400, 'body', 'kind, id and known changes required');

	$table  = $kinds[$kind][0];
	$mine   = ($kind === 'contact') ? ' AND usergroupID = 4' : '';
	$action = $kind . '.edit';
	$from   = array();
	$to     = array();
	$was    = array();   /* for the log */
	$now    = array();

	foreach ($kinds[$kind][1] as $name)
	{
		if (!array_key_exists($name, $sent))
			continue;

		$c = $sent[$name];

		if (!is_array($c) || !array_key_exists('from', $c) || !array_key_exists('to', $c))
			goat_ops_refuse(400, 'body', $name . ' needs from and to');

		$old = $c['from'];
		$new = $c['to'];

		if ($name === 'active')
		{
			if (!is_bool($old) || !is_bool($new))
				goat_ops_refuse(400, 'body', 'active must be true or false');
		}
		else
		{
			if (!is_string($old) || !is_string($new) || strpos($new, "\0") !== false)
				goat_ops_refuse(400, 'body', $name . ' must be text');

			$new = trim($new);

			if ($name !== 'notes' && preg_match('/[\r\n\t<>]/', $new))
				goat_ops_refuse(422, 'line', 'Each detail must be one line, without < or >');
			if ($name === 'customer_name' && $new === '')
				goat_ops_refuse(422, 'name', 'A customer needs a name');
			if ($name === 'mobile' && $new !== '' && !preg_match('/^\+?[0-9](?: ?[0-9]){7,14}\z/', $new))
				goat_ops_refuse(422, 'mobile', 'That is not a mobile number');
			if ($name === 'email' && $new !== '' && !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+\z/', $new))
				goat_ops_refuse(422, 'email', 'That is not an email address');
			if ($name === 'postcode' && $new !== '' && !preg_match('/^[0-9]{4}\z/', $new))
				goat_ops_refuse(422, 'postcode', 'A postcode has four digits');
		}

		$from[$name] = $old;
		$to[$name]   = $new;
		$was[$name]  = ($name === 'notes') ? 'not kept' : $old;
		$now[$name]  = ($name === 'notes') ? 'changed' : $new;
	}

	$set          = include(goat_ops_settings_file());
	$now['check'] = substr(hash_hmac('sha256', json_encode($to), $set['key_sha256']), 0, 8);

	$before = json_encode($was, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$after  = json_encode($now, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$read  = 'SELECT ' . implode(', ', $kinds[$kind][1]) . ' FROM ' . $table . ' WHERE id = ?' . $mine;
	$holds = function ($row, $values)
	{
		foreach ($values as $name => $v)
			if (($name === 'active' ? (string) $row[$name] === '1' : (string) $row[$name]) !== $v)
				return false;

		return true;
	};
	$fetch = function () use ($pdo, $read, $id)
	{
		$q = $pdo->prepare($read);
		$q->execute(array($id));

		return $q->fetch(PDO::FETCH_ASSOC);
	};

	try
	{
		$q = $pdo->prepare('SELECT GET_LOCK(?, 5)');
		$q->execute(array('goat_' . $kind . '_edit_' . $id));

		$got = ((string) $q->fetchColumn() === '1');

		/* Asked after the wait, so a twin of this request has finished by now. */
		$seen = goat_ops_seen($pdo, $caller, $action, $id, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] !== 'started')
			goat_ops_refuse(409, 'changed', 'This change was already refused');
		if (!$got && $seen !== null)
			goat_ops_unknown('These details are being changed right now');
		if (!$got)
			goat_ops_refuse(409, 'busy', 'These details are being changed right now');

		$row   = $fetch();
		$saved = ($seen !== null && $row !== false && $holds($row, $to));   /* by an earlier try */

		if ($seen !== null && !$saved && ($row === false || !$holds($row, $from)))
			goat_ops_unknown('The details have changed since the first try');

		if ($seen === null)
		{
			if ($row === false)
				goat_ops_refuse(404, 'missing', 'That ' . $kind . ' was not found');
			if (!$holds($row, $from))
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');

			$next = array_merge($row, $to);

			if ($kind === 'contact' && trim($next['firstname'] . $next['lastname']) === '')
				goat_ops_refuse(422, 'name', 'A contact needs a name');

			foreach ($to as $name => $new)
				if ($name !== 'active')
					goat_ops_fits($pdo, $table, $name, $new, 'The ' . str_replace('_', ' ', $name));

			/* Two active customers with one name can't be told apart in the booking form. */
			if (isset($to['customer_name']))
			{
				$html = str_replace("'", '&#39;', htmlspecialchars($to['customer_name'], ENT_COMPAT, 'UTF-8'));
				$q    = $pdo->prepare('SELECT COUNT(*) FROM customers WHERE active = 1 AND id <> ? AND customer_name IN (?, ?)');
				$q->execute(array($id, $to['customer_name'], $html));

				if ((int) $q->fetchColumn() > 0)
					goat_ops_refuse(409, 'exists', 'Another active customer has that name');
			}

			goat_ops_log_start($pdo, $caller, $action, $id, $before, $after);
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-customer-edit: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000' || (isset($seen) && $seen !== null))
			goat_ops_unknown('The same change is already being made');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this change');
	}

	try
	{
		if (!$saved)
		{
			/* Every check again, inside the UPDATE, so nothing can slip in between. */
			$cols  = array();
			$where = '';
			$args  = array();
			$last  = array($id);

			foreach ($to as $name => $new)
			{
				$cols[] = $name . ' = ?';

				if ($name === 'active')
				{
					$args[] = $new ? '1' : '0';
					$where .= " AND COALESCE(active, '') " . ($from[$name] ? '=' : '<>') . " '1'";
				}
				else
				{
					/* Byte for byte: the column may be latin1, and = ignores capitals. */
					$args[] = $new;
					$where .= ' AND BINARY CONVERT(COALESCE(' . $name . ", '') USING utf8mb4) = BINARY ?";
					$last[] = $from[$name];
				}
			}

			$q = $pdo->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $cols) . ' WHERE id = ?' . $mine . $where);
			$q->execute(array_merge($args, $last));
			$changed = $q->rowCount();   /* 0 also when nothing was different */
			$row     = $fetch();

			if ($row === false || !$holds($row, $to))
			{
				/* Saved, then different: somebody else saved straight after. Left 'started'. */
				if ($changed > 0)
					goat_ops_unknown('The details were saved, then changed again');

				goat_ops_log_end($pdo, $caller, 'refused');
				goat_ops_refuse(409, 'changed', 'The details have changed since they were read');
			}
		}
	}
	catch (PDOException $e)
	{
		error_log('ops-customer-edit: ' . $kind . ' ' . $id . ', ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
