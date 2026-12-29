<?php
/**
 * CryptoDash settings. Copy this file to config.php and edit the copy.
 * config.php is ignored by git and left out of the built zip, so the key is
 * never committed. Keep a copy when you upgrade.
 */
return array(
    // Admin > API > API Key. Every viewer of the dashlet sees the alerts this
    // key can see, so use the key of a read-only user with suitable permissions.
    'xi_api_key' => '',

    // Must be reachable from the XI web server itself.
    'xi_api_url' => 'http://localhost/nagiosxi/api/v1/objects',

    // Only set this to false if xi_api_url is https with a self-signed
    // certificate. It never affects the price sources.
    'xi_verify_tls' => true,

    // Outbound proxy for the price sources, e.g. 'http://proxy.example.com:3128'
    'proxy' => '',

    // Where to cache prices. Empty = a private folder in the system temp dir.
    'cache_dir' => '',
);
