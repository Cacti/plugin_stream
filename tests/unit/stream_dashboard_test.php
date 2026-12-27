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
 * Unit coverage for Data Streams > Dashboard: the trend windows and series,
 * the caching of its data sets and snapshot, what the Stream poller records,
 * and the saved layout.
 */

beforeAll(function () {
	if (!defined('HOST_RECOVERING')) {
		define('HOST_RECOVERING', 2);
	}

	if (!function_exists('number_format_i18n')) {
		function number_format_i18n($number, $decimals = 0) {
			return number_format((float) $number, (int) $decimals);
		}
	}

	if (!function_exists('read_user_setting')) {
		function read_user_setting($name, $default = false, $force = false, $user = 0) {
			return $GLOBALS['__test_user_settings'][$name] ?? $default;
		}
	}

	if (!function_exists('db_table_exists')) {
		function db_table_exists($table, $log = true, $db_conn = false) {
			return !empty($GLOBALS['__test_tables'][$table]);
		}
	}

	if (!function_exists('is_device_allowed')) {
		function is_device_allowed($host_id, $user = 0) {
			return !in_array((int) $host_id, $GLOBALS['__test_denied_devices'] ?? array(), true);
		}
	}

	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/dashboard.php';

	stream_test_load_card_api();
});

/**
 * Loads the Card API chart helpers of the Cacti the tests run against, the
 * card_*() functions and html_escape_attr() of its lib/html.php, without the
 * rest of that file, whose other functions the test bootstrap stubs.
 *
 * @return void
 */
function stream_test_load_card_api(): void {
	$tokens = token_get_all((string) file_get_contents($GLOBALS['config']['base_path'] . '/lib/html.php'));
	$count  = count($tokens);

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
			continue;
		}

		// a named function's name follows the keyword; a closure goes straight to its parameters
		$j = $i + 1;

		while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
			$j++;
		}

		if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
			continue;
		}

		$name = $tokens[$j][1];

		if ((strpos($name, 'card_') !== 0 && $name !== 'html_escape_attr') || function_exists($name)) {
			continue;
		}

		$code  = '';
		$depth = 0;

		for ($k = $i; $k < $count; $k++) {
			$text  = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
			$code .= $text;

			if ($text === '{' || (is_array($tokens[$k]) && in_array($tokens[$k][0], array(T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES), true))) {
				$depth++;
			} elseif ($text === '}' && --$depth === 0) {
				break;
			}
		}

		eval($code);
	}
}

/**
 * Answers the dashboard's queries with a small installation: two providers,
 * senders of every age, Stream Devices of every status, Receivers, trends,
 * collector events and a snapshot.
 *
 * @return void
 */
