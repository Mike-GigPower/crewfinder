<?php

	/*
	/* offer-clash.php — shared by respond-to-call.php and my-call-offers.php.
	/*
	/* "Would accepting these calls overlap a shift this crew member is already
	/* CONFIRMED (status 5) on?" One rule, two callers: the offer list uses it
	/* to lock the Accept button, respond-to-call.php uses it to refuse the
	/* write. They must never disagree, which is why it lives here.
	/*
	/* Times come from `calls` (start_date + start_time + est_length), NOT from
	/* `calendars`: calendars truncates fractional lengths (intval in
	/* addToCalendar) and keeps rows for declined shifts.
	/*
	/* Overlap is HALF-OPEN — back-to-back shifts do not clash (matches the
	/* 9 Sep addToCall amendment).
	/*
	/* mysql_* to match both including files. Adds to the PHP 8 backlog — convert
	/* with them.
	/*
	/* NAMING: every helper here is goat_clash_* / goat_*_clashes / goat_confirmed_*.
	/* v1 called its window helper goat_call_window, which resolve-call-contact.php
	/* ALSO declares (unguarded, returning array('start','end')). my-call-offers.php
	/* includes that file first, so the function_exists guard silently picked the
	/* other version, $w[0] was undefined and every offer read clashes_with:[]
	/* (found 19 Oct 2026). Do not reuse an existing goat_* name.
	*/

	if (!function_exists('goat_clash_window'))
	{
		/* wall-clock start/end in the same form my-call-offers.php emits */
		function goat_clash_window($row)
		{
			$dateStr = date('Y-m-d', (int) $row->start_date);
			$start   = strtotime($dateStr . ' ' . $row->start_time);
			$end     = $start + (int) round(((double) $row->est_length) * 3600);

			return array($start, $end);
		}
	}

	if (!function_exists('goat_confirmed_shifts'))
	{
		/*
		/* Every not-cancelled call this user is CONFIRMED on, from yesterday
		/* onward (yesterday so an overnight shift still running is caught).
		/* Returns false on a query failure — callers must not treat that as
		/* "no shifts".
		*/
		function goat_confirmed_shifts($userID)
		{
			/* bookingID / venueID / venue_name added for goat_offer_warnings
			/* (DESIGN-accept-warnings §4.1). Existing callers ignore them. */
			$res = mysqli_query(db::getInstance()->connection, "SELECT calls.id, calls.call_name,
			                           calls.start_date, calls.start_time, calls.est_length,
			                           calls.bookingID AS booking_id,
			                           bookings.name AS booking_name,
			                           bookings.venueID AS venue_id,
			                           venues.venue AS venue_name
			                    FROM call_crew_map
			                    INNER JOIN calls    ON calls.id    = call_crew_map.callID
			                    LEFT  JOIN bookings ON bookings.id = calls.bookingID
			                    LEFT  JOIN venues   ON venues.id   = bookings.venueID
			                    WHERE call_crew_map.userID = " . (int) $userID . "
			                      AND call_crew_map.status = 5
			                      AND calls.cancelled_at IS NULL
			                      AND calls.start_date >= UNIX_TIMESTAMP(CURDATE()) - 86400");

			if ($res === false)
			{
				return false;
			}

			$out = array();

			while ($r = mysqli_fetch_object($res))
			{
				$w = goat_clash_window($r);

				$out[(int) $r->id] = array(
					'call_id'      => (int) $r->id,
					'call_name'    => $r->call_name,
					'booking_name' => $r->booking_name,
					'booking_id'   => (int) $r->booking_id,
					'venue_id'     => (int) $r->venue_id,
					'venue_name'   => $r->venue_name,
					'startUnix'    => $w[0],
					'endUnix'      => $w[1]
				);
			}

			return $out;
		}
	}

	if (!function_exists('goat_offer_clashes'))
	{
		/*
		/* Confirmed shifts that overlap ANY call in $callIDs. Calls inside
		/* $callIDs are never compared with each other (a linked package is
		/* one unit) and a confirmed shift that is itself in $callIDs is
		/* skipped. Returns a list, each confirmed shift at most once.
		*/
		function goat_offer_clashes($callIDs, $confirmed)
		{
			$ids = array();

			foreach ($callIDs as $cid)
			{
				$ids[] = (int) $cid;
			}

			if (!count($ids) || !count($confirmed))
			{
				return array();
			}

			$res = mysqli_query(db::getInstance()->connection, "SELECT id, start_date, start_time, est_length
			                    FROM calls
			                    WHERE id IN (" . implode(',', $ids) . ")");

			if ($res === false)
			{
				return array();
			}

			$hits = array();

			while ($c = mysqli_fetch_object($res))
			{
				$w = goat_clash_window($c);

				foreach ($confirmed as $sid => $s)
				{
					if (in_array($sid, $ids))
					{
						continue;   /* same package — never a clash */
					}

					if ($w[0] < $s['endUnix'] && $s['startUnix'] < $w[1])
					{
						$hits[$sid] = $s;
					}
				}
			}

			return array_values($hits);
		}
	}

	/* ─────────────────────────────────────────────────────────────────────
	/* ACCEPT WARNINGS — THE GOAT's rules 2, 3 and 4 (DESIGN-accept-warnings).
	/*
	/* Rule 1 (overlap) is goat_offer_clashes above and is a HARD block. These
	/* three are WARNINGS: Crew Hub shows them on the offer card, and
	/* respond-to-call.php refuses an accept that carries any until the crew
	/* member re-sends it with acknowledged=1.
	/*
	/* GROUND TRUTH is check_conflict() in THE GOAT's app.py. Keep the numbers
	/* below in step with LONG_SHIFT_HRS / LONG_GAP_HRS / VENUE_GAP_HRS /
	/* MAX_24H_HRS there. Deliberate differences, each decided by Mike 7 Dec 2026:
	/*   - Rule 2 is skipped when both calls are in the SAME BOOKING (e.g. an
	/*     8 h Load In then the Show). THE GOAT does not skip this yet.
	/*   - Rule 2 fires if EITHER shift is 8 h+. That is what THE GOAT's Schedule
	/*     shows (it checks each pair both ways); its Finder checks only the
	/*     existing shift's length at booking time.
	/*   - Rule 3 compares venue IDs, THE GOAT compares venue names.
	/*   - Rule 4 counts the other calls in the offered package as well as
	/*     confirmed shifts — accepting the package means working all of it.
	/*   - Every warning is returned, not just the first.
	/*
	/* Same-package pairs are never compared for rules 2/3 (one unit), exactly as
	/* goat_offer_clashes. Pairs that overlap are rule 1's business and skipped.
	/* Durations and gaps are real elapsed seconds (unix), so DST is correct.
	/*
	/* PHP 5.x: no ??, no short arrays.
	*/

	if (!defined('GOAT_LONG_SHIFT_HRS')) define('GOAT_LONG_SHIFT_HRS', 8);
	if (!defined('GOAT_LONG_GAP_HRS'))   define('GOAT_LONG_GAP_HRS',   6);
	if (!defined('GOAT_VENUE_GAP_HRS'))  define('GOAT_VENUE_GAP_HRS',  2);
	if (!defined('GOAT_MAX_24H_HRS'))    define('GOAT_MAX_24H_HRS',    16);

	if (!function_exists('goat_warn_is_travel'))
	{
		/* THE GOAT's is_travel_line: decoded name, trimmed, exactly "Travel". */
		function goat_warn_is_travel($name)
		{
			return trim(html_entity_decode((string) $name, ENT_QUOTES, 'UTF-8')) === 'Travel';
		}
	}

	if (!function_exists('goat_warn_hrs'))
	{
		/* 3600 -> "1", 12600 -> "3.5" */
		function goat_warn_hrs($seconds)
		{
			$h = round($seconds / 3600, 1);
			return ($h == floor($h)) ? (string) (int) $h : number_format($h, 1);
		}
	}

	if (!function_exists('goat_warn_label'))
	{
		/* "Load Out, Tue 8 Dec 23:00" — decoded; Crew Hub escapes on render */
		function goat_warn_label($s)
		{
			return html_entity_decode((string) $s['call_name'], ENT_QUOTES, 'UTF-8')
			     . ', ' . date('D j M H:i', $s['startUnix']);
		}
	}

	if (!function_exists('goat_package_calls'))
	{
		/*
		/* The offered calls, in the same shape as goat_confirmed_shifts rows.
		/* Returns false on a query failure.
		*/
		function goat_package_calls($callIDs)
		{
			$ids = array();

			foreach ($callIDs as $cid)
			{
				$ids[] = (int) $cid;
			}

			if (!count($ids))
			{
				return array();
			}

			$res = mysqli_query(db::getInstance()->connection, "SELECT calls.id, calls.call_name,
			                           calls.start_date, calls.start_time, calls.est_length,
			                           calls.bookingID AS booking_id,
			                           bookings.name AS booking_name,
			                           bookings.venueID AS venue_id,
			                           venues.venue AS venue_name
			                    FROM calls
			                    LEFT JOIN bookings ON bookings.id = calls.bookingID
			                    LEFT JOIN venues   ON venues.id   = bookings.venueID
			                    WHERE calls.id IN (" . implode(',', $ids) . ")");

			if ($res === false)
			{
				return false;
			}

			$out = array();

			while ($r = mysqli_fetch_object($res))
			{
				$w = goat_clash_window($r);

				$out[(int) $r->id] = array(
					'call_id'      => (int) $r->id,
					'call_name'    => $r->call_name,
					'booking_name' => $r->booking_name,
					'booking_id'   => (int) $r->booking_id,
					'venue_id'     => (int) $r->venue_id,
					'venue_name'   => $r->venue_name,
					'startUnix'    => $w[0],
					'endUnix'      => $w[1]
				);
			}

			return $out;
		}
	}

	if (!function_exists('goat_warnings_eval'))
	{
		/*
		/* PURE — no database. $package and $confirmed are arrays of the shape
		/* above (keyed or not). Kept separate so a harness can drive it with
		/* fixtures and compare against THE GOAT's check_conflict().
		/*
		/* Returns a list of:
		/*   rule      2 | 3 | 4
		/*   message   plain English for crew
		/*   offer_call_id  the offered call the warning is about
		/*   call_id   the confirmed shift it is against (null for rule 4)
		/*   call_name, start, end   of that confirmed shift ('' for rule 4)
		*/
		function goat_warnings_eval($package, $confirmed)
		{
			$pkg  = array_values($package);
			$conf = array();
			$pkgIds = array();

			foreach ($pkg as $p)
			{
				$pkgIds[(int) $p['call_id']] = true;
			}

			foreach ($confirmed as $c)
			{
				if (!isset($pkgIds[(int) $c['call_id']]))
				{
					$conf[] = $c;   /* a confirmed shift inside the package is the package */
				}
			}

			$out  = array();
			$seen = array();

			/* ---- rules 2 and 3: per (offered call, confirmed shift) pair ---- */

			foreach ($pkg as $t)
			{
				foreach ($conf as $s)
				{
					if ($s['startUnix'] < $t['endUnix'] && $t['startUnix'] < $s['endUnix'])
					{
						continue;   /* overlap — rule 1, handled as a block */
					}

					$gap = ($t['startUnix'] >= $s['endUnix'])
					     ? $t['startUnix'] - $s['endUnix']
					     : $s['startUnix'] - $t['endUnix'];

					$sDur = $s['endUnix'] - $s['startUnix'];
					$tDur = $t['endUnix'] - $t['startUnix'];

					/* Rule 2 — long shift needs a rest gap */
					$long = ($sDur >= GOAT_LONG_SHIFT_HRS * 3600 || $tDur >= GOAT_LONG_SHIFT_HRS * 3600);
					$sameBooking = ((int) $s['booking_id'] > 0 && (int) $s['booking_id'] === (int) $t['booking_id']);
					$travel = (goat_warn_is_travel($s['call_name']) || goat_warn_is_travel($t['call_name']));

					if ($long && $gap < GOAT_LONG_GAP_HRS * 3600 && !$sameBooking && !$travel)
					{
						$longDur = max($sDur, $tDur);
						$key = '2|' . $s['call_id'];

						if (!isset($seen[$key]))
						{
							$seen[$key] = true;
							$out[] = array(
								'rule'          => 2,
								'message'       => 'Only ' . goat_warn_hrs($gap) . ' h between this and your shift '
								                 . goat_warn_label($s) . '. After a ' . goat_warn_hrs($longDur)
								                 . ' h shift we recommend at least ' . GOAT_LONG_GAP_HRS . ' h rest.',
								'offer_call_id' => (int) $t['call_id'],
								'call_id'       => (int) $s['call_id'],
								'call_name'     => $s['call_name'],
								'start'         => date('Y-m-d\TH:i:s', $s['startUnix']),
								'end'           => date('Y-m-d\TH:i:s', $s['endUnix'])
							);
						}
					}

					/* Rule 3 — venue change needs a travel gap */
					if ((int) $s['venue_id'] > 0 && (int) $t['venue_id'] > 0
					    && (int) $s['venue_id'] !== (int) $t['venue_id']
					    && $gap < GOAT_VENUE_GAP_HRS * 3600)
					{
						$key = '3|' . $s['call_id'];

						if (!isset($seen[$key]))
						{
							$seen[$key] = true;
							$from = html_entity_decode((string) $s['venue_name'], ENT_QUOTES, 'UTF-8');
							$out[] = array(
								'rule'          => 3,
								'message'       => 'Only ' . goat_warn_hrs($gap) . ' h between this and your shift '
								                 . goat_warn_label($s) . ($from !== '' ? ' at ' . $from : '')
								                 . '. Allow at least ' . GOAT_VENUE_GAP_HRS . ' h when changing venues.',
								'offer_call_id' => (int) $t['call_id'],
								'call_id'       => (int) $s['call_id'],
								'call_name'     => $s['call_name'],
								'start'         => date('Y-m-d\TH:i:s', $s['startUnix']),
								'end'           => date('Y-m-d\TH:i:s', $s['endUnix'])
							);
						}
					}
				}
			}

			/* ---- rule 4: hours in a rolling 24 h, both of THE GOAT's windows ---- */

			$worst = 0;
			$worstCall = 0;

			foreach ($pkg as $t)
			{
				$others = $conf;

				foreach ($pkg as $p)
				{
					if ((int) $p['call_id'] !== (int) $t['call_id'])
					{
						$others[] = $p;
					}
				}

				$windows = array(
					array($t['endUnix'] - 86400, $t['endUnix']),
					array($t['startUnix'], $t['startUnix'] + 86400)
				);

				foreach ($windows as $win)
				{
					$total = 0;

					foreach ($others as $s)
					{
						if ($s['endUnix'] <= $win[0] || $s['startUnix'] >= $win[1])
						{
							continue;
						}

						$total += min($s['endUnix'], $win[1]) - max($s['startUnix'], $win[0]);
					}

					$a = max($t['startUnix'], $win[0]);
					$b = min($t['endUnix'], $win[1]);

					if ($b > $a)
					{
						$total += $b - $a;
					}

					if ($total > GOAT_MAX_24H_HRS * 3600 && $total > $worst)
					{
						$worst = $total;
						$worstCall = (int) $t['call_id'];
					}
				}
			}

			if ($worst > 0)
			{
				$out[] = array(
					'rule'          => 4,
					'message'       => "With this shift you'd work " . goat_warn_hrs($worst)
					                 . ' h in 24 hours. The limit is ' . GOAT_MAX_24H_HRS . ' h.',
					'offer_call_id' => $worstCall,
					'call_id'       => null,
					'call_name'     => '',
					'start'         => '',
					'end'           => ''
				);
			}

			return $out;
		}
	}

	if (!function_exists('goat_offer_warnings'))
	{
		/*
		/* Warnings for accepting the package $callIDs, against $confirmed from
		/* goat_confirmed_shifts(). Returns false on a query failure — the
		/* accept path must refuse rather than proceed unchecked.
		*/
		function goat_offer_warnings($callIDs, $confirmed)
		{
			$pkg = goat_package_calls($callIDs);

			if ($pkg === false)
			{
				return false;
			}

			return goat_warnings_eval($pkg, $confirmed);
		}
	}


?>
