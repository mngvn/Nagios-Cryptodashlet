<?php
/** Made-up XI API answer. */
header('Content-Type: application/json');
$state = isset($_GET['current_state']) ? (int) $_GET['current_state'] : 1;
mt_srand($state);
$hosts = array('web01', 'web02', 'db-primary', 'mail', 'edge-router');
$checks = array('HTTP', 'CPU Load', 'Disk /var', 'Memory', 'Ping');
$rows = array();
for ($i = 0; $i < ($state === 1 ? 14 : 6); $i++) {
    $rows[] = array(
        'host_name' => $hosts[mt_rand(0, 4)], 'service_description' => $checks[mt_rand(0, 4)],
        'last_state_change' => date('Y-m-d H:i:s', time() - mt_rand(600, 2600000)),
        'output' => 'Example output <b>not bold</b> from the check plugin', 'current_state' => $state,
        'problem_acknowledged' => $i % 5 === 0 ? 1 : 0, 'scheduled_downtime_depth' => 0,
    );
}
echo json_encode(array('recordcount' => count($rows), 'servicestatus' => $rows));