function stream_test_dashboard_data(): void {
	$GLOBALS['__test_columns'] = array(
		'host.stream_availability' => true,
		'host.stream_state'        => true,
		'host.stream_state_time'   => true,
	);

	$GLOBALS['__test_tables'] = array('processes' => true);

	$GLOBALS['__test_config']['stream_max_new_devices']  = '20';
	$GLOBALS['__test_config']['stream_host_automation']  = 'on';
	$GLOBALS['__test_config']['stream_device_creations'] = json_encode(array(intdiv(time(), 60) => 4));

	$snapshot = array(
		'time'         => time() - 60,
		'states'       => array(1 => array('associated' => 30, 'no_template' => 5, 'ignored' => 2), 2 => array('no_device' => 4)),
		'dstypes'      => array(1 => array('GAUGE' => 30, 'COUNTER' => 7), 2 => array('UNKNOWN' => 4)),
		'intervals'    => array(1 => array('10' => 30, '60' => 7), 2 => array('0' => 4)),
		'fresh'        => array(1 => array('m5' => 33, 'old' => 4), 2 => array('m5' => 4)),
		'classes'      => array(0 => array(array('cpu', 20, 3), array('', 4, 1)), 1 => array(array('cpu', 20, 3))),
		'data_sources' => array('receiving' => 40, 'orphaned' => 2, 'silent' => 3, 'never' => 1, 'device_disabled' => 2),
		'stale'        => array('buckets' => array('h1' => 2, 'd7' => 3), 'states' => array('orphaned' => 2, 'silent' => 3), 'purged' => 1, 'devices' => array(array(3, 'Web <1>', 2, 3, 90000))),
		'graphs'       => array('total' => 25, 'day' => 3, 'devices' => 4),
		'templates'    => array(array('Telegraf - CPU', 9)),
	);

	$history = array();

	foreach (array(0, 1, 5) as $b) {
		$history[] = array('b' => $b, 'provider_id' => 1, 'records' => 100 + $b, 'devices' => 4, 'devices_unmanaged' => 1, 'classes' => 3, 'metrics' => 20);
		$history[] = array('b' => $b, 'provider_id' => 2, 'records' => 10, 'devices' => 1, 'devices_unmanaged' => 0, 'classes' => 1, 'metrics' => 4);
	}

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value\s+FROM stream_dashboard_cache/', json_encode($snapshot)),
		array('/FROM stream_providers\s+ORDER BY name/', array(
			array('id' => '1', 'name' => 'Telegraf HTTP/HTTPS', 'provider' => 'telegraf', 'method' => 'http', 'enabled' => 'on'),
			array('id' => '2', 'name' => 'Tasmota MQTT', 'provider' => 'tasmota', 'method' => 'mqtt', 'enabled' => 'on'),
			array('id' => '3', 'name' => 'StatsD UDP', 'provider' => 'statsd', 'method' => 'udp', 'enabled' => ''),
		)),
		array('/FROM stream_hosts\s+GROUP BY provider_id/', array(
			array('provider_id' => '1', 'poller_id' => '1', 'receiver_id' => '1', 'managed' => '1', 'fresh' => 'm1', 'senders' => '5', 'metrics' => '200', 'records' => '200'),
			array('provider_id' => '1', 'poller_id' => '2', 'receiver_id' => '1', 'managed' => '0', 'fresh' => 'old', 'senders' => '1', 'metrics' => '9', 'records' => '9'),
			array('provider_id' => '2', 'poller_id' => '1', 'receiver_id' => '2', 'managed' => '1', 'fresh' => 'm15', 'senders' => '2', 'metrics' => '12', 'records' => '12'),
		)),
		array('/ORDER BY sh.metrics DESC/', array(
			array('host' => 'web1', 'host_id' => '3', 'provider_id' => '1', 'metrics' => '40', 'classes' => '3', 'age' => '30', 'description' => 'Web <1>'),
			array('host' => 'plug7', 'host_id' => '0', 'provider_id' => '2', 'metrics' => '6', 'classes' => '1', 'age' => '9000', 'description' => null),
		)),
		array('/WHERE h.availability_method = \?/', array(
			array('status' => HOST_UP, 'disabled' => '', 'total' => '5'),
			array('status' => HOST_DOWN, 'disabled' => '', 'total' => '1'),
			array('status' => HOST_UP, 'disabled' => 'on', 'total' => '1'),
		)),
		array('/WHERE h.availability_method != \?/', array(
			array('stream_state' => STREAM_STATE_RECEIVING, 'total' => '2'),
			array('stream_state' => STREAM_STATE_SILENT, 'total' => '1'),
		)),
		array('/WHERE sr.enabled = "on"\s+OR EXISTS/', array(
			array('id' => '1', 'name' => 'Telegraf <HTTPS>', 'provider_id' => '1', 'poller_id' => '1', 'method' => 'http', 'provider' => 'telegraf', 'provider_enabled' => 'on', 'enabled' => 'on', 'auth_method' => 'none', 'records' => '200', 'age' => '20'),
			array('id' => '2', 'name' => 'Tasmota', 'provider_id' => '2', 'poller_id' => '1', 'method' => 'mqtt', 'provider' => 'tasmota', 'provider_enabled' => 'on', 'enabled' => 'on', 'auth_method' => 'token', 'token' => '', 'records' => '0', 'age' => null),
		)),
		array('/SELECT MIN\(sr.id\) AS id/', array(array('id' => '1'))),
		array('/FROM processes/', array(array('taskname' => 'child:2', 'pid' => '123', 'started' => '2026-12-13 10:00:00', 'age' => '20'))),
		array('/FROM poller\s+ORDER BY id/', array(array('id' => '1', 'name' => 'Main Poller'), array('id' => '2', 'name' => 'Remote'))),
		array('/FROM stream_collector_state\s+GROUP BY state/', array(array('state' => 'ok', 'total' => '4'), array('state' => 'moving', 'total' => '1'), array('state' => 'dual', 'total' => '1'))),
		array('/FROM stream_host_collectors$/', array('batches' => '1000', 'stale_batches' => '60', 'discarded' => '12')),
		array('/FROM stream_host_collectors AS c/', array(array('host_id' => '3', 'description' => 'Web <1>', 'poller_id' => '2', 'batches' => '500', 'stale_batches' => '60', 'discarded' => '12'))),
		array('/FROM stream_device_rules/', '2'),
		array('/FROM stream_host_links\s+GROUP BY source/', array(array('source' => 'rule', 'total' => '3'), array('source' => 'ambiguous', 'total' => '1'))),
		array('/FROM stream_statistics_history/', $history),
		array('/FROM stream_poller_history\s+WHERE time >= \?/', array(
			array('b' => 0, 'runtime' => 1.5, 'runtime_max' => 2.0, 'graphs' => 2, 'up' => 5, 'down' => 1, 'silent' => 3, 'moved' => 0, 'escalated' => 0, 'purged' => 0, 'reindexed' => 0),
			array('b' => 3, 'runtime' => 2.5, 'runtime_max' => 200.0, 'graphs' => 0, 'up' => 6, 'down' => 0, 'silent' => 2, 'moved' => 1, 'escalated' => 1, 'purged' => 0, 'reindexed' => 0),
		)),
		array('/FROM stream_poller_history AS ph/', array(
			array('poller_id' => '1', 'time' => time() - 60, 'runtime' => '1.2'),
			array('poller_id' => '2', 'time' => time() - 3600, 'runtime' => '0.5'),
		)),
		array('/FROM stream_collector_events\s+WHERE time >= \?/', array(array('b' => 2, 'kind' => 'move', 'total' => 2), array('b' => 4, 'kind' => 'escalated', 'total' => 1))),
		array('/FROM stream_collector_events AS e/', array(
			array('time' => time() - 100, 'event' => 'move', 'host_id' => '3', 'description' => 'Web <1>', 'from_poller_id' => '1', 'to_poller_id' => '2', 'detail' => 'Moved "here"'),
			array('time' => time() - 200, 'event' => 'dual', 'host_id' => '9', 'description' => null, 'from_poller_id' => '1', 'to_poller_id' => '0', 'detail' => ''),
		)),
	);
}

