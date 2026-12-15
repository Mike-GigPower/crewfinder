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
	/* ADMIN ONLY (same gate as update-crew-status.php).
	/*
	/* Ops dismiss the "promoted — not confirmed" pill when they have already
	/* spoken to the crew member. This is NOT a cosmetic dismiss: it is ops
	/* asserting that consent was obtained by phone, recorded as acked_src='ops'.
	/*
	/* Why this exists: ops promote from phone conversations as often as cold.
	/* update-crew-status.php cannot tell the two apart — the ↑ Promote button
	/* and the dialog dropdown send an identical {userID, status:5} body — so
	/* every 7 -> 5 raises the flag and this endpoint clears the ones that were
	/* already agreed. It also covers the crew member with no push subscription,
	/* who will never clear it themselves.
	/*
	/* Contract: POST ?id=<callID> with JSON body {userID}. Status is NEVER touched.
	/* Clears every unanswered row in that row's promotion group (same
	/* promoted_at), not just this call's.
	/*
	/* PHP 5.x — mysql_*, no null-coalescing (??), no short array syntax.
	*/

	/*
	/* Safe property read off a json_decode()'d object — same helper as
	/* update-crew-status.php. */

	function P($obj, $key, $default)
	{
		return (isset($obj->$key) && $obj->$key !== null) ? $obj->$key : $default;
	}

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	if (goat_user_cohort() !== 'admin')
	{
		send_status(403, 'Forbidden');
		die('{"error":"Admin only"}');
	}

	/* ---- target call id ---- */

	$callID = isset($_GET['id']) ? intval($_GET['id']) : 0;

	if ($callID <= 0)
	{
		send_status(400, 'Bad Request');
		die('{"error":"Missing or invalid ?id"}');
	}

	/* ---- parse body ----
	/*
	/* JSON via php://input, matching update-crew-status.php exactly rather than
	/* reading $_POST. These endpoints are rewritten together when the GOAT moves
	/* to its own database; one parsing convention across the family is the whole
	/* point. Do NOT "simplify" this back to $_POST. */

	$raw     = file_get_contents('php://input');
	$payload = json_decode($raw);

	if (!$payload)
	{
		send_status(400, 'Bad Request');
		die('{"error":"Invalid or missing JSON body (expected {userID})"}');
	}

	$userID = intval(P($payload, 'userID', 0));

	if ($userID <= 0)
	{
		send_status(400, 'Bad Request');
		die('{"error":"userID is required"}');
	}

	/*
	/* Dismiss the whole GROUP. Link-safe Promote writes every row of one
	/* promotion with the same promoted_at, and one phone call answers one
	/* promotion — so the pill on any one call clears all of that
	/* promotion's unanswered rows for this user. A single-call promotion is a
	/* group of one and behaves exactly as before.
	*/

	include_once('promo-group.php');

	$groupCalls = goat_promo_group($userID, $callID);

	if (!in_array($callID, $groupCalls))
	{
		$groupCalls[] = $callID;   /* nothing pending: the UPDATE below is the old no-op */
	}

	mysqli_query(db::getInstance()->connection, 
		'UPDATE call_promo_ack SET acked_at=' . time() . ", acked_src='ops'" .
		' WHERE callID IN (' . implode(',', $groupCalls) . ') AND userID=' . intval($userID) .
		' AND acked_at IS NULL'
	);

	if (mysqli_error(db::getInstance()->connection))
	{
		send_status(500, 'Internal Server Error');
		die('{"error":"dismiss failed: ' . addslashes(mysqli_error(db::getInstance()->connection)) . '"}');
	}

	$cleared = (mysqli_affected_rows(db::getInstance()->connection) > 0);

	echo json_encode(array(
		'ok'          => true,
		'call_id'     => $callID,
		'user_id'     => $userID,
		'cleared'     => $cleared,
		'group_calls' => $groupCalls
	));

?>
