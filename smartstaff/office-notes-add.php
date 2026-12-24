<?php

	/*
	/* ADD ONE OFFICE NOTE.
	/*
	/*   POST { "subject": 123, "body": "..." }
	/*   POST { "subject": 123, "body": "...", "source": "recruitment",
	/*          "created_at": "2026-11-04 09:12:00", "author_name": "Jo Bloggs",
	/*          "origin_key": "rec:<cand>:<note>" }
	/*   ->   { ok, inserted: true|false, note: { ...the one note shape... } }
	/*
	/* Admin + operations SESSIONS only, read and write alike (addendum A2).
	/* Leadership 403, service key 403. See office-notes-lib.php.
	/*
	/* TWO SOURCES, and `source` is the ONLY thing in the body that chooses
	/* between them:
	/*
	/*   goat         the default, and what THE GOAT's composer sends. The
	/*                server stamps created_at = now and author_user_id = the
	/*                SESSION user, and looks the author's name up in `users`.
	/*                ANY author_name / created_at / author_user_id IN THE BODY
	/*                IS IGNORED. A note's byline has to name who actually
	/*                typed it, or the thread is worthless as a record -- this
	/*                is the same reason THE GOAT blocks writing while elevated
	/*                to the admin account.
	/*
	/*   recruitment  convert and Finish setup only. These notes were written
	/*                against a candidate's APPLICATION, by a candidate or a
	/*                recruiter, before this crew record existed -- so the
	/*                original author_name and created_at are accepted from the
	/*                body, and author_user_id is NULL because the writer has
	/*                no users.id here.
	/*
	/*   migrated     NOT ACCEPTED on this endpoint. It belongs to §4's
	/*                one-time SQL backfill of users.notes and nothing else;
	/*                allowing it here would let anything mint a row that the
	/*                UI tags "Earlier notes" and that can never be deleted.
	/*
	/* WITH AN origin_key THIS IS IDEMPOTENT: INSERT IGNORE against
	/* uq_crn_origin (user_id, origin_key), so convert, Finish setup and Retry
	/* failed steps can run any number of times and add nothing the second
	/* time. inserted:false means "already there", which is a SUCCESS, not an
	/* error -- the caller gets the existing note back.
	/*
	/* THE CLOCK. created_at is written with PHP's date('Y-m-d H:i:s'), the
	/* same convention as dietary-set.php ~223, whose updated_at THE GOAT
	/* already prints as-is. office-notes-delete.php measures the 10-minute
	/* window against PHP's time() for the same reason, so both sides of that
	/* comparison come from one clock whatever the box and the database are
	/* set to.
	/*
	/* NO FILTER_SANITIZE_STRING AND NO HTML ENCODING. The body is stored
	/* exactly as typed, through a bound PDO parameter; THE GOAT escapes on
	/* output. Encoding here is what produced the `&#39;` and `&amp;` litter
	/* that §4's backfill has to unpick out of users.notes.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. JSON on EVERY path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/office-notes-lib.php');

	header('Content-Type: application/json');

	$MAX_AUTHOR = 120;   /* crew_record_notes.author_name is VARCHAR(120) */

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

	if ($subjectID <= 0)
	{
		goat_json_error(400, 'subject required');
		exit;
	}

	/*
	/* Office notes exist on CREW records only (usergroupID = 3). A note against
	/* an admin's or an operator's users.id has no surface that would ever show
	/* it, so it could never be read and never be deleted.
	*/

	if (!goat_office_notes_is_crew($subjectID))
	{
		goat_json_error(400, 'Not a crew record');
		exit;
	}

	/* ---- the note text ---- */

	$text = isset($body['body']) ? trim((string) $body['body']) : '';

	if ($text === '')
	{
		goat_json_error(400, 'The note is empty');
		exit;
	}

	/*
	/* Checked HERE rather than left to the column: `body` is TEXT, and outside
	/* strict mode MariaDB would silently truncate a longer one instead of
	/* refusing it. chk_crn_body catches a blank body but says nothing about
	/* length.
	*/

	$MAX_BODY = goat_office_notes_max_body();

	if (goat_office_notes_len($text) > $MAX_BODY)
	{
		goat_json_error(400, 'The note is longer than ' . $MAX_BODY . ' characters');
		exit;
	}

	/* ---- which source, and therefore who and when ---- */

	$source = isset($body['source']) ? trim((string) $body['source']) : 'goat';

	if ($source !== 'goat' && $source !== 'recruitment')
	{
		goat_json_error(400, 'source must be goat or recruitment');
		exit;
	}

	$originKey = null;

	if (isset($body['origin_key']) && $body['origin_key'] !== null && $body['origin_key'] !== '')
	{
		$originKey = trim((string) $body['origin_key']);

		if (strlen($originKey) > 80)
		{
			goat_json_error(400, 'origin_key is longer than 80 characters');
			exit;
		}
	}

	$authorID   = null;
	$authorName = '';
	$createdAt  = date('Y-m-d H:i:s');

	if ($source === 'goat')
	{
		$authorID = $viewerID;

		/*
		/* The author's display name, FROZEN into the row. Read from the LEGACY
		/* mysql_* connection: `users` lives in the same database, but every
		/* other reader of it in this codebase goes through that handle, and a
		/* second reader of `users` on the PDO connection is not worth
		/* introducing for a display string. Same lookup as
		/* emergency-my-log.php ~140.
		/*
		/* Falls back to the session's username, and then to "Gig Power
		/* office", because author_name is NOT NULL and a note with no byline
		/* is worse than a note with a vague one.
		*/

		$ures = mysqli_query(db::getInstance()->connection, 'SELECT firstname, lastname FROM users WHERE id = ' . $viewerID . ' LIMIT 1');

		if ($ures !== false && mysqli_num_rows($ures) > 0)
		{
			$urow = mysqli_fetch_object($ures);
			$authorName = trim($urow->firstname . ' ' . $urow->lastname);
		}

		if ($authorName === '' && isset($_SESSION[SITE_KEY]['username']))
		{
			$authorName = trim((string) $_SESSION[SITE_KEY]['username']);
		}

		if ($authorName === '')
		{
			$authorName = 'Gig Power office';
		}
	}
	else
	{
		/*
		/* recruitment: the application's own author and date, because that is
		/* what the note is a record of. author_user_id stays NULL -- the
		/* writer has no users.id on this record.
		*/

		$authorName = isset($body['author_name']) ? trim((string) $body['author_name']) : '';

		if ($authorName === '')
		{
			$authorName = 'Recruitment';
		}

		if (isset($body['created_at']) && $body['created_at'] !== null && $body['created_at'] !== '')
		{
			$ts = strtotime((string) $body['created_at']);

			if ($ts === false || $ts <= 0)
			{
				goat_json_error(400, 'created_at is not a date');
				exit;
			}

			$createdAt = date('Y-m-d H:i:s', $ts);
		}
	}

	$authorName = goat_office_notes_cut($authorName, $MAX_AUTHOR);

	/* The notes may live in GOAT 27's database now: see office-notes-web.php. */

	if (goat_notes_on_web())
	{
		/* A typed note is dated by the web GOAT. A carried one keeps its own
		/* date, sent as seconds so no time zone can shift it. */

		goat_notes_pass_on('add', $viewerID, array(
			'subject'     => $subjectID,
			'body'        => $text,
			'author_name' => $authorName,
			'source'      => $source,
			'created_ts'  => isset($ts) ? (int) $ts : null,
			'origin_key'  => $originKey
		));
		exit;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Office notes are unavailable');
		exit;
	}

	$inserted = false;
	$row      = null;

	try
	{
		/*
		/* INSERT IGNORE only when there IS an origin_key. Without one the
		/* unique key cannot fire (origin_key is NULL and MariaDB allows any
		/* number of those), so IGNORE would buy nothing and would hide a real
		/* failure -- a plain INSERT lets the PDOException through to the
		/* handler below.
		*/

		if ($originKey !== null)
		{
			$st = $pdo->prepare(
				'INSERT IGNORE INTO crew_record_notes
				   (user_id, body, author_user_id, author_name, created_at,
				    source, origin_key)
				 VALUES (?, ?, ?, ?, ?, ?, ?)');
		}
		else
		{
			$st = $pdo->prepare(
				'INSERT INTO crew_record_notes
				   (user_id, body, author_user_id, author_name, created_at,
				    source, origin_key)
				 VALUES (?, ?, ?, ?, ?, ?, ?)');
		}

		$st->execute(array(
			$subjectID,
			$text,
			$authorID,
			$authorName,
			$createdAt,
			$source,
			$originKey
		));

		$newID    = (int) $pdo->lastInsertId();
		$inserted = ($st->rowCount() > 0 && $newID > 0);

		/*
		/* Read the stored row back rather than echoing what we sent. It is
		/* what proves the write landed, it is the only way to answer the
		/* inserted:false case (the note that was ALREADY there, which is the
		/* one the caller wants), and it means `note` is built by
		/* goat_office_notes_row() from real column values in both cases.
		*/

		if ($inserted)
		{
			$st = $pdo->prepare(
				'SELECT ' . goat_office_notes_columns() . '
				   FROM crew_record_notes
				  WHERE id = ?');
			$st->execute(array($newID));
		}
		else if ($originKey !== null)
		{
			$st = $pdo->prepare(
				'SELECT ' . goat_office_notes_columns() . '
				   FROM crew_record_notes
				  WHERE user_id = ? AND origin_key = ?');
			$st->execute(array($subjectID, $originKey));
		}
		else
		{
			/* A plain INSERT that affected no rows and threw nothing should
			/* not be reachable; treat it as a failure rather than returning
			/* ok with no note. */
			error_log('office-notes-add: plain INSERT affected no rows for subject ' . $subjectID);
			goat_json_error(500, 'Could not save the note');
			exit;
		}

		$found = $st->fetch();

		if (is_array($found))
		{
			$row = $found;
		}
	}
	catch (PDOException $e)
	{
		/* Never return the driver message: it can echo the submitted body. */

		error_log('office-notes-add: write failed for subject ' . $subjectID . ': ' . $e->getMessage());
		goat_json_error(500, 'Could not save the note');
		exit;
	}

	if ($row === null)
	{
		error_log('office-notes-add: wrote but could not read back, subject ' . $subjectID);
		goat_json_error(500, 'Could not save the note');
		exit;
	}

	echo json_encode(array(
		'ok'       => true,
		'inserted' => $inserted,
		'note'     => goat_office_notes_row($row, $viewerID)
	));
