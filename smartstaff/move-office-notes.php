<?php

	/*
	/* Moves the office notes from SmartStaff's crew_record_notes to GOAT 27.
	/*
	/* CLI ONLY, from cPanel Terminal. Keep it OUTSIDE every docroot.
	/*   php move-office-notes.php <docroot> <settings file> <step>
	/*
	/*   check     counts and anything odd. Changes nothing.
	/*   lock      the old table refuses every change from now on. Still readable.
	/*   copy      sends every note, taken-back ones too. Needs the lock. Safe to repeat.
	/*   compare   reads both back and compares every field of every note.
	/*   unlock    takes the lock off again. Refused once the site has been switched.
	/*
	/* The SWITCH is not here: it is the settings file going into ajax/crew, and
	/* only after compare says IDENTICAL. The settings file named on the command
	/* line is the one waiting to go in (url, key, bypass).
	/*
	/* Prints counts and note ids only. Never a name or a word of a note.
	/* Exit: 0 fine, 1 a problem, 2 refused to run. PHP 5.6 to 8.3.
	*/

	if (php_sapi_name() !== 'cli')
	{
		http_response_code(404);
		exit;
	}

	$mvRoot = isset($argv[1]) ? rtrim($argv[1], '/') : '';
	$mvSet  = isset($argv[2]) ? $argv[2] : '';
	$mvStep = isset($argv[3]) ? $argv[3] : '';
	$mvDone = false;

	function mv_stop($code, $why)
	{
		global $mvDone;
		$mvDone = true;
		echo ($code === 2 ? 'REFUSED: ' : 'STOPPED: ') . $why . "\n";
		exit($code);
	}

	function mv_died()
	{
		global $mvDone;
		$e = error_get_last();
		if (!$mvDone)
			echo 'STOPPED: ' . ($e ? strtok($e['message'], "\n") : 'no reason given') . "\n";
	}
	register_shutdown_function('mv_died');

	if (!in_array($mvStep, array('check', 'lock', 'copy', 'compare', 'unlock'), true) || !is_file($mvRoot . '/global.php') || !is_file($mvSet))
		mv_stop(2, 'usage: php move-office-notes.php <docroot> <settings file> check|lock|copy|compare|unlock');

	$mvSettings = include($mvSet);
	if (!is_array($mvSettings) || empty($mvSettings['url']) || empty($mvSettings['key']) || strpos($mvSettings['url'], 'https://') !== 0)
		mv_stop(2, 'the settings file is incomplete');

	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	chdir($mvRoot . '/ajax/crew');
	define('SS_NO_SMARTY', true);
	include($mvRoot . '/global.php');
	include_once($mvRoot . '/ajax/crew/goat-db.php');
	ini_set('display_errors', '0');

	$mvPdo = goat_pdo();
	if ($mvPdo === null)
		mv_stop(2, 'no database connection');

	function mv_all($sql, $args = array())
	{
		global $mvPdo;
		$st = $mvPdo->prepare($sql);
		$st->execute($args);
		return $st->fetchAll();
	}

	function mv_locks()
	{
		$n = 0;
		foreach (mv_all("SHOW TRIGGERS LIKE 'crew_record_notes'") as $t)
			if (strpos($t['Trigger'], 'crn_moved_') === 0 && $t['Timing'] === 'BEFORE')
				$n++;
		return $n;
	}

	function mv_switched()
	{
		global $mvRoot;
		return file_exists($mvRoot . '/ajax/crew/goat-notes-settings.php');
	}

	/* One request to the web GOAT. Anything but a proper answer stops the run. */
	function mv_call($fields)
	{
		global $mvSettings;
		$fields['viewer'] = 10261;   /* Mike, as in run-report-as-admin.php */
		$json = json_encode($fields);
		if ($json === false)
			mv_stop(1, 'a note has text that is not valid UTF-8');
		$headers = array('Content-Type: application/json', 'X-Goat-Notes-Key: ' . $mvSettings['key'], 'Expect:');
		if (!empty($mvSettings['bypass']))
			$headers[] = 'x-vercel-protection-bypass: ' . $mvSettings['bypass'];
		$c = curl_init($mvSettings['url']);
		curl_setopt_array($c, array(
			CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $headers,
			CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 60,
			CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2
		));
		$raw  = curl_exec($c);
		$code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
		$why  = curl_error($c);
		unset($c);
		$out = ($raw === false) ? null : json_decode($raw, true);
		if ($code !== 200 || !is_array($out) || empty($out['ok']))
			mv_stop(1, 'the web GOAT answered HTTP ' . $code . ' ' . (isset($out['error']) && is_string($out['error']) ? $out['error'] : $why));
		return $out;
	}

	/* One old row in the shape both sides are compared in. */
	function mv_row($r)
	{
		$int = function ($v) { return $v === null ? null : (int) $v; };
		return array(
			'id' => (int) $r['id'], 'crew' => (int) $r['user_id'], 'body' => (string) $r['body'],
			'author' => $int($r['author_user_id']), 'author_name' => (string) $r['author_name'],
			'created' => (string) $r['created_at'], 'source' => (string) $r['source'],
			'origin_key' => $r['origin_key'] === null ? null : (string) $r['origin_key'],
			'deleted' => $r['deleted_at'] === null ? null : (string) $r['deleted_at'],
			'deleted_by' => $int($r['deleted_by'])
		);
	}

	function mv_old_after($id)
	{
		return array_map('mv_row', mv_all('SELECT * FROM crew_record_notes WHERE id > ' . (int) $id . ' ORDER BY id LIMIT 200'));
	}

	$mvCount = mv_all('SELECT COUNT(*) n, COALESCE(SUM(deleted_at IS NOT NULL), 0) d, COUNT(DISTINCT user_id) p, COALESCE(MAX(id), 0) m FROM crew_record_notes');
	$mvCount = $mvCount[0];
	echo date('H:i:s') . '  ' . $mvStep . '  old table: ' . $mvCount['n'] . ' notes on ' . $mvCount['p'] . ' people, ' . $mvCount['d']
		. ' taken back, highest id ' . $mvCount['m'] . ', ' . (mv_locks() === 3 ? 'LOCKED' : (mv_locks() === 0 ? 'not locked' : 'PARTLY LOCKED'))
		. (mv_switched() ? ', site SWITCHED' : '') . "\n";

	if ($mvStep === 'check')
	{
		$odd = array(
			'blank name'               => "TRIM(author_name) = ''",
			'blank origin key'         => "origin_key = ''",
			'half taken back'          => '(deleted_at IS NULL) <> (deleted_by IS NULL)',
			'no date'                  => "created_at < '2000-01-01'",
			'dated in the future'      => 'created_at > NOW() + INTERVAL 1 DAY',
			'over 4,000 characters'    => 'CHAR_LENGTH(body) > 4000',
			'damaged characters'       => "HEX(body) LIKE '%EFBFBD%'",
			'no such crew member'      => 'NOT EXISTS (SELECT 1 FROM users u WHERE u.id = crew_record_notes.user_id)'
		);
		foreach ($odd as $name => $where)
		{
			$r = mv_all('SELECT COUNT(*) n FROM crew_record_notes WHERE ' . $where);
			echo '  ' . str_pad($name, 24) . $r[0]['n'] . "\n";
		}
		foreach (mv_all('SELECT source, COUNT(*) n FROM crew_record_notes GROUP BY source ORDER BY source') as $r)
			echo '  ' . str_pad('source ' . $r['source'], 24) . $r['n'] . "\n";
		$start = microtime(true);
		$new   = mv_call(array('action' => 'export', 'after' => 0));
		echo '  new store reached in ' . round((microtime(true) - $start) * 1000) . ' ms, ' . (count($new['rows']) === 0 ? 'empty' : 'ALREADY HAS NOTES') . "\n";
	}

	if ($mvStep === 'lock')
	{
		foreach (array('INSERT', 'UPDATE', 'DELETE') as $act)
			$mvPdo->exec('CREATE TRIGGER IF NOT EXISTS crn_moved_' . strtolower($act) . ' BEFORE ' . $act . " ON crew_record_notes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Office notes have moved to GOAT 27'");
		if (mv_locks() !== 3)
			mv_stop(1, 'the lock is not complete');
		if ((int) $mvCount['n'] > 0)
		{
			/* Harmless if it gets through: it sets a note to what it already is. */
			$refused = false;
			try { $mvPdo->exec('UPDATE crew_record_notes SET body = body ORDER BY id LIMIT 1'); }
			catch (PDOException $e) { $refused = strpos($e->getMessage(), 'have moved to GOAT 27') !== false; }
			if (!$refused)
				mv_stop(1, 'the lock is there but did not refuse a change');
		}
		echo "  LOCKED, and it refused a change\n";
	}

	if ($mvStep === 'unlock')
	{
		if (mv_switched())
			mv_stop(2, 'the site uses the new store: notes written since would be lost');
		foreach (array('insert', 'update', 'delete') as $act)
			$mvPdo->exec('DROP TRIGGER IF EXISTS crn_moved_' . $act);
		echo '  ' . (mv_locks() === 0 ? 'unlocked' : 'STILL LOCKED') . "\n";
	}

	if ($mvStep === 'copy')
	{
		if (mv_locks() !== 3)
			mv_stop(2, 'lock the old table first');
		$sent  = 0;
		$added = 0;
		$last  = 0;
		while (count($rows = mv_old_after($last)) > 0)
		{
			/* Up to 200 notes, or about 400,000 characters, whichever comes first. */
			$batch = array();
			$size  = 0;
			foreach ($rows as $r)
			{
				$n = strlen(json_encode($r));
				if (count($batch) > 0 && $size + $n > 400000)
					break;
				$batch[] = $r;
				$size   += $n;
				$last    = $r['id'];
			}
			$out    = mv_call(array('action' => 'import', 'rows' => $batch));
			$sent  += count($batch);
			$added += (int) $out['added'];
		}
		echo '  sent ' . $sent . ', newly added ' . $added . "\n";
		if ($sent !== (int) $mvCount['n'])
			mv_stop(1, 'sent a different number from the count');
	}

	if ($mvStep === 'compare')
	{
		$old   = array();
		$last  = 0;
		while (count($rows = mv_old_after($last)) > 0)
			foreach ($rows as $r)
			{
				$old[$r['id']] = $r;
				$last = $r['id'];
			}
		$seen  = 0;
		$bad   = array();
		$extra = array();
		$last  = 0;
		while (true)
		{
			$out = mv_call(array('action' => 'export', 'after' => $last));
			if (count($out['rows']) === 0)
				break;
			foreach ($out['rows'] as $r)
			{
				$last = (int) $r['id'];
				if (!isset($old[$last]))
				{
					$extra[] = $last;
					continue;
				}
				$seen++;
				foreach ($old[$last] as $k => $v)
					if (!array_key_exists($k, $r) || $r[$k] !== $v)
						$bad[] = $last . ' ' . $k;
				unset($old[$last]);
			}
		}
		echo '  same id on both sides: ' . $seen . "\n  only in the old table:  " . count($old) . "\n  only in the new store:  " . count($extra) . "\n  fields that differ:     " . count($bad) . "\n";
		foreach (array('missing' => array_keys($old), 'extra' => $extra, 'differs' => $bad) as $name => $list)
			if (count($list) > 0)
				echo '  ' . $name . ': ' . implode(', ', array_slice($list, 0, 20)) . "\n";
		if ($seen !== (int) $mvCount['n'] || count($old) + count($extra) + count($bad) > 0)
			mv_stop(1, 'NOT IDENTICAL');
		echo "  IDENTICAL\n";
	}

	$mvDone = true;
