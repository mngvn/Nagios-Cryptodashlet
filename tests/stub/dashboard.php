<?php
/** All three dashlets on one page. ?theme=light for the light theme, ?config=1 for the settings forms,
 *  ?nested=1 for a page whose inner boxes have no height. */
require __DIR__ . '/nagiosxi/includes/common.inc.php';
foreach (glob(__DIR__ . '/nagiosxi/includes/dashlets/*-dashlet/*-dashlet.inc.php') as $file) {
    require_once $file;
}
$theme = isset($_GET['theme']) ? $_GET['theme'] : 'dark';
$args = array('theme' => $theme, 'map' => isset($_GET['map']) ? $_GET['map'] : 'datacentre');
echo '<!doctype html><meta charset="utf-8"><title>Stub XI</title><body style="margin:16px;background:#888">';
foreach ($GLOBALS['stub_dashlets'] as $name => $d) {
    $fn = $d[DASHLET_FUNCTION];
    if (isset($_GET['config'])) {
        echo '<form style="background:#fff;padding:12px;margin:8px">', $fn(DASHLET_MODE_GETCONFIGHTML, '', $args), '</form>';
    } else {
        $w = isset($_GET['w']) ? (int) $_GET['w'] : $d[DASHLET_WIDTH];
        echo "<div style='display:inline-block;vertical-align:top;margin:8px;background:#fff;width:{$w}px;height:{$d[DASHLET_HEIGHT]}px'>",
            isset($_GET['nested']) ? '<div><div>' : '<div style="height:100%"><div style="height:100%">',
            $fn(DASHLET_MODE_INBOARD, 'd' . md5($name), $args), '</div></div></div>';
    }
}
