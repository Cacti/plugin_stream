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
 * Unit coverage for process_telegraf() and the value helpers it uses.
 * Hosts are IP addresses so that no test resolves a name.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	// The examples carry the time they were captured
	stream_sample_window(false);
});

afterAll(function () {
	stream_sample_window(true);
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();
});

/**
 * Returns the rows process_telegraf() stored in stream_metrics_last, keyed
 * by field, each with the stored column values.
 */
function stream_test_stored_metrics(): array {
	$columns = array('provider_id', 'receiver_id', 'host', 'host_id', 'interval_time', 'dstype', 'field', 'class', 'class_index', 'value', 'tags', 'last_observed');
	$rows    = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0) {
			foreach (array_chunk($call['params'], count($columns)) as $values) {
				$row = array_combine($columns, $values);

				$rows[$row['class'] . '.' . $row['field']] = $row;
			}
		}
	}

	return $rows;
}

it('stores the numeric fields of a Telegraf batch against the tagged device and index', function () {
	$payload = json_encode(array('metrics' => array(
		array(
			'name'      => 'net',
			'tags'      => array('host' => '192.0.2.10', 'interface' => 'eth0', 'site' => 'nyc'),
			'fields'    => array('bytes_recv' => 1234, 'speed' => 1000, 'description' => 'uplink'),
			'timestamp' => 1764979200,
		),
		array(
			'name'      => 'system',
			'tags'      => array('host' => '192.0.2.10'),
			'fields'    => array('load1' => 0.25, 'uptime_format' => '1 day'),
			'timestamp' => 1764979200,
		),
	)));

	expect(process_telegraf($payload, '198.51.100.1', 2, 1))->toBe(3);

	$rows = stream_test_stored_metrics();

	expect(array_keys($rows))->toEqualCanonicalizing(array('net.bytes_recv', 'net.speed', 'system.load1'))
		->and($rows['net.bytes_recv']['host'])->toBe('192.0.2.10')
		->and($rows['net.bytes_recv']['class_index'])->toBe('eth0')
		->and($rows['net.bytes_recv']['tags'])->toBe('{"site":"nyc"}')
		->and($rows['net.bytes_recv']['last_observed'])->toBe(date('Y-m-d H:i:s', 1764979200))
		->and($rows['system.load1']['class_index'])->toBe('')
		->and($rows['system.load1']['value'])->toBe('0.25')
		->and($rows['system.load1']['interval_time'])->toBe(0);
});

it('uses the SNMP agent as the device and the sender when no tag names one', function () {
	$payload = json_encode(array(
		array('name' => 'interface', 'tags' => array('host' => '192.0.2.10', 'agent_host' => '192.0.2.20', 'ifDescr' => 'Gi0/1'), 'fields' => array('ifHCInOctets' => 5), 'timestamp' => 1764979200),
	));

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$single = json_encode(array('name' => 'mem', 'fields' => array('used' => 10), 'timestamp' => 1764979200));

	process_telegraf($single, '198.51.100.1', 2, 1);

	$rows = stream_test_stored_metrics();

	expect($rows['interface.ifHCInOctets']['host'])->toBe('192.0.2.20')
		->and($rows['interface.ifHCInOctets']['class_index'])->toBe('Gi0/1')
		->and($rows['mem.used']['host'])->toBe('198.51.100.1');
});

it('ignores payloads that are not Telegraf metrics', function () {
	$payload = 'not json';

	expect(process_telegraf($payload, '198.51.100.1', 2, 1))->toBe(0);

	$payload = json_encode(array('name' => 'cpu'));

	expect(process_telegraf($payload, '198.51.100.1', 2, 1))->toBe(0)
		->and(stream_test_stored_metrics())->toBe(array());
});

it('converts timestamps in any Telegraf precision to seconds', function () {
	expect(stream_normalize_timestamp(1764979200))->toBe(1764979200)
		->and(stream_normalize_timestamp(1764979200123))->toBe(1764979200)
		->and(stream_normalize_timestamp(1764979200123456))->toBe(1764979200)
		->and(stream_normalize_timestamp(1764979200123456789))->toBe(1764979200);
});

