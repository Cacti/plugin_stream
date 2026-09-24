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
 * Unit coverage for plugin_stream_check_upgrade() in setup.php: the
 * page-guard, the no-drift branch, and the version-drift branch (which
 * updates plugin_config and re-runs table setup).
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']                     = array();
	$GLOBALS['__test_current_page']                 = '';
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
});

it('does nothing on a page that does not need the version check', function () {
	test_set_current_page('graphs.php');

	plugin_stream_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('does nothing further when the stored version already matches', function () {
	$info = plugin_stream_version();

	test_set_current_page('stream.php');
	stream_test_set_db_fetch_cell_prepared_return($info['version']);

	plugin_stream_check_upgrade();

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	});

	expect($writes)->toBeEmpty();
});

it('updates plugin_config and re-runs table setup when the version drifts', function () {
	$info = plugin_stream_version();

	test_set_current_page('plugins.php');
	stream_test_set_db_fetch_cell_prepared_return('0.0.0');

	plugin_stream_check_upgrade();

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($updates)->toHaveCount(1);
	expect($updates[0]['params'])->toBe(array(
		$info['version'],
		$info['longname'],
		$info['author'],
		$info['homepage'],
		$info['name'],
	));

	$tableCreates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	});

	expect($tableCreates)->not->toBeEmpty();
});
