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
 * Unit coverage for the plugin's Administrative Notifications: the ids it
 * raises, and their registration on install and upgrade and removal on
 * uninstall.  Cacti's Administrative Notification API is stood in for here;
 * it reports the tables missing unless a test sets
 * $GLOBALS['stream_test_an']['available'], so other tests see a Cacti
 * without it.
 */

if (!function_exists('admin_notifications_available')) {
	function admin_notifications_available($reset = false) {
		return !empty($GLOBALS['stream_test_an']['available']);
	}

	function admin_notification_find($id) {
		return $GLOBALS['stream_test_an']['matches'][$id] ?? [];
	}

	function admin_notification_db() {
		return false;
	}

	function admin_notification_register($pattern, $name = '', $frequency = 0, $source = 'core', $enabled = true, $replace = false, $discovered = false) {
		$GLOBALS['stream_test_an']['calls'][] = array('register', $pattern, $name, $frequency, $source, $replace);

		return true;
	}

	function admin_notification_delete($ids) {
		$GLOBALS['stream_test_an']['calls'][] = array('delete', $ids);
	}

	function admin_notification_unregister($source, $pattern = '') {
		$GLOBALS['stream_test_an']['calls'][] = array('unregister', $source);
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	unset($GLOBALS['stream_notifications_checked']);
	stream_test_reset_db();

	$GLOBALS['stream_test_an'] = array('available' => true, 'calls' => array());
});

afterEach(function () {
	unset($GLOBALS['stream_notifications_checked']);
	$GLOBALS['stream_test_an'] = array();

	stream_test_reset_db();
});

it('raises a notification about an instance under its pattern, keeping the instance out of the pattern', function () {
	expect(stream_notification_id('stream_ambiguous', 'vmhost5'))->toBe('stream_ambiguous:vmhost5');
	expect(stream_notification_id('stream_refused_network', 12))->toBe('stream_refused_network:12');
	expect(stream_notification_id('stream_core_support', 'ignored'))->toBe('stream_core_support');
});

it('matches each id to its own pattern only, as Cacti prefers the longest matching prefix', function () {
	$patterns = array_keys(stream_notifications());

	foreach ($patterns as $pattern) {
		$name = rtrim($pattern, ':*');
		$id   = stream_notification_id($name, 'vmhost5');

		$matches = array_filter($patterns, function ($other) use ($id) {
			return substr($other, -1) == '*' ? strncmp($id, rtrim($other, '*'), strlen(rtrim($other, '*'))) === 0 : $id === $other;
		});

		expect(array_values($matches))->toBe(array($pattern));
	}
});

it('registers every pattern for the plugin and removes the per instance patterns earlier versions discovered', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM admin_notifications\s+WHERE BINARY source IN \(\?, \?\)\s+AND discovered/', fn () => array(
			array('id' => 7, 'pattern' => 'stream_ambiguous_vmhost5', 'source' => 'stream'),
			array('id' => 8, 'pattern' => 'streaming_other', 'source' => 'unknown'),
			array('id' => 9, 'pattern' => 'stream_refused_network_4', 'source' => 'unknown'),
			array('id' => 10, 'pattern' => 'stream_ambiguous:vmhost6', 'source' => 'unknown'),
			array('id' => 11, 'pattern' => 'stream_unrelated', 'source' => 'unknown'),
		)),
	);

	stream_notifications_register();

	$calls     = $GLOBALS['stream_test_an']['calls'];
	$registers = array_values(array_filter($calls, fn ($call) => $call[0] == 'register'));

	expect(array_column($registers, 1))->toBe(array_keys(stream_notifications()));
	expect(array_unique(array_column($registers, 4)))->toBe(array('stream'));
	expect(array_unique(array_column($registers, 5)))->toBe(array(true));
	expect(end($calls))->toBe(array('delete', array(7, 9, 10)));
});

