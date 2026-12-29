<?php
/**
 * Cloud Status data functions: read each provider's public status feed and
 * turn it into one common shape.
 * No Nagios XI code is needed here, so tests/run.php can load it directly.
 * Kept to PHP 5.4 syntax because older XI releases still ship it.
 *
 * Levels: ok < info < degraded < outage. "unknown" means the feed could not be
 * read; it is never reported as ok.
 */

function cloudstatus_providers($config = array())
{
    $statuspage = function ($name, $host) {
        return array('name' => $name, 'format' => 'statuspage',
            'url' => 'https://' . $host . '/api/v2/summary.json', 'page' => 'https://' . $host . '/');
    };
    $all = array(
        'aws' => array('name' => 'AWS', 'format' => 'aws',
            'url' => 'https://health.aws.amazon.com/public/currentevents',
            'page' => 'https://health.aws.amazon.com/health/status'),
        'gcp' => array('name' => 'Google Cloud', 'format' => 'google',
            'url' => 'https://status.cloud.google.com/incidents.json',
            'page' => 'https://status.cloud.google.com/'),
        'workspace' => array('name' => 'Google Workspace', 'format' => 'google',
            'url' => 'https://www.google.com/appsstatus/dashboard/incidents.json',
            'page' => 'https://www.google.com/appsstatus/dashboard/'),
        'azure' => array('name' => 'Microsoft Azure', 'format' => 'azure',
            'url' => 'https://rssfeed.azure.status.microsoft/en-us/status/feed/',
            'page' => 'https://azure.status.microsoft/en-us/status'),
        'cloudflare'   => $statuspage('Cloudflare', 'www.cloudflarestatus.com'),
        'akamai'       => $statuspage('Akamai', 'www.akamaistatus.com'),
        'digitalocean' => $statuspage('DigitalOcean', 'status.digitalocean.com'),
        'github'       => $statuspage('GitHub', 'www.githubstatus.com'),
        'atlassian'    => $statuspage('Atlassian', 'status.atlassian.com'),
        'openai'       => $statuspage('OpenAI', 'status.openai.com'),
    );
    if (!empty($config['extra_providers']) && is_array($config['extra_providers'])) {
        foreach ($config['extra_providers'] as $key => $p) {
            if (preg_match('/^[a-z0-9_]+$/', $key) && isset($p['name'], $p['url'], $p['page'], $p['format'])
                && function_exists('cloudstatus_parse_' . $p['format'])) {
                $all[$key] = $p;
            }
        }
    }
    return $all;
}

function cloudstatus_parse_keys($value, $providers)
{
    $out = array();
    foreach (explode(',', strtolower((string) $value)) as $key) {
        $key = trim($key);
        if (isset($providers[$key]) && !in_array($key, $out, true)) {
            $out[] = $key;
        }
    }
    return $out;
}

function cloudstatus_config($dir)
{
    $config = array('proxy' => '', 'cache_dir' => '', 'extra_providers' => array());
    if (is_file($dir . '/config.php')) {
        $own = include $dir . '/config.php';
        if (is_array($own)) {
            $config = array_merge($config, $own);
        }
    }
    return $config;
}

function cloudstatus_rank($level)
{
    $order = array('ok' => 0, 'info' => 1, 'degraded' => 2, 'outage' => 3);
    return $order[$level];
}

/* ---------------------------------------------------------------- HTTP */

