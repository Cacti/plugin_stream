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
 * What stream.php answers a sender, and how much of its request it reads.
 * tests/support/http_request.php runs the page in its own process.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

const STREAM_TEST_TELEGRAF = array('HTTP_USER_AGENT' => 'Telegraf/1.36.4 Go/1.25.3', 'CONTENT_TYPE' => 'text/plain; charset=utf-8');
const STREAM_TEST_COLLECTD = array('HTTP_USER_AGENT' => 'collectd/5.12.0', 'CONTENT_TYPE' => 'application/json');
const STREAM_TEST_CURL     = array('HTTP_USER_AGENT' => 'curl/8.14.1', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded');

/**
 * Sends one request to stream.php.
 *
 * @param array  $server  The headers, as $_SERVER holds them.
 * @param string $body    The body.
 * @param array  $options get, receiver (the providers with an enabled receiver), key, enabled, pad (the body's length, filled with spaces), method, memory (PHP's memory_limit), notify (whether a debounced log line is due) and start (what Cacti prints when it cannot start).
 *
 * @return array status, read (bytes of the body), stored (tables), log, keys (of the debounced log lines), fatal (the error that ended the request), text (its start) and page (whether it is the information page).
 */
function stream_test_http_request(array $server, string $body, array $options = array()): array {
	$dir = sys_get_temp_dir() . '/stream_http_' . bin2hex(random_bytes(6));

	mkdir($dir);
	file_put_contents($dir . '/global.php', isset($options['start']) ? $options['start'] : '');
	symlink(dirname(__DIR__, 2) . '/includes', $dir . '/includes');

	$key = $options['key'] ?? 'key';

	file_put_contents($dir . '/request.json', json_encode(array(
		'server'   => $server + array('REQUEST_METHOD' => $options['method'] ?? 'POST') + ($key !== '' ? array('HTTP_AUTHORIZATION' => 'Bearer ' . $key) : array()),
		'get'      => $options['get'] ?? array(),
		'body'     => $body,
		'pad'      => $options['pad'] ?? 0,
		'receiver' => $options['receiver'] ?? '',
		'enabled'  => $options['enabled'] ?? true,
		'notify'   => $options['notify'] ?? true,
	)));

	exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . ($options['memory'] ?? '512M') . ' ' . escapeshellarg(dirname(__DIR__) . '/support/http_request.php') . ' ' . escapeshellarg($dir . '/request.json') . ' ' . escapeshellarg($dir) . ' 2>/dev/null', $output);

	unlink($dir . '/includes');
	unlink($dir . '/global.php');
	unlink($dir . '/request.json');
	rmdir($dir);

	// A fatal error prints its message before the outcome
	$result = json_decode((string) end($output), true);

	expect($result)->toBeArray(implode("\n", $output));

	return $result;
}

/**
 * A request each provider's receiver takes.
 */
dataset('stream senders', function () {
	$time     = time();
	$telegraf = json_encode(array('metrics' => array(array('name' => 'mem', 'tags' => array('host' => '192.0.2.10'), 'fields' => array('used' => 5), 'timestamp' => $time))));
	$collectd = json_encode(array(array('values' => array(1), 'dstypes' => array('gauge'), 'dsnames' => array('value'), 'time' => $time, 'interval' => 10, 'host' => '192.0.2.10', 'plugin' => 'users', 'type' => 'users')));

	return array(
		'Telegraf'                    => array('telegraf', STREAM_TEST_TELEGRAF, $telegraf, array(), 200, 'stream_metrics_last'),
		'collectd'                    => array('collectd', STREAM_TEST_COLLECTD, $collectd, array(), 200, 'stream_metrics_last'),
		'statsd lines'                => array('statsd', STREAM_TEST_CURL, "api.hits:1|c\n", array(), 204, 'stream_statsd_state'),
		'statsd lines from any agent' => array('statsd', STREAM_TEST_TELEGRAF, "api.hits:1|c\n", array('provider' => 'statsd'), 204, 'stream_statsd_state'),
		'statsd lines from Telegraf'  => array('statsd', STREAM_TEST_TELEGRAF, "api.hits:1|c\n", array(), 204, 'stream_statsd_state'),
	);
});

