<?php
/**
 * NagVis Map settings. The defaults match NagVis as Nagios installs it on XI;
 * copy this file to config.php only if yours lives elsewhere.
 */
return array(
    // Folder with NagVis's map files (*.cfg), readable by the web server.
    'maps_dir' => '/usr/local/nagvis/etc/maps',

    // Address of NagVis as the browser sees it.
    'nagvis_url' => '/nagvis',
);
