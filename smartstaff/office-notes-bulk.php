<?php

	/*
	/* OFFICE NOTES FOR MANY CREW AT ONCE -- what fetch_crew_bulk() calls once
	/* per roster fetch, feeding the Crew Finder hover cards and the Ask the
	/* GOAT notes filter.
	/*
	/*   POST { "user_ids": [ ... ] }
	/*   ->   { ok, notes: { "123": { latest: { body, author_name, created_at },
	/*                                count, text } } }
	/*
	/* Ids with NO live notes are ABSENT from the map, exactly as
	/* dietary-flags.php leaves out ids with no row. The caller treats absent
	/* as "no office notes".
	/*
	/* `latest` is the newest live note -- what the crew record header and the
	/* hover card print. `text` is EVERY live body, newest first, joined with
	/* newlines and cut at 8,000 characters: it exists so the Finder's Ask the
	/* GOAT filter can match a word from any note in the thread, not just the
	/* most recent one. It is never displayed.
	/*
	/* Admin + operations SESSIONS only (addendum A2). Leadership gets 403, and
	/* THE GOAT does not even call this for a leadership session (A3) -- the
	/* 403 is the backstop, not the mechanism. The service key gets 403 too;
	/* see office-notes-lib.php for why the gate is the session cohort and
	/* never goat_can_read_all().
	/*
	/* PHP 5.6. JSON on every path.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include(dirname(__FILE__) . '/office-notes-lib.php');

	header('Content-Type: application/json');

	/*
	/* MAX_IDS is the roster-sized cap: fetch_crew_bulk() sends one id per crew
	/* member it is about to return, and the active roster is well under this.
	/* CHUNK is the size of each IN (...) -- 3,000 placeholders in one prepared
	/* statement is a needless stress on the driver, and chunking is the house
	/* pattern (accounting-ready-lib.php, GOAT_READY_ID_CHUNK).
	*/

	$MAX_IDS   = 3000;
	$CHUNK     = 500;
	$MAX_TEXT  = 8000;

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

	if (!goat_office_notes_can_read())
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
	/* NON-CREW IDS ARE DROPPED SILENTLY, not refused.
	/*
	/* Office notes exist on crew records only (usergroupID = 3), and the
	/* single-subject endpoints answer 400 "Not a crew record". Here that would
	/* be the wrong shape: this is called once per roster fetch, and failing the
	/* whole call over one stale or non-crew id would cost THE GOAT the notes
	/* for the entire roster. A dropped id is simply absent from the map, which
	/* is already how the caller sees an id with no notes.
	/*
	/* The cap above is checked BEFORE this filter, so a caller cannot send
	/* 10,000 ids and have the filter quietly shrink them under the limit.
	*/

	$ids = array_fill_keys(goat_office_notes_crew_ids(array_keys($ids)), true);

	$notes = array();

	if (count($ids) > 0)
	{
		/* The notes may live in GOAT 27's database now: see office-notes-web.php. */

		if (goat_notes_on_web())
		{
			goat_notes_pass_on('bulk', $_SESSION[SITE_KEY]['userID'], array('user_ids' => array_keys($ids)));
			exit;
		}

		$pdo = goat_pdo();

		if ($pdo === null)
		{
			goat_json_error(503, 'Office notes are unavailable');
			exit;
		}

		/*
		/* Gathered per user as { latest, count, bodies[] } while the rows
		/* stream past, then turned into the response shape below. The bodies
		/* list is kept separate because `text` is joined and cut ONCE per
		/* user at the end, rather than re-concatenated per row.
		*/

		$acc = array();

		try
		{
			foreach (array_chunk(array_keys($ids), $CHUNK) as $chunk)
			{
				$in = implode(',', array_fill(0, count($chunk), '?'));

				/*
				/* Ordered so the first row seen for a user is the newest --
				/* which makes `latest` the first one and keeps `bodies` in
				/* newest-first order with no sort afterwards. id DESC breaks
				/* the one-second DATETIME tie, as in office-notes-get.php.
				*/

				$st = $pdo->prepare(
					'SELECT user_id, body, author_name, created_at
					   FROM crew_record_notes
					  WHERE user_id IN (' . $in . ')
					    AND deleted_at IS NULL
					  ORDER BY user_id ASC, created_at DESC, id DESC');
				$st->execute($chunk);

				while ($row = $st->fetch())
				{
					$key = (string) (int) $row['user_id'];

					if (!isset($acc[$key]))
					{
						$acc[$key] = array(
							'latest' => array(
								'body'        => (string) $row['body'],
								'author_name' => (string) $row['author_name'],
								'created_at'  => (string) $row['created_at']
							),
							'count'  => 0,
							'bodies' => array()
						);
					}

					$acc[$key]['count']++;
					$acc[$key]['bodies'][] = (string) $row['body'];
				}
			}
		}
		catch (PDOException $e)
		{
			error_log('office-notes-bulk: read failed: ' . $e->getMessage());
			goat_json_error(500, 'Could not load office notes');
			exit;
		}

		foreach ($acc as $key => $a)
		{
			$notes[$key] = array(
				'latest' => $a['latest'],
				'count'  => (int) $a['count'],
				'text'   => goat_office_notes_cut(implode("\n", $a['bodies']), $MAX_TEXT)
			);
		}
	}

	/* An empty PHP array encodes as [] -- send {} so the shape never changes. */

	echo json_encode(array(
		'ok'    => true,
		'notes' => (count($notes) > 0) ? $notes : new stdClass()
	));
