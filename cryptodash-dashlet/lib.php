<?php
/**
 * CryptoDash data functions: prices, XI alerts, caching.
 * No Nagios XI code is needed here, so tests/run.php can load it directly.
 * Kept to PHP 5.4 syntax because older XI releases still ship it.
 */

/** Coins offered in the settings. 'kraken' is needed only where the code differs. */
function cryptodash_coins()
{
    return array(
        'BTC'  => array('name' => 'Bitcoin', 'kraken' => 'XBT'),
        'ETH'  => array('name' => 'Ethereum'),
        'SOL'  => array('name' => 'Solana'),
        'XRP'  => array('name' => 'XRP'),
        'DOGE' => array('name' => 'Dogecoin', 'kraken' => 'XDG'),
        'ADA'  => array('name' => 'Cardano'),
        'LTC'  => array('name' => 'Litecoin'),
        'LINK' => array('name' => 'Chainlink'),
        'AVAX' => array('name' => 'Avalanche'),
        'DOT'  => array('name' => 'Polkadot'),
        'BCH'  => array('name' => 'Bitcoin Cash'),
        'XLM'  => array('name' => 'Stellar'),
    );
}

/** span and coinbase candle size in seconds, kraken candle size in minutes, cache ttl in seconds. */
function cryptodash_ranges()
{
    return array(
        '24h' => array('span' => 86400,   'coinbase' => 900,   'kraken' => 15,   'ttl' => 55),
        '7d'  => array('span' => 604800,  'coinbase' => 3600,  'kraken' => 60,   'ttl' => 300),
        '30d' => array('span' => 2592000, 'coinbase' => 21600, 'kraken' => 240,  'ttl' => 600),
        '90d' => array('span' => 7776000, 'coinbase' => 86400, 'kraken' => 1440, 'ttl' => 1800),
    );
}

/** "btc, ETH,nope" -> array('BTC','ETH'). Unknown symbols are dropped. */
function cryptodash_parse_coins($value)
{
    $known = cryptodash_coins();
    $out = array();
    foreach (explode(',', strtoupper((string) $value)) as $sym) {
        $sym = trim($sym);
        if (isset($known[$sym]) && !in_array($sym, $out, true)) {
            $out[] = $sym;
        }
    }
    return $out;
}

function cryptodash_config($dir)
{
    $config = array(
        'xi_api_key' => '', 'xi_api_url' => 'http://localhost/nagiosxi/api/v1/objects',
        'xi_verify_tls' => true, 'proxy' => '', 'cache_dir' => '',
    );
    if (is_file($dir . '/config.php')) {
        $own = include $dir . '/config.php';
        if (is_array($own)) {
            $config = array_merge($config, $own);
        }
    }
    return $config;
}

/* ---------------------------------------------------------------- HTTP */

/** Fetches several URLs at once: key => url in, key => array(body, error) out. */
function cryptodash_http($urls, $opts = array())
{
    $multi = curl_multi_init();
    $handles = array();
    foreach ($urls as $key => $url) {
        $ch = curl_init($url);
        $set = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => isset($opts['timeout']) ? $opts['timeout'] : 10,
            CURLOPT_USERAGENT      => 'NagiosXI-CryptoDash/2.0',
            CURLOPT_ENCODING       => '',
        );
        if (!empty($opts['proxy'])) {
            $set[CURLOPT_PROXY] = $opts['proxy'];
        }
        if (isset($opts['verify_tls']) && !$opts['verify_tls']) {
            $set[CURLOPT_SSL_VERIFYPEER] = false;
            $set[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $set);
        curl_multi_add_handle($multi, $ch);
        $handles[$key] = $ch;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running && curl_multi_select($multi, 1.0) === -1) {
            usleep(50000);
        }
    } while ($running && $status <= CURLM_OK);

    // With the multi interface, transfer errors arrive only through info_read.
    $failed = array();
    while ($info = curl_multi_info_read($multi)) {
        if ($info['result'] !== CURLE_OK) {
            foreach ($handles as $key => $ch) {
                if ($ch === $info['handle']) {
                    $failed[$key] = curl_error($ch) !== '' ? curl_error($ch) : 'connection failed';
                }
            }
        }
    }

    $out = array();
    foreach ($handles as $key => $ch) {
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = isset($failed[$key]) ? $failed[$key] : '';
        if ($error === '' && ($code < 200 || $code >= 300)) {
            $error = 'HTTP ' . $code;
        }
        $out[$key] = array('body' => (string) curl_multi_getcontent($ch), 'error' => $error);
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    return $out;
}

/* --------------------------------------------------------------- cache */

function cryptodash_cache_file($config, $key)
{
    $dir = $config['cache_dir'];
    if ($dir === '') {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : 'x';
        $dir = sys_get_temp_dir() . '/cryptodash-' . $uid;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    // Do not trust a folder another local user made in the shared temp dir.
    if (function_exists('posix_geteuid') && $config['cache_dir'] === '' && fileowner($dir) !== posix_geteuid()) {
        return null;
    }
    return $dir . '/' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $key) . '.json';
}

