<?php
/** Parser, caching and settings tests. No Nagios XI or network needed: php tests/run.php */
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
    if (error_reporting() & $no) { throw new ErrorException($msg, 0, $no, $file, $line); }
});

$tmp = sys_get_temp_dir() . '/dashlet-tests-' . getmypid();
mkdir($tmp);
register_shutdown_function(function () use ($tmp) {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $f) { $f->isDir() ? rmdir($f) : unlink($f); }
    rmdir($tmp);
});

// The dashlets include files from the XI folders around them, so run them inside a stub of XI.
require __DIR__ . '/stub/build.php';
require __DIR__ . '/stub/xi.php';
stub_build($tmp . '/xi');
foreach (glob($tmp . '/xi/nagiosxi/includes/dashlets/*-dashlet/*-dashlet.inc.php') as $file) {
    require $file;
}

$failures = 0;
function check($what, $actual, $expected)
{
    global $failures;
    $ok = $actual === $expected;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $failures++;
        echo '     got ' . json_encode($actual) . "\n     expected " . json_encode($expected) . "\n";
    }
}
function message($fn)
{
    try { $fn(); } catch (ErrorException $e) { throw $e; } catch (Exception $e) { return $e->getMessage(); }
    return null;
}
$levels = function ($incidents) { return array_map(function ($i) { return $i['level']; }, $incidents); };

/* ---- CryptoDash: prices ---- */
$now = 1800000000;
$coinbase = array();
$kraken = array();
for ($t = $now - 90000; $t < $now; $t += 900) {
    $price = $t < $now - 85000 ? 100 : 110;
    array_unshift($coinbase, array($t, 1, 999, 5, $price, 7));                       // newest first
    $kraken[] = array($t, '5', '999', '1', (string) $price, '6', '7', 3);            // oldest first, strings
}
$coinbase = json_encode($coinbase);
$kraken = json_encode(array('error' => array(), 'result' => array('last' => 5, 'XXBTZUSD' => $kraken)));

check('coins are cleaned', cryptodash_parse_coins(' btc,ETH,btc,../x,'), array('BTC', 'ETH'));
check('both sources read alike', cryptodash_parse_coinbase($coinbase, 900, $now), cryptodash_parse_kraken($kraken, 15, $now));
check('kraken error is no data', cryptodash_parse_kraken('{"error":["EQuery:Unknown"]}', 15, $now), null);
check('coinbase error is no data', cryptodash_parse_coinbase('{"message":"NotFound"}', 900, $now), null);

$config = array('proxy' => '', 'cache_dir' => $tmp . '/crypto');
$asked = array();
$make = function ($answers) use (&$asked) {
    return function ($urls) use ($answers, &$asked) {
        $out = array();
        foreach ($urls as $key => $url) {
            $asked[] = $url;
            $source = strpos($url, 'kraken') ? 'kraken' : 'coinbase';
            $out[$key] = isset($answers[$source]) ? array('body' => $answers[$source], 'error' => '') : array('body' => '', 'error' => 'HTTP 500');
        }
        return $out;
    };
};
$s = cryptodash_series(array('BTC'), '24h', $config, $make(array('kraken' => $kraken)), $now);
check('falls back to Kraken', array($s['BTC']['source'], $s['BTC']['stale']), array('Kraken', false));
check('uses the Kraken code for BTC', strpos($asked[1], 'pair=XBTUSD&') !== false, true);
$q = cryptodash_quote($s['BTC'], $now);
check('price and 24h change', array($q['price'], round($q['change'], 6)), array(110.0, 10.0));

$asked = array();
cryptodash_series(array('BTC'), '24h', $config, $make(array()), $now + 10);
check('fresh cache is not refetched', $asked, array());
$s = cryptodash_series(array('BTC'), '24h', $config, $make(array()), $now + 300);
check('old copy is marked stale', $s['BTC']['stale'], true);
$asked = array();
$s = cryptodash_series(array('BTC'), '24h', $config, $make(array('coinbase' => $coinbase)), $now + 310);
check('a failure is not retried at once', array($asked, $s['BTC']['stale']), array(array(), true));
$s = cryptodash_series(array('ETH'), '24h', $config, $make(array('coinbase' => $coinbase)), $now + 90000);
check('a halted market is not shown as current', isset($s['ETH']['error']), true);

