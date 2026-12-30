<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * The receive path at scale: the shared cache, chunked multi-row writes,
 * purging the latest values, and deciding which graphs received data is
 * ready for.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../setup.php';

	foreach (array('DATA_INPUT_TYPE_STREAM' => 7, 'DATA_INPUT_TYPE_STREAM_QUERY' => 8) as $name => $value) {
		if (!defined($name)) {
			define($name, $value);
		}
	}
});

beforeEach(function () {
	stream_test_reset_db();
});

afterAll(function () {
	stream_test_reset_db();
});

it('caches answers until they expire, loads each once, and runs periodic work once a period', function () {
	$loads  = 0;
	$loader = function () use (&$loads) {
		return ++$loads;
	};

	expect(stream_cache_get('scale', 'a', 60, $loader))->toBe(1);
	expect(stream_cache_get('scale', 'a', 60, $loader))->toBe(1);

	stream_cache_fetch('scale', 'missing', $found);

	expect($found)->toBeFalse();

	// A cached miss is an answer too
	stream_cache_set('scale', 'zero', 0, 60);

	expect(stream_cache_fetch('scale', 'zero', $found))->toBe(0);
	expect($found)->toBeTrue();

	stream_cache_delete('scale', 'a');

	expect(stream_cache_get('scale', 'a', 60, $loader))->toBe(2);

	// An entry whose time is up is loaded again
	stream_cache_set('scale', 'old', 'stale', 0);

	expect(stream_cache_get('scale', 'old', 60, $loader))->toBe(3);

	expect(stream_cache_once('scale', 'work', 60))->toBeTrue();
	expect(stream_cache_once('scale', 'work', 60))->toBeFalse();

	stream_cache_reset();

	expect(stream_cache_once('scale', 'work', 60))->toBeTrue();
	expect(stream_cache_key('scale', 'a'))->toStartWith('cacti_stream:');
});

it('writes many rows in statements of at most a chunk each', function () {
	$rows = array();

	for ($i = 0; $i < 2500; $i++) {
		$rows[] = array($i, "r$i", $i * 2);
	}

	expect(stream_execute_rows('INSERT INTO t (a, b, c) VALUES ', '(?, ?, FROM_UNIXTIME(?))', $rows, ' ON DUPLICATE KEY UPDATE c = VALUES(c)'))->toBeTrue();

	$calls = $GLOBALS['__test_db_calls'];

	expect($calls)->toHaveCount(3);
	expect(array_map(function ($call) {
		return count($call['params']);
	}, $calls))->toBe(array(3000, 3000, 1500));
	expect(substr_count($calls[2]['sql'], '(?, ?, FROM_UNIXTIME(?))'))->toBe(500);
	expect($calls[2]['sql'])->toEndWith(' ON DUPLICATE KEY UPDATE c = VALUES(c)');
	expect($calls[1]['params'][0])->toBe(1000);

	// Every chunk is written even when one fails, and a failed chunk is retried row by row
	$GLOBALS['__test_db_calls']          = array();
	$GLOBALS['__test_db_execute_result'] = false;

	expect(stream_execute_rows('INSERT INTO t (a) VALUES ', '(?)', array(array(1), array(2), array(3)), '', 2))->toBeFalse();
	expect(array_column($GLOBALS['__test_db_calls'], 'params'))->toBe(array(array(1, 2), array(1), array(2), array(3)));
});

it('loses only the row MySQL rejects, not the rest of its statement', function () {
	$GLOBALS['__test_db_calls'] = array();

	// MySQL fails any statement holding the row with a year past 3000
	$GLOBALS['__test_db_execute_result'] = fn ($sql, $params) => !in_array(32503680000, $params, true);

	$rows = array(array(11, 'used', 1765000000, '1'), array(12, 'used', 32503680000, '2'), array(13, 'used', 1765000000, '3'));

	expect(stream_execute_rows('INSERT INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES ', '(?, ?, FROM_UNIXTIME(?), ?)', $rows))->toBeFalse();

	$written = array_filter($GLOBALS['__test_db_calls'], fn ($call) => count($call['params']) == 4 && $call['params'][2] != 32503680000);

	expect(array_column(array_column($written, 'params'), 0))->toBe(array(11, 13));

	$GLOBALS['__test_db_execute_result'] = true;
});

