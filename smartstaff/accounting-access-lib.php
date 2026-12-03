<?php

	/*
	/* ===================================================================
	/* accounting-access-lib.php -- WHO MAY USE ACCOUNTING. THE ONE GATE.
	/* ===================================================================
	/*
	/* Accounting Slice C0 (§4.1 of BRIEF-accounting-slice-c0.md, rev. 2;
	/* design DESIGN-accounting-payroll-v0_2.md §4.5, D3, D7, D13, D14).
	/*
	/* INCLUDE ONLY -- no output, no side effects, nothing echoed. Every
	/* accounting endpoint includes it and calls goat_accounting_gate($area)
	/* in place of the two checks it used to make by hand.
	/*
	/* WHAT IT REPLACES. Until C0, who may use Accounting was a set of userIDs
	/* typed into code -- one in app.py and a copy of it in each of six PHP
	/* files. Adding one person meant editing seven places and cutting a
	/* release, and nobody could delegate at all. (The retired names are not
	/* written out here on purpose: `git grep` for them is the check that no
	/* copy of that set survived, and a mention in a comment would fail it.)
	/* Now there are
	/* exactly two sources: the OWNERS below, in code, and the GRANTS in
	/* goat_accounting_access, which owners manage from THE GOAT.
	/*
	/* TWO THINGS, AND THEY ARE NOT THE SAME:
	/*   an OWNER has every area and is the only person who can grant. In code.
	/*   a GRANT is one area, to one admin account, with an optional end date.
	/*     In the table. Made by an owner, removable by an owner.
	/*
	/* FLASK KEEPS NO LIST (C0-1). THE GOAT asks get-accounting-access.php and
	/* caches the answer for 60 seconds; this file is the only authority. That
	/* matters because THIS is the real gate: an admin signed straight into
	/* SmartStaff could otherwise open these URLs in a browser, which is the
	/* two-step gate get-performance-cost.php established.
	/*
	/* A FAILURE NEVER GRANTS (S6). A dead database, an unresolvable PDO
	/* connection or a broken query is a 500 "Couldn't check Accounting
	/* access" -- never an empty area list, which would read as "not enabled"
	/* and send Mike looking for a grant that is already there.
	/*
	/* Expects cohort.php and goat-db.php to be included ALREADY -- it uses
	/* goat_user_cohort(), goat_cohort_for_user() and goat_pdo() and includes
	/* neither itself, because global.php must run exactly once per request.
	*/

	if (!function_exists('goat_accounting_owners'))
	{
		/*
		/* Owners: every area, and the only people who can grant. Mike 10261
		/* and Joe 10260 (prod admin logins). Joe added 3 Dec 2026 on Mike's
		/* say-so (design D3, C0 Q1). Changing this is a code change on
		/* purpose: an owner can hand out access, so handing out OWNERSHIP
		/* should take a deploy and a person's deliberate decision.
		*/
		$GOAT_ACCOUNTING_OWNERS = array(10261, 10260);

		function goat_accounting_owners()
		{
			global $GOAT_ACCOUNTING_OWNERS;

			return $GOAT_ACCOUNTING_OWNERS;
		}

		/*
		/* The areas, in the order THE GOAT draws them.
		/*
		/* 'dashboard' added 3 Dec 2026: Performance moved off Today and became
		/* Accounting > Dashboard, granted like any other area
		/* (BRIEF-accounting-dashboard-performance.md §0, §2.2). It is a READ
		/* area -- it grants no Invoicing and no Payroll -- which is the whole
		/* reason it is an area and not a widening of the other two.
		/*
		/* ADDING A NAME HERE IS NOT ENOUGH ON ITS OWN. Three other places hold
		/* the same list and all four must agree:
		/*   chk_gaa_area on goat_accounting_access  (MIGRATION-...-dashboard.sql)
		/*   ACCOUNTING_AREAS in app.py              (filters this list, so an
		/*                                            area Flask does not know
		/*                                            never reaches a route guard)
		/*   AREA_LABELS in index.html               (what a person reads)
		/* The migration has to run BEFORE this file reaches a box, or a grant
		/* this function offers fails on the old constraint.
		*/
		function goat_accounting_area_names()
		{
			return array('invoicing', 'payroll', 'dashboard');
		}

		/*
		/* Today, as a Melbourne calendar day, 'Y-m-d'.
		/*
		/* COMPUTED HERE AND BOUND AS A STRING, never CURDATE(): expires_on is
		/* a Melbourne day (C0-2) and CURDATE() is the database server's idea
		/* of today, which is the one thing this slice must not depend on.
		/* Explicit DateTimeZone rather than trusting the ambient default, as
		/* grade-ladder-lib.php does, so this is right even if global.php's
		/* date_default_timezone_set ever moves.
		*/
		function goat_accounting_today()
		{
			$dt = new DateTime('now', new DateTimeZone('Australia/Melbourne'));

			return $dt->format('Y-m-d');
		}

		/* True if $userID is an owner. Owners are ints in the array; cast. */
		function goat_accounting_is_owner($userID)
		{
			return in_array((int) $userID, goat_accounting_owners(), true);
		}

		/*
		/* The areas $userID may use: every area for an owner, otherwise the
		/* areas of their ACTIVE grants.
		/*
		/* ADMIN ONLY, WHOEVER THEY ARE. Returns array() unless the account is
		/* usergroupID 1 today, so a grant to an account that later stops being
		/* admin does nothing at all -- the grant row is not the authority on
		/* whether somebody is still staff.
		/*
		/* THROWS on a failed lookup (PDOException, or a RuntimeException when
		/* goat_pdo() cannot resolve credentials -- it returns NULL rather than
		/* throwing, so that case has to be turned into one here). The caller
		/* turns it into a 500. NEVER "no access" from a failure.
		/*
		/* The cohort check is the one exception, and it is deliberate (S6):
		/* goat_cohort_for_user() answers 'crew' when its own query fails, so a
		/* database failure there refuses with "Admin only" rather than
		/* throwing. That is still fail-closed, and cohort.php is not this
		/* slice's file to change.
		*/
		function goat_accounting_areas_for($userID)
		{
			$userID = (int) $userID;

			if ($userID <= 0)
				return array();

			if (goat_cohort_for_user($userID) !== 'admin')
				return array();

			if (goat_accounting_is_owner($userID))
				return goat_accounting_area_names();

			$pdo = goat_pdo();

			if ($pdo === null)
				throw new RuntimeException('goat_pdo() could not resolve the database');

			$sql = 'SELECT DISTINCT area FROM goat_accounting_access'
			     . ' WHERE user_id = :uid'
			     . ' AND revoked_at IS NULL'
			     . ' AND (expires_on IS NULL OR expires_on >= :today)';

			$st = $pdo->prepare($sql);
			$st->execute(array(':uid' => $userID, ':today' => goat_accounting_today()));

			$areas = array();
			$known = goat_accounting_area_names();

			foreach ($st->fetchAll() as $row)
			{
				/* Ordered by goat_accounting_area_names(), not by the database,
				/* and an unknown area in the table is ignored rather than
				/* passed on -- chk_gaa_area should make that impossible, but a
				/* gate is the wrong place to find out it was dropped. */
				if (in_array($row['area'], $known, true))
					$areas[] = $row['area'];
			}

			$out = array();

			foreach ($known as $a)
			{
				if (in_array($a, $areas, true))
					$out[] = $a;
			}

			return $out;
		}

		/*
		/* The SESSION user's areas. Separate from areas_for() because the
		/* session user has to be an admin BY SESSION (goat_user_cohort(),
		/* which checks the session is live) and not merely by row.
		*/
		function goat_accounting_session_areas()
		{
			if (goat_user_cohort() !== 'admin')
				return array();

			return goat_accounting_areas_for((int) $_SESSION[SITE_KEY]['userID']);
		}

		/* True if the session user may use $area. Throws as areas_for() does. */
		function goat_accounting_allowed($area)
		{
			if (goat_user_cohort() !== 'admin')
				return false;

			$areas = goat_accounting_areas_for((int) $_SESSION[SITE_KEY]['userID']);

			return in_array($area, $areas, true);
		}

		/* True if the session user is an owner (and is an admin by session). */
		function goat_accounting_session_is_owner()
		{
			if (goat_user_cohort() !== 'admin')
				return false;

			return goat_accounting_is_owner((int) $_SESSION[SITE_KEY]['userID']);
		}

		/*
		/* THE GATE. Every accounting endpoint calls this in place of the two
		/* checks it used to make by hand.
		/*
		/* RETURNS NULL when the session user may use $area -- carry on.
		/* Otherwise an array('code', 'status', 'error') for the caller to send
		/* with ITS OWN fail function (invlist_fail, payrun_fail, ...), because
		/* each file words and logs its failures its own way and a lib that
		/* echoed anything would break "never a partial body".
		/*
		/* THE THREE ANSWERS, UNCHANGED FROM THE HAND-WRITTEN CHECKS:
		/*   403 Admin only                        -- not an admin at all
		/*   403 Not enabled for this account      -- admin, no grant for $area
		/*   500 Couldn't check Accounting access  -- the lookup itself failed
		/* The first two are the exact strings THE GOAT and the tests already
		/* expect; the third is new and is why a failure can never read as the
		/* second one.
		*/
		function goat_accounting_gate($area)
		{
			if (goat_user_cohort() !== 'admin')
			{
				return array('code' => 403, 'status' => 'Forbidden',
				             'error' => 'Admin only');
			}

			try
			{
				$areas = goat_accounting_areas_for((int) $_SESSION[SITE_KEY]['userID']);
			}
			catch (Exception $e)
			{
				/* The message can carry the DSN and therefore the db user.
				/* Logged server-side, never returned to a caller. */
				error_log('accounting-access: areas lookup failed: ' . $e->getMessage());

				return array('code' => 500, 'status' => 'Internal Server Error',
				             'error' => "Couldn't check Accounting access");
			}

			if (!in_array($area, $areas, true))
			{
				return array('code' => 403, 'status' => 'Forbidden',
				             'error' => 'Not enabled for this account');
			}

			return null;
		}
	}

?>
