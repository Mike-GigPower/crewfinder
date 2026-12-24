<?php

	/*
	/* OFFICE NOTES LIVE IN GOAT 27's DATABASE. This passes a request on to the
	/* web GOAT, which keeps them. See the GOAT 27 project doc
	/* DESIGN-office-notes-move.
	/*
	/* WHICH STORE? The server-only file goat-notes-settings.php decides:
	/*
	/*   no such file      the old crew_record_notes table, exactly as before
	/*   file present      the web GOAT, and nothing else
	/*
	/*   return array(
	/*     'url' => 'https://.../api/smartstaff/office-notes',
	/*     'key' => '64 characters',
	/*     'bypass' => ''      only for a Vercel preview build
	/*   );
	/*
	/* A file that is there but wrong is an ERROR, never a quiet return to the
	/* old table: that would show notes from before the move as if they were
	/* today's. The file holds a key, so it is in .gitignore.
	/*
	/* WHO IS ASKING is settled BEFORE this is called. Each endpoint has already
	/* checked the person's own SmartStaff sign-in and that they are Ops; only
	/* then is their id passed on.
	/*
	/* A FAILED CALL IS NEVER "NO NOTES". Anything but a proper answer ends in
	/* 503 and a line in error_log, without the note's words or the key.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	if (!function_exists('goat_notes_settings_file'))
	{
		function goat_notes_settings_file()
		{
			return dirname(__FILE__) . '/goat-notes-settings.php';
		}
	}

	if (!function_exists('goat_notes_on_web'))
	{
		function goat_notes_on_web()
		{
			return file_exists(goat_notes_settings_file());
		}
	}

	/*
	/* Sends one request and prints the answer, or prints the error. The caller
	/* must exit straight afterwards.
	/*
	/* The answer is decoded and checked before a byte of it is printed, and
	/* decoded as objects so that an empty {} stays {} on the way out.
	*/

	if (!function_exists('goat_notes_pass_on'))
	{
		function goat_notes_pass_on($action, $viewerID, $fields)
		{
			$set = include(goat_notes_settings_file());

			if (!is_array($set)
			    || empty($set['url']) || strpos($set['url'], 'https://') !== 0
			    || empty($set['key']) || strlen($set['key']) < 32
			    || !function_exists('curl_init'))
			{
				error_log('office-notes-web: goat-notes-settings.php is incomplete');
				goat_json_error(503, 'Office notes are unavailable');
				return;
			}

			$fields['action'] = $action;
			$fields['viewer'] = (int) $viewerID;
			$json = json_encode($fields);

			if ($json === false)
			{
				/* Only text that is not valid UTF-8 gets here. */
				goat_json_error(400, 'The note has a character that can\'t be saved');
				return;
			}

			$headers = array('Content-Type: application/json', 'X-Goat-Notes-Key: ' . $set['key'], 'Expect:');

			if (!empty($set['bypass']))
			{
				$headers[] = 'x-vercel-protection-bypass: ' . $set['bypass'];
			}

			$c = curl_init($set['url']);
			curl_setopt_array($c, array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $json,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT        => 20,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2
			));
			$raw  = curl_exec($c);
			$code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
			$no   = curl_errno($c);
			unset($c);

			$answer = ($raw === false) ? null : json_decode($raw);

			if ($code === 200 && is_object($answer) && isset($answer->ok) && $answer->ok === true)
			{
				echo json_encode($answer);
				return;
			}

			/* A refusal the person can act on keeps its own words. */

			if (($code === 400 || $code === 409) && is_object($answer) && isset($answer->error) && is_string($answer->error))
			{
				goat_json_error($code, $answer->error);
				return;
			}

			error_log('office-notes-web: ' . $action . ' failed, HTTP ' . $code . ', curl ' . $no);
			goat_json_error(503, 'Office notes are unavailable');
		}
	}
