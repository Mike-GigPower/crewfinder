<?php

	/*
	/* HOW CREW GET TO GIGS — the vocabulary, the two "may see / may write
	/* others" rules, the crew-record test and the one response shape, in ONE
	/* place. See BRIEF-crew-transport.md §0.2, §0.3 and §2.1, as amended by
	/* BRIEF-crew-transport-addendum-1.md.
	/*
	/* ONE ANSWER PER CREW MEMBER: Own car, Public transport, Lift from
	/* someone, or Other, plus an optional note. NO ROW MEANS NOT ANSWERED --
	/* there is no 'not_answered' mode, and every endpoint here treats a
	/* missing row exactly as that state.
	/*
	/* This REPLACES the SmartStaff crew groups Own Car (id 1) and PT Only
	/* (id 20), which §6 backfills from and §8 retires.
	/*
	/* include() this AFTER global.php and cohort.php (goat_user_cohort() needs
	/* $user, $_SESSION and the mysql connection global.php establishes).
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	include_once(dirname(__FILE__) . '/goat-db.php');

	/*
	/* THE VOCABULARY, codes -> labels, IN DISPLAY ORDER. THIS IS THE
	/* AUTHORITATIVE COPY (BRIEF §0.2).
	/*
	/* There are FIVE copies of this list in all (addendum B1 -- the brief's
	/* §0.2 listed four and missed the Python one):
	/*
	/*   1. HERE                                     (authoritative)
	/*   2. app.py            TRANSPORT_LABELS       (a dict, beside the
	/*                                                ss_transport_* wrappers)
	/*   3. templates/index.html  TRANSPORT_LABELS
	/*   4. Crew Hub          lib/transport.ts
	/*   5. the Apply form    TRANSPORT_OPTIONS      (the form's own wording,
	/*                                                which is NOT identical --
	/*                                                see below)
	/*
	/* ADDING A CODE IS A CHANGE TO ALL FIVE AT ONCE, plus the ENUM in
	/* MIGRATION-crew-transport.sql, which would refuse the new value until it
	/* is altered. Six places. Say so at each.
	/*
	/* The Apply form's wording deliberately differs: 'car' reads "Car" there
	/* and "Own car" here, and 'lift' reads "Lift from someone (friend,
	/* partner, parent)" there and "Lift from someone" here. The apply form is
	/* filled in by somebody who is not yet crew and needs the longer prompt.
	/* The MAPPING from those strings to these codes lives in app.py's
	/* _push_candidate_transport() (§5.5), not here -- this file never sees
	/* application text.
	*/

	if (!function_exists('goat_transport_modes'))
	{
		function goat_transport_modes()
		{
			return array(
				'car'   => 'Own car',
				'pt'    => 'Public transport',
				'lift'  => 'Lift from someone',
				'other' => 'Other'
			);
		}
	}

	/*
	/* The label for one code, or null for anything unknown. Used by the
	/* payload; kept here so no endpoint indexes goat_transport_modes()
	/* directly and risks a PHP notice on a code the enum has but the array
	/* has not (which is exactly the drift the five-copies note warns about).
	*/

	if (!function_exists('goat_transport_label'))
	{
		function goat_transport_label($mode)
		{
			$modes = goat_transport_modes();
			$mode  = (string) $mode;

			return isset($modes[$mode]) ? $modes[$mode] : null;
		}
	}

	/*
	/* The longest a note may be, in characters (not bytes). Matches
	/* crew_transport.note VARCHAR(255).
	*/

	if (!function_exists('goat_transport_max_note'))
	{
		function goat_transport_max_note()
		{
			return 255;
		}
	}

	/*
	/* Codes whose answer REQUIRES a note -- "Other" without saying what tells
	/* an operator nothing. Enforced on the 'goat' and 'crewhub' sources only;
	/* the apply form has no note box, and convert puts the applicant's raw
	/* words in the note instead (§2.3, §5.5).
	*/

	if (!function_exists('goat_transport_note_required'))
	{
		function goat_transport_note_required()
		{
			return array('other');
		}
	}

	/*
	/* MAY THE CALLER SEE SOMEBODY ELSE'S TRANSPORT ANSWER?
	/*
	/* Admin + operations + LEADERSHIP (§0.3, confirmed as addendum decision 1).
	/* Leadership is in because Crew Finder runs for them and the car icon and
	/* the two transport ticks are part of it -- this is the one place where
	/* transport is DELIBERATELY WIDER THAN OFFICE NOTES, whose addendum A2 cut
	/* leadership out. Transport is not private the way an office note about
	/* somebody is; it is a rostering attribute, and it already shows on the
	/* crew list.
	/*
	/* goat_user_cohort() and NOT goat_can_read_all(), and NOT
	/* goat_cohort_for_user(goat_acting_user_id()):
	/*
	/*   goat_can_read_all() also returns true for the Crew Hub SERVICE KEY
	/*   (cohort.php, path 2). That key must only ever reach the caller's OWN
	/*   record here -- Crew Hub is self-scope only (§3: "nothing takes another
	/*   person's id") -- so gating on it would hand the crew-facing backend
	/*   every crew member's answer.
	/*
	/*   An asserted acting id is no better: on the service-key path the id is
	/*   supplied BY THE CALLER, so deriving a cohort from it would let that
	/*   path claim leadership reach just by asserting a leader's id.
	/*
	/* goat_user_cohort() returns null when there is no SmartStaff session, so
	/* the service-key path can only ever be "self". Same rule and the same
	/* reasoning as goat_dietary_can_view_others() in dietary-lib.php and
	/* goat_office_notes_allowed() in office-notes-lib.php.
	*/

	if (!function_exists('goat_transport_can_read_others'))
	{
		function goat_transport_can_read_others()
		{
			$c = goat_user_cohort();

			return ($c === 'admin' || $c === 'operations' || $c === 'leadership');
		}
	}

	/*
	/* MAY THE CALLER WRITE SOMEBODY ELSE'S TRANSPORT ANSWER?
	/*
	/* Admin + operations only. LEADERSHIP READS BUT DOES NOT WRITE (§0.3) --
	/* which is why this is a second function and not an alias of the one
	/* above, and why THE GOAT draws no Edit link for a leadership session
	/* (§9 test 9). The 403 here is the authority; the missing link is only the
	/* courtesy.
	/*
	/* Same session-cohort reasoning as goat_transport_can_read_others().
	*/

	if (!function_exists('goat_transport_can_write_others'))
	{
		function goat_transport_can_write_others()
		{
			$c = goat_user_cohort();

			return ($c === 'admin' || $c === 'operations');
		}
	}

	/*
	/* IS THIS users.id A CREW RECORD?
	/*
	/* usergroupID = 3 is crew, the same test list-crew-bulk.php's roster query
	/* uses and the same one goat_office_notes_is_crew() enforces. A transport
	/* answer against an admin's or an operator's users.id has nowhere to be
	/* read -- THE GOAT's CREW record and Crew Finder are the only surfaces
	/* that show it, and Crew Finder only ever searches crew -- so it would be
	/* a write nobody could see, and it would quietly inflate the §6 / §6b
	/* verification counts.
	/*
	/* THE PRACTICAL CONSEQUENCE, worth knowing before it surprises somebody:
	/* an operator or a leader cannot record their OWN transport answer, because
	/* their own users.id is not usergroupID 3. dietary-set.php deliberately
	/* allows that case ("an operator editing themselves in THE GOAT is still
	/* the office entering it"); transport does not, matching office notes
	/* instead. If ops ever want their own answers on file, that is a decision
	/* to take here, not a bug to patch at a call site.
	/*
	/* The LEGACY mysql_* connection, like goat_cohort_for_user() in cohort.php
	/* and goat_office_notes_is_crew(): `users` is MyISAM and every other
	/* reader of it in this codebase goes through that handle. It is available
	/* on the service-key path too -- my-details.php reads `users` through it
	/* with no session at all.
	/*
	/* Memoised per request. A query that FAILS returns false, which refuses
	/* the call. The only way this query fails is that `users` or `usergroupID`
	/* is unreachable, in which case nothing else in the request would work
	/* either -- refusing is the safe direction.
	*/

	if (!function_exists('goat_transport_is_crew'))
	{
		function goat_transport_is_crew($userID)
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

			$res = mysql_query('SELECT usergroupID FROM users WHERE id = ' . $userID . ' LIMIT 1');

			$ok = false;

			if ($res !== false && mysql_num_rows($res) > 0)
			{
				$row = mysql_fetch_object($res);
				$ok  = ((int) $row->usergroupID === 3);
			}

			$seen[$userID] = $ok;

			return $ok;
		}
	}

	/*
	/* mbstring is not guaranteed on this box -- the goat_dietary_len() /
	/* goat_office_notes_len() fallback: bytes when mb_strlen() is missing,
	/* which is stricter for multibyte input and never looser.
	*/

	if (!function_exists('goat_transport_len'))
	{
		function goat_transport_len($s)
		{
			return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
		}
	}

	/*
	/* THE ONE RESPONSE SHAPE FOR ONE SUBJECT (§2.1).
	/*
	/*   { ok, user_id, state:'answered'|'not_answered', mode, label, note,
	/*     confirmed: bool, updated_at, updated_source }
	/*
	/* $row is the crew_transport row or null; NO ROW IS not_answered with
	/* everything else null/false (the brief's contract -- "Every endpoint
	/* treats a missing row exactly as that").
	/*
	/* `label` is resolved server-side as well as client-side on purpose. THE
	/* GOAT and Crew Hub both hold their own copy of the vocabulary and will
	/* use it; this one is here so a surface that has drifted still prints
	/* something true, and so the §2.6 curl tests can be read without a label
	/* map to hand.
	/*
	/* `confirmed` is the boolean, not the timestamp. Nothing displays WHEN the
	/* crew member confirmed, only whether they have -- THE GOAT prints
	/* "(not yet confirmed by them)" and Crew Hub shows the "Yes, that's
	/* right" button -- so the DATETIME stays server-side rather than going on
	/* the wire to be formatted by three clients.
	/*
	/* `updated_by` is NOT returned. Who in the office typed it is not shown
	/* anywhere (the record footer names the SOURCE, not the operator), and an
	/* internal users.id on the wire would only invite a client to resolve it.
	/* Same call as goat_office_notes_row()'s author_user_id.
	*/

	if (!function_exists('goat_transport_payload'))
	{
		function goat_transport_payload($subjectID, $row)
		{
			$subjectID = (int) $subjectID;

			if (!is_array($row))
			{
				return array(
					'ok'             => true,
					'user_id'        => $subjectID,
					'state'          => 'not_answered',
					'mode'           => null,
					'label'          => null,
					'note'           => null,
					'confirmed'      => false,
					'updated_at'     => null,
					'updated_source' => null
				);
			}

			$mode = (string) $row['mode'];

			return array(
				'ok'             => true,
				'user_id'        => $subjectID,
				'state'          => 'answered',
				'mode'           => $mode,
				'label'          => goat_transport_label($mode),
				'note'           => ($row['note'] !== null && $row['note'] !== '') ? (string) $row['note'] : null,
				'confirmed'      => ($row['confirmed_at'] !== null),
				'updated_at'     => ($row['updated_at'] !== null) ? (string) $row['updated_at'] : null,
				'updated_source' => ($row['updated_source'] !== null) ? (string) $row['updated_source'] : null
			);
		}
	}

	/*
	/* The SELECT list every endpoint reads a row through, so the shape
	/* goat_transport_payload() is handed is the same from all of them.
	*/

	if (!function_exists('goat_transport_columns'))
	{
		function goat_transport_columns()
		{
			return 'user_id, mode, note, confirmed_at, updated_at,
			        updated_by, updated_source';
		}
	}
