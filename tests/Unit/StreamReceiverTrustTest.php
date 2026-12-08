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

it('never looks up names that are not host names', function () {
	expect(stream_resolve_host('192.0.2.1'))->toBe('192.0.2.1')
		->and(stream_resolve_host('not a host name'))->toBe('not a host name')
		->and(stream_resolve_host(str_repeat('a', 300)))->toBe(str_repeat('a', 300));
});

it('stops creating Devices once the hourly maximum is reached', function () {
	$GLOBALS['__test_config']['stream_max_new_devices'] = '';
	stream_device_creation_record();
	expect(stream_device_creation_allowed())->toBeTrue()
		->and($GLOBALS['__test_config'])->not->toHaveKey('stream_device_creations');

	$GLOBALS['__test_config']['stream_max_new_devices'] = '2';
	$GLOBALS['__test_config']['stream_device_creations'] = (string) (time() - 7200);
	expect(stream_device_creation_allowed())->toBeTrue();

	stream_device_creation_record();
	expect(stream_device_creation_allowed())->toBeTrue();

	stream_device_creation_record();
	expect(stream_device_creation_allowed())->toBeFalse()
		->and(stream_device_creations())->toHaveCount(2);

	unset($GLOBALS['__test_config']['stream_max_new_devices'], $GLOBALS['__test_config']['stream_device_creations']);
});

it('tells brokers on this server from remote ones', function () {
	expect(stream_server_is_local('localhost'))->toBeTrue()
		->and(stream_server_is_local('127.0.0.1'))->toBeTrue()
		->and(stream_server_is_local('[::1]'))->toBeTrue()
		->and(stream_server_is_local('broker.example.com'))->toBeFalse()
		->and(stream_server_is_local('10.0.0.5'))->toBeFalse();
});