it('treats infinite, NaN and oversized timestamps as invalid instead of looping', function () {
	$now = time();

	foreach (array(INF, -INF, NAN, '1e400', '9e30', 1e300, PHP_INT_MAX * 1000.0, -5, 0, 'N', '') as $timestamp) {
		expect(stream_normalize_timestamp($timestamp))->toBeGreaterThanOrEqual($now)->toBeLessThanOrEqual(time());
	}
});

it('keeps numbers and booleans and drops values that cannot be graphed', function () {
	expect(stream_numeric_value(42))->toBe('42')
		->and(stream_numeric_value(1.5))->toBe('1.5')
		->and(stream_numeric_value('7'))->toBe('7')
		->and(stream_numeric_value(true))->toBe('1')
		->and(stream_numeric_value(false))->toBe('0')
		->and(stream_numeric_value('up'))->toBeNull()
		->and(stream_numeric_value(NAN))->toBeNull()
		->and(stream_numeric_value(null))->toBeNull();
});

it('scales decimal totals and rounds counters, which RRDtool only accepts as whole numbers', function () {
	expect(stream_rrd_value('12345.67', 'counter'))->toBe('12346')
		->and(stream_rrd_value('1.5e3', 'derive'))->toBe('1500')
		->and(stream_rrd_value('123.4567', 'derive', 1000))->toBe('123457')
		->and(stream_rrd_value('18446744073709551615', 'counter'))->toBe('18446744073709551615')
		->and(stream_rrd_value('0.002', 'absolute'))->toBe('0.002')
		->and(stream_rrd_value('0.25', 'gauge'))->toBe('0.25');
});

it('stores Telegraf data source types from the catalogue', function () {
	$payload = json_encode(array(
		array('name' => 'cpu', 'tags' => array('host' => '192.0.2.10', 'cpu' => 'cpu-total'), 'fields' => array('usage_idle' => 97.5, 'time_user' => 12345.67), 'timestamp' => 1764979200),
		array('name' => 'net', 'tags' => array('host' => '192.0.2.10', 'interface' => 'eth0'), 'fields' => array('bytes_recv' => 1234), 'timestamp' => 1764979200),
		array('name' => 'not_catalogued', 'tags' => array('host' => '192.0.2.10'), 'fields' => array('value' => 1), 'timestamp' => 1764979200),
	));

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$rows = stream_test_stored_metrics();

	expect($rows['cpu.usage_idle']['dstype'])->toBe('gauge')
		->and($rows['cpu.usage_idle']['class_index'])->toBe('cpu-total')
		->and($rows['cpu.time_user']['dstype'])->toBe('counter')
		->and($rows['cpu.time_user']['value'])->toBe('12345670')
		->and($rows['net.bytes_recv']['dstype'])->toBe('counter')
		->and($rows['not_catalogued.value']['dstype'])->toBe('gauge');
});

