<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include_once('upload-name-lib.php');
	include('cohort.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* ADMIN endpoint — UPSERT ONE crew member's visa record into user_visa for an
	/* EXPLICIT target user, with the visa PDF, and set the users.is_visa_worker
	/* quick-flag. Built for THE GOAT's convert-to-crew "convert-B" step: only called
	/* for a working-visa crew member, after they become a SmartStaff user. The
	/* fields map from Supabase work_eligibility + visa_extraction + the recorded
	/* VEVO check (vevo_check). Every visa value is AI-suggested / operator-checked
	/* upstream (VEVO is the authority) — this endpoint only stores what it's given.
	/*
	/* Structure mirrors admin-add-license.php (includes, admin gate, user_uploads/
	/* path, {user}_{time}.pdf filename, %PDF- magic-bytes check, success gated on
	/* mysql_error(), orphan-file cleanup). immigration PII — admin-gated, same as
	/* the GOAT work-eligibility view.
	/*
	/* mode=patch assigns ONLY the posted columns (see 2b). Default is a full
	/* replace, which is what convert-B relies on.
	/*
	/* Idempotent per (user): UNIQUE(`user`) on user_visa. A row already present is
	/* UPDATED (not duplicated); a re-supplied PDF replaces the old one (unlinked).
	*/

	/*
	/* 1. gate — admin only. */

	if (goat_user_cohort() !== 'admin')
	{
		http_response_code(403);
		die('{"ok":false,"error":"forbidden"}');
	}

	/*
	/* 2. validate target user — must be a positive integer. */

	$user = isset($_POST['user']) ? (int) $_POST['user'] : 0;

	if ($user <= 0)
	{
		http_response_code(400);
		die('{"ok":false,"error":"missing user"}');
	}

	/*
	/* 2b. mode — 'patch' assigns ONLY the columns whose keys were posted.
	/*
	/* WITHOUT this the UPDATE below sets every column from the POST, so an absent
	/* key is written as NULL. That is correct for convert, which always builds a
	/* complete record from the work-eligibility feed and should be authoritative.
	/* It is destructive for anything partial: a "record the VEVO check" POST
	/* carrying only vevo_verified_at + vevo_verified_by would blank the passport
	/* number, subclass, expiry and conditions in the same statement, and the row
	/* would look like the operator had cleared it.
	/*
	/* Full mode stays the DEFAULT so convert-B is unchanged and needs no edit.
	/*
	/* A patch against a user with no visa row is refused rather than inserted — a
	/* partial write should never conjure a half-empty immigration record.
	*/

	$patch = (isset($_POST['mode']) && strtolower(trim($_POST['mode'])) === 'patch');

	/*
	/* 3. work_eligibility_status — allow-list; anything else -> NULL. is_visa_worker
	/* is derived from it (working_visa => 1). */

	$statusRaw = isset($_POST['work_eligibility_status']) ? trim($_POST['work_eligibility_status']) : '';
	$statusSql = 'NULL';
	$isVisaWorker = 0;
	if ($statusRaw === 'citizen_pr' || $statusRaw === 'working_visa')
	{
		$statusSql = "'" . mysqli_real_escape_string(db::getInstance()->connection, $statusRaw) . "'";
		if ($statusRaw === 'working_visa')
		{
			$isVisaWorker = 1;
		}
	}

	/*
	/* 4. plain string fields — escaped, length-capped. Empty -> NULL. */

	function gp_str_or_null($key, $max)
	{
		if (!isset($_POST[$key]))
			return 'NULL';
		$v = trim($_POST[$key]);
		if ($v === '')
			return 'NULL';
		return "'" . mysqli_real_escape_string(db::getInstance()->connection, substr($v, 0, $max)) . "'";
	}

	$passportNumberSql  = gp_str_or_null('passport_number', 64);
	$passportCountrySql = gp_str_or_null('passport_country', 128);
	$subclassSql        = gp_str_or_null('visa_subclass', 32);
	$grantNumberSql     = gp_str_or_null('visa_grant_number', 64);
	$trnSql             = gp_str_or_null('trn', 64);
	$conditionsSql      = gp_str_or_null('visa_conditions', 2000);
	$vevoBySql          = gp_str_or_null('vevo_verified_by', 255);

	/*
	/* 5. date fields — strict YYYY-MM-DD or NULL (never 0000-00-00). */

	function gp_date_or_null($key)
	{
		if (isset($_POST[$key]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($_POST[$key])))
			return "'" . mysqli_real_escape_string(db::getInstance()->connection, trim($_POST[$key])) . "'";
		return 'NULL';
	}

	$grantDateSql = gp_date_or_null('visa_grant_date');
	$expirySql    = gp_date_or_null('visa_expiry');

	/*
	/* 6. vevo_verified_at — a DATETIME. Accepts 'YYYY-MM-DD HH:MM:SS' or an ISO
	/* 'YYYY-MM-DDTHH:MM:SS...' (T + any trailing zone/millis trimmed). Else NULL. */

	$vevoAtSql = 'NULL';
	if (isset($_POST['vevo_verified_at']))
	{
		$raw = trim($_POST['vevo_verified_at']);
		$raw = str_replace('T', ' ', substr($raw, 0, 19));
		if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw))
			$vevoAtSql = "'" . mysqli_real_escape_string(db::getInstance()->connection, $raw) . "'";
	}

	/*
	/* 7. has_work_limitation — 1 / 0 / NULL (unclear). Accept '1','0','true',
	/* 'false'; anything else -> NULL. */

	$limitSql = 'NULL';
	if (isset($_POST['has_work_limitation']))
	{
		$hl = strtolower(trim($_POST['has_work_limitation']));
		if ($hl === '1' || $hl === 'true')
			$limitSql = '1';
		else if ($hl === '0' || $hl === 'false')
			$limitSql = '0';
	}

	/*
	/* 8. PDF handling — optional, and now TWO optional files:
	/*      visa_pdf — the visa document itself (in practice the IMMI grant
	/*                 notification), unchanged from 5.23.0
	/*      vevo_pdf — the VEVO Visa Details Check, new in 5.31.0
	/*
	/* BOTH ARE VALIDATED BEFORE EITHER IS MOVED. Validating and moving one at a
	/* time means a bad second file leaves the first already sitting in
	/* user_uploads/ referenced by nothing — an orphan step 11 never sees,
	/* because that only unlinks a PDF which a SUCCESSFUL write replaced.
	*/

	function gp_visa_check_upload($key)
	{
		/* true when the field carries a usable PDF, false when it is absent.
		/* Dies on a present-but-unusable file. Never moves anything. */

		if (!isset($_FILES[$key]) || !is_uploaded_file($_FILES[$key]['tmp_name']))
		{
			return false;
		}

		$head = '';
		$fh   = fopen($_FILES[$key]['tmp_name'], 'rb');
		if ($fh)
		{
			$head = fread($fh, 5);
			fclose($fh);
		}

		if ($head != '%PDF-')
		{
			http_response_code(400);
			die('{"ok":false,"error":"not a pdf: ' . $key . '"}');
		}

		if ((int) $_FILES[$key]['size'] > 10 * 1024 * 1024)
		{
			http_response_code(400);
			die('{"ok":false,"error":"file too large: ' . $key . '"}');
		}

		return true;
	}

	$haveVisaPdf = gp_visa_check_upload('visa_pdf');
	$haveVevoPdf = gp_visa_check_upload('vevo_pdf');

	$savedName = null;
	$savedPath = null;
	$vevoName  = null;
	$vevoPath  = null;

	if ($haveVisaPdf || $haveVevoPdf)
	{
		$targetdir = BASEPATH . 'user_uploads/';
		if (!is_dir($targetdir))
		{
			@mkdir($targetdir, 0775, true);
		}

		if ($haveVisaPdf)
		{
			$savedName = goat_upload_name($targetdir, $user);
			$savedPath = $targetdir . $savedName;

			if ($savedName === false || !move_uploaded_file($_FILES['visa_pdf']['tmp_name'], $savedPath))
			{
				if ($savedName !== false) @unlink($savedPath);
				http_response_code(500);
				die('{"ok":false,"error":"file write failed"}');
			}
		}

		if ($haveVevoPdf)
		{
			/* '_vevo' in the name for two reasons: user_uploads/ is one flat
			/* directory shared with licence, induction, contract and visa PDFs,
			/* so the two documents for one crew member must be tellable apart;
			/* and time() alone COLLIDES when both files arrive in the same
			/* request, which is the normal case here. */

			$vevoName = goat_upload_name($targetdir, $user, '_vevo');
			$vevoPath = $targetdir . $vevoName;

			if ($vevoName === false || !move_uploaded_file($_FILES['vevo_pdf']['tmp_name'], $vevoPath))
			{
				if ($vevoName !== false) @unlink($vevoPath);
				/* The visa PDF may already be on disk and is about to be
				/* referenced by nothing. Remove it rather than leave an orphan. */
				if ($savedPath !== null && is_file($savedPath))
				{
					@unlink($savedPath);
				}
				http_response_code(500);
				die('{"ok":false,"error":"vevo file write failed"}');
			}
		}
	}

	/*
	/* 9. upsert — is there already a user_visa row for this user? Capture the old
	/* PDF so we can unlink it if a new one replaces it. */

	$existId  = 0;
	$oldPdf   = null;
	$oldVevo  = null;
	$existRes = mysqli_query(db::getInstance()->connection, "SELECT id, visa_pdf, vevo_pdf FROM user_visa WHERE `user` = " . $user . " LIMIT 1");
	if ($existRes !== false && mysqli_num_rows($existRes) > 0)
	{
		$erow    = mysqli_fetch_object($existRes);
		$existId = (int) $erow->id;
		$oldPdf  = $erow->visa_pdf;
		$oldVevo = $erow->vevo_pdf;
	}

	/*
	/* visa_pdf / vevo_pdf SET clauses: only touch a column when a new file was
	/* uploaded for it. On INSERT with no file it is NULL; on UPDATE with no file
	/* it is left as-is, so saving the form without re-attaching a document never
	/* clears the one already on file. The two are independent — attaching a VEVO
	/* check must not disturb the visa document, which is the normal case when
	/* the two documents arrive on different days. */

	$visaPdfAssign = '';
	$visaPdfInsert = 'NULL';
	if ($savedName !== null)
	{
		$visaPdfAssign = ", visa_pdf = '" . mysqli_real_escape_string(db::getInstance()->connection, $savedName) . "'";
		$visaPdfInsert = "'" . mysqli_real_escape_string(db::getInstance()->connection, $savedName) . "'";
	}

	$vevoPdfAssign = '';
	$vevoPdfInsert = 'NULL';
	if ($vevoName !== null)
	{
		$vevoPdfAssign = ", vevo_pdf = '" . mysqli_real_escape_string(db::getInstance()->connection, $vevoName) . "'";
		$vevoPdfInsert = "'" . mysqli_real_escape_string(db::getInstance()->connection, $vevoName) . "'";
	}

	if ($existId === 0 && $patch)
	{
		http_response_code(404);
		die('{"ok":false,"error":"no visa record to patch"}');
	}

	if ($existId > 0)
	{
		/*
		/* work_eligibility_status and is_visa_worker move together — the flag is
		/* DERIVED from the status, so assigning one without the other is how they
		/* drift apart.
		*/

		$set = array();

		if (!$patch || isset($_POST['work_eligibility_status']))
		{
			$set[] = "work_eligibility_status = " . $statusSql;
			$set[] = "is_visa_worker = " . $isVisaWorker;
		}

		$assignable = array(
			'passport_number'     => $passportNumberSql,
			'passport_country'    => $passportCountrySql,
			'visa_subclass'       => $subclassSql,
			'visa_grant_number'   => $grantNumberSql,
			'trn'                 => $trnSql,
			'visa_grant_date'     => $grantDateSql,
			'visa_expiry'         => $expirySql,
			'visa_conditions'     => $conditionsSql,
			'has_work_limitation' => $limitSql,
			'vevo_verified_at'    => $vevoAtSql,
			'vevo_verified_by'    => $vevoBySql
		);

		foreach ($assignable as $col => $val)
		{
			if (!$patch || isset($_POST[$col]))
			{
				$set[] = $col . " = " . $val;
			}
		}

		$set[] = "updated_ts = " . time();

		/* $visaPdfAssign already carries its own leading comma, and is empty
		/* unless a new file was uploaded — so the PDF is never cleared by a write
		/* that did not carry one, in either mode. */

		mysqli_query(db::getInstance()->connection, 
			"UPDATE user_visa SET " . implode(", ", $set) . $visaPdfAssign . $vevoPdfAssign .
			" WHERE id = " . $existId
		);
	}
	else
	{
		mysqli_query(db::getInstance()->connection, 
			"INSERT INTO user_visa
				(`user`, work_eligibility_status, is_visa_worker, passport_number,
				 passport_country, visa_subclass, visa_grant_number, trn,
				 visa_grant_date, visa_expiry, visa_conditions, has_work_limitation,
				 vevo_verified_at, vevo_verified_by, visa_pdf, vevo_pdf, updated_ts)
			 VALUES (" . $user . ", " . $statusSql . ", " . $isVisaWorker . ", "
				 . $passportNumberSql . ", " . $passportCountrySql . ", "
				 . $subclassSql . ", " . $grantNumberSql . ", " . $trnSql . ", "
				 . $grantDateSql . ", " . $expirySql . ", " . $conditionsSql . ", "
				 . $limitSql . ", " . $vevoAtSql . ", " . $vevoBySql . ", "
				 . $visaPdfInsert . ", " . $vevoPdfInsert . ", " . time() . ")"
		);
	}

	/*
	/* 10. success gated on mysql_error(). On error, delete a just-written file so a
	/* failed write never leaves an orphan. */

	if (mysqli_error(db::getInstance()->connection) !== '')
	{
		if ($savedPath !== null && is_file($savedPath))
		{
			@unlink($savedPath);
		}
		if ($vevoPath !== null && is_file($vevoPath))
		{
			@unlink($vevoPath);
		}
		http_response_code(500);
		die('{"ok":false,"error":"write failed"}');
	}

	$rowId = ($existId > 0) ? $existId : (int) mysqli_insert_id(db::getInstance()->connection);

	/*
	/* 11. a new PDF replaced an old one -> unlink the superseded file (only after a
	/* clean write, and only when the name actually changed). */

	if ($savedName !== null && $oldPdf !== null && $oldPdf !== '' && $oldPdf !== $savedName)
	{
		$oldPath = BASEPATH . 'user_uploads/' . basename($oldPdf);
		if (is_file($oldPath))
		{
			@unlink($oldPath);
		}
	}

	if ($vevoName !== null && $oldVevo !== null && $oldVevo !== '' && $oldVevo !== $vevoName)
	{
		$oldVevoPath = BASEPATH . 'user_uploads/' . basename($oldVevo);
		if (is_file($oldVevoPath))
		{
			@unlink($oldVevoPath);
		}
	}

	/*
	/* 12. set the users.is_visa_worker quick-flag (rostering / compliance side reads
	/* this without a join). Best-effort: a failure here does not undo the visa row. */

	if (!$patch || isset($_POST['work_eligibility_status']))
	{
		mysqli_query(db::getInstance()->connection, "UPDATE users SET is_visa_worker = " . $isVisaWorker . " WHERE id = " . $user);
	}

	/*
	/* 13. done. */

	echo json_encode(array(
		'ok'             => true,
		'skipped'        => false,
		'updated'        => ($existId > 0),
		'id'             => $rowId,
		'is_visa_worker' => $isVisaWorker,
		'visa_pdf'       => ($savedName !== null) ? $savedName : null,
		'vevo_pdf'       => ($vevoName !== null) ? $vevoName : null
	));

?>
