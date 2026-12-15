<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include('call-graph.php');
	include_once('supervision-graph.php');   /* slice G: unlinked_boss_call */
	include_once('offer-clash.php');         /* goat_clash_window: busy_elsewhere / unavailable */

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* READ-ALL (admin / leadership / operations).
	/*
	/* Booking detail backs the in-GOAT view dialog. Includes contact + on-site
	/* phone/mobile and a per-call crew roster (with mobile + confirmation status)
	/* because crew bosses (leadership) need to reach people when crew run late —
	/* so this uses the same goat_can_read_all() gate as list-venues-bulk.php, not
	/* the admin-only gate.
	/*
	/* NOTE: align with the exact helper the other read-all endpoints call.
	*/

	if (!goat_can_read_all())
	{
		http_response_code(403);
		die('{"error":"Admin, Leadership or Operations only"}');
	}

	$bookingID = isset($_GET['id']) ? (int) $_GET['id'] : 0;
	if ($bookingID <= 0)
	{
		http_response_code(400);
		die('{"error":"missing or invalid booking id"}');
	}

	/*
	/* booking + customer + venue + contact + on-site contact
	/*
	/* Schema notes (mirrors view-booking.php's join):
	/*   bookings.userID       -> the booking CONTACT (a users row)
	/*   bookings.onsiteUserID -> the ON-SITE contact (a users row)
	/*   bookings.reference    -> invoice reference (not selected by view-booking)
	/* Raw mysql_* accessor for consistency with list-venues-bulk.php.
	*/

	$sql = "SELECT b.id, b.name, b.creation_date, b.status, b.notes, b.reference,
	               b.customerID, b.venueID, b.userID, b.onsiteUserID,
	               c.customer_name,
	               v.venue, v.address, v.suburb, v.state,
	               ct.firstname AS ct_first, ct.lastname AS ct_last, ct.phone AS ct_phone, ct.mobile AS ct_mobile,
	               os.firstname AS os_first, os.lastname AS os_last, os.phone AS os_phone, os.mobile AS os_mobile
	        FROM bookings b
	        LEFT JOIN customers c ON b.customerID = c.id
	        LEFT JOIN venues v ON b.venueID = v.id
	        LEFT JOIN users ct ON b.userID = ct.id
	        LEFT JOIN users os ON b.onsiteUserID = os.id
	        WHERE b.id = " . $bookingID . "
	        LIMIT 1";

	$res = mysqli_query(db::getInstance()->connection, $sql);
	if ($res === false)
	{
		http_response_code(500);
		die('{"error":"booking query failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
	}

	$b = mysqli_fetch_object($res);
	if (!$b)
	{
		http_response_code(404);
		die('{"error":"booking not found"}');
	}

	/*
	/* booking status: 0 = Active (open), 1 = Closed
	*/

	$bStatusMap = array(0 => 'Active', 1 => 'Closed');
	$bStatusStr = isset($bStatusMap[(int) $b->status]) ? $bStatusMap[(int) $b->status] : ('Status ' . (int) $b->status);

	/*
	/* call_crew_map.status -> label (matches the booked-crew scraper's keywords)
	/*   5 = confirmed, 1 = sent (SMS pending), 6 = declined, 8 = no-show,
	/*   7 = backup, 9 = cancelled, anything else (incl. just-added) = unconfirmed
	/*
	/* 9 = CANCELLED means "WE stood them down", NOT "they said no" (6). The
	/* distinction is what makes the row a billing record: a cancelled call may
	/* still be chargeable to the customer, and who was committed at the moment of
	/* cancellation is the evidence for that. Collapsing the two would also
	/* corrupt crew response-rate stats, which read 6 as a crew DECISION.
	*/

	$crewStatusMap = array(5 => 'confirmed', 1 => 'sent', 6 => 'declined', 8 => 'noshow', 7 => 'backup', 9 => 'cancelled', 0 => 'unconfirmed', 10 => 'noresponse', 11 => 'notdelivered', 12 => 'withdrawn', 13 => 'leftstandby', 14 => 'moved');

	/*
	/* Capability checks for the cancellation columns, mirroring
	/* goat_feeds_have_mode(). Selecting them outright would fail on any
	/* environment where MIGRATION-call-cancellation.sql has not run -- and a
	/* failed query HERE does not degrade to an empty list, it takes the entire
	/* booking dialog down for Ops.
	/*
	/* Absent columns emit cancelled_at null / prev_status null, i.e. "not
	/* cancelled" -- exactly what a never-written column means. The degradation
	/* states nothing untrue.
	*/

	function goat_calls_have_cancelled()
	{
		static $has = null;

		if ($has === null)
		{
			$r   = mysqli_query(db::getInstance()->connection, "SHOW COLUMNS FROM calls LIKE 'cancelled_at'");
			$has = ($r !== false && mysqli_num_rows($r) > 0);
		}

		return $has;
	}

	function goat_ccm_have_prev_status()
	{
		static $has = null;

		if ($has === null)
		{
			$r   = mysqli_query(db::getInstance()->connection, "SHOW COLUMNS FROM call_crew_map LIKE 'prev_status'");
			$has = ($r !== false && mysqli_num_rows($r) > 0);
		}

		return $has;
	}

	/*
	/* Does call_standby_leave exist yet (MIGRATION-leave-standby.sql)?
	/*
	/* Same shape and same reason as the two above: joining a table that is not
	/* there would fail the whole crew query and take the booking dialog down
	/* for ops, rather than degrading one display field. Absent table emits
	/* left_at null, which is what "nobody has left standby on this call" means
	/* anyway, so the degradation states nothing untrue.
	*/

	function goat_have_standby_leave()
	{
		static $has = null;

		if ($has === null)
		{
			$r   = mysqli_query(db::getInstance()->connection, "SHOW TABLES LIKE 'call_standby_leave'");
			$has = ($r !== false && mysqli_num_rows($r) > 0);
		}

		return $has;
	}

	/*
	/* calls + per-call crew roster
	*/

	/*
	/* Feed edges for this booking, in one query. Built into two maps so the
	/* per-call emit below is a lookup, not a query.
	*/

	/* feeds / fed_by carry ALL modes and must keep doing so: offer expansion
	/* uses them and a recommended edge still creates rows. The recommended
	/* subset is emitted alongside, and the client derives locked by difference,
	/* so the shipped app's consumption of feeds/fed_by is unchanged. */

	$feedsOf  = array();   /* call_id -> [target ids], ALL modes */
	$fedByOf  = array();   /* call_id -> [source ids], ALL modes */
	$feedsRec = array();   /* recommended subset */
	$fedByRec = array();

	/* Selecting `mode` outright would fail before the migration has run, and a
	/* failed query here empties the feed maps and takes offer expansion with
	/* it. Fall back to a literal 'locked' — v4.11.0 semantics. */

	$modeSel = goat_feeds_have_mode() ? 'mode' : "'locked' AS mode";

	$fres = mysqli_query(db::getInstance()->connection, "SELECT source_call, target_call, " . $modeSel . "
	                     FROM call_feeds WHERE booking_id = " . $bookingID);

	if ($fres !== false)
	{
		while ($frow = mysqli_fetch_object($fres))
		{
			$s = (int) $frow->source_call;
			$t = (int) $frow->target_call;

			if (!isset($feedsOf[$s]))
			{
				$feedsOf[$s] = array();
			}

			if (!isset($fedByOf[$t]))
			{
				$fedByOf[$t] = array();
			}

			$feedsOf[$s][] = $t;
			$fedByOf[$t][] = $s;

			if ($frow->mode === 'recommended')
			{
				if (!isset($feedsRec[$s]))
				{
					$feedsRec[$s] = array();
				}

				if (!isset($fedByRec[$t]))
				{
					$fedByRec[$t] = array();
				}

				$feedsRec[$s][] = $t;
				$fedByRec[$t][] = $s;
			}
		}
	}

	/*
	/* Supervision edges for this booking, in one query. Same shape as the
	/* feed maps above: collect first, so the per-call emit is a lookup.
	/*
	/* This one booking-wide query stays INLINE rather than going through
	/* supervision-graph.php's per-call helpers: one query beats N. The file
	/* has included supervision-graph.php since slice G of
	/* BRIEF-crew-self-times (for unlinked_boss_call, below), so it now
	/* depends on that file being deployed alongside it — the original reason
	/* for keeping it out (shipping ahead of the supervision migration) no
	/* longer applies.
	/*
	/* BOTH ends INNER JOINed, as in supervision-graph.php and
	/* call-supervision.php: sss::deleteCall does not know this table exists,
	/* so an edge left dangling by a deleted call must stay invisible.
	/*
	/* Ordered by CHILD call time so the client can render `bosses` without
	/* re-sorting.
	/*
	/* If `call_supervision` does not exist, mysql_query returns false, the
	/* guard skips the loop, and every call emits bossed_by 0 / bosses []. That
	/* degradation is deliberate and is the same precedent as `mode` above: a
	/* failed lookup feeding a DISPLAY degrades to empty, because the result is
	/* a visible absence and nobody is told anything untrue. A failed lookup
	/* feeding an ASSERTION (call-supervision.php's safety warning) must 500
	/* instead. This file backs the whole booking dialog; a 500 here would
	/* break booking viewing for all of Ops to hide a feature nothing consumes
	/* yet.
	*/

	$bossOf   = array();   /* child_call -> boss_call id (scalar) */
	$bossesOf = array();   /* boss_call  -> [child ids], call-time order */
	$autoOf   = array();   /* child_call -> 1 if the Link button made the link, else 0 */

	/* `auto` (BRIEF-default-link-self-submit-off B6), guarded: absent
	/* before MIGRATION-link-button.sql, when every link reads 0. */

	$autoSel = goat_sg_have_supervision_auto() ? ", s.`auto` AS auto" : ", 0 AS auto";

	$sres = mysqli_query(db::getInstance()->connection, "SELECT s.boss_call, s.child_call" . $autoSel . "
	                     FROM call_supervision s
	                     INNER JOIN calls cb ON cb.id = s.boss_call
	                     INNER JOIN calls cc ON cc.id = s.child_call
	                     WHERE s.booking_id = " . $bookingID . "
	                     ORDER BY cc.start_date ASC, cc.start_time ASC");

	if ($sres !== false)
	{
		while ($srow = mysqli_fetch_object($sres))
		{
			$bc = (int) $srow->boss_call;
			$cc = (int) $srow->child_call;

			if (!isset($bossesOf[$bc]))
			{
				$bossesOf[$bc] = array();
			}

			$bossesOf[$bc][] = $cc;
			$bossOf[$cc]     = $bc;
			$autoOf[$cc]     = ((int) $srow->auto === 1) ? 1 : 0;
		}
	}

	/*
	/* "NO CREW BOSS" MARKERS (BRIEF-default-link-self-submit-off B6, J7):
	/* per call, null or {set_by, set_by_name, set_at}. A DISPLAY, so a failed
	/* lookup degrades to "none marked" and is logged, as the edges above. It
	/* cannot mislead the warning: goat_unlinked_boss_overlap() reads the same
	/* table and fails on the same fault, which makes unlinked_boss_call null
	/* ("unknown") on every call. Guarded: absent before the migration.
	*/

	$markOf = array();

	if (goat_sg_have_no_crew_boss())
	{
		$mres = mysqli_query(db::getInstance()->connection, "SELECT n.callID AS call_id, n.set_by AS set_by, n.set_at AS set_at
		                     FROM call_no_crew_boss n
		                     INNER JOIN calls c ON c.id = n.callID
		                     WHERE c.bookingID = " . $bookingID);

		if ($mres === false)
		{
			error_log('get-booking: no-crew-boss lookup failed: ' . mysqli_error(db::getInstance()->connection));
		}
		else
		{
			$setBy = array();

			while ($mrow = mysqli_fetch_object($mres))
			{
				$markOf[(int) $mrow->call_id] = array('set_by' => (int) $mrow->set_by, 'set_at' => (int) $mrow->set_at);
				$setBy[] = (int) $mrow->set_by;
			}

			$setByNames = goat_sg_user_names($setBy);

			foreach ($markOf as $cid => $m)
			{
				$markOf[$cid]['set_by_name'] = isset($setByNames[$m['set_by']]) ? $setByNames[$m['set_by']] : '';
			}
		}
	}

	/*
	/* THIS ENDPOINT DOES NOT FILTER CANCELLED CALLS OUT -- deliberately, and it
	/* is the only read that does not. A cancelled call stays in its booking: it
	/* is part of that booking's history and possibly of its invoice. Every OTHER
	/* read gains `cancelled_at IS NULL`; this one gains the FIELDS instead, so
	/* the client can render the call greyed and struck through with its reason.
	*/

	$callCancelSel = goat_calls_have_cancelled()
	               ? ', cancelled_at, cancelled_by, cancel_reason, cancel_charge'
	               : '';

	/*
	/* Late-cancellation columns (BRIEF-late-cancellation-pay), capability-
	/* checked through cohort.php for the same reason as the two above: absent
	/* before the migration, and a failed query here takes the dialog down.
	/* Absent reads as cancel_pay 0 / confirmed_at null / cancel_paid false --
	/* "nobody is paid for this cancellation", which is what D8 did and what
	/* an unmigrated database can still only mean.
	*/

	$havePay = goat_ccm_have_cancel_pay();

	if ($havePay)
		$callCancelSel .= ', cancel_pay, cancel_times_confirmed_at';

	/*
	/* cancel_paid uses the EDITABLE test (paid, and the call not settled
	/* under the old rule), so this dialog and the Enter Times grid agree
	/* about who can have times. Needs calls joined, as ccx.
	*/

	$paidSel = $havePay
	         ? ', ' . goat_ccm_cancel_editable_sql('call_crew_map', 'ccx') . ' AS cancel_paid'
	         : '';

	$paidJoin = $havePay
	          ? ' INNER JOIN calls ccx ON ccx.id = call_crew_map.callID'
	          : '';

	/*
	/* Open call-outs touching this booking (brief §D7), in two booking-wide
	/* queries so the per-call emit is a lookup:
	/*
	/*   $calloutOf[callID]       — the open call-out OPENED on that call, with
	/*                              counts from its member rows on that call
	/*                              (downstream rows reset with it are not
	/*                              double-counted as extra people asked)
	/*   $calloutMember[callID][userID] — a member row in ANY open call-out,
	/*                              which includes downstream rows reset by a
	/*                              call-out opened on an upstream call
	/*
	/* If the tables are missing (PHP ahead of the migration) both queries fail
	/* and every call reads callout:null, callout_member:false.
	*/

	$calloutOf     = array();
	$calloutMember = array();

	$cores = mysqli_query(db::getInstance()->connection, "SELECT co.id, co.callID, co.opened_at, co.places,
	                             COUNT(cm.id)                                       AS asked,
	                             COUNT(CASE WHEN cm.outcome = 'confirmed' THEN 1 END) AS confirmed,
	                             COUNT(CASE WHEN cm.outcome = 'declined'  THEN 1 END) AS declined,
	                             COUNT(CASE WHEN cm.outcome = 'backup'    THEN 1 END) AS backup
	                      FROM call_callout co
	                      INNER JOIN calls c ON c.id = co.callID AND c.bookingID = " . $bookingID . "
	                      LEFT JOIN call_callout_member cm ON cm.callout_id = co.id AND cm.callID = co.callID
	                      WHERE co.closed_at IS NULL
	                      GROUP BY co.id");

	if ($cores !== false)
	{
		while ($co = mysqli_fetch_object($cores))
		{
			$calloutOf[(int) $co->callID] = array(
				'id'        => (int) $co->id,
				'opened_at' => (int) $co->opened_at,
				'places'    => (int) $co->places,
				'asked'     => (int) $co->asked,
				'confirmed' => (int) $co->confirmed,
				'declined'  => (int) $co->declined,
				'backup'    => (int) $co->backup,
			);
		}
	}

	$cmres = mysqli_query(db::getInstance()->connection, "SELECT cm.callID, cm.userID
	                      FROM call_callout_member cm
	                      INNER JOIN call_callout co ON co.id = cm.callout_id AND co.closed_at IS NULL
	                      INNER JOIN calls c ON c.id = cm.callID AND c.bookingID = " . $bookingID);

	if ($cmres !== false)
	{
		while ($cm = mysqli_fetch_object($cmres))
		{
			$calloutMember[(int) $cm->callID][(int) $cm->userID] = true;
		}
	}

	/*
	/* BOOKED ELSEWHERE / UNAVAILABLE (DESIGN-reoffer-availability v0.2,
	/* BRIEF-reoffer-availability + addendum 1). Built once for the booking, so
	/* the per-row emit below is a lookup. Keyed [callID][userID].
	/*
	/*   $busyOf    — CONFIRMED (5) on another live call whose window overlaps
	/*                this one (R1, R3). Times from `calls` through
	/*                goat_clash_window(), half-open, cancelled calls ignored:
	/*                the Crew Hub rule in offer-clash.php, so a row flagged
	/*                here is a row whose offer Crew Hub locks.
	/*   $unavailOf — an overlapping SmartStaff unavailability (calendars
	/*                type 1; D5, R2). Crew Hub does NOT lock on this.
	/*
	/* Rows checked: status 0, 1, 6, 10 and 13 (13 because reoffer-declined.php
	/* re-offers it too). The SQL date bounds only narrow the rows; the exact
	/* test is in PHP. The calendars upper bound is +3 days, not +2, so a
	/* MySQL session in UTC cannot drop a real overlap (addendum A7).
	/*
	/* A DISPLAY: a failed query is logged and that list is null ("unknown")
	/* on every row. Never a 500 — same precedent as unlinked_boss_call.
	/*
	/* ACCESSOR: mysql_*, as the rest of this file and offer-clash.php. Adds
	/* to the PHP 8 backlog; convert with the file.
	/*
	/* The NEW strings (other call name, other booking name, calendars.title)
	/* are blanked when they are not valid UTF-8: json_encode() below returns
	/* false on one bad byte and that would blank the whole booking dialog
	/* (addendum A6). Existing fields are emitted as they always were.
	*/

	function goat_gb_utf8_or_blank($s)
	{
		if ($s === null)
		{
			return '';
		}

		$s = (string) $s;

		return (@preg_match('//u', $s) === 1) ? $s : '';
	}

	function goat_gb_by_start_unix($x, $y)
	{
		if ($x['start_unix'] === $y['start_unix'])
		{
			return 0;
		}

		return ($x['start_unix'] < $y['start_unix']) ? -1 : 1;
	}

	$availStatuses = array(0, 1, 6, 10, 13);

	$busyOf       = array();
	$busyKnown    = true;
	$unavailOf    = array();
	$unavailKnown = true;

	/*
	/* FOUR SMALL QUERIES WITH LITERAL BOUNDS, NOT ONE JOIN -- deliberately.
	/*
	/* `calls` has no index on bookingID, `calendars` has none on user, and
	/* call_crew_map's userID index is badly skewed (a regular has thousands
	/* of rows). As a single join the confirmed-elsewhere lookup either drove
	/* from a full scan of every call (the optimizer's choice, ~16 million row
	/* visits) or, forced crew-first, walked every shift each person has EVER
	/* been confirmed on; on test, 30 Nov 2026, that did not finish for a
	/* 1,380-row booking. So the work is cut by DATE first, with constants the
	/* optimizer cannot misjudge, and matched in PHP:
	/*
	/*   1. this booking's calls and their windows
	/*   2. its checked rows (status 0/1/6/10/13), by (callID, status)
	/*   3. every CONFIRMED row on a live call within a day of one of those
	/*      call days, by calls.start_date then (callID, status)
	/*   4. every unavailability inside the same span (one pass of calendars)
	/*
	/* A booking with no checked rows stops after step 2.
	*/

	$avCalls = array();   /* callID -> array(start, end, day) */
	$avRows  = array();   /* checked rows: array(callID, userID) */
	$avUsers = array();   /* userID -> true, for the checked rows */
	$avDays  = array();   /* calls.start_date -> true, calls with a checked row */

	$avRes = mysqli_query(db::getInstance()->connection, "SELECT id, start_date, start_time, est_length
	                      FROM calls WHERE bookingID = " . $bookingID);

	if ($avRes === false)
	{
		error_log('get-booking: busy lookup failed: ' . mysqli_error(db::getInstance()->connection));
		error_log('get-booking: unavail lookup failed: (calls not read)');
		$busyKnown    = false;
		$unavailKnown = false;
	}
	else
	{
		while ($avRow = mysqli_fetch_object($avRes))
		{
			$avW = goat_clash_window($avRow);
			$avCalls[(int) $avRow->id] = array($avW[0], $avW[1], (int) $avRow->start_date);
		}
	}

	if ($busyKnown && count($avCalls))
	{
		$avRes = mysqli_query(db::getInstance()->connection, "SELECT callID, userID FROM call_crew_map
		                      WHERE callID IN (" . implode(',', array_keys($avCalls)) . ")
		                        AND status IN (0, 1, 6, 10, 13)");

		if ($avRes === false)
		{
			error_log('get-booking: busy lookup failed: ' . mysqli_error(db::getInstance()->connection));
			error_log('get-booking: unavail lookup failed: (checked rows not read)');
			$busyKnown    = false;
			$unavailKnown = false;
		}
		else
		{
			while ($avRow = mysqli_fetch_object($avRes))
			{
				$avCid = (int) $avRow->callID;
				$avUid = (int) $avRow->userID;

				$avRows[]               = array($avCid, $avUid);
				$avUsers[$avUid]        = true;
				$avDays[$avCalls[$avCid][2]] = true;
			}
		}
	}

	if (count($avRows))
	{
		/*
		/* The call days, each widened by a day either side (an overnight
		/* shift), merged into disjoint ranges. A booking whose calls are
		/* months apart asks for those days only, not everything between.
		*/

		$avDayList = array_keys($avDays);
		sort($avDayList);

		$avRanges = array();

		foreach ($avDayList as $avDay)
		{
			$avLo = (int) $avDay - 86400;
			$avHi = (int) $avDay + 86400;
			$avN  = count($avRanges);

			if ($avN && $avLo <= $avRanges[$avN - 1][1])
			{
				if ($avHi > $avRanges[$avN - 1][1])
				{
					$avRanges[$avN - 1][1] = $avHi;
				}
			}
			else
			{
				$avRanges[] = array($avLo, $avHi);
			}
		}

		$avRangeSql = array();

		foreach ($avRanges as $avR)
		{
			$avRangeSql[] = 'oc.start_date BETWEEN ' . $avR[0] . ' AND ' . $avR[1];
		}

		$avCancelSql = goat_calls_have_cancelled() ? ' AND oc.cancelled_at IS NULL' : '';

		/* ---- 3. confirmed elsewhere ---- */

		$avRes = mysqli_query(db::getInstance()->connection, "SELECT o.userID AS user_id,
		                             oc.id AS call_id, oc.bookingID AS booking_id, oc.call_name, ob.name AS booking_name,
		                             oc.start_date, oc.start_time, oc.est_length
		                      FROM calls oc
		                      INNER JOIN call_crew_map o ON o.callID = oc.id AND o.status = 5
		                      LEFT  JOIN bookings ob     ON ob.id = oc.bookingID
		                      WHERE (" . implode(' OR ', $avRangeSql) . ")" . $avCancelSql);

		if ($avRes === false)
		{
			error_log('get-booking: busy lookup failed: ' . mysqli_error(db::getInstance()->connection));
			$busyKnown = false;
		}
		else
		{
			$avConf = array();   /* userID -> [confirmed shift] */

			while ($avRow = mysqli_fetch_object($avRes))
			{
				$avUid = (int) $avRow->user_id;

				if (!isset($avUsers[$avUid]))
				{
					continue;   /* nobody with a checked row on this booking */
				}

				$avB = goat_clash_window($avRow);

				$avConf[$avUid][] = array(
					'call_id'      => (int) $avRow->call_id,
					'booking_id'   => (int) $avRow->booking_id,
					'call_name'    => goat_gb_utf8_or_blank($avRow->call_name),
					'booking_name' => goat_gb_utf8_or_blank($avRow->booking_name),
					'start_unix'   => (int) $avB[0],
					'end_unix'     => (int) $avB[1]
				);
			}

			foreach ($avRows as $avPair)
			{
				$avCid = $avPair[0];
				$avUid = $avPair[1];

				if (!isset($avConf[$avUid]))
				{
					continue;
				}

				foreach ($avConf[$avUid] as $avShift)
				{
					if ($avShift['call_id'] === $avCid)
					{
						continue;   /* only the call itself is excluded (R3) */
					}

					/* half-open: back-to-back is not a clash */
					if ($avCalls[$avCid][0] < $avShift['end_unix'] && $avShift['start_unix'] < $avCalls[$avCid][1])
					{
						/* keyed by the other call's id, so each appears once */
						$busyOf[$avCid][$avUid][$avShift['call_id']] = $avShift;
					}
				}
			}
		}

		/* ---- 4. unavailable ---- */

		$avRes = mysqli_query(db::getInstance()->connection, "SELECT cal.id AS cal_id, cal.user AS user_id,
		                             cal.start AS u_start, cal.end AS u_end, cal.title AS u_title
		                      FROM calendars cal
		                      WHERE cal.type = 1
		                        AND cal.start < FROM_UNIXTIME(" . ((int) $avDayList[count($avDayList) - 1] + 3 * 86400) . ")
		                        AND cal.end   > FROM_UNIXTIME(" . ((int) $avDayList[0] - 86400) . ")");

		if ($avRes === false)
		{
			error_log('get-booking: unavail lookup failed: ' . mysqli_error(db::getInstance()->connection));
			$unavailKnown = false;
		}
		else
		{
			$avUn = array();   /* userID -> [unavailability] */

			while ($avRow = mysqli_fetch_object($avRes))
			{
				$avUid = (int) $avRow->user_id;

				if (!isset($avUsers[$avUid]))
				{
					continue;
				}

				$avS = strtotime($avRow->u_start);
				$avE = strtotime($avRow->u_end);

				if ($avS === false || $avE === false)
				{
					continue;
				}

				$avUn[$avUid][(int) $avRow->cal_id] = array(
					'start_unix' => (int) $avS,
					'end_unix'   => (int) $avE,
					'title'      => goat_gb_utf8_or_blank(html_entity_decode((string) $avRow->u_title, ENT_QUOTES))
				);
			}

			foreach ($avRows as $avPair)
			{
				$avCid = $avPair[0];
				$avUid = $avPair[1];

				if (!isset($avUn[$avUid]))
				{
					continue;
				}

				foreach ($avUn[$avUid] as $avCalID => $avU)
				{
					if ($avU['start_unix'] < $avCalls[$avCid][1] && $avCalls[$avCid][0] < $avU['end_unix'])
					{
						$unavailOf[$avCid][$avUid][$avCalID] = $avU;
					}
				}
			}
		}
	}

	/*
	/* "NOT LINKED TO ITS CREW BOSS CALL" — slice G of BRIEF-crew-self-times
	/* (§14.5, D24 gate G2). Per call, the id of the live Crew Boss call on this
	/* booking it overlaps without being linked to, or 0. The rule is
	/* goat_unlinked_boss_overlap() in supervision-graph.php, the one
	/* implementation THE GOAT's booking dialog, All Bookings and Ops lane all
	/* read. A DISPLAY, so a failed lookup never takes the booking dialog down
	/* — but it emits NULL on every call, not 0 (review R17), the same as
	/* get-bookings-bulk.php's unlinked_calls: 0 means "linked or nothing to
	/* link", null means "unknown", and THE GOAT shows nothing for unknown.
	*/

	$unlinkedOf = array();
	$ul = goat_unlinked_boss_overlap(array($bookingID));
	$ulKnown = $ul['ok'];

	if ($ulKnown)
	{
		$unlinkedOf = $ul['by_call'];
	}

	$calls = array();
	$cres = mysqli_query(db::getInstance()->connection, "SELECT id, call_name, start_date, start_time, est_length, required, notes, link_group" . $callCancelSel . "
	                     FROM calls
	                     WHERE bookingID = " . $bookingID . "
	                     ORDER BY start_date ASC, start_time ASC");

	if ($cres !== false)
	{
		while ($call = mysqli_fetch_object($cres))
		{
			$callID    = (int) $call->id;
			$crew      = array();
			$booked    = 0;
			$confirmed = 0;
			$cancelled = 0;

			$prevSel = goat_ccm_have_prev_status() ? ', call_crew_map.prev_status' : '';

			/*
			/* When they took themselves off standby (status 13). MAX(left_at) is
			/* the LATEST: a row can leave standby, be re-offered (D6), accept
			/* back onto standby and leave again, so call_standby_leave can hold
			/* more than one row per user and call. The newest is the one the
			/* dialog should show.
			*/

			$lsSel  = goat_have_standby_leave() ? ', lsx.left_at AS left_at' : '';
			$lsJoin = goat_have_standby_leave()
			        ? ' LEFT JOIN (SELECT userID, MAX(left_at) AS left_at
			                         FROM call_standby_leave
			                        WHERE callID = ' . $callID . '
			                        GROUP BY userID) lsx
			                   ON lsx.userID = call_crew_map.userID'
			        : '';

			$crres = mysqli_query(db::getInstance()->connection, "SELECT users.id, users.firstname, users.lastname, users.mobile, users.phone,
			                             users.ein, users.email,
			                             call_crew_map.status, call_crew_map.is_call_boss" . $prevSel . $paidSel . ",
			                             cca.id AS change_ack_id,
			                             cpa.promoted_at AS promo_at,
			                             cpa.acked_at    AS promo_acked_at,
			                             COALESCE(ohx.n, 0) AS expired_rounds" . $lsSel . "
			                      FROM call_crew_map" . $paidJoin . "
			                      LEFT JOIN users ON call_crew_map.userID = users.id
			                      LEFT JOIN call_change_ack cca
			                             ON cca.callID = call_crew_map.callID
			                            AND cca.userID = call_crew_map.userID
			                      LEFT JOIN call_promo_ack cpa
			                             ON cpa.callID = call_crew_map.callID
			                            AND cpa.userID = call_crew_map.userID
			                      LEFT JOIN (SELECT userID, COUNT(*) AS n
			                                   FROM offer_history
			                                  WHERE callID = " . $callID . "
			                                  GROUP BY userID) ohx
			                             ON ohx.userID = call_crew_map.userID" . $lsJoin . "
			                      WHERE call_crew_map.callID = " . $callID . "
			                      ORDER BY users.lastname ASC, users.firstname ASC");

			if ($crres !== false)
			{
				while ($cr = mysqli_fetch_object($crres))
				{
					$st        = (int) $cr->status;
					$statusStr = isset($crewStatusMap[$st]) ? $crewStatusMap[$st] : 'unconfirmed';
					$booked++;

					if ($st === 5)
						$confirmed++;

					/*
					/* Counted SEPARATELY, and NOT deducted from $booked. $booked
					/* has always been the raw assigned count including declined
					/* and no-show; cancelled belongs in the same bucket. The
					/* client needs the split so it can say "5 assigned, 2
					/* cancelled" rather than silently shrinking a roster.
					*/

					if ($st === 9)
						$cancelled++;

					/*
					/* Ops re-confirm badge: a call_change_ack row means this crew
					/* member has an OUTSTANDING timing change. GUARDED to status 5/7
					/* so a stale row on an admin-declined person never renders a
					/* badge (the 5/7 confirmed/backup rows are the filling risk ops
					/* care about).
					*/
					$changePending = (($st === 5 || $st === 7) && $cr->change_ack_id !== null) ? true : false;

					/*
					/* Ops promotion badge: an unanswered call_promo_ack row means
					/* this crew member was promoted off standby and has not
					/* confirmed. GUARDED to status 5 — a promotion only ever lands
					/* on 5, and a stale row on someone since declined must not
					/* render a badge.
					*/
					$promoPending = ($st === 5 && $cr->promo_at !== null && $cr->promo_acked_at === null) ? true : false;

					/*
					/* Call-out tag: re-offered by an open call-out and not yet
					/* answered. GUARDED to status 1 — once they answer, or the
					/* close reverts them to 7, the tag goes.
					*/
					$calloutMem = ($st === 1 && isset($calloutMember[$callID][(int) $cr->id])) ? true : false;

					/*
					/* Booked elsewhere / unavailable (maps built above). A list
					/* for a checked status with a working lookup -- array() when
					/* there is nothing -- and null for any other status or a
					/* failed lookup. null is "unknown", never "free".
					*/
					$avUid     = (int) $cr->id;
					$avChecked = in_array($st, $availStatuses, true);
					$busyList  = null;
					$unavList  = null;

					if ($avChecked && $busyKnown)
					{
						$busyList = isset($busyOf[$callID][$avUid]) ? array_values($busyOf[$callID][$avUid]) : array();
						usort($busyList, 'goat_gb_by_start_unix');
					}

					if ($avChecked && $unavailKnown)
					{
						$unavList = isset($unavailOf[$callID][$avUid]) ? array_values($unavailOf[$callID][$avUid]) : array();
						usort($unavList, 'goat_gb_by_start_unix');
					}

					$crew[] = array(
						'id'             => (int) $cr->id,
						'name'           => trim($cr->firstname . ' ' . $cr->lastname),
						'firstname'      => html_entity_decode($cr->firstname, ENT_QUOTES),
						'lastname'       => html_entity_decode($cr->lastname, ENT_QUOTES),
						'ein'            => $cr->ein,
						'email'          => $cr->email,
						'mobile'         => $cr->mobile,
						'phone'          => $cr->phone,
						'status'         => $statusStr,
						/*
						/* What they WERE when they were stood down; null on every
						/* non-cancelled row. "Was this person CONFIRMED, or merely
						/* offered, when we cancelled them?" is the first question
						/* anyone raising the invoice asks.
						*/
						'prev_status'    => (isset($cr->prev_status) && $cr->prev_status !== null) ? (int) $cr->prev_status : null,
						/*
						/* Unix time they took themselves off standby, for the muted
						/* "Left standby {when}" on a status-13 row. Null on every
						/* other row, and null everywhere if the migration has not
						/* run — the client treats both the same.
						*/
						'left_at'        => (isset($cr->left_at) && $cr->left_at !== null) ? (int) $cr->left_at : null,
						/*
						/* Paid as if the call went ahead, and still open for times
						/* (goat_ccm_cancel_editable_sql: stood down from Confirmed,
						/* pay or charge ticked, call not settled under the old
						/* rule). Its times reach payroll and the invoice as ordinary
						/* hours.
						*/
						'cancel_paid'    => (isset($cr->cancel_paid) && (int) $cr->cancel_paid === 1),
						'is_call_boss'   => (int) $cr->is_call_boss,
						'change_pending' => $changePending,
						'promo_pending'  => $promoPending,
						/* Earlier rounds of this offer withdrawn by the reminder cron
						/* (offer_history). Drives THE GOAT's "2nd offer" tag. */
						'expired_rounds' => (int) $cr->expired_rounds,
						/* Confirmed on an overlapping live call (DESIGN-reoffer-availability R1).
						/* [] = checked, none. null = not a checked status, or the lookup failed. */
						'busy_elsewhere' => $busyList,
						/* Overlapping SmartStaff unavailability (calendars type 1). Same []/null. */
						'unavailable'    => $unavList,
						/* The promotion's group key (its promoted_at) while pending,
						/* else null. Rows sharing it were promoted together, so the
						/* dialog can say "promoted with the load-out" (brief Part A). */
						'promo_group'    => $promoPending ? (int) $cr->promo_at : null,
						'callout_member' => $calloutMem,
					);
				}
			}

			$fc = goat_call_feed_counts($callID);

			$calls[] = array(
				'call_id'    => $callID,
				'call_name'  => $call->call_name,
				'start_date' => (int) $call->start_date,
				'start_time' => $call->start_time,
				'est_length' => $call->est_length,
				'required'   => (int) $call->required,
				'notes'      => $call->notes,
				'link_group' => ($call->link_group === null ? null : (int) $call->link_group),
				/*
				/* cancelled_at IS the predicate: null = live. The other three
				/* carry the billing intent recorded at cancel time -- ops decide
				/* chargeable every time, so cancel_charge is a decision, never a
				/* default.
				*/
				'cancelled_at'   => (isset($call->cancelled_at) && $call->cancelled_at !== null) ? (int) $call->cancelled_at : null,
				'cancelled_by'   => (isset($call->cancelled_by) && $call->cancelled_by !== null) ? (int) $call->cancelled_by : null,
				'cancel_reason'  => isset($call->cancel_reason) ? $call->cancel_reason : '',
				'cancel_charge'  => isset($call->cancel_charge) ? (int) $call->cancel_charge : 0,
				/*
				/* The pay decision (D13) and the ops done-tick. While either
				/* tick is on and confirmed_at is null, the call's pre-filled
				/* times are still waiting for Rich to check them.
				*/
				'cancel_pay'                => isset($call->cancel_pay) ? (int) $call->cancel_pay : 0,
				'cancel_times_confirmed_at' => (isset($call->cancel_times_confirmed_at) && $call->cancel_times_confirmed_at !== null) ? (int) $call->cancel_times_confirmed_at : null,
				'feeds'              => isset($feedsOf[$callID]) ? $feedsOf[$callID] : array(),
				'fed_by'             => isset($fedByOf[$callID]) ? $fedByOf[$callID] : array(),
				'feeds_recommended'  => isset($feedsRec[$callID]) ? $feedsRec[$callID] : array(),
				'fed_by_recommended' => isset($fedByRec[$callID]) ? $fedByRec[$callID] : array(),
				/* NOTE THE ASYMMETRY WITH FEEDS. feeds and fed_by are both
				/* arrays because a call may be fed by many. bossed_by is a
				/* SCALAR because UNIQUE (child_call) permits exactly one
				/* supervisor. 0 means unsupervised — the same answer
				/* goat_supervision_boss_call() gives for that condition.
				/* Deliberately not null: link_group above uses null, but every
				/* consumer of a supervision value tests truthiness, and 0
				/* spares the client a null/0 split. */
				'bossed_by'          => isset($bossOf[$callID])   ? $bossOf[$callID]   : 0,
				/* 1 = the Link button made this call's link (B6); 0 = by hand, or no link */
				'bossed_by_auto'     => isset($autoOf[$callID])   ? $autoOf[$callID]   : 0,
				'bosses'             => isset($bossesOf[$callID]) ? $bossesOf[$callID] : array(),
				/* null, or {set_by, set_by_name, set_at}: marked "No Crew Boss" (J7) */
				'no_crew_boss'       => isset($markOf[$callID])   ? $markOf[$callID]   : null,
				'unlinked_boss_call' => $ulKnown ? (isset($unlinkedOf[$callID]) ? (int) $unlinkedOf[$callID] : 0) : null,
				'committed'          => $fc['committed'],
				'reserved'           => $fc['reserved'],
				'likely'             => $fc['likely'],
				'free_to_fill'       => $fc['free_to_fill'],
				'booked'     => $booked,
				'confirmed'  => $confirmed,
				'cancelled'  => $cancelled,
				'callout'    => isset($calloutOf[$callID]) ? $calloutOf[$callID] : null,
				'crew'       => $crew,
			);
		}
	}

	/*
	/* assemble response
	*/

	$out = array(
		'booking_id'    => $bookingID,
		'name'          => $b->name,
		'creation_date' => (int) $b->creation_date,
		'date_str'      => ($b->creation_date ? date('M j, Y', (int) $b->creation_date) : ''),
		'status'        => $bStatusStr,
		'status_id'     => (int) $b->status,
		'reference'     => $b->reference,
		'notes'         => $b->notes,
		'customer'      => array(
			'id'   => (int) $b->customerID,
			'name' => $b->customer_name,
		),
		'venue'         => array(
			'id'      => (int) $b->venueID,
			'name'    => $b->venue,
			'address' => $b->address,
			'suburb'  => $b->suburb,
			'state'   => $b->state,
		),
		'contact'       => array(
			'id'     => (int) $b->userID,
			'name'   => trim($b->ct_first . ' ' . $b->ct_last),
			'phone'  => $b->ct_phone,
			'mobile' => $b->ct_mobile,
		),
		'onsite'        => array(
			'id'     => (int) $b->onsiteUserID,
			'name'   => trim($b->os_first . ' ' . $b->os_last),
			'phone'  => $b->os_phone,
			'mobile' => $b->os_mobile,
		),
		'calls'         => $calls,
	);

	echo json_encode($out);

?>
