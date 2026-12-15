<?php

	/*
	/* GETTING TO REGIONAL EVENTS -- the ONE Yes/No question, the two "may see /
	/* may write others" rules, the crew-record test and the one response shape,
	/* in ONE place.
	/*
	/* BRIEF-crew-transport.md §0.2, §0.3 and §2.1, AS REPLACED BY
	/* BRIEF-crew-transport-addendum-3.md §F1 and §F2. Addendum 3 supersedes the
	/* brief and addenda 1-2 wherever they differ.
	/*
	/* ONE ANSWER PER CREW MEMBER, and it is a BOOLEAN:
	/*
	/*   "For transport to events outside the metropolitan area, do you own or
	/*    have access to a vehicle you can use?"   Yes / No
	/*
	/* NO ROW MEANS NOT ANSWERED. There is no third value and no 'not_answered'
	/* sentinel -- every endpoint here treats a missing row exactly as that
	/* state.
	/*
	/* WHAT ADDENDUM 3 TOOK OUT, so it is not put back by habit:
	/*
	/*   - the four modes (car / pt / lift / other) and goat_transport_modes().
	/*     The field is about regional events with no bus, nothing else (§E
	/*     preamble), so the four-way vocabulary is gone, not narrowed.
	/*   - THE NOTE, everywhere: the column, the 255-character limit, the
	/*     "required for other" rule and goat_transport_len(). §E4: "No note.
	/*     Just Yes or No."
	/*   - the 'mode' key on the wire. get/set return has_vehicle and label;
	/*     flags returns has_vehicle and confirmed.
	/*
	/* This REPLACES the SmartStaff crew groups Own Car (id 1) and PT Only
	/* (id 20), which §F3 backfills from and §F8 retires.
	/*
	/* include() this AFTER global.php and cohort.php (goat_user_cohort() needs
	/* $user, $_SESSION and the mysql connection global.php establishes).
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	include_once(dirname(__FILE__) . '/goat-db.php');

	/*
	/* THE QUESTION AND THE TWO LABELS. THIS IS THE AUTHORITATIVE COPY (§F2:
	/* "Labels in one place in transport-lib.php: question text, Yes, No").
	/*
	/* There are FOUR copies of this wording in all:
	/*
	/*   1. HERE                                   (authoritative)
	/*   2. THE GOAT          TRANSPORT_LABELS     (app.py AND
	/*                                              templates/index.html)
	/*   3. Crew Hub          lib/transport.ts
	/*   4. the Apply form    the fieldset legend (§F4)
	/*
	/* CHANGING THE WORDING IS A CHANGE TO ALL FOUR AT ONCE. Unlike v1's
	/* vocabulary there is no ENUM to alter as well -- the column is a TINYINT
	/* and the labels are presentation only -- so the database no longer stops
	/* a surface that has drifted. These four are the whole of it.
	/*
	/* The Apply form's legend is the SAME SENTENCE this time (§F4), where v1's
	/* option wording deliberately differed. One question, one wording, four
	/* places.
	*/

	if (!function_exists('goat_transport_question'))
	{
		function goat_transport_question()
		{
			return 'For transport to events outside the metropolitan area, '
			     . 'do you own or have access to a vehicle you can use?';
		}
	}

	/*
	/* The two labels, keyed by the stored value: 1 => Yes, 0 => No. Kept as an
	/* array as well as a resolver so a surface that wants to print both options
	/* (the Crew Hub radios, THE GOAT's select) has one source for them.
	*/

	if (!function_exists('goat_transport_labels'))
	{
		function goat_transport_labels()
		{
			return array(
				1 => 'Yes',
				0 => 'No'
			);
		}
	}

	/*
	/* The label for one answer, or NULL for "not answered".
	/*
	/* Takes the BOOLEAN (or the 0/1 the column stores), never a string. Null in
	/* means null out, which is what the not_answered payload needs. Anything
	/* that is neither a bool nor 0/1 also returns null rather than guessing --
	/* a 'yes' arriving here would mean the PHP type check in transport-set.php
	/* has been bypassed, and printing "Yes" for it would hide that.
	*/

	if (!function_exists('goat_transport_label'))
	{
		function goat_transport_label($hasVehicle)
		{
			if ($hasVehicle === null)
			{
				return null;
			}

			if (is_bool($hasVehicle))
			{
				return $hasVehicle ? 'Yes' : 'No';
			}

			if ($hasVehicle === 0 || $hasVehicle === 1 || $hasVehicle === '0' || $hasVehicle === '1')
			{
				$labels = goat_transport_labels();

				return $labels[(int) $hasVehicle];
			}

			return null;
		}
	}

	/*
	/* MAY THE CALLER SEE SOMEBODY ELSE'S ANSWER?
	/*
	/* Admin + operations + LEADERSHIP (§0.3, confirmed as addendum 1 decision
	/* 1, untouched by addendum 3 -- "Everything not mentioned here stays as
	/* built: ... gates (admin/operations write, leadership read, the Crew Hub
	/* key for own record only)").
	/*
	/* Leadership is in because Crew Finder runs for them and the 🚗 icon and
	/* the "Has a vehicle" tick are part of it -- this is the one place where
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
	/* MAY THE CALLER WRITE SOMEBODY ELSE'S ANSWER?
	/*
	/* Admin + operations only. LEADERSHIP READS BUT DOES NOT WRITE (§0.3) --
	/* which is why this is a second function and not an alias of the one
	/* above, and why THE GOAT draws no Edit link for a leadership session. The
	/* 403 here is the authority; the missing link is only the courtesy.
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
	/* uses and the same one goat_office_notes_is_crew() enforces. An answer
	/* against an admin's or an operator's users.id has nowhere to be read --
	/* THE GOAT's CREW record and Crew Finder are the only surfaces that show
	/* it, and Crew Finder only ever searches crew -- so it would be a write
	/* nobody could see, and it would quietly inflate the §F3 verification
	/* counts.
	/*
	/* THE PRACTICAL CONSEQUENCE, worth knowing before it surprises somebody:
	/* an operator or a leader cannot record their OWN answer, because their own
	/* users.id is not usergroupID 3. dietary-set.php deliberately allows that
	/* case ("an operator editing themselves in THE GOAT is still the office
	/* entering it"); transport does not, matching office notes instead. If ops
	/* ever want their own answers on file, that is a decision to take here, not
	/* a bug to patch at a call site.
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
	/* THE ONE RESPONSE SHAPE FOR ONE SUBJECT (§F2).
	/*
	/*   { ok, user_id, state:'answered'|'not_answered',
	/*     has_vehicle: true|false|null, label: 'Yes'|'No'|null,
	/*     confirmed: bool, updated_at, updated_source }
	/*
	/* $row is the crew_transport row or null; NO ROW IS not_answered with
	/* everything else null/false.
	/*
	/* `has_vehicle` GOES OUT AS A REAL JSON BOOLEAN, not the stored 0/1 and not
	/* "0"/"1". PDO hands back the TINYINT as a string on this box, so the cast
	/* here is load-bearing: a client doing `if (r.has_vehicle)` on the string
	/* "0" would read No as Yes. The same boolean is what set() requires on the
	/* way in, so the wire type is the same in both directions.
	/*
	/* `label` is resolved server-side as well as client-side on purpose. THE
	/* GOAT, Crew Hub and the Apply form each hold their own copy of the two
	/* labels and will use them; this one is here so a surface that has drifted
	/* still prints something true, and so the curl tests can be read without a
	/* label map to hand.
	/*
	/* NO `note` AND NO `mode`. Both are gone from the table and from the wire
	/* (§E4, §F2). A client still sending or reading either is on v1.
	/*
	/* `confirmed` is the boolean, not the timestamp. Nothing displays WHEN the
	/* crew member confirmed, only whether they have -- THE GOAT prints
	/* "(not yet confirmed by them)" and Crew Hub shows the "Yes, that's right"
	/* button -- so the DATETIME stays server-side rather than going on the wire
	/* to be formatted by three clients.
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
					'has_vehicle'    => null,
					'label'          => null,
					'confirmed'      => false,
					'updated_at'     => null,
					'updated_source' => null
				);
			}

			$hasVehicle = ((int) $row['has_vehicle'] === 1);

			return array(
				'ok'             => true,
				'user_id'        => $subjectID,
				'state'          => 'answered',
				'has_vehicle'    => $hasVehicle,
				'label'          => goat_transport_label($hasVehicle),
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
			return 'user_id, has_vehicle, confirmed_at, updated_at,
			        updated_by, updated_source';
		}
	}
