<?php
/**
 * NagVis Map Dashlet for Nagios XI
 * Shows one NagVis map, chosen when the dashlet is added.
 *
 * MIT License - Copyright (c) 2026
 * Setup: see README.md in the repository.
 */

include_once(dirname(__FILE__) . '/../dashlethelper.inc.php');

nagvismap_dashlet_init();

function nagvismap_dashlet_init()
{
    $name = "nagvismap-dashlet";

    register_dashlet($name, array(
        DASHLET_NAME        => $name,
        DASHLET_VERSION     => "1.1.1",
        DASHLET_DATE        => "2026-12-29",
        DASHLET_AUTHOR      => "Custom",
        DASHLET_DESCRIPTION => _("Shows a NagVis map of your choice. Add it once per map."),
        DASHLET_COPYRIGHT   => "Copyright (c) 2026",
        DASHLET_LICENSE     => "MIT",
        DASHLET_HOMEPAGE    => "https://github.com/mngvn/Nagios-Cryptodashlet",
        DASHLET_FUNCTION    => "nagvismap_dashlet_func",
        DASHLET_TITLE       => _("NagVis Map"),
        DASHLET_WIDTH       => "800",
        DASHLET_HEIGHT      => "500",
        DASHLET_OPACITY     => "1.0",
    ));
}

function nagvismap_config()
{
    $config = array('maps_dir' => '/usr/local/nagvis/etc/maps', 'nagvis_url' => '/nagvis');
    $file = dirname(__FILE__) . '/config.php';
    if (is_file($file)) {
        $own = include $file;
        if (is_array($own)) {
            $config = array_merge($config, $own);
        }
    }
    return $config;
}

/** The same rule NagVis applies to map names. */
function nagvismap_valid($name)
{
    return is_string($name) && preg_match('/^[0-9A-Za-z_\-]+$/D', $name) === 1;
}

/** Maps in the NagVis folder as name => title, or null if the folder cannot be read. */
function nagvismap_list($dir)
{
    $files = is_dir($dir) ? @scandir($dir) : false;
    if ($files === false) {
        return null;
    }
    $maps = array();
    foreach ($files as $file) {
        $name = substr($file, 0, -4);
        if (substr($file, -4) !== '.cfg' || !nagvismap_valid($name)) {
            continue;
        }
        // The title is the "alias" of the global section, near the top.
        $head = (string) @file_get_contents($dir . '/' . $file, false, null, 0, 8192);
        $title = $name;
        if (preg_match('/define\s+global\s*\{([^}]*)/', $head, $global)
            && preg_match('/^[ \t]*alias[ \t]*=[ \t]*(\S.*?)[ \t\r]*$/m', $global[1], $alias)) {
            $title = $alias[1];
        }
        $maps[$name] = $title;
    }
    natcasesort($maps);
    return $maps;
}

function nagvismap_settings($args)
{
    $args = is_object($args) ? (array) $args : $args;
    $args = is_array($args) ? $args : array();
    $flag = function ($key, $default) use ($args) {
        return isset($args[$key]) ? ($args[$key] === '1' ? '1' : '0') : $default;
    };
    return array(
        'map'    => (isset($args['map']) && nagvismap_valid($args['map'])) ? $args['map'] : '',
        'zoom'   => (isset($args['zoom']) && $args['zoom'] === '100') ? '100' : 'fill',
        'header' => $flag('header', '0'),
        'hover'  => $flag('hover', '1'),
    );
}

function nagvismap_url($config, $settings)
{
    return rtrim($config['nagvis_url'], '/') . '/frontend/nagvis-js/index.php?' . http_build_query(array(
        'mod' => 'Map', 'act' => 'view', 'show' => $settings['map'],
        'header_menu' => $settings['header'], 'hover_menu' => $settings['hover'], 'zoom' => '100',
    ), '', '&');
}

function nagvismap_esc($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function nagvismap_select($name, $label, $options, $current)
{
    $html = "<div class='form-group'><label for='{$name}'>{$label}</label><div>"
          . "<select class='form-control' id='{$name}' name='{$name}'>";
    foreach ($options as $value => $text) {
        $html .= "<option value='" . nagvismap_esc($value) . "'"
               . ((string) $value === $current ? ' selected' : '') . '>' . nagvismap_esc($text) . '</option>';
    }
    return $html . '</select></div></div>';
}

function nagvismap_message($text)
{
    return "<div style='padding:16px;'>" . nagvismap_esc($text) . '</div>';
}

/**
 * The dashlet's box: a header line and the map. nagvismap.js fits the map; the
 * minimum height and the address here keep it visible even without the script.
 */
function nagvismap_frame($id, $head, $note, $url, $settings, $title)
{
    $id = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $id);
    $box = ($id === '' ? 'nagvismap' : $id) . '_nv';
    $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $mount = json_encode($box, $hex);
    $options = json_encode(array('fit' => $settings['zoom'] === 'fill'), $hex);
    $script = json_encode(get_base_url() . 'includes/dashlets/nagvismap-dashlet/nagvismap.js?v=1.1.1', $hex);

    return "<div id='{$box}' style='display:flex;flex-direction:column;width:100%;height:100%;min-height:300px;overflow:hidden;'>"
        . "<div style='display:flex;flex:none;justify-content:space-between;gap:12px;padding:4px 8px;font-size:12px;'>{$head}</div>{$note}"
        . "<div class='nv-stage' style='position:relative;flex:1;min-height:0;overflow:hidden;'>"
        . '<iframe' . ($url === '' ? '' : " src='" . nagvismap_esc($url) . "'") . " title='" . nagvismap_esc($title) . "' style='position:absolute;top:0;left:0;width:100%;height:100%;border:0;transform-origin:0 0;'></iframe></div></div>
        <script type='text/javascript'>
        (function () {
            function go() { window.NagVisMap.mount({$mount}, {$options}); }
            if (window.NagVisMap) { go(); return; }
            var s = document.createElement('script');
            s.src = {$script};
            s.onload = go;
            document.head.appendChild(s);
        })();
        </script>";
}

