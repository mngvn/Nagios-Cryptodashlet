<?php
/**
 * CryptoDash Dashlet for Nagios XI
 * Crypto prices alongside the start times of open Nagios XI alerts.
 *
 * MIT License - Copyright (c) 2025
 * Setup: see README.md in the repository.
 */

include_once(dirname(__FILE__) . '/../dashlethelper.inc.php');
include_once(dirname(__FILE__) . '/lib.php');

cryptodash_dashlet_init();

function cryptodash_dashlet_init()
{
    $name = "cryptodash-dashlet";

    register_dashlet($name, array(
        DASHLET_NAME        => $name,
        DASHLET_VERSION     => "2.0.1",
        DASHLET_DATE        => "2026-12-29",
        DASHLET_AUTHOR      => "Custom",
        DASHLET_DESCRIPTION => _("Live cryptocurrency prices alongside open Nagios XI warning and critical alerts."),
        DASHLET_COPYRIGHT   => "Copyright (c) 2025",
        DASHLET_LICENSE     => "MIT",
        DASHLET_HOMEPAGE    => "https://github.com/mngvn/Nagios-Cryptodashlet",
        DASHLET_FUNCTION    => "cryptodash_dashlet_func",
        DASHLET_REFRESHRATE => 60,
        DASHLET_TITLE       => _("CryptoDash"),
        DASHLET_WIDTH       => "640",
        DASHLET_HEIGHT      => "540",
        DASHLET_OPACITY     => "1.0",
    ));
}

/** Saved dashlet settings with anything missing or invalid replaced by a default. */
function cryptodash_settings($args)
{
    $args = is_object($args) ? (array) $args : $args;
    $args = is_array($args) ? $args : array();
    $get = function ($key, $allowed) use ($args) {
        return (isset($args[$key]) && in_array($args[$key], $allowed, true)) ? $args[$key] : $allowed[0];
    };
    $coins = cryptodash_parse_coins(isset($args['coins']) ? $args['coins'] : '');
    return array(
        'coins'  => $coins ? $coins : array('BTC', 'ETH', 'SOL', 'DOGE'),
        'range'  => $get('range', array('30d', '24h', '7d', '90d')),
        'alerts' => $get('alerts', array('all', 'unhandled')),
        'theme'  => $get('theme', array('dark', 'light')),
    );
}

function cryptodash_select($name, $label, $options, $current)
{
    $html = "<div class='form-group'><label for='{$name}'>{$label}</label><div>"
          . "<select class='form-control' id='{$name}' name='{$name}'>";
    foreach ($options as $value => $text) {
        $html .= "<option value='{$value}'" . ($value === $current ? ' selected' : '') . ">{$text}</option>";
    }
    return $html . "</select></div></div>";
}

function cryptodash_dashlet_func($mode = DASHLET_MODE_PREVIEW, $id = "", $args = null)
{
    $settings = cryptodash_settings($args);

    switch ($mode) {
        case DASHLET_MODE_GETCONFIGHTML:
            // The first coin is the one charted when the dashlet opens.
            return "<div class='form-group'><label for='coins'>" . _('Coins') . "</label><div>"
                . "<input type='text' class='form-control' id='coins' name='coins' value='"
                . implode(',', $settings['coins']) . "'></div>"
                . "<div style='max-width:320px;font-size:11px;'>" . _('Comma separated; the first is charted on load. Available:')
                . ' ' . implode(', ', array_keys(cryptodash_coins())) . "</div></div>"
                . cryptodash_select('range', _('Time range'), array(
                    '24h' => _('24 hours'), '7d' => _('7 days'), '30d' => _('30 days'), '90d' => _('90 days'),
                ), $settings['range'])
                . cryptodash_select('alerts', _('Alerts'), array(
                    'all' => _('All warnings and criticals'),
                    'unhandled' => _('Hide acknowledged and in downtime'),
                ), $settings['alerts'])
                . cryptodash_select('theme', _('Theme'), array('dark' => _('Dark'), 'light' => _('Light')), $settings['theme']);

        case DASHLET_MODE_OUTBOARD:
        case DASHLET_MODE_INBOARD:
            $id = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $id);
            if ($id === '') {
                $id = 'cryptodash_' . random_string(8);
            }
            $base = get_base_url() . 'includes/dashlets/cryptodash-dashlet/';
            $hex = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
            $options = json_encode($settings + array(
                'ajax'   => $base . 'ajax.php?nsp=' . urlencode(get_nagios_session_protector_id()),
                'detail' => get_base_url() . 'includes/components/xicore/status.php?show=servicedetail',
            ), $hex);
            $script = json_encode($base . 'cryptodash.js?v=2.0.1', $hex);
            $mount = json_encode($id . '_cd', $hex);

            return "<link rel='stylesheet' href='{$base}cryptodash.css?v=2.0.1'>
            <div id='{$id}_cd' class='cryptodash cryptodash-{$settings['theme']}'></div>
            <script type='text/javascript'>
            (function () {
                function go() { window.CryptoDash.mount({$mount}, {$options}); }
                if (window.CryptoDash) { go(); return; }
                var s = document.createElement('script');
                s.src = {$script};
                s.onload = go;
                document.head.appendChild(s);
            })();
            </script>";

        case DASHLET_MODE_PREVIEW:
            return "<div style='padding:16px;text-align:center;background:#191919;border-radius:8px;color:#efefef;'>
                <div style='font-size:18px;font-weight:bold;margin-bottom:6px;'>&#x20BF; CryptoDash</div>
                <div style='font-size:12px;color:#9c9c9c;'>"
                . _('Crypto prices alongside your open Nagios XI alerts') . "</div></div>";
    }
    return "";
}