beforeEach(function () {
	stream_test_reset_db();
});

afterEach(function () {
	unset($GLOBALS['__test_tables'], $GLOBALS['__test_user_settings'], $GLOBALS['__test_denied_devices']);

	stream_test_reset_db();
});

it('windows a timespan into buckets no shorter than a polling cycle, aligned so it holds still within a bucket', function () {
	$now = 1440 * 700000 + 100;
	$day = stream_dashboard_window(86400, 300, $now);

	expect($day['size'])->toBe(1440);
	expect($day['count'])->toBe(60);
	expect($day['end'] - $day['begin'])->toBe(86400);
	expect($day['begin'] <= $now && $now < $day['end'])->toBeTrue();
	expect(stream_dashboard_window(86400, 300, $now + 1000))->toBe($day);

	$hour = stream_dashboard_window(3600, 300, $now);

	expect($hour['size'])->toBe(300);
	expect($hour['count'])->toBe(12);

	expect(stream_dashboard_window(12345, 60, $now)['span'])->toBe(86400);
});

it('colours each legend chip like the line card_multiline() drew for it', function () {
	// More series than six palette slots, with one that cannot be drawn, so the
	// chips only match if they follow the lines rather than a fixed modulus.
	$series = array(
		array('label' => 'Total', 'values' => array(1, 2, 3)),
		array('label' => 'Idle', 'values' => array(null, 4, null)),
	);

	foreach (range(3, 8) as $n) {
		$series[] = array('label' => 'P' . $n, 'values' => array($n, 1, $n));
	}

	$html = stream_dashboard_lines($series, 'Trend', stream_dashboard_window(3600, 300, 1700000000));

	preg_match_all('/ccSparkLine--(s\d+)/', $html, $lines);
	preg_match_all('/ccStackChip--(s\d+)"><\/span>([^<]+)/', $html, $chips);

	expect($lines[1])->toHaveCount(7)
		->and($chips[1])->toBe($lines[1])
		->and($chips[2])->toBe(array('Total', 'P3', 'P4', 'P5', 'P6', 'P7', 'P8'));
});

