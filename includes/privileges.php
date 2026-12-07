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
 * The receiver service is started by init.d, systemd or FreeBSD's rc as
 * root, but must run as the account Cacti's poller and web server use: it
 * writes Cacti's log and runs the PHP binary named in Cacti's settings.
 * This file has no Cacti dependencies, so the service can drop its
 * privileges before it loads Cacti.
 */

/* Accounts web servers commonly run as, tried in order when none is configured */
const STREAM_SERVICE_USERS = array('apache', 'www-data', 'www', 'nginx', 'wwwrun', 'http');

/**
 * Reads the receiver service's arguments.  init.d passes the command first,
 * as in 'stream-receiver start --user=cacti', and getopt() stops at the
 * first argument that is not an option, so --user is looked for anywhere.
 *
 * @param array $argv The arguments, without the script name.
 *
 * @return array user (the --user account, or '') and command (the first
 *               argument that is not an option, in lower case, or '').
 */
function stream_service_arguments(array $argv): array {
	$parsed = array('user' => '', 'command' => '');

	for ($i = 0; $i < count($argv); $i++) {
		$arg = (string) $argv[$i];

		if (strpos($arg, '--user=') === 0) {
			$parsed['user'] = substr($arg, 7);
		} elseif ($arg === '--user' && isset($argv[$i + 1])) {
			$parsed['user'] = (string) $argv[++$i];
		} elseif ($arg !== '' && $arg[0] !== '-' && $parsed['command'] === '') {
			$parsed['command'] = strtolower($arg);
		}
	}

	return $parsed;
}

/**
 * Picks the account the receiver service runs as: the --user option, then
 * the STREAM_SERVICE_USER environment variable, then the owner of Cacti's
 * rra directory, which the poller writes, then the first of the common web
 * server accounts that exists.  root is never chosen.
 *
 * @param string        $cacti_base The Cacti directory.
 * @param string        $option     The --user option, or ''.
 * @param string        $env        The STREAM_SERVICE_USER variable, or ''.
 * @param callable|null $getpwnam   posix_getpwnam(), for tests.
 * @param callable|null $getpwuid   posix_getpwuid(), for tests.
 * @param callable|null $fileowner  fileowner(), for tests.
 *
 * @return array|string The account's passwd entry, or why none could be used.
 */
function stream_service_user(string $cacti_base, string $option, string $env, ?callable $getpwnam = null, ?callable $getpwuid = null, ?callable $fileowner = null) {
	$getpwnam  = $getpwnam ?? 'posix_getpwnam';
	$getpwuid  = $getpwuid ?? 'posix_getpwuid';
	$fileowner = $fileowner ?? function ($path) {
		return @fileowner($path);
	};

	$chosen = $option !== '' ? $option : $env;

	if ($chosen !== '') {
		$entry = $getpwnam($chosen);

		if (!is_array($entry)) {
			return sprintf('The service user \'%s\' does not exist.', $chosen);
		}

		if ((int) $entry['uid'] === 0) {
			return sprintf('The service user \'%s\' is root; the Stream receivers do not run as root.', $chosen);
		}

		return $entry;
	}

	$candidates = array();
	$owner      = $fileowner($cacti_base . '/rra');

	if (is_int($owner) && $owner > 0) {
		$entry = $getpwuid($owner);

		if (is_array($entry)) {
			$candidates[] = $entry['name'];
		}
	}

	foreach (array_merge($candidates, STREAM_SERVICE_USERS) as $name) {
		$entry = $getpwnam($name);

		if (is_array($entry) && (int) $entry['uid'] !== 0) {
			return $entry;
		}
	}

	return sprintf('No web server account was found to run as.  Pass --user=<account> or set STREAM_SERVICE_USER to the account Cacti\'s poller runs as (one of %s, or the owner of %s/rra).', implode(', ', STREAM_SERVICE_USERS), $cacti_base);
}

/**
 * Drops root privileges for good: supplementary groups, then the group,
 * then the user, real and effective alike, so they cannot be regained.  A
 * process that is not root has nothing to drop.
 *
 * @param array      $user  The passwd entry: name, uid and gid.
 * @param array|null $posix The posix functions to use, for tests: geteuid,
 *                          initgroups, setgid, setuid, getuid, getgid,
 *                          getegid and seteuid.
 *
 * @return string Why the privileges could not be dropped, or '' when they were.
 */
function stream_drop_privileges(array $user, ?array $posix = null): string {
	$posix = ($posix ?? array()) + array(
		'geteuid'    => 'posix_geteuid',
		'initgroups' => function_exists('posix_initgroups') ? 'posix_initgroups' : null,
		'setgid'     => 'posix_setgid',
		'setuid'     => 'posix_setuid',
		'getuid'     => 'posix_getuid',
		'getgid'     => 'posix_getgid',
		'getegid'    => 'posix_getegid',
		'seteuid'    => 'posix_seteuid',
	);

	if ($posix['geteuid']() !== 0) {
		return '';
	}

	$uid = (int) $user['uid'];
	$gid = (int) $user['gid'];

	if ($uid === 0) {
		return 'The Stream receivers do not run as root.';
	}

	// The groups first: once the user changes, they can no longer be changed
	if ($posix['initgroups'] !== null && !$posix['initgroups']($user['name'], $gid)) {
		return sprintf('Could not set the supplementary groups of %s.', $user['name']);
	}

	if (!$posix['setgid']($gid)) {
		return sprintf('Could not change the group to %d.', $gid);
	}

	if (!$posix['setuid']($uid)) {
		return sprintf('Could not change the user to %s.', $user['name']);
	}

	if ($posix['getuid']() !== $uid || $posix['geteuid']() !== $uid || $posix['getgid']() !== $gid || $posix['getegid']() !== $gid) {
		return sprintf('The user or group did not change to %s.', $user['name']);
	}

	// A process that can become root again did not drop anything
	if (@$posix['seteuid'](0)) {
		return 'Root privileges could be regained after dropping them.';
	}

	return '';
}

/**
 * Makes the receiver service run as the Cacti account, or stops it.  Called
 * by the service scripts before they load Cacti, so that nothing, not the
 * Cacti log and not the PHP binary from Cacti's settings, runs as root.
 *
 * @param string $cacti_base The Cacti directory.
 * @param string $option     The --user option, or ''.
 *
 * @return void
 */
function stream_service_drop_privileges(string $cacti_base, string $option): void {
	// Windows has no root to drop; anywhere else the posix extension is needed to know and drop it
	if (PHP_OS_FAMILY === 'Windows') {
		return;
	}

	if (!function_exists('posix_geteuid')) {
		print 'FATAL: The Stream receivers need the PHP posix extension to make sure they do not run as root.' . PHP_EOL;

		exit(1);
	}

	if (posix_geteuid() !== 0) {
		return;
	}

	$user = stream_service_user($cacti_base, $option, (string) getenv('STREAM_SERVICE_USER'));

	$error = is_array($user) ? stream_drop_privileges($user) : $user;

	if ($error !== '') {
		print 'FATAL: Refusing to run the Stream receivers as root.  ' . $error . PHP_EOL;

		exit(1);
	}
}