function cryptodash_cache_get($config, $key)
{
    $file = cryptodash_cache_file($config, $key);
    $data = ($file && is_file($file)) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) ? $data : array();
}

function cryptodash_cache_put($config, $key, $data)
{
    $file = cryptodash_cache_file($config, $key);
    if (!$file) {
        return;
    }
    // Write then rename, so another request never reads half a file.
    $tmp = $file . '.' . getmypid() . '.' . mt_rand();
    if (@file_put_contents($tmp, json_encode($data)) !== false) {
        @rename($tmp, $file);
    }
}

/* -------------------------------------------------------------- prices */

/** Coinbase candle: [start, low, high, open, close, volume]. Returns [[time, close], ...] or null. */
function cryptodash_parse_coinbase($body, $seconds, $now)
{
    $rows = json_decode($body, true);
    if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
        return null;
    }
    return cryptodash_points($rows, $seconds, $now);
}

/** Kraken candle: [start, open, high, low, close, vwap, volume, count]. */
function cryptodash_parse_kraken($body, $minutes, $now)
{
    $json = json_decode($body, true);
    if (!is_array($json) || !empty($json['error']) || empty($json['result']) || !is_array($json['result'])) {
        return null;
    }
    foreach ($json['result'] as $rows) {
        if (is_array($rows) && $rows) {
            return cryptodash_points($rows, $minutes * 60, $now);
        }
    }
    return null;
}

/** Both sources hold the close in column 4. A close belongs to the end of its candle. */
function cryptodash_points($rows, $seconds, $now)
{
    $points = array();
    foreach ($rows as $row) {
        if (is_array($row) && isset($row[0], $row[4]) && is_numeric($row[4]) && $row[4] > 0) {
            $time = min((int) $row[0] + $seconds, $now);
            $points[$time] = array($time, (float) $row[4]);
        }
    }
    ksort($points);
    return $points ? array_values($points) : null;
}

/**
 * Price series for some coins: cache, then Coinbase, then Kraken, then an old
 * cached copy marked stale. $fetch is replaceable for tests.
 */
function cryptodash_series($coins, $range, $config, $fetch = 'cryptodash_http', $now = null)
{
    $now = $now === null ? time() : $now;
    $ranges = cryptodash_ranges();
    $spec = $ranges[$range];
    $known = cryptodash_coins();
    $opts = array('proxy' => $config['proxy']);
    $out = array();
    $cached = array();
    $need = array();

    foreach ($coins as $coin) {
        $c = cryptodash_cache_get($config, $coin . '_' . $range);
        $cached[$coin] = $c;
        if (isset($c['at']) && $now - $c['at'] < $spec['ttl']) {
            $out[$coin] = $c;
        } elseif (!(isset($c['failed']) && $now - $c['failed'] < 30)) {
            $need[] = $coin;    // a recent failure is not retried by every viewer
        }
    }

    foreach (array('Coinbase', 'Kraken') as $source) {
        $urls = array();
        foreach ($need as $coin) {
            if (isset($out[$coin])) {
                continue;
            }
            $kraken = isset($known[$coin]['kraken']) ? $known[$coin]['kraken'] : $coin;
            $urls[$coin] = $source === 'Coinbase'
                ? 'https://api.exchange.coinbase.com/products/' . $coin . '-USD/candles?granularity=' . $spec['coinbase']
                : 'https://api.kraken.com/0/public/OHLC?pair=' . $kraken . 'USD&interval=' . $spec['kraken'];
        }
        if (!$urls) {
            break;
        }
        foreach (call_user_func($fetch, $urls, $opts) as $coin => $res) {
            if ($res['error'] !== '') {
                continue;
            }
            $points = $source === 'Coinbase'
                ? cryptodash_parse_coinbase($res['body'], $spec['coinbase'], $now)
                : cryptodash_parse_kraken($res['body'], $spec['kraken'], $now);
            // A market that stopped trading still answers, with old candles.
            $candle = $source === 'Coinbase' ? $spec['coinbase'] : $spec['kraken'] * 60;
            if (!$points || $now - $points[count($points) - 1][0] > max(3 * $candle, 3600)) {
                continue;
            }
            $keep = array();
            foreach ($points as $p) {
                if ($p[0] >= $now - $spec['span']) {
                    $keep[] = $p;
                }
            }
            $out[$coin] = array('at' => $now, 'source' => $source, 'points' => $keep);
            cryptodash_cache_put($config, $coin . '_' . $range, $out[$coin]);
        }
    }

    foreach ($coins as $coin) {
        if (isset($out[$coin])) {
            $out[$coin]['stale'] = false;
            continue;
        }
        if (in_array($coin, $need, true)) {
            cryptodash_cache_put($config, $coin . '_' . $range, array_merge($cached[$coin], array('failed' => $now)));
        }
        $out[$coin] = isset($cached[$coin]['points'])
            ? array_merge($cached[$coin], array('stale' => true))
            : array('error' => 'No price source answered');
    }
    return $out;
}