it('lays bucketed rows out as a series that keeps a gap where nothing was recorded', function () {
	$rows = array(
		array('b' => '0', 'records' => '10'),
		array('b' => '2', 'records' => '12.5'),
		array('b' => '9', 'records' => '99'),
		array('b' => '3', 'records' => null),
	);

	expect(stream_dashboard_series($rows, 'records', 4))->toBe(array(10.0, null, 12.5, null));
	expect(stream_dashboard_series($rows, 'records', 4, 0))->toBe(array(10.0, 0, 12.5, 0));

	expect(stream_dashboard_last(array(null, 10.0, null, 15.0, null)))->toBe(15.0);
	expect(stream_dashboard_delta(array(null, 10.0, null, 15.0, null)))->toBe(50.0);
	expect(stream_dashboard_delta(array(0.0, 5.0)))->toBeNull();
	expect(stream_dashboard_delta(array(null, 5.0)))->toBeNull();
});

it('adds rows up by a column for all providers or one, and groups the smallest as Other', function () {
	$rows = array(
		array('provider_id' => '1', 'fresh' => 'm1', 'senders' => '3'),
		array('provider_id' => '2', 'fresh' => 'm1', 'senders' => '2'),
		array('provider_id' => '1', 'fresh' => 'old', 'senders' => '1'),
	);

	expect(stream_dashboard_fold($rows, 'fresh', 'senders'))->toBe(array('m1' => 5, 'old' => 1));
	expect(stream_dashboard_fold($rows, 'fresh', 'senders', 1))->toBe(array('m1' => 3, 'old' => 1));
	expect(stream_dashboard_top(array('a' => 5, 'b' => 4, 'c' => 2, 'd' => 1), 2, 'other'))->toBe(array('a' => 5, 'b' => 4, 'other' => 3));

	expect(stream_dashboard_history_totals(array(
		array('b' => '0', 'provider_id' => '1', 'records' => '10', 'devices' => '2'),
		array('b' => '0', 'provider_id' => '2', 'records' => '5', 'devices' => '1'),
		array('b' => '1', 'provider_id' => '1', 'records' => '7', 'devices' => '2'),
	)))->toBe(array(
		array('b' => 0, 'records' => 15.0, 'devices' => 3.0, 'devices_unmanaged' => 0.0, 'classes' => 0.0, 'metrics' => 0.0),
		array('b' => 1, 'records' => 7.0, 'devices' => 2.0, 'devices_unmanaged' => 0.0, 'classes' => 0.0, 'metrics' => 0.0),
	));
});

it('counts Stream Devices by status, disabled ones apart', function () {
	expect(stream_dashboard_device_counts(array(
		array('status' => HOST_UP, 'disabled' => '', 'total' => '5'),
		array('status' => HOST_DOWN, 'disabled' => '', 'total' => '2'),
		array('status' => HOST_RECOVERING, 'disabled' => '', 'total' => '1'),
		array('status' => '0', 'disabled' => '', 'total' => '1'),
		array('status' => HOST_UP, 'disabled' => 'on', 'total' => '3'),
	)))->toBe(array('up' => 5, 'recovering' => 1, 'down' => 2, 'unknown' => 1, 'disabled' => 3));
});

it('reads a data set once while it is cached, however many cards use it', function () {
	$queries = 0;

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_hosts\s+GROUP BY provider_id/', function () use (&$queries) {
			$queries++;

			return array(array('provider_id' => '1', 'senders' => '4'));
		}),
	);

	expect(stream_dashboard_senders())->toBe(array(array('provider_id' => '1', 'senders' => '4')));

	stream_dashboard_senders();

	expect($queries)->toBe(1);

	stream_cache_reset();
	stream_dashboard_senders();

	expect($queries)->toBe(2);
});

it('reads the snapshot the Stream poller stored instead of scanning the tables', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value\s+FROM stream_dashboard_cache/', json_encode(array('time' => 5, 'graphs' => array('total' => 7, 'day' => 0, 'devices' => 1)))),
	);

	$snapshot = stream_dashboard_snapshot();

	expect($snapshot['time'])->toBe(5);
	expect($snapshot['graphs']['total'])->toBe(7);
	expect($snapshot['states'])->toBe(array());

	$scans = array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'stream_metrics_last') || str_contains($call['sql'] ?? '', 'REPLACE INTO stream_dashboard_cache'));

	expect($scans)->toBe(array());
});

