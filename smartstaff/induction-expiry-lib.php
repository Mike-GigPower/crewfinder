<?php

	/*
	/* Induction expiry — THE rule, once.
	/*
	/*   days   = round(validity_months / 12 * 365)     12->365, 24->730, 36->1095
	/*   expiry = complete_date + that many CALENDAR days, in Melbourne
	/*   at >= expiry                  -> 'Expired'
	/*   at >= expiry - warn * 86400   -> 'Expiring Soon'   (seconds, not whole days)
	/*   otherwise                     -> 'Complete'
	/*   no completion date            -> 'Incomplete'
	/*
	/* Calendar days since Dec 2026. Adding days * 86400 seconds put the expiry
	/* an hour out, so a day early, when the clocks changed on a different date the
	/* next year (early April and early October). A leap day still counts as a day,
	/* so 12 months from 1 Jun 2027 is 31 May 2028.
	/*
	/* $at is NOW for "is it valid today?" and the CALL START for "will it be valid
	/* on the day?" (Bookings at risk). Same rule, different instant.
	/*
	/* Included by:
	/*   list-crew-bulk.php                 status + expiry per induction
	/*   get-induction-exceptions-bulk.php  Bookings at risk, Inductions expiring
	/*   my-induction-venues.php            crew self-view
	/*   save-induction-catalogue.php       the validity-change preview
	/*
	/* Not yet on it: _induction_expiry() in app.py and computeVenueStatus() in
	/* Crew Hub's lib/ops-data.ts. If the rule changes before those move, change
	/* them too. GOAT 27 Phase 4 replaces this file with one Postgres function.
	/*
	/* On the crew-hours-lib.php pattern: NO database access and NO global.php
	/* dependency, so test-induction-expiry.php can run its cases on their own:
	/*
	/*     php test-induction-expiry.php
	/*
	/* PHP 5.x — no ??, no short array syntax, no scalar type hints, tabs.
	*/

	/* A venue with no catalogue row, or a NULL in one, gets these. */
	if (!defined('GOAT_INDUCTION_MONTHS_DEFAULT')) define('GOAT_INDUCTION_MONTHS_DEFAULT', 12);
	if (!defined('GOAT_INDUCTION_WARN_DEFAULT'))   define('GOAT_INDUCTION_WARN_DEFAULT', 14);

	if (!function_exists('goat_induction_expiry_ts'))
	{
		/*
		/* Catalogue values as they come from the database (string, int or NULL).
		/* NULL means "use the default"; an explicit 0 is kept as 0.
		*/
		function goat_induction_months($raw)
		{
			return ($raw !== null) ? (int) $raw : GOAT_INDUCTION_MONTHS_DEFAULT;
		}

		function goat_induction_warn_days($raw)
		{
			return ($raw !== null) ? (int) $raw : GOAT_INDUCTION_WARN_DEFAULT;
		}

		/* Whatever the server's own time zone is. */
		function goat_induction_tz()
		{
			static $tz = null;

			if ($tz === null)
				$tz = new DateTimeZone('Australia/Melbourne');

			return $tz;
		}

		/* When the induction lapses (Unix ts), or null if never completed. */
		function goat_induction_expiry_ts($complete_ts, $months)
		{
			if ((int) $complete_ts === 0)
				return null;

			$days = (int) round($months / 12.0 * 365);

			$d = new DateTime('@' . (int) $complete_ts);
			$d->setTimezone(goat_induction_tz());
			$d->modify('+' . $days . ' days');

			return (int) $d->format('U');
		}

		/* Status at the instant $at, from goat_induction_expiry_ts()'s answer. */
		function goat_induction_status($expiry_ts, $warn_days, $at)
		{
			if ($expiry_ts === null)
				return 'Incomplete';

			if ($at >= $expiry_ts)
				return 'Expired';

			if ($at >= $expiry_ts - ($warn_days * 86400))
				return 'Expiring Soon';

			return 'Complete';
		}

		/*
		/* A ts as Melbourne wall-clock text, whatever the server's own time zone
		/* is. '' for null.
		*/
		function goat_induction_date($ts, $format)
		{
			if ($ts === null)
				return '';

			$d = new DateTime('@' . (int) $ts);
			$d->setTimezone(goat_induction_tz());

			return $d->format($format);
		}
	}

?>
