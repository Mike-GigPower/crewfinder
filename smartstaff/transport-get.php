<?php

	/*
	/* READ ONE CREW MEMBER'S ANSWER -- do they have a vehicle for regional
	/* events.
	/*
	/*   GET ?subject=<userID>
	/*   ->   the one payload shape from goat_transport_payload():
	/*        { ok, user_id, state, has_vehicle, label, confirmed, updated_at,
	/*          updated_source }
	/*
	/* BRIEF-crew-transport.md §2.2, as replaced by
	/* BRIEF-crew-transport-addendum-3.md §F2. `has_vehicle` and `label`
	/* replace v1's `mode`, `label` and `note`; there is no note anywhere now
	/* (§E4).
	/*
	/* Allowed when the subject IS the caller (Crew Hub's own page, or anybody
	/* looking at their own record, on EITHER path), or when the caller's
	/* SESSION cohort is admin, operations or LEADERSHIP (§0.3 -- Crew Finder
	/* runs for leadership, so leadership reads transport; it does not write
	/* it). Anything else is 403.
	/*
	/* UNLIKE office-notes-get.php THERE IS A SELF PATH, and unlike
	/* dietary-get.php the reading set INCLUDES LEADERSHIP. See
	/* goat_transport_can_read_others() in transport-lib.php for why the cohort
	/* is only ever read from the session and never from the service-key path's
	/* asserted id.
	/*
	/* NO VIEWING LOG. There is no reveal to record: the 🚗 icon prints on every
	/* Crew Finder result by design.
	/*
	/* NO ROW IS NOT AN ERROR. A crew member who has not answered yet gets
	/* HTTP 200 and state 'not_answered' -- Crew Hub draws the empty form from
	/* it and THE GOAT prints "Not answered". A 404 here would have both
	/* surfaces showing an error for the commonest case on the day this ships,
	/* and after the v2 DROP that is EVERY crew member until the §F3 backfills
	/* run.
	/*
	/* PHP 5.6. JSON on every path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/transport-lib.php');

	header('Content-Type: application/json');

	/*
	/* goat_acting_user_id() resolves BOTH paths -- the session user, or the
	/* userID the Crew Hub backend asserts behind the service key -- and emits
	/* its own 401 and exits when neither is present. Same opening as
	/* dietary-get.php.
	/*
	/* On the service-key path the asserted id arrives on the QUERY STRING
	/* (?userID=...), because $_POST is empty when the body is JSON. That is a
	/* note for the caller, not something this file can choose.
	*/

	$viewerID = (int) goat_acting_user_id();

	if ($viewerID <= 0)
	{
		goat_json_error(401, 'Not authenticated');
		exit;
	}

	$subjectID = 0;

	if (isset($_GET['subject']))
	{
		$subjectID = (int) $_GET['subject'];
	}

	if ($subjectID <= 0)
	{
		goat_json_error(400, 'subject required');
		exit;
	}

	/*
	/* Authorisation BEFORE the crew-record test, so a caller with no business
	/* here cannot use the 400/403 difference to learn whether an id is a crew
	/* record. Same order as office-notes-get.php.
	*/

	if ($subjectID !== $viewerID && !goat_transport_can_read_others())
	{
		goat_json_error(403, 'Not permitted');
		exit;
	}

	/*
	/* Answers exist on CREW records only (usergroupID = 3). Checked on the read
	/* as well as the write, so a stale id that never should have had an answer
	/* gets the same reply from every endpoint.
	*/

	if (!goat_transport_is_crew($subjectID))
	{
		goat_json_error(400, 'Not a crew record');
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Transport storage is unavailable');
		exit;
	}

	$row = null;

	try
	{
		$st = $pdo->prepare(
			'SELECT ' . goat_transport_columns() . '
			   FROM crew_transport
			  WHERE user_id = ?');
		$st->execute(array($subjectID));
		$found = $st->fetch();

		if (is_array($found))
		{
			$row = $found;
		}
	}
	catch (PDOException $e)
	{
		error_log('transport-get: read failed for subject ' . $subjectID . ': ' . $e->getMessage());
		goat_json_error(500, 'Could not load the transport answer');
		exit;
	}

	echo json_encode(goat_transport_payload($subjectID, $row));