it('builds and stores the first snapshot under a lock, adding up series per provider and the largest classes', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value\s+FROM stream_dashboard_cache/', ''),
		array('/GET_LOCK/', 1),
		array('/AS fresh,\s+COUNT\(\*\) AS total/', array(
			array('provider_id' => '1', 'state' => 'associated', 'dstype' => 'GAUGE', 'interval_time' => '10', 'fresh' => 'm5', 'total' => '3'),
			array('provider_id' => '1', 'state' => 'no_template', 'dstype' => 'COUNTER', 'interval_time' => '10', 'fresh' => 'old', 'total' => '2'),
			array('provider_id' => '2', 'state' => 'associated', 'dstype' => 'GAUGE', 'interval_time' => '60', 'fresh' => 'm5', 'total' => '4'),
		)),
		array('/COUNT\(DISTINCT host\) AS senders/', array(
			array('provider_id' => '1', 'class' => 'cpu', 'series' => '5', 'senders' => '2'),
			array('provider_id' => '2', 'class' => 'cpu', 'series' => '3', 'senders' => '1'),
			array('provider_id' => '1', 'class' => 'mem', 'series' => '9', 'senders' => '2'),
		)),
	);

	$snapshot = stream_dashboard_snapshot();

	expect($snapshot['states'][1])->toBe(array('associated' => 3, 'no_template' => 2));
	expect(stream_dashboard_snapshot_part($snapshot['states'], 0))->toBe(array('associated' => 7, 'no_template' => 2));
	expect(stream_dashboard_snapshot_part($snapshot['intervals'], 2))->toBe(array('60' => 4));
	expect($snapshot['classes'][0])->toBe(array(array('mem', 9, 2), array('cpu', 8, 3)));
	expect($snapshot['classes'][2])->toBe(array(array('cpu', 3, 1)));

	$stored = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'REPLACE INTO stream_dashboard_cache')));

	expect($stored)->toHaveCount(1);
	expect($stored[0]['params'][0])->toBe('snapshot');
	expect(json_decode($stored[0]['params'][1], true)['states'][2])->toBe(array('associated' => 4));

	$released = array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'RELEASE_LOCK'));

	expect($released)->toHaveCount(1);
});

it('rebuilds the snapshot only once it is older than its interval', function () {
	$now = 2000000000;

	$GLOBALS['__test_db_routes'] = array(array('/SELECT updated\s+FROM stream_dashboard_cache/', $now - 100));

	expect(stream_dashboard_snapshot_refresh($now))->toBeFalse();

	$GLOBALS['__test_db_routes'] = array(array('/SELECT updated\s+FROM stream_dashboard_cache/', $now - STREAM_DASHBOARD_SNAPSHOT_INTERVAL));

	expect(stream_dashboard_snapshot_refresh($now))->toBeTrue();

	$stored = array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'REPLACE INTO stream_dashboard_cache'));

	expect($stored)->toHaveCount(1);
});

it('records a cycle for every enabled provider, zero for those without data', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id FROM stream_providers WHERE enabled/', array(array('id' => '1'), array('id' => '2'))),
	);

	stream_dashboard_record_statistics(600, array(
		array('provider_id' => '2', 'feeds' => '1', 'records' => '50', 'devices' => '4', 'devices_unmanaged' => '1', 'classes' => '3', 'metrics' => '20'),
	));

	$writes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'INTO stream_statistics_history')));

	expect($writes)->toHaveCount(1);
	expect($writes[0]['sql'])->toContain('ON DUPLICATE KEY UPDATE');
	expect($writes[0]['params'])->toBe(array(600, 1, 0, 0, 0, 0, 0, 0, 600, 2, 1, 50, 4, 1, 3, 20));

	stream_dashboard_record_cycle(600, 2, array('runtime' => 1.23456, 'graphs' => 3, 'devices_up' => 9, 'silent' => -1));

	$cycle = end($GLOBALS['__test_db_calls']);

	expect($cycle['sql'])->toContain('REPLACE INTO stream_poller_history');
	expect($cycle['params'])->toBe(array(600, 2, 1.235, 0, 0, 0, 3, 0, 9, 0, 0, 0, 0));
});