it('stores the latest values of a batch in key order, once per metric, and marks a changed Device for graphs', function () {
	$save = function (string $host, string $field, string $value, int $host_id = 5) {
		return array('provider_id' => 1, 'receiver_id' => 1, 'host' => $host, 'host_id' => $host_id, 'class' => 'cpu', 'class_index' => '',
			'field' => $field, 'value' => $value, 'dstype' => 'gauge', 'tags' => '', 'date_observed' => '2026-12-06 12:00:00');
	};

	expect(stream_store_metrics_last(array($save('b', 'idle', '1'), $save('a', 'user', '2'), $save('b', 'idle', '3'))))->toBeTrue();

	$call = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0))[0];

	expect(array_chunk($call['params'], 12))->toHaveCount(2);
	expect(array_column(array_chunk($call['params'], 12), 2))->toBe(array('a', 'b'));
	expect(array_chunk($call['params'], 12)[1][9])->toBe('3');

	// Both comparisons need the old row, so graphed is assigned first.
	$check = 'graphed = IF(host_id = VALUES(host_id) AND dstype = VALUES(dstype), graphed, 0)';
	expect($call['sql'])->toContain($check);
	expect(strpos($call['sql'], $check))->toBeLessThan(strpos($call['sql'], 'host_id = VALUES(host_id),'))
		->and(strpos($call['sql'], $check))->toBeLessThan(strpos($call['sql'], 'dstype = VALUES(dstype),', strpos($call['sql'], $check) + strlen($check)));
});

it('stores rows with long tags in short statements', function () {
	$saves = array();

	for ($i = 0; $i < 1000; $i++) {
		$saves[] = array('provider_id' => 1, 'receiver_id' => 1, 'host' => 'a', 'host_id' => 5, 'class' => 'cpu', 'class_index' => '', 'field' => 'f' . $i,
			'value' => '1', 'dstype' => 'gauge', 'tags' => json_encode(array('a' => str_repeat('x', 8000))), 'date_observed' => '2026-12-06 12:00:00');
	}

	stream_cache_reset();
	stream_test_set_db_fetch_cell_prepared_return('65535');

	expect(stream_store_metrics_last($saves))->toBeTrue();

	$calls = array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0);

	expect(array_map(fn ($call) => count($call['params']) / 12, array_values($calls)))->toBe(array(523, 477));

	stream_cache_reset();
});

it('purges latest values older than the retention a chunk at a time', function () {
	$GLOBALS['__test_db_affected_rows'] = array(5000, 5000, 12);

	expect(stream_metrics_last_purge())->toBe(10012);
	expect($GLOBALS['__test_db_calls'])->toHaveCount(3);
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(86400));
	expect($GLOBALS['__test_db_calls'][0]['sql'])->toContain('LIMIT 5000');

	$GLOBALS['__test_config']['stream_metrics_retention'] = '3600';

	expect(stream_metrics_retention())->toBe(3600);
	expect(stream_metrics_retention_label())->toBe('1 Hour');

	// A value the setting does not offer falls back to a day
	$GLOBALS['__test_config']['stream_metrics_retention'] = '999';

	expect(stream_metrics_retention())->toBe(86400);
});

it('takes no index from the one instance of a Windows performance object', function () {
	expect(stream_telegraf_index_tags('win_scale_object', array('instance' => '------', 'objectname' => 'Memory')))->toBe(array());
	expect(stream_telegraf_index_tags('win_scale_object', array('instance' => 'C:', 'objectname' => 'LogicalDisk')))->toBe(array('instance'));
});

