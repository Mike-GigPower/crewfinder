<?php

	/*
	/* CHANGES MADE FROM THE WEB GOAT. The one way its server may write to
	/* SmartStaff. See the GOAT 27 project doc DESIGN-safe-web-writes.
	/*
	/* include() this AFTER global.php and cohort.php.
	/*
	/* A KEY OF ITS OWN. This never calls goat_service_key_ok(): that accepts the
	/* shared GOAT_SERVICE_KEY for every scope, and the shared key is inside every
	/* copy of the desktop app. The write key travels in a different header, so a
	/* read key sent here by mistake is refused.
	/*
	/* ONLY FILES THAT INCLUDE THIS CAN BE REACHED WITH THE KEY. It does not make
	/* the caller an admin anywhere else: goat_user_cohort() is unchanged.
	/*
	/* THE SWITCH is the server-only file goat-ops-write-settings.php:
	/*
	/*   no such file, or a bad one     every change from the web is refused
	/*   return array('key_sha256' => '64 hex characters');
	/*
	/* It holds the key's SHA-256, not the key, and is in .gitignore.
	/*
	/* WHO is a SmartStaff users.id sent by the web GOAT, which has checked the
	/* person's own sign-in. Here they must also be an admin, now.
	/*
	/* THE LOG, goat_web_changes, is written BEFORE the change. No log, no change.
	/* A row left at 'started' means nobody knows how that change ended.
	/*
	/* EVERY REFUSAL SAYS "saved": false, and only when that is certain. An answer
	/* without it means the change may have been made.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	if (!function_exists('goat_ops_refuse'))
	{
		/*
		/* "Casper the Ghost", a users.id with the same number on test and production.
		/* He holds places on calls and isn't a person: never told, rung, counted as
		/* somebody to tell, or paid. As PLACEHOLDER_USER_IDS in the desktop's app.py.
		*/
		define('GOAT_OPS_PLACEHOLDER', 5227);

		/* Nothing was changed. $code is for the web GOAT, $message for a person. */
		function goat_ops_refuse($status, $code, $message)
		{
			http_response_code((int) $status);
			die(json_encode(array('saved' => false, 'code' => $code, 'error' => $message)));
		}

		/* The change may or may not have been made. */
		function goat_ops_unknown($message)
		{
			http_response_code(500);
			die(json_encode(array('code' => 'unknown', 'error' => $message)));
		}

		function goat_ops_header($name)
		{
			return (isset($_SERVER[$name]) && is_string($_SERVER[$name])) ? $_SERVER[$name] : '';
		}

		function goat_ops_settings_file()
		{
			return dirname(__FILE__) . '/goat-ops-write-settings.php';
		}

		/*
		/* Checks the key, the person and the request number, in that order, and
		/* returns array('user' => id, 'request' => number). Ends the request if
		/* any of them is wrong.
		*/
		function goat_ops_write_caller()
		{
			if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')
				goat_ops_refuse(405, 'method', 'POST only');

			$set = file_exists(goat_ops_settings_file()) ? include(goat_ops_settings_file()) : null;

			if (!is_array($set) || !isset($set['key_sha256']) || !is_string($set['key_sha256'])
			    || !preg_match('/^[0-9a-f]{64}\z/', $set['key_sha256']))
				goat_ops_refuse(503, 'off', 'Changes from the web are switched off');

			$key = goat_ops_header('HTTP_X_GOAT_OPS_KEY');

			if (strlen($key) < 32 || !goat_hash_equals($set['key_sha256'], hash('sha256', $key)))
				goat_ops_refuse(401, 'key', 'Not permitted');

			$who = goat_ops_header('HTTP_X_GOAT_OPS_USER');

			if (!preg_match('/^[1-9][0-9]{0,8}\z/', $who) || goat_cohort_for_user((int) $who) !== 'admin')
				goat_ops_refuse(403, 'person', 'This person is not a SmartStaff admin');

			$request = goat_ops_header('HTTP_X_GOAT_REQUEST_ID');

			if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $request))
				goat_ops_refuse(400, 'request', 'Request number missing');

			return array('user' => (int) $who, 'request' => $request);
		}

		/* The JSON object that was sent, as an array. */
		function goat_ops_body()
		{
			$body = json_decode(file_get_contents('php://input'), true);

			if (!is_array($body))
				goat_ops_refuse(400, 'body', 'Body must be a JSON object');

			return $body;
		}

		/*
		/* Has this request number been seen? Returns the log row or null. A number
		/* used again for something different is refused. $subjectID is null when it
		/* isn't known yet: a new record gets its number while it is being made.
		/*
		/* Waits for a twin with the same number to finish first, or the second of
		/* the two could say "not saved" about what the first one saved. The lock is
		/* let go when this request's connection closes.
		*/
		function goat_ops_seen($pdo, $caller, $action, $subjectID, $after)
		{
			$q = $pdo->prepare('SELECT GET_LOCK(?, 10)');
			$q->execute(array('goat_ops_' . $caller['request']));

			if ((string) $q->fetchColumn() !== '1')
				goat_ops_unknown('The same change is already being made');

			$q = $pdo->prepare('SELECT user_id, action, subject_id, after_text, state
			                      FROM goat_web_changes WHERE request_id = ?');
			$q->execute(array($caller['request']));
			$row = $q->fetch(PDO::FETCH_ASSOC);

			if ($row === false)
				return null;

			if ((int) $row['user_id'] !== $caller['user'] || $row['action'] !== $action
			    || ($subjectID !== null && (int) $row['subject_id'] !== $subjectID) || $row['after_text'] !== $after)
				goat_ops_refuse(400, 'request', 'Request number already used');

			return $row;
		}

		/* Writes the 'started' row. Throws if it can't, and then nothing is changed. */
		function goat_ops_log_start($pdo, $caller, $action, $subjectID, $before, $after)
		{
			$q = $pdo->prepare("INSERT INTO goat_web_changes
			                      (request_id, created_at, user_id, action, subject_id, before_text, after_text, state)
			                    VALUES (?, ?, ?, ?, ?, ?, ?, 'started')");
			$q->execute(array($caller['request'], date('Y-m-d H:i:s'), $caller['user'], $action, $subjectID, $before, $after));
		}

		/*
		/* Refuses words that the column wouldn't hold exactly. Asked before saving,
		/* because without strict mode MariaDB would store "?" or cut the text short
		/* and call it a success. $table and $column are ours, never the caller's.
		*/
		function goat_ops_fits($pdo, $table, $column, $words, $label)
		{
			static $columns = array();

			if (!isset($columns[$table . '.' . $column]))
			{
				$q = $pdo->prepare('SELECT CHARACTER_SET_NAME AS cs, CHARACTER_OCTET_LENGTH AS max_bytes
				                      FROM information_schema.COLUMNS
				                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
				$q->execute(array($table, $column));
				$columns[$table . '.' . $column] = $q->fetch(PDO::FETCH_ASSOC);
			}

			$col = $columns[$table . '.' . $column];

			if ($col === false || !preg_match('/^[a-z0-9]+\z/', (string) $col['cs']))
				goat_ops_refuse(500, 'column', $label . ' could not be checked');

			$q = $pdo->prepare('SELECT BINARY CONVERT(CONVERT(? USING ' . $col['cs'] . ') USING utf8mb4) = BINARY ? AS same,
			                           LENGTH(CONVERT(? USING ' . $col['cs'] . ')) AS bytes');
			$q->execute(array($words, $words, $words));
			$fit = $q->fetch(PDO::FETCH_ASSOC);

			if ((int) $fit['same'] !== 1)
				goat_ops_refuse(422, 'characters', $label . ' has a character SmartStaff can\'t store');
			if ((int) $fit['bytes'] > (int) $col['max_bytes'])
				goat_ops_refuse(422, 'long', $label . ' is too long for SmartStaff');
		}

		/* Local midnight of a real YYYY-MM-DD date, or null. */
		function goat_ops_date($text)
		{
			if (!is_string($text) || !preg_match('/^(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z/', $text, $m)
			    || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))
				return null;

			return mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
		}

		/* 'done' or 'refused'. Never throws: the change itself has been settled. */
		function goat_ops_log_end($pdo, $caller, $state)
		{
			try
			{
				$q = $pdo->prepare("UPDATE goat_web_changes SET state = ?, finished_at = ?
				                     WHERE request_id = ? AND state = 'started'");
				$q->execute(array($state, date('Y-m-d H:i:s'), $caller['request']));
			}
			catch (PDOException $e)
			{
				error_log('ops-write: log row ' . $caller['request'] . ' not closed as ' . $state . ', ' . $e->getCode());
			}
		}
	}

?>
