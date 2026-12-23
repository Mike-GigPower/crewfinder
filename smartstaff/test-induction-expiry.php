<?php

	/*
	/* Cases for induction-expiry-lib.php (GOAT 27 slice 3, step 1).
	/*
	/*     php test-induction-expiry.php
	/*
	/* CLI only. Touches no database, includes no global.php, prints plain text.
	/* Exit status 0 = every case passed, 1 = at least one failed.
	/*
	/* PHP 5.x — no ??, no short array syntax, tabs.
	*/

	if (php_sapi_name() !== 'cli')
	{
		header('Content-Type: text/plain');
		echo "CLI only.\n";
		exit(1);
	}

	/* Deliberately NOT Melbourne: the lib must not depend on the server's zone. */
	date_default_timezone_set('UTC');

	include(dirname(__FILE__) . '/induction-expiry-lib.php');

	$passed = 0;
	$failed = 0;

	function t_is($name, $got, $want)
	{
		global $passed, $failed;

		if ($got === $want)
		{
			$passed++;
			echo "PASS  $name\n";
		}
		else
		{
			$failed++;
			echo "FAIL  $name — got " . json_encode($got) . ", want " . json_encode($want) . "\n";
		}
	}

	function t_melb($text)
	{
		$d = new DateTime($text, new DateTimeZone('Australia/Melbourne'));
		return (int) $d->format('U');
	}

	$cd = t_melb('2026-01-15 00:00:00');

	/* validity in days */
	t_is('12 months = 365 days',  goat_induction_expiry_ts($cd, 12) - $cd, 365 * 86400);
	t_is('24 months = 730 days',  goat_induction_expiry_ts($cd, 24) - $cd, 730 * 86400);
	t_is('36 months = 1095 days', goat_induction_expiry_ts($cd, 36) - $cd, 1095 * 86400);
	t_is('18 months = 548 days (547.5 rounds up)',
		goat_induction_date(goat_induction_expiry_ts($cd, 18), 'd M Y H:i'), '17 Jul 2027 00:00');

	/* never completed */
	t_is('null completion -> null expiry',  goat_induction_expiry_ts(null, 12), null);
	t_is('0 completion -> null expiry',     goat_induction_expiry_ts('0', 12), null);
	t_is('null expiry -> Incomplete',       goat_induction_status(null, 14, $cd), 'Incomplete');

	/* catalogue values arrive as strings or NULL */
	t_is('NULL months -> 12',      goat_induction_months(null), 12);
	t_is('"24" months -> 24',      goat_induction_months('24'), 24);
	t_is('NULL warn -> 14',        goat_induction_warn_days(null), 14);
	t_is('"0" warn stays 0',       goat_induction_warn_days('0'), 0);

	/* boundaries, to the second */
	$exp = goat_induction_expiry_ts($cd, 12);
	t_is('1 s before expiry',            goat_induction_status($exp, 14, $exp - 1), 'Expiring Soon');
	t_is('at expiry',                    goat_induction_status($exp, 14, $exp), 'Expired');
	t_is('exactly 14 days before',       goat_induction_status($exp, 14, $exp - 14 * 86400), 'Expiring Soon');
	t_is('14 days and 1 s before',       goat_induction_status($exp, 14, $exp - 14 * 86400 - 1), 'Complete');
	t_is('14.4 days before = Complete',  goat_induction_status($exp, 14, $exp - (int) (14.4 * 86400)), 'Complete');
	t_is('warn 0, 1 s before',           goat_induction_status($exp, 0, $exp - 1), 'Complete');

	/* Melbourne dates on a UTC server */
	t_is('date is Melbourne, not UTC',   goat_induction_date($cd, 'd M Y'), '15 Jan 2026');
	t_is('expiry date, summer to summer', goat_induction_date($exp, 'd M Y'), '15 Jan 2027');
	t_is('null date -> empty',           goat_induction_date(null, 'd M Y'), '');
	t_is('leap day inside the year',
		goat_induction_date(goat_induction_expiry_ts(t_melb('2027-06-01 00:00:00'), 12), 'd M Y'), '31 May 2028');

	/* The clocks change on a different date each year. Counting 86,400-second days
	/* gave 23:00 the day before in both of these; the desktop's Python did not. */
	t_is('clocks go back on a different date',
		goat_induction_date(goat_induction_expiry_ts(t_melb('2026-04-05 00:00:00'), 12), 'd M Y H:i'), '05 Apr 2027 00:00');
	t_is('clocks go forward on a different date',
		goat_induction_date(goat_induction_expiry_ts(t_melb('2023-10-02 00:00:00'), 12), 'd M Y H:i'), '01 Oct 2024 00:00');

	/* Every day for ten years: midnight in, midnight out, exactly N days later. */
	$bad = 0; $days = 0;
	for ($k = 0; $k < 3653; $k++)
	foreach (array(12 => 365, 24 => 730) as $m => $n_days)
	{
		$c = new DateTime('2018-01-01 00:00:00', new DateTimeZone('Australia/Melbourne'));
		$c->modify("+$k days");
		$days++;
		$want = gmdate('Y-m-d', gmmktime(0, 0, 0, 1, 1 + $k + $n_days, 2018)) . ' 00:00';
		if (goat_induction_date(goat_induction_expiry_ts((int) $c->format('U'), $m), 'Y-m-d H:i') !== $want) $bad++;
	}
	t_is("$days completion dates: expiry is midnight on the right calendar day", $bad, 0);

	/*
	/* The four copies this file replaced, verbatim, over a sweep that lands on
	/* every boundary. my-induction-venues.php used `now > expiry`, so it differs
	/* at the exact expiry second only; the sweep asserts that and nothing else.
	*/
	$diff_save = 0; $diff_at = 0; $diff_b = 0; $diff_mine = 0; $n = 0;

	foreach (array(6, 12, 18, 24, 36) as $m)
	foreach (array(0, 7, 14, 30) as $w)
	{
		$e = goat_induction_expiry_ts($cd, $m);   /* the copies differed on status, not on this */

		$ats = array();
		foreach (array($e, $e - $w * 86400, $e - (int) (14.4 * 86400), $cd) as $edge)
			for ($k = -2; $k <= 2; $k++) { $ats[] = $edge + $k; $ats[] = $edge + $k * 43200; }

		foreach ($ats as $at)
		{
			$n++;
			$new = goat_induction_status(goat_induction_expiry_ts($cd, $m), $w, $at);

			$save = ($at >= $e) ? 'Expired' : (($at >= $e - $w * 86400) ? 'Expiring Soon' : 'Complete');
			if ($new !== $save) $diff_save++;

			$lane_a = ($e <= $at) ? 'Expired' : (($e <= $at + $w * 86400) ? 'Expiring Soon' : 'Complete');
			if ($new !== $lane_a) $diff_at++;

			$lane_b = !($e <= $at || $e > $at + $w * 86400);
			if (($new === 'Expiring Soon') !== $lane_b) $diff_b++;

			$mine = ($at > $e) ? 'Expired' : ((($e - $at) <= $w * 86400) ? 'Expiring Soon' : 'Complete');
			if ($new !== $mine && $at !== $e) $diff_mine++;
		}
	}

	t_is("$n instants: same as the catalogue preview's old copy", $diff_save, 0);
	t_is("$n instants: same as Bookings at risk's old copy",      $diff_at, 0);
	t_is("$n instants: same as Inductions expiring's old copy",   $diff_b, 0);
	t_is("$n instants: same as the crew self-view's old copy (bar the exact second)", $diff_mine, 0);

	echo "\n$passed passed, $failed failed\n";
	exit($failed > 0 ? 1 : 0);

?>