it('stores what a sender with a valid key posts', function (string $provider, array $server, string $body, array $get, int $status, string $table) {
	$result = stream_test_http_request($server, $body, array('receiver' => $provider, 'get' => $get));

	expect($result['status'])->toBe($status)
		->and($result['stored'])->toContain($table)
		->and($result['read'])->toBe(strlen($body));
})->with('stream senders');

it('answers 503 to every sender while the database is away, and 500 when Cacti fails for another reason', function (array $server) {
	$away = '<p>FATAL: Connection to Cacti database failed.</p><?php $config["DATABASE_ERROR"] = array(array("Code" => 2002));';

	foreach (array($away . ' exit(1);' => 503, $away . ' stream_no_such_function();' => 500, '<p>The log is not writable</p><?php exit;' => 500, '<?php stream_no_such_function();' => 500) as $start => $status) {
		$result = stream_test_http_request($server, '{}', array('start' => $start));

		expect($result['status'])->toBe($status)
			->and($result['read'])->toBe(0)
			->and($result['text'])->toBe('Cacti is not available.');
	}
})->with(array(
	'Telegraf' => array(STREAM_TEST_TELEGRAF),
	'collectd' => array(STREAM_TEST_COLLECTD),
	'statsd'   => array(STREAM_TEST_CURL),
	'OTLP'     => array(array('PATH_INFO' => '/v1/metrics')),
	'gNMI'     => array(array('PATH_INFO' => '/gnmi/metrics')),
));

it('answers 500 to a request that ends in a PHP error', function (array $server) {
	$result = stream_test_http_request($server, '{}', array('receiver' => array('telegraf', 'otlp', 'openconfig_gnmi'), 'start' => '<?php $GLOBALS["__test_fatal"] = true;'));

	expect($result['status'])->toBe(500)
		->and($result['fatal'])->not->toBe('');
})->with(array(
	'Telegraf' => array(STREAM_TEST_TELEGRAF),
	'OTLP'     => array(array('PATH_INFO' => '/v1/metrics')),
	'gNMI'     => array(array('PATH_INFO' => '/gnmi/metrics')),
));

it('reads nothing of a request without a valid key', function (string $provider, array $server, string $body, array $get) {
	foreach (array('', 'other') as $key) {
		$result = stream_test_http_request($server, $body, array('receiver' => $provider, 'get' => $get, 'key' => $key));

		expect($result['status'])->toBe(401)
			->and($result['read'])->toBe(0)
			->and($result['stored'])->toBe(array());
	}
})->with('stream senders');

it('reads nothing while the receiver or the plugin is disabled', function (string $provider, array $server, string $body, array $get) {
	foreach (array(array('receiver' => ''), array('receiver' => $provider, 'enabled' => false)) as $options) {
		$result = stream_test_http_request($server, $body, $options + array('get' => $get));

		expect($result['status'])->toBe(404)
			->and($result['read'])->toBe(0)
			->and($result['stored'])->toBe(array());
	}
})->with('stream senders');

it('answers 413 to a request over the size limit and stores nothing', function (string $provider, array $server, string $body, array $get) {
	$result = stream_test_http_request($server, $body, array('receiver' => $provider, 'get' => $get, 'pad' => STREAM_HTTP_MAX_BYTES + 100000));

	// PHP reads streams in blocks, so a little more than the limit
	expect($result['status'])->toBe(413)
		->and($result['read'])->toBeLessThan(STREAM_HTTP_MAX_BYTES + 65536)
		->and($result['stored'])->toBe(array())
		->and(implode("\n", $result['log']))->toContain('stream from 198.51.100.7 that is too large for Stream Receiver 501')
		->and($result['keys'])->toContain('stream_too_large:501');
})->with('stream senders');

it('stores a request as large as the limit', function (string $provider, array $server, string $body, array $get, int $status, string $table) {
	$result = stream_test_http_request($server, $body, array('receiver' => $provider, 'get' => $get, 'pad' => STREAM_HTTP_MAX_BYTES));

	expect($result['status'])->toBe($status)
		->and($result['stored'])->toContain($table);
})->with('stream senders');