/** Fetches several URLs at once: key => url in, key => array(body, error) out. */
function cloudstatus_http($urls, $opts = array())
{
    $multi = curl_multi_init();
    $handles = array();
    foreach ($urls as $key => $url) {
        $ch = curl_init($url);
        $set = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => isset($opts['timeout']) ? $opts['timeout'] : 10,
            CURLOPT_USERAGENT      => 'NagiosXI-CloudStatus/1.0',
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

function cloudstatus_cache_file($config, $key)
{
    $dir = $config['cache_dir'];
    if ($dir === '') {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : 'x';
        $dir = sys_get_temp_dir() . '/cloudstatus-' . $uid;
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

function cloudstatus_cache_get($config, $key)
{
    $file = cloudstatus_cache_file($config, $key);
    $data = ($file && is_file($file)) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) ? $data : array();
}

function cloudstatus_cache_put($config, $key, $data)
{
    $file = cloudstatus_cache_file($config, $key);
    if (!$file) {
        return;
    }
    // Write then rename, so another request never reads half a file.
    $tmp = $file . '.' . getmypid() . '.' . mt_rand();
    if (@file_put_contents($tmp, json_encode($data)) !== false) {
        @rename($tmp, $file);
    }
}

/* ------------------------------------------------------------- parsers
 * Each takes the raw body and returns a list of open incidents:
 *   level, title, scope (service / region), since (epoch or null), update, url
 * Each throws if the body is not the expected format, so that a changed feed
 * shows as unknown and not as healthy.
 */

function cloudstatus_json($body)
{
    $json = json_decode($body, true);
    if (!is_array($json)) {
        throw new Exception('Feed is not JSON');
    }
    return $json;
}

/** Plain text, shortened. Feeds contain HTML and Markdown. */
function cloudstatus_text($value, $max = 400)
{
    $text = html_entity_decode(strip_tags(str_replace('<', ' <', (string) $value)), ENT_QUOTES, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $max) {
        $text = rtrim(mb_substr($text, 0, $max, 'UTF-8')) . "\xE2\x80\xA6";
    }
    return $text;
}

function cloudstatus_time($value)
{
    $time = is_numeric($value) ? (int) $value : strtotime((string) $value);
    return $time > 0 ? $time : null;
}

/** AWS sends UTF-16 with a byte order mark. An empty list means no open events. */
function cloudstatus_parse_aws($body, $page)
{
    $bom = substr($body, 0, 2);
    if ($bom === "\xFE\xFF" || $bom === "\xFF\xFE") {
        $body = iconv($bom === "\xFE\xFF" ? 'UTF-16BE' : 'UTF-16LE', 'UTF-8', substr($body, 2));
    }
    $events = cloudstatus_json($body);
    if ($events && !isset($events[0])) {
        throw new Exception('Unexpected AWS format');
    }
    $levels = array('0' => 'ok', '1' => 'info', '2' => 'degraded', '3' => 'outage');
    $out = array();
    foreach ($events as $event) {
        if (!is_array($event) || !isset($event['status'])) {
            throw new Exception('Unexpected AWS format');
        }
        $status = (string) $event['status'];
        // An unfamiliar code is still an open event, so show it as a problem.
        $level = isset($levels[$status]) ? $levels[$status] : 'degraded';
        $log = isset($event['event_log']) && is_array($event['event_log']) ? $event['event_log'] : array();
        $latest = array();
        foreach ($log as $entry) {
            if (is_array($entry) && (!$latest || (int) @$entry['timestamp'] >= (int) @$latest['timestamp'])) {
                $latest = $entry;
            }
        }
        $summary = isset($event['summary']) ? $event['summary'] : '';
        if ($level === 'ok' || stripos($summary, '[RESOLVED]') !== false
            || (isset($latest['status']) && (string) $latest['status'] === '0')) {
            continue;
        }
        $scope = array_filter(array(
            isset($event['service_name']) ? $event['service_name'] : '',
            isset($event['region_name']) ? $event['region_name'] : '',
        ));
        $out[] = array(
            'level'  => $level,
            'title'  => cloudstatus_text($summary !== '' ? $summary : 'Service event', 160),
            'scope'  => cloudstatus_text(implode(', ', $scope), 160),
            'since'  => isset($event['date']) ? cloudstatus_time($event['date']) : null,
            'update' => cloudstatus_text(isset($latest['message']) ? $latest['message'] : ''),
            'url'    => $page,
            'region' => (isset($event['arn']) && preg_match('/^arn:[^:]*:health:([a-z0-9\-]+):/', $event['arn'], $m)) ? $m[1] : '',
        );
    }
    return $out;
}

/** "us-east-1, eu-west-1" -> array of region codes. */
function cloudstatus_parse_regions($value)
{
    preg_match_all('/\b[a-z]{2}(?:-[a-z]+)+-\d\b/', strtolower((string) $value), $m);
    return array_values(array_unique($m[0]));
}

/** Drops AWS events in other regions. Events without a region, or global ones, always stay. */
function cloudstatus_in_regions($incidents, $regions)
{
    $out = array();
    foreach ($incidents as $i) {
        if (!$regions || empty($i['region']) || $i['region'] === 'global' || in_array($i['region'], $regions, true)) {
            $out[] = $i;
        }
    }
    return $out;
}

/** Google Cloud and Google Workspace. The feed holds past incidents too; open ones have no end. */
function cloudstatus_parse_google($body, $page)
{
    $incidents = cloudstatus_json($body);
    if ($incidents && !isset($incidents[0]['begin'])) {
        throw new Exception('Unexpected Google format');
    }
    $levels = array('SERVICE_OUTAGE' => 'outage', 'SERVICE_DISRUPTION' => 'degraded', 'SERVICE_INFORMATION' => 'info');
    $out = array();
    foreach ($incidents as $i) {
        $recent = isset($i['most_recent_update']) && is_array($i['most_recent_update']) ? $i['most_recent_update'] : array();
        if (!empty($i['end']) || (isset($recent['status']) && $recent['status'] === 'AVAILABLE')) {
            continue;
        }
        $impact = isset($i['status_impact']) ? $i['status_impact'] : '';
        $products = array();
        foreach (isset($i['affected_products']) && is_array($i['affected_products']) ? $i['affected_products'] : array() as $p) {
            if (isset($p['title'])) {
                $products[] = $p['title'];
            }
        }
        if (!$products && !empty($i['service_name'])) {
            $products[] = $i['service_name'];
        }
        $out[] = array(
            'level'  => isset($levels[$impact]) ? $levels[$impact] : 'degraded',
            'title'  => cloudstatus_text(!empty($i['external_desc']) ? $i['external_desc'] : 'Incident', 160),
            'scope'  => cloudstatus_text(implode(', ', $products), 160),
            'since'  => cloudstatus_time($i['begin']),
            'update' => cloudstatus_text(isset($recent['text']) ? $recent['text'] : ''),
            'url'    => !empty($i['uri']) ? $page . ltrim($i['uri'], '/') : $page,
        );
    }
    return $out;
}

/**
 * Azure's RSS feed lists only open incidents and carries no severity. Azure
 * uses its public page for widespread problems, so each counts as an outage.
 */
function cloudstatus_parse_azure($body, $page)
{
    $before = libxml_use_internal_errors(true);
    $xml = simplexml_load_string(trim($body), 'SimpleXMLElement', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($before);
    if ($xml === false || !isset($xml->channel)) {
        throw new Exception('Unexpected Azure format');
    }
    $out = array();
    foreach ($xml->channel->item as $item) {
        $link = (string) $item->link;
        $out[] = array(
            'level'  => 'outage',
            'title'  => cloudstatus_text($item->title, 160),
            'scope'  => '',
            'since'  => cloudstatus_time((string) $item->pubDate),
            'update' => cloudstatus_text($item->description),
            'url'    => preg_match('#^https://#', $link) ? $link : $page,
        );
    }
    return $out;
}

/**
 * Atlassian Statuspage. "minor" on the page itself is ignored when the incident
 * list does not explain it: large networks show it almost permanently for
 * single sites. Compatible pages without an incident list (OpenAI) have only
 * the page's own indicator to go by, so there it counts.
 */
function cloudstatus_parse_statuspage($body, $page)
{
    $json = cloudstatus_json($body);
    if (!isset($json['status']['indicator'])) {
        throw new Exception('Unexpected Statuspage format');
    }
    $levels = array('critical' => 'outage', 'major' => 'outage', 'minor' => 'degraded');
    $out = array();
    $worst = 0;
    foreach (isset($json['incidents']) && is_array($json['incidents']) ? $json['incidents'] : array() as $i) {
        if (isset($i['status']) && in_array($i['status'], array('resolved', 'postmortem', 'completed'), true)) {
            continue;
        }
        $impact = isset($i['impact']) ? $i['impact'] : '';
        $level = isset($levels[$impact]) ? $levels[$impact] : 'info';
        $worst = max($worst, cloudstatus_rank($level));
        $names = array();
        foreach (isset($i['components']) && is_array($i['components']) ? $i['components'] : array() as $c) {
            if (isset($c['name'])) {
                $names[] = $c['name'];
            }
        }
        $since = isset($i['started_at']) ? $i['started_at'] : (isset($i['created_at']) ? $i['created_at'] : '');
        $link = isset($i['shortlink']) ? $i['shortlink'] : '';
        $out[] = array(
            'level'  => $level,
            'title'  => cloudstatus_text(isset($i['name']) ? $i['name'] : 'Incident', 160),
            'scope'  => cloudstatus_text(implode(', ', $names), 160),
            'since'  => cloudstatus_time($since),
            'update' => cloudstatus_text(isset($i['incident_updates'][0]['body']) ? $i['incident_updates'][0]['body'] : ''),
            'url'    => preg_match('#^https://#', $link) ? $link : $page,
        );
    }
    $indicator = $json['status']['indicator'];
    $counts = $indicator === 'major' || $indicator === 'critical' || ($indicator === 'minor' && !isset($json['incidents']));
    if ($counts && $worst < cloudstatus_rank($levels[$indicator])) {
        $out[] = array(
            'level'  => $levels[$indicator],
            'title'  => cloudstatus_text(isset($json['status']['description']) ? $json['status']['description'] : 'Page reports a problem', 160),
            'scope'  => '', 'since' => null, 'update' => '', 'url' => $page,
        );
    }
    return $out;
}

/* ------------------------------------------------------------- collect */

/**
 * Current state of the chosen providers. A feed that fails keeps its last good
 * answer (marked stale) for 15 minutes and then becomes unknown.
 */
function cloudstatus_collect($keys, $config, $fetch = 'cloudstatus_http', $now = null, $regions = array())
{
    $now = $now === null ? time() : $now;
    $providers = cloudstatus_providers($config);
    $entries = array();
    $urls = array();
    foreach ($keys as $key) {
        $entries[$key] = cloudstatus_cache_get($config, $key);
        $e = $entries[$key];
        $fresh = isset($e['at']) && $now - $e['at'] < 120;
        $justFailed = isset($e['failed']) && $now - $e['failed'] < 30;
        if (!$fresh && !$justFailed) {
            $urls[$key] = $providers[$key]['url'];
        }
    }

    // The Google feeds run to several megabytes, hence the longer timeout.
    $results = $urls ? call_user_func($fetch, $urls, array('proxy' => $config['proxy'], 'timeout' => 20)) : array();
    foreach ($results as $key => $res) {
        try {
            if ($res['error'] !== '') {
                throw new Exception($res['error']);
            }
            $parse = 'cloudstatus_parse_' . $providers[$key]['format'];
            $entries[$key] = array('at' => $now, 'incidents' => $parse($res['body'], $providers[$key]['page']));
        } catch (Exception $e) {
            $entries[$key]['failed'] = $now;
            $entries[$key]['error'] = $e->getMessage();
        }
        cloudstatus_cache_put($config, $key, $entries[$key]);
    }

    $out = array();
    foreach ($keys as $key) {
        $e = $entries[$key];
        $failed = isset($e['failed']);
        $usable = isset($e['at']) && $now - $e['at'] < 900;
        $level = 'unknown';
        $incidents = array();
        if ($usable) {
            $level = 'ok';
            $incidents = cloudstatus_in_regions($e['incidents'], $regions);
            foreach ($incidents as $i) {
                if (cloudstatus_rank($i['level']) > cloudstatus_rank($level)) {
                    $level = $i['level'];
                }
            }
        }
        $out[] = array(
            'key'       => $key,
            'name'      => $providers[$key]['name'],
            'page'      => $providers[$key]['page'],
            'level'     => $level,
            'stale'     => $usable && $failed,
            'checked'   => isset($e['at']) ? $e['at'] : null,
            'error'     => $failed ? $e['error'] : '',
            'incidents' => $incidents,
        );
    }
    return $out;
}