it('indexes mysql_perf_schema rows by every tag that tells them apart and names lock and file fields by their kind', function () {
	$metric = function (array $tags, array $fields) {
		return array('name' => 'mysql_perf_schema', 'tags' => array('host' => '192.0.2.10', 'server' => '127.0.0.1:3306') + $tags, 'fields' => $fields, 'timestamp' => 1764979200);
	};

	$payload = json_encode(array(
		$metric(array('schema' => 'cacti', 'name' => 'host'), array('table_io_waits_total_fetch' => 10.0)),
		$metric(array('schema' => 'cacti', 'name' => 'host', 'index' => 'PRIMARY'), array('index_io_waits_total_fetch' => 7.0)),
		$metric(array('schema' => 'cacti', 'table' => 'host', 'perf_query' => 'sql_lock_waits_seconds_total'), array('read_normal' => 1.5)),
		$metric(array('schema' => 'cacti', 'table' => 'host', 'perf_query' => 'external_lock_waits_total'), array('read' => 3.0)),
		$metric(array('event_name' => 'wait/io/file/sql/binlog', 'mode' => 'write'), array('file_events_bytes_totals' => 4096.0)),
	));

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$rows = stream_test_stored_metrics();

	expect($rows['mysql_perf_schema.table_io_waits_total_fetch']['class_index'])->toBe('127.0.0.1:3306.cacti.host')
		->and($rows['mysql_perf_schema.table_io_waits_total_fetch']['tags'])->toBe('[]')
		->and($rows['mysql_perf_schema.index_io_waits_total_fetch']['class_index'])->toBe('127.0.0.1:3306.cacti.host.PRIMARY')
		// A lock wait time is a field of its own, stored in milliseconds, of the table the I/O rows use
		->and($rows['mysql_perf_schema.sql_lock_waits_seconds_total_read_normal']['class_index'])->toBe('127.0.0.1:3306.cacti.host')
		->and($rows['mysql_perf_schema.sql_lock_waits_seconds_total_read_normal']['dstype'])->toBe('derive')
		->and($rows['mysql_perf_schema.sql_lock_waits_seconds_total_read_normal']['value'])->toBe('1500')
		->and($rows['mysql_perf_schema.external_lock_waits_total_read']['value'])->toBe('3')
		->and($rows['mysql_perf_schema.write_file_events_bytes_totals']['class_index'])->toBe('127.0.0.1:3306.wait/io/file/sql/binlog')
		->and($rows['mysql_perf_schema.write_file_events_bytes_totals']['tags'])->toBe('[]');
});

it('names the uptime of their server on the MariaDB and MySQL counters, not on gauges', function () {
	$looked  = array();
	$payload = json_encode(array(
		array('name' => 'mysql', 'tags' => array('host' => '192.0.2.10', 'server' => 'db1:3306'), 'fields' => array('queries' => 10, 'uptime' => 50), 'timestamp' => 1764979200),
		array('name' => 'mysql_perf_schema', 'tags' => array('host' => '192.0.2.10', 'server' => 'db1:3306', 'event_name' => 'idle'), 'fields' => array('events_waits_total' => 3.0), 'timestamp' => 1764979200),
	));

	// The batch's uptime says db1 started 50 seconds before it, so its counters are looked up; queries waits for FLUSH STATUS's uptime
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value, last_observed/', function ($sql, $params) use (&$looked) {
			$looked[] = $params[3];

			return array();
		}),
		array('/SELECT field, class_index\s+FROM stream_metrics_last/', function ($sql, $params) use (&$looked) {
			$looked[] = $params[3];

			return array();
		}),
	);

	process_telegraf($payload, '198.51.100.1', 2, 1);

	expect($looked)->toEqualCanonicalizing(array('uptime_since_flush_status', 'mysql_perf_schema'));

	$GLOBALS['__test_db_routes'] = array();
});

it('marks the counter samples that span a restart of their server, and only those', function () {
	$now  = time() - 60;
	$save = function (string $class, string $index, string $field, $value, int $time, bool $counter = true) {
		$save = array('provider_id' => 1, 'receiver_id' => 2, 'host' => '192.0.2.10', 'host_id' => 5, 'class' => $class, 'class_index' => $index,
			'field' => $field, 'value' => (string) $value, 'dstype' => $counter ? 'derive' : 'gauge', 'time' => $time, 'date_observed' => date('Y-m-d H:i:s', $time));

		return $counter ? $save + array('restart' => array('class' => 'mysql', 'field' => 'uptime', 'instance' => 'db1:3306')) : $save;
	};

	$stale = 0;

	// db1 started 30 seconds ago; idle was last sampled before that, binlog after it, and new_event never
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value, last_observed/', array('value' => '30', 'last_observed' => date('Y-m-d H:i:s', $now))),
		array('/SELECT field, class_index\s+FROM stream_metrics_last/', function ($sql, $params) use ($now, &$stale) {
			$stale++;

			expect($params[4])->toBe(date('Y-m-d H:i:s', $now - 32));

			return array(array('field' => 'events_waits_total', 'class_index' => 'db1:3306.idle'));
		}),
	);

	$saves = stream_counter_restarts(array(
		$save('mysql_perf_schema', 'db1:3306.idle', 'events_waits_total', 4, $now + 10),
		$save('mysql_perf_schema', 'db1:3306.wait/io/file/sql/binlog', 'events_waits_total', 9, $now + 10),
		$save('mysql_perf_schema', 'db1:3306.new_event', 'events_waits_total', 2, $now + 10),
	));

	expect(array_map(fn ($s) => !empty($s['restarted']), $saves))->toBe(array(true, false, false))
		->and($stale)->toBe(1);

	// The batch's own uptime is the newest; a start this long ago needs no look for counters not sampled since
	$saves = stream_counter_restarts(array(
		$save('mysql', 'db1:3306', 'uptime', 7200, $now, false),
		$save('mysql_perf_schema', 'db1:3306.idle', 'events_waits_total', 4, $now),
	));

	expect(!empty($saves[1]['restarted']))->toBeFalse()
		->and($stale)->toBe(1);

	$GLOBALS['__test_db_routes'] = array();
});

