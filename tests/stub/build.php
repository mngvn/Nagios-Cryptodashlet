<?php
/**
 * Lays out a pretend Nagios XI web root with the three dashlets installed.
 *
 *   php tests/stub/build.php /tmp/xi && PHP_CLI_SERVER_WORKERS=4 php -S localhost:8080 -t /tmp/xi
 *   then open http://localhost:8080/dashboard.php
 *
 * The XI API and NagVis answers are made up; prices and provider status are real.
 */
function stub_build($root)
{
    $repo = dirname(dirname(__DIR__));
    $inc = $root . '/nagiosxi/includes';
    foreach (array($inc . '/dashlets', $root . '/nagiosxi/api', $root . '/maps', $root . '/nagvis/frontend/nagvis-js') as $dir) {
        mkdir($dir, 0700, true);
    }
    file_put_contents($inc . '/common.inc.php', '<?php require_once ' . var_export(__DIR__ . '/xi.php', true) . ';');
    file_put_contents($inc . '/dashlets/dashlethelper.inc.php', "<?php\n");
    foreach (array('cryptodash', 'cloudstatus', 'nagvismap') as $name) {
        mkdir("$inc/dashlets/$name-dashlet");
        foreach (glob("$repo/$name-dashlet/*") as $file) {
            if (basename($file) !== 'config.php') {     // never copy a real key
                copy($file, "$inc/dashlets/$name-dashlet/" . basename($file));
            }
        }
    }
    file_put_contents("$inc/dashlets/cryptodash-dashlet/config.php",
        "<?php return array('xi_api_key' => 'stub', 'xi_api_url' => 'http://localhost:8080/nagiosxi/api');");
    file_put_contents("$inc/dashlets/nagvismap-dashlet/config.php",
        '<?php return array("maps_dir" => ' . var_export($root . '/maps', true) . ');');
    file_put_contents($root . '/maps/datacentre.cfg', "define global {\nalias=Main data centre\n}\n");
    copy(__DIR__ . '/servicestatus.php', $root . '/nagiosxi/api/index.php');
    copy(__DIR__ . '/dashboard.php', $root . '/dashboard.php');
    file_put_contents($root . '/nagvis/frontend/nagvis-js/index.php',
        '<?php echo "<body style=\"background:#dde;font:16px sans-serif\">Stub NagVis: ", htmlspecialchars($_SERVER["QUERY_STRING"]);');
}
if (isset($argv[1]) && realpath($argv[0]) === __FILE__) {
    stub_build($argv[1]);
}