/* ---- CryptoDash: alerts ---- */
$row = array('host_name' => 'web1', 'service_description' => 'HTTP', 'last_state_change' => '2026-12-01 10:00:00', 'output' => 'down', 'problem_acknowledged' => '1');
$rows = cryptodash_parse_services(json_encode(array('recordcount' => 1, 'servicestatus' => $row)));
check('a lone object is one alert', array(count($rows), $rows[0]['host'], $rows[0]['handled']), array(1, 'web1', true));
$old = cryptodash_parse_services(json_encode(array('servicestatuslist' => array('servicestatus' => array(array('host_name' => 'a', 'name' => 'b', 'status_text' => 'c'))))));
check('older field names work', array($old[0]['host'], $old[0]['service'], $old[0]['output']), array('a', 'b', 'c'));
check('no records is no alerts', cryptodash_parse_services('{"recordcount":0}'), array());
check('a bad key is an error, not zero alerts', message(function () { cryptodash_parse_services('{"error":"Invalid API Key"}'); }), 'XI API: Invalid API Key');
check('a login page is an error', message(function () { cryptodash_parse_services('<html>'); }) !== null, true);
check('an unknown shape is an error', message(function () { cryptodash_parse_services('{"hello":1}'); }) !== null, true);
$xi = array('xi_api_key' => 'SECRET', 'xi_api_url' => 'http://xi/api', 'xi_verify_tls' => true);
$fail = function ($urls) { return array_map(function () { return array('body' => '', 'error' => 'HTTP 500'); }, $urls); };
check('errors never contain the key', strpos(message(function () use ($xi, $fail) { cryptodash_alerts($xi, false, $fail); }), 'SECRET'), false);
$good = function ($urls) use ($row) {
    return array_map(function () use ($row) { return array('body' => json_encode(array('servicestatus' => array($row))), 'error' => ''); }, $urls);
};
$a = cryptodash_alerts($xi, true, $good);
check('handled alerts can be hidden', array($a['critical']['count'], $a['critical']['hidden']), array(0, 1));

/* ---- Cloud Status: parsers ---- */
$aws = array(array(
    'date' => '1799990000', 'arn' => 'arn:aws:health:us-east-1::event/EC2/x', 'region_name' => 'N. Virginia', 'status' => '3', 'service_name' => 'Amazon EC2', 'summary' => 'Increased errors',
    'event_log' => array(
        array('message' => 'We are <b>investigating</b>', 'status' => 1, 'timestamp' => 1),
        array('message' => 'Identified', 'status' => 3, 'timestamp' => 2)),
), array('date' => '1', 'status' => '1', 'summary' => '[RESOLVED] Old'));
$utf16 = "\xFE\xFF" . iconv('UTF-8', 'UTF-16BE', json_encode($aws));
$r = cloudstatus_parse_aws($utf16, 'https://p/');
check('aws utf-16, resolved left out', array(count($r), $r[0]['level'], $r[0]['scope'], $r[0]['update']), array(1, 'outage', 'Amazon EC2, N. Virginia', 'Identified'));
check('aws regions can be limited', array(
    count(cloudstatus_in_regions($r, array())), count(cloudstatus_in_regions($r, array('us-east-1'))), count(cloudstatus_in_regions($r, array('eu-west-1')))), array(1, 1, 0));
check('region list is cleaned', cloudstatus_parse_regions("us-east-1, EU-West-1;x<b>,us-gov-west-1"), array('us-east-1', 'eu-west-1', 'us-gov-west-1'));
check('aws empty list is healthy', cloudstatus_parse_aws("\xFE\xFF\x00[\x00]", ''), array());
check('aws unknown shape is an error', message(function () { cloudstatus_parse_aws('{"a":1}', ''); }) !== null, true);

$google = json_encode(array(
    array('begin' => '2026-12-29T10:00:00+00:00', 'external_desc' => 'Broken', 'status_impact' => 'SERVICE_OUTAGE', 'uri' => 'incidents/abc',
        'affected_products' => array(array('title' => 'Compute')), 'most_recent_update' => array('status' => 'SERVICE_OUTAGE', 'text' => '**Hi**')),
    array('begin' => '2026-12-01T10:00:00+00:00', 'end' => '2026-12-01T11:00:00+00:00', 'status_impact' => 'SERVICE_OUTAGE')));
$r = cloudstatus_parse_google($google, 'https://g/');
check('google keeps only open incidents', array(count($r), $r[0]['level'], $r[0]['url'], $r[0]['scope']), array(1, 'outage', 'https://g/incidents/abc', 'Compute'));

$rss = '<?xml version="1.0"?><rss><channel><title>x</title>%s</channel></rss>';
check('azure empty feed is healthy', cloudstatus_parse_azure(sprintf($rss, ''), ''), array());
$r = cloudstatus_parse_azure(sprintf($rss, '<item><title>Down</title><link>javascript:alert(1)</link><description>&lt;p&gt;a&lt;/p&gt;</description></item>'), 'https://az/');
check('azure item, unsafe link replaced', array($r[0]['level'], $r[0]['url'], $r[0]['update']), array('outage', 'https://az/', 'a'));
check('azure html page is an error', message(function () { cloudstatus_parse_azure('<html><body>x</body></html>', ''); }) !== null, true);

