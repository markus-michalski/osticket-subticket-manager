<?php
/**
 * Staff queue page for PHP's built-in web server, which reports the response
 * headers, unlike the command line. The content type comes from the URL.
 */

require dirname(__DIR__) . '/bootstrap.php';

$_SERVER['SCRIPT_NAME'] = '/scp/tickets.php';
(new TestableSubticketPlugin())->bootstrap();

header('Content-Type: ' . $_GET['type']);
echo 'content';
