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
 * The receiver service drops root for the Cacti account before it loads
 * Cacti, and refuses to run as root when it cannot.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/privileges.php';
});

function stream_test_passwd(array $accounts): callable {
	return function ($name) use ($accounts) {
		return isset($accounts[$name]) ? array('name' => $name, 'uid' => $accounts[$name][0], 'gid' => $accounts[$name][1]) : false;
	};
}

function stream_test_posix(array &$calls, array $results = array()): array {
	$state = array('uid' => 0, 'euid' => 0, 'gid' => 0, 'egid' => 0);
	$posix = array();

	foreach (array('initgroups', 'setgid', 'setuid', 'seteuid') as $name) {
		$posix[$name] = function (...$args) use ($name, &$calls, &$state, $results) {
			$calls[] = array($name, $args);
			$ok      = $results[$name] ?? ($name != 'seteuid');

			if ($ok && $name == 'setgid') {
				$state['gid'] = $state['egid'] = $args[0];
			} elseif ($ok && $name == 'setuid') {
				$state['uid'] = $state['euid'] = $args[0];
			}

			return $ok;
		};
	}

	$posix['geteuid'] = function () use (&$state) { return $state['euid']; };
	$posix['getuid']  = function () use (&$state) { return $state['uid']; };
	$posix['getgid']  = function () use (&$state) { return $state['gid']; };
	$posix['getegid'] = function () use (&$state) { return $state['egid']; };

	return $posix;
}

it('runs as the account it is told, and never as root', function () {
	$passwd = stream_test_passwd(array('root' => array(0, 0), 'cacti' => array(990, 990), 'apache' => array(48, 48)));
	$none   = fn ($path) => false;

	expect(stream_service_user('/cacti', 'cacti', 'apache', $passwd, $passwd, $none)['uid'])->toBe(990)
		->and(stream_service_user('/cacti', '', 'cacti', $passwd, $passwd, $none)['uid'])->toBe(990)
		->and(stream_service_user('/cacti', 'root', '', $passwd, $passwd, $none))->toContain('is root')
		->and(stream_service_user('/cacti', 'nobody-here', '', $passwd, $passwd, $none))->toContain('does not exist');
});

it('finds the account that owns the rra directory, then a common web server account', function () {
	$passwd = stream_test_passwd(array('root' => array(0, 0), 'cactiuser' => array(1001, 1001), 'www-data' => array(33, 33)));
	$getpwuid = fn ($uid) => $uid == 1001 ? array('name' => 'cactiuser', 'uid' => 1001, 'gid' => 1001) : false;

	expect(stream_service_user('/cacti', '', '', $passwd, $getpwuid, fn ($path) => $path == '/cacti/rra' ? 1001 : false)['name'])->toBe('cactiuser')
		->and(stream_service_user('/cacti', '', '', $passwd, $getpwuid, fn ($path) => 0)['name'])->toBe('www-data')
		->and(stream_service_user('/cacti', '', '', stream_test_passwd(array('root' => array(0, 0))), $getpwuid, fn ($path) => 0))->toContain('No web server account');
});

it('drops the groups, then the group, then the user, for good', function () {
	$calls = array();
	$posix = stream_test_posix($calls);

	expect(stream_drop_privileges(array('name' => 'apache', 'uid' => 48, 'gid' => 48), $posix))->toBe('');
	expect(array_column($calls, 0))->toBe(array('initgroups', 'setgid', 'setuid', 'seteuid'));
	expect($calls[3][1])->toBe(array(0));
});

it('refuses to go on as root when a step fails or root can be regained', function () {
	$user = array('name' => 'apache', 'uid' => 48, 'gid' => 48);

	$calls = array();
	expect(stream_drop_privileges($user, stream_test_posix($calls, array('setgid' => false))))->toContain('group');
	expect(array_column($calls, 0))->not->toContain('setuid');

	$calls = array();
	expect(stream_drop_privileges($user, stream_test_posix($calls, array('setuid' => false))))->toContain('user');

	$calls = array();
	expect(stream_drop_privileges($user, stream_test_posix($calls, array('seteuid' => true))))->toContain('regained');

	$calls = array();
	expect(stream_drop_privileges(array('name' => 'root', 'uid' => 0, 'gid' => 0), stream_test_posix($calls)))->not->toBe('');
	expect($calls)->toBe(array());
});

it('has nothing to drop when not started as root', function () {
	$calls = array();
	$posix = stream_test_posix($calls);

	$posix['geteuid'] = fn () => 48;

	expect(stream_drop_privileges(array('name' => 'apache', 'uid' => 48, 'gid' => 48), $posix))->toBe('')
		->and($calls)->toBe(array());
});

it('reads --user wherever init.d, systemd or rc put it', function () {
	expect(stream_service_arguments(array('start', '--user=cacti')))->toBe(array('user' => 'cacti', 'command' => 'start'))
		->and(stream_service_arguments(array('--user=cacti', 'Restart')))->toBe(array('user' => 'cacti', 'command' => 'restart'))
		->and(stream_service_arguments(array('stop', '--user', 'www')))->toBe(array('user' => 'www', 'command' => 'stop'))
		->and(stream_service_arguments(array('--systemd')))->toBe(array('user' => '', 'command' => ''));
});

it('drops privileges in every service script before Cacti is loaded, without a hard-coded account', function () {
	foreach (array('service/stream-receiver', 'service/stream-receiver-freebsd', 'stream_receiver.php') as $file) {
		$source = plugin_test_read_source($file);

		$drop = strpos($source, 'stream_service_drop_privileges(');
		$load = strpos($source, "/include/cli_check.php'");

		expect($drop)->not->toBeFalse()->toBeLessThan($load);
		expect($source)->not->toContain('$webuser')->not->toContain('posix_seteuid');
	}

	// Like Cacti core's cactid.service, systemd starts it as the web account, so no plugin PHP ever runs as root
	expect(plugin_test_read_source('service/stream-receiver.service'))->toMatch('/^User=\S+$/m')->toMatch('/^Group=\S+$/m');
	expect(plugin_test_read_source('service/cacti-stream-receiver'))->toContain('--user=${cacti_stream_receiver_account}');
});
