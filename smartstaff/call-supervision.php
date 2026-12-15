<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('supervision-graph.php');

	header('Content-Type: application/json');

	/*
	/* Maintain crew-boss supervision edges.
	/*
	/* An edge boss_call -> child_call means whoever is confirmed on boss_call
	/* oversees child_call.
	/*
	/* IT GRANTS VISIBILITY AND AUTHORISATION ONLY. IT NEVER BOOKS ANYONE ONTO
	/* ANYTHING. `call_feeds` does that, and the two must not be confused: a
	/* feed moves crew, a supervision edge only decides who may see and contact
	/* them. This endpoint only maintains `call_supervision` — it never touches
	/* call_crew_map, calls, calendars or accounting.
	/*
	/* UNIQUE (child_call) is single-column: ONE boss call per supervised call.
	/* That is what makes rung 2 of the contact hierarchy deterministic where
	/* two boss calls overlap in time, so `set` upserts rather than inserting
	/* (see the write below).
	/*
	/*   action = "set"   : {action, boss_call, child_calls:[>=1], confirm?}
	/*                      All calls must be in the SAME booking. REFUSES
	/*                      (409, not confirmable) a boss call that is not
	/*                      named as one. Warns (and requires confirm:true) if
	/*                      it has no confirmed crew, or if a child is being
	/*                      taken from another boss call.
	/*   action = "clear" : {action, child_calls:[>=1]}
	/*                      REFUSES (409, not confirmable) a clear that would
	/*                      leave a child with no Crew Boss and 2+ Team Leads
	/*                      (D17, slice G); `set` onto a boss call that is
	/*                      cancelled or has nobody confirmed is refused the
	/*                      same way.
	/*   action = "list"  : {action, booking_id}
	/*
	/* LINK BUTTON (BRIEF-default-link-self-submit-off, Release 2, B5). `set`
	/* writes auto = 0 (linked by hand) and clears any "No Crew Boss" marker
	/* on each child; `clear` marks each child the Link button would now offer
	/* and returns them as marked_no_crew_boss (J7). Neither changes a refusal,
	/* a warning or a 409. Both add marker_error ('' when fine) instead of
	/* failing a write that has already happened.
	/*
	/* Admin-only (same gate as call-feeds.php).
	/* PHP 5.x — no null-coalescing, no short array syntax.
	*/

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	/*
	/* D17 ON THE WAY OUT — ADDED in slice G of BRIEF-crew-self-times (§14.4).
	/*
	/* Refuse a change that would leave a supervised call with NO Crew Boss and
	/* TWO OR MORE Team Leads: a `clear`, or a `set` onto a boss call that would
	/* not count — cancelled, or nobody confirmed (review R15). The rule lives in
	/* goat_d17_if_unlinked() (supervision-graph.php); this only reports it.
	/*
	/* 409 WITHOUT needs_confirm — not overridable, like not_boss_named. A
	/* failed lookup is a 500: this is an assertion, and "nothing would break"
	/* must never be what a broken query says.
	*/

	function cs_refuse_if_d17($childIDs, $info)
	{
		$d = goat_d17_if_unlinked($childIDs);

		if (!$d['ok'])
		{
			send_status(500, 'Internal Server Error');
			echo json_encode(array('error' => 'Team Lead check failed: ' . $d['error']));
			die();
		}

		if (count($d['by_call']) === 0)
		{
			return;
		}

		$people = array();

		foreach ($d['by_call'] as $cid => $leads)
		{
			foreach ($leads as $uid) $people[] = $uid;
		}

		$names = goat_sg_user_names($people);
		$calls = array();
		$lines = array();

		foreach ($d['by_call'] as $cid => $leads)
		{
			$nm = array();

			foreach ($leads as $uid)
			{
				$nm[] = isset($names[$uid]) ? $names[$uid] : ('user ' . $uid);
			}

			$callName = (isset($info[$cid]) && isset($info[$cid]->call_name))
			          ? html_entity_decode((string) $info[$cid]->call_name, ENT_QUOTES)
			          : ('call ' . $cid);

			$calls[] = array('call_id' => (int) $cid, 'call_name' => $callName, 'team_leads' => $nm);
			$lines[] = '"' . $callName . '" would have no Crew Boss and ' . count($leads)
			         . ' Team Leads (' . implode(', ', $nm) . ')';
		}

		send_status(409, 'Conflict');
		echo json_encode(array(
			'ok'    => false,
			'type'  => 'd17_team_leads',
			'error' => implode('; ', $lines) . '. Without a Crew Boss a call can only have one Team Lead. '
			         . 'Clear all but one Team Lead first.',
			'calls' => $calls
		));
		die();
	}

	/* ---- ADMIN ONLY ---- */

	if (goat_user_cohort() !== 'admin')
	{
		send_status(403, 'Forbidden');
		die('{"error":"Admin only"}');
	}

	/*
	/* Who granted the access. `call_supervision` is the only smartstaff table
	/* carrying a created_by, and it is the only record of who gave one person
	/* sight of up to 58 other people's names and mobiles.
	/*
	/* Read STRAIGHT FROM THE SESSION — deliberately NOT goat_acting_user_id().
	/* That helper falls through the session check to a service-key branch that
	/* takes userID off $_GET/$_POST, which is right for self-scoped crew
	/* endpoints where the backend asserts identity and wrong here: anything
	/* holding the service key could then stamp an arbitrary created_by and the
	/* audit column would record whoever the caller named.
	/*
	/* The admin gate above has already run, so this should never be 0. Store it
	/* anyway — a 0 is a visible anomaly in an audit column, whereas refusing at
	/* this point would be a confusing failure after a successful auth.
	*/

	$actor = isset($_SESSION[SITE_KEY]['userID']) ? (int) $_SESSION[SITE_KEY]['userID'] : 0;

	/* ---- parse body ---- */

	$raw     = file_get_contents('php://input');
	$payload = json_decode($raw);

	if (!$payload || !isset($payload->action))
	{
		send_status(400, 'Bad Request');
		die('{"error":"Invalid or missing JSON body"}');
	}

	$action = $payload->action;

	/* ======================= LIST ======================= */

	if ($action === 'list')
	{
		$bookingID = isset($payload->booking_id) ? (int) $payload->booking_id : 0;

		if ($bookingID <= 0)
		{
			send_status(422, 'Unprocessable Entity');
			die('{"error":"booking_id required"}');
		}

		/* BOTH ends INNER JOINed, the same rule every helper in
		/* supervision-graph.php follows: an edge whose boss or child call has
		/* been deleted is invisible, because that is the answer those helpers
		/* give. A listing that showed rows the resolver ignores would send ops
		/* looking for a fault that is not there. */

		$res   = mysqli_query(db::getInstance()->connection, "SELECT s.id, s.boss_call, s.child_call,
		                             cb.call_name AS boss_call_name,
		                             cc.call_name AS child_call_name,
		                             s.created, s.created_by
		                      FROM call_supervision s
		                      INNER JOIN calls cb ON cb.id = s.boss_call
		                      INNER JOIN calls cc ON cc.id = s.child_call
		                      WHERE s.booking_id = " . $bookingID . "
		                      ORDER BY cb.start_date, cb.start_time,
		                               cc.start_date, cc.start_time");
		$edges = array();

		if ($res !== false)
		{
			while ($row = mysqli_fetch_object($res))
			{
				$edges[] = array(
					'id'              => (int) $row->id,
					'boss_call'       => (int) $row->boss_call,
					'child_call'      => (int) $row->child_call,
					'boss_call_name'  => $row->boss_call_name,
					'child_call_name' => $row->child_call_name,
					'created'         => (int) $row->created,
					'created_by'      => (int) $row->created_by
				);
			}
		}

		echo json_encode(array(
			'ok'         => true,
			'action'     => 'list',
			'booking_id' => $bookingID,
			'edges'      => $edges
		));
		die();
	}

	/* ---- set / clear share child_calls parsing ---- */

	/*
	/* boss_call is read here but required only by `set`. `clear` is keyed on
	/* the child alone — UNIQUE (child_call) means a child identifies its edge
	/* without naming the boss, so demanding one would be asking for a fact the
	/* caller does not need to know. Reading it before the loop keeps the
	/* self-edge filter one rule for both actions: on `clear` $boss is 0 and the
	/* filter is a no-op, since every id collected is already > 0.
	/*
	/* An UNRECOGNISED action also falls through to here, exactly as it does
	/* in call-feeds.php, so a bad action with no child_calls is rejected by
	/* the check below rather than by the "Unknown action" at the foot of the
	/* file. Both are 422 and the request is refused either way. Gating the
	/* action up here would read better but would make that final line dead
	/* code, and it is the one that answers a well-formed request naming an
	/* action this endpoint does not have.
	*/

	$boss = isset($payload->boss_call) ? (int) $payload->boss_call : 0;

	if ($action === 'set' && $boss <= 0)
	{
		send_status(422, 'Unprocessable Entity');
		die('{"error":"boss_call required"}');
	}

	$children = array();

	if (isset($payload->child_calls) && is_array($payload->child_calls))
	{
		foreach ($payload->child_calls as $v)
		{
			$n = (int) $v;

			if ($n > 0 && $n !== $boss && !in_array($n, $children))
			{
				$children[] = $n;
			}
		}
	}

	if (!count($children))
	{
		send_status(422, 'Unprocessable Entity');
		die('{"error":"child_calls must contain at least one call id other than boss_call"}');
	}

	/* ======================= SET ======================= */

	if ($action === 'set')
	{
		$confirm = (isset($payload->confirm) && $payload->confirm) ? true : false;

		/* all calls must exist and share one booking */

		$all = array_merge(array($boss), $children);
		$res = mysqli_query(db::getInstance()->connection, "SELECT id, bookingID, call_name
		                    FROM calls WHERE id IN (" . implode(',', $all) . ")");

		if ($res === false)
		{
			send_status(500, 'Internal Server Error');
			die('{"error":"calls lookup failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
		}

		$info      = array();
		$bookingID = null;
		$errors    = array();

		while ($row = mysqli_fetch_object($res))
		{
			$info[(int) $row->id] = $row;

			if ($bookingID === null)
			{
				$bookingID = (int) $row->bookingID;
			}
			else if ((int) $row->bookingID !== $bookingID)
			{
				$errors[] = 'All calls must belong to the same booking';
			}
		}

		if (count($info) !== count($all))
		{
			$errors[] = 'One or more calls were not found';
		}

		$errors = array_values(array_unique($errors));

		if (count($errors))
		{
			send_status(422, 'Unprocessable Entity');
			echo json_encode(array('error' => 'set rejected', 'errors' => $errors));
			die();
		}

		/*
		/* NO TIME-OVERLAP CHECK, AND THIS IS NOT AN OVERSIGHT. call-feeds.php
		/* warns on overlap because a feed books crew and two overlapping calls
		/* can never both be confirmed. A supervision edge books nobody, and a
		/* boss routinely oversees calls that run before, after or alongside
		/* their own. There is deliberately no time constraint here.
		/*
		/* Nor is a child that is itself boss-named refused. A boss call
		/* supervising another boss call is unusual, not incoherent, and
		/* nothing is wrong with the child end.
		/*
		/* A SUPERVISOR THAT IS NOT A CREW BOSS CALL IS REFUSED — CHANGED in
		/* slice B of BRIEF-crew-self-times (decision B / D20, Mike 4 Nov 2026).
		/* This used to be the not_boss_named warning, overridable with
		/* confirm:true. Only Crew Boss calls supervise now, and every reader of
		/* the edge (scope, boss lookup, tier, contact) applies
		/* goat_is_boss_call_name() to the boss call and ignores an edge that
		/* fails it. Accepting one here would store a link that does nothing,
		/* which is worse than refusing it.
		/*
		/* 409 WITHOUT needs_confirm, so a client that answers every 409 by
		/* resending with confirm:true still cannot get past it. confirm is not
		/* read for this check at all.
		*/

		if (!goat_is_boss_call_name($info[$boss]->call_name))
		{
			send_status(409, 'Conflict');
			echo json_encode(array(
				'ok'        => false,
				'error'     => '"' . $info[$boss]->call_name . '" is not a Crew Boss call, so it cannot supervise other calls. '
				             . 'Only a call with "Boss" in its name can be linked as the supervisor.',
				'type'      => 'not_boss_named',
				'call_id'   => $boss,
				'call_name' => $info[$boss]->call_name
			));
			die();
		}

		/*
		/* WILL THE NEW LINK COUNT? (review R15) Only a live Crew Boss call —
		/* boss-named (checked above), NOT CANCELLED, with at least one confirmed,
		/* non-promo-pending person — supervises anything (goat_call_tiers()
		/* rule 2). Moving children onto a call that fails either test takes
		/* their Crew Boss away exactly as a clear does, so D17 applies.
		*/

		$bossCancelled = false;

		$bcres = mysqli_query(db::getInstance()->connection, "SELECT " . goat_sg_cancelled_sql('c') . " AS cancelled_at
		                      FROM calls c WHERE c.id = " . (int) $boss . " LIMIT 1");

		if ($bcres === false)
		{
			send_status(500, 'Internal Server Error');
			echo json_encode(array('error' => 'boss call lookup failed: ' . mysqli_error(db::getInstance()->connection)));
			die();
		}

		$bcrow = mysqli_fetch_object($bcres);

		if ($bcrow && $bcrow->cancelled_at !== null && (int) $bcrow->cancelled_at > 0)
		{
			$bossCancelled = true;
		}

		$bossRoster = goat_sg_confirmed_roster(array($boss));

		if (!$bossRoster['ok'])
		{
			send_status(500, 'Internal Server Error');
			echo json_encode(array('error' => 'confirmed-crew lookup failed: ' . $bossRoster['error']));
			die();
		}

		$bossEmpty = (!isset($bossRoster['by_call'][$boss]) || count($bossRoster['by_call'][$boss]) === 0);

		if ($bossCancelled || $bossEmpty)
		{
			cs_refuse_if_d17($children, $info);
		}

		/* WARNINGS — overridable with confirm:true. */

		$warnings = array();

		/* No confirmed crew on the boss call means the edge resolves to nobody.
		/* The message states the actual consequence rather than a generic
		/* caution, because the consequence is specific and provable: rung 2 of
		/* the contact hierarchy finds no one and crew on the supervised calls
		/* fall through to the on-site contact. status = 5 is Confirmed.
		/*
		/* The key column is crewmapID, NOT id. call_crew_map is the one table
		/* here that does not use `id`, and the first cut of this query got it
		/* wrong.
		/*
		/* A FAILED query is therefore a 500, not a warning. Degrading to "warn"
		/* is what hid that mistake: the query failed on every call, so
		/* no_confirmed_boss fired for every boss including one with three
		/* confirmed crew, and a broken query became indistinguishable from a
		/* real finding. A warning that always fires is worse than no warning —
		/* it trains ops to click through the interstitial that also carries the
		/* reassignment warning. */

		$cres = mysqli_query(db::getInstance()->connection, "SELECT ccm.crewmapID FROM call_crew_map ccm
		                     WHERE ccm.callID = " . $boss . "
		                       AND ccm.status = 5
		                     LIMIT 1");

		if ($cres === false)
		{
			send_status(500, 'Internal Server Error');
			die('{"error":"confirmed-crew lookup failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
		}

		if (!mysqli_fetch_object($cres))
		{
			$warnings[] = array(
				'type'      => 'no_confirmed_boss',
				'call_id'   => $boss,
				'call_name' => $info[$boss]->call_name,
				'message'   => '"' . $info[$boss]->call_name . '" has no confirmed crew. '
				             . 'Crew on the supervised calls will be shown the on-site contact instead.'
			);
		}

		/* Children already bossed by a DIFFERENT call. INNER JOIN calls so a
		/* dangling edge raises no warning naming a call that no longer exists —
		/* the upsert below overwrites it either way. */

		$rres = mysqli_query(db::getInstance()->connection, "SELECT s.child_call, s.boss_call, cb.call_name AS boss_call_name
		                     FROM call_supervision s
		                     INNER JOIN calls cb ON cb.id = s.boss_call
		                     WHERE s.child_call IN (" . implode(',', $children) . ")
		                       AND s.boss_call <> " . $boss);

		if ($rres !== false)
		{
			while ($rrow = mysqli_fetch_object($rres))
			{
				$c = (int) $rrow->child_call;

				$warnings[] = array(
					'type'      => 'reassignment',
					'call_id'   => $c,
					'call_name' => $info[$c]->call_name,
					'message'   => '"' . $info[$c]->call_name . '" is currently bossed by '
					             . '"' . $rrow->boss_call_name . '". '
					             . 'Reassign to "' . $info[$boss]->call_name . '"?'
				);
			}
		}

		if (count($warnings) && !$confirm)
		{
			send_status(409, 'Conflict');
			echo json_encode(array('ok' => false, 'needs_confirm' => true, 'warnings' => $warnings));
			die();
		}

		/*
		/* UPSERT, NOT DELETE-THEN-INSERT.
		/*
		/* UNIQUE (child_call) means reassigning a child from boss A to boss B
		/* collides, so a plain INSERT fails. Deleting first would work on an
		/* engine with transactions — but this is MyISAM, so between the DELETE
		/* and the INSERT the child has NO supervisor at all, and a failure
		/* between the two leaves it permanently unsupervised: the call silently
		/* loses its Crew Boss — no tier, no time entry for the boss, and the
		/* contact hierarchy drops to the Team Lead or the on-site contact
		/* (there is no overlap fallback since slice B of BRIEF-crew-self-times).
		/* The upsert has no such
		/* window, and is what call-feeds.php already does on this engine in
		/* production.
		/*
		/* created / created_by are updated on reassignment deliberately: the
		/* row records the CURRENT grant, not the first one. If a history of
		/* grants is ever wanted, that is a separate append-only table, not a
		/* mutable row pretending to be one.
		/*
		/* No mysql_real_escape_string anywhere in this write — every value
		/* interpolated below is an int already cast by the parsing above. There
		/* is no string in this endpoint that reaches SQL.
		*/

		/*
		/* `auto` = 0: linked BY HAND (BRIEF-default-link-self-submit-off B5).
		/* The Link button's endpoint writes 1; a hand link over a button link
		/* sets it back to 0, so the column always says who made the CURRENT
		/* link. Guarded: absent before MIGRATION-link-button.sql.
		*/

		$set  = array();
		$now  = time();
		$auto = goat_sg_have_supervision_auto();

		foreach ($children as $c)
		{
			mysqli_query(db::getInstance()->connection, "INSERT INTO call_supervision
			             (booking_id, boss_call, child_call, created, created_by" . ($auto ? ", `auto`" : "") . ")
			             VALUES (" . $bookingID . ", " . $boss . ", " . $c . ",
			                     " . $now . ", " . $actor . ($auto ? ", 0" : "") . ")
			             ON DUPLICATE KEY UPDATE
			               boss_call  = VALUES(boss_call),
			               booking_id = VALUES(booking_id),
			               created    = VALUES(created),
			               created_by = VALUES(created_by)" . ($auto ? ",
			               `auto`     = VALUES(`auto`)" : ""));

			if (mysqli_error(db::getInstance()->connection))
			{
				send_status(500, 'Internal Server Error');
				die('{"error":"supervision insert failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
			}

			$set[] = $c;
		}

		/*
		/* LINKING WINS (J7): a call linked by hand loses any "No Crew Boss"
		/* marker. After the links, never before — the links are what was
		/* asked for. A marker that won't clear is reported, not a 500: the
		/* links ARE saved, and a 500 would tell THE GOAT they were not. A
		/* linked call is never warned about, so a stale marker on it is
		/* invisible until it is unlinked.
		*/

		$markerError = '';

		if (goat_sg_have_no_crew_boss())
		{
			mysqli_query(db::getInstance()->connection, "DELETE FROM call_no_crew_boss WHERE callID IN (" . implode(',', $set) . ")");

			if (mysqli_error(db::getInstance()->connection))
			{
				$markerError = 'No Crew Boss marker not cleared: ' . mysqli_error(db::getInstance()->connection);
			}
		}

		echo json_encode(array(
			'ok'           => true,
			'action'       => 'set',
			'booking_id'   => $bookingID,
			'boss_call'    => $boss,
			'children'     => $set,
			'warnings'     => $warnings,
			'marker_error' => $markerError
		));
		die();
	}

	/* ======================= CLEAR ======================= */

	if ($action === 'clear')
	{
		/* D17: refuse a clear that would leave a child with no Crew Boss and
		/* two or more Team Leads (slice G). Names come from `calls`. */

		$cinfo = array();
		$cnres = mysqli_query(db::getInstance()->connection, "SELECT id, call_name FROM calls WHERE id IN (" . implode(',', $children) . ")");

		if ($cnres !== false)
		{
			while ($cn = mysqli_fetch_object($cnres))
			{
				$cinfo[(int) $cn->id] = $cn;
			}
		}

		cs_refuse_if_d17($children, $cinfo);

		/* Clearing a child that has no edge is NOT an error — the caller asked
		/* for that child to be unsupervised and it is. Ids are already
		/* (int)-cast by the parsing above. */

		mysqli_query(db::getInstance()->connection, "DELETE FROM call_supervision
		             WHERE child_call IN (" . implode(',', $children) . ")");

		if (mysqli_error(db::getInstance()->connection))
		{
			send_status(500, 'Internal Server Error');
			die('{"error":"supervision delete failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
		}

		/*
		/* UNLINKING MARKS "NO CREW BOSS" (J7, BRIEF-default-link-self-submit-
		/* off B5). A child the Link button would now OFFER — no link (true
		/* after the delete above, which is rule 3), overlapping exactly one
		/* live Crew Boss call, not started, not refused — is marked, set_by =
		/* the actor, so the button doesn't offer it again and the amber warning
		/* doesn't come back. Asked of goat_auto_link_candidates(), the button's
		/* own rule, after the delete. Children it would not offer (no overlap,
		/* two boss calls, started) are left unmarked.
		/*
		/* The unlink has HAPPENED by now, so nothing below is a 500: a marker
		/* that can't be worked out or written comes back as marker_error with
		/* the children it missed, and THE GOAT reports it.
		*/

		$marked      = array();
		$markerError = '';

		if (goat_sg_have_no_crew_boss())
		{
			$bres = mysqli_query(db::getInstance()->connection, "SELECT id, bookingID AS booking_id FROM calls
			                     WHERE id IN (" . implode(',', $children) . ")");

			if ($bres === false)
			{
				$markerError = 'No Crew Boss check failed: ' . mysqli_error(db::getInstance()->connection);
			}
			else
			{
				$byBooking = array();

				while ($brow = mysqli_fetch_object($bres))
				{
					$byBooking[(int) $brow->booking_id][] = (int) $brow->id;
				}

				$now = time();

				foreach ($byBooking as $bid => $kids)
				{
					$cand = goat_auto_link_candidates($bid, $now);

					if (!$cand['ok'])
					{
						$markerError = 'No Crew Boss check failed: ' . $cand['error'];
						continue;
					}

					foreach ($kids as $kid)
					{
						if (!isset($cand['by_call'][$kid]) || $cand['by_call'][$kid]['outcome'] !== 'offer')
						{
							continue;
						}

						mysqli_query(db::getInstance()->connection, "INSERT INTO call_no_crew_boss (callID, set_by, set_at)
						             VALUES (" . $kid . ", " . $actor . ", " . $now . ")
						             ON DUPLICATE KEY UPDATE
						               set_by = VALUES(set_by),
						               set_at = VALUES(set_at)");

						if (mysqli_error(db::getInstance()->connection))
						{
							$markerError = 'No Crew Boss marker not saved for call ' . $kid . ': ' . mysqli_error(db::getInstance()->connection);
							continue;
						}

						$marked[] = $kid;
					}
				}
			}
		}

		echo json_encode(array(
			'ok'                  => true,
			'action'              => 'clear',
			'children'            => $children,
			'marked_no_crew_boss' => $marked,
			'marker_error'        => $markerError
		));
		die();
	}

	send_status(422, 'Unprocessable Entity');
	die('{"error":"Unknown action"}');

?>
