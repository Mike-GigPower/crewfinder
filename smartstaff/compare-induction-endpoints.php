<?php

	/*
	/* Before/after check for induction-expiry-lib.php (GOAT 27 slice 3, step 1).
	/* CLI only; run from the home folder, NEVER put it under a web folder.
	/*
	/*   php compare-induction-endpoints.php save <site folder> <site url> <out folder>
	/*   php compare-induction-endpoints.php compare <before folder> <after folder>
	/*
	/* `save` reads three endpoints with the site's own service key (never printed):
	/*   list-crew-bulk.php, get-induction-exceptions-bulk.php, and
	/*   my-induction-venues.php for up to 40 crew who hold an induction.
	/* Reads only. The saved files hold crew details: delete both folders after.
	/*
	/* `compare` prints counts and SmartStaff user / call IDs only, never names.
	/* Exit 0 = as expected, 1 = differences, 2 = couldn't run.
	/*
	/* PHP 5.x — no ??, no short array syntax, tabs.
	*/

	if (php_sapi_name() !== 'cli') { echo "CLI only.\n"; exit(2); }

	function stop($m) { echo "STOP: $m\n"; exit(2); }

	function fetch($url, $key)
	{
		$c = curl_init($url);
		curl_setopt($c, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($c, CURLOPT_TIMEOUT, 90);
		curl_setopt($c, CURLOPT_HTTPHEADER, array('X-Goat-Service-Key: ' . $key));
		$body = curl_exec($c);
		$code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
		curl_close($c);

		$name = basename(parse_url($url, PHP_URL_PATH));
		if ($code !== 200) stop("$name answered HTTP $code");
		$j = json_decode($body, true);
		if (!is_array($j)) stop("$name did not answer JSON");
		if (isset($j['error'])) stop("$name answered an error");
		return $j;
	}

	function put($dir, $name, $data)
	{
		if (file_put_contents("$dir/$name", json_encode($data)) === false) stop("can't write $name");
		chmod("$dir/$name", 0600);
	}

	function get($dir, $name)
	{
		$j = is_file("$dir/$name") ? json_decode(file_get_contents("$dir/$name"), true) : null;
		if (!is_array($j)) stop("$dir/$name is missing or not JSON");
		return $j;
	}

	$mode = isset($argv[1]) ? $argv[1] : '';

	if ($mode === 'save' && count($argv) === 5)
	{
		$keyfile = rtrim($argv[2], '/') . '/ajax/crew/goat-service-key.php';
		if (!is_file($keyfile)) stop('no service key file in that site folder');
		include($keyfile);
		if (!defined('GOAT_SERVICE_KEY')) stop('no service key defined');

		$base = rtrim($argv[3], '/') . '/ajax/crew/';
		$out  = $argv[4];
		if (file_exists($out)) stop("$out already exists");
		if (!mkdir($out, 0700)) stop("can't create $out");

		$bulk = fetch($base . 'list-crew-bulk.php', GOAT_SERVICE_KEY);
		put($out, 'bulk.json', $bulk);
		put($out, 'exceptions.json', fetch($base . 'get-induction-exceptions-bulk.php', GOAT_SERVICE_KEY));

		$ids = array();
		foreach ($bulk['crew'] as $c)
			if (count($c['inductions']) > 0) $ids[] = (int) $c['id'];
		sort($ids);
		$step = max(1, (int) ceil(count($ids) / 40));

		$self = array();
		for ($i = 0; $i < count($ids); $i += $step)
			$self[$ids[$i]] = fetch($base . 'my-induction-venues.php?userID=' . $ids[$i], GOAT_SERVICE_KEY);
		put($out, 'self.json', $self);

		echo 'saved: ' . count($bulk['crew']) . ' crew, ' . count($self) . " self-views -> $out\n";
		exit(0);
	}

	if ($mode !== 'compare' || count($argv) !== 4)
	{
		echo "usage: save <site folder> <site url> <out folder> | compare <before> <after>\n";
		exit(2);
	}

	$bad = 0;
	function check($label, $ids, $total)
	{
		global $bad;
		if (count($ids) === 0) { echo "OK    $label ($total checked)\n"; return; }
		$bad++;
		echo "DIFF  $label: " . count($ids) . " of $total, e.g. " . implode(' ', array_slice($ids, 0, 10)) . "\n";
	}

	/* 1. Exceptions: identical, bar the timestamp. */
	$a = get($argv[2], 'exceptions.json');
	$b = get($argv[3], 'exceptions.json');
	foreach (array('at_risk', 'expiring') as $lane)
	{
		$rows = array(array(), array());
		foreach (array($a, $b) as $side => $d)
			foreach ($d[$lane]['rows'] as $r)
				$rows[$side][(isset($r['call_id']) ? $r['call_id'] . ':' : '') . $r['user_id']] = $r;
		$keys = array_unique(array_merge(array_keys($rows[0]), array_keys($rows[1])));
		$ids  = array();
		foreach ($keys as $k)
			if (!isset($rows[0][$k]) || !isset($rows[1][$k]) || $rows[0][$k] !== $rows[1][$k]) $ids[] = $k;
		check("$lane rows", $ids, count($keys));
		check("$lane counts", $a[$lane]['counts'] === $b[$lane]['counts'] ? array() : array('counts'), 1);
	}

	/* 2. Crew self-view: identical. */
	$sa = get($argv[2], 'self.json');
	$sb = get($argv[3], 'self.json');
	$ids = array();
	foreach ($sa as $uid => $v) if (!isset($sb[$uid]) || $sb[$uid] !== $v) $ids[] = $uid;
	check('crew self-view', $ids, count($sa));

	/* 3. Bulk: nothing changed except the additions. */
	$ba = get($argv[2], 'bulk.json');
	$bb = get($argv[3], 'bulk.json');
	$flags = array();
	foreach (array('inductions_ok', 'induction_policy_ok', 'licences_ok') as $f)
		if (!isset($bb[$f]) || $bb[$f] !== true) $flags[] = $f;
	check('after: all three flags true', $flags, 3);
	check('induction policy', $ba['induction_policy'] === $bb['induction_policy'] ? array() : array('policy'), count($ba['induction_policy']));

	$crew = array(array(), array());
	$raw  = array();   /* after, with the new fields */
	foreach (array($ba, $bb) as $side => $d)
		foreach ($d['crew'] as $c)
		{
			if ($side === 1) $raw[$c['id']] = $c['inductions'];
			foreach ($c['inductions'] as $v => $i) unset($c['inductions'][$v]['status'], $c['inductions'][$v]['expiry']);
			$crew[$side][$c['id']] = $c;
		}
	$keys = array_unique(array_merge(array_keys($crew[0]), array_keys($crew[1])));
	$ids  = array();
	foreach ($keys as $k)
		if (!isset($crew[0][$k]) || !isset($crew[1][$k]) || $crew[0][$k] !== $crew[1][$k]) $ids[] = $k;
	check('crew rows, new fields aside', $ids, count($keys));

	/* 4. The new bulk status against the OLD self-view: old rule v new rule. */
	$ids = array(); $n = 0; $tally = array();
	foreach ($raw as $uid => $inds)
		foreach ($inds as $v => $i)
		{
			$st = isset($i['status']) ? $i['status'] : '(none)';
			$tally[$st] = isset($tally[$st]) ? $tally[$st] + 1 : 1;
		}
	foreach ($sa as $uid => $d)
		foreach ($d['venues'] as $v)
		{
			if (!isset($raw[$uid][$v['venue']])) continue;
			$n++;
			if ($raw[$uid][$v['venue']]['status'] !== $v['status']) $ids[] = $uid . ':' . $v['venue_id'];
		}
	check('new bulk status = old self-view status', $ids, $n);
	if ($n === 0) { $bad++; echo "DIFF  nothing to cross-check: is the before folder right?\n"; }

	ksort($tally);
	echo 'after, all crew: ';
	foreach ($tally as $s => $c) echo "$s $c  ";
	echo "\n" . ($bad ? "\n$bad check(s) differ\n" : "\nAll as expected\n");
	exit($bad ? 1 : 0);

?>
