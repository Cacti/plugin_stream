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
 * Unit coverage for plugin_stream_version() and the plugin lifecycle
 * contract wrappers (plugin_stream_uninstall/check_config/upgrade) in
 * setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']                      = array();
	$GLOBALS['__test_current_page']                  = 'graphs.php';
	$GLOBALS['__test_db_fetch_cell_prepared_return']  = '';
});

it('parses the plugin INFO file into an info array', function () {
	$info = plugin_stream_version();

	expect($info)->toBeArray();
	expect($info)->toHaveKey('name');
	expect($info)->toHaveKey('version');
	expect($info['name'])->toBe('stream');
});

it('declares the Cacti floor in INFO as a bare version that Cacti 1.2 can compare', function () {
	// Cacti 1.2 passes compat straight to cacti_version_compare(), which does not
	// parse an operator, so ">=1.2.32" read as lower than every release.
	$info = parse_ini_file(__DIR__ . '/../../INFO', true, INI_SCANNER_RAW);

	expect($info['info']['compat'])->toBe('1.2.32');
});

it('does not error on uninstall', function () {
	expect(fn () => plugin_stream_uninstall())->not->toThrow(Throwable::class);
});

it('removes its settings and unused data input methods on uninstall, keeping those data sources use', function () {
	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id\s+FROM data_input\s+WHERE hash/', fn ($sql, $params) => $params[0] == '7ed649bfa9cd627d7482b7700e88db53' ? 31 : 32),
		array('/FROM data_template_data\s+WHERE data_input_id/', fn ($sql, $params) => $params[0] == 31 ? 4 : 0),
	);

	plugin_stream_uninstall();

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'DELETE') === 0));

	expect($writes[0]['sql'])->toContain("name LIKE 'stream\\_%'");
	expect($writes[1]['sql'])->toContain('FROM settings_user');
	expect($writes[1]['sql'])->toContain("name LIKE 'stream\\_dashboard\\_%'");
	expect($writes[2]['params'])->toBe(array('stream_intropage_sync'));
	expect(array_column(array_slice($writes, 3), 'params'))->toBe(array(array(32), array(32)));

	stream_test_reset_db();
});

it('reports the config as valid on a Cacti with Stream Device support', function () {
	expect(plugin_stream_check_config())->toBeTrue();
});

it('reports the upgrade as always false', function () {
	expect(plugin_stream_upgrade())->toBeFalse();
});
