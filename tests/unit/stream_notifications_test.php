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

	function admin_notification_hash($id) {
		return 'hash:' . $id;
	}

	function admin_notification_parse_pattern($pattern) {
		return substr($pattern, -1) == '*' ? array(rtrim($pattern, '*'), 'prefix') : array($pattern, 'exact');
	}
}

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['stream_test_an'] = array('available' => true, 'calls' => array());
});

afterEach(function () {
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

it('maps the ids earlier versions and Cacti\'s upgrade discovered to the ids raised now', function () {
	expect(stream_notification_current_id('stream_ambiguous_vmhost5'))->toBe('stream_ambiguous:vmhost5');
	expect(stream_notification_current_id('stream_ambiguous:vmhost5'))->toBe('stream_ambiguous:vmhost5');
	expect(stream_notification_current_id('stream_refused_network_4'))->toBe('stream_refused_network:4');
	expect(stream_notification_current_id('stream_refused_4'))->toBe('stream_refused:4');
	expect(stream_notification_current_id('stream_sparkplug_alias_node_1'))->toBe('stream_sparkplug_alias:node_1');
	expect(stream_notification_current_id('stream_ignore_3_host_a'))->toBe('stream_ignore:3:host_a');
	expect(stream_notification_current_id('stream_statsd_cap_udp_1_' . md5('x')))->toBe('stream_statsd_cap:udp_1:' . md5('x'));
	expect(stream_notification_current_id('stream_core_support'))->toBe('stream_core_support');
	expect(stream_notification_current_id('stream_something_else'))->toBe('');
});

it('registers every pattern for the plugin, then moves the discovered ids of stream and unknown to them', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM admin_notifications\s+WHERE discovered = \?/', fn () => array(
			array('id' => 7, 'pattern' => 'stream_ambiguous_vmhost6', 'source' => 'unknown', 'custom' => 'on'),
			array('id' => 9, 'pattern' => 'stream_ambiguous_vmhost5', 'source' => 'stream', 'custom' => ''),
			array('id' => 11, 'pattern' => 'unrelated_notification', 'source' => 'unknown', 'custom' => ''),
		)),
		array('/FROM admin_notifications_state\s+WHERE notification_id/', fn ($sql, $params) => array(array('last_logged' => 100, 'last_sent' => 90 + $params[0], 'pending_logged' => 0, 'pending_sent' => 0))),
		array('/WHERE pattern = \?\s+AND match_type = \?/', 0),
		array('/WHERE id != \?/', 40),
	);

	stream_notifications_register();

	$calls     = $GLOBALS['stream_test_an']['calls'];
	$registers = array_values(array_filter($calls, fn ($call) => $call[0] == 'register'));

	expect(array_column($registers, 1))->toBe(array_keys(stream_notifications()));
	expect(array_unique(array_column($registers, 4)))->toBe(array('stream'));
	expect(array_unique(array_column($registers, 5)))->toBe(array(true));

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] == 'db_execute_prepared'));

	// the override keeps its settings under the current id, owned by the plugin
	expect($writes[0]['sql'])->toContain('UPDATE admin_notifications');
	expect($writes[0]['params'])->toBe(array('stream_ambiguous:vmhost6', 'stream', 0, 7));
	expect($writes[2]['params'])->toBe(array('hash:stream_ambiguous:vmhost6', 7, 'stream_ambiguous:vmhost6', 100, 97, 0, 0));

	// the unchanged one gives its state to the wildcard and is removed
	expect($writes[4]['params'])->toBe(array('hash:stream_ambiguous:vmhost5', 40, 'stream_ambiguous:vmhost5', 100, 99, 0, 0));
	expect(end($calls))->toBe(array('delete', array(9)));
	expect(cacti_sizeof($writes))->toBe(5);
});

it('registers the patterns before raising while any is missing, and remembers only a complete registration', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT COUNT\(\*\)\s+FROM admin_notifications/', cacti_sizeof(stream_notifications()) - 1, 3),
		array('/SELECT COUNT\(\*\)\s+FROM admin_notifications/', cacti_sizeof(stream_notifications())),
	);

	// the first registration does not complete, so the next notification tries again
	expect(stream_notify('stream_ambiguous', 'vmhost5'))->toBeTrue();
	expect(stream_notify('stream_ambiguous', 'vmhost6'))->toBeTrue();
	expect(stream_notify('stream_ambiguous', 'vmhost7'))->toBeTrue();

	$checks    = array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'COUNT(*)') !== false);
	$registers = array_filter($GLOBALS['stream_test_an']['calls'], fn ($call) => $call[0] == 'register');

	expect(cacti_sizeof($checks))->toBe(4);
	expect(cacti_sizeof($registers))->toBe(2 * cacti_sizeof(stream_notifications()));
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
