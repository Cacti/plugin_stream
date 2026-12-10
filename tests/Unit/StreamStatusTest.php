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
 * Unit coverage for the up/down decision of Stream Devices.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/status.php';
});

it('marks Stream Devices down once no data arrived within their timeout', function () {
	$devices = array(
		array('id' => 1, 'stream_timeout' => 0, 'age' => '300'),
		array('id' => 2, 'stream_timeout' => 0, 'age' => '301'),
		array('id' => 3, 'stream_timeout' => 900, 'age' => '600'),
		array('id' => 4, 'stream_timeout' => 60, 'age' => '61'),
		array('id' => 5, 'stream_timeout' => 0, 'age' => '-4'),
		array('id' => 6, 'stream_timeout' => 0, 'age' => null),
	);

	$rows = stream_device_status_rows($devices, 300);

	expect(array_column($rows, 'status', 'host_id'))->toBe(array(
		1 => HOST_UP,
		2 => HOST_DOWN,
		3 => HOST_UP,
		4 => HOST_DOWN,
		5 => HOST_UP,
	));

	expect($rows[1]['message'])->toBe('No Stream data received for 301 seconds (timeout 300 seconds)');
	expect($rows[4]['message'])->toBe('Stream data received 0 seconds ago');
});

it('draws a status as a pill coloured by its device status class', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	expect(stream_status_pill('Running', 'deviceUp', 'Process <1>'))->toBe('<span class="ccPill ccPill--up" title="Process &lt;1&gt;">Running</span>');
	expect(stream_status_pill('Standby', 'deviceRecovering'))->toBe('<span class="ccPill ccPill--warn">Standby</span>');
	expect(stream_status_pill('Blocked', 'deviceDown'))->toContain('ccPill--down');
	expect(stream_status_pill('<b>Disabled</b>', 'deviceDisabled'))->toBe('<span class="ccPill ccPill--none">&lt;b&gt;Disabled&lt;/b&gt;</span>');
});