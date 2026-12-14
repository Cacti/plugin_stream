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

// The pill and autocomplete cases set the theme, settings and query answers
beforeEach(function () {
	stream_test_reset_db();
});

afterEach(function () {
	stream_test_reset_db();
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

it('counts no Stream Devices, instead of failing, when their query fails', function () {
	$GLOBALS['__test_db_routes'] = array(array('/FROM host AS h/', false));

	expect(stream_update_device_status(1))->toBe(array('up' => 0, 'down' => 0));
});

it('draws a status as Cacti\'s device status pill of its device status class', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	expect(stream_status_pill('Running', 'deviceUp', 'Process <1>'))->toBe('<span class="deviceStatus streamPill deviceUp" title="Process &lt;1&gt;">Running</span>');
	expect(stream_status_pill('Standby', 'deviceRecovering'))->toBe('<span class="deviceStatus streamPill deviceRecovering">Standby</span>');
	expect(stream_status_pill('<b>Disabled</b>', 'deviceDisabled'))->toBe('<span class="deviceStatus streamPill deviceDisabled">&lt;b&gt;Disabled&lt;/b&gt;</span>');
	expect(stream_status_pill('Unchecked', ''))->toBe('<span class="deviceStatus streamPill deviceUnknown">Unchecked</span>');
	expect(stream_status_pill('Odd', 'x" onclick="y'))->toBe('<span class="deviceStatus streamPill deviceUnknown">Odd</span>');
});

it('lists matching senders for the Device autocomplete, All first and labels escaped, from an allowed table only', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$queries = array();

	$GLOBALS['__test_db_routes'] = array(array('/SELECT DISTINCT host/', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return array(array('host' => 'r1&lab'));
	}));

	ob_start();
	stream_ajax_senders('host; DROP TABLE host');
	$json = json_decode(ob_get_clean(), true);

	expect($json[0]['id'])->toBe('-1');
	expect($json[1])->toBe(array('label' => 'r1&amp;lab', 'value' => 'r1&amp;lab', 'id' => 'r1&lab'));
	expect($queries[0])->toContain('FROM stream_metrics_last');

	ob_start();
	stream_ajax_senders('stream_hosts');
	ob_end_clean();

	expect($queries[1])->toContain('FROM stream_hosts');
});

it('autocompletes Device filters on Cacti 1.3, and on 1.2 unless the Classic theme or the setting turns it off', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	expect(stream_autocomplete_enabled('1.3.0'))->toBeTrue();
	expect(stream_autocomplete_enabled('1.2.32'))->toBeTrue();

	$GLOBALS['__test_config']['autocomplete_enabled'] = '0';
	expect(stream_autocomplete_enabled('1.2.32'))->toBeFalse();
	expect(stream_autocomplete_enabled('1.3.0'))->toBeTrue();

	$GLOBALS['__test_config']['autocomplete_enabled'] = '1';
	$GLOBALS['__test_theme'] = 'classic';
	expect(stream_autocomplete_enabled('1.2.32'))->toBeFalse();
});

it('draws a Device filter as the select2 callback dropdown, or as every choice without autocomplete', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$listed = false;
	$options = function () use (&$listed) {
		$listed = true;

		return array('r1' => 'r1', 'r<2>' => 'r<2>');
	};

	ob_start();
	stream_device_filter('host', 'ajax_senders', 'r<2>', 'r<2>', $options, true);
	$html = ob_get_clean();

	expect($html)->toBe("<select id='host' name='host' class='select2-callback' data-action='ajax_senders'><option value='r&lt;2&gt;' selected>r&lt;2&gt;</option></select>");
	expect($listed)->toBeFalse();

	ob_start();
	stream_device_filter('host', 'ajax_senders', '-1', '', $options, true);
	expect(ob_get_clean())->toContain("<option value='-1' selected>All</option>");

	ob_start();
	stream_device_filter('host', 'ajax_senders', 'r<2>', 'r<2>', $options, false);
	$html = ob_get_clean();

	expect($html)->not->toContain('select2-callback');
	expect($html)->toContain("<option value='-1'>All</option>");
	expect($html)->toContain("<option value='r1'>r1</option>");
	expect($html)->toContain("<option value='r&lt;2&gt;' selected>r&lt;2&gt;</option>");
});

it('lists the Devices the user may see for the Device autocomplete, searching hostname and description', function () {
	require_once __DIR__ . '/../../includes/functions.php';

	$GLOBALS['__test_config']['autocomplete_rows'] = '15';
	$GLOBALS['__test_allowed_devices'] = array(array('id' => 7, 'description' => 'Core & Edge'));

	ob_start();
	stream_ajax_devices('h.availability_method != 13', true);
	$json = json_decode(ob_get_clean(), true);

	expect($json)->toBe(array(
		array('label' => 'All', 'value' => 'All', 'id' => '-1'),
		array('label' => 'Core &amp; Edge', 'value' => 'Core &amp; Edge', 'id' => 7),
	));
	expect($GLOBALS['__test_allowed_devices_call'])->toBe(array('where' => 'h.availability_method != 13', 'order' => 'description', 'limit' => '15'));

	ob_start();
	stream_ajax_devices('', false);
	$json = json_decode(ob_get_clean(), true);

	expect($json)->toHaveCount(1);
	expect($json[0]['id'])->toBe(7);

	$GLOBALS['__test_filter_request']['term'] = "co're";

	ob_start();
	stream_ajax_devices('h.id > 0', true);
	$json = json_decode(ob_get_clean(), true);

	expect(array_column($json, 'id'))->toBe(array(7));
	expect($GLOBALS['__test_allowed_devices_call']['where'])->toBe("h.id > 0 AND (h.hostname LIKE '%co\\'re%' OR h.description LIKE '%co\\'re%')");
});