/** What XI passed as settings: names only, for the message when the map is missing. */
function nagvismap_describe($args)
{
    if (is_object($args)) {
        $args = (array) $args;
    }
    if (is_array($args)) {
        return $args ? 'fields: ' . implode(', ', array_keys($args)) : 'an empty list';
    }
    return gettype($args);
}

/**
 * Used when XI did not pass a map on: choose one inside the dashlet. The
 * choice is remembered in this browser, per dashlet.
 */
function nagvismap_picker($config, $settings, $id, $args)
{
    $maps = nagvismap_list($config['maps_dir']);
    if (!$maps) {
        return nagvismap_message(_('No NagVis map chosen, and no maps can be listed. Check maps_dir in config.php.'));
    }
    $options = "<option value=''>" . _('Choose a NagVis map') . '</option>';
    foreach ($maps as $name => $title) {
        $url = nagvismap_url($config, array_merge($settings, array('map' => $name)));
        $options .= "<option value='" . nagvismap_esc($name) . "' data-url='" . nagvismap_esc($url) . "'>"
                  . nagvismap_esc($title) . '</option>';
    }
    $head = "<select aria-label='" . _('NagVis map') . "' style='max-width:100%;'>{$options}</select>";
    $note = "<div class='nv-note' style='padding:4px 8px;font-size:12px;'>"
          . _('Nagios XI did not pass on the map chosen when this dashlet was added. Choose it here; this browser will remember it.')
          . '<br><small>' . nagvismap_esc(sprintf(_('Received from XI: %s'), nagvismap_describe($args))) . '</small></div>';
    return nagvismap_frame($id, $head, $note, '', $settings, _('NagVis map'));
}

function nagvismap_dashlet_func($mode = DASHLET_MODE_PREVIEW, $id = "", $args = null)
{
    $config = nagvismap_config();
    $settings = nagvismap_settings($args);

    switch ($mode) {
        case DASHLET_MODE_GETCONFIGHTML:
            $maps = nagvismap_list($config['maps_dir']);
            if ($maps) {
                $options = array();
                foreach ($maps as $name => $title) {
                    $options[$name] = (string) $title === (string) $name ? $name : $title . ' (' . $name . ')';
                }
                $html = nagvismap_select('map', _('NagVis map'), $options, $settings['map']);
            } else {
                // The list is a convenience: a name typed by hand works as well.
                $html = "<div class='form-group'><label for='map'>" . _('NagVis map name') . "</label><div>"
                      . "<input type='text' class='form-control' id='map' name='map' value='"
                      . nagvismap_esc($settings['map']) . "'></div><div style='max-width:320px;font-size:11px;'>"
                      . nagvismap_esc($maps === null
                          ? sprintf(_('Cannot read %s, so maps are not listed. Type the name, or fix maps_dir in config.php.'), $config['maps_dir'])
                          : sprintf(_('No maps found in %s.'), $config['maps_dir']))
                      . '</div></div>';
            }
            return $html
                . nagvismap_select('zoom', _('Size'), array('fill' => _('Fit to dashlet'), '100' => _('Actual size')), $settings['zoom'])
                . nagvismap_select('hover', _('Details on hover'), array('1' => _('Yes'), '0' => _('No')), $settings['hover'])
                . nagvismap_select('header', _('NagVis menu bar'), array('0' => _('Hide'), '1' => _('Show')), $settings['header']);

        case DASHLET_MODE_OUTBOARD:
        case DASHLET_MODE_INBOARD:
            if ($settings['map'] === '') {
                return nagvismap_picker($config, $settings, $id, $args);
            }
            $maps = nagvismap_list($config['maps_dir']);
            if ($maps !== null && !isset($maps[$settings['map']])) {
                return nagvismap_message(sprintf(_('The NagVis map "%s" no longer exists.'), $settings['map']));
            }
            $title = isset($maps[$settings['map']]) ? $maps[$settings['map']] : $settings['map'];
            $url = nagvismap_url($config, $settings);

            // NagVis refreshes the states itself and applies its own permissions.
            $head = '<strong>' . nagvismap_esc($title) . "</strong><a href='" . nagvismap_esc($url)
                  . "' target='_blank' rel='noopener'>" . _('Open in NagVis') . '</a>';
            return nagvismap_frame($id, $head, '', $url, $settings, $title);

        case DASHLET_MODE_PREVIEW:
            return "<div style='padding:16px;text-align:center;background:#191919;border-radius:8px;color:#efefef;'>
                <div style='font-size:18px;font-weight:bold;margin-bottom:6px;'>&#128506; " . _('NagVis Map') . "</div>
                <div style='font-size:12px;color:#9c9c9c;'>" . _('Any NagVis map, as its own dashlet') . "</div></div>";
    }
    return "";
}