it('gives a new Stream Device its template through the save hook, so Cacti does not run graph automation', function () {
	stream_device_template_pending(12);

	expect(stream_api_device_save(array('id' => 0, 'host_template_id' => 0))['host_template_id'])->toBe(12);

	// An existing Device keeps what it is saved with
	expect(stream_api_device_save(array('id' => 7, 'host_template_id' => 3))['host_template_id'])->toBe(3);

	stream_device_template_pending(0);

	expect(stream_api_device_save(array('id' => 0, 'host_template_id' => 4))['host_template_id'])->toBe(4);
});

it('finds the graphs received data is ready for, as Boost would store it', function () {
	$rows = array(
		array('provider' => 'scaleprov', 'class' => 'mem', 'class_index' => '', 'field' => 'used'),
		array('provider' => 'scaleprov', 'class' => 'net', 'class_index' => 'eth0', 'field' => 'rx'),
		array('provider' => 'scaleprov', 'class' => 'cpu0', 'class_index' => 'x', 'field' => 'busy'),
	);

	$received = stream_graph_keys(9, $rows);

	expect($received)->toHaveKey(stream_data_source_key(9, 'scaleprov', 'net', 'eth0', 'rx'));
	expect($received)->toHaveKey(stream_data_source_key(9, 'scaleprov', 'net', '*', 'rx'));

	$data_sources = array(
		array('data_template_id' => 1, 'data_source_name' => 'used', 'data_source_type_id' => 1, 'provider' => 'scaleprov', 'class' => 'mem'),
		array('data_template_id' => 1, 'data_source_name' => 'free', 'data_source_type_id' => 1, 'provider' => 'scaleprov', 'class' => 'mem'),
		array('data_template_id' => 2, 'data_source_name' => 'total', 'data_source_type_id' => 1, 'provider' => 'scaleprov', 'class' => 'swap'),
	);

	// 10 has its data, 11 lacks swap, 12 mixes in a Data Template that is not Stream Data, 13 has none
	$graphs = array(10 => array(1), 11 => array(1, 2), 12 => array(1, 99), 13 => array());

	expect(stream_graph_ready_plain(9, $data_sources, $graphs, $received))->toBe(array(10));

	$received += stream_graph_keys(9, array(array('provider' => 'scaleprov', 'class' => 'swap', 'class_index' => '', 'field' => 'total')));

	expect(stream_graph_ready_plain(9, $data_sources, $graphs, $received))->toBe(array(10, 11));

	// A query graph needs a field of each of its Data Templates for the index
	$stream = array('provider' => 'scaleprov', 'class' => 'net');
	$rx     = array('data_template_id' => 5, 'data_source_name' => 'rx', 'data_source_type_id' => 2);
	$errors = array('data_template_id' => 6, 'data_source_name' => 'errors', 'data_source_type_id' => 2);

	expect(stream_graph_index_ready(9, 71, $stream, 'eth0', array($rx), $received))->toBeTrue();
	expect(stream_graph_index_ready(9, 71, $stream, 'eth1', array($rx), $received))->toBeFalse();
	expect(stream_graph_index_ready(9, 71, $stream, 'eth0', array($rx, $errors), $received))->toBeFalse();
	expect(stream_graph_index_ready(9, 71, $stream, 'eth0', array(), $received))->toBeFalse();

	// A query indexed by class name finds the class whatever its index
	expect(stream_graph_index_ready(9, 72, array('provider' => 'scaleprov', 'index_source' => 'class'), 'cpu0', array(array('data_template_id' => 7, 'data_source_name' => 'busy', 'data_source_type_id' => 1)), $received))->toBeTrue();

	// A query reads the metrics of its provider and class, or every class when indexed by class name
	expect(stream_graph_query_rows($rows, $stream))->toBe(array($rows[1]));
	expect(stream_graph_query_rows($rows, array('provider' => 'scaleprov', 'index_source' => 'class')))->toBe($rows);
	expect(stream_graph_query_rows($rows, array('provider' => 'other', 'class' => 'net')))->toBe(array());
});