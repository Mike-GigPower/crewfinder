<?php

	/*
	/* Who has a vehicle for regional events, for Crew Finder on the web GOAT. Changes
	/* nothing. Read ops-write-lib.php first. GOAT 27 project doc: DESIGN-web-crew-finder.
	/*
	/* POST {} -> {"ok":true,"vehicles":{"123":true,"456":false}}
	/*
	/* Somebody who isn't there HASN'T ANSWERED, which is not the same as false. The
	/* values are real booleans: the database hands back "0" and "1", and "0" would read
	/* as yes in a careless caller.
	/*
	/* transport-flags.php answers the same for the desktop, but needs a signed-in
	/* SmartStaff session. If crew_transport changes, change both.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	goat_ops_write_caller();
	goat_ops_body();

	$pdo = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	try
	{
		$vehicles = array();

		foreach ($pdo->query('SELECT user_id, has_vehicle FROM crew_transport') as $row)
			$vehicles[(int) $row['user_id']] = ((int) $row['has_vehicle'] === 1);
	}
	catch (PDOException $e)
	{
		error_log('ops-crew-vehicles: ' . $e->getMessage());
		goat_ops_refuse(503, 'database', 'SmartStaff could not read who has a vehicle');
	}

	/* An object even when it's empty, or numbered 0, 1, 2. */
	echo json_encode(array('ok' => true, 'vehicles' => (object) $vehicles));

?>
