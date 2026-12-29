<?php
/**
 * Cloud Status: JSON endpoint for the dashlet. The feeds are read here, on the
 * XI server, because most of them do not allow direct reads from a browser.
 */
require_once(dirname(__FILE__) . '/../../common.inc.php');
require_once(dirname(__FILE__) . '/lib.php');

pre_init();
init_session();
grab_request_vars();
check_prereqs();
check_authentication(false);
check_nagios_session_protector();

// Release the session lock: slow feeds must not hold up the rest of XI.
session_write_close();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$config = cloudstatus_config(dirname(__FILE__));
$keys = cloudstatus_parse_keys(grab_request_var('providers', ''), cloudstatus_providers($config));

$flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE
    : (defined('JSON_PARTIAL_OUTPUT_ON_ERROR') ? JSON_PARTIAL_OUTPUT_ON_ERROR : 0);
if (!$keys) {
    http_response_code(400);
    echo json_encode(array('error' => 'No known provider chosen'));
} else {
    $regions = cloudstatus_parse_regions(grab_request_var('regions', ''));
    echo json_encode(array('providers' => cloudstatus_collect($keys, $config, 'cloudstatus_http', null, $regions)), $flags);
}
