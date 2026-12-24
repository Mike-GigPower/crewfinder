<?php

	/*
	/* OFFICE NOTES — the access rule, the delete window and the one response
	/* shape per note, in ONE place. See BRIEF-office-notes.md §2.1 as amended
	/* by BRIEF-office-notes-addendum-1.md A2.
	/*
	/* "Office notes" are the Gig Power office's internal notes on a crew
	/* RECORD. They are NOT Crew Hub's crew-facing `crew_notes`, and they are
	/* NOT THE GOAT's Crew Notes tab on the Booking/Call dialogs. CREW NEVER
	/* SEE THESE.
	/*
	/* include() this AFTER global.php and cohort.php (goat_user_cohort() needs
	/* $user, $_SESSION and the mysql connection global.php establishes).
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/office-notes-web.php');

	/*
	/* HOW LONG AN AUTHOR HAS TO TAKE A NOTE BACK, in seconds (D5).
	/*
	/* ONE CONSTANT, read by office-notes-lib's can_delete flag, by
	/* office-notes-delete.php's WHERE clause and (via the flag) by THE GOAT's
	/* client-side re-check. The server is the authority; the flag and the
	/* client only decide whether to offer the link.
	*/

	if (!function_exists('goat_office_notes_delete_window'))
	{
		function goat_office_notes_delete_window()
		{
			return 600;
		}
	}

	/* The longest a single note may be, in characters (not bytes). */

	if (!function_exists('goat_office_notes_max_body'))
	{
		function goat_office_notes_max_body()
		{
			return 4000;
		}
	}

	/*
	/* MAY THE CALLER TOUCH OFFICE NOTES AT ALL?
	/*
	/* Admin + operations SESSIONS only. The SAME SET FOR READING AND WRITING
	/* (addendum A2): Mike's decision of 1 Dec is that leadership does not see
	/* office notes, which is a deliberate change from today -- leadership can
	/* currently read users.notes on Crew Finder hover cards via
	/* list-crew-bulk.php, and after this release they cannot. The brief's
	/* original "leadership, read-only" row is superseded.
	/*
	/* Because read and write are the same set there is one rule here and two
	/* named wrappers below, so the call sites still say which they mean.
	/*
	/* goat_user_cohort() and NOT goat_can_read_all(), and NOT
	/* goat_cohort_for_user(goat_acting_user_id()):
	/*
	/*   goat_can_read_all() also returns true for the Crew Hub SERVICE KEY
	/*   (cohort.php ~93, path 2). That is exactly the path that must never see
	/*   these notes, so gating on it would hand the crew-facing backend the
	/*   office's private notes about the crew member reading the page.
	/*
	/*   An asserted acting id is no better: on the service-key path the id is
	/*   supplied BY THE CALLER, so deriving a cohort from it would let that
	/*   path claim operations reach just by asserting an operator's id.
	/*
	/* goat_user_cohort() returns null when there is no SmartStaff session, so
	/* the service-key path can never satisfy this. Same reasoning, same shape,
	/* as goat_dietary_can_view_others() in dietary-lib.php.
	*/

	if (!function_exists('goat_office_notes_allowed'))
	{
		function goat_office_notes_allowed()
		{
			$c = goat_user_cohort();

			return ($c === 'admin' || $c === 'operations');
		}
	}

	if (!function_exists('goat_office_notes_can_read'))
	{
		function goat_office_notes_can_read()
		{
			return goat_office_notes_allowed();
		}
	}

	if (!function_exists('goat_office_notes_can_write'))
	{
		function goat_office_notes_can_write()
		{
			return goat_office_notes_allowed();
		}
	}

	/*
	/* IS THIS users.id A CREW RECORD?
	/*
	/* usergroupID = 3 is crew, the same test list-crew-bulk.php's roster query
	/* uses. Office notes are notes on a CREW RECORD; a note against an admin's
	/* or an operator's users.id has nowhere to be read -- THE GOAT's crew
	/* record is the only surface that shows them -- so it would be a write
	/* nobody could ever see or delete.
	/*
	/* The LEGACY mysql_* connection, like goat_cohort_for_user() in cohort.php
	/* and the author-name lookup in office-notes-add.php: `users` is MyISAM and
	/* every other reader of it in this codebase goes through that handle.
	/*
	/* Memoised per request, because office-notes-bulk.php asks this once per
	/* id across a whole roster.
	/*
	/* A query that FAILS returns false, which refuses the write. The only way
	/* this query fails is that `users` or `usergroupID` is unreachable, in
	/* which case nothing else in the request would work either -- refusing is
	/* the safe direction.
	*/

	if (!function_exists('goat_office_notes_is_crew'))
	{
		function goat_office_notes_is_crew($userID)
		{
			static $seen = array();

			$userID = (int) $userID;

			if ($userID <= 0)
			{
				return false;
			}

			if (isset($seen[$userID]))
			{
				return $seen[$userID];
			}

			$res = mysqli_query(db::getInstance()->connection, 'SELECT usergroupID FROM users WHERE id = ' . $userID . ' LIMIT 1');

			$ok = false;

			if ($res !== false && mysqli_num_rows($res) > 0)
			{
				$row = mysqli_fetch_object($res);
				$ok  = ((int) $row->usergroupID === 3);
			}

			$seen[$userID] = $ok;

			return $ok;
		}
	}

	/*
	/* THE SAME QUESTION FOR MANY IDS AT ONCE -> the subset that are crew.
	/*
	/* office-notes-bulk.php is called once per roster fetch with one id per
	/* crew member, so goat_office_notes_is_crew() in a loop would be up to
	/* 3,000 queries on a hot path. This is one query per chunk instead.
	/*
	/* $ids is an array of ints; the return is a plain list of the crew ones, in
	/* no guaranteed order. Ids that are not crew are simply absent -- the
	/* caller drops them silently, because a roster fetch has no business
	/* failing over an id that was never going to have office notes.
	/*
	/* Every id is cast before it reaches SQL, so the imploded list cannot carry
	/* anything but digits. A failed query contributes nothing from that chunk,
	/* which keeps this on the same safe side as the single-id test.
	*/

	if (!function_exists('goat_office_notes_crew_ids'))
	{
		function goat_office_notes_crew_ids($ids)
		{
			$out = array();
			$in  = array();

			foreach ($ids as $raw)
			{
				$id = (int) $raw;

				if ($id > 0)
				{
					$in[$id] = true;
				}
			}

			if (count($in) === 0)
			{
				return $out;
			}

			foreach (array_chunk(array_keys($in), 500) as $chunk)
			{
				$res = mysqli_query(db::getInstance()->connection, 'SELECT id FROM users
				                     WHERE id IN (' . implode(',', $chunk) . ')
				                       AND usergroupID = 3');

				if ($res === false)
				{
					error_log('office-notes-lib: crew-id filter query failed');
					continue;
				}

				while ($row = mysqli_fetch_object($res))
				{
					$out[] = (int) $row->id;
				}
			}

			return $out;
		}
	}

	/*
	/* mbstring is not guaranteed on this box -- the goat_dietary_len()
	/* fallback: bytes when mb_strlen() is missing, which is stricter for
	/* multibyte input and never looser.
	*/

	if (!function_exists('goat_office_notes_len'))
	{
		function goat_office_notes_len($s)
		{
			return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
		}
	}

	/*
	/* Same fallback for cutting a string. mb_substr() where available so a
	/* truncation never lands in the middle of a multibyte character and
	/* produces a replacement glyph; plain substr() otherwise, which is what
	/* the box gives us if mbstring is missing.
	*/

	if (!function_exists('goat_office_notes_cut'))
	{
		function goat_office_notes_cut($s, $max)
		{
			$s   = (string) $s;
			$max = (int) $max;

			if (goat_office_notes_len($s) <= $max)
			{
				return $s;
			}

			return function_exists('mb_substr')
			     ? mb_substr($s, 0, $max, 'UTF-8')
			     : substr($s, 0, $max);
		}
	}

	/*
	/* THE ONE RESPONSE SHAPE PER NOTE.
	/*
	/*   { id, body, author_name, created_at, source, mine, can_delete }
	/*
	/* $r is a crew_record_notes row; $viewerID is the SESSION user's id.
	/*
	/* author_user_id is NOT returned. The byline is author_name (frozen at
	/* write time), and an internal users.id on the wire would only invite a
	/* client to resolve it.
	/*
	/* `mine` is false for every migrated and recruitment row -- author_user_id
	/* is NULL on those, and NULL is nobody, so the (int) cast below cannot
	/* accidentally match a viewer.
	/*
	/* `can_delete` is ADVISORY. It decides whether THE GOAT draws the link;
	/* office-notes-delete.php re-tests every clause itself in SQL. Both read
	/* the window from goat_office_notes_delete_window().
	/*
	/* The clock: created_at was written by PHP's date(), so the age is
	/* measured against PHP's time() rather than the database's NOW(). One
	/* clock on both sides of the comparison, whatever either is set to.
	*/

	if (!function_exists('goat_office_notes_row'))
	{
		function goat_office_notes_row($r, $viewerID)
		{
			$viewerID = (int) $viewerID;
			$source   = (string) $r['source'];
			$authorID = ($r['author_user_id'] === null) ? 0 : (int) $r['author_user_id'];

			$mine = ($authorID > 0 && $authorID === $viewerID);

			$canDelete = false;

			if ($mine && $source === 'goat' && $r['deleted_at'] === null)
			{
				$made = strtotime((string) $r['created_at']);

				if ($made !== false && $made > 0)
				{
					$canDelete = ((time() - $made) < goat_office_notes_delete_window());
				}
			}

			return array(
				'id'          => (int) $r['id'],
				'body'        => (string) $r['body'],
				'author_name' => (string) $r['author_name'],
				'created_at'  => (string) $r['created_at'],
				'source'      => $source,
				'mine'        => $mine,
				'can_delete'  => $canDelete
			);
		}
	}

	/*
	/* The SELECT list every endpoint reads a note through, so the row shape
	/* goat_office_notes_row() is handed is the same from all four of them.
	/* deleted_at is in the list because can_delete tests it.
	*/

	if (!function_exists('goat_office_notes_columns'))
	{
		function goat_office_notes_columns()
		{
			return 'id, user_id, body, author_user_id, author_name, created_at,
			        source, origin_key, deleted_at, deleted_by';
		}
	}
