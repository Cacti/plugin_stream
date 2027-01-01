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

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/otlp.php';
});

beforeEach(function () {
	stream_test_reset_db();
});

afterEach(function () {
	stream_test_reset_db();
});

/**
 * Wrap test metrics in an OTLP JSON request.
 *
 * @param array  $metrics The metrics of a single scope.
 * @param string $host    The resource name.
 *
 * @return string The encoded request.
 */
function stream_test_otlp(array $metrics, string $host = 'otel.example'): string {
	return json_encode(array('resourceMetrics' => array(array(
		'resource'     => array('attributes' => array(
			array('key' => 'host.name', 'value' => array('stringValue' => $host)),
			array('key' => 'process.pid', 'value' => array('intValue' => '101')),
		)),
		'scopeMetrics' => array(array('metrics' => $metrics)),
	))));
}

it('maps OTLP CPU, process and network points with their own aggregation and scale', function () {
	$now   = time();
	$stamp = $now . '999999999';
	$cpu   = array('timeUnixNano' => $stamp, 'asDouble' => 3.125, 'attributes' => array(
		array('key' => 'cpu.logical_number', 'value' => array('intValue' => 0)),
		array('key' => 'cpu.mode', 'value' => array('stringValue' => 'idle')),
	));
	$net = array('timeUnixNano' => (int) $stamp, 'asInt' => '9007199254740993', 'attributes' => array(
		array('key' => 'device', 'value' => array('stringValue' => 'eth0')),
		array('key' => 'direction', 'value' => array('stringValue' => 'receive')),
	));

	$body = stream_test_otlp(array(
		array('name' => 'system.cpu.time', 'sum' => array('aggregationTemporality' => 2, 'isMonotonic' => true, 'dataPoints' => array($cpu))),
		array('name' => 'system.network.io', 'sum' => array('aggregationTemporality' => 1, 'isMonotonic' => true, 'dataPoints' => array($net))),
		array('name' => 'process.memory.usage', 'sum' => array('aggregationTemporality' => 2, 'dataPoints' => array(array('timeUnixNano' => $stamp, 'asInt' => '123')))),
	));

	list($rows, $rejected) = stream_otlp_decode($body, array());

	expect(stream_provider_methods('otlp'))->toBe(array('http'))
		->and($rejected)->toBe(0)
		->and(array_column($rows, 'class_index'))->toBe(array('0', 'eth0', '101'))
		->and(array_column($rows, 'field'))->toBe(array('idle', 'receive', 'value'))
		->and(array_column($rows, 'dstype'))->toBe(array('derive', 'absolute', 'gauge'))
		->and(array_column($rows, 'time'))->toBe(array($now, $now, $now))
		->and($rows[1]['value'])->toBe('9007199254740993')
		->and(stream_rrd_value($rows[0]['value'], $rows[0]['dstype'], $rows[0]['scale']))->toBe('3125');
});

