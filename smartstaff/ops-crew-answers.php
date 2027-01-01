<?php

	/*
	/* A crew member's own two answers, for the web GOAT: what they can't eat, and whether they
	/* have a vehicle for regional events. Read ops-write-lib.php first. GOAT 27 project doc:
	/* DESIGN-web-crew-answers.
	/*
	/* POST, JSON.
	/*   {"kind": "get", "user_id": 5925}
	/*      {"ok":true,"options":[{"code","label","note"}],"question":"...",
	/*       "dietary":{"state","options":[...],"note","agreed","at","from","seen"},
	/*       "vehicle":{"has","agreed","at","from","seen"}}
	/*      options: every choice, in order; note: it needs one. state: "declared", "none" or
	/*      "not_answered". has: true, false, or null for not answered. agreed: they've said so
	/*      themselves. from: "crewhub", "apply", "goat", "migrated" or "". seen: "" for no answer.
	/*   {"kind": "dietary", "user_id": 5925, "seen": "...", "state": "declared", "options": ["vegan"], "note": ""}
	/*      state: "declared", or "none" with no options and no note
	/*   {"kind": "vehicle", "user_id": 5925, "seen": "...", "has": true}
	/*
	/* 200 {"ok":true,"saved":true}
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 crew   404 missing   409 changed   422 options | note | long | characters
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* THE RULES ARE dietary-set.php's AND transport-set.php's for the office: an answer from here
	/* is the office's, and NEVER counts as the crew member agreeing. What they agreed to before
	/* stays agreed. Change both or neither. Not for a record that isn't crew, which
	/* dietary-set.php allows.
	/*
	/* THE LOG says who, whose and which, and none of the answer.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. No mbstring.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once(dirname(__FILE__) . '/dietary-lib.php');
	include_once(dirname(__FILE__) . '/transport-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$tables = array('dietary' => 'crew_dietary', 'vehicle' => 'crew_transport');

	/* The row, and its mark: changes whenever anything in it does. */
	function goat_ca_row($pdo, $table, $user, $lock)
	{
		$q = $pdo->prepare('SELECT * FROM ' . $table . ' WHERE user_id = ?' . ($lock ? ' FOR UPDATE' : ''));
		$q->execute(array($user));
		$row = $q->fetch(PDO::FETCH_ASSOC);

		if ($row === false)
			return array(null, '');

		ksort($row);

		foreach ($row as $k => $v)
			$row[$k] = $v === null ? null : (string) $v;

		return array($row, hash('sha256', json_encode($row)));
	}

	$caller = goat_ops_write_caller();
	$what   = goat_ops_body();
	$kind   = isset($what['kind']) && is_string($what['kind']) ? $what['kind'] : '';
	$fields = array('get' => array(), 'dietary' => array('seen', 'state', 'options', 'note'), 'vehicle' => array('seen', 'has'));

	if (!isset($fields[$kind]) || count($what) !== count($fields[$kind]) + 2 || !isset($what['user_id']) || !is_int($what['user_id']) || $what['user_id'] < 1)
		goat_ops_refuse(400, 'body', 'That is not something this can do');

	foreach ($fields[$kind] as $f)
	{
		$v    = isset($what[$f]) ? $what[$f] : null;
		$fits = $f === 'has' ? is_bool($v) : ($f === 'options' ? is_array($v) : is_string($v));

		if ($f === 'state')
			$fits = $v === 'declared' || $v === 'none';
		if ($f === 'seen')
			$fits = is_string($v) && ($v === '' || preg_match('/^[0-9a-f]{64}\z/', $v));
		if (!$fits)
			goat_ops_refuse(400, 'body', $f . ' is not right');
	}

	$user  = $what['user_id'];
	$vocab = goat_dietary_options();
	$set   = null;

	if ($kind === 'vehicle')
		$set = array('has_vehicle' => $what['has'] ? '1' : '0');

	if ($kind === 'dietary')
	{
		$note = trim($what['note']);

		if (count(array_filter($what['options'], 'is_string')) !== count($what['options']) || count(array_diff($what['options'], array_keys($vocab))) > 0)
			goat_ops_refuse(422, 'options', 'One of those is not a choice');
		if (($what['state'] === 'none') !== (count($what['options']) === 0) || ($what['state'] === 'none' && $note !== ''))
			goat_ops_refuse(422, 'options', 'Tick at least one, or say there are none');
		if ($note === '' && count(array_intersect($what['options'], goat_dietary_note_required())) > 0)
			goat_ops_refuse(422, 'note', 'That needs a note saying what it is');
		if (!preg_match('/^.{0,300}\z/su', $note))
			goat_ops_refuse(422, 'long', 'The note is longer than 300 characters');

		$set = array(
			'state'   => $what['state'],
			'options' => $what['state'] === 'none' ? null : implode(',', array_values(array_intersect(array_keys($vocab), $what['options']))),
			'note'    => $note === '' ? null : $note
		);
	}

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$seen = null;

	try
	{
		$after = json_encode(array('kind' => $kind, 'mark' => hash('sha256', $caller['request'] . json_encode($what))));
		$seen  = $set === null ? null : goat_ops_seen($pdo, $caller, 'crew.answer.' . $kind, $user, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');
		if ($seen !== null && $seen['state'] === 'refused')
			goat_ops_refuse(409, 'changed', 'This was already refused');

		$q = $pdo->prepare('SELECT usergroupID FROM users WHERE id = ?');
		$q->execute(array($user));
		$group = $q->fetchColumn();

		if ($group === false)
			goat_ops_refuse(404, 'missing', 'Crew member not found');
		if ((int) $group !== 3 || $user === GOAT_OPS_PLACEHOLDER)
			goat_ops_refuse(403, 'crew', 'That is not a crew member\'s record');

		if ($kind === 'get')
		{
			list($d, $dmark) = goat_ca_row($pdo, 'crew_dietary', $user, false);
			list($t, $tmark) = goat_ca_row($pdo, 'crew_transport', $user, false);
			$options = array();

			foreach ($vocab as $code => $label)
				$options[] = array('code' => $code, 'label' => $label, 'note' => in_array($code, goat_dietary_note_required(), true));

			$on = $d !== null && $d['state'] === 'declared';

			die(json_encode(array(
				'ok'       => true,
				'options'  => $options,
				'question' => goat_transport_question(),
				'dietary'  => array(
					'state'   => $d === null ? 'not_answered' : $d['state'],
					'options' => $on ? goat_dietary_split($d['options']) : array(),
					'note'    => $on ? (string) $d['note'] : '',
					'agreed'  => $d !== null && $d['consent_at'] !== null,
					'at'      => $d === null ? '' : $d['updated_at'],
					'from'    => $d === null ? '' : $d['updated_source'],
					'seen'    => $dmark
				),
				'vehicle'  => array(
					'has'    => $t === null ? null : $t['has_vehicle'] === '1',
					'agreed' => $t !== null && $t['confirmed_at'] !== null,
					'at'     => $t === null ? '' : $t['updated_at'],
					'from'   => $t === null ? '' : $t['updated_source'],
					'seen'   => $tmark
				)
			)));
		}

		if ($kind === 'dietary' && $set['note'] !== null)
			goat_ops_fits($pdo, 'crew_dietary', 'note', $set['note'], 'The note');

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, 'crew.answer.' . $kind, $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-answers: before saving, ' . $e->getCode());

		if ($seen !== null)
			goat_ops_unknown('An earlier try could not be checked');

		goat_ops_refuse(503, 'database', 'SmartStaff could not read, check or log this');
	}

	/* The row is held from the look to the change, so somebody answering in Crew Hub at the
	   same moment goes before this or after it, never under it. */
	try
	{
		$pdo->beginTransaction();

		list($row, $mark) = goat_ca_row($pdo, $tables[$kind], $user, true);

		/* An earlier try of this very request that did save. */
		$mine = $seen !== null && $row !== null && $row['updated_source'] === 'goat' && (int) $row['updated_by'] === $caller['user']
		        && array_intersect_key($row, $set) == $set;

		if (!$mine && $mark !== $what['seen'])
		{
			$pdo->rollBack();
			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_refuse(409, 'changed', 'The answer has changed since it was read');
		}

		if (!$mine)
		{
			$all    = $set + array('updated_at' => date('Y-m-d H:i:s'), 'updated_by' => $caller['user'], 'updated_source' => 'goat');
			$change = array();

			foreach (array_keys($all) as $c)
				$change[] = $c . ' = VALUES(' . $c . ')';

			$q = $pdo->prepare('INSERT INTO ' . $tables[$kind] . ' (user_id, ' . implode(', ', array_keys($all)) . ') VALUES (?' . str_repeat(', ?', count($all)) . ')
			                    ON DUPLICATE KEY UPDATE ' . implode(', ', $change));
			$q->execute(array_merge(array($user), array_values($all)));
		}

		$pdo->commit();
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-answers: ' . $kind . ' for ' . $user . ', ' . $e->getCode());   /* a message can repeat the note */
		goat_ops_unknown('SmartStaff stopped while saving');
	}

	goat_ops_log_end($pdo, $caller, 'done');

	echo '{"ok":true,"saved":true}';

?>
