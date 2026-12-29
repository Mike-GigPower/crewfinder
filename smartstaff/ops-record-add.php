<?php

	/*
	/* Adds a customer, contact or venue for the web GOAT's booking form. Read
	/* ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-create-booking.
	/*
	/* POST {"kind": "customer", "fields": {"name": "", "phone": "", "email": ""}}
	/*      {"kind": "contact",  "fields": {"customer_id": 1, "firstname": "", "lastname": "",
	/*                                      "mobile": "", "email": ""}}
	/*      {"kind": "venue",    "fields": {"name": "", "address": "", "suburb": "",
	/*                                      "state": "", "postcode": "", "induction": false}}
	/*
	/*   Every field is required, blank or not, and no other is taken.
	/*
	/* 200 {"ok":true,"saved":true,"id":1}
	/* Refused, nothing added: {"saved":false,"code":...,"error":...}
	/*   409 exists (with "id")   422 name | line | record | characters | long
	/* 500 without "saved": it may have been added.
	/*
	/* DIFFERENT FROM SmartStaff's add-*.php, on purpose:
	/*   customer   no sign-in account. SmartStaff makes one with a blank username and
	/*              password, for a customer portal nobody uses (all switched off 4 Nov).
	/*   contact    never signs in either (Mike, 29 Dec). users.username must be unique, so
	/*              one is made up, with a random password that is not kept. Linked to
	/*              its customer as the default, which update-contact.php does too.
	/*   all        < and > are refused, not stripped, and quotes are kept as typed.
	/*
	/* The other columns are left to the database, as SmartStaff does, so this
	/* connection drops strict mode; goat_ops_fits() has checked every word first.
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

	/* field sent => column */
	$kinds = array(
		'customer' => array('name' => 'customer_name', 'phone' => 'phone', 'email' => 'email'),
		'contact'  => array('customer_id' => null, 'firstname' => 'firstname', 'lastname' => 'lastname',
		                    'mobile' => 'mobile', 'email' => 'email'),
		'venue'    => array('name' => 'venue', 'address' => 'address', 'suburb' => 'suburb',
		                    'state' => 'state', 'postcode' => 'postcode', 'induction' => null)
	);
	$tables = array('customer' => 'customers', 'contact' => 'users', 'venue' => 'venues');

	function goat_ra_insert($pdo, $table, $values)
	{
		$q = $pdo->prepare('INSERT INTO ' . $table . ' (`' . join('`, `', array_keys($values)) . '`)
		                    VALUES (' . join(', ', array_fill(0, count($values), '?')) . ')');
		$q->execute(array_values($values));

		return (int) $pdo->lastInsertId();
	}

	/* firstname.lastname, then firstname.lastname2 and so on. */
	function goat_ra_username($pdo, $first, $last)
	{
		$plain = trim(preg_replace('/[^a-z0-9.]+/', '', strtolower($first . '.' . $last)), '.');
		$plain = substr($plain === '' ? 'contact' : $plain, 0, 40);
		$q     = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');

		for ($n = 1; $n < 1000; $n++)
		{
			$name = $plain . ($n > 1 ? $n : '');
			$q->execute(array($name));

			if ((int) $q->fetchColumn() === 0)
				return $name;
		}

		throw new PDOException('no free username');
	}

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$kind   = (isset($body['kind']) && is_string($body['kind'])) ? $body['kind'] : '';
	$f      = isset($body['fields']) ? $body['fields'] : null;

	if (count($body) !== 2 || !isset($kinds[$kind]) || !is_array($f)
	    || count($f) !== count($kinds[$kind]) || count(array_diff_key($f, $kinds[$kind])) > 0)
		goat_ops_refuse(400, 'body', 'kind and its fields required');

	$values = array();

	foreach ($kinds[$kind] as $field => $column)
	{
		if ($column === null)
			continue;
		if (!is_string($f[$field]) || strpos($f[$field], "\0") !== false)
			goat_ops_refuse(400, 'body', $field . ' must be text');

		$values[$column] = trim($f[$field]);

		if (preg_match('/[\r\n\t<>]/', $values[$column]))
			goat_ops_refuse(422, 'line', 'The ' . $field . ' must be one line, without < or >');
	}

	if (($kind === 'contact' && (!is_int($f['customer_id']) || $f['customer_id'] <= 0))
	    || ($kind === 'venue' && !is_bool($f['induction'])))
		goat_ops_refuse(400, 'body', 'A field has the wrong type');
	if ($kind === 'contact' ? ($values['firstname'] . $values['lastname'] === '') : (reset($values) === ''))
		goat_ops_refuse(422, 'name', 'A ' . $kind . ' needs a name');

	$action = $kind . '.add';
	$after  = json_encode($f, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		$pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

		$seen = goat_ops_seen($pdo, $caller, $action, null, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true, 'id' => (int) $seen['subject_id'])));
		if ($seen !== null && $seen['state'] === 'started')
			goat_ops_unknown('An earlier try at this did not finish');
		if ($seen !== null)
			goat_ops_refuse(409, 'failed', 'This was already refused');

		/* One add at a time, so two can't take the same name. */
		$q = $pdo->query("SELECT GET_LOCK('goat_ops_record_add', 5)");

		if ((string) $q->fetchColumn() !== '1')
			goat_ops_refuse(409, 'busy', 'Something else is being added right now');

		if ($kind === 'contact')
		{
			$q = $pdo->prepare('SELECT active FROM customers WHERE id = ?');
			$q->execute(array($f['customer_id']));

			if ((int) $q->fetchColumn() !== 1)
				goat_ops_refuse(422, 'record', 'That customer is not in SmartStaff\'s active list');
		}

		foreach ($values as $column => $words)
			goat_ops_fits($pdo, $tables[$kind], $column, $words, 'The ' . str_replace('_', ' ', $column));

		/* Already there and active? Names may be stored as HTML (O&#39;Brien). */
		$html = array();

		foreach ($values as $column => $words)
			$html[$column] = str_replace("'", '&#39;', htmlspecialchars($words, ENT_COMPAT, 'UTF-8'));

		if ($kind === 'customer')
		{
			$sql  = 'SELECT id FROM customers WHERE active = 1 AND customer_name IN (?, ?)';
			$args = array($values['customer_name'], $html['customer_name']);
		}
		else if ($kind === 'venue')
		{
			$sql  = 'SELECT id FROM venues WHERE active = 1 AND venue IN (?, ?) AND suburb IN (?, ?)';
			$args = array($values['venue'], $html['venue'], $values['suburb'], $html['suburb']);
		}
		else
		{
			$sql  = "SELECT u.id FROM users u JOIN customer_map m ON m.userID = u.id AND m.customerID = ?
			          WHERE u.usergroupID = 4 AND u.active = '1' AND u.firstname IN (?, ?) AND u.lastname IN (?, ?)";
			$args = array($f['customer_id'], $values['firstname'], $html['firstname'], $values['lastname'], $html['lastname']);
		}

		$q = $pdo->prepare($sql . ' LIMIT 1');
		$q->execute($args);
		$there = $q->fetchColumn();

		if ($there !== false)
		{
			http_response_code(409);
			die(json_encode(array('saved' => false, 'code' => 'exists', 'id' => (int) $there,
			                      'error' => 'SmartStaff already has that ' . $kind)));
		}

		if ($kind === 'customer')
			$values += array('active' => 1, 'user_id' => 0, 'new_customer' => 1, 'updated' => 1);
		else if ($kind === 'venue')
			$values += array('active' => 1, 'has_induction' => $f['induction'] ? 1 : 0);
		else
		{
			$salt    = sha1(openssl_random_pseudo_bytes(20));
			$values += array(
				'username'    => goat_ra_username($pdo, $values['firstname'], $values['lastname']),
				'password'    => sha1(bin2hex(openssl_random_pseudo_bytes(20)) . $salt),
				'salt'        => $salt,
				'active'      => '1',
				'usergroupID' => 4,
				'start_date'  => time()
			);
		}

		goat_ops_log_start($pdo, $caller, $action, 0, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-record-add: before saving, ' . $e->getCode());

		if ((string) $e->getCode() === '23000')
			goat_ops_unknown('The same thing is already being added');

		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	$id = 0;

	try
	{
		$id = goat_ra_insert($pdo, $tables[$kind], $values);

		$q = $pdo->prepare('UPDATE goat_web_changes SET subject_id = ? WHERE request_id = ?');
		$q->execute(array($id, $caller['request']));

		if ($kind === 'contact')
			goat_ra_insert($pdo, 'customer_map', array('customerID' => $f['customer_id'], 'userID' => $id, 'default' => 1));

		$q = $pdo->prepare('SELECT * FROM ' . $tables[$kind] . ' WHERE id = ?');
		$q->execute(array($id));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		foreach ($values as $column => $value)
			if ($row === false || (string) $row[$column] !== (string) $value)
				throw new PDOException('stored differently: ' . $column);
	}
	catch (PDOException $e)
	{
		error_log('ops-record-add: ' . $kind . ' ' . $id . ', ' . $e->getCode() . ' ' . ($e->getCode() ? '' : $e->getMessage()));
		goat_ops_unknown('SmartStaff stopped while adding the ' . $kind);
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode(array('ok' => true, 'saved' => true, 'id' => $id));

?>
