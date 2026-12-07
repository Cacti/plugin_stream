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
 * The plugin refuses a Cacti without Stream Device support instead of
 * defining core's constants itself.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

it('finds nothing missing on a Cacti with Stream Device support', function () {
	expect(stream_core_missing())->toBe(array())
		->and(stream_core_support_error(array()))->toBe('');
});

it('lists the constants and api_device_is_stream() an older Cacti lacks', function () {
	$missing = stream_core_missing(fn ($name) => $name != 'AVAIL_STREAM', fn ($name) => false);

	expect($missing)->toBe(array('AVAIL_STREAM', 'api_device_is_stream()'))
		->and(stream_core_support_error($missing))->toContain('Stream Device support');
});

it('no longer defines core constants of its own', function () {
	expect(file_exists(__DIR__ . '/../../includes/constants.php'))->toBeFalse();

	foreach (glob(__DIR__ . '/../../{,includes/}*.php', GLOB_BRACE) as $file) {
		expect(file_get_contents($file))->not->toMatch("/define\\(\\s*'(AVAIL_STREAM|DATA_INPUT_TYPE_STREAM)/");
	}
});
