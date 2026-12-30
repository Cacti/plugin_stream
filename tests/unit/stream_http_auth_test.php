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
 * Unit coverage for the optional bearer token of HTTP/HTTPS receivers.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	$this->server = $_SERVER;

	unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
});

afterEach(function () {
	$_SERVER = $this->server;
});

it('rejects every request when the receiver has no token', function () {
	expect(stream_http_request_authorized(array('token' => '')))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ';
	expect(stream_http_request_authorized(array('token' => '')))->toBeFalse();
	expect(stream_http_request_authorized(array()))->toBeFalse();
});

it('accepts data only on receivers with a token or broker credentials other than guest/guest', function () {
	expect(stream_receiver_auth_problem(array('method' => 'http', 'token' => '')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'http', 'token' => 's3cr3t')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'username' => '', 'password' => '')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'username' => 'cacti', 'password' => '')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'amqp', 'username' => 'guest', 'password' => 'guest')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'amqp', 'username' => 'cacti', 'password' => 'pw')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'username' => 'guest', 'password' => 'long-random')))->toBe('');
});

it('runs only the daemon receivers that have their credentials', function () {
	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_receivers AS sr\s+INNER JOIN stream_providers/', array(
			array('id' => 2, 'name' => 'Telegraf MQTT', 'method' => 'mqtt', 'username' => 'guest', 'password' => 'guest'),
			array('id' => 5, 'name' => 'StatsD UDP', 'method' => 'udp', 'username' => '', 'password' => ''),
			array('id' => 6, 'name' => 'Broker', 'method' => 'amqp', 'username' => 'cacti', 'password' => 'pw'),
		)),
	);

	expect(array_column(stream_daemon_receivers(1), 'id'))->toBe(array(5, 6));
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Stream Receiver 2 (Telegraf MQTT) is not started');

	stream_test_reset_db();
});

it('creates the built-in receivers disabled, without guest credentials, and UDP on 127.0.0.1 only', function () {
	require_once __DIR__ . '/../../includes/database.php';

	stream_test_reset_db();

	// Every later provider is new, so each gets its receiver
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id FROM stream_providers WHERE hash/', 40),
		array('/SELECT COUNT\(\*\) FROM stream_receivers WHERE provider_id/', 0),
	);

	stream_setup_table();

	$inserts = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] == 'db_execute_prepared' && preg_match('/INSERT (IGNORE )?INTO stream_receivers/', $call['sql']);
	});

	expect($inserts)->toHaveCount(17)
		->and(array_column(array_column($inserts, 'params'), 1))->toContain('OpenTelemetry HTTP/HTTPS')
		->and(array_column(array_column($inserts, 'params'), 1))->toContain('gNMI Gateway HTTP/HTTPS');

	foreach ($inserts as $call) {
		$params = $call['params'];

		// The columns after the name: enabled, server, port, username, password
		$name = array_search(true, array_map(fn ($p) => is_string($p) && preg_match('/(HTTP|MQTT|AMQP|UDP)/', $p) === 1, $params), true);

		expect($params[$name + 1])->toBe('')
			->and($params[$name + 4])->toBe('')
			->and($params[$name + 5])->toBe('');

		if ($params[$name] == 'StatsD UDP') {
			expect($params[$name + 2])->toBe('127.0.0.1');
		}
	}

	expect($GLOBALS['__test_config']['stream_attach'])->toBe('off');

	stream_test_reset_db();
});

it('accepts a request with the same bearer token', function () {
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer s3cr3t-Token_1';

	expect(stream_http_request_authorized(array('token' => 's3cr3t-Token_1')))->toBeTrue();
});

it('reads the token from the header Apache passes on after a rewrite', function () {
	$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer s3cr3t';

	expect(stream_request_bearer_token())->toBe('s3cr3t');
});

it('rejects a missing, different or non bearer token', function () {
	$receiver = array('token' => 's3cr3t');

	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong';
	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic s3cr3t';
	expect(stream_http_request_authorized($receiver))->toBeFalse();
});

it('accepts only the Authentication Methods each transport supports', function () {
	expect(stream_receiver_auth_problem(array('method' => 'http', 'auth_method' => 'none')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'auth_method' => 'none')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'udp')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'amqp', 'auth_method' => 'none')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'auth_method' => 'token', 'token' => 'k')))->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'mqtt', 'auth_method' => 'token', 'token' => '')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'amqp', 'auth_method' => 'token', 'token' => 'k')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'udp', 'auth_method' => 'userpass', 'username' => 'u', 'password' => 'p')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'http', 'auth_method' => 'userpass', 'username' => 'u', 'password' => '')))->not->toBe('')
		->and(stream_receiver_auth_problem(array('method' => 'http', 'auth_method' => 'userpass', 'username' => 'u', 'password' => 'p')))->toBe('');
});

