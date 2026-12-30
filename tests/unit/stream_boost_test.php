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
 * Unit coverage for writing received values to Boost: the map from stream
 * values to Stream data sources, and the Boost rows built from a batch.
 * Provider ids 901 and 902 are reserved for this test because provider names
 * are cached.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	stream_test_set_db_fetch_cell_prepared_return('telegraf');
	stream_provider_name(901);
	stream_test_set_db_fetch_cell_prepared_return('collectd');
	stream_provider_name(902);
	stream_test_set_db_fetch_cell_prepared_return('');
});

/**
 * The data sources of a Device with a Telegraf memory data source, a
 * Telegraf CPU and statsd timing data query and a collectd interface query.
 */
function stream_test_boost_map(): array {
	$plain = array(
		array('local_data_id' => 11, 'data_source_name' => 'used', 'data_source_type_id' => 1, 'provider' => 'telegraf', 'class' => 'mem'),
	);

	$indexed = array(
		array('local_data_id' => 21, 'snmp_query_id' => 1, 'snmp_index' => 'cpu-total', 'data_source_name' => 'usage_user', 'data_source_type_id' => 1),
		array('local_data_id' => 31, 'snmp_query_id' => 2, 'snmp_index' => 'db_query', 'data_source_name' => 'p90', 'data_source_type_id' => 1),
		array('local_data_id' => 41, 'snmp_query_id' => 3, 'snmp_index' => 'eth0', 'data_source_name' => 'if_octets_rx', 'data_source_type_id' => 3),
		array('local_data_id' => 51, 'snmp_query_id' => 4, 'snmp_index' => 'cpu-total', 'data_source_name' => 'time_user', 'data_source_type_id' => 2),
	);

	$streams = array(
		1 => array('provider' => 'telegraf', 'catalogue' => 'telegraf', 'class' => 'cpu', 'index_source' => 'class_index'),
		2 => array('provider' => 'telegraf', 'catalogue' => 'telegraf_statsd', 'catalogue_class' => 'telegraf_statsd_timing', 'index_source' => 'class',
			'filter' => array('tag' => 'metric_type', 'value' => 'timing')),
		3 => array('provider' => 'collectd', 'catalogue' => 'collectd', 'class' => 'interface', 'index_source' => 'class_index'),
		4 => array('provider' => 'telegraf', 'catalogue' => 'telegraf', 'class' => 'cpu', 'index_source' => 'class_index'),
	);

	return stream_build_data_source_map(7, $plain, $indexed, $streams);
}

/**
 * A recent sample time, inside the window the plugin stores.
 */
function stream_test_boost_time(): int {
	static $time = null;

	return $time ?? ($time = strtotime(date('Y-m-d H:i:00', time() - 600)));
}

function stream_test_save(int $provider_id, string $class, string $class_index, string $field, $value, string $dstype = 'gauge'): array {
	return array(
		'provider_id'   => $provider_id,
		'host_id'       => 7,
		'class'         => $class,
		'class_index'   => $class_index,
		'field'         => $field,
		'value'         => (string) $value,
		'dstype'        => $dstype,
		'date_observed' => date('Y-m-d H:i:s', stream_test_boost_time()),
	);
}

it('writes each value to the Stream data source that stores its field', function () {
	$map   = stream_test_boost_map();
	$saves = array(
		stream_test_save(901, 'mem', '', 'used', 3335778304),
		stream_test_save(901, 'cpu', 'cpu-total', 'usage_user', 11.4),
		stream_test_save(901, 'db_query', '', '90_percentile', 41.5),
		stream_test_save(902, 'interface', 'eth0', 'if_octets_rx', 3284081640, 'derive'),
		stream_test_save(901, 'cpu', 'cpu-total', 'time_user', 12345.67, 'counter'),
		stream_test_save(901, 'cpu', 'cpu1', 'usage_user', 4.2),
		stream_test_save(901, 'mem', '', 'not_stored', 1),
	);

	$rows = stream_boost_rows($saves, function ($host_id) use ($map) {
		return $map;
	});

	$time = stream_test_boost_time();

	expect($rows)->toBe(array(
		array('local_data_id' => 11, 'rrd_name' => 'used', 'time' => $time, 'output' => '3335778304'),
		array('local_data_id' => 21, 'rrd_name' => 'usage_user', 'time' => $time, 'output' => '11.4'),
		array('local_data_id' => 31, 'rrd_name' => 'p90', 'time' => $time, 'output' => '41.5'),
		array('local_data_id' => 41, 'rrd_name' => 'if_octets_rx', 'time' => $time, 'output' => '3284081640'),
		array('local_data_id' => 51, 'rrd_name' => 'time_user', 'time' => $time, 'output' => '12345670'),
	));
});