/** Current price and 24h change from a 24h series. */
function cryptodash_quote($series, $now)
{
    if (isset($series['error'])) {
        return $series;
    }
    $points = $series['points'];
    $first = $points[0];
    $last = $points[count($points) - 1];
    // Without a price from about 24h ago there is no 24h change to report.
    $full = $last[0] - $first[0] > 23 * 3600;
    return array(
        'price'  => $last[1],
        'change' => $full ? ($last[1] - $first[1]) / $first[1] * 100 : null,
        'at'     => $series['at'],
        'stale'  => $series['stale'],
        'source' => $series['source'],
    );
}

/* -------------------------------------------------------------- alerts */

function cryptodash_pick($row, $names)
{
    foreach ($names as $name) {
        if (isset($row[$name]) && is_scalar($row[$name]) && (string) $row[$name] !== '') {
            return (string) $row[$name];
        }
    }
    return '';
}

/**
 * Reads one XI /servicestatus answer. Throws unless it really is a service
 * list: XI reports a bad API key as HTTP 200 with {"error": ...}, and reading
 * that as "no alerts" would show a healthy dashboard.
 */
function cryptodash_parse_services($body)
{
    $json = json_decode($body, true);
    if (!is_array($json)) {
        throw new Exception('The XI API did not return JSON. Check xi_api_url in config.php.');
    }
    if (isset($json['error'])) {
        throw new Exception('XI API: ' . (is_string($json['error']) ? $json['error'] : 'error'));
    }
    if (isset($json['servicestatuslist']) && is_array($json['servicestatuslist'])) {
        $json = $json['servicestatuslist'];
    }
    if (isset($json['servicestatus']) && is_array($json['servicestatus'])) {
        $rows = $json['servicestatus'];
        // Some XI versions send a lone result as an object, not a list of one.
        if ($rows && !isset($rows[0])) {
            $rows = array($rows);
        }
    } elseif (isset($json['recordcount']) && (int) $json['recordcount'] === 0) {
        $rows = array();
    } else {
        throw new Exception('The XI API answer has no service list. Check xi_api_url in config.php.');
    }

    // Field names differ between XI versions.
    $out = array();
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $since = strtotime(cryptodash_pick($row, array('last_state_change')));
        $out[] = array(
            'host'    => cryptodash_pick($row, array('host_name', 'hostname', 'host')),
            'service' => cryptodash_pick($row, array('service_description', 'name', 'display_name')),
            'since'   => ($since && $since > 0) ? $since : null,
            'output'  => cryptodash_pick($row, array('output', 'status_text', 'status_information', 'plugin_output')),
            'handled' => (int) cryptodash_pick($row, array('problem_acknowledged', 'problem_has_been_acknowledged')) > 0
                      || (int) cryptodash_pick($row, array('scheduled_downtime_depth')) > 0,
        );
    }
    return $out;
}

/** Warning and critical services: count, start times for the chart, newest rows for the table. */
function cryptodash_alerts($config, $hideHandled, $fetch = 'cryptodash_http', $maxRows = 200)
{
    if ($config['xi_api_key'] === '') {
        throw new Exception('Not set up yet: copy config.sample.php to config.php and add your XI API key.');
    }
    $urls = array();
    foreach (array('warning' => 1, 'critical' => 2) as $name => $state) {
        $urls[$name] = rtrim($config['xi_api_url'], '/') . '/servicestatus?' . http_build_query(array(
            'apikey' => $config['xi_api_key'], 'current_state' => $state, 'records' => 5000,
        ));
    }
    $out = array();
    $opts = array('timeout' => 20, 'verify_tls' => $config['xi_verify_tls']);
    foreach (call_user_func($fetch, $urls, $opts) as $name => $res) {
        if ($res['error'] !== '') {
            // The URL holds the key, so it is never part of the message.
            throw new Exception('Could not read the XI API (' . $res['error'] . '). Check config.php.');
        }
        $rows = array();
        $starts = array();
        $hidden = 0;
        foreach (cryptodash_parse_services($res['body']) as $row) {
            if ($hideHandled && $row['handled']) {
                $hidden++;
                continue;
            }
            $rows[] = $row;
            if ($row['since']) {
                $starts[] = $row['since'];
            }
        }
        usort($rows, 'cryptodash_newest_first');
        $out[$name] = array(
            'count' => count($rows), 'hidden' => $hidden, 'starts' => $starts,
            'rows' => array_slice($rows, 0, $maxRows),
        );
    }
    return $out;
}

function cryptodash_newest_first($a, $b)
{
    if ($a['since'] === $b['since']) {
        return strcmp($a['host'] . $a['service'], $b['host'] . $b['service']);
    }
    return $a['since'] > $b['since'] ? -1 : 1;
}
