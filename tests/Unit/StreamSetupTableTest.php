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
 * Unit coverage for stream_setup_table() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/database.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();
});

it('creates every stream table via the plugin table-creation API', function () {
	stream_setup_table();

	$createdTables = array_values(array_map(function ($call) {
		return $call['table'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	})));

	expect($createdTables)->toEqualCanonicalizing(array(
		'stream_providers',
		'stream_receivers',
		'stream_providers_templates',
		'stream_metrics',
		'stream_metrics_last',
		'stream_hosts',
		'stream_classes_detected',
	));

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'api_plugin_db_table_create') {
			expect($call['plugin'])->toBe('stream');
		}
	}
});

it('seeds the 4 built-in stream providers and their default receivers', function () {
	stream_setup_table();

	$providerSeeds = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INTO stream_providers') !== false;
	});

	expect($providerSeeds)->toHaveCount(4);

	$receiverSeeds = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INTO stream_receivers') !== false;
	});

	expect($receiverSeeds)->toHaveCount(4);
});
