<?php

	/*
	/* A free name for an uploaded PDF in user_uploads/.
	/*
	/* Every PDF there is named {user}_{unix time}.pdf: licences, induction
	/* certificates, contracts and visas, all in one folder. move_uploaded_file()
	/* replaces a file that is already there, so two documents saved for one
	/* person in the same second used to become one file, with both rows pointing
	/* at the second. "Convert to crew" sends them one after another, so it could.
	/*
	/* goat_upload_name() takes the name by CREATING the file. fopen mode 'x'
	/* fails if it exists, and only one request can win, so two at once can't
	/* both get it. If the second is taken, it tries the next one: the readers
	/* only accept digits_digits.pdf (or digits_digits_vevo.pdf), so the name has
	/* to keep that shape.
	/*
	/* Returns the name, or false if the folder can't be written. The caller moves
	/* its upload over the empty file, and removes it if that move fails.
	/*
	/* Runs on PHP 5.6 and 8.3.
	*/

	if (!function_exists('goat_upload_name'))
	{
		function goat_upload_name($dir, $user, $suffix = '')
		{
			$at = time();

			for ($i = 0; $i < 60; $i++)
			{
				$name = (int) $user . '_' . ($at + $i) . $suffix . '.pdf';
				$fh   = @fopen($dir . $name, 'x');

				if ($fh !== false)
				{
					fclose($fh);
					return $name;
				}
			}

			return false;
		}
	}

?>