it('still answers 400 to the Command format of collectd', function () {
	$result = stream_test_http_request(array('CONTENT_TYPE' => 'text/plain') + STREAM_TEST_COLLECTD, 'PUTVAL "a/users/users" interval=10 N:1', array('receiver' => 'collectd'));

	expect($result['status'])->toBe(400)
		->and(implode("\n", $result['log']))->toContain('uses the Command format');
});

it('answers 415 to JSON from a sender it does not support', function () {
	$result = stream_test_http_request(array('CONTENT_TYPE' => 'application/json; charset=utf-8') + STREAM_TEST_CURL, '{"a": 1}', array('receiver' => 'statsd'));

	expect($result['status'])->toBe(415)
		->and($result['stored'])->toBe(array())
		->and($result['page'])->toBeFalse()
		->and(implode("\n", $result['log']))->toContain('Stream protocol is curl/8.14.1');
});

it('answers 415 to JSON a statsd receiver is sent', function () {
	$result = stream_test_http_request(STREAM_TEST_CURL, '{"a": 1}', array('receiver' => 'statsd'));

	expect($result['status'])->toBe(415)
		->and($result['stored'])->toBe(array())
		->and(implode("\n", $result['log']))->toContain('Stream protocol is curl/8.14.1');
});

it('reads nothing of JSON from an unknown sender while no statsd receiver is enabled', function () {
	$result = stream_test_http_request(array('CONTENT_TYPE' => 'APPLICATION/json; charset=utf-8') + STREAM_TEST_CURL, '{"a": 1}');

	expect($result['status'])->toBe(415)
		->and($result['read'])->toBe(0)
		->and(implode("\n", $result['log']))->toContain('Stream protocol is curl/8.14.1');
});

it('stores statsd lines that are declared as JSON', function () {
	$result = stream_test_http_request(array('CONTENT_TYPE' => 'application/json') + STREAM_TEST_CURL, "api.hits:1|c\n", array('receiver' => 'statsd'));

	expect($result['status'])->toBe(204)
		->and($result['stored'])->toContain('stream_statsd_state');
});

it('sends each format of a Telegraf agent to its own receiver', function (string $body, array $get, int $status, string $table) {
	$result = stream_test_http_request(STREAM_TEST_TELEGRAF, $body, array('receiver' => array('telegraf', 'statsd'), 'get' => $get));

	expect($result['status'])->toBe($status)
		->and($result['stored'])->toContain($table);
})->with(array(
	'lines'                           => array("api.hits:1|c\n", array(), 204, 'stream_statsd_state'),
	'JSON'                            => array('{"name":"mem","fields":{"used":5}}', array(), 200, 'stream_metrics_last'),
	'JSON with the statsd provider'   => array('{"name":"mem","fields":{"used":5}}', array('provider' => 'statsd'), 200, 'stream_metrics_last'),
	'JSON that holds a line'          => array('{"name":"a:1|c","fields":{"used":5}}', array(), 200, 'stream_metrics_last'),
	'a line that starts as JSON does' => array("{a}:1|c\n", array(), 204, 'stream_statsd_state'),
));

it('answers 404 to a format whose receiver is not enabled', function (string $receiver, string $body) {
	$result = stream_test_http_request(STREAM_TEST_TELEGRAF, $body, array('receiver' => $receiver));

	expect($result['status'])->toBe(404)
		->and($result['stored'])->toBe(array());
})->with(array(
	'lines' => array('telegraf', "api.hits:1|c\n"),
	'JSON'  => array('statsd', '{"name":"mem","fields":{"used":5}}'),
));

