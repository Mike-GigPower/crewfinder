<?php

	/*
	/* READ ONE CREW MEMBER'S OFFICE NOTES -- the whole live thread.
	/*
	/*   GET ?subject=<userID>
	/*   ->   { ok, user_id, notes: [ ...newest first, live only... ], count }
	/*
	/* Admin + operations SESSIONS only, via goat_office_notes_can_read()
	/* (addendum A2). Leadership gets 403. So does the Crew Hub service-key
	/* path, which is the one that must never see these -- see the long note in
	/* office-notes-lib.php for why the gate is the SESSION cohort and never
	/* goat_can_read_all().
	/*
	/* UNLIKE dietary-get.php THERE IS NO SELF PATH. A crew member reading
	/* their own office notes is precisely what must not happen; the subject
	/* being the caller earns no access at all here.
	/*
	/* No viewing log. These are the office's own working notes, read dozens of
	/* times a day by the people who wrote them, and a log of that is noise --
	/* the same call as dietary's D9, for a weaker reason than the emergency
	/* card's.
	/*
	/* PHP 5.6. JSON on every path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/office-notes-lib.php');

	header('Content-Type: application/json');

	/*
	/* goat_user_cohort() FIRST, and not goat_acting_user_id(): the latter
	/* accepts the service key and would turn a path that must be 403 into a
	/* 200 for an asserted id. A missing session is 401, a wrong cohort 403.
	*/

	$cohort = goat_user_cohort();

	if ($cohort === null)
	{
		goat_json_error(401, 'Not authenticated');
		exit;
	}

	if (!goat_office_notes_can_read())
	{
		goat_json_error(403, 'Not permitted');
		exit;
	}

	$viewerID = (int) $_SESSION[SITE_KEY]['userID'];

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
	/* Office notes exist on CREW records only (usergroupID = 3). Checked on the
	/* read as well as the write, so a stale id that never should have had notes
	/* gets the same answer from every endpoint.
	*/

	if (!goat_office_notes_is_crew($subjectID))
	{
		goat_json_error(400, 'Not a crew record');
		exit;
	}

	/* The notes may live in GOAT 27's database now: see office-notes-web.php. */

	if (goat_notes_on_web())
	{
		goat_notes_pass_on('get', $viewerID, array('subject' => $subjectID));
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Office notes are unavailable');
		exit;
	}

	$notes = array();

	try
	{
		/*
		/* deleted_at IS NULL, newest first -- idx_crn_user is
		/* (user_id, deleted_at, created_at) so this is equality, equality,
		/* then the sort, all from the index.
		/*
		/* id DESC after created_at DESC: created_at is a DATETIME with
		/* one-second resolution, and two notes added in the same second would
		/* otherwise come back in an arbitrary order that changes between
		/* reads.
		*/

		$st = $pdo->prepare(
			'SELECT ' . goat_office_notes_columns() . '
			   FROM crew_record_notes
			  WHERE user_id = ?
			    AND deleted_at IS NULL
			  ORDER BY created_at DESC, id DESC');
		$st->execute(array($subjectID));

		while ($row = $st->fetch())
		{
			$notes[] = goat_office_notes_row($row, $viewerID);
		}
	}
	catch (PDOException $e)
	{
		error_log('office-notes-get: read failed for subject ' . $subjectID . ': ' . $e->getMessage());
		goat_json_error(500, 'Could not load office notes');
		exit;
	}

	echo json_encode(array(
		'ok'      => true,
		'user_id' => $subjectID,
		'notes'   => $notes,
		'count'   => count($notes)
	));
