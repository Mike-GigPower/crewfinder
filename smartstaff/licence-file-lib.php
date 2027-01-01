<?php

	/*
	/* Deleting a licence's PDF, only when nothing else uses it.
	/*
	/* Sorting one card into two licences (save-licence-triage.php) gives both rows the SAME
	/* file. Removing or renewing one used to delete it, and the other lost its card.
	/*
	/* Call this AFTER the row is gone or has its new file. If it can't be sure, the file
	/* stays: one left over does no harm.
	/*
	/* ops-crew-papers.php has the same rule. Change both or neither.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	if (!function_exists('goat_drop_unused_pdf'))
	{
		function goat_drop_unused_pdf($pdf)
		{
			if ($pdf === null || $pdf === '')
				return;

			$link = db::getInstance()->connection;
			$name = "'" . mysqli_real_escape_string($link, $pdf) . "'";

			foreach (array(
				'SELECT 1 FROM user_licenses WHERE pdf_file = ' . $name . ' LIMIT 1',
				'SELECT 1 FROM crew_venue_induction WHERE file = ' . $name . ' LIMIT 1',
				'SELECT 1 FROM user_documents WHERE pdf_file = ' . $name . ' LIMIT 1'
			) as $sql)
			{
				$res = mysqli_query($link, $sql);

				if (!$res || mysqli_num_rows($res) > 0)
					return;
			}

			$path = BASEPATH . 'user_uploads/' . basename($pdf);

			if (is_file($path))
				@unlink($path);
		}
	}

?>
