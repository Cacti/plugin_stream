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

it('registers every pattern for the plugin and removes the per instance patterns earlier versions discovered', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM admin_notifications\s+WHERE BINARY source = \?\s+AND discovered/', fn () => array(array('id' => 7), array('id' => 9))),
	);

	stream_notifications_register();

	$calls     = $GLOBALS['stream_test_an']['calls'];
	$registers = array_values(array_filter($calls, fn ($call) => $call[0] == 'register'));

	expect(array_column($registers, 1))->toBe(array_keys(stream_notifications()));
	expect(array_unique(array_column($registers, 4)))->toBe(array('stream'));
	expect(array_unique(array_column($registers, 5)))->toBe(array(true));
	expect(end($calls))->toBe(array('delete', array(7, 9)));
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
