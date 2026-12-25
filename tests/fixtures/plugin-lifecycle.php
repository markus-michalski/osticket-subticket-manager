<?php
/**
 * Runs the plugin against the osTicket directory given as argument, for an
 * osTicket in the web directory /support/. Actions:
 *
 *   bootstrap                  start the plugin and print the panel of a ticket
 *   is-running                 print isRunning() before and after the start
 *   delete OPTION INSTANCES    delete the plugin instance as osTicket does and
 *                              print the events and queries as JSON. OPTION is
 *                              "Remove Data on Uninstall" (0 or 1), INSTANCES
 *                              the number of instances that are left
 */

[, $osTicketDir, $action] = $argv;

define('INCLUDE_DIR', $osTicketDir . '/include/');
define('ROOT_PATH', '/support/');
require dirname(__DIR__) . '/bootstrap.php';

$plugin = new TestableSubticketPlugin();

if ($action === 'delete') {
    $GLOBALS['__test_plugin'] = $plugin;
    $GLOBALS['__test_config'] = ['remove_data_on_uninstall' => (bool)$argv[3]];
    $GLOBALS['__test_instances'] = (int)$argv[4];
    $GLOBALS['__test_events'] = [];

    $instance = new PluginInstance();
    $GLOBALS['__test_plugin_config'] = new SubticketPluginConfig();
    $GLOBALS['__test_plugin_config']->setInstance($instance);
    $instance->delete();

    echo json_encode(['events' => $GLOBALS['__test_events'], 'queries' => get_test_db_queries()]);
    exit;
}

if ($action === 'is-running') {
    $before = SubticketPlugin::isRunning();
    $plugin->bootstrap();
    echo json_encode([$before, SubticketPlugin::isRunning()]);
    exit;
}

$__test_staff_permission = true;
$plugin->bootstrap();
$plugin->onTicketView(new Ticket(['ticket_id' => 1, 'dept_id' => 1]));
