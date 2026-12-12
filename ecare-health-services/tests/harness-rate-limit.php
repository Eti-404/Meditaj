<?php
/**
 * Stubbed harness for ECare_Rate_Limit: the public forms are limited, the
 * visitor is told how long to wait, and nothing else is touched.
 *
 * php tests/harness-rate-limit.php [plugin root] [alternative class file]
 */

define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);

$root  = rtrim($argv[1] ?? dirname(__DIR__), '/') . '/';
$class = $argv[2] ?? $root . 'includes/class-ecare-rate-limit.php';

$T = array();
function get_transient($k) { global $T; return $T[$k] ?? false; }
function set_transient($k, $v, $ttl) { global $T; $T[$k] = $v; return true; }
$HOOKS = array();
function add_action($h, $cb, $p = 10) { global $HOOKS; $HOOKS[$h][] = array($cb, $p); }
function apply_filters($h, $v) { return $v; }
function __($t, $d = null) { return $t; }
function _n($s, $p, $n, $d = null) { return 1 === $n ? $s : $p; }
$UID = 0;
function get_current_user_id() { return $GLOBALS['UID']; }
$CUR = '';
function current_action() { return $GLOBALS['CUR']; }
class Sent extends Exception { public $data; }
function wp_send_json_error($d = null) { $e = new Sent('json'); $e->data = $d; throw $e; }

require $class;

$pass = $fail = 0;
function check($n, $c, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  ok   $n\n"; } else { $fail++; echo "  FAIL $n" . ('' !== $d ? "  -> $d" : '') . "\n"; } }
/** Fire an action as admin-ajax would; returns null when the handler may run, else the JSON data. */
function ajax($action, $guest = true) {
    $GLOBALS['CUR'] = ($guest ? 'wp_ajax_nopriv_' : 'wp_ajax_') . $action;
    try { ECare_Rate_Limit::guard(); return null; } catch (Sent $e) { return $e->data; }
}
function reset_all() { global $T; $T = array(); $GLOBALS['UID'] = 0; $_SERVER = array('REMOTE_ADDR' => '103.209.10.20'); }
function expire_all() { global $T; foreach ($T as $k => $v) { $T[$k]['until'] = time() - 1; } }

reset_all();
ECare_Rate_Limit::init();

echo "\nEvery limited action is a real public action, and is guarded first\n";
$src = file_get_contents($root . 'includes/class-ecare-ajax.php') . file_get_contents($root . 'includes/class-ecare-lab-front.php');
foreach (array_keys(ECare_Rate_Limit::limits()) as $a) {
    $short = substr($a, strlen('ecare_'));
    $real = false !== strpos($src, "'" . $short . "'") || false !== strpos($src, "'wp_ajax_nopriv_" . $a . "'");
    check("$a exists in the plugin", $real);
    $g = $HOOKS['wp_ajax_nopriv_' . $a][0] ?? null; $u = $HOOKS['wp_ajax_' . $a][0] ?? null;
    check("$a guarded for guests and members at priority 1", $g && $u && 1 === $g[1] && 1 === $u[1]);
}
check('read-only actions (caregiver list, locations) are left alone', !isset($HOOKS['wp_ajax_nopriv_ecare_filter_caregivers']) && !isset($HOOKS['wp_ajax_nopriv_ecare_get_locations']));
$main = file_get_contents($root . 'ecare-health-services.php');
check('the main file loads it and starts it', false !== strpos($main, "includes/class-ecare-rate-limit.php") && false !== strpos($main, 'ECare_Rate_Limit::init();'));

echo "\nA guest booking a caregiver: 5 per 10 minutes\n";
reset_all();
$ok = 0; for ($i = 0; $i < 5; $i++) { if (null === ajax('ecare_submit_caregiver_booking')) $ok++; }
check('five go through', 5 === $ok, "$ok");
$r = ajax('ecare_submit_caregiver_booking');
check('the sixth is stopped', is_array($r) && 'rate_limited' === $r['code']);
check('with a message the form\'s alert(response.data.message) shows', is_array($r) && false !== strpos($r['message'], 'minutes'), $r['message'] ?? '');
check('and the wait in seconds', is_array($r) && $r['retry_after'] > 0 && $r['retry_after'] <= 600);
check('an ambulance request has its own count', null === ajax('ecare_submit_ambulance_request'));
$_SERVER['REMOTE_ADDR'] = '118.179.4.4';
check('another guest is not affected', null === ajax('ecare_submit_caregiver_booking'));
$_SERVER = array('REMOTE_ADDR' => '103.209.10.20', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9', 'HTTP_X_REAL_IP' => '8.8.8.8');
check('a forged forwarded header does not buy a fresh count', is_array(ajax('ecare_submit_caregiver_booking')));
$before = array_map(function ($v) { return $v['until']; }, $T);
sleep(1);
for ($i = 0; $i < 30; $i++) { ajax('ecare_submit_caregiver_booking'); }
check('hammering while stopped does not push the window end out', $before === array_map(function ($v) { return $v['until']; }, $T));
expire_all();
check('free again once the window ends, however much it was hammered', null === ajax('ecare_submit_caregiver_booking'));

echo "\nSigned-in visitors count by account\n";
reset_all(); $GLOBALS['UID'] = 12;
for ($i = 0; $i < 5; $i++) { ajax('ecare_submit_ambulance_request', false); }
check('the sixth from the account is stopped', is_array(ajax('ecare_submit_ambulance_request', false)));
$GLOBALS['UID'] = 13;
check('another account behind the same address is not', null === ajax('ecare_submit_ambulance_request', false));

echo "\nProvider registration: 5 per hour\n";
reset_all();
for ($i = 0; $i < 5; $i++) { ajax('ecare_submit_caregiver_registration'); }
$r = ajax('ecare_submit_caregiver_registration');
check('the sixth waits up to an hour', is_array($r) && $r['retry_after'] > 600 && $r['retry_after'] <= 3600, json_encode($r));

echo "\nLab cart: room for a real shopper\n";
reset_all();
$ok = 0; for ($i = 0; $i < 60; $i++) { if (null === ajax('ecare_lab_cart_add')) $ok++; }
check('sixty adds in ten minutes are fine', 60 === $ok);
check('the sixty-first is stopped', is_array(ajax('ecare_lab_cart_add')));

echo "\nIPv6 counts by /64\n";
reset_all();
$_SERVER['REMOTE_ADDR'] = '2404:1c40:aa:bb::1';
for ($i = 0; $i < 5; $i++) { ajax('ecare_submit_caregiver_booking'); }
$_SERVER['REMOTE_ADDR'] = '2404:1c40:aa:bb:1:2:3:4';
check('a new address in the same /64 is still stopped', is_array(ajax('ecare_submit_caregiver_booking')));
$_SERVER['REMOTE_ADDR'] = '2404:1c40:aa:bc::1';
check('the next /64 is not', null === ajax('ecare_submit_caregiver_booking'));

echo "\nAn action not in the list is never stopped\n";
reset_all();
$ok = true; for ($i = 0; $i < 200; $i++) { if (null !== ajax('ecare_filter_caregivers')) { $ok = false; break; } }
check('200 caregiver searches pass', $ok);

echo "\n$pass/" . ($pass + $fail) . " passed\n";
exit($fail ? 1 : 0);