it('writes the first sample of a counter after its server restarted as unknown, and a gauge as it is', function () {
	$map   = stream_test_boost_map();
	$saves = array(
		stream_test_save(902, 'interface', 'eth0', 'if_octets_rx', 3284081640, 'derive') + array('restarted' => true),
		stream_test_save(901, 'cpu', 'cpu-total', 'time_user', 12345.67, 'counter') + array('restarted' => true),
		stream_test_save(901, 'mem', '', 'used', 5) + array('restarted' => true),
	);

	expect(array_column(stream_boost_rows($saves, fn ($host_id) => $map), 'output'))->toBe(array('U', 'U', '5'));
});

it('writes the Unix time a value was sent at, also in the hour repeated when DST ends', function () {
	$zone = date_default_timezone_get();

	date_default_timezone_set('America/New_York');

	// 01:30 EST on 2026-11-01, an hour after 01:30 EDT, which has the same local time
	$est  = 1793514600;
	$save = stream_test_save(901, 'mem', '', 'used', 5);

	$save['time']          = $est;
	$save['date_observed'] = date('Y-m-d H:i:s', $est);

	expect($save['date_observed'])->toBe('2026-11-01 01:30:00')
		->and(strtotime($save['date_observed']))->not->toBe($est);

	stream_sample_window(false);

	$map  = stream_test_boost_map();
	$rows = stream_boost_rows(array($save), fn ($host_id) => $map);

	stream_sample_window(true);
	date_default_timezone_set($zone);

	expect($rows[0]['time'])->toBe($est);
});

it('writes no Boost row timed far ahead of or behind the server clock', function () {
	$map   = stream_test_boost_map();
	$saves = array();

	foreach (array(time() + 3600, time() + 400, time() - 8 * 86400, 32503680000) as $time) {
		$save = stream_test_save(901, 'mem', '', 'used', 1);

		$save['date_observed'] = date('Y-m-d H:i:s', $time);
		$saves[] = $save;
	}

	$saves[] = stream_test_save(901, 'mem', '', 'used', 2);

	$rows = stream_boost_rows($saves, fn ($host_id) => $map);

	expect(array_column($rows, 'output'))->toBe(array('2'));
});

it('keeps only the values of a batch timed within the window, and says which sender sent the others', function () {
	$now   = 1765000000;
	$saves = array(
		array('host' => 'ok', 'date_observed' => date('Y-m-d H:i:s', $now - 6 * 86400)),
		array('host' => 'ok', 'date_observed' => date('Y-m-d H:i:s', $now + 300)),
		array('host' => 'skewed', 'date_observed' => date('Y-m-d H:i:s', $now + 301)),
		array('host' => 'skewed', 'date_observed' => '3021-01-01 00:00:00'),
		array('host' => 'old', 'date_observed' => date('Y-m-d H:i:s', $now - 7 * 86400 - 1)),
		array('host' => 'junk', 'date_observed' => 'not a time'),
	);

	$GLOBALS['__test_cacti_log'] = array();

	expect(array_column(stream_sample_times_filter($saves, $now), 'host'))->toBe(array('ok', 'ok'));
	expect(count(preg_grep('/discarded 2 values from skewed/', $GLOBALS['__test_cacti_log'])))->toBe(1);
	expect(count(preg_grep('/from (old|junk) /', $GLOBALS['__test_cacti_log'])))->toBe(2);
});

