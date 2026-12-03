<?php

	/*
	/* global file */

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once(dirname(__FILE__) . '/goat-db.php');
	include_once(dirname(__FILE__) . '/accounting-access-lib.php');
	include_once(dirname(__FILE__) . '/accounting-ready-lib.php');

	/*
	/* JSON response */

	header('Content-Type: application/json');

	/*
	/* READY TO INVOICE -- ONE LIST (BRIEF-accounting-slice-b.md §3.1).
	/*
	/*   ?all=0|1
	/*     -> {window_months, all, truncated, total_found, bookings:[...]}
	/*
	/* READ ONLY. Nothing in this file writes to any table. It answers one
	/* question: which bookings would SmartStaff's New Invoice page offer a
	/* Generate button for, and what would each one come to?
	/*
	/* THE WORK IS IN accounting-ready-lib.php, because generate-invoice.php
	/* has to re-read exactly the same state at the moment it writes. Read that
	/* file for what "ready", "stuck" and expected_exact mean and for which
	/* line of class.accounting.php each condition is copied from.
	/*
	/* WHO: admin cohort AND the `invoicing` area, decided by
	/* goat_accounting_gate('invoicing') in accounting-access-lib.php -- the ONE
	/* gate (C0). Owners ($GOAT_ACCOUNTING_OWNERS in that lib, today 10261) have
	/* every area; anybody else needs a live grant in goat_accounting_access,
	/* which an owner makes from Accounting > Access. THERE IS NO LIST IN THIS
	/* FILE ANY MORE, and none in app.py either: THE GOAT asks
	/* get-accounting-access.php and caches the answer for 60 seconds, so a
	/* removal takes effect within a minute and this gate is immediate. Checked
	/* here as well as in Flask because an admin logged straight into SmartStaff
	/* could otherwise open this URL in a browser (the get-performance-cost.php
	/* two-step gate).
	/*
	/* THE DEFAULT WINDOW IS 12 MONTHS. ?all=1 drops it and caps at 300
	/* bookings, saying so with truncated -- the 2010-11 legacy block alone is
	/* 1,672 calls (P3d) and nobody is going to invoice those today.
	/*
	/* NEVER A PARTIAL BODY: the scan checks every query and the whole response
	/* is assembled in memory before anything is echoed. A failed query is a
	/* 500 NAMING the query label, never the SQL.
	/*
	/* PHP 5.6 -- array(), no null-coalescing, no short array syntax. */

	/* ---- helpers ---- */

	function send_status($code, $msg)
	{
		$proto = isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
		header($proto . ' ' . $code . ' ' . $msg);
	}

	function ready_fail($code, $msg, $body)
	{
		send_status($code, $msg);
		$out = json_encode($body);
		if ($out === false)
			$out = '{"ok":false,"error":"request failed"}';
		die($out);
	}

	/* ---- the one accounting gate: admin cohort, then this area ---- */

	/*
	/* Three answers, and they are not the same thing: 403 'Admin only',
	/* 403 'Not enabled for this account', and 500 "Couldn't check
	/* Accounting access" when the lookup itself failed. A FAILURE NEVER
	/* GRANTS and never reads as 'not enabled' either, which would send
	/* somebody looking for a grant that is already there. The lib returns
	/* the answer and THIS file sends it, with its own fail function.
	*/
	$gate = goat_accounting_gate('invoicing');

	if ($gate !== null)
	{
		ready_fail($gate['code'], $gate['status'], array('error' => $gate['error']));
	}

	/* ---- parameters ---- */

	$all = (isset($_GET['all']) && (string) $_GET['all'] === '1');

	$link = goat_ready_connect('list-ready-to-invoice');

	if ($link === null)
	{
		ready_fail(500, 'Internal Server Error', array('error' => 'Database unavailable'));
	}

	/* ---- the scan ---- */

	$scan = goat_ready_scan($link, 'list-ready-to-invoice',
		array('all' => $all, 'cap' => true));

	mysqli_close($link);

	if (!$scan['ok'])
	{
		ready_fail(500, 'Internal Server Error',
			array('error' => 'Ready-to-invoice query failed', 'query' => $scan['query']));
	}

	$bookings = array();

	foreach ($scan['order'] as $bid)
		$bookings[] = $scan['bookings'][$bid];

	$body = json_encode(array(
		'window_months' => $all ? null : GOAT_READY_WINDOW_MONTHS,
		'all'           => $all,
		'truncated'     => $scan['truncated'],
		'total_found'   => $scan['total_found'],
		'bookings'      => $bookings
	));

	if ($body === false)
	{
		error_log('list-ready-to-invoice: json_encode failed: ' . json_last_error_msg());
		ready_fail(500, 'Internal Server Error',
			array('error' => 'Ready-to-invoice list could not be encoded'));
	}

	echo $body;