it('registers nothing while Cacti has no Administrative Notification tables', function () {
	$GLOBALS['stream_test_an']['available'] = false;

	stream_notifications_register();

	expect($GLOBALS['stream_test_an']['calls'])->toBe(array());
});

it('removes its notifications on uninstall', function () {
	plugin_stream_uninstall();

	expect($GLOBALS['stream_test_an']['calls'])->toBe(array(array('unregister', 'stream')));
});

it('registers missing patterns even when the first notification already has an exact match', function () {
	$GLOBALS['stream_test_an']['matches']['stream_unknown'] = ['id' => 4];

	stream_notify('stream_unknown');

	expect(array_column($GLOBALS['stream_test_an']['calls'], 1))->toContain('stream_ambiguous:*');
});

it('keeps the disabled exact notification and its debounce history', function (string $name, string $instance, string $legacy) {
	$GLOBALS['__test_db_routes'] = [
		['/FROM admin_notifications.*match_type = "exact"/s', fn ($sql, $params) => in_array($legacy, $params, true) ? $legacy : false],
	];
	$GLOBALS['stream_test_an']['debounce'] = fn ($id) => $id !== $legacy;

	expect(stream_notify($name, $instance))->toBeFalse()
		->and(stream_notify($name, 'another'))->toBeTrue();
})->with([
	['stream_ambiguous', 'vmhost5', 'stream_ambiguous_vmhost5'],
	['stream_ignore', '1:host_2:3', 'stream_ignore_1_host_2:3'],
	['stream_statsd_cap', 'UDP/MQTT/AMQP:abc', 'stream_statsd_cap_UDP/MQTT/AMQP_abc'],
]);

it('keeps the old debounce id on a core without notification tables', function () {
	$GLOBALS['stream_test_an']['available'] = false;
	$GLOBALS['stream_test_an']['debounce']  = fn ($id) => $id !== 'stream_ignore_2_host:3';

	expect(stream_notify('stream_ignore', '2:host:3'))->toBeFalse()
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('debounces under the stored spelling of an exact match', function () {
	$GLOBALS['__test_db_routes'] = [
		['/FROM admin_notifications.*match_type = "exact"/s', fn () => 'stream_ambiguous_VMHOST6'],
	];
	$GLOBALS['stream_test_an']['debounce'] = fn ($id) => $id !== 'stream_ambiguous_VMHOST6';

	expect(stream_notify('stream_ambiguous', 'vmhost6'))->toBeFalse();
});

it('prefers the current id when both spellings have custom settings', function () {
	$current = 'stream_ambiguous:vmhost5';
	$legacy  = 'stream_ambiguous_vmhost5';
	$GLOBALS['__test_db_routes'] = [
		['/FROM admin_notifications.*ORDER BY pattern = \? DESC/s', fn ($sql, $params) => $params[2] ?? false],
	];
	$GLOBALS['stream_test_an']['debounce'] = fn ($id) => $id !== $current;

	expect(stream_notify('stream_ambiguous', 'vmhost5'))->toBeFalse()
		->and(array_column($GLOBALS['__test_db_calls'], 'params'))->toContain([$current, $legacy, $current]);
});

it('keeps the old id when an administrator made a pattern of it', function ($pattern, $expected) {
	$GLOBALS['__test_db_routes'] = [
		['/FROM admin_notifications.*match_type = "prefix"/s', fn () => $pattern],
	];
	$GLOBALS['stream_test_an']['debounce'] = fn ($id) => $id !== $expected;

	expect(stream_notify('stream_ambiguous', 'vmhost5'))->toBeFalse();
})->with([
	'every instance'      => ['stream_ambiguous_', 'stream_ambiguous_vmhost5'],
	'some instances'      => ['stream_ambiguous_vm', 'stream_ambiguous_vmhost5'],
	'the current pattern' => ['stream_ambiguous:', 'stream_ambiguous:vmhost5'],
	'no pattern'          => ['', 'stream_ambiguous:vmhost5'],
]);