it('refuses and logs a body it cannot store', function (string $receiver, array $server, string $body, int $status, string $log) {
	$result = stream_test_http_request($server, $body, array('receiver' => $receiver));

	expect($result['status'])->toBe($status)
		->and($result['stored'])->toBe(array())
		->and($result['keys'])->toBe(array('stream_format:501'))
		->and(implode("\n", $result['log']))->toContain($log);
})->with(array(
	'compressed'                  => array('telegraf', array('HTTP_CONTENT_ENCODING' => 'gzip') + STREAM_TEST_TELEGRAF, 'compressed', 415, 'it is compressed'),
	'line protocol from Telegraf' => array('telegraf', STREAM_TEST_TELEGRAF, 'mem,host=a used=5 1', 415, 'data_format = "json"'),
	'cut off JSON from Telegraf'  => array('telegraf', STREAM_TEST_TELEGRAF, '{"metrics":[{"name":"mem"', 400, 'not the JSON format of telegraf'),
	'other JSON from Telegraf'    => array('telegraf', STREAM_TEST_TELEGRAF, '{"metrics":[{"a":1}]}', 400, 'not the JSON format of telegraf'),
	'a metrics value of Telegraf' => array('telegraf', STREAM_TEST_TELEGRAF, '{"metrics":5}', 400, 'not the JSON format of telegraf'),
	'text from collectd'          => array('collectd', STREAM_TEST_COLLECTD, 'users 1', 400, 'Format "JSON"'),
	'other JSON from collectd'    => array('collectd', STREAM_TEST_COLLECTD, '[{"a":1}]', 400, 'not the JSON format of collectd'),
	'text for statsd'             => array('statsd', STREAM_TEST_CURL, 'hello', 415, 'no statsd line'),
	'a statsd line of no value'   => array('statsd', STREAM_TEST_CURL, 'a:b|c', 415, 'no statsd line'),
));

it('answers a batch without metrics with 200', function () {
	$result = stream_test_http_request(STREAM_TEST_TELEGRAF, '{"metrics":[]}', array('receiver' => 'telegraf'));

	expect($result['status'])->toBe(200)
		->and($result['log'])->toBe(array());
});

it('logs a refused request only when its log line is due', function (string $body, int $pad, int $status) {
	$result = stream_test_http_request(STREAM_TEST_CURL, $body, array('receiver' => 'statsd', 'pad' => $pad, 'notify' => false));

	expect($result['status'])->toBe($status)
		->and($result['log'])->toBe(array());
})->with(array(
	'too large'      => array('a:1|c', 16777217, 413),
	'another format' => array('hello', 0, 415),
));

it('knows the log lines of refused requests on the Notifications page', function () {
	require_once __DIR__ . '/../../includes/notifications.php';

	expect(stream_notifications())->toHaveKeys(array('stream_too_large:*', 'stream_format:*', 'stream_device_batch'));
});

/**
 * A body of $count parts, numbered from 1.
 */
function stream_test_http_parts(string $start, string $part, int $count, string $separator, string $end): string {
	return $start . implode($separator, array_map(function ($i) use ($part) {
		return sprintf($part, $i);
	}, range(1, $count))) . $end;
}

/**
 * A body of many small parts, each of which takes far more memory than its text.
 */
