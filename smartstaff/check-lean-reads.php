<?php
/* Checks the new get-crew-offer-stats.php and list-crew-bulk.php against the ones now on a site, on that site's data.
   Prints times, counts and SAME or DIFFERENT, never an answer.
   php check-lean-reads.php <docroot> <folder holding the new files> */
if (php_sapi_name() !== 'cli') exit;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$root = rtrim($argv[1], '/');
$dir = $root . '/ajax/crew';
function goat_cohort_for_user($userID) { return 'admin'; }
function goat_user_cohort() { return 'admin'; }
function goat_can_read_all() { return true; }
function goat_acting_user_id() { return 0; }
function goat_hash_equals($a, $b) { return $a === $b; }
function goat_service_key_ok($k, $scope = 'full') { return true; }
/* Runs one endpoint inside this process: the site's own files are already loaded, so those lines are left out. */
function ask($folder, $file, $params) {
  global $dir;
  $_GET = array();
  parse_str($params, $_GET);
  $src = file_get_contents($folder . '/' . $file);
  foreach (array("define('SS_NO_SMARTY', true);", "include('../../global.php');", "include('cohort.php');") as $line) {
    if (substr_count($src, $line) !== 1) exit("STOP: $file isn't laid out as expected\n");
    $src = str_replace($line, '', $src);
  }
  $src = str_replace('dirname(__FILE__)', "'" . $dir . "'", $src);
  $t = microtime(true);
  ob_start();
  eval('?>' . $src);
  $out = ob_get_clean();
  return array(json_decode($out, true), round((microtime(true) - $t) * 1000));
}
function by_user($a) {
  $m = array();
  foreach ($a['crew'] as $c) $m[$c['user_id']] = $c;
  return $m;
}
$new = rtrim($argv[2], '/');
define('SS_NO_SMARTY', true);
chdir($dir);
include($root . '/global.php');
include('cohort.php');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$db = db::getInstance()->connection;
mysqli_query($db, "SET SESSION query_cache_type = OFF");
$W = 'start=' . date('Y-m-d', time() - 90 * 86400) . '&end=' . date('Y-m-d');
$bad = 0;
echo 'PHP ' . PHP_VERSION . "\n";
function say($what, $ok, $more) {
  global $bad;
  if (!$ok) $bad++;
  echo str_pad($what, 44) . ($ok ? 'SAME       ' : 'DIFFERENT  ') . $more . "\n";
}
list($full, $ms1) = ask($dir, 'get-crew-offer-stats.php', $W);
if (!isset($full['crew']) || !count($full['crew'])) exit("STOP: no 90-day records to compare\n");
list($all, $ms2) = ask($new, 'get-crew-offer-stats.php', $W);
say('records, everybody', isset($all['crew']) && $all['crew'] == $full['crew'], count($full['crew']) . ' people, old ' . $ms1 . ' ms, new ' . $ms2 . ' ms');
$was = by_user($full);
$r = mysqli_query($db, "SELECT m.callID, COUNT(*) AS n FROM call_crew_map m JOIN calls c ON c.id = m.callID WHERE c.start_date > " . (time() - 60 * 86400) . " GROUP BY m.callID ORDER BY n DESC LIMIT 4");
$people = array();
while ($x = mysqli_fetch_row($r)) {
  $want = array();
  $q = mysqli_query($db, "SELECT DISTINCT userID FROM call_crew_map WHERE callID = " . (int) $x[0]);
  while ($y = mysqli_fetch_row($q)) {
    $people[(int) $y[0]] = 1;
    if (isset($was[(int) $y[0]])) $want[(int) $y[0]] = $was[(int) $y[0]];
  }
  list($a, $ms) = ask($new, 'get-crew-offer-stats.php', $W . '&call=' . $x[0]);
  $got = isset($a['crew']) ? by_user($a) : null;
  say('records, call ' . $x[0], $got !== null && count($got) && $got == $want, count($want) . ' people, ' . $ms . ' ms');
}
$ids = array_slice(array_keys($people), 0, 100);
$want = array_intersect_key($was, array_flip($ids));
list($a, $ms) = ask($new, 'get-crew-offer-stats.php', $W . '&users=' . implode(',', $ids));
$got = isset($a['crew']) ? by_user($a) : null;
say('records, ' . count($ids) . ' people by id', $got !== null && $got == $want, count($want) . ' people, ' . $ms . ' ms');
list($old, $ms1) = ask($dir, 'list-crew-bulk.php', '');
if (!isset($old['crew']) || !count($old['crew'])) exit("STOP: no roster to compare\n");
list($now, $ms2) = ask($new, 'list-crew-bulk.php', '');
/* stats_ok is new, and says whether the late and no-show query worked. */
$flag = isset($now['stats_ok']) && $now['stats_ok'] === true;
unset($now['stats_ok'], $old['stats_ok']);
say('roster, as the desktop asks for it', $now == $old, count($old['crew']) . ' people, old ' . $ms1 . ' ms, new ' . $ms2 . ' ms');
list($gone) = ask($new, 'list-crew-bulk.php', 'active=0');
$out = array();
foreach ($gone['crew'] as $c) if ($c['active'] != '1') $out[] = $c;
say('stats_ok is set', $flag, '');
foreach (array_merge(array_slice($old['crew'], 0, 3), array_slice($out, 0, 2)) as $i => $c) {
  list($one, $ms) = ask($new, 'list-crew-bulk.php', 'user=' . $c['id']);
  say('one person, ' . ($c['active'] == '1' ? 'active' : 'inactive') . ' ' . ($i + 1), isset($one['crew']) && $one['crew'] == array($c), $ms . ' ms');
}
list($lean, $ms) = ask($new, 'list-crew-bulk.php', 'stats=0');
unset($lean['stats_ok']);
foreach ($old['crew'] as $i => $c) $old['crew'][$i]['stats'] = null;
say('roster without lateness figures', $lean == $old, $ms . ' ms');
echo $bad ? $bad . " DIFFERENT: stop\n" : "ALL SAME\n";
