<?php

	/*
	/* TAKE BACK ONE OFFICE NOTE, within 10 minutes of writing it (D5).
	/*
	/*   POST { "subject": 123, "id": 456 }
	/*   ->   { ok, id, deleted: true }
	/*   ->   409 { "error": "This note can no longer be deleted" }
	/*
	/* Admin + operations SESSIONS only (addendum A2). Leadership 403, service
	/* key 403.
	/*
	/* SOFT DELETE: deleted_at / deleted_by are set and the row stays. Every
	/* read filters deleted_at IS NULL, so the note is gone from the thread,
	/* the header and the Finder filter -- but the thread's history survives
	/* and a mistake is recoverable in phpMyAdmin.
	/*
	/* THE WHOLE RULE IS IN THE WHERE CLAUSE, not in a read-then-write. Five
	/* clauses, every one of them load-bearing:
	/*
	/*   id = ? AND user_id = ?      the note is the one named, ON THE RECORD
	/*                               named -- so a note id from another crew
	/*                               member's thread cannot be deleted by
	/*                               pointing this at the wrong subject.
	/*   author_user_id = viewer     only the author. NOT "an admin": a thread
	/*                               where somebody else can remove your note
	/*                               is not a record.
	/*   source = 'goat'             migrated and recruitment notes are
	/*                               append-only by design. Nobody deletes the
	/*                               pre-migration text or a candidate's own
	/*                               words.
	/*   deleted_at IS NULL          not already gone.
	/*   created_at > cutoff         inside the window.
	/*
	/* The client's can_delete flag and its own expiry re-check are only about
	/* whether to DRAW the link. This is the authority.
	/*
	/* THE CLOCK. The cutoff is computed in PHP (time() - window) and BOUND,
	/* rather than written as a SQL interval off NOW(). created_at was written
	/* by PHP's date() in office-notes-add.php, so comparing it to a PHP-derived
	/* cutoff keeps both sides of the comparison on one clock. NOW() would
	/* introduce the database session's timezone as a second one, and if the two
	/* differ the window silently becomes hours long or permanently shut --
	/* which is the kind of bug nobody notices until an operator cannot take
	/* back a typo.
	/*
	/* PHP 5.6. JSON on every path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/office-notes-lib.php');

	header('Content-Type: application/json');

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
	{
		goat_json_error(405, 'POST only');
		exit;
	}

	$cohort = goat_user_cohort();

	if ($cohort === null)
	{
		goat_json_error(401, 'Not authenticated');
		exit;
	}

	if (!goat_office_notes_can_write())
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

	$body = json_decode(file_get_contents('php://input'), true);

	if (!is_array($body))
	{
		goat_json_error(400, 'Body must be a JSON object');
		exit;
	}

	$subjectID = isset($body['subject']) ? (int) $body['subject'] : 0;
	$noteID    = isset($body['id'])      ? (int) $body['id']      : 0;

	if ($subjectID <= 0)
	{
		goat_json_error(400, 'subject required');
		exit;
	}

	if ($noteID <= 0)
	{
		goat_json_error(400, 'id required');
		exit;
	}

	/*
	/* Office notes exist on CREW records only (usergroupID = 3). A 400 here and
	/* not the 409 below: "that is not a crew record" is a different answer from
	/* "that note can no longer be deleted", and conflating them would have an
	/* operator hunting for an expiry that was never the problem.
	*/

	if (!goat_office_notes_is_crew($subjectID))
	{
		goat_json_error(400, 'Not a crew record');
		exit;
	}

	/* The notes may live in GOAT 27's database now: see office-notes-web.php. */

	if (goat_notes_on_web())
	{
		goat_notes_pass_on('delete', $viewerID, array('subject' => $subjectID, 'id' => $noteID));
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Office notes are unavailable');
		exit;
	}

	$now    = date('Y-m-d H:i:s');
	$cutoff = date('Y-m-d H:i:s', time() - goat_office_notes_delete_window());

	try
	{
		$st = $pdo->prepare(
			'UPDATE crew_record_notes
			    SET deleted_at = ?, deleted_by = ?
			  WHERE id = ?
			    AND user_id = ?
			    AND author_user_id = ?
			    AND source = \'goat\'
			    AND deleted_at IS NULL
			    AND created_at > ?');
		$st->execute(array($now, $viewerID, $noteID, $subjectID, $viewerID, $cutoff));

		/*
		/* RE-SELECT, and gate success on THAT rather than on rowCount().
		/*
		/* rowCount() is not the question. With EMULATE_PREPARES off this
		/* driver reports rows CHANGED, so an UPDATE that matched a row and
		/* wrote values identical to the ones already there reports 0 -- which
		/* is exactly what a double-clicked Delete does. Returning 409 for that
		/* would tell an operator the note is still there when it is not.
		/*
		/* So: the row's own state decides. Deleted, by this viewer, is a
		/* success however many times the request arrives. Anything else --
		/* outside the window, somebody else's note, already deleted by
		/* somebody else, no such note, wrong subject, not a 'goat' note -- is
		/* the single 409 below, deliberately not distinguished, because a
		/* caller has no business learning which of those a note id is.
		*/

		$st = $pdo->prepare(
			'SELECT deleted_at, deleted_by
			   FROM crew_record_notes
			  WHERE id = ? AND user_id = ?');
		$st->execute(array($noteID, $subjectID));
		$row = $st->fetch();

		$done = (is_array($row)
		         && $row['deleted_at'] !== null
		         && $row['deleted_by'] !== null
		         && (int) $row['deleted_by'] === $viewerID);
	}
	catch (PDOException $e)
	{
		error_log('office-notes-delete: delete failed for note ' . $noteID
		          . ' subject ' . $subjectID . ': ' . $e->getMessage());
		goat_json_error(500, 'Could not delete the note');
		exit;
	}

	if (!$done)
	{
		goat_json_error(409, 'This note can no longer be deleted');
		exit;
	}

	echo json_encode(array(
		'ok'      => true,
		'id'      => $noteID,
		'deleted' => true
	));