it('stores the MySQL variables the mysql class catalogues beside its status values, and the others as they arrive', function () {
	$payload = json_encode(array(
		array('name' => 'mysql_variables', 'tags' => array('host' => '192.0.2.10', 'server' => 'db1:3306'),
			'fields' => array('max_connections' => 151, 'max_allowed_packet' => 16777216, 'version_comment' => 'MariaDB Server'), 'timestamp' => 1764979200),
	));

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$rows = stream_test_stored_metrics();

	expect(array_keys($rows))->toEqualCanonicalizing(array('mysql.variable_max_connections', 'mysql_variables.max_allowed_packet'))
		->and($rows['mysql.variable_max_connections']['class_index'])->toBe('db1:3306')
		->and($rows['mysql.variable_max_connections']['value'])->toBe('151')
		->and($rows['mysql.variable_max_connections']['dstype'])->toBe('gauge')
		->and($rows['mysql_variables.max_allowed_packet']['class_index'])->toBe('db1:3306');
});

it('keeps the tables and events of each server one Telegraf reads apart', function () {
	$payload = json_encode(array(
		array('name' => 'mysql_perf_schema', 'tags' => array('host' => '192.0.2.10', 'server' => 'db1:3306', 'schema' => 'mysql', 'name' => 'user'), 'fields' => array('table_io_waits_total_fetch' => 900000.0), 'timestamp' => 1764979200),
		array('name' => 'mysql_perf_schema', 'tags' => array('host' => '192.0.2.10', 'server' => 'db2:3306', 'schema' => 'mysql', 'name' => 'user'), 'fields' => array('table_io_waits_total_fetch' => 12.0), 'timestamp' => 1764979200),
	));

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$stored = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0) {
			foreach (array_chunk($call['params'], 12) as $values) {
				$stored[$values[8]] = $values[9];
			}
		}
	}

	expect($stored)->toBe(array('db1:3306.mysql.user' => '900000', 'db2:3306.mysql.user' => '12'));
});

it('keeps tags past the stored length as valid JSON, leaving out the longest values', function () {
	$tags = array('container_image' => 'nginx', 'container_version' => '1.27');

	for ($i = 0; $i < 1200; $i++) {
		$tags['com.docker.compose.label' . $i] = str_repeat('x', 60);
	}

	$json    = json_encode($tags);
	$bounded = stream_bounded_tags($json);
	$decoded = json_decode($bounded, true);

	expect(strlen($json))->toBeGreaterThan(STREAM_TAGS_LENGTH)
		->and(strlen($bounded))->toBeLessThanOrEqual(STREAM_TAGS_LENGTH)
		->and($decoded['container_image'])->toBe('nginx')
		->and($decoded['container_version'])->toBe('1.27')
		->and(stream_bounded_tags('{"model":"CT1000P3PSSD8"}'))->toBe('{"model":"CT1000P3PSSD8"}')
		->and(stream_bounded_tags(str_repeat('x', STREAM_TAGS_LENGTH + 1)))->toBe('');

	// Very many short tags, and tags whose names are numbers
	$many = json_encode(array_fill_keys(range(1, 20000), 'a') + array('host' => ''));

	expect(json_decode(stream_bounded_tags($many, 100), true))->toBe(array(19994 => 'a', 19995 => 'a', 19996 => 'a', 19997 => 'a', 19998 => 'a', 19999 => 'a', 20000 => 'a', 'host' => ''))
		->and(stream_bounded_tags('{"a":"xx"}', 5))->toBe('[]')
		->and(stream_bounded_tags('{"a":"xx"}', 1))->toBe('');

	// An install whose column is still 255 or 2048 characters wide stores what fits, never more
	$narrow = stream_bounded_tags($json, 255);

	expect(strlen($narrow))->toBeLessThanOrEqual(255)
		->and(json_decode($narrow, true)['container_image'])->toBe('nginx');

	foreach (array('255' => 255, '2048' => 2048, '65535' => 8192, '4294967295' => 8192, '' => 255) as $column => $length) {
		stream_cache_reset();
		stream_test_set_db_fetch_cell_prepared_return((string) $column);

		expect(stream_tags_length())->toBe($length, "column $column");
	}

	stream_cache_reset();
	stream_test_set_db_fetch_cell_prepared_return('');
});

