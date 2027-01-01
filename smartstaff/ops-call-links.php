<?php

	/*
	/* HOW A BOOKING'S CALLS ARE LINKED, CHANGED FOR THE WEB GOAT. Read ops-write-lib.php
	/* first. GOAT 27 project doc: DESIGN-web-call-links.
	/*
	/* It runs one of the desktop's own files, UNCHANGED, for the person the web names. So
	/* every rule, warning and refusal is the desktop's, and is still written once.
	/*
	/*   feeds    call-feeds.php             crew who carry over from one call to others
	/*   bosses   call-supervision.php       which calls a Crew Boss call covers
	/*   link     auto-link-supervision.php  "Link to Crew Boss calls": dry_run, then apply
	/*   marks    no-crew-boss.php           "No Crew Boss", on or off
	/*
	/* POST {"what": one of those, ...that file's own fields}, exactly as in $goatClShapes.
	/* The file reads the body itself, and doesn't look at "what".
	/*
	/* THE ANSWER is that file's own, with this added:
	/*   saved true    something was changed, or was already so
	/*   saved false   nothing was. code: confirm (ask the person, then send it again with
	/*                 confirm true and a NEW request number), busy, none, or the file's type
	/*   neither       it may have been. The SAME request again is safe: none of these
	/*                 changes adds anything twice
	/*   say           what a person should be told, a line each
	/* dry_run changes nothing, isn't logged, and comes back as it is.
	/*
	/* HOW IT STANDS IN FOR A SIGN-IN: as ops-accounting.php does. cohort.php defines these
	/* functions only when nothing has yet. Each file asks goat_user_cohort() before it reads
	/* or writes anything, and that is where the key, the person and the request number are
	/* checked. The person goes into $_SESSION in memory, after the session global.php opened
	/* has been destroyed: nothing is left that could be used as a sign-in.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	/* As in cohort.php. Pre-defining goat_user_cohort() leaves out that whole block. */
	function goat_cohort_for_user($userID)
	{
		$userID = (int) $userID;

		if ($userID <= 0)
			return 'crew';

		$res = mysqli_query(db::getInstance()->connection, 'SELECT usergroupID FROM users WHERE id = ' . $userID . ' LIMIT 1');
		$row = $res ? mysqli_fetch_assoc($res) : null;

		return ($row && (int) $row['usergroupID'] === 1) ? 'admin' : 'crew';
	}

	function goat_hash_equals($known, $given)
	{
		return hash_equals((string) $known, (string) $given);
	}

	function goat_user_cohort()
	{
		static $cohort = null;

		if ($cohort === null)
		{
			if (session_id() !== '')
				@session_destroy();

			header_remove('Set-Cookie');
			$caller   = goat_ops_write_caller();   /* ends the request unless all is well */
			$_SESSION = array(SITE_KEY => array('userID' => $caller['user']));
			$cohort   = goat_cohort_for_user($caller['user']);

			if ($GLOBALS['goatCl']['subject'] !== null)
				goat_cl_begin($caller);
		}

		return $cohort;
	}

	/* Logs the change as started, or answers for one that has been made already. */
	function goat_cl_begin($caller)
	{
		$cl  =& $GLOBALS['goatCl'];
		$pdo = goat_pdo();

		if ($pdo === null)
			goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

		try
		{
			$seen = goat_ops_seen($pdo, $caller, $cl['action'], $cl['subject'], $cl['after']);

			if ($seen !== null && $seen['state'] === 'refused')
				goat_ops_refuse(409, 'refused', 'This change was already refused');
			if ($seen !== null && $seen['state'] === 'done')
				die(json_encode(array('ok' => true, 'saved' => true, 'again' => true)));
			if ($seen === null)
				goat_ops_log_start($pdo, $caller, $cl['action'], $cl['subject'], '', $cl['after']);
		}
		catch (PDOException $e)
		{
			error_log('ops-call-links: before, ' . $e->getCode());
			goat_ops_refuse(503, 'database', 'The change could not be logged, so it was not made');
		}

		$cl['caller'] = $caller;
		$cl['pdo']    = $pdo;
	}

	function goat_cl_words($text)
	{
		return trim(html_entity_decode((string) $text, ENT_QUOTES, 'UTF-8'));
	}

	/* What the file answered, in its own words, as lines for a person. */
	function goat_cl_say($a)
	{
		$say = array();

		foreach ((isset($a['needs_confirm']) && isset($a['warnings'])) ? $a['warnings'] : array() as $w)
			$say[] = ($GLOBALS['goatCl']['what'] === 'feeds' ? goat_cl_words($w['call_name']) . ': ' : '') . goat_cl_words($w['message']);

		foreach (isset($a['results']) ? $a['results'] : array() as $r)
		{
			$why = $r['result'] !== 'done' ? $r['reason'] : (isset($r['note']) ? $r['note'] : '');

			if ($why !== '')
				$say[] = 'Call #' . (int) $r['call_id'] . ': ' . goat_cl_words($why);
		}

		foreach (isset($a['marked_no_crew_boss']) ? $a['marked_no_crew_boss'] : array() as $id)
			$say[] = 'Call #' . (int) $id . ': now marked No Crew Boss, so it isn\'t offered for linking again.';

		if (!empty($a['marker_error']))
			$say[] = 'The link was saved, but its No Crew Boss mark may be wrong. Check the calls.';
		foreach (isset($a['errors']) ? $a['errors'] : array() as $e)
			$say[] = goat_cl_words($e);

		if (!count($say) && isset($a['error']) && is_string($a['error']))
			$say[] = goat_cl_words($a['error']);

		return $say;
	}

	/* Runs however the file ended. Until goat_cl_begin() has logged it, the answer stays as it is. */
	function goat_cl_end()
	{
		$cl    =& $GLOBALS['goatCl'];
		$text  = (string) ob_get_clean();
		$fatal = error_get_last();

		if ($cl['caller'] === null)
		{
			echo $text;
			return;
		}

		$status = (int) http_response_code();
		$a      = json_decode($text, true);

		if ($fatal !== null && in_array($fatal['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR), true))
			$status = 500;

		$okay = ($status === 200 && is_array($a) && isset($a['ok']) && $a['ok'] === true);

		if (!$okay && ($status < 400 || $status >= 500))
		{
			http_response_code(500);
			echo json_encode(array('code' => 'unknown', 'error' => 'It may not have been saved'));
			return;
		}

		$a = is_array($a) ? $a : array();

		/* link and marks answer call by call. None done: nothing was changed. */
		if ($okay && isset($a['results']))
		{
			$done = 0;

			foreach ($a['results'] as $r)
				$done += ($r['result'] === 'done') ? 1 : 0;

			if ($done === 0)
			{
				$okay   = false;
				$status = 409;
				$a['type'] = 'none_done';
			}
		}

		$out = array('ok' => $okay, 'saved' => $okay, 'say' => goat_cl_say($a));

		if (!$okay)
			$out['code'] = !empty($a['needs_confirm']) ? 'confirm' : (isset($a['type']) ? (string) $a['type'] : ($cl['what'] === 'link' && $status === 409 ? 'busy' : 'none'));

		goat_ops_log_end($cl['pdo'], $cl['caller'], $okay ? 'done' : 'refused');
		http_response_code($status);
		echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
	}

	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/ops-write-lib.php');

	/* what.action => the file, the field the log is about, and every field it must have. */
	$goatClShapes = array(
		'feeds.add'    => array('call-feeds.php', 'source_call', array('source_call' => 'id', 'target_calls' => 'ids', 'mode' => 'mode', 'confirm' => 'bool')),
		'feeds.remove' => array('call-feeds.php', 'source_call', array('source_call' => 'id', 'target_calls' => 'ids')),
		'bosses.set'   => array('call-supervision.php', 'boss_call', array('boss_call' => 'id', 'child_calls' => 'ids', 'confirm' => 'bool')),
		'bosses.clear' => array('call-supervision.php', 'child_calls', array('child_calls' => 'ids')),
		'marks.set'    => array('no-crew-boss.php', 'call_ids', array('call_ids' => 'ids')),
		'marks.clear'  => array('no-crew-boss.php', 'call_ids', array('call_ids' => 'ids')),
		'link.dry_run' => array('auto-link-supervision.php', null, array('booking_id' => 'id')),
		'link.apply'   => array('auto-link-supervision.php', 'booking_id', array('booking_id' => 'id', 'link' => 'list', 'mark' => 'list'))
	);

	function goat_cl_fits($value, $kind)
	{
		if ($kind === 'bool')
			return is_bool($value);
		if ($kind === 'mode')
			return $value === 'locked' || $value === 'recommended';
		if ($kind === 'id')
			return is_int($value) && $value > 0;
		if (!is_array($value) || count($value) > 200 || ($kind === 'ids' && !count($value)) || array_keys($value) !== array_keys(array_keys($value)))
			return false;

		foreach ($value as $v)
			if (!is_int($v) || $v <= 0)
				return false;

		return true;
	}

	$goatClBody = goat_ops_body();
	$goatClWhat = (isset($goatClBody['what']) && is_string($goatClBody['what'])) ? $goatClBody['what'] : '';
	$goatClVerb = $goatClWhat === 'link' ? 'mode' : 'action';
	$goatClName = $goatClWhat . '.' . ((isset($goatClBody[$goatClVerb]) && is_string($goatClBody[$goatClVerb])) ? $goatClBody[$goatClVerb] : '');

	if (!isset($goatClShapes[$goatClName]) || count($goatClBody) !== count($goatClShapes[$goatClName][2]) + 2)
		goat_ops_refuse(400, 'body', 'That is not something this can change');

	foreach ($goatClShapes[$goatClName][2] as $goatClField => $goatClKind)
		if (!array_key_exists($goatClField, $goatClBody) || !goat_cl_fits($goatClBody[$goatClField], $goatClKind))
			goat_ops_refuse(400, 'body', $goatClField . ' is not right');

	$goatClSubject = $goatClShapes[$goatClName][1] === null ? null : $goatClBody[$goatClShapes[$goatClName][1]];

	$goatCl = array(
		'what'    => $goatClWhat,
		'action'  => 'call_links.' . $goatClName,
		'subject' => is_array($goatClSubject) ? $goatClSubject[0] : $goatClSubject,
		'after'   => json_encode(array_intersect_key($goatClBody, $goatClShapes[$goatClName][2])),
		'caller'  => null,
		'pdo'     => null
	);

	$goatClFile = $goatClShapes[$goatClName][0];
	$_GET = $_POST = $_REQUEST = $_COOKIE = array();

	ob_start();
	register_shutdown_function('goat_cl_end');

	include(dirname(__FILE__) . '/' . $goatClFile);

?>
