<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Stream Availability on the Device form, its copy to remote Data
 * Collectors, and the small helpers of the pages that show it.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/status.php';
	require_once __DIR__ . '/../../includes/attach.php';
});

beforeEach(function () {
	stream_test_reset_db();
});

afterEach(function () {
	$GLOBALS['__test_current_page'] = '';
	unset($GLOBALS['local_db_cnn_id']);
});

function stream_ui_columns(): array {
	return array('host.stream_availability' => true, 'host.stream_state' => true, 'host.stream_state_time' => true);
}

it('puts Stream Availability after Downed Device Detection when Cacti has its columns', function () {
	global $fields_host_edit;

	$base = array('availability_method' => array('method' => 'drop_array'), 'ping_method' => array('method' => 'drop_array'));

	$fields_host_edit = $base;
	stream_config_form();
	expect(array_keys($fields_host_edit))->toBe(array('availability_method', 'stream_timeout', 'ping_method'));

	$GLOBALS['__test_columns'] = stream_ui_columns();
	$fields_host_edit = $base;
	stream_config_form();

	expect(array_keys($fields_host_edit))->toBe(array('availability_method', 'stream_availability', 'stream_timeout', 'ping_method'))
		->and(array_keys($fields_host_edit['stream_availability']['array']))->toBe(array(STREAM_AVAIL_NONE, STREAM_AVAIL_AND, STREAM_AVAIL_OR));
});

it('saves Stream Availability only from the Device form', function () {
	$GLOBALS['__test_columns'] = stream_ui_columns();
	$GLOBALS['__test_request'] = array('stream_timeout' => '600', 'stream_availability' => '1');

	expect(stream_api_device_save(array('id' => 9)))->toBe(array('id' => 9));

	$GLOBALS['__test_current_page'] = 'host.php';

	expect(stream_api_device_save(array('id' => 9)))->toBe(array('id' => 9, 'stream_timeout' => '600', 'stream_availability' => '1'));
});

it('shows Stream Availability for polled Devices, and the timeout while it is used', function () {
	$GLOBALS['__test_request'] = array('id' => '9');
	$GLOBALS['__test_db_routes'] = array(array('/FROM stream_host_links\s+WHERE host_id = \?/', 1));

	ob_start();
	stream_host_edit_bottom();
	$script = ob_get_clean();

	expect($script)->toContain("$('#row_stream_availability').toggle(!stream);")
		->and($script)->toContain("($('#stream_availability').val() || '0') != '0'")
		->and($script)->toContain('toggle(true || stream');
});

it('copies the Stream Availability, state and time of a remote Data Collector\'s Devices to its own database', function () {
	$GLOBALS['__test_columns'] = stream_ui_columns();
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id, stream_availability, stream_state, stream_state_time\s+FROM host/', array(
			array('id' => 31, 'stream_availability' => 1, 'stream_state' => 2, 'stream_state_time' => 1700000000),
		)),
	);

	// The main server holds them already
	expect(stream_mirror_stream_state(1))->toBe(0);

	$GLOBALS['local_db_cnn_id'] = new stdClass();

	expect(stream_mirror_stream_state(2))->toBe(1);

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'SET stream_availability = ?, stream_state = ?, stream_state_time = ?') !== false;
	}));

	expect($writes[0]['params'])->toBe(array(1, 2, 1700000000, 31));
});

it('draws the helpers of the Stream pages', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on');

	ob_start();
	stream_automation_notice(3);
	expect(ob_get_clean())->toBe('');

	$GLOBALS['__test_config'] = array('stream_host_automation' => '');

	ob_start();
	stream_automation_notice(3);
	expect(ob_get_clean())->toContain("colspan='3'")->toContain('settings.php?tab=stream');

	ob_start();
	stream_status_styles();
	expect(ob_get_clean())->toContain('plugins/stream/css/stream.css');

	expect(stream_metrics_ignored_join())->toContain('LEFT JOIN stream_metrics_ignored AS smi')->toContain('smi.field = smu.field');

	expect(stream_attach_hostnames(array()))->toBe(array());

	$GLOBALS['__test_db_routes'] = array(array('/SELECT id, hostname\s+FROM host/', array(array('id' => 4, 'hostname' => '10.0.0.4'))));

	expect(stream_attach_hostnames(array('4')))->toBe(array(4 => '10.0.0.4'));
});