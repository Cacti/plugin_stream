<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for stream_setup_table() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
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

	expect($createdTables)->toContain('stream_providers');
	expect($createdTables)->toContain('stream_receivers');
	expect($createdTables)->toContain('stream_metrics');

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
