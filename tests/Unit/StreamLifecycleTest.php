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

it('does not error on uninstall', function () {
	expect(fn () => plugin_stream_uninstall())->not->toThrow(Throwable::class);
});

it('reports the config as always valid', function () {
	expect(plugin_stream_check_config())->toBeTrue();
});

it('reports the upgrade as always false', function () {
	expect(plugin_stream_upgrade())->toBeFalse();
});