$page = function ($indicator, $incidents) { return json_encode(array('status' => array('indicator' => $indicator, 'description' => 'D'), 'incidents' => $incidents)); };
check('statuspage: minor alone is quiet', cloudstatus_parse_statuspage($page('minor', array()), ''), array());
check('statuspage: minor counts without an incident list', $levels(cloudstatus_parse_statuspage('{"status":{"indicator":"minor"}}', '')), array('degraded'));
check('statuspage: critical alone is an outage', $levels(cloudstatus_parse_statuspage($page('critical', array()), '')), array('outage'));
check('statuspage: impacts map to levels', $levels(cloudstatus_parse_statuspage($page('minor', array(
    array('name' => 'a', 'impact' => 'minor', 'status' => 'investigating'),
    array('name' => 'b', 'impact' => 'major', 'status' => 'identified'),
    array('name' => 'c', 'impact' => 'none', 'status' => 'monitoring'),
    array('name' => 'd', 'impact' => 'major', 'status' => 'resolved'))), '')), array('degraded', 'outage', 'info'));

/* ---- Cloud Status: failures ---- */
$config = array('proxy' => '', 'cache_dir' => $tmp . '/cloud');
$ok = function ($urls) use ($google) { return array_map(function () use ($google) { return array('body' => $google, 'error' => ''); }, $urls); };
$html = function ($urls) { return array_map(function () { return array('body' => '<html>', 'error' => ''); }, $urls); };
$p = cloudstatus_collect(array('gcp'), $config, $fail, $now);
check('unreachable from the start is unknown', $p[0]['level'], 'unknown');
$p = cloudstatus_collect(array('gcp'), $config, $ok, $now + 60);
check('then reads normally', array($p[0]['level'], $p[0]['stale']), array('outage', false));
$p = cloudstatus_collect(array('gcp'), $config, $html, $now + 300);
check('keeps the last answer for a while', array($p[0]['level'], $p[0]['stale']), array('outage', true));
$p = cloudstatus_collect(array('gcp'), $config, $html, $now + 1200);
check('then becomes unknown, not ok', array($p[0]['level'], $p[0]['incidents']), array('unknown', array()));

/* ---- NagVis Map, settings, and every dashlet mode ---- */
$maps = $tmp . '/maps';
mkdir($maps);
file_put_contents($maps . '/dc1.cfg', "define global {\nobject_id=0\nalias=Data <Centre> 1\n}\ndefine host {\nalias=no\n}\n");
file_put_contents($maps . '/plain.cfg', "define global {\n}\n");
file_put_contents($maps . '/bad name.cfg', '');
file_put_contents($maps . '/notes.txt', '');
check('maps are listed with titles', nagvismap_list($maps), array('dc1' => 'Data <Centre> 1', 'plain' => 'plain'));
check('an unreadable folder is not an empty one', nagvismap_list($maps . '/none'), null);
check('a map name cannot break out', nagvismap_settings(array('map' => "x' onload='1")), array('map' => '', 'zoom' => 'fill', 'header' => '0', 'hover' => '1'));
check('nagvis address', nagvismap_url(array('nagvis_url' => '/nagvis/'), nagvismap_settings(array('map' => 'dc1'))),
    '/nagvis/frontend/nagvis-js/index.php?mod=Map&act=view&show=dc1&header_menu=0&hover_menu=1&zoom=fill');
check('bad settings fall back', cryptodash_settings(array('coins' => 'zzz', 'range' => '<x>')),
    array('coins' => array('BTC', 'ETH', 'SOL', 'DOGE'), 'range' => '30d', 'alerts' => 'all', 'theme' => 'dark'));
foreach (array('cryptodash', 'cloudstatus', 'nagvismap') as $d) {
    foreach (array(DASHLET_MODE_GETCONFIGHTML, DASHLET_MODE_INBOARD, DASHLET_MODE_OUTBOARD, DASHLET_MODE_PREVIEW) as $mode) {
        $html = call_user_func($d . '_dashlet_func', $mode, "a'b", array('map' => 'datacentre'));
        check("$d renders in mode $mode", $html !== '' && strpos($html, "a'b") === false, true);
    }
}

foreach (array('cryptodash', 'cloudstatus', 'nagvismap') as $d) {
    preg_match_all("/ id='([^']*)' name='([^']*)'/", call_user_func($d . '_dashlet_func', DASHLET_MODE_GETCONFIGHTML), $m);
    check("$d settings: every id equals its name", $m[1] && $m[1] === $m[2], true);
}
$html = nagvismap_dashlet_func(DASHLET_MODE_INBOARD, 'x', array('other' => 'secret'));
check('missing map offers a picker', array(strpos($html, "value='datacentre'") !== false, strpos($html, 'fields: other') !== false, strpos($html, 'secret')), array(true, true, false));
check('settings may arrive as an object', nagvismap_settings((object) array('map' => 'dc1'))['map'], 'dc1');

echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
