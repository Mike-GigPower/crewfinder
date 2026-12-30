<?php

	/*
	/* WHAT A CUSTOMER WAS INVOICED, by event date. INCLUDE ONLY, after goat-db.php.
	/* GOAT 27 project doc: DESIGN-web-customers.
	/*
	/* THE SAME RULE AS get-performance.php, query 2 (17 Nov 2026), so a customer's page
	/* and the dashboard can't disagree. Change both or neither:
	/*
	/*   flat-rate lines      flatrate x qty
	/*   all other lines      hours x rate x qty. Ex GST
	/*   lines added by hand  carry no booking: found through their invoice
	/*   left out             start_date 0 (spacers), lines with no hours and no flat rate,
	/*                        hidden bookings
	/*
	/* It won't match a month in Xero, which goes by invoice date.
	/*
	/* THE ONE DIFFERENCE: get-performance.php adds up floats. Here the stored value is
	/* cast to decimal first, as list-invoices.php does, and comes back as a WHOLE NUMBER
	/* of ten-thousandths of a dollar, so PHP can add days together exactly.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	if (!function_exists('goat_cm_rows'))
	{
		/* SQL for one line's amount. $il is the invoice_lines alias: ours, never the caller's. */
		function goat_cm_amount($il)
		{
			return 'IF(' . $il . '.flatrate > 0, CAST(' . $il . '.flatrate AS DECIMAL(12,4)) * CAST(' . $il . '.qty AS DECIMAL(10,2)),
			           CAST(' . $il . '.hours AS DECIMAL(10,4)) * CAST(' . $il . '.chargeout_rate AS DECIMAL(12,4)) * CAST(' . $il . '.qty AS DECIMAL(10,2)))';
		}

		/*
		/* Rows of customer, booking, day (unix) and units, for start dates from $from up
		/* to but not including $to. $customerID 0: everybody, with booking left at 0.
		/* Throws PDOException.
		*/
		function goat_cm_rows($pdo, $customerID, $from, $to)
		{
			$one = $customerID > 0;
			$q   = $pdo->prepare('SELECT b.customerID AS customer, ' . ($one ? 'b.id' : '0') . ' AS booking, il.start_date AS day,
			                             CAST(ROUND(SUM(' . goat_cm_amount('il') . ') * 10000) AS SIGNED) AS units
			                        FROM invoice_lines il
			                        LEFT JOIN invoices inv ON inv.id = il.invoiceID
			                        JOIN bookings b ON b.id = IF(il.bookingID > 0, il.bookingID, inv.bookingID)
			                       WHERE il.start_date > 0 AND il.start_date >= ? AND il.start_date < ?
			                         AND NOT (il.hours = 0 AND il.flatrate = 0)
			                         AND b.hidden = 0' . ($one ? ' AND b.customerID = ?' : '') . '
			                       GROUP BY b.customerID, ' . ($one ? 'b.id, ' : '') . 'il.start_date');
			$q->execute($one ? array((int) $from, (int) $to, (int) $customerID) : array((int) $from, (int) $to));

			return $q->fetchAll(PDO::FETCH_ASSOC);
		}

		/* Ten-thousandths of a dollar to whole cents, half away from zero. */
		function goat_cm_cents($units)
		{
			$units = (int) $units;

			return ($units < 0 ? -1 : 1) * (int) floor((abs($units) + 50) / 100);
		}
	}

?>
