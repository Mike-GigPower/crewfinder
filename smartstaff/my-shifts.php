<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('resolve-call-contact.php');
	/*
	/* SLICE C2 — THE OPT-IN. Gives rung 2 of the contact hierarchy its
	/* explicit call_supervision link. Since slice B of BRIEF-crew-self-times
	/* the link is the ONLY way rung 2 finds a boss call (the overlap fallback
	/* is gone), and it also supplies the tiers behind can_send_times.
	/*
	/* THIS LINE LOOKS UNUSED AND IS NOT. Nothing in this file calls into
	/* supervision-graph.php directly; resolve-call-contact.php reaches it via
	/* function_exists('goat_supervision_boss_call'), guarded at the call site to
	/* avoid a circular include (see the comment there). Remove this include and
	/* rung 2 silently finds nothing — no error, no failed test — and every
	/* crew member on a linked call is handed the Team Lead or the on-site
	/* contact instead of their Crew Boss. (This file now also calls
	/* goat_boss_scope() and goat_call_tiers() directly, so removing it would
	/* now fail loudly as well.)
	*/
	include_once('supervision-graph.php');
	include_once('time-submission-graph.php');   /* slice D: my_submission */

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* SELF endpoint — returns the logged-in user's OWN calendar (shifts +
	/* unavailabilities) for a bounded window. Scoped to $_SESSION userID, so a
	/* crew member can only read their own schedule. No admin gate.
	/*
	/* This is the self-scoped sibling of get-shifts-bulk.php (which is admin
	/* only and returns every crew member). Field shapes are kept identical so
	/* the app can reuse the same parsing for "My Utilization" and "My Schedule".
	/*
	/*   type = 1  -> unavailability   (call FK is NULL)
	/*   type = 2  -> shift            (call FK populated)
	/*
	/* IMPORTANT: a type-2 calendar row on its own does NOT prove the crew member
	/* is confirmed. A row can linger after a call was declined (status 6) or was
	/* only ever assigned/offered. So for type-2 rows we ALSO require a matching
	/* call_crew_map row with status = 5 (Confirmed). Without this check, declined
	/* calls leak into "My Shifts". Backups (status 7) never get a calendar row,
	/* so they are naturally excluded.
	*/


	$userID = goat_acting_user_id();

	/*
	/* validate input — start, end: YYYY-MM-DD (inclusive start, exclusive end)
	*/

	$start_raw = isset($_GET['start']) ? $_GET['start'] : '';
	$end_raw   = isset($_GET['end'])   ? $_GET['end']   : '';

	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_raw) ||
	    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_raw))
	{
		http_response_code(400);
		die('{"error":"start and end must be YYYY-MM-DD"}');
	}

	$start_ts = strtotime($start_raw . ' 00:00:00');
	$end_ts   = strtotime($end_raw   . ' 00:00:00');

	if ($start_ts === false || $end_ts === false || $end_ts <= $start_ts)
	{
		http_response_code(400);
		die('{"error":"invalid date range"}');
	}

	/* cap the window at 120 days to protect the DB */

	if (($end_ts - $start_ts) > (120 * 86400))
	{
		http_response_code(400);
		die('{"error":"window exceeds 120 days"}');
	}

	$start_sql = $db->sc(date('Y-m-d 00:00:00', $start_ts));
	$end_sql   = $db->sc(date('Y-m-d 00:00:00', $end_ts));

	/*
	/* Single query: this user's calendars rows overlapping the window, joined
	/* to calls + bookings + venues for shift context. Mirrors get-shifts-bulk
	/* but with `cal.user = <self>` instead of returning all crew.
	/*
	/* The EXISTS(...) guard is the fix: a type-2 (shift) row is only returned
	/* when this same user has a CONFIRMED (status 5) call_crew_map row for that
	/* call. Type-1 (unavailability) rows are unaffected.
	/*
	/* is_call_boss is read by a CORRELATED SUBQUERY, not by widening the EXISTS
	/* into a join. A join to call_crew_map would multiply calendar rows if a
	/* (callID, userID) pair ever had more than one row — which should not
	/* happen, but MyISAM enforces nothing, and silently doubling a crew
	/* member's shifts is a far worse failure than one extra indexed lookup.
	/* The subquery leads on (userID, callID), the existing index, and returns
	/* NULL for type-1 rows (cal.call is NULL) — read only in the type-2 branch.
	/*
	/* It drives the "Crew list" link on the shift card: a call boss can see who
	/* else is on their call and ring them. my-shift-history.php already emits
	/* this field; this brings upcoming shifts into line with past ones.
	*/

	$sql = "
		SELECT
			cal.id          AS event_id,
			cal.user        AS user_id,
			cal.title       AS title,
			cal.start       AS start_dt,
			cal.end         AS end_dt,
			cal.type        AS event_type,
			cal.call        AS call_id,
			c.bookingID     AS booking_id,
			c.call_name     AS call_name,
			b.name          AS booking_name,
			v.venue         AS venue_name,
			v.address       AS venue_address,
			v.suburb        AS venue_suburb,
			v.state         AS venue_state,
			v.postcode      AS venue_postcode,
			cca.prev_start_date AS prev_start_date,
			cca.prev_start_time AS prev_start_time,
			cca.prev_est_length AS prev_est_length,
			cca.changed_at      AS changed_at,
			cpa.promoted_at     AS promoted_at,
			cpa.acked_at        AS promo_acked_at,
			c.start_date        AS call_start_date,
			c.start_time        AS call_start_time,
			c.est_length        AS call_est_length,
			c.times_filled      AS times_filled,
			(
			  SELECT ccb.is_call_boss
			  FROM call_crew_map ccb
			  WHERE ccb.callID = cal.call
			    AND ccb.userID = cal.user
			    AND ccb.status = 5
			  LIMIT 1
			)                   AS is_call_boss
		FROM calendars cal
		LEFT JOIN calls    c ON c.id  = cal.call
		LEFT JOIN bookings b ON b.id  = c.bookingID
		LEFT JOIN venues   v ON v.id  = b.venueID
		LEFT JOIN call_change_ack cca
		       ON cca.callID = cal.call
		      AND cca.userID = cal.user
		LEFT JOIN call_promo_ack cpa
		       ON cpa.callID = cal.call
		      AND cpa.userID = cal.user
		WHERE cal.user = $userID
		  AND cal.start < $end_sql
		  AND cal.end   > $start_sql
		  AND cal.type IN (1, 2)
		  AND (
		        cal.type = 1
		        OR (
		             c.id IS NOT NULL
		             AND EXISTS (
		               SELECT 1
		               FROM call_crew_map ccm
		               WHERE ccm.callID = cal.call
		                 AND ccm.userID = cal.user
		                 AND ccm.status = 5
		             )
		           )
		      )
		ORDER BY cal.start ASC
	";

	$result = mysqli_query(db::getInstance()->connection, $sql);

	if ($result === false)
	{
		http_response_code(500);
		die('{"error":"query failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
	}

	/*
	/* SUPERVISORY SCOPE, RESOLVED ONCE — ADDED 27 Aug 2026 (slice C4).
	/*
	/* BOTH of these are WHOLE-SCOPE queries, not per-call tests. Calling either
	/* inside the row loop would issue one query per shift, and this endpoint
	/* returns up to 56 days of them — a visible slowdown on the busiest page in
	/* Crew Hub. Resolve once, test with in_array() below.
	/*
	/*   $bossScope — the calls this user may SEE AS A BOSS: carrying the Crew
	/*                Boss pill or the Team Lead tick on the call itself, or a
	/*                child of a live dedicated boss call they are confirmed
	/*                on. (Who may ENTER times is narrower —
	/*                goat_time_entry_scope(); it is not read here.)
	/*   $bossCalls — the user's OWN dedicated boss calls. A SEPARATE SET, and
	/*                the reason is the whole point of this slice: goat_boss_
	/*                scope() reaches a container ONLY through its direct
	/*                branch, which requires the is_call_boss flag. The
	/*                supervisory branch adds a boss call's CHILDREN and never
	/*                the boss call itself. So a confirmed-but-unflagged boss —
	/*                Q4's normal case, 18 of 22 containers on test — is not in
	/*                scope for their own Crew Boss call and would see no Crew
	/*                list button on the one card they most need it from.
	/*
	/* Both return array() for most crew, which is the point: can_see_crew then
	/* collapses to is_call_boss and nothing changes for the roster at large.
	*/

	$bossScope = goat_boss_scope($userID);
	$bossCalls = goat_boss_calls_for_user($userID);

	/*
	/* SELF-SUBMITTED TIMES — ADDED in slice D of BRIEF-crew-self-times.
	/*
	/* The rows are BUFFERED so the two new fields can be resolved for every
	/* past shift in one pass each — goat_call_tiers() over all of them, and
	/* one query for the viewer's live submissions — rather than per shift.
	/* Same reasoning as $bossScope above.
	/*
	/* "Past" means STARTED: goat_call_window()'s start, from the call row, is
	/* at or before now (and the call has a usable date). That is the same test submit-my-times.php gates on,
	/* so the button and the endpoint cannot disagree about when a shift is
	/* sendable.
	/*
	/* Both resolutions DEGRADE: this is a display. A failed tier lookup makes
	/* can_send_times 0 everywhere, which hides a button rather than showing
	/* one that the endpoint would refuse.
	*/

	$rows      = array();
	$startedOf = array();   /* callID => true for type-2 rows that have started */
	$now       = time();

	while ($r = mysqli_fetch_object($result))
	{
		$rows[] = $r;

		/* same start test as submit-my-times.php, including its refusal of a
		   call with no date or an unparseable start (review R6) */

		if ($r->event_type == 2 && $r->call_start_date !== null && (int) $r->call_start_date > 0)
		{
			$cw = goat_call_window((object) array(
				'start_date' => $r->call_start_date,
				'start_time' => $r->call_start_time,
				'est_length' => $r->call_est_length
			));

			if ($cw['start'] !== false && (int) $cw['start'] > 0 && $cw['start'] <= $now)
			{
				$startedOf[(int) $r->call_id] = true;
			}
		}
	}

	$tierOf  = array();
	$liveSub = array();

	/*
	/* NO source COLUMN, NO BUTTON (review R9). submit-my-times.php refuses a
	/* self write where call_time_submissions.source is missing (slice A not
	/* run), so offering the button there would only lead to a 500.
	*/

	$haveSource = goat_ts_have_source();

	if (count($startedOf) > 0)
	{
		$tiers = goat_call_tiers(array_keys($startedOf));

		if ($tiers['ok'])
		{
			foreach ($tiers['by_call'] as $tcid => $tinfo)
			{
				$tierOf[(int) $tcid] = $tinfo['tier'];
			}
		}

		$liveSub = goat_live_submissions_for_user($userID, array_keys($startedOf));
	}

	$shifts   = array();
	$unavails = array();

	$promoWithdrawMemo = array();   /* promoted_at => promo_declining_withdraws (C5) */

	foreach ($rows as $row)
	{
		$entry = array(
			'event_id' => (int) $row->event_id,
			'user_id'  => (int) $row->user_id,
			'title'    => $row->title,
			'start'    => date('Y-m-d\TH:i:s', strtotime($row->start_dt)),
			'end'      => date('Y-m-d\TH:i:s', strtotime($row->end_dt)),
		);

		if ($row->event_type == 2)
		{
			$entry['call_id']      = (int) $row->call_id;
			$entry['booking_id']   = (int) $row->booking_id;
			$entry['call_name']    = $row->call_name;
			$entry['booking_name'] = $row->booking_name;
			$entry['venue']          = $row->venue_name;
			$entry['venue_address']  = (string) $row->venue_address;
			$entry['venue_suburb']   = (string) $row->venue_suburb;
			$entry['venue_state']    = (string) $row->venue_state;
			$entry['venue_postcode'] = (string) $row->venue_postcode;

			/*
			/* Is this crew member FLAGGED as the call boss on this call? A fact
			/* about the call_crew_map row and nothing more — the "Crew list"
			/* link is gated on can_see_crew below, not on this, since 27 Aug
			/* 2026. Always emitted (1 or 0) rather than omitted when false, so
			/* the portal can tell "not the boss" from "old PHP that never sent
			/* the field".
			*/

			$entry['is_call_boss'] = ((int) $row->is_call_boss === 1) ? 1 : 0;

			/*
			/* MAY THIS CREW MEMBER SEE THE CREW LIST FOR THIS CALL? A SEPARATE
			/* QUESTION FROM is_call_boss, AND IT NEEDS A SEPARATE FIELD.
			/*
			/* is_call_boss is a FACT ABOUT A call_crew_map ROW and other
			/* consumers read it as exactly that. Widening it to mean "may see
			/* the crew" would make it lie to every one of them. This is the
			/* honestly-named boolean for the question the UI actually has.
			/*
			/* TRUE BY ANY OF THREE ROUTES, matching the union my-call-crew.php
			/* gates on:
			/*
			/*   1. flagged is_call_boss on this call
			/*   2. holding it through a call_supervision edge (slice C3)
			/*   3. it IS one of the viewer's own dedicated boss calls
			/*
			/* Route 3 is not redundant with route 2 and the difference is what
			/* this slice exists for. goat_boss_scope() reaches a container only
			/* via its DIRECT branch, which requires the flag; its supervisory
			/* branch adds children and never the container. A boss confirmed on
			/* a Crew Boss call and not flagged on it — Q4's normal case — is
			/* therefore absent from their own container's scope, and the Crew
			/* Boss card is the one card on their shifts page that is actually
			/* theirs: the children are not on this page at all, because they
			/* are not confirmed on them.
			/*
			/* ADDITIVE. is_call_boss is emitted unchanged directly above; no
			/* existing consumer moves.
			*/

			$entry['can_see_crew'] =
				(((int) $row->is_call_boss === 1)
				 || in_array((int) $row->call_id, $bossScope)
				 || in_array((int) $row->call_id, $bossCalls))
					? 1 : 0;

			/*
			/* Contact hierarchy — who does this crew member call? Resolved at READ
			/* time, never cached into a notification: the boss can change after an
			/* offer goes out. See DESIGN-call-contact-hierarchy.
			/*
			/* FUTURE SHIFTS ONLY. A finished shift needs no contact, and the window
			/* here is capped at 120 days — skipping the past keeps the query count
			/* proportional to what is actually upcoming.
			*/

			if (strtotime($row->end_dt) >= time())
				$entry['contacts'] = goat_resolve_call_contact((int) $row->call_id, (int) $row->user_id);

			/*
			/* A matched call_change_ack row means this confirmed shift has an
			/* OUTSTANDING timing change awaiting the crew member's Accept/Decline.
			/* Emit the "was" timing so the portal can render the delta. Resolved
			/* the SAME way as the offer/backup endpoints (unix date + start_time;
			/* end = start + prev_est_length hours). No match -> omit change_pending.
			*/
			if ($row->prev_start_date !== null)
			{
				$prevDateStr  = date('Y-m-d', (int) $row->prev_start_date);
				$prevStartTs  = strtotime($prevDateStr . ' ' . $row->prev_start_time);
				$prevEndTs    = $prevStartTs + (int) round(((double) $row->prev_est_length) * 3600);

				$entry['change_pending'] = true;
				$entry['prev_start']     = date('Y-m-d\TH:i:s', $prevStartTs);
				$entry['prev_end']       = date('Y-m-d\TH:i:s', $prevEndTs);
				$entry['changed_at']     = (int) $row->changed_at;
			}

			/*
			/* A call_promo_ack row with no acked_at means ops promoted this crew
			/* member off standby and they have not answered. The portal renders
			/* Accept/Decline. No match, or already answered -> omit entirely.
			/*
			/* promo_declining_withdraws (brief C5): the calls declining this
			/* promotion would also withdraw, OUTSIDE the group — the decline
			/* warning, in the shape my-call-offers.php uses for
			/* declining_withdraws. Computed by the same helper
			/* respond-to-promotion.php acts on, so the warning cannot disagree
			/* with the action. Per group, so every entry in a group carries
			/* the same list; memoised on promoted_at.
			*/
			if ($row->promoted_at !== null && $row->promo_acked_at === null)
			{
				$entry['promo_pending'] = true;
				$entry['promoted_at']   = (int) $row->promoted_at;

				$pkey = (int) $row->promoted_at;

				if (!isset($promoWithdrawMemo[$pkey]))
				{
					include_once('promo-group.php');

					$promoWithdrawMemo[$pkey] = goat_promo_declining_withdraws(
						$userID,
						goat_promo_group($userID, (int) $row->call_id)
					);
				}

				$entry['promo_declining_withdraws'] = $promoWithdrawMemo[$pkey];
			}

			/*
			/* can_send_times / my_submission — slice D, ADDITIVE, PAST
			/* (started) SHIFTS ONLY. Absent on an upcoming shift, the way
			/* `contacts` is absent on a finished one.
			/*
			/*   can_send_times  1 when the call is tier `self`, has started,
			/*                   is not approved (times_filled non-zero), the
			/*                   viewer is not promo-pending on it, and the
			/*                   source column exists — the same tests
			/*                   submit-my-times.php gates on. The per-call Ops
			/*                   switch is NOT applied here: it lives in
			/*                   Supabase, and the self-times Edge Function sets
			/*                   this to false on the way out where Ops turned
			/*                   it off.
			/*   my_submission   the viewer's LIVE submission on the call when it
			/*                   is a SELF submission (source = 'self'), else
			/*                   null. A boss-entered row is not "my submission"
			/*                   even though it is about the viewer.
			*/

			$cidNow = (int) $row->call_id;

			if (isset($startedOf[$cidNow]))
			{
				$promoPendingHere = ($row->promoted_at !== null && $row->promo_acked_at === null);

				/* times_filled: any non-zero value is approved (review R8) */

				$entry['can_send_times'] =
					($haveSource
					 && (isset($tierOf[$cidNow]) && $tierOf[$cidNow] === 'self')
					 && (int) $row->times_filled === 0
					 && !$promoPendingHere)
						? 1 : 0;

				$mine = null;

				if (isset($liveSub[$cidNow])
				    && isset($liveSub[$cidNow]['source'])
				    && $liveSub[$cidNow]['source'] === 'self')
				{
					$s  = $liveSub[$cidNow];
					$bk = array();

					foreach (goat_time_submission_breaks((int) $s['id']) as $b)
					{
						$bk[] = array(
							'start_time'     => substr((string) $b['start_time'], 0, 5),
							'start_next_day' => (int) $b['start_next_day'],
							'duration_mins'  => (int) $b['duration_mins']
						);
					}

					$mine = array(
						'id'           => (int) $s['id'],
						'on_time'      => substr((string) $s['on_time'], 0, 5),
						'off_time'     => substr((string) $s['off_time'], 0, 5),
						'off_next_day' => (int) $s['off_next_day'],
						'breaks'       => $bk,
						'note'         => ($s['note'] === null ? '' : $s['note']),
						'submitted_at' => ($s['submitted_at'] === null ? '' : $s['submitted_at'])
					);
				}

				$entry['my_submission'] = $mine;
			}

			$shifts[] = $entry;
		}
		else
		{
			$entry['reason'] = $row->title;
			$unavails[] = $entry;
		}
	}

	echo json_encode(array(
		'window'   => array('start' => $start_raw, 'end' => $end_raw),
		'shifts'   => $shifts,
		'unavails' => $unavails,
	));

?>