it('refuses a batch whose fields repeat too many tags, before anything is stored', function () {
	$metric = array('name' => 'm', 'tags' => array('host' => 'a', 'note' => str_repeat('x', 60000)), 'fields' => array_fill_keys(range(1, 8193), 1));
	$batch  = array('metrics' => array($metric));

	expect(function () use ($batch) {
		process_telegraf($batch, '198.51.100.1', 2, 1);
	})->toThrow(LengthException::class)
		->and(stream_test_stored_metrics())->toBe(array());

	unset($batch['metrics'][0]['fields'][8193]);

	expect(process_telegraf($batch, '198.51.100.1', 2, 1))->toBe(8192);
});

it('compares the counters of many servers with the uptime of their own', function () {
	$saves = array();
	$now   = time();

	for ($i = 0; $i < 10000; $i++) {
		foreach (array('uptime', 'questions') as $field) {
			$saves[] = array('provider_id' => 1, 'receiver_id' => 2, 'host' => 'a', 'class' => 'mysql', 'class_index' => 'db' . $i, 'field' => $field, 'time' => $now,
				'value' => $field == 'uptime' && $i == 7 ? '30' : '7200') + ($field == 'uptime' ? array() : array('restart' => array('class' => 'mysql', 'field' => 'uptime', 'instance' => 'db' . $i)));
		}
	}

	$asked = array();

	$GLOBALS['__test_db_routes'] = array(array('/FROM stream_metrics_last/', function ($sql, $params) use (&$asked) {
		$asked[] = $params;

		return array(array('field' => 'questions', 'class_index' => 'db7'));
	}));

	$start = hrtime(true);
	$saves = stream_counter_restarts($saves);

	// Comparing every server with every row takes several times as long
	expect((hrtime(true) - $start) / 1e9)->toBeLessThan(2)
		->and(array_keys(array_filter(array_column($saves, 'restarted', 'class_index'))))->toBe(array('db7'))
		->and($asked)->toHaveCount(1);

	$GLOBALS['__test_db_routes'] = array();
});

it('bounds a long index to the stored length, keeping long indexes that differ at the end apart', function () {
	$long = str_repeat('s', 64) . '.' . str_repeat('t', 64) . '.' . str_repeat('i', 63);

	expect(stream_bounded_index('127.0.0.1:3306.cacti.host'))->toBe('127.0.0.1:3306.cacti.host')
		->and(strlen(stream_bounded_index('db:3306.' . $long . 'a')))->toBe(191)
		->and(stream_bounded_index('db:3306.' . $long . 'a'))->not->toBe(stream_bounded_index('db:3306.' . $long . 'b'))
		->and(stream_bounded_index('db:3306.' . $long . 'a'))->toStartWith('db:3306.' . str_repeat('s', 64));

	// A cut never splits a multi-byte character
	expect(mb_check_encoding(stream_bounded_index(str_repeat('é', 120)), 'UTF-8'))->toBeTrue();
});
