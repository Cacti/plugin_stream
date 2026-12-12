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
 * What a receiver's key or login is trusted for, and how its secrets are kept.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	$this->server = $_SERVER;

	unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);

	stream_test_reset_db();
	stream_cache_reset();
});

afterEach(function () {
	$_SERVER = $this->server;

	stream_test_reset_db();
});

it('accepts the right API Key and password whether they are stored hashed or not', function () {
	$hashed = stream_receiver_hash_secrets(array('auth_method' => 'token', 'token' => 's3cr3t', 'password' => ''));

	expect($hashed['token'])->toStartWith('sha256:')->not->toContain('s3cr3t')
		->and(stream_receiver_hash_secrets($hashed)['token'])->toBe($hashed['token']);

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer s3cr3t';
	expect(stream_http_request_authorized($hashed))->toBeTrue();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $hashed['token'];
	expect(stream_http_request_authorized($hashed))->toBeFalse();

	$userpass = stream_receiver_hash_secrets(array('auth_method' => 'userpass', 'username' => 'cacti', 'password' => 'pw'));

	$_SERVER['PHP_AUTH_USER'] = 'cacti';
	$_SERVER['PHP_AUTH_PW']   = 'pw';
	expect(stream_http_request_authorized($userpass))->toBeTrue();

	$_SERVER['PHP_AUTH_PW'] = 'wrong';
	expect(stream_http_request_authorized($userpass))->toBeFalse();

	expect(stream_receiver_auth_problem(stream_receiver_hash_secrets(array('method' => 'http', 'auth_method' => 'userpass', 'username' => 'guest', 'password' => 'guest'))))->not->toBe('');
});

it('allows only senders inside the Allowed Networks, IPv4 and IPv6', function () {
	expect(stream_address_allowed('203.0.113.9', ''))->toBeTrue()
		->and(stream_address_allowed('10.1.2.3', '10.1.0.0/16, 192.0.2.7'))->toBeTrue()
		->and(stream_address_allowed('192.0.2.7', '10.1.0.0/16, 192.0.2.7'))->toBeTrue()
		->and(stream_address_allowed('10.2.0.1', '10.1.0.0/16'))->toBeFalse()
		->and(stream_address_allowed('10.1.255.1', '10.1.128.0/17'))->toBeTrue()
		->and(stream_address_allowed('10.1.127.1', '10.1.128.0/17'))->toBeFalse()
		->and(stream_address_allowed('::ffff:10.1.2.3', '10.1.0.0/16'))->toBeTrue()
		->and(stream_address_allowed('2001:db8::5', '2001:db8::/32'))->toBeTrue()
		->and(stream_address_allowed('2001:db9::5', '2001:db8::/32'))->toBeFalse()
		->and(stream_address_allowed('not-an-ip', '10.0.0.0/8'))->toBeFalse();

	expect(stream_network_valid('10.0.0.0/8'))->toBeTrue()
		->and(stream_network_valid('10.0.0.0/33'))->toBeFalse()
		->and(stream_network_valid('2001:db8::/129'))->toBeFalse()
		->and(stream_network_valid('example.com'))->toBeFalse();
});

it('drops the values of Device names and senders a receiver does not allow', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => 'web*.example.com, DB01', 'allowed_networks' => '10.0.0.0/8')),
	);

	$saves = array(
		array('receiver_id' => 7, 'host' => 'web1.example.com'),
		array('receiver_id' => 7, 'host' => 'db01'),
		array('receiver_id' => 7, 'host' => "core-router\nWARNING: forged"),
	);

	expect(array_column(stream_receiver_policy_filter($saves, '10.9.9.9'), 'host'))->toBe(array('web1.example.com', 'db01'))
		->and(stream_receiver_policy_filter($saves, '198.51.100.1'))->toBe(array())
		// Over MQTT and AMQP the address is the broker's, so only the names count
		->and(array_column(stream_receiver_policy_filter($saves, ''), 'host'))->toBe(array('web1.example.com', 'db01'));

	expect(implode("\n", $GLOBALS['__test_cacti_log']))->not->toContain("\nWARNING: forged");
});