it('reports unsupported and malformed points without looking up denied senders', function () {
	$point = array('timeUnixNano' => time() . '000000000', 'asInt' => '13');
	$body  = stream_test_otlp(array(
		array('name' => 'system.uptime', 'gauge' => array('dataPoints' => array(
			$point,
			array('asDouble' => 2) + $point,
			array('flags' => 1) + $point,
			array('asInt' => '9223372036854775808') + $point,
			array('timeUnixNano' => '123') + $point,
			array('asInt' => true) + $point,
		))),
		array('name' => 'system.disk.io', 'sum' => array('aggregationTemporality' => 2, 'isMonotonic' => true, 'dataPoints' => array($point))),
		array('name' => 'process.memory.usage', 'sum' => array('aggregationTemporality' => 1, 'dataPoints' => array($point))),
		array('name' => 'other', 'histogram' => array('dataPoints' => array($point, $point))),
	));

	list($rows, $rejected) = stream_otlp_decode($body, array('allowed_hosts' => '*.example'));

	expect($rows)->toHaveCount(1)
		->and($rows[0]['value'])->toBe('13')
		->and($rejected)->toBe(9);

	list($status, $response) = stream_otlp_http($body, array('allowed_hosts' => 'other-*'));

	expect($status)->toBe(200)
		->and($response['partialSuccess']['rejectedDataPoints'])->toBe('10')
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('rejects malformed batches before storage and accepts empty requests', function () {
	$bad = array('{', '[]', '{"resourceMetrics":{}}', '{"resourceMetrics":[null]}', '{"resourceMetrics":[{"resource":"host"}]}',
		stream_test_otlp(array(array('name' => 'x', 'sum' => new stdClass(), 'gauge' => new stdClass()))),
		stream_test_otlp(array(array('name' => 'x', 'gauge' => array('dataPoints' => array(false))))));

	foreach ($bad as $body) {
		expect(stream_otlp_http($body, array())[0])->toBe(400);
	}

	$large = stream_test_otlp(array(array('name' => 'system.uptime', 'gauge' => array('dataPoints' => array_fill(0, 4097, new stdClass())))));

	expect(stream_otlp_http($large, array())[0])->toBe(413)
		->and(json_encode(stream_otlp_http('{}', array())[1]))->toBe('{}')
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('stores only accepted OTLP points and reports database failures', function () {
	$receiver = array('id' => 618, 'provider_id' => 619);
	$point    = array('timeUnixNano' => time() . '000000000', 'asDouble' => 42.5);
	$body     = stream_test_otlp(array(
		array('name' => 'system.uptime', 'gauge' => array('dataPoints' => array($point))),
		array('name' => 'unknown', 'gauge' => array('dataPoints' => array($point))),
	));

	stream_lookup_host_id('otel.example', 0);

	list($status, $response) = stream_otlp_http($body, $receiver);
	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return str_contains($call['sql'] ?? '', 'INSERT INTO stream_metrics_last');
	});

	expect($status)->toBe(200)
		->and($response['partialSuccess']['rejectedDataPoints'])->toBe('1')
		->and($writes)->toHaveCount(1)
		->and(array_slice(reset($writes)['params'], 0, 10))->toBe(array(619, 618, 'otel.example', 0, 0, 'gauge', 'value', 'system.uptime', '', '42.5'));

	$GLOBALS['__test_db_execute_result'] = false;

	expect(stream_otlp_http($body, $receiver)[0])->toBe(503);

	// The Device has more data sources than the memory left can hold
	stream_lookup_host_id('otel.example', 620);

	$GLOBALS['__test_db_execute_result'] = true;
	$GLOBALS['__test_db_routes']         = array(
		array('/SELECT availability_method FROM host/', 7),
		array('/SELECT COUNT\(\*\)\s+FROM data_local/', 10 ** 9),
	);

	$limit = ini_set('memory_limit', '1G');

	expect(stream_otlp_http($body, $receiver)[0])->toBe(413);

	ini_set('memory_limit', $limit);
});

it('bounds compressed and uncompressed OTLP requests and checks the complete gzip member', function () {
	$body   = str_repeat(' ', STREAM_OTLP_MAX_BYTES - 2) . '{}';
	$gzip   = gzencode($body);
	$broken = $gzip;
	$broken[-8] = chr(ord($broken[-8]) ^ 1);

	expect(stream_otlp_body($body, 'identity'))->toBe(array(200, $body))
		->and(stream_otlp_body($gzip, 'gzip'))->toBe(array(200, $body))
		->and(stream_otlp_body($body . ' ', 'identity')[0])->toBe(413)
		->and(stream_otlp_body(gzencode($body . ' '), 'gzip')[0])->toBe(413)
		->and(stream_otlp_body($body . ' ', 'gzip')[0])->toBe(413)
		->and(stream_otlp_body($gzip, 'gzip, gzip')[0])->toBe(415);

	foreach (array('', '{}', substr($gzip, 0, -1), $broken, $gzip . $gzip, $gzip . 'extra') as $bad) {
		expect(stream_otlp_body($bad, 'gzip')[0])->toBe(400);
	}
});

it('keeps separate rejection reasons without storing sender data or changing receiver availability', function () {
	$point = array('timeUnixNano' => time() . '000000000', 'asInt' => '13');
	$body  = stream_test_otlp(array(
		array('name' => 'system.uptime', 'gauge' => array('dataPoints' => array($point, array('flags' => 1) + $point))),
		array('name' => 'unlisted', 'gauge' => array('dataPoints' => array($point))),
	));

	$receiver = array('id' => 620, 'provider' => 'otlp', 'method' => 'http', 'enabled' => 'on', 'provider_enabled' => 'on', 'auth_method' => 'none');

	list(, $rejected, $counts) = stream_otlp_decode($body, $receiver);
	expect($rejected)->toBe(2)
		->and($counts)->toBe(array('host' => 0, 'unsupported' => 1, 'invalid' => 1));

	list($code, $response, $counts) = stream_otlp_http($body, $receiver + array('allowed_hosts' => 'other-*'));
	expect($counts['host'])->toBe(3)
		->and($counts['accepted'])->toBe(0)
		->and($response['partialSuccess']['rejectedDataPoints'])->toBe('3');

	stream_otlp_record(620, $code, $counts + array('extra' => 'private'));
	$write = end($GLOBALS['__test_db_calls']);
	$receiver['otlp_last_batch'] = $write['params'][0];

	expect($write['params'][1])->toBe(620)
		->and($receiver['otlp_last_batch'])->not->toContain('private', 'otel.example')
		->and(stream_receiver_status($receiver, array(620 => 1), array())[2])->toContain('Accepted 0, rejected 3', 'Host 3')
		->and(stream_receiver_status($receiver, array(), array())[0])->toBe('Standby')
		->and(stream_otlp_status_title(''))->toContain('No OTLP batch');

	stream_otlp_record(620, 413);
	$write = end($GLOBALS['__test_db_calls']);
	expect(stream_otlp_status_title($write['params'][0]))->toContain('HTTP 413')->not->toContain('Accepted');
});