it('lets anyone post to an HTTP/HTTPS receiver whose Authentication Method is None', function () {
	expect(stream_http_request_authorized(array('auth_method' => 'none', 'token' => '')))->toBeTrue();
});

it('takes HTTP Basic credentials for a User Name and Password receiver, and not its API Key', function () {
	$receiver = array('auth_method' => 'userpass', 'username' => 'telegraf', 'password' => 'p:w', 'token' => 'k');

	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer k';
	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('telegraf:wrong');
	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('telegraf:p:w');
	expect(stream_http_request_authorized($receiver))->toBeTrue();

	unset($_SERVER['HTTP_AUTHORIZATION']);
	$_SERVER['PHP_AUTH_USER'] = 'telegraf';
	$_SERVER['PHP_AUTH_PW']   = 'p:w';
	expect(stream_http_request_authorized($receiver))->toBeTrue();

	// Credentials that are not set match nothing, not even empty Basic credentials
	$_SERVER['PHP_AUTH_USER'] = '';
	$_SERVER['PHP_AUTH_PW']   = '';
	expect(stream_http_request_authorized(array('auth_method' => 'userpass', 'username' => '', 'password' => '')))->toBeFalse();
});

it('runs an anonymous MQTT receiver whose Authentication Method is None', function () {
	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_receivers AS sr\s+INNER JOIN stream_providers/', array(
			array('id' => 7, 'name' => 'Anonymous', 'method' => 'mqtt', 'auth_method' => 'none', 'username' => '', 'password' => ''),
			array('id' => 8, 'name' => 'Guest AMQP', 'method' => 'amqp', 'auth_method' => 'none', 'username' => '', 'password' => ''),
		)),
	);

	expect(array_column(stream_daemon_receivers(1), 'id'))->toBe(array(7));

	stream_test_reset_db();
});

it('logs in to an MQTT broker with the credentials its Authentication Method sends', function () {
	$receiver = array('method' => 'mqtt', 'username' => 'cacti', 'password' => 'pw', 'token' => 'eyJ.jwt.sig');

	expect(stream_mqtt_credentials($receiver + array('auth_method' => 'userpass')))->toBe(array('cacti', 'pw'))
		// With a User Name the API Key is the password (EMQX JWT)
		->and(stream_mqtt_credentials($receiver + array('auth_method' => 'token')))->toBe(array('cacti', 'eyJ.jwt.sig'))
		// Without one it is the user name, with no password (flespi)
		->and(stream_mqtt_credentials(array('username' => '') + $receiver + array('auth_method' => 'token')))->toBe(array('eyJ.jwt.sig', null))
		->and(stream_mqtt_credentials($receiver + array('auth_method' => 'none')))->toBe(array(null, null))
		// Receivers saved before 1.2 keep logging in with their User Name and Password
		->and(stream_mqtt_credentials($receiver))->toBe(array('cacti', 'pw'));
});

it('takes any printable MQTT token but only bearer token characters over HTTP/HTTPS', function () {
	$mqtt = '/' . stream_receiver_token_pattern('mqtt') . '/';
	$http = '/' . stream_receiver_token_pattern('http') . '/';

	expect(preg_match($mqtt, 'tok en&sig=a%2B'))->toBe(1)
		->and(preg_match($mqtt, "tok\nen"))->toBe(0)
		->and(preg_match($http, 'abc-._~+/='))->toBe(1)
		->and(preg_match($http, 'tok en'))->toBe(0);
});

it('never draws a stored credential into the page, only whether one is set', function () {
	$stored = stream_secret_field_html('token', true, 128, 60);

	expect($stored)->toContain("value=''")
		->and($stored)->toContain("id='token_state'")
		->and($stored)->toContain("name='token_clear'");

	$_SESSION['sess_field_values']['password'] = 'typed-secret';

	$unset = stream_secret_field_html('password', false, 64, 20);

	expect($unset)->not->toContain('typed-secret')
		->and($unset)->not->toContain('_clear')
		->and($_SESSION['sess_field_values'])->not->toHaveKey('password');
});

