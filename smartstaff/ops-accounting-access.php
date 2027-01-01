<?php

	/*
	/* Who may use Accounting, for the web GOAT's Access page. Read ops-write-lib.php and
	/* accounting-access-lib.php first. GOAT 27 project doc: DESIGN-web-access.
	/*
	/* OWNERS ONLY, and only for other people: the rules of set-accounting-access.php, which the
	/* desktop uses, on the same table. Owners are in code and can't be changed from here.
	/*
	/* POST {"list":true}
	/*   200 {"ok":true,"owner":bool,"owners":[id],"grants":[{"id","user_id","area","until"}]}
	/*   owner: whether the person asking is one. If not, both lists are empty. Live grants only.
	/*
	/* POST {"user_id","area","give":true,"until":"YYYY-MM-DD"|null,"seen":id|null}
	/* POST {"user_id","area","give":false,"until":null,"seen":id}
	/*   seen is the grant the person was looking at. 200 {"ok":true,"saved":true}
	/*
	/* Refused, nothing changed: {"saved":false,"code":...,"error":...}
	/*   403 owner (the person asking isn't one)   422 self | their_owner | admin | until
	/*   409 changed | busy
	/* 500 without "saved": it may have been. The SAME request again is safe.
	/*
	/* PHP 5.6 -- array(), no ??, no short arrays.
	*/

	define('SS_NO_SMARTY', true);
	include('../../global.php');
	include('cohort.php');
	include_once('goat-db.php');
	include_once('ops-write-lib.php');
	include_once('accounting-access-lib.php');

	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$caller = goat_ops_write_caller();
	$body   = goat_ops_body();
	$owner  = goat_accounting_is_owner($caller['user']);
	$today  = goat_accounting_today();
	$pdo    = goat_pdo();

	if ($pdo === null)
		goat_ops_refuse(503, 'database', 'SmartStaff\'s database did not answer');

	$live = 'revoked_at IS NULL AND (expires_on IS NULL OR expires_on >= ?)';

	if ($body === array('list' => true))
	{
		$grants = array();

		if ($owner)
		{
			try
			{
				$q = $pdo->prepare('SELECT id, user_id, area, expires_on FROM goat_accounting_access WHERE ' . $live . ' ORDER BY id');
				$q->execute(array($today));

				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r)
					$grants[] = array('id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'area' => $r['area'], 'until' => $r['expires_on']);
			}
			catch (PDOException $e)
			{
				error_log('ops-accounting-access: list, ' . $e->getCode());
				goat_ops_refuse(503, 'database', 'The list could not be read');
			}
		}

		die(json_encode(array('ok' => true, 'owner' => $owner, 'owners' => $owner ? goat_accounting_owners() : array(), 'grants' => $grants)));
	}

	$keys = array_keys($body);
	sort($keys);
	$isID = function ($v) { return is_int($v) && $v > 0; };

	if ($keys !== array('area', 'give', 'seen', 'until', 'user_id') || !$isID($body['user_id']) || !is_bool($body['give'])
	    || !in_array($body['area'], goat_accounting_area_names(), true)
	    || !($body['until'] === null || (is_string($body['until']) && preg_match('/^(\d{4})-(\d\d)-(\d\d)\z/', $body['until'], $d) && checkdate((int) $d[2], (int) $d[3], (int) $d[1])))
	    || !($body['seen'] === null || $isID($body['seen'])) || (!$body['give'] && ($body['seen'] === null || $body['until'] !== null)))
		goat_ops_refuse(400, 'body', 'Wrong fields');

	$user = $body['user_id'];
	$give = $body['give'];

	if (!$owner)
		goat_ops_refuse(403, 'owner', 'Only an owner can change access');

	ksort($body);
	$after = json_encode($body);
	$seen  = null;

	try
	{
		$seen = goat_ops_seen($pdo, $caller, 'accounting.access', $user, $after);

		if ($seen !== null && $seen['state'] === 'done')
			die('{"ok":true,"saved":true,"repeat":true}');

		/* None of these can have changed anything on an earlier try, so each is certain. */
		if ($user === $caller['user'])
			goat_ops_refuse(422, 'self', 'You cannot change your own access');
		if (goat_accounting_is_owner($user))
			goat_ops_refuse(422, 'their_owner', 'That person is an owner and has every area');
		if ($give && goat_cohort_for_user($user) !== 'admin')
			goat_ops_refuse(422, 'admin', 'Accounting can only be given to an admin account');
		if ($give && $body['until'] !== null && $body['until'] < $today)
			goat_ops_refuse(422, 'until', 'That end date has passed');

		$q = $pdo->prepare('SELECT GET_LOCK(?, 15)');
		$q->execute(array('goat_accounting_access'));

		if ((string) $q->fetchColumn() !== '1')
			goat_ops_refuse(409, 'busy', 'Somebody else is changing this');

		if ($seen === null)
			goat_ops_log_start($pdo, $caller, 'accounting.access', $user, '', $after);
	}
	catch (PDOException $e)
	{
		error_log('ops-accounting-access: before saving, ' . $e->getCode());
		goat_ops_refuse(503, 'database', 'SmartStaff could not check or log this');
	}

	/*
	/* The change and the log's "done" are saved together or not at all. So an earlier try that
	/* isn't "done" changed nothing, and can simply be made again.
	*/
	try
	{
		$pdo->beginTransaction();

		$q = $pdo->prepare('SELECT id FROM goat_accounting_access WHERE user_id = ? AND area = ? AND ' . $live . ' ORDER BY id DESC FOR UPDATE');
		$q->execute(array($user, $body['area'], $today));
		$now = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));

		if ((count($now) ? $now[0] : null) !== $body['seen'])
		{
			$pdo->rollBack();
			goat_ops_log_end($pdo, $caller, 'refused');
			goat_ops_refuse(409, 'changed', 'Somebody has changed this since');
		}

		/* All of them: there should only ever be one. */
		$q = $pdo->prepare('UPDATE goat_accounting_access SET revoked_by = ?, revoked_at = ? WHERE user_id = ? AND area = ? AND ' . $live);
		$q->execute(array($caller['user'], date('Y-m-d H:i:s'), $user, $body['area'], $today));

		if ($give)
		{
			$q = $pdo->prepare('INSERT INTO goat_accounting_access (user_id, area, granted_by, granted_at, expires_on, note) VALUES (?, ?, ?, ?, ?, ?)');
			$q->execute(array($user, $body['area'], $caller['user'], date('Y-m-d H:i:s'), $body['until'], 'From the web GOAT'));
		}

		$q = $pdo->prepare("UPDATE goat_web_changes SET state = 'done', finished_at = ? WHERE request_id = ?");
		$q->execute(array(date('Y-m-d H:i:s'), $caller['request']));
		$pdo->commit();
	}
	catch (PDOException $e)
	{
		error_log('ops-accounting-access: saving, ' . $e->getCode());
		goat_ops_unknown('SmartStaff stopped while changing access');
	}

	echo '{"ok":true,"saved":true}';

?>