it('keeps the sample scale of user named metrics whose name matches a catalogue entry', function () {
	// ESPHome's catalogue scales energy (kWh) by 1000, but a sensor its user named energy may report Wh
	$map = stream_build_data_source_map(7, array(),
		array(array('local_data_id' => 61, 'snmp_query_id' => 5, 'snmp_index' => 'energy', 'data_source_name' => 'value', 'data_source_type_id' => 3)),
		array(5 => array('provider' => 'esphome', 'catalogue' => 'esphome', 'class' => 'sensor', 'index_source' => 'field')));

	expect(array_column(array_merge(...array_values($map)), 'scale', 'local_data_id'))->toBe(array(61 => null));
});

it('writes an unknown value for each item of a data source that a batch has no value for', function () {
	// A MariaDB status variable such as com_multi is only sent by some server versions
	$map = stream_build_data_source_map(7, array(),
		array(
			array('local_data_id' => 71, 'snmp_query_id' => 6, 'snmp_index' => '127.0.0.1:3306', 'data_source_name' => 'com_kill', 'data_source_type_id' => 3),
			array('local_data_id' => 71, 'snmp_query_id' => 6, 'snmp_index' => '127.0.0.1:3306', 'data_source_name' => 'com_multi', 'data_source_type_id' => 3),
			array('local_data_id' => 72, 'snmp_query_id' => 6, 'snmp_index' => '127.0.0.1:3306', 'data_source_name' => 'com_do', 'data_source_type_id' => 3),
		),
		array(6 => array('provider' => 'telegraf', 'catalogue' => 'telegraf', 'class' => 'mysql', 'index_source' => 'class_index')));

	$saves  = array(stream_test_save(901, 'mysql', '127.0.0.1:3306', 'com_kill', 4));
	$lookup = fn ($host_id) => $map;
	$time   = stream_test_boost_time();

	// Data source 72 got no value at all, so it is left for the silent data source check
	expect(iterator_to_array(stream_boost_statements(array(7 => stream_boost_rows($saves, $lookup)), $lookup, 100)))->toBe(array(array(
		array(71, 'com_kill', $time, '4'),
		array(71, 'com_multi', $time, 'U'),
	)));

	$saves[] = stream_test_save(901, 'mysql', '127.0.0.1:3306', 'com_multi', 0);

	expect(iterator_to_array(stream_boost_statements(array(7 => stream_boost_rows($saves, $lookup)), $lookup, 100)))->toBe(array(array(
		array(71, 'com_kill', $time, '4'),
		array(71, 'com_multi', $time, '0'),
	)));
});

it('leaves out collectd rates meant for counting data sources', function () {
	$map   = stream_test_boost_map();
	$saves = array(stream_test_save(902, 'interface', 'eth0', 'if_octets_rx', 812.4, 'gauge'));

	expect(stream_boost_rows($saves, function ($host_id) use ($map) {
		return $map;
	}))->toBe(array());
});

it('collects nothing from a class Disabled on the Device, whose values still arrive', function () {
	$map   = stream_test_boost_map();
	$saves = array(stream_test_save(901, 'mem', '', 'used', 5), stream_test_save(901, 'cpu', 'cpu-total', 'usage_user', 2));

	$rows = stream_boost_rows($saves, fn ($host_id) => $map, fn ($host_id) => array('mem' => true));

	expect(array_column($rows, 'local_data_id'))->toBe(array(21));
});

it('writes nothing for values of unknown Devices', function () {
	$saves = array(stream_test_save(901, 'mem', '', 'used', 1));
	$saves[0]['host_id'] = 0;

	expect(stream_boost_rows($saves, function ($host_id) {
		throw new RuntimeException('no lookup expected');
	}))->toBe(array());
});

