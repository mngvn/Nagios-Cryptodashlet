<?php
/**
 * Cloud Status Dashlet for Nagios XI
 * Current downtime at AWS, Google Cloud, Azure and other large providers.
 *
 * MIT License - Copyright (c) 2026
 * Setup: see README.md in the repository.
 */

include_once(dirname(__FILE__) . '/../dashlethelper.inc.php');
include_once(dirname(__FILE__) . '/lib.php');

cloudstatus_dashlet_init();

function cloudstatus_dashlet_init()
{
    $name = "cloudstatus-dashlet";

    register_dashlet($name, array(
        DASHLET_NAME        => $name,
        DASHLET_VERSION     => "1.0.0",
        DASHLET_DATE        => "2026-12-29",
        DASHLET_AUTHOR      => "Custom",
        DASHLET_DESCRIPTION => _("Current outages at AWS, Google Cloud, Azure and other large service providers."),
        DASHLET_COPYRIGHT   => "Copyright (c) 2026",
        DASHLET_LICENSE     => "MIT",
        DASHLET_HOMEPAGE    => "https://github.com/mngvn/Nagios-Cryptodashlet",
        DASHLET_FUNCTION    => "cloudstatus_dashlet_func",
        DASHLET_REFRESHRATE => 60,
        DASHLET_TITLE       => _("Cloud Provider Outages"),
        DASHLET_WIDTH       => "560",
        DASHLET_HEIGHT      => "420",
        DASHLET_OPACITY     => "1.0",
    ));
}

/** Saved dashlet settings with anything missing or invalid replaced by a default. */
function cloudstatus_settings($args, $providers)
{
    $args = is_array($args) ? $args : array();
    $keys = cloudstatus_parse_keys(isset($args['providers']) ? $args['providers'] : '', $providers);
    return array(
        'providers' => $keys ? $keys : array_keys($providers),
        'regions'   => cloudstatus_parse_regions(isset($args['regions']) ? $args['regions'] : ''),
        'show'      => (isset($args['show']) && $args['show'] === 'outage') ? 'outage' : 'all',
        'theme'     => (isset($args['theme']) && $args['theme'] === 'light') ? 'light' : 'dark',
    );
}

function cloudstatus_select($name, $label, $options, $current)
{
    $html = "<div class='form-group'><label for='cloudstatus_{$name}'>{$label}</label><div>"
          . "<select class='form-control' id='cloudstatus_{$name}' name='{$name}'>";
    foreach ($options as $value => $text) {
        $html .= "<option value='{$value}'" . ($value === $current ? ' selected' : '') . ">{$text}</option>";
    }
    return $html . "</select></div></div>";
}

function cloudstatus_dashlet_func($mode = DASHLET_MODE_PREVIEW, $id = "", $args = null)
{
    $providers = cloudstatus_providers(cloudstatus_config(dirname(__FILE__)));
    $settings = cloudstatus_settings($args, $providers);

    switch ($mode) {
        case DASHLET_MODE_GETCONFIGHTML:
            return "<div class='form-group'><label for='cloudstatus_providers'>" . _('Providers') . "</label><div>"
                . "<input type='text' class='form-control' id='cloudstatus_providers' name='providers' value='"
                . implode(',', $settings['providers']) . "'></div>"
                . "<div style='max-width:320px;font-size:11px;'>" . _('Comma separated, in display order. Available:')
                . ' ' . implode(', ', array_keys($providers)) . "</div></div>"
                . "<div class='form-group'><label for='cloudstatus_regions'>" . _('AWS regions') . "</label><div>"
                . "<input type='text' class='form-control' id='cloudstatus_regions' name='regions' value='"
                . implode(',', $settings['regions']) . "' placeholder='us-east-1,eu-west-1'></div>"
                . "<div style='max-width:320px;font-size:11px;'>" . _('Only the regions you use. Empty shows every region.') . "</div></div>"
                . cloudstatus_select('show', _('Show'), array(
                    'all' => _('All open incidents'), 'outage' => _('Major outages only'),
                ), $settings['show'])
                . cloudstatus_select('theme', _('Theme'), array('dark' => _('Dark'), 'light' => _('Light')), $settings['theme']);

        case DASHLET_MODE_OUTBOARD:
        case DASHLET_MODE_INBOARD:
            $id = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $id);
            if ($id === '') {
                $id = 'cloudstatus_' . random_string(8);
            }
            $base = get_base_url() . 'includes/dashlets/cloudstatus-dashlet/';
            $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
            $options = json_encode(array(
                'show' => $settings['show'],
                'ajax' => $base . 'ajax.php?' . http_build_query(array(
                    'nsp' => get_nagios_session_protector_id(),
                    'providers' => implode(',', $settings['providers']),
                    'regions' => implode(',', $settings['regions']),
                ), '', '&'),
            ), $hex);
            $script = json_encode($base . 'cloudstatus.js?v=1.0.0', $hex);
            $mount = json_encode($id . '_cs', $hex);

            return "<link rel='stylesheet' href='{$base}cloudstatus.css?v=1.0.0'>
            <div id='{$id}_cs' class='cloudstatus cloudstatus-{$settings['theme']}'></div>
            <script type='text/javascript'>
            (function () {
                function go() { window.CloudStatus.mount({$mount}, {$options}); }
                if (window.CloudStatus) { go(); return; }
                var s = document.createElement('script');
                s.src = {$script};
                s.onload = go;
                document.head.appendChild(s);
            })();
            </script>";

        case DASHLET_MODE_PREVIEW:
            return "<div style='padding:16px;text-align:center;background:#191919;border-radius:8px;color:#efefef;'>
                <div style='font-size:18px;font-weight:bold;margin-bottom:6px;'>&#9729; " . _('Cloud Provider Outages') . "</div>
                <div style='font-size:12px;color:#9c9c9c;'>"
                . _('Current downtime at AWS, Google Cloud, Azure and more') . "</div></div>";
    }
    return "";
}
