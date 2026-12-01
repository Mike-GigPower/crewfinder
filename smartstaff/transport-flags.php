<?php

	/*
	/* TRANSPORT ANSWERS FOR MANY CREW AT ONCE -- what Crew Finder calls ONCE
	/* PER SEARCH, feeding the car icon, the new "Own car only" tick and the
	/* existing "Exclude public-transport-only crew" tick.
	/*
	/*   POST { "user_ids": [ ... ] }
	/*   ->   { ok, flags: { "123": { mode, confirmed } } }
	/*
	/* BRIEF-crew-transport.md §2.4.
	/*
	/* Ids with NO row are ABSENT from the map, exactly as dietary-flags.php
	/* leaves them out. The caller treats absent as not answered -- which is
	/* what makes "Crew who haven't answered are left out of Own car only"
	/* (§5.3) fall out of the data rather than needing a rule.
	/*
	/* THIS IS THE HOTTEST PATH IN THE FEATURE. _finder_assess() calls it once
	/* per search with one id per candidate, and `plan_staffing` calls that.
	/* Hence the deliberately thin payload: `mode` and `confirmed` and nothing
	/* else. The note is NOT here -- Crew Finder never prints it (only the crew
	/* record does, through transport-get.php), and sending up to 3,000 notes
	/* on every keystroke-driven re-search would be the whole response.
	/*
	/* Admin + operations + LEADERSHIP sessions, via
	/* goat_transport_can_read_others() (§0.3). Leadership IS INCLUDED here,
	/* which is the one thing to get right in this file: Crew Finder runs for
	/* leadership, and a 403 would leave them with a search that refuses to run
	/* whenever either transport tick is on (§5.3's error path). That is the
	/* difference from dietary-flags.php, where leadership's 403 is intended.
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
	/* (goat_transport_is_crew(), and both backfills join `users` on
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
					'SELECT user_id, mode, confirmed_at
					   FROM crew_transport
					  WHERE user_id IN (' . $in . ')');
				$st->execute($chunk);

				while ($row = $st->fetch())
				{
					$flags[(string) (int) $row['user_id']] = array(
						'mode'      => (string) $row['mode'],
						'confirmed' => ($row['confirmed_at'] !== null)
					);
				}
			}
		}
		catch (PDOException $e)
		{
			/*
			/* A 500 here is LOAD-BEARING, not just tidiness. §5.3 says that
			/* when either transport tick is on, a failure must make the search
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