it('hands values to poller_output plugins one sample time at a time, as Cacti\'s poller does', function () {
	$rows = array(
		array('local_data_id' => 11, 'rrd_name' => 'used', 'time' => 1060, 'output' => '5'),
		array('local_data_id' => 11, 'rrd_name' => 'free', 'time' => 1060, 'output' => '7'),
		array('local_data_id' => 11, 'rrd_name' => 'used', 'time' => 1000, 'output' => '4'),
		array('local_data_id' => 21, 'rrd_name' => 'count', 'time' => 1060, 'output' => '128'),
	);

	$arrays = stream_poller_output_arrays($rows, function ($id) {
		return array('path' => "/rra/ds_$id.rrd", 'data_template_id' => $id * 10);
	});

	expect($arrays)->toBe(array(
		array('/rra/ds_11.rrd' => array('local_data_id' => 11, 'data_template_id' => 110, 'times' => array(1000 => array('used' => '4')))),
		array(
			'/rra/ds_11.rrd' => array('local_data_id' => 11, 'data_template_id' => 110, 'times' => array(1060 => array('used' => '5', 'free' => '7'))),
			'/rra/ds_21.rrd' => array('local_data_id' => 21, 'data_template_id' => 210, 'times' => array(1060 => array('count' => '128'))),
		),
	));
});

it('finds the data sources silent for longer than their Device timeout', function () {
	expect(stream_silent_data_sources(array(
		array('local_data_id' => 1, 'age' => '300', 'stream_timeout' => 0),
		array('local_data_id' => 2, 'age' => '301', 'stream_timeout' => 0),
		array('local_data_id' => 3, 'age' => '600', 'stream_timeout' => 900),
		array('local_data_id' => 4, 'age' => '61',  'stream_timeout' => 60),
	), 300))->toBe(array(2, 4));
});

it('maps cumulative OTLP CPU seconds to milliseconds by CPU and skips deltas on DERIVE', function () {
	stream_test_set_db_fetch_cell_prepared_return('otlp');
	stream_provider_name(916);
	stream_test_set_db_fetch_cell_prepared_return('');

	$stream = simplexml_load_file(__DIR__ . '/../../resource/stream_queries/otlp_cpu.xml')->stream;
	$map = stream_build_data_source_map(7, array(), array(
		array('local_data_id' => 71, 'snmp_query_id' => 51, 'snmp_index' => '0', 'data_source_name' => 'user', 'data_source_type_id' => 3),
	), array(51 => json_decode(json_encode($stream), true)));

	$rows = stream_boost_rows(array(
		stream_test_save(916, 'system.cpu.time', '0', 'user', 1.125, 'derive'),
		stream_test_save(916, 'system.cpu.time', '1', 'user', 2.25, 'derive'),
		stream_test_save(916, 'system.cpu.time', '0', 'user', 0.5, 'absolute'),
	), fn ($id) => $map);

	expect($rows)->toBe(array(
		array('local_data_id' => 71, 'rrd_name' => 'user', 'time' => stream_test_boost_time(), 'output' => '1125'),
	));
});

it('waits for matching OTLP aggregation types before creating indexed and plain graphs', function () {
	$cpu = array('provider' => 'otlp', 'class' => 'system.cpu.time', 'class_index' => '0', 'field' => 'user');
	$sum = array('data_template_id' => 13, 'data_source_name' => 'user', 'data_source_type_id' => 3);
	$mem = array('provider' => 'otlp', 'class' => 'system.memory.usage', 'class_index' => '', 'field' => 'used');
	$used = array('data_template_id' => 14, 'data_source_name' => 'used', 'data_source_type_id' => 1) + $mem;

	$deltas = stream_graph_keys(7, array($cpu + array('dstype' => 'absolute'), $mem + array('dstype' => 'absolute')));
	$normal = stream_graph_keys(7, array($cpu + array('dstype' => 'derive'), $mem + array('dstype' => 'gauge')));

	expect(stream_graph_index_ready(7, 51, $cpu, '0', array($sum), $deltas))->toBeFalse()
		->and(stream_graph_index_ready(7, 51, $cpu, '0', array($sum), $normal))->toBeTrue()
		->and(stream_graph_ready_plain(7, array($used), array(11 => array(14)), $deltas))->toBeEmpty()
		->and(stream_graph_ready_plain(7, array($used), array(11 => array(14)), $normal))->toBe(array(11));
});