it('purges trend history beyond its retention a chunk at a time', function () {
	$GLOBALS['__test_db_affected_rows'] = array(5000, 12, 0);

	expect(stream_dashboard_purge(3000000, 5000))->toBe(5012);

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'] ?? '', 'DELETE FROM')));

	expect($deletes)->toHaveCount(3);
	expect($deletes[0]['sql'])->toContain('stream_statistics_history');
	expect($deletes[2]['sql'])->toContain('stream_poller_history');
	expect($deletes[0]['params'])->toBe(array(3000000 - STREAM_DASHBOARD_RETENTION));
});

it('keeps a saved layout to known cards, appends new ones, and remembers the ones removed', function () {
	$available = array('a', 'b', 'c', 'd');

	expect(stream_dashboard_layout_normalize(null, $available))->toBe(array('order' => $available, 'expanded' => array()));

	expect(stream_dashboard_layout_normalize(array(
		'order'    => array('c', 'x', 'a', 'c'),
		'removed'  => array('b'),
		'expanded' => array('c' => true, 'b' => true),
	), $available))->toBe(array('order' => array('c', 'a', 'd'), 'expanded' => array('c' => true)));

	expect(stream_dashboard_layout_posted(array('order' => array('b', 'zz', 'a'), 'expanded' => array('a' => 1)), $available))->toBe(array(
		'order'    => array('b', 'a'),
		'expanded' => array('a' => true),
		'removed'  => array('c', 'd'),
	));

	expect(stream_dashboard_layout_posted('garbage', $available)['removed'])->toBe($available);
});

it('renders every card with Cacti\'s Card API before any data has arrived', function () {
	foreach (array_keys(stream_dashboard_cards()) as $key) {
		$html = stream_dashboard_render_card($key, stream_dashboard_context(0, 86400));

		expect($html)->toContain('<section class="ccCard ccW');
		expect($html)->toContain('data-card="' . $key . '"');
		expect($html)->toContain('class="ccCardBody"');
	}

	expect(stream_dashboard_render_card('nope', stream_dashboard_context(0, 86400)))->toBe('');
	expect(stream_dashboard_render_card('series_trend', stream_dashboard_context(0, 86400)))->toContain('No history yet');
});

it('renders every card for all providers and for one, escaping what senders and administrators named', function () {
	stream_test_dashboard_data();

	foreach (array(0, 1) as $provider) {
		stream_cache_reset();

		$ctx = stream_dashboard_context($provider, 3600);

		foreach (array_keys(stream_dashboard_cards()) as $key) {
			$html = stream_dashboard_render_card($key, $ctx, true);

			expect($html)->toContain('data-card="' . $key . '"');
			expect($html)->not->toContain('Web <1>');
			expect($html)->not->toContain('Telegraf <HTTPS>');
		}
	}

	stream_cache_reset();

	$ctx = stream_dashboard_context(0, 86400);

	expect(stream_dashboard_render_card('overview', $ctx))->toContain('data-severity="down"')->toContain('Devices Down');
	expect(stream_dashboard_render_card('devices', $ctx))->toContain('class="ccDonut"')->toContain('Attached Polled Devices');
	expect(stream_dashboard_render_card('series_trend', $ctx))->toContain('ccSparkLine')->toContain('Tasmota MQTT');
	expect(stream_dashboard_render_card('receivers', $ctx))->toContain('Telegraf &lt;HTTPS&gt;')->toContain('data-severity="down"');
	expect(stream_dashboard_render_card('classes', $ctx))->toContain('(none)');
	expect(stream_dashboard_render_card('senders', $ctx))->toContain('Web &lt;1&gt;')->toContain('plug7');
	expect(stream_dashboard_render_card('events', $ctx))->toContain('Moved &quot;here&quot;')->toContain('Reporting to Two Collectors');
	expect(stream_dashboard_render_card('automation', $ctx))->toContain('ccGauge');
	expect(stream_dashboard_render_card('ingest', $ctx))->toContain('ccBarFill--down" style="width:6.00%"');
	expect(stream_dashboard_render_card('poller', $ctx))->toContain('Late');
	expect(stream_dashboard_render_card('graphs', $ctx, true))->toContain('ccCardExpanded')->toContain('Telegraf - CPU');
	expect(stream_dashboard_hint('coverage', $ctx))->toContain('as of');

	// Stale data sources by age and Device, each linked to the Data Sources showing them
	expect(stream_dashboard_render_card('staleness', $ctx, true))
		->toContain('data-severity="warn"')
		->toContain('1 to 7 Days (3)')
		->toContain('Web &lt;1&gt;')
		->toContain('stream_data_sources.php?reset=true&amp;filter=&amp;host_id=3&amp;state=orphaned&amp;age=any')
		->toContain('age=purged')
		// Details drops the page's remembered filters, keeping those the link sets
		->toContain('stream_data_sources.php?state=orphaned&amp;age=any&amp;host_id=-1&amp;filter=&amp;reset=true');
	expect(stream_dashboard_render_card('data_sources', $ctx))->toContain('Orphaned')->toContain('stream_data_sources.php?reset=true');
	expect(stream_dashboard_render_card('overview', $ctx))->toContain('Silent / Orphaned Data Sources')
		// Each count opens the page listing it, Silent and Orphaned ready to remove
		->toContain('plugins/stream/stream_data_sources.php?reset=true&amp;host_id=-1&amp;state=stale" title="Show them" class="streamTileLink ccTile ccTile--warn">')
		->toContain('stream_devices.php?reset=true&amp;collector=down')
		->not->toContain('<div class="ccTile ccTile--warn">');
});