it('tells whether each receiver takes data now', function () {
	$http = array('id' => 1, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'http', 'token' => 's3cr3t', 'poller_id' => 1);
	$mqtt = array('id' => 2, 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'mqtt', 'username' => 'cacti', 'password' => 'pw', 'poller_id' => 1);

	$status = function (array $r, array $processes = array()) {
		return stream_receiver_status($r, array(1 => 0), $processes)[0];
	};

	expect($status(array('enabled' => '') + $http))->toBe('Disabled')
		->and($status(array('provider_enabled' => '') + $http))->toBe('Provider Disabled')
		->and($status(array('token' => '') + $http))->toBe('Blocked')
		->and($status($http))->toBe('Up')
		->and($status(array('id' => 5) + $http))->toBe('Standby')
		->and($status($mqtt))->toBe('Not Running')
		->and($status($mqtt, array('child:2' => array('pid' => 10, 'started' => '', 'age' => 400))))->toBe('Not Responding')
		->and($status($mqtt, array('child:2' => array('pid' => 10, 'started' => '', 'age' => 30))))->toBe('Running')
		// A remote Data Collector's receiver registers on the main server as well
		->and($status(array('poller_id' => 2) + $mqtt))->toBe('Not Running')
		->and($status(array('poller_id' => 2) + $mqtt, array('child:2' => array('pid' => 11, 'started' => '', 'age' => 30))))->toBe('Running');
});

it('tells from its headers which receivers a request can be for', function () {
	expect(stream_http_senders('POST', 'Telegraf/1.36.4 Go/1.25.3', false))->toBe(array('telegraf', 'statsd'))
		->and(stream_http_senders('PUT', 'Telegraf/1.36.4 Go/1.25.3', true))->toBe(array('statsd', 'telegraf'))
		->and(stream_http_senders('POST', 'collectd/5.12.0', false))->toBe(array('collectd'))
		->and(stream_http_senders('POST', 'curl/8.14.1', false))->toBe(array('statsd'))
		->and(stream_http_senders('PATCH', '', false))->toBe(array('statsd'))
		->and(stream_http_senders('GET', 'Mozilla/5.0', false))->toBe(array())
		->and(stream_http_senders('', '', false))->toBe(array());
});

it('knows a batch of each provider by its metrics', function () {
	$telegraf = array('name' => 'mem', 'fields' => array('used' => 5));
	$collectd = array('values' => array(1), 'plugin' => 'users', 'type' => 'users');

	expect(stream_http_metrics('telegraf', array('metrics' => array(array('a' => 1), $telegraf))))->toBeTrue()
		->and(stream_http_metrics('telegraf', array($telegraf)))->toBeTrue()
		->and(stream_http_metrics('telegraf', $telegraf))->toBeTrue()
		->and(stream_http_metrics('telegraf', array('metrics' => array())))->toBeTrue()
		->and(stream_http_metrics('telegraf', array('metrics' => 5)))->toBeFalse()
		->and(stream_http_metrics('telegraf', array($collectd)))->toBeFalse()
		->and(stream_http_metrics('telegraf', null))->toBeFalse()
		->and(stream_http_metrics('collectd', array($collectd)))->toBeTrue()
		->and(stream_http_metrics('collectd', array($telegraf)))->toBeFalse();
});

it('reads a body up to the length it is given', function () {
	// The request of a command line run is empty, so only a negative length is shorter
	expect(stream_http_body(0))->toBe('')
		->and(function () {
			stream_http_body(-1);
		})->toThrow(LengthException::class);
});

it('derives the memory a request may take from memory_limit', function () {
	$limit = ini_get('memory_limit');

	try {
		ini_set('memory_limit', '1G');

		// 8 MB are left free, for the end of the request
		expect(abs(1073741824 - 8388608 - memory_get_usage() - stream_memory_free()))->toBeLessThan(65536)
			->and(function () {
				stream_memory_reserve(1073741824);
			})->toThrow(LengthException::class);

		ini_set('memory_limit', '-1');

		expect(stream_memory_free())->toBe(PHP_INT_MAX);

		stream_memory_reserve(1073741824);
	} finally {
		ini_set('memory_limit', $limit);
	}
});

it('estimates the memory of a JSON text from what takes it', function (string $json, int $bytes) {
	expect(stream_json_memory($json))->toBe($bytes);
})->with(array(
	'characters' => array('12345', 80),
	'objects'    => array('{}{}', 64 + 880),
	'lists'      => array('[]', 32 + 240),
	'commas'     => array(',,', 32 + 220),
	'strings'    => array('""', 32 + 40),
));

it('generates API Keys that HTTP/HTTPS receivers check by their hash alone', function () {
	require_once __DIR__ . '/../../includes/api_keys.php';

	$key   = stream_api_key_generate();
	$other = stream_api_key_generate();

	expect($key['token'])->toStartWith('cacti_stream_' . $key['prefix'] . '_')
		->and($key['token'])->toMatch('/^[A-Za-z0-9._~+\/=-]+$/')
		->and($key['hash'])->not->toContain($key['token'])
		->and($key['token'])->not->toBe($other['token']);

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key['token'];
	expect(stream_http_request_authorized(array('auth_method' => 'token', 'token' => $key['hash'])))->toBeTrue();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $other['token'];
	expect(stream_http_request_authorized(array('auth_method' => 'token', 'token' => $key['hash'])))->toBeFalse();
});