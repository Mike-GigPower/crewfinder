<?php

	/*
	/* WRITE ONE CREW MEMBER'S TRANSPORT ANSWER.
	/*
	/*   POST { "subject": 123, "mode": "car", "note": null }
	/*   POST { "subject": 123, "mode": "other", "note": "Car to Sunshine, train in" }
	/*   POST { "subject": 123, "mode": "pt", "source": "apply" }   ops path only
	/*   POST { "subject": 123, "confirm": true }                   self path only
	/*
	/* BRIEF-crew-transport.md §2.3.
	/*
	/* TWO PATHS, CHOSEN BY HOW THE CALLER AUTHENTICATED -- never by anything
	/* in the body. Same shape and the same reasoning as dietary-set.php:
	/*
	/*   OPS   a SmartStaff SESSION whose cohort is admin or operations (THE
	/*         GOAT's crew record, and convert). Any crew subject.
	/*         updated_by is the session user. updated_source is 'goat', or
	/*         'apply' when convert says so in the body.
	/*         confirmed_at IS KEPT AS IT WAS -- an office edit is not the crew
	/*         member confirming, and an office edit must not silently cancel a
	/*         confirmation the crew member has already given.
	/*
	/*   SELF  NO session, the Crew API service key + asserted userID (Crew
	/*         Hub, via goat_acting_user_id()). The subject MUST be that id.
	/*         Stamps confirmed_at = now and updated_source = 'crewhub'.
	/*         A bare { confirm: true } stamps confirmed_at = now,
	/*         updated_source = 'crewhub', updated_at = now and updated_by =
	/*         the crew member, and leaves MODE AND NOTE UNCHANGED -- the
	/*         "Yes, that's right" button on a 'migrated' / 'goat' / 'apply'
	/*         answer the crew member agrees with.
	/*
	/*   LEADERSHIP IS REFUSED HERE. It reads transport (§0.3,
	/*   goat_transport_can_read_others()) and it does not write it, so a
	/*   leadership session gets 403 from this endpoint. THE GOAT also draws no
	/*   Edit link for them (§9 test 9), but that is the courtesy; this is the
	/*   authority.
	/*
	/*   The cohort is read with goat_user_cohort() -- the SESSION -- and never
	/*   derived from an asserted id. See transport-lib.php.
	/*
	/* NOT 'migrated'. That source belongs to §6's one-time SQL pre-fill from
	/* the old Own Car / PT Only crew groups and to §6b's application backfill,
	/* and to nothing else. Accepting it here would let a caller mint a row
	/* that Crew Hub labels "From our records" and that nobody ever confirmed.
	/* Same refusal, for the same reason, as office-notes-add.php's 'migrated'.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays. JSON on EVERY path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/transport-lib.php');

	header('Content-Type: application/json');

	$MAX_NOTE = goat_transport_max_note();

	if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
	{
		goat_json_error(405, 'POST only');
		exit;
	}

	/* ---- who is writing, and on which path ---- */

	$sessionCohort = goat_user_cohort();   /* null when there is no session */

	if ($sessionCohort !== null)
	{
		/*
		/* A SESSION exists, so this is the OPS path whatever the cohort is --
		/* and a cohort that may not write others is refused outright rather
		/* than falling through to the self path. Falling through would let a
		/* logged-in crew member or leader present the service key and write as
		/* "self", which is not a path either of them has.
		*/

		if (!goat_transport_can_write_others())
		{
			goat_json_error(403, 'Not permitted');
			exit;
		}

		$path    = 'ops';
		$actorID = (int) $_SESSION[SITE_KEY]['userID'];
	}
	else
	{
		/* Service key + asserted userID, or goat_acting_user_id() emits its
		/* own 401 and exits. */
		$path    = 'self';
		$actorID = (int) goat_acting_user_id();
	}

	if ($actorID <= 0)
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
	/* SELF may only ever write its own record. The subject comes from the
	/* body and the actor from the asserted userID on the query string; they
	/* have to agree, or Crew Hub could set anybody's answer.
	*/

	if ($path === 'self' && $subjectID !== $actorID)
	{
		goat_json_error(403, 'Not permitted');
		exit;
	}

	/*
	/* Transport answers exist on CREW records only (usergroupID = 3). This
	/* refuses an operator's or an admin's own users.id -- see
	/* goat_transport_is_crew() for why, and for the consequence that ops
	/* cannot record their own answer.
	*/

	if (!goat_transport_is_crew($subjectID))
	{
		goat_json_error(400, 'Not a crew record');
		exit;
	}

	$confirmOnly = (isset($body['confirm']) && $body['confirm'] === true);

	if ($confirmOnly && $path !== 'self')
	{
		goat_json_error(400, 'Only the crew member can confirm their own transport answer');
		exit;
	}

	/* ---- which source this write is from ---- */

	/*
	/* Resolved BEFORE the content checks, because whether a note is required
	/* for mode 'other' depends on it: the apply form has no note box (§2.3),
	/* so convert must be able to write 'other' with the applicant's words --
	/* or, when they wrote nothing usable, with none at all.
	*/

	$source = ($path === 'self') ? 'crewhub' : 'goat';

	if ($path === 'ops' && isset($body['source']))
	{
		$asked = trim((string) $body['source']);

		if ($asked === 'apply')
		{
			$source = 'apply';
		}
		else if ($asked !== '' && $asked !== 'goat')
		{
			/*
			/* Named, and not one of the two this path may write. 'migrated'
			/* and 'crewhub' both land here, deliberately: the first belongs to
			/* §6 / §6b, the second is the self path's to stamp and nothing
			/* else may claim a crew member confirmed anything.
			*/

			goat_json_error(400, 'source must be goat or apply');
			exit;
		}
	}

	/* ---- validate the content (not for a bare confirm) ---- */

	$modeOut = null;
	$noteOut = null;

	if (!$confirmOnly)
	{
		$modes = goat_transport_modes();
		$mode  = isset($body['mode']) ? trim((string) $body['mode']) : '';

		if ($mode === '' || !isset($modes[$mode]))
		{
			goat_json_error(400, 'mode must be one of car, pt, lift, other');
			exit;
		}

		$note = isset($body['note']) ? trim((string) $body['note']) : '';

		/*
		/* Checked HERE rather than left to the column: outside strict mode
		/* MariaDB would silently truncate a longer note instead of refusing
		/* it. Same reason as dietary-set.php's length check.
		/*
		/* NOT cut to fit, on this path. A note the crew member or an operator
		/* typed is theirs, and silently losing its tail is worse than telling
		/* them it is too long. §6b's backfill DOES cut, because there is
		/* nobody at a keyboard to tell.
		*/

		if (goat_transport_len($note) > $MAX_NOTE)
		{
			goat_json_error(400, 'The note is longer than ' . $MAX_NOTE . ' characters');
			exit;
		}

		/*
		/* A note is REQUIRED for 'other' from the office and from Crew Hub --
		/* "Other" with no words tells an operator nothing at all. It is NOT
		/* required from 'apply': the application form has no note box, and
		/* convert supplies the applicant's raw text where it had any (§5.5).
		*/

		if ($note === '' && $source !== 'apply')
		{
			foreach (goat_transport_note_required() as $needs)
			{
				if ($mode === $needs)
				{
					goat_json_error(400, 'Please say how you get to gigs.');
					exit;
				}
			}
		}

		$modeOut = $mode;
		$noteOut = ($note === '') ? null : $note;
	}

	$pdo = goat_pdo();

	if ($pdo === null)
	{
		goat_json_error(503, 'Transport storage is unavailable');
		exit;
	}

	$now = date('Y-m-d H:i:s');
	$row = null;

	try
	{
		$pdo->beginTransaction();

		/*
		/* FOR UPDATE: the confirmed_at an ops edit KEEPS must be the one this
		/* write is actually replacing, not one a concurrent Crew Hub confirm
		/* has just set. Same reason as dietary-set.php's locking read.
		*/

		$st = $pdo->prepare(
			'SELECT ' . goat_transport_columns() . '
			   FROM crew_transport
			  WHERE user_id = ?
			    FOR UPDATE');
		$st->execute(array($subjectID));
		$existing = $st->fetch();

		if (!is_array($existing))
		{
			$existing = null;
		}

		if ($confirmOnly)
		{
			/*
			/* Nothing to agree with. NO ROW IS not_answered, and there is no
			/* 'not_answered' mode in the table, so an absent row is the whole
			/* of this test -- Crew Hub only draws the button when it has an
			/* answer to show, so reaching here means the row went away between
			/* the page load and the press.
			*/

			if ($existing === null)
			{
				$pdo->rollBack();
				goat_json_error(409, 'There is nothing to confirm yet');
				exit;
			}

			/*
			/* FOUR COLUMNS, and MODE AND NOTE ARE NOT AMONG THEM.
			/*
			/* §2.3's wording is "changes nothing else", which taken literally
			/* means confirmed_at and updated_source alone -- but that leaves the
			/* record footer reading "Crew Hub · <the date the OFFICE last edited
			/* it>" (§5.2 prints {source} · {date}): a true source against a stale
			/* date, which is the one combination an operator cannot interpret.
			/* MIKE'S DECISION OF 1 DEC is that a confirm also moves the clock, so
			/* updated_at = now and updated_by = the crew member go in too. The
			/* footer then reads "Crew Hub · <the day they confirmed>", which is
			/* what happened.
			/*
			/* updated_by is $actorID, which on this path IS the subject -- the
			/* self-path check above has already refused anything else, so this
			/* cannot attribute a confirm to somebody other than the crew member
			/* whose record it is.
			/*
			/* MODE AND NOTE STAY AS THEY WERE. That is the whole point of the
			/* button: the crew member is agreeing with the answer already on
			/* file, not restating it, and Crew Hub sends no mode with a confirm.
			/* They are absent from this UPDATE rather than written back from the
			/* row we just read, so there is no path on which a concurrent write
			/* could be reverted by a confirm.
			*/

			$st = $pdo->prepare(
				'UPDATE crew_transport
				    SET confirmed_at   = ?,
				        updated_at     = ?,
				        updated_by     = ?,
				        updated_source = ?
				  WHERE user_id = ?');
			$st->execute(array($now, $now, $actorID, 'crewhub', $subjectID));
		}
		else
		{
			/*
			/* THE CONFIRMATION RULE, in one place:
			/*   self  -> now. The crew member is saying it themselves.
			/*   ops   -> whatever was there. NULL stays NULL (the office
			/*            entered it and nobody has agreed yet); a real
			/*            timestamp survives, so an operator correcting a typo
			/*            does not un-confirm an answer the crew member gave.
			*/

			if ($path === 'self')
			{
				$confirmed = $now;
			}
			else
			{
				$confirmed = ($existing !== null) ? $existing['confirmed_at'] : null;
			}

			$st = $pdo->prepare(
				'INSERT INTO crew_transport
				   (user_id, mode, note, confirmed_at,
				    updated_at, updated_by, updated_source)
				 VALUES (?, ?, ?, ?, ?, ?, ?)
				 ON DUPLICATE KEY UPDATE
				   mode           = VALUES(mode),
				   note           = VALUES(note),
				   confirmed_at   = VALUES(confirmed_at),
				   updated_at     = VALUES(updated_at),
				   updated_by     = VALUES(updated_by),
				   updated_source = VALUES(updated_source)');
			$st->execute(array(
				$subjectID,
				$modeOut,
				$noteOut,
				$confirmed,
				$now,
				$actorID,
				$source
			));
		}

		/*
		/* Read the stored row back rather than echoing what we sent. It is
		/* what proves the write landed, and it means the payload is built from
		/* real column values on every path -- including the confirm, where the
		/* mode we return is one this request never touched.
		*/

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

		$pdo->commit();
	}
	catch (PDOException $e)
	{
		if ($pdo->inTransaction())
		{
			$pdo->rollBack();
		}

		/* Never return the driver message: it can echo the submitted note. */

		error_log('transport-set: write failed for subject ' . $subjectID . ': ' . $e->getMessage());
		goat_json_error(500, 'Could not save the transport answer');
		exit;
	}

	/*
	/* A write that read back nothing is a FAILURE, not a not_answered
	/* payload. goat_transport_payload() would happily render null as
	/* 'not_answered' and the caller would show "You haven't told us yet"
	/* immediately after a successful save -- so gate on it here, the same way
	/* office-notes-add.php refuses to report ok with no note.
	*/

	if ($row === null)
	{
		error_log('transport-set: wrote but could not read back, subject ' . $subjectID);
		goat_json_error(500, 'Could not save the transport answer');
		exit;
	}

	echo json_encode(goat_transport_payload($subjectID, $row));
