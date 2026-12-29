<?php
/**
 * CryptoDash: JSON endpoint for the dashlet.
 *
 * Prices and alerts are fetched here, on the XI server, so the API key never
 * reaches the browser and viewers need no internet access of their own.
 * Settings live in config.php (see config.sample.php).
 */
require_once(dirname(__FILE__) . '/../../common.inc.php');
require_once(dirname(__FILE__) . '/lib.php');

pre_init();
init_session();
grab_request_vars();
check_prereqs();
check_authentication(false);
check_nagios_session_protector();

// Release the session lock: slow upstream calls must not hold up the rest of XI.
session_write_close();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$config = cryptodash_config(dirname(__FILE__));
$now = time();

try {
    switch (grab_request_var('mode', '')) {
        case 'quotes':
            $coins = cryptodash_parse_coins(grab_request_var('coins', ''));
            $quotes = array();
            foreach (cryptodash_series($coins, '24h', $config) as $coin => $series) {
                $quotes[$coin] = cryptodash_quote($series, $now);
            }
            $answer = array('quotes' => (object) $quotes);
            break;

        case 'history':
            $coins = cryptodash_parse_coins(grab_request_var('coin', ''));
            $range = (string) grab_request_var('range', '');
            $ranges = cryptodash_ranges();
            if (count($coins) !== 1 || !isset($ranges[$range])) {
                http_response_code(400);
                $answer = array('error' => 'Unknown coin or range');
                break;
            }
            $series = cryptodash_series($coins, $range, $config);
            $answer = $series[$coins[0]] + array('from' => $now - $ranges[$range]['span'], 'to' => $now);
            break;

        case 'alerts':
            $answer = cryptodash_alerts($config, grab_request_var('unhandled', '0') === '1');
            break;

        default:
            http_response_code(400);
            $answer = array('error' => 'Unknown mode');
    }
} catch (Exception $e) {
    http_response_code(502);
    $answer = array('error' => $e->getMessage());
}

// One badly encoded plugin output must not blank the whole answer.
$flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE
    : (defined('JSON_PARTIAL_OUTPUT_ON_ERROR') ? JSON_PARTIAL_OUTPUT_ON_ERROR : 0);
echo json_encode($answer, $flags);
