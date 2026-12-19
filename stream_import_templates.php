<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Imports every Device Template in plugins/stream/templates.  The plugin
 * starts it in the background when it is installed; it can also be run by
 * hand after an upgrade:  php plugins/stream/stream_import_templates.php
 */

require(__DIR__ . '/../../include/cli_check.php');
require_once($config['library_path'] . '/poller.php');
require_once(__DIR__ . '/includes/install.php');

ini_set('max_execution_time', '0');

if (!register_process_start('stream', 'import_templates', 0, 3600)) {
	print 'NOTE: The Stream Device Templates are already being imported' . PHP_EOL;

	exit(0);
}

register_shutdown_function(static function (): void {
	if (function_exists('db_check_reconnect')) {
		db_check_reconnect();
	}
	unregister_process('stream', 'import_templates', 0);
});

$filter = '';

foreach (array_slice($_SERVER['argv'] ?? array(), 1) as $arg) {
	if (strpos($arg, '--template=') === 0) {
		$filter = substr($arg, 11);
	}
}

$start  = microtime(true);
$result = stream_import_templates(read_config_option('path_php_binary') ?: PHP_BINARY, $filter);

unregister_process('stream', 'import_templates', 0);

$message = sprintf('STREAM IMPORT: Time:%0.2f Imported:%d Failed:%d', microtime(true) - $start, cacti_sizeof($result['imported']), cacti_sizeof($result['failed']));

cacti_log($message, false, 'SYSTEM');

print $message . PHP_EOL;

exit(cacti_sizeof($result['failed']) ? 1 : 0);
