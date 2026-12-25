<?php
/**
 * Runs the plugin against the osTicket directory given as argument, for an
 * osTicket in the web directory /support/. Actions:
 *
 *   bootstrap                  start the plugin and print the panel of a ticket
 *   is-running                 print isRunning() before and after the start
 *   delete-plugin INSTANCE...    delete the plugin as osTicket does
 *   delete-instance INSTANCE...  delete the first instance only
 *   delete-other                 delete the plugin with the ID 2
 *
 * INSTANCE is the ID of the plugin it belongs to (this plugin has the ID 1) and
 * its option "Remove Data on Uninstall", for example 1:on. The last three print
 * the queries and the warnings in osTicket's system log as JSON.
 */

[, $osTicketDir, $action] = $argv;

define('INCLUDE_DIR', $osTicketDir . '/include/');
define('ROOT_PATH', '/support/');
require dirname(__DIR__) . '/bootstrap.php';

$plugin = new TestableSubticketPlugin();

if (strpos($action, 'delete-') === 0) {
    $GLOBALS['__test_plugin'] = $plugin;
    $GLOBALS['__test_warnings'] = [];
    $GLOBALS['__test_instances'] = array_map(function (string $instance): PluginInstance {
        [$pluginId, $option] = explode(':', $instance);
        $config = new SubticketPluginConfig();
        $config->values = ['remove_data_on_uninstall' => $option === 'on'];

        return new PluginInstance((int)$pluginId, $config);
    }, array_slice($argv, 3));

    // osTicket does this for every installed plugin, even if it is disabled
    $plugin->init();
    if ($action === 'delete-instance') {
        $GLOBALS['__test_instances'][0]->delete();
    } else {
        $deleted = new Plugin();
        $deleted->id = $action === 'delete-other' ? 2 : 1;
        $deleted->delete();
    }

    echo json_encode([
        'queries' => array_column(get_test_db_queries(), 'query'),
        'warnings' => $GLOBALS['__test_warnings'],
    ]);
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
