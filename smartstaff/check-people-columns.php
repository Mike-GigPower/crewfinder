<?php
/* Checks the new last-shift, contracts and no-response lists against the ones now on a site, on that site's data.
   Prints times, counts and SAME or DIFFERENT, never an answer.
   php check-people-columns.php <docroot> <folder holding the new files> */
if (php_sapi_name() !== 'cli') exit;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$root = rtrim($argv[1], '/');
$new = rtrim($argv[2], '/');
$dir = $root . '/ajax/crew';
function goat_cohort_for_user($userID) { return 'admin'; }
function goat_user_cohort() { return 'admin'; }
function goat_can_read_all() { return true; }
function goat_acting_user_id() { return 0; }
function goat_hash_equals($a, $b) { return $a === $b; }
function goat_service_key_ok($k, $scope = 'full') { return true; }
/* Runs one endpoint inside this process: the site's own files are already loaded, so those lines are left out. */
function ask($folder, $file, $get) {
  global $dir;
  $_GET = $get;
  $src = file_get_contents($folder . '/' . $file);
  foreach (array("define('SS_NO_SMARTY', true);", "include('../../global.php');", "include('cohort.php');") as $line) {
    if (substr_count($src, $line) !== 1) exit("STOP: $file isn't laid out as expected\n");
    $src = str_replace($line, '', $src);
  }
  $src = str_replace('dirname(__FILE__)', "'" . $dir . "'", $src);
  $t = microtime(true);
  ob_start();
  eval('?>' . $src);
  $a = json_decode(ob_get_clean(), true);
  unset($a['timing_ms']);
  return array($a, round((microtime(true) - $t) * 1000));
}
define('SS_NO_SMARTY', true);
chdir($dir);
include($root . '/global.php');
include('cohort.php');
include('goat-db.php');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
if (goat_pdo() === null) exit("STOP: no database\n");
goat_pdo()->exec("SET SESSION query_cache_type = OFF");
$bad = 0;
echo 'PHP ' . PHP_VERSION . "\n";
function say($what, $ok, $more) {
  global $bad;
  if (!$ok) $bad++;
  echo str_pad($what, 34) . ($ok ? 'SAME       ' : 'DIFFERENT  ') . $more . "\n";
}
$lists = array('admin-list-contracts-bulk.php' => 'contracts', 'admin-list-noresponse-bulk.php' => 'no_response', 'admin-list-last-shift-bulk.php' => 'last_shifts');
foreach ($lists as $file => $key) {
  list($old, $ms1) = ask($dir, $file, array());
  if (empty($old['ok']) || !count($old[$key])) exit("STOP: nothing to compare in $key\n");
  list($now, $ms2) = ask($new, $file, array());
  say(str_replace('_', ' ', $key) . ', everybody', $now == $old, count($old[$key]) . ' people, old ' . $ms1 . ' ms, new ' . $ms2 . ' ms');
}
$was = $old['last_shifts'];
$active = array();
$r = mysqli_query(db::getInstance()->connection, "SELECT id FROM users WHERE usergroupID = 3 AND active = '1'");
while ($x = mysqli_fetch_row($r)) $active[(int) $x[0]] = 1;
$want = array_intersect_key($was, $active);
foreach (array('', ', again') as $again) {
  list($a, $ms) = ask($new, 'admin-list-last-shift-bulk.php', array('active' => '1'));
  say('last shifts, active crew' . $again, count($want) && isset($a['last_shifts']) && $a['last_shifts'] == $want, count($want) . ' of ' . count($active) . ' active, ' . $ms . ' ms');
}
/* One by one: five who worked lately, five who haven't for over a year. */
$year = date('Y-m-d', time() - 400 * 86400);
$lately = array();
$longago = array();
foreach ($was as $id => $shift) if ($shift['date_iso'] > $year) $lately[] = $id; else $longago[] = $id;
foreach (array('lately' => $lately, 'long ago' => $longago) as $when => $ids) {
  $good = 0;
  $slow = 0;
  $ids = array_slice($ids, 0, 5);
  foreach ($ids as $id) {
    list($one, $ms) = ask($new, 'admin-list-last-shift-bulk.php', array('user' => (string) $id));
    if (isset($one['last_shifts']) && $one['last_shifts'] == array($id => $was[$id])) $good++;
    $slow = max($slow, $ms);
  }
  say('one person, worked ' . $when, $good === count($ids), $good . ' of ' . count($ids) . ', slowest ' . $slow . ' ms');
}
echo $bad ? $bad . " DIFFERENT: stop\n" : "ALL SAME\n";
