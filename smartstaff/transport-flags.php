<?php

	/*
	/* ANSWERS FOR MANY CREW AT ONCE -- what Crew Finder calls ONCE PER SEARCH,
	/* feeding the 🚗 icon and the "Has a vehicle" tick.
	/*
	/*   POST { "user_ids": [ ... ] }
	/*   ->   { ok, flags: { "123": { has_vehicle: true|false, confirmed } } }
	/*
	/* BRIEF-crew-transport.md §2.4, as replaced by
	/* BRIEF-crew-transport-addendum-3.md §F2. `has_vehicle` replaces `mode`.
	/*
	/* THE TWO TICKS BECAME ONE (§E3, §F5): "Has a vehicle"
	/* (require_vehicle -- keeps has_vehicle = true only). The v1
	/* "Exclude public-transport-only crew" tick and its exclude_pt gate are
	/* GONE, because there is no longer a public-transport answer to exclude on
	/* -- No now means "no vehicle", whatever the reason.
	/*
	/* Ids with NO row are ABSENT from the map, exactly as dietary-flags.php
	/* leaves them out. The caller treats absent as not answered -- which is
	/* what makes "Crew who haven't answered are left out" (§F5) fall out of
	/* the data rather than needing a rule.
	/*
	/* THIS IS THE HOTTEST PATH IN THE FEATURE. _finder_assess() calls it once
	/* per search with one id per candidate, and `plan_staffing` calls that.
	/* Hence the deliberately thin payload: `has_vehicle` and `confirmed` and
	/* nothing else. There is no note to leave out any more -- v1's reason for
	/* the thin shape is now structural.
	/*
	/* `has_vehicle` GOES OUT AS A REAL JSON BOOLEAN. PDO hands the TINYINT back
	/* as the string "0" or "1" on this box, and a caller doing
	/* `if (flags[id].has_vehicle)` on "0" would read No as Yes -- which would
	/* put somebody with no vehicle on a regional call. Cast here, in one place,
	/* the same way goat_transport_payload() does for the single-subject shape.
	/*
	/* Admin + operations + LEADERSHIP sessions, via
	/* goat_transport_can_read_others() (§0.3). Leadership IS INCLUDED here,
	/* which is the one thing to get right in this file: Crew Finder runs for
	/* leadership, and a 403 would leave them with a search that refuses to run
	/* whenever the vehicle tick is on. That is the difference from
	/* dietary-flags.php, where leadership's 403 is intended.
	/*
	/* THE SERVICE KEY IS NOT ENOUGH (§2.4). goat_user_cohort() returns null
	/* without a session, so the Crew Hub path gets 401 and never a roster of
	/* other people's answers -- Crew Hub is self-scope only.
	/*
	/* PHP 5.6. JSON on every path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/transport-lib.php');

	header('Content-Type: application/json');

	/*
	/* MAX_IDS is the roster-sized cap (§2.4): one id per candidate a search is
	/* about to assess, and the whole crew roster is well under this. CHUNK is
	/* the size of each IN (...) -- 3,000 placeholders in one prepared
	/* statement is a needless stress on the driver, and chunking is the house
	/* pattern (office-notes-bulk.php, accounting-ready-lib.php's
	/* GOAT_READY_ID_CHUNK).
	*/

	$MAX_IDS = 3000;
	$CHUNK   = 500;

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
	{
		goat_json_error(405, 'POST only');
		exit;
	}

	/*
	/* goat_user_cohort() FIRST, and not goat_acting_user_id(): the latter
	/* accepts the service key and would turn a path that must be refused into
	/* a 200 for an asserted id. No session is 401, a session with the wrong
	/* cohort is 403.
	*/

	if (goat_user_cohort() === null)
	{
		goat_json_error(401, 'Not authenticated');
		exit;
	}

	if (!goat_transport_can_read_others())
	{
		goat_json_error(403, 'Not permitted');
		exit;
	}

	$body = json_decode(file_get_contents('php://input'), true);

	if (!is_array($body) || !isset($body['user_ids']) || !is_array($body['user_ids']))
	{
		goat_json_error(400, 'user_ids array required');
		exit;
	}

	/* dedupe and sanitise; every id is cast, no string reaches SQL */

	$ids = array();

	foreach ($body['user_ids'] as $raw)
	{
		$id = (int) $raw;

		if ($id > 0)
		{
			$ids[$id] = true;
		}
	}

	if (count($ids) > $MAX_IDS)
	{
		goat_json_error(400, 'at most ' . $MAX_IDS . ' user_ids');
		exit;
	}

	/*
	/* NO usergroupID FILTER HERE, unlike office-notes-bulk.php. Every writer
	/* of crew_transport already refuses a non-crew subject
	/* (goat_transport_is_crew(), and both §F3 backfills join `users` on
	/* usergroupID = 3), so a non-crew id has no row and is absent for free.
	/* An extra query per chunk on the search path would buy nothing.
	*/

	$flags = array();

	if (count($ids) > 0)
	{
		$pdo = goat_pdo();

		if ($pdo === null)
		{
			goat_json_error(503, 'Transport storage is unavailable');
			exit;
		}

		try
		{
			foreach (array_chunk(array_keys($ids), $CHUNK) as $chunk)
			{
				$in = implode(',', array_fill(0, count($chunk), '?'));

				$st = $pdo->prepare(
					'SELECT user_id, has_vehicle, confirmed_at
					   FROM crew_transport
					  WHERE user_id IN (' . $in . ')');
				$st->execute($chunk);

				while ($row = $st->fetch())
				{
					$flags[(string) (int) $row['user_id']] = array(
						'has_vehicle' => ((int) $row['has_vehicle'] === 1),
						'confirmed'   => ($row['confirmed_at'] !== null)
					);
				}
			}
		}
		catch (PDOException $e)
		{
			/*
			/* A 500 here is LOAD-BEARING, not just tidiness. §F5 keeps §5.3's
			/* rule: when the vehicle tick is on, a failure must make the search
			/* REFUSE rather than return a filtered-looking result -- the same
			/* principle as the licence filter declining to run on absent data.
			/* THE GOAT can only tell the difference between "nobody matched"
			/* and "I could not check" if this answers with an error status.
			*/

			error_log('transport-flags: read failed: ' . $e->getMessage());
			goat_json_error(500, 'Could not load transport answers');
			exit;
		}
	}

	/* An empty PHP array encodes as [] -- send {} so the shape never changes. */

	echo json_encode(array(
		'ok'    => true,
		'flags' => (count($flags) > 0) ? $flags : new stdClass()
	));
