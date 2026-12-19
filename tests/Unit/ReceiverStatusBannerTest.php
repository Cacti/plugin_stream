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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

it('reports every receiver status state including missing libraries and blocked auth', function () {
	$processes = array(
		'child:1' => array('pid' => 101, 'started' => '2026-12-19 10:00:00', 'age' => 10),
		'child:2' => array('pid' => 102, 'started' => '2026-12-19 09:00:00', 'age' => 240),
	);

	expect(stream_receiver_status(array('id' => 1, 'enabled' => ''), array(), $processes)[0])->toBe('Disabled')
		->and(stream_receiver_status(array('id' => 1, 'enabled' => 'on', 'provider_enabled' => ''), array(), $processes)[0])->toBe('Provider Disabled')
		->and(stream_receiver_status(array('id' => 1, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'http', 'auth_method' => 'token', 'token' => ''), array(1 => true), $processes)[0])->toBe('Blocked')
		->and(stream_receiver_status(array('id' => 1, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'http', 'auth_method' => 'none'), array(1 => true), $processes)[0])->toBe('Up')
		->and(stream_receiver_status(array('id' => 2, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'http', 'auth_method' => 'none'), array(1 => true), $processes)[0])->toBe('Standby')
		->and(stream_receiver_status(array('id' => 1, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'), array(), $processes)[0])->toBe('Running')
		->and(stream_receiver_status(array('id' => 2, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'), array(), $processes)[0])->toBe('Not Responding')
		->and(stream_receiver_status(array('id' => 3, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'), array(), $processes)[0])->toBe('Not Running');
});

it('builds clear health alerts for enabled receivers whose feed is down', function () {
	$receivers = array(
		array('id' => 1, 'name' => 'Telegraf HTTP', 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'http', 'auth_method' => 'token', 'token' => ''),
		array('id' => 2, 'name' => 'StatsD UDP', 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'),
		array('id' => 3, 'name' => 'Disabled Feed', 'enabled' => '', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'),
		array('id' => 4, 'name' => 'Healthy UDP', 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'udp', 'auth_method' => 'none'),
	);
	$processes = array(
		'child:4' => array('pid' => 444, 'started' => '2026-12-19 10:00:00', 'age' => 5),
	);

	$alerts = stream_receiver_health_alerts($receivers, array(), $processes);

	expect($alerts)->toHaveCount(2)
		->and($alerts[0])->toContain('Telegraf HTTP (Blocked)')
		->and($alerts[1])->toContain('StatsD UDP (Not Running)');
});

it('detects missing stream data query XML files', function () {
	$saved = $GLOBALS['config']['base_path'];
	$base  = sys_get_temp_dir() . '/stream_missing_q_' . getmypid();

	@mkdir($base . '/resource/stream_queries', 0755, true);
	$GLOBALS['config']['base_path'] = $base;

	try {
		$missing = stream_missing_query_files();
		expect($missing)->not->toBeEmpty()
			->and($missing)->toContain('telegraf_cpu.xml');
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		@rmdir($base . '/resource/stream_queries');
		@rmdir($base . '/resource');
		@rmdir($base);
	}
});
