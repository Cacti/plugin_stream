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

/*
 * Integration coverage for plugin_stream_install(): verifies every hook
 * and the realm the plugin depends on at runtime are actually registered,
 * together with its full table set, in a single end-to-end pass.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']          = array();
	$GLOBALS['__test_registered_hooks']  = array();
	$GLOBALS['__test_registered_realms'] = array();
});

it('registers every hook stream depends on, its realm, and provisions its tables', function () {
	plugin_stream_install();

	$hooks = array();
	foreach ($GLOBALS['__test_registered_hooks'] as $registered) {
		$hooks[$registered['hook']] = $registered;
	}

	$expectedHooks = array(
		'config_arrays'        => 'stream_config_arrays',
		'draw_navigation_text' => 'stream_draw_navigation_text',
		'config_settings'      => 'stream_config_settings',
		'poller_bottom'        => 'stream_poller_bottom',
	);

	foreach ($expectedHooks as $expected => $expectedFunction) {
		expect($hooks)->toHaveKey($expected);
		expect($hooks[$expected]['plugin'])->toBe('stream');
		expect($hooks[$expected]['function'])->toBe($expectedFunction);
		expect($hooks[$expected]['file'])->toBe('setup.php');
	}

	expect($hooks)->toHaveKey('run_data_query');
	expect($hooks['run_data_query']['function'])->toBe('stream_run_data_query');
	expect($hooks['run_data_query']['file'])->toBe('includes/data_query.php');

	expect($GLOBALS['__test_registered_realms'])->toHaveCount(1);
	expect($GLOBALS['__test_registered_realms'][0]['file'])->toBe('stream_providers.php,stream_receivers.php,stream_devices.php,stream_metrics.php,stream_templates.php');

	$createdTables = array_values(array_unique(array_map(function ($call) {
		return $call['table'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	}))));

	expect($createdTables)->toEqualCanonicalizing(array(
		'stream_providers',
		'stream_receivers',
		'stream_providers_templates',
		'stream_metrics',
		'stream_metrics_last',
		'stream_hosts',
		'stream_classes_detected',
	));
});