dataset('stream bodies of many parts', array(
	'Telegraf fields'  => array('telegraf', STREAM_TEST_TELEGRAF, array(), '[{"name":"m","fields":{', '"%d":1', ',', '}}]'),
	'Telegraf tags'    => array('telegraf', STREAM_TEST_TELEGRAF, array(), '[{"name":"m","fields":{"a":1},"tags":{', '"%d":""', ',', '}}]'),
	'Telegraf objects' => array('telegraf', STREAM_TEST_TELEGRAF, array(), '[{"name":"m","fields":{"a":1}},', '{"":%d}', ',', ']'),
	'collectd values'  => array('collectd', STREAM_TEST_COLLECTD, array(), '[{"plugin":"a","type":"b","values":[', '%d', ',', ']}]'),
	'statsd values'    => array('statsd', STREAM_TEST_CURL, array('provider' => 'statsd'), 'a:', '%d|c', ':', ''),
	'statsd names'     => array('statsd', STREAM_TEST_CURL, array(), '', 'a%d:1|ms', "\n", ''),
	'gNMI fields'      => array('openconfig_gnmi', array('HTTP_X_GNMI_GATEWAY' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'PATH_INFO' => '/gnmi/metrics') + STREAM_TEST_CURL, array(), '{"metrics":[{"name":"m","tags":{"source":"router","path":"/"},"fields":{', '"%d":1', ',', '}}]}'),
	'gNMI status'      => array('openconfig_gnmi', array('HTTP_X_GNMI_GATEWAY' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479', 'PATH_INFO' => '/gnmi/status') + STREAM_TEST_CURL, array(), '{"targets":[', '{"":%d}', ',', ']}'),
	'OTLP objects'     => array('otlp', array('CONTENT_TYPE' => 'application/json', 'PATH_INFO' => '/v1/metrics') + STREAM_TEST_CURL, array(), '{"resourceMetrics":[', '{"":%d}', ',', ']}'),
));

it('takes as many values as the memory limit allows and answers 413 to more', function (string $provider, array $server, array $get, string $start, string $part, string $separator, string $end) {
	$send = function (int $count) use ($provider, $server, $get, $start, $part, $separator, $end) {
		$body = stream_test_http_parts($start, $part, $count, $separator, $end);

		$result = stream_test_http_request($server, $body, array('receiver' => $provider, 'get' => $get, 'memory' => '32M'));

		expect($result['fatal'])->toBe('')
			->and($result['status'])->toBeIn(array(200, 204, 413))
			->and(preg_grep('/too large for Stream Receiver 501/', $result['log']))->toHaveCount($result['status'] === 413 ? 1 : 0);

		return $result['status'] !== 413;
	};

	$taken   = 500;
	$refused = 60000;

	expect($send($taken))->toBeTrue()
		->and($send($refused))->toBeFalse();

	while ($refused - $taken > 100) {
		$middle = intdiv($taken + $refused, 2);

		if ($send($middle)) {
			$taken = $middle;
		} else {
			$refused = $middle;
		}
	}
})->with('stream bodies of many parts');

/*
 * Each body needs more memory than is left in one step only, so without the
 * check of that step it would be taken.
 */
it('checks the memory each step of a request needs', function (string $provider, array $server, int $memory, array $parts) {
	$result = stream_test_http_request($server, stream_test_http_parts(...$parts), array('receiver' => $provider, 'memory' => $memory . 'M'));

	expect($result['status'])->toBe(413)
		->and($result['fatal'])->toBe('')
		->and($result['stored'])->toBe(array());
})->with(array(
	'telling JSON from lines' => array('statsd', STREAM_TEST_CURL, 32, array('', '[', 90000, '', ':1|c')),
	'decoding OTLP'           => array('otlp', array('CONTENT_TYPE' => 'application/json', 'PATH_INFO' => '/v1/metrics'), 32, array('{"resourceMetrics":[],"a":[', '{}', 60000, ',', ']}')),
	'storing OTLP values'     => array('otlp', array('CONTENT_TYPE' => 'application/json', 'PATH_INFO' => '/v1/metrics'), 24, array('{"resourceMetrics":[{"resource":{"attributes":[{"key":"host.name","value":{"stringValue":"a"}}]},"scopeMetrics":[{"metrics":[{"name":"system.cpu.load_average.1m","gauge":{"dataPoints":[', '{"asInt":1,"timeUnixNano":"' . time() . '000000000"}', 4000, ',', ']}}]}]}]}')),
));

it('reads no more of a request than a quarter of the memory left', function () {
	$result = stream_test_http_request(STREAM_TEST_TELEGRAF, '{"metrics":[]}', array('receiver' => 'telegraf', 'memory' => '32M', 'pad' => 10000000));

	expect($result['status'])->toBe(413)
		->and($result['read'])->toBeLessThan(8388608);
});

it('shows a browser the information page', function () {
	foreach (array(true, false) as $enabled) {
		$result = stream_test_http_request(array('HTTP_USER_AGENT' => 'Mozilla/5.0'), 'ignored', array('method' => 'GET', 'key' => '', 'enabled' => $enabled));

		expect($result['status'])->toBe(200)
			->and($result['page'])->toBeTrue()
			->and($result['read'])->toBe(0);
	}
});
