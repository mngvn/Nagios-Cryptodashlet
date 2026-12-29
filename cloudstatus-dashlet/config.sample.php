<?php
/**
 * Cloud Status settings. Everything works without this file; copy it to
 * config.php only if you need to change something.
 */
return array(
    // Outbound proxy, e.g. 'http://proxy.example.com:3128'
    'proxy' => '',

    // Where to cache the feeds. Empty = a private folder in the system temp dir.
    'cache_dir' => '',

    // More providers. Any Atlassian Statuspage site works: use its
    // /api/v2/summary.json address. They then appear in the dashlet settings.
    'extra_providers' => array(
        // 'example' => array('name' => 'Example', 'format' => 'statuspage',
        //     'url'  => 'https://status.example.com/api/v2/summary.json',
        //     'page' => 'https://status.example.com/'),
    ),
);
