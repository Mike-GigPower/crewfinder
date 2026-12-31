<?php

	/*
	/* What the files that put an applicant's papers on their crew record share:
	/* ops-crew-file.php (from the web GOAT) and crewhub-set-visa.php (from Crew Hub).
	/* include() after ops-write-lib.php.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	if (!function_exists('goat_cf_sent'))
	{
		define('GOAT_CF_MOST', 10485760);   /* 10 MB, as the other files */

		/* Where the upload called $name is for now, or null if none was sent. */
		function goat_cf_sent($name, $label)
		{
			if (!isset($_FILES[$name]))
				return null;

			$f = $_FILES[$name];

			if (is_array($f['error']) || $f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > GOAT_CF_MOST)
				goat_ops_refuse(422, 'big', $label . ' is too big');
			if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] < 1)
				goat_ops_refuse(422, 'file', $label . ' did not arrive whole');

			return $f['tmp_name'];
		}

		/* Did ops-crew-create.php make this crew record, or take it back, for this very applicant? A mix-up then
		/* can't put one person's papers on another's record. $candidate must be a checked uuid. */
		function goat_cf_made_for($pdo, $user, $candidate)
		{
			$q = $pdo->prepare("SELECT COUNT(*) FROM goat_web_changes c JOIN users u ON u.id = c.subject_id AND u.usergroupID = 3
			                     WHERE c.action = 'crew.create' AND c.state = 'done' AND c.subject_id = ? AND c.after_text LIKE ?");
			$q->execute(array($user, '{"candidate":"' . $candidate . '"%'));

			return (int) $q->fetchColumn() > 0;
		}

		/* Were they taken back on a record they already had? Then some of what is on it is old,
		/* and what they have just sent in replaces it. */
		function goat_cf_returning($pdo, $user, $candidate)
		{
			$q = $pdo->prepare("SELECT COUNT(*) FROM goat_web_changes WHERE action = 'crew.create' AND state = 'done' AND subject_id = ?
			                       AND after_text LIKE ? AND after_text LIKE '%\"returning\":true%'");
			$q->execute(array($user, '{"candidate":"' . $candidate . '"%'));

			return (int) $q->fetchColumn() > 0;
		}

		/* What has been put on their record from this application: "photo", "licence:CI", "visa". */
		function goat_cf_since($pdo, $user, $candidate)
		{
			$q = $pdo->prepare("SELECT action, after_text FROM goat_web_changes WHERE action IN ('crew.file', 'crew.visa') AND state = 'done'
			                       AND subject_id = ? AND after_text LIKE ?");
			$q->execute(array($user, '{"candidate":"' . $candidate . '"%'));
			$since = array();

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row)
			{
				$a = json_decode($row['after_text'], true);
				$k = ($row['action'] === 'crew.visa') ? 'visa' : (isset($a['kind']) ? $a['kind'] : '');
				$since[] = isset($a['type']) ? $k . ':' . $a['type'] : $k;
			}

			return array_values(array_unique($since));
		}

		/* A visa record, and the flag that rostering reads. */
		function goat_cf_has_visa($pdo, $user)
		{
			$q = $pdo->prepare('SELECT COUNT(*) FROM user_visa v JOIN users u ON u.id = v.`user` WHERE v.`user` = ? AND u.is_visa_worker = 1');
			$q->execute(array($user));

			return (int) $q->fetchColumn() > 0;
		}

		/*
		/* Keeps an uploaded PDF as <user>_<unix time>.pdf, like everybody else's, but claims the
		/* name first. The older files here would write over a PDF that came for the same person
		/* in the same second. Returns the name, or throws.
		*/
		function goat_cf_keep($user, $tmp)
		{
			$dir = BASEPATH . 'user_uploads/';

			for ($t = time(), $n = 0; $n < 60; $n++)
			{
				$name = $user . '_' . ($t + $n) . '.pdf';
				$fh   = @fopen($dir . $name, 'x');   /* fails if it's there: two can't get one name */

				if ($fh === false)
					continue;

				fclose($fh);

				if (@copy($tmp, $dir . $name) && filesize($dir . $name) === filesize($tmp))
					return $name;

				@unlink($dir . $name);
				break;
			}

			throw new RuntimeException('the file could not be kept');
		}
	}

?>