it('never looks up a Device name the receiver does not allow', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => 'web*', 'allowed_networks' => '')),
	);

	expect(stream_receiver_host_allowed(0, 'anything'))->toBeTrue()
		->and(stream_receiver_host_allowed(7, 'web1'))->toBeTrue()
		->and(stream_receiver_host_allowed(7, 'mail.example.com'))->toBeFalse();

	$before = count($GLOBALS['__test_db_calls'] ?? array());

	expect(stream_receiver_lookup_host_id(7, 'mail.example.com'))->toBe(0)
		->and(count($GLOBALS['__test_db_calls'] ?? array()))->toBe($before);
});

it('never looks up names that are not host names', function () {
	expect(stream_resolve_host('192.0.2.1'))->toBe('192.0.2.1')
		->and(stream_resolve_host('not a host name'))->toBe('not a host name')
		->and(stream_resolve_host(str_repeat('a', 300)))->toBe(str_repeat('a', 300));
});

it('stops creating Devices once the hourly maximum is reached, counting per minute under a shared lock', function () {
	$GLOBALS['__test_config']['stream_max_new_devices'] = '';
	expect(stream_device_creation_reserve())->toBeTrue()
		->and($GLOBALS['__test_config'])->not->toHaveKey('stream_device_creations');

	$minute = intdiv(time(), 60);

	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));
	$GLOBALS['__test_config']['stream_max_new_devices']  = '2';
	$GLOBALS['__test_config']['stream_device_creations'] = json_encode(array($minute - 90 => 50));

	expect(stream_device_creation_reserve())->toBeTrue()
		->and(stream_device_creation_reserve())->toBeTrue()
		->and(stream_device_creation_reserve())->toBeFalse()
		->and(stream_device_creation_buckets($minute))->toBe(array($minute => 2))
		->and(strlen($GLOBALS['__test_config']['stream_device_creations']))->toBeLessThan(4096);

	// Without the lock nothing is created
	$GLOBALS['__test_config']['stream_device_creations'] = '';
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 0));
	expect(stream_device_creation_reserve())->toBeFalse();

	unset($GLOBALS['__test_config']['stream_max_new_devices'], $GLOBALS['__test_config']['stream_device_creations']);
});

it('refreshes Device status only for senders whose values the latest batch stored', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => 'web*', 'allowed_networks' => '')),
	);

	$saves = array(array('receiver_id' => 8, 'provider_id' => 3, 'host' => 'core1', 'class' => 'cpu', 'time' => time()));
	stream_detect_templates_and_store($saves);

	expect(stream_accepted_senders())->toBe(array());

	$before = count($GLOBALS['__test_db_calls'] ?? array());
	stream_track_device_status('core1', 3);
	expect(count($GLOBALS['__test_db_calls'] ?? array()))->toBe($before);

	// A message without values stores nothing, so it refreshes nothing either, and only the latest batch is kept
	$empty = array();
	stream_detect_templates_and_store($empty);
	expect(stream_accepted_senders())->toBe(array());

	stream_accepted_senders(array('3|web1'));
	expect(stream_accepted_senders())->toBe(array('3|web1' => true));
});

it('counts a sender\'s metrics once a minute without APCu, by the age of its summary row', function () {
	if (stream_cache_shared()) {
		$this->markTestSkipped('APCu shares the once a minute limit between processes');
	}

	$counted = 0;
	$age     = 59;

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT TIMESTAMPDIFF\(SECOND, last_received, NOW\(\)\)\s+FROM stream_hosts/', function ($sql, $params) use (&$age) {
			expect($params)->toBe(array(3, 'core1'));

			return $age;
		}),
		array('/FROM stream_metrics_last\s+WHERE host = \?/', function () use (&$counted) {
			$counted++;

			return array();
		}),
	);

	$claims = function () {
		return count(array_filter($GLOBALS['__test_db_calls'] ?? array(), function ($call) {
			return strpos($call['sql'], 'UPDATE stream_hosts') === 0 && strpos($call['sql'], 'last_received <= NOW() - INTERVAL 60 SECOND') !== false;
		}));
	};

	stream_accepted_senders(array('3|core1'));

	// Refreshed by another process 59 seconds ago: this process looks again in a second, not in a minute
	stream_track_device_status('core1', 3);
	expect($counted)->toBe(0)->and($claims())->toBe(0);

	$store = &stream_cache_store();
	expect($store['status']['3|core1'][1])->toBeLessThanOrEqual(time() + 1);

	// A minute old, but another worker claimed it first
	stream_cache_reset();
	$age = 75;
	$GLOBALS['__test_db_affected_rows'] = 0;

	stream_track_device_status('core1', 3);
	expect($counted)->toBe(0)->and($claims())->toBe(1);

	// A minute old, and this worker's update claims it
	stream_cache_reset();
	$GLOBALS['__test_db_affected_rows'] = 1;

	stream_track_device_status('core1', 3);
	expect($counted)->toBe(1)->and($claims())->toBe(2);

	// A new sender has no row to claim yet
	stream_cache_reset();
	$age = '';

	stream_track_device_status('core1', 3);
	expect($counted)->toBe(2)->and($claims())->toBe(2);

	unset($GLOBALS['__test_db_affected_rows']);
});

