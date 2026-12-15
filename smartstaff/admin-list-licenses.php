<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* ADMIN endpoint — read every licence row for one EXPLICIT target user, for
	/* THE GOAT's Manage Crew -> Licences tab. Returns the RAW rows; the green/
	/* amber/red/grey status pill is derived in app.py (compliance_status), never
	/* here.
	/*
	/* Induction rows are EXCLUDED — they belong to the Inductions tab and must
	/* never surface (or be touched) through the licence surface (handover rule #2,
	/* enforced at every licence read/write boundary).
	/*
	/* DISCRIMINATOR = the `venue` column, NOT the type string. Only GOAT-written
	/* inductions carry type='Induction Certificate'; NATIVE SmartStaff inductions
	/* are typed by venue+year (e.g. 'AAMI 2025', 'JCA 2026', 'MARVEL 2025'), so a
	/* type-only filter leaks them into the licence tab. What actually marks an
	/* induction is a SET `venue` (a venue id); licence rows never set it. We filter
	/* on empty venue and keep the type check too as harmless extra cover.
	/*
	/* Returns ALL non-induction rows (not just allow-list types) so a legacy or
	/* off-list licence stays visible to the admin rather than silently hidden.
	*/

	/*
	/* 1. gate — admin only (session cohort; GOAT posts on the shared admin
	/* SmartStaff session, exactly like admin-add-license / add-crew). */

	if (goat_user_cohort() !== 'admin')
	{
		http_response_code(403);
		die('{"error":"forbidden"}');
	}

	/*
	/* 2. validate target user — must be a positive integer. */

	$user = isset($_GET['user']) ? (int) $_GET['user'] : 0;

	if ($user <= 0)
	{
		http_response_code(400);
		die('{"error":"missing user"}');
	}

	/*
	/* 3. read the rows (never the induction rows). */

	$res = mysqli_query(db::getInstance()->connection, 
		"SELECT id, `user`, type, type_canonical, pdf_file, has_image, date_certified, date_expiry
		 FROM user_licenses
		 WHERE `user` = " . $user . "
		   AND (venue IS NULL OR venue = 0 OR venue = '')
		   AND type != 'Induction Certificate'
		 ORDER BY type"
	);

	if ($res === false)
	{
		http_response_code(500);
		die('{"error":"read failed"}');
	}

	/*
	/* Map SQL NULL and the junk value 0000-00-00 both to JSON null, so the app
	/* never has to defend against a zero-date masquerading as a real date. */

	$licences = array();

	while ($row = mysqli_fetch_object($res))
	{
		$certified = $row->date_certified;
		if ($certified === null || $certified === '0000-00-00')
			$certified = null;

		$expiry = $row->date_expiry;
		if ($expiry === null || $expiry === '0000-00-00')
			$expiry = null;

		$licences[] = array(
			'id'             => (int) $row->id,
			'user'           => (int) $row->user,
			'type'           => $row->type,
			'type_canonical' => ($row->type_canonical !== null && $row->type_canonical !== '') ? $row->type_canonical : null,
			'pdf_file'       => ($row->pdf_file !== null && $row->pdf_file !== '') ? $row->pdf_file : null,
			'has_image'      => (int) $row->has_image,
			'date_certified' => $certified,
			'date_expiry'    => $expiry
		);
	}

	echo json_encode(array('ok' => true, 'licences' => $licences));

?>
