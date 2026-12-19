<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

beforeAll(function () {
	if (!function_exists('api_plugin_load_realms')) {
		function api_plugin_load_realms() {
		}
	}

	require_once __DIR__ . '/../../setup.php';
});

it('syncs stream_queries and triggers background template import during upgrade', function () {
	$saved       = $GLOBALS['config']['base_path'];
	$savedConfig = $GLOBALS['__test_config'] ?? null;
	$savedCalls  = $GLOBALS['__test_db_calls'] ?? null;
	$savedRoutes = $GLOBALS['__test_db_routes'] ?? null;
	$base        = sys_get_temp_dir() . '/stream_upg_sync_' . getmypid();

	@mkdir($base . '/plugins/stream/resource/stream_queries', 0755, true);
	@mkdir($base . '/resource/stream_queries', 0755, true);
	@symlink(__DIR__ . '/../../includes', $base . '/plugins/stream/includes');
	copy(__DIR__ . '/../../INFO', $base . '/plugins/stream/INFO');
	copy(__DIR__ . '/../../resource/stream_queries/telegraf_cpu.xml', $base . '/plugins/stream/resource/stream_queries/telegraf_cpu.xml');

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_config']       = array('path_php_binary' => PHP_BINARY);
	$GLOBALS['__test_db_calls']     = array();
	$GLOBALS['__test_db_routes']    = array(
		array('/SELECT version\s+FROM plugin_config/', '1.0.0'),
		array('/SELECT GET_LOCK/', 1),
	);

	try {
		test_set_current_page('stream.php');
		plugin_stream_check_upgrade();

		expect(is_file($base . '/resource/stream_queries/telegraf_cpu.xml'))->toBeTrue();

		$background = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'exec_background';
		}));
		expect($background)->toHaveCount(1)
			->and($background[0]['args'])->toContain('stream_import_templates.php');
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		$GLOBALS['__test_config']       = $savedConfig;
		$GLOBALS['__test_db_calls']     = $savedCalls;
		$GLOBALS['__test_db_routes']    = $savedRoutes;
		@unlink($base . '/resource/stream_queries/telegraf_cpu.xml');
		@rmdir($base . '/resource/stream_queries');
		@rmdir($base . '/resource');
		@unlink($base . '/plugins/stream/resource/stream_queries/telegraf_cpu.xml');
		@rmdir($base . '/plugins/stream/resource/stream_queries');
		@rmdir($base . '/plugins/stream/resource');
		@unlink($base . '/plugins/stream/includes');
		@unlink($base . '/plugins/stream/INFO');
		@rmdir($base . '/plugins/stream');
		@rmdir($base . '/plugins');
		@rmdir($base);
	}
});
