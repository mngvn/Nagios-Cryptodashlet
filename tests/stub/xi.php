<?php
/** The few Nagios XI functions the dashlets call, for running them without XI. */
foreach (array('NAME', 'VERSION', 'DATE', 'AUTHOR', 'DESCRIPTION', 'COPYRIGHT', 'LICENSE', 'HOMEPAGE',
    'FUNCTION', 'REFRESHRATE', 'TITLE', 'WIDTH', 'HEIGHT', 'OPACITY') as $c) {
    define('DASHLET_' . $c, strtolower($c));
}
foreach (array('GETCONFIGHTML', 'OUTBOARD', 'INBOARD', 'PREVIEW') as $c) {
    define('DASHLET_MODE_' . $c, strtolower($c));
}
$GLOBALS['stub_dashlets'] = array();
function register_dashlet($name, $args) { $GLOBALS['stub_dashlets'][$name] = $args; }
if (!function_exists('_')) { function _($s) { return $s; } }
function get_base_url() { return '/nagiosxi/'; }
function get_nagios_session_protector_id() { return 'stub'; }
function random_string($n) { return substr(md5(mt_rand()), 0, $n); }
function pre_init() {}
function init_session() { session_start(); }
function grab_request_vars() {}
function check_prereqs() {}
function check_authentication($redirect = true) {}
function check_nagios_session_protector() {}
function grab_request_var($name, $default = '') { return isset($_REQUEST[$name]) ? $_REQUEST[$name] : $default; }
