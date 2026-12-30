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
 * Runs the real stream.php in a PHP process of its own, for
 * stream_http_request_test.php.  The request comes from the JSON file named
 * on the command line; php://input is replaced by a stream that serves its
 * body and counts the bytes taken from it.  The outcome is printed as JSON.
 */

/**
 * A php:// wrapper whose php://input is the body of the request under test.
 */
class StreamTestInput {
	/** @var resource|null */
	public $context;

	public static string $body = '';
	public static int $read    = 0;

	private int $position = 0;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
		return $path === 'php://input';
	}

	public function stream_read(int $count): string {
		$chunk = substr(self::$body, $this->position, $count);

		$this->position += strlen($chunk);
		self::$read     += strlen($chunk);

		return $chunk;
	}

	public function stream_eof(): bool {
		return $this->position >= strlen(self::$body);
	}

	public function stream_stat(): array {
		return array();
	}
}

$request = json_decode((string) file_get_contents($argv[1]), true);

// Kept once, so that the request does not take memory twice
StreamTestInput::$body = str_pad($request['body'], $request['pad']);

unset($request['body']);

function debounce_run_notification($key, $frequency = 7200) {
	global $request;

	$GLOBALS['__test_debounced'][] = $key;

	return $request['notify'];
}

function api_plugin_is_enabled($plugin, $force = false) {
	global $request;

	return $request['enabled'];
}

require __DIR__ . '/../bootstrap-unit.php';

const CACTI_LOCALE    = 'en-US';
const COPYRIGHT_YEARS = '';

function get_client_addr() {
	return '198.51.100.7';
}

function html_common_header($title, $theme = '') {
}

function admin_email($subject, $message) {
}

$GLOBALS['config']['poller_id'] = 1;

$GLOBALS['__test_debounced'] = array();
$GLOBALS['__test_cacti_log'] = array();
$GLOBALS['__test_db_routes'] = array(
	array('/FROM stream_receivers AS sr\s+INNER JOIN stream_providers AS sp\s+ON sp.id = sr.provider_id\s+WHERE sp.provider = \?/', function ($sql, $params) use ($request) {
		if (isset($GLOBALS['__test_fatal'])) {
			stream_no_such_function();
		}

		return in_array($params[0], (array) $request['receiver'], true) ? array('id' => 501, 'provider_id' => 1, 'method' => 'http', 'auth_method' => 'token', 'token' => 'key') : array();
	}),
	array('/FROM stream_api_keys/', function ($sql, $params) {
		return $params[0] === 'sha256:' . hash('sha256', 'key') ? array('id' => 1, 'name' => 'gateway') : array();
	}),
	array('/FROM stream_gnmi_gateways\s+WHERE/', array('id' => 1, 'uuid' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'name' => 'gateway', 'api_key_id' => 1, 'enabled' => 'on', 'public_key' => '', 'registered' => '2026-12-01 00:00:00')),
	array('/FROM stream_gnmi_targets AS t/', array(array('name' => 'router', 'tags' => '{"rack":"a"}', 'gateway_tags' => '{"site":"b"}'))),
);

$_SERVER = $request['server'] + $_SERVER;
$_GET    = $request['get'];

ob_start();

function stream_test_outcome(): void {
	// stream.php filters what is sent in a buffer of its own
	while (ob_get_level() > 1) {
		ob_end_flush();
	}

	$page   = (string) ob_get_clean();
	$tables = array();
	$error  = error_get_last();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (preg_match('/^INSERT INTO (\w+)/', $call['sql'] ?? '', $match)) {
			$tables[] = $match[1];
		}
	}

	print json_encode(array(
		'status' => http_response_code() ?: 200,
		'read'   => StreamTestInput::$read,
		'stored' => array_values(array_unique($tables)),
		'log'    => $GLOBALS['__test_cacti_log'],
		'keys'   => $GLOBALS['__test_debounced'],
		'fatal'  => $error !== null && ($error['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR)) ? $error['message'] : '',
		'text'   => substr($page, 0, 200),
		'page'   => strpos($page, '<h1>Cacti Stream Receiver</h1>') !== false,
	));
}

// stream.php ends each request with exit(); what it registers itself runs before the outcome is read
register_shutdown_function(function () {
	register_shutdown_function('stream_test_outcome');
});

stream_wrapper_unregister('php');
stream_wrapper_register('php', 'StreamTestInput');

chdir($argv[2]);

require __DIR__ . '/../../stream.php';