it('prints the toolbar, the user\'s cards and the controller start-up', function () {
	stream_test_dashboard_data();

	$GLOBALS['__test_user_settings'] = array('stream_dashboard_layout' => json_encode(array('order' => array('receivers', 'overview'), 'removed' => array_values(array_diff(array_keys(stream_dashboard_cards()), array('receivers', 'overview'))))));

	ob_start();
	stream_dashboard_page(1, 3600, 60);
	$html = (string) ob_get_clean();

	unset($GLOBALS['__test_user_settings']);

	expect(substr_count($html, '<section class="ccCard'))->toBe(2);
	expect(strpos($html, 'data-card="receivers"'))->toBeLessThan(strpos($html, 'data-card="overview"'));
	expect($html)->toContain('data-url="/cacti/plugins/stream/stream_dashboard.php"');
	expect($html)->toContain('data-provider="1"')->toContain('data-span="3600"')->toContain('data-refresh="60"');
	expect($html)->toContain('<option value="devices">Stream Devices</option>');
	expect($html)->toContain('<option value="1" selected>Telegraf HTTP/HTTPS</option>');
	expect($html)->toContain('<option value="2">Tasmota MQTT</option>');
	expect($html)->not->toContain('StatsD UDP');
	expect($html)->toMatch('/<div class="ccRefresh"><label[^>]*for="stream_dashboard_refresh"[^>]*>Refresh<\/label><select id="stream_dashboard_refresh"[^>]*>.*<\/select><button type="button" id="stream_dashboard_refresh_now"/s');
	expect($html)->toContain('streamDashboardInit({');
	expect($html)->toContain('stream_dashboard.js?v=');
});

it('classifies series with the template state All Metrics and Device Metrics use, ignored before No Device', function () {
	$seen = '';

	$GLOBALS['__test_db_routes'] = array(
		array('/AS fresh,\s+COUNT\(\*\) AS total/', function ($sql) use (&$seen) {
			$seen = $sql;

			return array();
		}),
	);

	stream_dashboard_snapshot_build();

	expect($seen)->toContain(stream_metrics_template_sql() . ' AS state');
	expect(strpos($seen, '"ignored"'))->toBeLessThan(strpos($seen, '"no_device"'));
});

