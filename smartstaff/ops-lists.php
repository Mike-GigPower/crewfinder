<?php

	/*
	/* The lists behind the scenes, for the web GOAT: venues, kinds of induction and kinds of
	/* licence. Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-lists.
	/*
	/* POST, JSON.
	/*   {"kind": "get"}
	/*      {"ok":true,"warn_default":14,
	/*       "venues":     [{"id","seen","name","address","suburb","state","postcode","induction","active","ahead"}],
	/*       "inductions": [{"id","seen","code","title","months","warn","checker","published","crew_note",
	/*                       "ops_note","links":[{"kind","label","url"}],"keywords":[...],"sort","venue_ids":[...]}],
	/*       "licences":   [{"id","seen","code","name","group","mode","months","certified","published","sort",
	/*                       "notes","holders","undated","expired","soon"}]}
	/*      ahead: bookings there from today. holders and the three after it count active crew: undated
	/*      has one with no expiry date, expired and soon (60 days) go by the one that lasts longest
	/*   {"kind": "preview", "id": 3, "months": 24, "warn": null}
	/*      {"ok":true,"total":120,"expired":4,"soon":2,"complete":30}   who'd change, and to what
	/*   {"kind": "venue" | "induction" | "licence", "id": 3, "seen": "...", "fields": {...}}
	/*      fields: ONLY what changes, by the names above
	/*   {"kind": "induction" | "licence", "id": 0, "seen": "", "fields": {...}}   a new one: every
	/*      field, and its code, which never changes after. A venue is added by ops-record-add.php
	/*
	/* 200 {"ok":true,"saved":true,"id":3}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   404 missing   409 changed | code (that code is in use) | taken (a venue has another induction;
	/*   "venue_id" and "title" say which)   422 name | line | months | group | link | word | venue |
	/*   long | characters
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE RULES ARE update-venue.php's, save-induction-catalogue.php's and save-licence-catalogue.php's,
	/* which the desktop uses. Change both or neither. Different on purpose: nobody's change is written
	/* over (seen), only the covers that change are touched, and nothing can be deleted here: a venue
	/* is made inactive, and a kind of induction or licence unpublished.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once(dirname(__FILE__) . '/induction-expiry-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* field => array(column, type). line: one line of text. text: may have several. */
	$lists = array(
		'venue' => array('venues', array(
			'name'      => array('venue', 'line'),    'address' => array('address', 'line'),
			'suburb'    => array('suburb', 'line'),   'state'   => array('state', 'line'),
			'postcode'  => array('postcode', 'line'), 'induction' => array('has_induction', 'flag'),
			'active'    => array('active', 'flag'))),
		'induction' => array('venue_induction_catalogue', array(
			'code'      => array('code', 'code'),           'title'     => array('title', 'line'),
			'months'    => array('validity_months', 'int'), 'warn'      => array('warn_days', 'int'),
			'checker'   => array('show_in_checker', 'flag'), 'published' => array('published', 'flag'),
			'crew_note' => array('crew_note', 'text'),      'ops_note'  => array('ops_note', 'text'),
			'links'     => array('links', 'list'),          'keywords'  => array('match_keywords', 'list'),
			'sort'      => array('sort_order', 'int'),      'venue_ids' => array('', 'list'))),
		'licence' => array('licence_catalogue', array(
			'code'      => array('code', 'code'),           'name'      => array('name', 'line'),
			'group'     => array('grp', 'line'),            'mode'      => array('expiry_mode', 'line'),
			'months'    => array('validity_months', 'int'), 'certified' => array('require_certified', 'flag'),
			'published' => array('published', 'flag'),      'sort'      => array('sort_order', 'int'),
			'notes'     => array('notes', 'text')))
	);

	/* A row as text, with an induction's venues, and its mark: changes whenever anything in it does. */
	function goat_ls_mark($row)
	{
		ksort($row);

		foreach ($row as $k => $v)
			$row[$k] = $v === null ? null : (is_array($v) ? $v : bin2hex((string) $v));

		return hash('sha256', json_encode($row));
	}

	function goat_ls_covers($pdo)
	{
		$of = array();

		foreach ($pdo->query('SELECT catalogue_id, venue_id FROM venue_induction_covers ORDER BY venue_id')->fetchAll(PDO::FETCH_NUM) as $r)
			$of[(int) $r[0]][] = (int) $r[1];

		return $of;
	}

	/* One row as it goes to the web, by the names above. */
	function goat_ls_shown($fields, $row)
	{
		$out = array('id' => (int) $row['id'], 'seen' => goat_ls_mark($row));

		foreach ($fields as $f => $c)
		{
			$v = $f === 'venue_ids' ? $row['venue_ids'] : $row[$c[0]];

			if ($c[1] === 'flag')
				$v = (int) $v === 1;
			else if ($c[1] === 'int')
				$v = $v === null ? null : (int) $v;
			else if ($f === 'links')
			{
				$v = json_decode((string) $v, true);
				$v = is_array($v) ? array_values(array_filter($v, 'is_array')) : array();
			}
			else if ($f === 'keywords')
				$v = array_values(array_filter(array_map('trim', explode(',', strtolower((string) $v))), 'strlen'));
			else if ($f !== 'venue_ids')
				$v = (string) $v;

			$out[$f] = $v;
		}

		return $out;
	}

	$caller = goat_ops_write_caller();
	$what   = goat_ops_body();
	$kind   = isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	/* ---- looking ---- */

	if ($kind === 'get' && count($what) === 1)
	{
		try
		{
			$out    = array('ok' => true, 'warn_default' => GOAT_INDUCTION_WARN_DEFAULT, 'venues' => array(), 'inductions' => array(), 'licences' => array());
			$covers = goat_ls_covers($pdo);
			$ahead  = array();
			$held   = array();
			$today  = strtotime('today');

			$q = $pdo->prepare('SELECT venueID, COUNT(*) FROM bookings WHERE hidden = 0 AND creation_date >= ? GROUP BY venueID');
			$q->execute(array($today));

			foreach ($q->fetchAll(PDO::FETCH_NUM) as $r)
				$ahead[(int) $r[0]] = (int) $r[1];

			/* An induction sits in the same table, and isn't a licence. */
			$q = $pdo->query("SELECT l.type_canonical AS code, l.`user` AS user, l.date_expiry AS ends FROM user_licenses l
			                    JOIN users u ON u.id = l.`user` AND u.usergroupID = 3 AND u.active = '1'
			                   WHERE l.type_canonical IS NOT NULL AND (l.venue IS NULL OR l.venue = 0 OR l.venue = '') AND l.`type` <> 'Induction Certificate'");

			while ($r = $q->fetch(PDO::FETCH_ASSOC))
			{
				$ends = ($r['ends'] === null || $r['ends'] === '' || $r['ends'] === '0000-00-00') ? false : strtotime($r['ends']);
				$p    = &$held[$r['code']][$r['user']];
				$p    = array('undated' => !empty($p['undated']) || $ends === false, 'ends' => max(isset($p['ends']) ? $p['ends'] : 0, (int) $ends));
				unset($p);
			}

			foreach ($pdo->query('SELECT * FROM venues ORDER BY venue, id')->fetchAll(PDO::FETCH_ASSOC) as $row)
				$out['venues'][] = goat_ls_shown($lists['venue'][1], $row) + array('ahead' => isset($ahead[(int) $row['id']]) ? $ahead[(int) $row['id']] : 0);

			foreach ($pdo->query('SELECT * FROM venue_induction_catalogue ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC) as $row)
				$out['inductions'][] = goat_ls_shown($lists['induction'][1], $row + array('venue_ids' => isset($covers[(int) $row['id']]) ? $covers[(int) $row['id']] : array()));

			foreach ($pdo->query('SELECT * FROM licence_catalogue ORDER BY sort_order, code')->fetchAll(PDO::FETCH_ASSOC) as $row)
			{
				$n = array('holders' => 0, 'undated' => 0, 'expired' => 0, 'soon' => 0);

				foreach (isset($held[$row['code']]) ? $held[$row['code']] : array() as $p)
				{
					$days = (int) floor(($p['ends'] - time()) / 86400);
					$n['holders']++;
					$n['undated'] += $p['undated'] ? 1 : 0;
					$n['expired'] += $p['ends'] > 0 && $days < 0 ? 1 : 0;
					$n['soon']    += $p['ends'] > 0 && $days >= 0 && $days <= 60 ? 1 : 0;
				}

				$out['licences'][] = goat_ls_shown($lists['licence'][1], $row) + $n;
			}

			$json = json_encode($out);

			if ($json === false)
				throw new PDOException('not text');

			die($json);
		}
		catch (PDOException $e)
		{
			error_log('ops-lists: get, ' . $e->getMessage());
			goat_ops_refuse(503, 'database', 'SmartStaff could not read its lists');
		}
	}

	$id = isset($what['id']) ? $what['id'] : null;

	if (!is_int($id) || $id < 0)
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	$years = function ($v) { return is_int($v) && $v >= 1 && $v <= 240; };
	$warns = function ($v) { return $v === null || (is_int($v) && $v >= 0 && $v <= 365); };

	if ($kind === 'preview' && count($what) === 4 && $id > 0 && isset($what['months']) && $years($what['months']) && array_key_exists('warn', $what) && $warns($what['warn']))
	{
		try
		{
			$q = $pdo->prepare('SELECT validity_months, warn_days FROM venue_induction_catalogue WHERE id = ?');
			$q->execute(array($id));
			$row = $q->fetch(PDO::FETCH_ASSOC);

			if ($row === false)
				goat_ops_refuse(404, 'missing', 'That kind of induction is not there');

			$q = $pdo->prepare('SELECT i.complete_date FROM crew_venue_induction i JOIN venue_induction_covers c ON c.venue_id = i.venue_id
			                     WHERE c.catalogue_id = ? AND i.complete_date > 0');
			$q->execute(array($id));
			$n = array('total' => 0, 'Expired' => 0, 'Expiring Soon' => 0, 'Complete' => 0);

			foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $done)
			{
				$was = goat_induction_status(goat_induction_expiry_ts($done, goat_induction_months($row['validity_months'])), goat_induction_warn_days($row['warn_days']), time());
				$now = goat_induction_status(goat_induction_expiry_ts($done, $what['months']), goat_induction_warn_days($what['warn']), time());
				$n['total']++;

				if ($was !== $now)
					$n[$now]++;
			}

			die(json_encode(array('ok' => true, 'total' => $n['total'], 'expired' => $n['Expired'], 'soon' => $n['Expiring Soon'], 'complete' => $n['Complete'])));
		}
		catch (PDOException $e)
		{
			error_log('ops-lists: preview, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'SmartStaff could not work that out');
		}
	}

	/* ---- what was sent ---- */

	$given = isset($what['fields']) ? $what['fields'] : null;
	$new   = $id === 0;

	if (!isset($lists[$kind]) || count($what) !== 4 || !isset($what['seen']) || !is_string($what['seen']) || !preg_match($new ? '/^\z/' : '/^[0-9a-f]{64}\z/', $what['seen'])
	    || !is_array($given) || count($given) === 0 || ($new && $kind === 'venue') || count(array_diff_key($given, $lists[$kind][1])) > 0
	    || ($new ? count($given) !== count($lists[$kind][1]) : isset($given['code'])))
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	list($table, $fields) = $lists[$kind];
	$set = array();   /* column => what goes in it */

	foreach ($given as $f => $v)
	{
		$type  = $fields[$f][1];
		$right = $type === 'flag' ? is_bool($v) : ($type === 'int' ? $v === null || is_int($v) : ($type === 'list' ? is_array($v) && array_values($v) === $v : is_string($v)));

		if (!$right)
			goat_ops_refuse(400, 'body', $f . ' has the wrong type');

		if (is_string($v))
		{
			$v = trim($v);

			if (preg_match($type === 'text' ? '/[\x00-\x08\x0b\x0c\x0e-\x1f]/' : '/[\x00-\x1f<>]/', $v))
				goat_ops_refuse(422, 'line', 'The ' . $f . ' has something in it that can\'t be kept');
			if ($v === '' && ($f === 'name' || $f === 'title'))
				goat_ops_refuse(422, 'name', 'It needs a name');
			if ($type === 'code' && !preg_match('/^[A-Z0-9]{1,64}\z/', $v))
				goat_ops_refuse(422, 'name', 'The code is capital letters and numbers only');
		}

		if (($f === 'warn' && !$warns($v)) || ($f === 'sort' && ($v === null || abs($v) > 1000000)) || ($kind === 'induction' && $f === 'months' && !$years($v)))
			goat_ops_refuse(422, 'months', 'The ' . $f . ' is out of range');

		if ($f === 'links')
		{
			foreach ($v as $i => $l)
			{
				if (!is_array($l) || count($l) !== 3 || !isset($l['kind'], $l['label'], $l['url']) || !is_string($l['label']) || !is_string($l['url'])
				    || !in_array($l['kind'], array('register', 'sitemap', 'info', 'parking', 'contact', 'entry'), true))
					goat_ops_refuse(400, 'body', 'A link is not right');
				if (!preg_match('/^(https?:\/\/|mailto:|tel:)[^\s<>"]+\z/', $l['url']) || trim($l['label']) === '' || preg_match('/[\x00-\x1f<>]/', $l['label']))
					goat_ops_refuse(422, 'link', 'Each link needs a label, and an address that starts with https://');
			}

			$v = json_encode($v, JSON_UNESCAPED_SLASHES);
		}

		if ($f === 'keywords')
		{
			foreach ($v as $i => $w)
			{
				if (!is_string($w))
					goat_ops_refuse(400, 'body', 'A word is not right');
				if (trim($w) === '' || preg_match('/[\x00-\x1f,<>]/', $w))
					goat_ops_refuse(422, 'word', 'A matching word can\'t be empty or have a comma in it');

				$v[$i] = strtolower(trim($w));
			}

			$v = implode(',', array_values(array_unique($v)));
		}

		if ($f === 'venue_ids')
		{
			if (count(array_filter($v, 'is_int')) !== count($v) || count(array_unique($v)) !== count($v) || ($v && min($v) < 1))
				goat_ops_refuse(400, 'body', 'A venue is not right');
			continue;
		}

		$set[$fields[$f][0]] = $type === 'flag' ? ($v ? 1 : 0) : $v;
	}

	/* A licence's expiry goes together, so it can't be left half changed. */
	if ($kind === 'licence' && (isset($given['mode']) || array_key_exists('months', $given)))
	{
		if (!isset($given['mode'], $given['certified']) || !array_key_exists('months', $given) || !in_array($given['mode'], array('none', 'date', 'period'), true))
			goat_ops_refuse(400, 'body', 'mode, months and certified go together');
		if ($given['mode'] === 'period' ? !$years($given['months']) || !$given['certified'] : $given['months'] !== null)
			goat_ops_refuse(422, 'months', 'A fixed period needs a number of months, and nothing else has one');
	}

	/* ---- saving ---- */

	$action = 'list.' . $kind . ($new ? '.add' : '.edit');
	$after  = json_encode(array('fields' => $given, 'seen' => $what['seen']));
	$seen   = null;
	$before = '';

	try
	{
		$seen = goat_ops_seen($pdo, $caller, $action, $new ? null : $id, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die(json_encode(array('ok' => true, 'saved' => true, 'repeat' => true, 'id' => (int) $seen['subject_id'])));
		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This was already refused');

		/* One change to a list at a time. Let go when this ends. */
		$q = $pdo->query("SELECT GET_LOCK('goat_ops_lists', 10)");

		if ((string) $q->fetchColumn() !== '1')
			goat_ops_refuse(503, 'database', 'Something else is being changed right now');

		$q->closeCursor();
		$covers = $kind === 'induction' ? goat_ls_covers($pdo) : array();
		$row    = null;

		if (!$new || ($seen !== null && $seen['state'] === 'started'))
		{
			$q = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE ' . ($new ? 'code' : 'id') . ' = ?');
			$q->execute(array($new ? $set['code'] : $id));
			$row = $q->fetch(PDO::FETCH_ASSOC);
			$row = $row === false ? null : $row;
		}

		if (!$new && $row === null)
			goat_ops_refuse(404, 'missing', 'That is not there any more');
		if ($row !== null && $kind === 'induction')
			$row['venue_ids'] = isset($covers[(int) $row['id']]) ? $covers[(int) $row['id']] : array();

		if ($seen !== null)
		{
			/* An earlier try of this very request that didn't say how it went. */
			$same = $row !== null;

			foreach ($set as $c => $v)
				$same = $same && ($v === null ? $row[$c] === null : (string) $row[$c] === (string) $v);

			if ($same && isset($given['venue_ids']))
				$same = count(array_diff($given['venue_ids'], $row['venue_ids'])) + count(array_diff($row['venue_ids'], $given['venue_ids'])) === 0;

			if ($same)
			{
				goat_ops_log_end($pdo, $caller, 'done');
				die(json_encode(array('ok' => true, 'saved' => true, 'id' => (int) $row['id'])));
			}

			if ($new ? $row !== null : goat_ls_mark($row) !== $what['seen'])
				goat_ops_unknown('An earlier try may have saved part of this');
		}

		if (!$new && goat_ls_mark($row) !== $what['seen'])
			goat_ops_refuse(409, 'changed', 'It has changed since it was read');

		if ($new)
		{
			$q = $pdo->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE code = ?');
			$q->execute(array($set['code']));

			if ((int) $q->fetchColumn() > 0)
				goat_ops_refuse(409, 'code', 'That code is in use');
		}

		/* A new group would need a place in the order, and there is nowhere to say one. */
		if (isset($set['grp']))
		{
			$q = $pdo->prepare('SELECT COUNT(*) FROM licence_catalogue WHERE BINARY grp = ?');
			$q->execute(array($set['grp']));

			if ((int) $q->fetchColumn() === 0)
				goat_ops_refuse(422, 'group', 'That is not one of the groups');
		}

		$had   = $row !== null && isset($row['venue_ids']) ? $row['venue_ids'] : array();
		$add   = isset($given['venue_ids']) ? array_values(array_diff($given['venue_ids'], $had)) : array();
		$drop  = isset($given['venue_ids']) ? array_values(array_diff($had, $given['venue_ids'])) : array();

		foreach ($add as $venue)
		{
			$q = $pdo->prepare('SELECT v.id, k.title FROM venues v LEFT JOIN venue_induction_covers c ON c.venue_id = v.id
			                      LEFT JOIN venue_induction_catalogue k ON k.id = c.catalogue_id WHERE v.id = ?');
			$q->execute(array($venue));
			$there = $q->fetch(PDO::FETCH_ASSOC);

			if ($there === false)
				goat_ops_refuse(422, 'venue', 'One of those venues is not there');

			if ($there['title'] !== null)
			{
				http_response_code(409);
				die(json_encode(array('saved' => false, 'code' => 'taken', 'venue_id' => $venue, 'title' => $there['title'], 'error' => 'That venue has an induction already')));
			}
		}

		foreach ($set as $c => $v)
			if (is_string($v) && $c !== 'expiry_mode')
				goat_ops_fits($pdo, $table, $c, $v, 'The ' . str_replace('_', ' ', $c));

		if ($row !== null)
		{
			$before = json_encode(array_intersect_key(goat_ls_shown($fields, $row), $given));
			$before = $before === false ? '' : $before;
		}

		if ($kind === 'induction' && !$new && isset($set['validity_months']) && (int) $row['validity_months'] !== $set['validity_months'])
			$set['validity_changed_at'] = date('Y-m-d H:i:s');

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, $action, $id, $before, $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-lists: before saving, ' . $e->getCode());

		if ($seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not read, check or log this');
	}

	try
	{
		$pdo->beginTransaction();

		if ($new)
		{
			$q = $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($set)) . '`) VALUES (?' . str_repeat(', ?', count($set) - 1) . ')');
			$q->execute(array_values($set));
			$id = (int) $pdo->lastInsertId();

			$q = $pdo->prepare('UPDATE goat_web_changes SET subject_id = ? WHERE request_id = ?');
			$q->execute(array($id, $caller['request']));
		}
		else if (count($set) > 0)
		{
			$q = $pdo->prepare('UPDATE `' . $table . '` SET `' . implode('` = ?, `', array_keys($set)) . '` = ? WHERE id = ?');
			$q->execute(array_merge(array_values($set), array($id)));
		}

		foreach ($drop as $venue)
		{
			$q = $pdo->prepare('DELETE FROM venue_induction_covers WHERE catalogue_id = ? AND venue_id = ?');
			$q->execute(array($id, $venue));
		}

		foreach ($add as $venue)
		{
			$q = $pdo->prepare('INSERT INTO venue_induction_covers (catalogue_id, venue_id) VALUES (?, ?)');
			$q->execute(array($id, $venue));
		}

		$pdo->commit();
	}
	catch (PDOException $e)
	{
		error_log('ops-lists: ' . $action . ' ' . $id . ', ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo json_encode(array('ok' => true, 'saved' => true, 'id' => $id));

?>