it('answers a request for a provider without a receiver as missing, not unauthorized', function () {
	$GLOBALS['__test_db_routes'] = array(array('/FROM stream_receivers AS sr/', array()));

	expect(stream_http_receiver_row('telegraf', 1))->toBe(array());
});

it('converts the secrets of a provider\'s receivers when its transport changes', function () {
	stream_provider_secrets_convert(5, 'http');

	expect(end($GLOBALS['__test_db_calls'])['sql'])->toContain("CONCAT('sha256:', SHA2(token, 256))");

	$GLOBALS['__test_db_routes'] = array(array('/SELECT COUNT\(\*\)\s+FROM stream_receivers/', 2));

	expect(stream_provider_secrets_convert(5, 'mqtt'))->toBe(2)
		->and(end($GLOBALS['__test_db_calls'])['sql'])->toContain("SET enabled = ''");

	$GLOBALS['__test_db_routes'] = array(array('/SELECT COUNT\(\*\)\s+FROM stream_receivers/', 0));

	expect(stream_provider_secrets_convert(5, 'amqp'))->toBe(0);
});

it('checks the Allowed Networks of a UDP statsd receiver for each packet before merging it', function () {
	require_once __DIR__ . '/../../includes/statsd.php';

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => '', 'allowed_networks' => '10.0.0.0/8')),
	);

	$states = array();

	expect(stream_statsd_collect($states, "a:100|c|#host:web1", '198.51.100.9', '198.51.100.9', 1000, 9))->toBe(0)
		->and($states)->toBe(array())
		->and(stream_statsd_collect($states, "a:1|c|#host:web1", '10.0.0.9', '10.0.0.9', 1000, 9))->toBe(1)
		->and($states['web1']['address'])->toBe('10.0.0.9');
});

it('never gives statsd senders outside Allowed Devices an aggregation slot', function () {
	require_once __DIR__ . '/../../includes/statsd.php';

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => 'web1', 'allowed_networks' => '')),
	);

	$lines = '';

	for ($i = 0; $i < STREAM_STATSD_MAX_SENDERS + 5; $i++) {
		$lines .= "a:1|c|#host:intruder$i\n";
	}

	$states = array();

	stream_statsd_collect($states, $lines . 'a:1|c|#host:web1', 'broker', '', 1000, 9);

	expect(array_keys($states))->toBe(array('web1'));
});

it('forgets the cached receivers of providers that were just deleted', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT DISTINCT provider FROM stream_providers/', array()),
		array('/SELECT id FROM poller/', array(array('id' => 1))),
	);

	stream_cache_set('receiver', 'telegraf|1', array('id' => 1), 60);

	stream_receiver_cache_forget(array(), array('telegraf'));

	stream_cache_fetch('receiver', 'telegraf|1', $found);
	expect($found)->toBeFalse();
});

it('treats only a complete stored hash as hashed', function () {
	expect(stream_secret_is_hashed('sha256:' . hash('sha256', 'x')))->toBeTrue()
		->and(stream_secret_is_hashed('sha256:old-password'))->toBeFalse()
		->and(stream_secret_hash('sha256:old-password'))->toBe('sha256:' . hash('sha256', 'sha256:old-password'));

	expect(plugin_test_read_source('includes/database.php'))->toContain("NOT REGEXP '^sha256:[0-9a-f]{64}$'")->not->toContain("NOT LIKE 'sha256:%'");
});

it('tells brokers on this server from remote ones', function () {
	expect(stream_server_is_local('localhost'))->toBeTrue()
		->and(stream_server_is_local('127.0.0.1'))->toBeTrue()
		->and(stream_server_is_local('[::1]'))->toBeTrue()
		->and(stream_server_is_local('broker.example.com'))->toBeFalse()
		->and(stream_server_is_local('10.0.0.5'))->toBeFalse();
});