it('leaves Devices marked for deletion out of the status counts and the data source health', function () {
	$queries = array();

	$GLOBALS['__test_columns'] = array('host.stream_availability' => true, 'host.stream_state' => true, 'host.stream_state_time' => true);
	$GLOBALS['__test_db_routes'] = array(
		array('/AS bucket,/', function ($sql) use (&$queries) {
			$queries[] = $sql;

			return array(array('state' => 'orphaned', 'bucket' => 'd7', 'purged' => 2, 'total' => 3), array('state' => 'silent', 'bucket' => 'h1', 'purged' => 0, 'total' => 1));
		}),
		array('/AS oldest/', function ($sql) use (&$queries) {
			$queries[] = $sql;

			return array(array('host_id' => 3, 'description' => 'db1', 'orphaned' => 3, 'silent' => 1, 'oldest' => 700000));
		}),
		array('/FROM host AS h|FROM data_local AS dl/', function ($sql) use (&$queries) {
			$queries[] = $sql;

			return array();
		}),
	);

	stream_dashboard_devices(0);
	$snapshot = stream_dashboard_snapshot_build();

	expect($snapshot['stale'])->toBe(array(
		'buckets' => array('d7' => 3, 'h1' => 1),
		'states'  => array('orphaned' => 3, 'silent' => 1),
		'purged'  => 2,
		'devices' => array(array(3, 'db1', 3, 1, 700000)),
	));

	// The Device status, the data source health and the stale data sources by age and by Device
	expect($queries)->toHaveCount(5);

	foreach ($queries as $sql) {
		expect($sql)->toMatch('/h\.deleted = ["\']{2}/');
	}
});

it('records the stored status of a Data Collector\'s Stream Devices, not the raw receive checks', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/AS up,\s+COALESCE\(SUM\(status = \?\), 0\) AS down\s+FROM host/', function ($sql, $params) {
			expect($params)->toBe(array(HOST_UP, HOST_DOWN, 2, AVAIL_STREAM));
			expect($sql)->toContain('deleted = ""');

			return array('up' => '7', 'down' => '1');
		}),
	);

	expect(stream_dashboard_collector_status(2))->toBe(array('up' => 7, 'down' => 1));

	$GLOBALS['__test_db_routes'] = array();

	expect(stream_dashboard_collector_status(2))->toBe(array('up' => 0, 'down' => 0));
});

it('keeps the translated Receiver statuses apart per language', function () {
	stream_test_dashboard_data();

	stream_dashboard_receivers();

	$locale = defined('CACTI_LOCALE') ? (string) CACTI_LOCALE : '';

	stream_cache_fetch('dashboard', 'receivers:' . $locale, $found);

	expect($found)->toBeTrue();

	stream_cache_fetch('dashboard', 'receivers', $unkeyed);

	expect($unkeyed)->toBeFalse();
});

it('leaves out the Devices the viewer may not see from the lists that name them', function () {
	stream_test_dashboard_data();

	$GLOBALS['__test_denied_devices'] = array(3);

	$ctx = stream_dashboard_context(0, 86400);

	foreach (array('senders', 'events', 'ingest') as $key) {
		expect(stream_dashboard_render_card($key, $ctx))->not->toContain('Web &lt;1&gt;');
	}

	expect(stream_dashboard_render_card('senders', $ctx))->toContain('plug7');
	expect(stream_dashboard_render_card('ingest', $ctx))->not->toContain('streamDashTable');
	expect(stream_dashboard_render_card('events', $ctx))->toContain('#9');
});

it('is ready only once the upgrade has created every Dashboard table', function () {
	$GLOBALS['__test_tables'] = array('stream_statistics_history' => true, 'stream_poller_history' => true);

	expect(stream_dashboard_ready())->toBeFalse();

	$GLOBALS['__test_tables']['stream_dashboard_cache'] = true;

	expect(stream_dashboard_ready())->toBeTrue();
});

it('checks the Dashboard tables when a collector writes its cycle, on the database it writes to', function () {
	$GLOBALS['__test_cacti_log'] = array();

	// a remote collector's local database has none of the plugin's tables
	$GLOBALS['__test_tables'] = array();

	expect(stream_dashboard_record_poller(600, 2, array('runtime' => 1.5)))->toBeFalse();
	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'stream_poller_history')))->toBeEmpty();
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Data Collector 2 records no Dashboard trends');

	// the main database, which stream_use_main_database() switched to, has them
	$GLOBALS['__test_tables']    = array('stream_statistics_history' => true, 'stream_poller_history' => true, 'stream_dashboard_cache' => true);
	$GLOBALS['__test_db_routes'] = array(array('/AS up,/', array('up' => '4', 'down' => '2')));

	expect(stream_dashboard_record_poller(600, 2, array('runtime' => 1.5, 'graphs' => 1)))->toBeTrue();

	$cycle = end($GLOBALS['__test_db_calls']);

	expect($cycle['sql'])->toContain('REPLACE INTO stream_poller_history');
	expect($cycle['params'])->toBe(array(600, 2, 1.5, 0, 0, 0, 1, 0, 4, 2, 0, 0, 0));
});
