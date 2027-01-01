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
 * The code that reads and writes Cacti's database: Data Collector decisions,
 * statsd over HTTPS, finding, attaching and creating Devices, Boost writes,
 * silent data sources, Stream data queries and Device Rules.  Queries are
 * answered by SQL pattern through the routes of tests/bootstrap-unit.php,
 * and the Cacti functions the plugin calls are recorded.  Ids are unique to
 * this file, as several functions cache per process.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/data_query.php';
	require_once __DIR__ . '/../../includes/status.php';

	foreach (array('DATA_INPUT_TYPE_STREAM' => 7, 'DATA_INPUT_TYPE_STREAM_QUERY' => 8, 'DATA_QUERY_AUTOINDEX_NONE' => 0) as $name => $value) {
		if (!defined($name)) {
			define($name, $value);
		}
	}

	// stream_require_device_libraries() and include_once() of Cacti libraries load these empty files
	$libraries = sys_get_temp_dir() . '/stream-test-lib-' . getmypid();

	@mkdir($libraries);

	foreach (array('api_device', 'api_automation', 'api_data_source', 'api_graph', 'api_tree', 'data_query',
		'html_tree', 'ping', 'poller', 'reports', 'snmp', 'template', 'utility') as $library) {
		file_put_contents("$libraries/$library.php", '<?php');
	}

	$GLOBALS['config']['library_path'] = $libraries;
});

/**
 * Records a call to a Cacti function the plugin uses.
 */
function stream_flow_called(string $function, array $args) {
	$GLOBALS['__flow_calls'][$function][] = $args;

	return $GLOBALS['__flow_returns'][$function] ?? null;
}

foreach (array(
	'api_plugin_hook_function', 'send_mail', 'api_device_save', 'api_device_purge_from_remote', 'api_device_cache_crc_update',
	'api_device_replicate_out', 'api_device_update_host_template', 'remote_poller_up', 'run_data_query', 'get_data_query_array',
	'automation_execute_graph_template', 'automation_execute_data_query', 'update_host_status',
	'create_complete_graph_from_template', 'get_best_data_query_index_type',
) as $function) {
	if (!function_exists($function)) {
		eval("function $function(...\$args) { return stream_flow_called('$function', \$args); }");
	}
}

if (!class_exists('Net_Ping')) {
	class Net_Ping {
		public $ping_status, $ping_response, $snmp_status, $snmp_response;
	}
}

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['__flow_calls']   = array();
	$GLOBALS['__flow_returns'] = array();
	$GLOBALS['__test_cacti_log'] = array();
});

afterAll(function () {
	stream_test_reset_db();
});

/**
 * The SQL of the recorded db_execute_prepared() calls that match a pattern.
 */
function stream_flow_writes(string $pattern): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) use ($pattern) {
		return in_array($call['fn'], array('db_execute', 'db_execute_prepared'), true) && preg_match($pattern, $call['sql']);
	}));
}

function stream_flow_logged(string $pattern): int {
	return count(preg_grep($pattern, $GLOBALS['__test_cacti_log'] ?? array()));
}

function stream_flow_collector(int $host_id, int $poller_id, int $run_start, int $last_received, int $batches = 10, string $address = ''): array {
	return array('host_id' => $host_id, 'poller_id' => $poller_id, 'receiver_id' => $poller_id, 'address' => $address,
		'run_start' => $run_start, 'last_received' => $last_received, 'batches' => $batches);
}

it('moves, escalates, resolves and retries the Data Collectors of Stream Devices once per cycle', function () {
	$GLOBALS['__test_config'] = array('stream_auto_move' => 'on', 'stream_move_limit' => '3', 'stream_escalation_email' => 'noc@example.com');

	// The copy to Edge, which is not up, fails
	$GLOBALS['__flow_returns']['api_device_replicate_out'] = false;

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM host\s+WHERE availability_method/', array(
			array('id' => 801, 'description' => 'mover', 'poller_id' => 2, 'disabled' => '', 'stream_timeout' => 0),
			array('id' => 802, 'description' => 'twice', 'poller_id' => 1, 'disabled' => '', 'stream_timeout' => 0),
			array('id' => 803, 'description' => 'settled', 'poller_id' => 1, 'disabled' => '', 'stream_timeout' => 0),
			array('id' => 804, 'description' => 'waiting', 'poller_id' => 3, 'disabled' => '', 'stream_timeout' => 0),
		)),
		array('/FROM stream_host_collectors/', array(
			stream_flow_collector(801, 2, 50000, 99400),
			stream_flow_collector(801, 1, 99700, 99990, 6),
			stream_flow_collector(802, 1, 50000, 99990, 100, '10.0.0.5'),
			stream_flow_collector(802, 2, 99000, 99995, 30, '10.0.0.5'),
			stream_flow_collector(803, 1, 90000, 99990),
			stream_flow_collector(804, 3, 90000, 99990),
		)),
		array('/FROM poller$/', array(
			array('id' => 1, 'name' => 'Main', 'disabled' => ''),
			array('id' => 2, 'name' => 'Remote', 'disabled' => ''),
			array('id' => 3, 'name' => 'Edge', 'disabled' => ''),
		)),
		array('/FROM stream_receivers$/', array()),
		array('/FROM stream_collector_state$/', array(
			array('host_id' => 802, 'state' => 'overlap', 'since' => 99000, 'sync_poller_id' => 0, 'sync_since' => 0),
			array('host_id' => 803, 'state' => 'dual', 'since' => 90000, 'sync_poller_id' => 0, 'sync_since' => 0),
			array('host_id' => 804, 'state' => 'sync_pending', 'since' => 99000, 'sync_poller_id' => 3, 'sync_since' => 99000),
		)),
		array('/FROM stream_collector_events/', array()),
		array('/SELECT UNIX_TIMESTAMP\(\)/', 100000),
	);

	$stats = stream_collector_evaluate();

	expect($stats)->toBe(array('moved' => 1, 'escalated' => 1));

	// 801 moved to Main, purged from Remote
	expect(stream_flow_writes('/UPDATE host\s+SET poller_id/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['api_device_purge_from_remote'])->toBe(array(array(801, 2)));

	$events = array_map(function ($call) {
		return $call['params'][0] . ':' . $call['params'][1];
	}, stream_flow_writes('/INTO stream_collector_events/'));

	expect($events)->toBe(array('801:move', '802:dual', '803:resolved'));

	// 802 reports to two collectors and is emailed; 803 resolved; 804 still waits for Edge
	expect($GLOBALS['__flow_calls']['send_mail'][0][0])->toBe('noc@example.com');
	expect(stream_flow_writes('/DELETE FROM stream_collector_state/')[0]['params'])->toBe(array(803));

	$states = array_column(array_map(function ($call) {
		return array('host' => $call['params'][0], 'state' => $call['params'][1]);
	}, stream_flow_writes('/INSERT INTO stream_collector_state/')), 'state', 'host');

	expect($states)->toBe(array(802 => 'dual', 804 => 'sync_pending'));
	expect(stream_flow_logged('/needs attention: /'))->toBe(1);
});

it('does nothing for a main server without Stream Devices', function () {
	expect(stream_collector_evaluate())->toBe(array('moved' => 0, 'escalated' => 0));
});

it('admits, discards and drops the values a Data Collector receives', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT h\.poller_id, h\.disabled/', function ($sql, $params) {
			return array(
				810 => array('poller_id' => 1, 'disabled' => 'on', 'availability_method' => 7, 'state' => 'ok'),
				811 => array('poller_id' => 2, 'disabled' => '', 'availability_method' => 7, 'state' => 'dual'),
				812 => array('poller_id' => 1, 'disabled' => '', 'availability_method' => 7, 'state' => 'ok'),
				813 => array('poller_id' => 2, 'disabled' => '', 'availability_method' => 2, 'state' => 'dual'),
			)[$params[0]];
		}),
		array('/SELECT stream_timeout FROM host/', 0),
	);

	$now   = date('Y-m-d H:i:s');
	$saves = array();

	foreach (array(810, 811, 812, 813) as $host_id) {
		$saves[] = array('host_id' => $host_id, 'receiver_id' => 1, 'date_observed' => $now);
	}

	$saves[] = array('host_id' => 0, 'receiver_id' => 1, 'date_observed' => $now);

	// A drained backlog is recorded as stale
	$saves[] = array('host_id' => 812, 'receiver_id' => 1, 'date_observed' => date('Y-m-d H:i:s', time() - 3600));

	$kept = stream_collector_admit($saves);

	// A polled Device keeps the collector its administrator chose, so any collector stores its senders
	expect(array_column($kept, 'host_id'))->toBe(array(812, 813, 0, 812));
	expect(stream_flow_writes('/SET discarded = discarded/')[0]['params'])->toBe(array(1, 810, 1));
	expect(stream_flow_logged('/dropped 1 Stream values/'))->toBe(1);
	expect(stream_flow_logged('/is disabled, but its sender/'))->toBe(1);

	stream_collector_record(814, 1, 1, time() - 3600, 300);

	expect(stream_flow_writes('/stale_batches = stale_batches \+ 1/'))->not->toBeEmpty();
});

it('describes how long ago something happened', function () {
	expect(stream_collector_duration(30))->toContain('30');
	expect(stream_collector_duration(300))->toContain('5');
	expect(stream_collector_duration(7200))->toContain('2');
	expect(stream_collector_duration(200000))->toContain('2');
});

it('aggregates statsd lines posted over HTTPS and stores them with the Stream poller', function () {
	$state = null;

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT state\s+FROM stream_statsd_state/', function () use (&$state) {
			return $state;
		}),
		array('/FROM stream_statsd_state AS ss/', array(array('receiver_id' => 901, 'host' => 'statsd-app', 'provider_id' => 902))),
		array('/SELECT provider\s+FROM stream_providers/', 'statsd'),
		array('/FROM stream_host_links AS l/', array('source' => 'match', 'host_id' => 820)),
		array('/SELECT availability_method FROM host/', 7),
		array('/SELECT h\.poller_id, h\.disabled/', array('poller_id' => 1, 'disabled' => '', 'availability_method' => 7, 'state' => 'ok')),
		array('/FROM stream_metrics_last\s+WHERE host = \?/', array('provider_id' => 902, 'host' => 'statsd-app', 'receiver_id' => 901, 'host_id' => 820,
			'records' => 4, 'classes' => 2, 'metrics' => 4, 'class_names' => 'counter,timer', 'tags' => '{"host":"statsd-app"}', 'last_observed' => date('Y-m-d H:i:s'))),
	);

	expect(stream_statsd_http("api.requests:1|c|#host:statsd-app\napi.requests:2|c|#host:statsd-app\napi.latency:20|ms|#host:statsd-app", '192.0.2.50', array('id' => 901)))->toBe(3);

	$insert = stream_flow_writes('/INSERT INTO stream_statsd_state/');

	expect($insert)->toHaveCount(1);

	$state = $insert[0]['params'][2];

	expect(stream_statsd_flush_http(1))->toBeGreaterThan(0);

	// The values reached the sender's Device, and the sender's summary row
	$stored = stream_flow_writes('/INSERT INTO stream_metrics_last/');

	expect($stored)->not->toBeEmpty();
	expect($stored[0]['params'][3])->toBe(820);
	expect(stream_flow_writes('/INSERT INTO stream_hosts/'))->not->toBeEmpty();
	expect(stream_flow_writes('/(UPDATE|DELETE FROM) stream_statsd_state/'))->toHaveCount(1);

	// A sender whose stored state cannot be read is skipped
	$state = 'not json';

	expect(stream_statsd_flush_http(1))->toBe(0);
});

it('leaves a statsd sender as it is when its values need more memory than is left', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT LENGTH\(state\)\s+FROM stream_statsd_state/', PHP_INT_MAX >> 8),
	);

	$limit = ini_set('memory_limit', '2G');

	try {
		expect(function () {
			stream_statsd_http('api.requests:1|c', '192.0.2.50', array('id' => 901));
		})->toThrow(LengthException::class);
	} finally {
		ini_set('memory_limit', $limit);
	}

	expect(stream_flow_writes('/INSERT INTO stream_statsd_state/'))->toBe(array())
		->and(stream_flow_writes('/^ROLLBACK/'))->toHaveCount(1);
});

it('checks the memory each step of a stored batch needs', function (int $free, string $step) {
	require_once __DIR__ . '/../../includes/gnmi.php';

	$braces = str_repeat('{', 20000);

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT LENGTH\(state\)\s+FROM stream_statsd_state/', strlen($braces)),
		array('/SELECT state\s+FROM stream_statsd_state/', $step == 'statsd state' ? $braces : json_encode(array('counters' => array_fill_keys(range(1, 20000), 1)) + stream_statsd_state(time()))),
		array('/FROM stream_gnmi_targets AS t/', array(array('name' => 'r1', 'tags' => json_encode(array_fill_keys(range(1, 50), 'a')), 'gateway_tags' => ''))),
	);

	$steps = array(
		'statsd state'          => fn () => stream_statsd_http('a:1|c', '192.0.2.50', array('id' => 901)),
		'statsd state to store' => fn () => stream_statsd_http('a:1|c', '192.0.2.50', array('id' => 901)),
		'gNMI device tags'      => fn () => stream_gnmi_metrics(array('id' => 7, 'enabled' => 'on', 'name' => 'edge'), '{"metrics":[' . implode(',', array_fill(0, 1000, '{"name":"m","tags":{"source":"r1","path":"/"},"fields":{}}')) . ']}', '192.0.2.1', array('id' => 5, 'provider_id' => 1)),
		'Telegraf tags'         => fn () => process_telegraf($GLOBALS['__flow_batch'], '192.0.2.1', 5, 1),
	);

	$GLOBALS['__flow_batch'] = array('metrics' => array_fill(0, 20, array('name' => 'm', 'tags' => array_fill_keys(range(1, 1000), 'a'), 'fields' => array('a' => 1))));

	// The catalogues are read once and kept
	stream_telegraf_catalogue_class('m', array());
	gc_mem_caches();

	// PHP refuses a limit below what it holds, so fill what earlier tests left unused, for each size it keeps apart
	$filler = array();

	foreach (array(4000, 2500, 2000, 1500, 1200, 1000, 800, 600, 480, 400, 350, 280, 230, 190, 160, 130, 110, 90, 70, 55, 40, 30) as $size) {
		for ($held = memory_get_usage(true); memory_get_usage(true) == $held;) {
			$filler[] = str_repeat('x', $size);
		}
	}

	$limit = ini_set('memory_limit', (string) (memory_get_usage() + 8388608 + $free));

	expect($limit)->not->toBeFalse();

	try {
		expect($steps[$step])->toThrow(LengthException::class);
	} finally {
		ini_set('memory_limit', $limit);

		unset($GLOBALS['__flow_batch'], $filler);
		gc_mem_caches();
	}

	expect(stream_flow_writes('/INSERT INTO/'))->toBe(array());
})->with(array(
	array(5000000, 'statsd state'),
	array(6600000, 'statsd state to store'),
	array(3500000, 'gNMI device tags'),
	array(5000000, 'Telegraf tags'),
));

/**
 * A Telegraf value of a new sender.
 */
function stream_flow_save(string $host, string $class = 'cpu', string $field = 'usage_idle'): array {
	return array('sequence' => 0, 'provider_id' => 905, 'receiver_id' => 1, 'host' => $host, 'host_id' => 0, 'class' => $class,
		'class_index' => '', 'tags' => '{"host":"' . $host . '"}', 'date_observed' => date('Y-m-d H:i:s'), 'field' => $field, 'value' => '42', 'dstype' => 'gauge');
}

function stream_flow_new_sender_routes(array $extra = array()): array {
	return array_merge($extra, array(
		array('/SELECT provider\s+FROM stream_providers/', 'telegraf'),
		array('/SELECT \* FROM stream_device_rules/', array()),
		array('/SELECT h\.poller_id, h\.disabled/', array('poller_id' => 1, 'disabled' => '', 'availability_method' => 7, 'state' => 'ok')),
		array('/SELECT GET_LOCK/', 1),
	));
}

it('creates a Stream Device for a new sender when Device Automation is on', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on');
	$GLOBALS['__flow_returns']['api_device_save'] = 830;

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/SELECT availability_method FROM host/', 7),
		array('/FROM host_template\s+WHERE hash/', 11),
		array('/FROM host_template_graph/', array(array('graph_template_id' => 63))),
		array('/FROM host_template_snmp_query/', array(array('snmp_query_id' => 73))),
	));

	$saves = array(stream_flow_save('flow-new-1'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(830);
	expect($GLOBALS['__flow_calls']['api_device_save'][0][11])->toBe(AVAIL_STREAM);
	expect(stream_flow_writes('/SET status = 3, stream_timeout/'))->toHaveCount(1);

	// Cacti is given no template, so its automation creates no graphs; the save hook sets it, and its queries and Graph Templates are added
	expect($GLOBALS['__flow_calls']['api_device_save'][0][1])->toBe(0);
	expect(stream_device_template_pending())->toBe(0);
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('SELECT GET_LOCK(?, 10)');
	expect(stream_flow_writes('/INSERT IGNORE INTO host_graph/'))->toHaveCount(1);
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['run_data_query'])->toBe(array(array(830, 73)));
	expect(array_column(array_filter($GLOBALS['__flow_calls']['api_plugin_hook_function'], function ($call) {
		return $call[0] == 'device_template_change';
	}), 1))->toBe(array(array('device_id' => 830, 'device_template_id' => 11)));
	expect($GLOBALS['__flow_calls']['automation_execute_graph_template'] ?? array())->toBeEmpty();
});

it('uses the Device another receiver created for the same sender while it waited for the lock', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on');

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array()),
		// The receiver's lookup missed before it took the lock; looking again finds the other receiver's Device
		array('/SELECT id\s+FROM host\s+WHERE hostname IN/', 834),
		array('/SELECT availability_method FROM host/', 7),
	));

	$saves = array(stream_flow_save('flow-race-1'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(834);
	expect($GLOBALS['__flow_calls']['api_device_save'] ?? array())->toBeEmpty();
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('SELECT RELEASE_LOCK(?)');
});

it('creates no Device for a new sender when it cannot take the creation lock', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on');
	$GLOBALS['__flow_returns']['api_device_save'] = 835;

	// Another worker still holds the lock after 10 seconds, so GET_LOCK returns 0
	$GLOBALS['__test_db_routes'] = array_merge(array(array('/SELECT GET_LOCK/', 0)), stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array()),
	)));

	$saves = array(stream_flow_save('flow-locked-1'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(0);
	expect($GLOBALS['__flow_calls']['api_device_save'] ?? array())->toBeEmpty();
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->not->toContain('SELECT RELEASE_LOCK(?)');
	// Nothing is remembered, so the next batch tries again
	stream_cache_fetch('added', 'flow-locked-1', $found);
	expect($found)->toBeFalse();
});

it('releases the creation lock and creates no Device when the Maximum New Devices per Hour is reached', function () {
	$minute = intdiv(time(), 60);

	$GLOBALS['__test_config'] = array(
		'stream_host_automation'  => 'on',
		'stream_max_new_devices'  => '1',
		'stream_device_creations' => json_encode(array($minute => 1)),
	);
	$GLOBALS['__flow_returns']['api_device_save'] = 836;

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array()),
	));

	$saves = array(stream_flow_save('flow-quota-1'));

	stream_detect_templates_and_store($saves);

	$locks = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', '_LOCK(')));

	expect($saves[0]['host_id'])->toBe(0);
	expect($GLOBALS['__flow_calls']['api_device_save'] ?? array())->toBeEmpty();
	// The sender's lock, the quota's lock and its release, then the sender's release
	expect(array_column($locks, 'params'))->toBe(array(
		array('cacti_stream_device_' . md5('flow-quota-1')),
		array('cacti_stream_device_quota'),
		array('cacti_stream_device_quota'),
		array('cacti_stream_device_' . md5('flow-quota-1')),
	));
	expect(array_column($locks, 'sql')[3])->toBe('SELECT RELEASE_LOCK(?)');
});

it('creates the Devices of many new senders over several requests', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on', 'stream_new_devices_per_request' => '2');
	$GLOBALS['__flow_returns']['api_device_save'] = 837;

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/SELECT availability_method FROM host/', 7),
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array()),
	));

	$send = function () {
		$saves = array_map(fn ($i) => stream_flow_save('flow-many-' . $i), range(1, 5));

		$GLOBALS['__flow_calls']['api_device_save'] = array();

		expect(stream_detect_templates_and_store($saves))->toBeTrue();

		return array(array_column($saves, 'host_id'), count($GLOBALS['__flow_calls']['api_device_save']));
	};

	expect($send())->toBe(array(array(837, 837, 0, 0, 0), 2))
		->and(array_column(array_chunk(stream_flow_writes('/INSERT INTO stream_metrics_last/')[0]['params'], 12), 2))->toBe(array('flow-many-1', 'flow-many-2', 'flow-many-3', 'flow-many-4', 'flow-many-5'))
		->and(stream_flow_logged('/created 2 Devices from one request.* of 3 more new senders, such as flow-many-3,/'))->toBe(1)
		->and($send())->toBe(array(array(837, 837, 837, 837, 0), 2))
		->and($send())->toBe(array(array(837, 837, 837, 837, 837), 1));

	foreach (array('' => 25, '0' => 25, '7' => 7) as $setting => $limit) {
		$GLOBALS['__test_config']['stream_new_devices_per_request'] = (string) $setting;

		expect(stream_new_devices_per_batch())->toBe($limit);
	}
});

it('stops looking up names once DNS took too long, and looks them up later', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on');

	// Names are looked up again after a minute, so this one is over
	expect(stream_resolve_exhausted())->toBeFalse()
		->and(stream_resolve_host('localhost'))->toBe('127.0.0.1')
		->and(stream_resolve_exhausted(STREAM_RESOLVE_SECONDS))->toBeTrue()
		->and(stream_resolve_host('localhost'))->toBe('127.0.0.1')
		->and(stream_resolve_host('localhost.localdomain'))->toBe('localhost.localdomain')
		->and(stream_resolve_host('192.0.2.1'))->toBe('192.0.2.1');

	$GLOBALS['__test_db_routes'] = array(array('/WHERE hostname IN \(\?, \?\)/', 0));

	expect(stream_lookup_host_id('flow-slow-1'))->toBe(0);
	stream_cache_fetch('host', 'flow-slow-1', $found);
	expect($found)->toBeFalse();

	// A Device of the sender's own name needs no address
	$GLOBALS['__test_db_routes'] = array(array('/WHERE hostname IN \(\?, \?\)/', 838));

	expect(stream_lookup_host_id('flow-slow-2'))->toBe(838);
	stream_cache_fetch('host', 'flow-slow-2', $found);
	expect($found)->toBeTrue();

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes();

	$saves = array(stream_flow_save('flow-slow-3'));

	expect(stream_detect_templates_and_store($saves))->toBeTrue()
		->and(stream_flow_writes('/INSERT INTO stream_metrics_last/'))->toHaveCount(1)
		->and(stream_flow_logged('/created 0 Devices from one request, as looking up names in DNS took too long/'))->toBe(1);

	stream_cache_fetch('added', 'flow-slow-3', $found);
	expect($found)->toBeFalse();

	// Names looked up before get their Device meanwhile
	$GLOBALS['__flow_returns']['api_device_save'] = 839;
	stream_cache_set('address', 'flow-slow-4', 'flow-slow-4', 300);

	$saves = array(stream_flow_save('flow-slow-4'));
	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(839);

	stream_resolve_exhausted(-STREAM_RESOLVE_SECONDS);
});

it('refuses a batch that would write too many values to Boost, before it is stored', function () {
	$map   = array();
	$saves = array();

	for ($i = 0; $i < 400; $i++) {
		$map[] = array('local_data_id' => 875, 'data_source_name' => 'item' . $i, 'data_source_type_id' => 1, 'provider' => 'flowprov', 'class' => 'cpu');
	}

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT provider\s+FROM stream_providers/', 'flowprov'),
		array('/MAX\(CASE WHEN dif\.data_name = .provider/', $map),
		array('/dl\.snmp_query_id, dl\.snmp_index/', array()),
	);

	foreach (array(1250, 1251) as $times) {
		$saves = array();

		foreach (range(1, $times) as $i) {
			foreach (array('item0', 'item1') as $field) {
				$saves[] = array('host_id' => 886, 'class_index' => '', 'date_observed' => date('Y-m-d H:i:s', time() - $i)) + stream_flow_save('flow-boost-1', 'cpu', $field);
			}
		}

		$refused = false;

		try {
			stream_detect_templates_and_store($saves);
		} catch (LengthException $e) {
			$refused = true;
		}

		expect($refused)->toBe($times > 1250)
			->and(stream_flow_writes('/INSERT INTO stream_metrics_last/'))->toHaveCount($refused ? 0 : 1);

		$GLOBALS['__test_db_calls'] = array();
	}
});

it('leaves a new sender without a Device while Device Automation is off', function () {
	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes();

	$saves = array(stream_flow_save('flow-manual-1'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(0);
	expect($GLOBALS['__flow_calls']['api_device_save'] ?? array())->toBeEmpty();
});

it('attaches no sender to a polled Device while Device Automation is off, whatever the attach setting', function () {
	$GLOBALS['__test_config'] = array('stream_attach' => 'extended');

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array(array('id' => 845))),
		array('/SELECT availability_method FROM host/', 2),
	));

	$saves = array(stream_flow_save('flow-pe2'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(0);
	expect(stream_flow_writes('/INTO stream_host_links/'))->toBeEmpty();
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toBeEmpty();

	// Nor does the hostname lookup find polled Devices then
	stream_lookup_host_id('flow-pe2');

	$lookup = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'WHERE hostname IN') !== false));

	expect($lookup[0]['sql'])->toContain('AND availability_method = ' . AVAIL_STREAM);
});

it('defaults Attach to Existing Devices to off', function () {
	expect(stream_attach_mode())->toBe('off');

	$GLOBALS['__test_config'] = array('stream_attach' => 'bogus');

	expect(stream_attach_mode())->toBe('off');
});

it('attaches a sender to the polled Device of its name and adds the telemetry data queries', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on', 'stream_attach' => 'extended');

	$GLOBALS['__flow_returns']['get_data_query_array'] = array('stream' => array('overlaps' => 'snmp_interface'));

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array(array('id' => 840))),
		array('/SELECT availability_method FROM host/', 2),
		array('/FROM host_template\s+WHERE hash/', 2),
		array('/SELECT id, host_template_id, poller_id/', array('id' => 840, 'host_template_id' => 50, 'poller_id' => 2)),
		array('/FROM host_template_graph/', array(array('graph_template_id' => 61))),
		array('/FROM host_template_snmp_query/', array(array('snmp_query_id' => 71), array('snmp_query_id' => 72))),
		array('/SELECT sq\.name, sq\.xml_path/', array(array('name' => 'SNMP - Interface Statistics', 'xml_path' => 'interface.xml'))),
		array('/SELECT description FROM host/', 'Core Router PE1'),
	));

	$GLOBALS['__flow_returns']['remote_poller_up'] = true;

	$saves = array(stream_flow_save('flow-pe1', 'Cisco-IOS-XR-wdsysmon-fd-oper:system-monitoring/cpu-utilization', 'total_cpu_one_minute'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(840);
	expect(stream_flow_writes('/INTO stream_host_links/')[0]['params'])->toBe(array('flow-pe1', 840, 'match', 0));

	// The Device keeps its template and gets the data queries; graphs wait for their data
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toHaveCount(2);
	expect(stream_flow_writes('/INSERT IGNORE INTO host_graph/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['automation_execute_graph_template'] ?? array())->toBeEmpty();
	expect($GLOBALS['__flow_calls']['automation_execute_data_query'] ?? array())->toBeEmpty();
	expect($GLOBALS['__flow_calls']['api_device_replicate_out'])->toBe(array(array(840, 2)));
	expect(stream_flow_writes('/SET host_template_ids/')[0]['params'])->toBe(array('2', 'flow-pe1'));
	expect(stream_flow_logged('/their graphs are created as their data arrives/'))->toBe(1);
});

it('stores nothing for a sender that several Devices match, and tells the escalation addresses', function () {
	$GLOBALS['__test_config'] = array('stream_host_automation' => 'on', 'stream_attach' => 'extended', 'stream_escalation_email' => 'noc@example.com');

	$GLOBALS['__test_db_routes'] = stream_flow_new_sender_routes(array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array()),
		array('/SELECT h\.id\s+FROM host AS h/', array(array('id' => 851), array('id' => 852))),
	));

	$saves = array(stream_flow_save('flow-twin'));

	stream_detect_templates_and_store($saves);

	expect($saves[0]['host_id'])->toBe(0);
	expect(stream_flow_writes('/"ambiguous"/')[0]['params'])->toBe(array('flow-twin', 0, '851,852'));
	expect($GLOBALS['__flow_calls']['send_mail'][0][0])->toBe('noc@example.com');
	expect(stream_flow_logged('/matches the Devices 851,852/'))->toBe(1);
});

it('detaches a sender and links it by hand', function () {
	$GLOBALS['__test_db_routes'] = array(array('/SELECT description FROM host/', 'Core Router PE1'));

	stream_attach_unlink('flow-detached');

	expect(stream_flow_writes('/"detached"/')[0]['params'])->toBe(array('flow-detached'));
	expect(stream_flow_writes('/UPDATE stream_metrics_last\s+SET host_id = 0/'))->toHaveCount(1);

	stream_attach_link('flow-detached', 860, 'manual');

	expect(stream_flow_writes('/INTO stream_host_links/')[1]['params'])->toBe(array('flow-detached', 860, 'manual', 0));
	expect(stream_flow_logged('/attached to Device\[860\] Core Router PE1 \(manual\)/'))->toBe(1);
});

it('writes received values to Boost and hands them to thold, or warns when Boost is off', function () {
	$GLOBALS['__test_config'] = array('stream_poller_output' => 'on', 'boost_rrd_update_enable' => 'on', 'path_rra' => '/var/rra');

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT provider\s+FROM stream_providers/', 'flowprov'),
		array('/MAX\(CASE WHEN dif\.data_name = .provider/', array(
			array('local_data_id' => 870, 'data_source_name' => 'idle', 'data_source_type_id' => 1, 'provider' => 'flowprov', 'class' => 'cpu'),
		)),
		array('/dl\.snmp_query_id, dl\.snmp_index/', array(
			array('local_data_id' => 871, 'snmp_query_id' => 91, 'snmp_index' => 'eth0', 'data_source_name' => 'rx', 'data_source_type_id' => 2),
		)),
		array('/SELECT data_template_id, data_source_path/', array('data_template_id' => 5, 'data_source_path' => '<path_rra>/x_870.rrd')),
	);

	$GLOBALS['__flow_returns']['get_data_query_array'] = array('stream' => array('provider' => 'flowprov', 'class' => 'net'));

	$now   = date('Y-m-d H:i:s');
	$saves = array(
		array('host_id' => 880, 'provider_id' => 906, 'class' => 'cpu', 'class_index' => '', 'field' => 'idle', 'value' => '97.5', 'dstype' => 'gauge', 'date_observed' => $now),
		array('host_id' => 880, 'provider_id' => 906, 'class' => 'net', 'class_index' => 'eth0', 'field' => 'rx', 'value' => '1000', 'dstype' => 'counter', 'date_observed' => $now),
	);

	expect(stream_write_boost($saves))->toBe(2);
	expect(stream_flow_writes('/INSERT INTO poller_output_boost/')[0]['params'])->toContain(870, 871);
	expect(stream_flow_writes('/INSERT INTO stream_data_source_status/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['api_plugin_hook_function'][0][0])->toBe('poller_output');
	expect(array_keys($GLOBALS['__flow_calls']['api_plugin_hook_function'][0][1]))->toContain('/var/rra/x_870.rrd');

	// A failed Boost insert is reported, so a sender that can resend the batch does
	$GLOBALS['__test_db_execute_result'] = function ($sql) {
		return strpos($sql, 'INSERT INTO poller_output_boost') === false;
	};

	expect(stream_write_boost($saves))->toBeFalse();

	unset($GLOBALS['__test_db_execute_result']);

	$GLOBALS['__test_config']['boost_rrd_update_enable'] = '';
	$GLOBALS['__test_db_calls'] = array();

	expect(stream_write_boost($saves))->toBe(0);
	expect(stream_flow_writes('/INSERT INTO poller_output_boost/'))->toBeEmpty();
	expect(stream_flow_logged('/Stream data sources need Boost/'))->toBe(1);
});

it('writes unknown values for the items a batch lacks without replacing values already written', function () {
	$GLOBALS['__test_config'] = array('stream_poller_output' => 'on', 'boost_rrd_update_enable' => 'on', 'path_rra' => '/var/rra');

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT provider\s+FROM stream_providers/', 'flowprov'),
		array('/MAX\(CASE WHEN dif\.data_name = .provider/', array(
			array('local_data_id' => 872, 'data_source_name' => 'idle', 'data_source_type_id' => 1, 'provider' => 'flowprov', 'class' => 'cpu'),
			array('local_data_id' => 872, 'data_source_name' => 'steal', 'data_source_type_id' => 1, 'provider' => 'flowprov', 'class' => 'cpu'),
		)),
		array('/dl\.snmp_query_id, dl\.snmp_index/', array()),
		array('/SELECT data_template_id, data_source_path/', array('data_template_id' => 5, 'data_source_path' => '<path_rra>/x_872.rrd')),
	);

	$saves = array(
		array('host_id' => 881, 'provider_id' => 906, 'class' => 'cpu', 'class_index' => '', 'field' => 'idle', 'value' => '97.5', 'dstype' => 'gauge', 'date_observed' => date('Y-m-d H:i:s')),
	);

	expect(stream_write_boost($saves))->toBe(1);

	$writes = stream_flow_writes('/INSERT INTO poller_output_boost/');

	// One statement holds the sample's values, so Boost's table rotation cannot split them
	expect($writes)->toHaveCount(1)
		->and($writes[0]['params'])->toContain('idle', '97.5', 'steal', 'U')
		->and($writes[0]['sql'])->toContain("output = IF(VALUES(output) = 'U', output, VALUES(output))");

	// thold is handed only the values that arrived
	$times = $GLOBALS['__flow_calls']['api_plugin_hook_function'][0][1]['/var/rra/x_872.rrd']['times'];

	expect(array_keys(reset($times)))->toBe(array('idle'));
});

it('keeps every value of a data source and time in one Boost statement', function () {
	$rows = array();
	$map  = array();

	foreach (array(3, 1, 2) as $local_data_id) {
		foreach (array('c', 'a', 'b', 'd') as $name) {
			$map[] = array(array('local_data_id' => $local_data_id, 'rrd_name' => $name));

			foreach ($name == 'd' ? array(120) : array(120, 60) as $time) {
				$rows[] = array('local_data_id' => $local_data_id, 'rrd_name' => $name, 'time' => $time, 'output' => '1');
			}
		}
	}

	$statements = iterator_to_array(stream_boost_statements(array(7 => $rows), fn ($host_id) => $map, 5), false);

	expect(array_sum(array_map('count', $statements)))->toBe(24);

	$seen = array();

	foreach ($statements as $i => $statement) {
		$keys = array_map(fn ($v) => array($v[0], $v[1], $v[2]), $statement);
		$sorted = $keys;
		sort($sorted);

		expect($keys)->toBe($sorted);

		foreach ($statement as $value) {
			$seen[$value[0] . '|' . $value[2]][$i] = true;

			// Nothing was sampled for d at 60
			expect($value[3])->toBe($value[1] == 'd' && $value[2] == 60 ? 'U' : '1');
		}
	}

	// Each group of four is whole, and a statement takes another only while it stays within the size
	expect(array_filter($seen, fn ($in) => count($in) > 1))->toBe(array())
		->and(array_map('count', $statements))->toBe(array_fill(0, 6, 4));
});

it('shares a Boost statement between Devices', function () {
	$row = fn ($id) => array('local_data_id' => $id, 'rrd_name' => 'a', 'time' => 60, 'output' => '1');

	$statements = iterator_to_array(stream_boost_statements(array(7 => array($row(2)), 8 => array($row(1)), 9 => array($row(3))), fn ($host_id) => array(), 2), false);

	expect(array_map(fn ($statement) => array_column($statement, 0), $statements))->toBe(array(array(1, 2), array(3)));
});

it('writes a batch of many sample times without holding all its Boost rows', function () {
	$GLOBALS['__test_config'] = array('stream_poller_output' => 'on', 'boost_rrd_update_enable' => 'on', 'path_rra' => '/var/rra');

	$items = array();
	$saves = array();

	for ($i = 0; $i < 40; $i++) {
		$items[] = array('local_data_id' => 874, 'data_source_name' => 'item' . $i, 'data_source_type_id' => 1, 'provider' => 'flowprov', 'class' => 'cpu');
	}

	for ($i = 0; $i < 2000; $i++) {
		$saves[] = array('host_id' => 883, 'provider_id' => 906, 'class' => 'cpu', 'class_index' => '', 'field' => 'item0', 'value' => '1', 'dstype' => 'gauge', 'date_observed' => date('Y-m-d H:i:s', time() - $i));
	}

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT provider\s+FROM stream_providers/', 'flowprov'),
		array('/MAX\(CASE WHEN dif\.data_name = .provider/', $items),
		array('/dl\.snmp_query_id, dl\.snmp_index/', array()),
		array('/SELECT data_template_id, data_source_path/', array('data_template_id' => 5, 'data_source_path' => '<path_rra>/x_874.rrd')),
	);

	$written = 0;

	// The recorded statements would take the memory this test measures
	$GLOBALS['__test_db_execute_result'] = function ($sql, $params) use (&$written) {
		$written += strpos($sql, 'INSERT INTO poller_output_boost') === 0 ? count($params) / 4 : 0;

		$GLOBALS['__test_db_calls'] = array();

		return true;
	};

	$before = memory_get_usage();

	memory_reset_peak_usage();

	expect(stream_write_boost($saves))->toBe(2000)
		->and($written)->toBe(80000)
		->and(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1048576);
});

it('lets go of the data source maps of other Devices before they take most of the memory', function () {
	$limit = ini_get('memory_limit');

	$GLOBALS['__test_db_routes'] = array(array('/SELECT COUNT\(\*\)\s+FROM data_local/', function ($sql, $params) {
		return $params[0] == 885 ? 100000 : 2;
	}));

	try {
		ini_set('memory_limit', (string) (memory_get_usage() + 180000000));

		stream_data_source_map(884);
		stream_cache_fetch('dsmap', '884', $kept);

		stream_data_source_map(885);
		stream_cache_fetch('dsmap', '884', $released);

		ini_set('memory_limit', (string) (memory_get_usage() + 100000000));

		expect($kept)->toBeTrue()
			->and($released)->toBeFalse()
			->and(function () {
				stream_load_data_source_map(885);
			})->toThrow(LengthException::class);
	} finally {
		ini_set('memory_limit', $limit);
	}
});

it('hands thold an unknown value for data sources that went silent', function () {
	$GLOBALS['__test_config'] = array('stream_poller_output' => 'on', 'stream_down_timeout' => '300', 'path_rra' => '/var/rra');

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_data_source_status AS s/', array(
			array('local_data_id' => 872, 'stream_timeout' => 0, 'age' => 900),
			array('local_data_id' => 873, 'stream_timeout' => 0, 'age' => 30),
		)),
		array('/FROM data_template_rrd\s+WHERE local_data_id IN \(872\)/', array(array('local_data_id' => 872, 'data_source_name' => 'idle'))),
		array('/SELECT data_template_id, data_source_path/', array('data_template_id' => 5, 'data_source_path' => '/var/rra/x_872.rrd')),
	);

	expect(stream_poller_output_silent(1))->toBe(1);

	$hook = $GLOBALS['__flow_calls']['api_plugin_hook_function'][0][1];

	expect($hook['/var/rra/x_872.rrd']['times'])->toHaveCount(1);
	expect(array_values($hook['/var/rra/x_872.rrd']['times'])[0])->toBe(array('idle' => 'U'));

	$GLOBALS['__test_config']['stream_poller_output'] = '';

	expect(stream_poller_output_silent(1))->toBe(0);
});

it('answers Stream data queries from the streamed instances and re-runs them when instances change', function () {
	$query = array(
		'stream' => array('provider' => 'telegraf', 'class' => 'net'),
		'fields' => array(
			'interface' => array('direction' => 'input', 'query_name' => 'index'),
			'unit'      => array('direction' => 'input', 'query_name' => 'tag:unit'),
			'rx'        => array('direction' => 'output'),
		),
	);

	$GLOBALS['__flow_returns']['get_data_query_array'] = $query;

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT di\.type_id\s+FROM snmp_query/', DATA_INPUT_TYPE_STREAM_QUERY),
		array('/FROM stream_metrics_last AS sml/', array(
			array('class' => 'net', 'class_index' => 'eth1', 'field' => 'bytes_recv', 'tags' => '{"unit":"bytes"}'),
			array('class' => 'net', 'class_index' => 'eth0', 'field' => 'bytes_recv', 'tags' => '{"unit":"bytes"}'),
		)),
		array('/SELECT hsq\.host_id, hsq\.snmp_query_id/', array(array('host_id' => 890, 'snmp_query_id' => 92))),
		array('/SELECT DISTINCT snmp_index\s+FROM host_snmp_cache/', array(array('snmp_index' => 'eth0'))),
	);

	$result = stream_run_data_query(array('result' => false, 'host_id' => 890, 'snmp_query_id' => 92));

	expect($result['result'])->toBeTrue();

	$cached = array_map(function ($call) {
		return $call['params'][2] . '=' . $call['params'][3];
	}, stream_flow_writes('/INSERT INTO host_snmp_cache/'));

	expect($cached)->toBe(array('interface=eth0', 'unit=bytes', 'interface=eth1', 'unit=bytes'));
	expect(stream_flow_writes('/AND present = 0/'))->toHaveCount(1);

	// Other data query types and finished re-index notices are left alone
	$GLOBALS['__test_db_routes'][0][1] = 3;

	expect(stream_run_data_query(array('result' => false, 'host_id' => 890, 'snmp_query_id' => 93))['result'])->toBeFalse();
	expect(stream_run_data_query(array('host_id' => 890)))->toBe(array('host_id' => 890));

	// eth1 appeared, so the query is run again and the Device is looked at again for its graphs
	expect(stream_reindex_devices(1))->toBe(1);
	expect($GLOBALS['__flow_calls']['run_data_query'])->toBe(array(array(890, 92)));
	expect(stream_flow_writes('/SET hsq\.reindex_method = \?/'))->toHaveCount(1);
	expect(stream_flow_writes('/SET graphed = 0/'))->toHaveCount(1);
});

it('re-runs a Stream data query whose cached tag values changed, such as the serial number of a replaced drive', function () {
	$GLOBALS['__flow_returns']['get_data_query_array'] = array(
		'stream' => array('provider' => 'telegraf', 'class' => 'smart_device', 'requires' => 'health_ok'),
		'fields' => array(
			'device'    => array('direction' => 'input', 'query_name' => 'index'),
			'serial_no' => array('direction' => 'input', 'query_name' => 'tag:serial_no'),
			'health_ok' => array('direction' => 'output', 'query_name' => 'health_ok'),
		),
	);

	$cached_serial = 'OLD123';

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT hsq\.host_id, hsq\.snmp_query_id/', array(array('host_id' => 890, 'snmp_query_id' => 94))),
		array('/FROM stream_metrics_last AS sml/', array(
			array('class' => 'smart_device', 'class_index' => 'sda', 'field' => 'health_ok', 'value' => '1', 'tags' => '{"model":"MTFDDAK256MAM-1K1","serial_no":"NEW456"}'),
		)),
		array('/SELECT DISTINCT snmp_index\s+FROM host_snmp_cache/', array(array('snmp_index' => 'sda'))),
		array('/SELECT snmp_index, field_name, field_value/', function () use (&$cached_serial) {
			return array(array('snmp_index' => 'sda', 'field_name' => 'serial_no', 'field_value' => $cached_serial));
		}),
	);

	expect(stream_reindex_devices(1))->toBe(1);
	expect($GLOBALS['__flow_calls']['run_data_query'])->toBe(array(array(890, 94)));

	// The same drive again: nothing to do
	$GLOBALS['__flow_calls']['run_data_query'] = array();
	$cached_serial = 'NEW456';

	expect(stream_reindex_devices(1))->toBe(0);
	expect($GLOBALS['__flow_calls']['run_data_query'])->toBe(array());
});

it('applies Device Rules only to the Devices the user may see, and counts those left out', function (array $denied, array $disabled, int $changed) {
	$session = $_SESSION ?? null;

	$_SESSION                    = array('sess_user_id' => 3);
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT \* FROM stream_device_rules WHERE enabled/', array(
			array('id' => 21, 'enabled' => 'on', 'provider' => '', 'host_match_type' => 0, 'host_match' => '', 'address_match' => '',
				'tag_name' => '', 'tag_match' => '', 'ignore_sender' => '', 'host_template_id' => 0, 'site' => '',
				'location' => 'Rack', 'external_id' => '', 'description' => '', 'stream_timeout' => 0),
		)),
		array('/FROM host AS h\s+INNER JOIN stream_hosts AS sh/', array(
			array('id' => 895, 'hostname' => 'web01', 'host_template_id' => 0, 'host' => 'web01', 'provider_id' => 905, 'address' => '', 'tags' => ''),
		)),
		array('/SELECT provider\s+FROM stream_providers/', 'telegraf'),
	);

	stream_test_device_access($denied, $disabled, false);

	$skipped = 0;

	expect(stream_apply_rules(array(21), $skipped))->toBe($changed)
		->and($skipped)->toBe(1 - $changed)
		->and(stream_flow_writes('/^UPDATE host SET/'))->toHaveCount($changed);

	$_SESSION = $session;
})->with(array(
	'denied'              => array(array(895), array(), 0),
	'denied and disabled' => array(array(895), array(895), 0),
	'control: allowed'    => array(array(), array(), 1),
	'allowed but hidden'  => array(array(), array(895), 1),
));

it('applies Device Rules to existing Stream Devices, overwriting what the rule sets', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT \* FROM stream_device_rules WHERE enabled/', array(
			array('id' => 21, 'enabled' => 'on', 'provider' => '', 'host_match_type' => 2, 'host_match' => '^(nyc)-r(\d+)-', 'address_match' => '',
				'tag_name' => '', 'tag_match' => '', 'ignore_sender' => '', 'host_template_id' => 12, 'site' => 'Site |host:1|',
				'location' => 'Rack |host:2|', 'external_id' => '', 'description' => '', 'stream_timeout' => 900),
			array('id' => 22, 'enabled' => 'on', 'provider' => '', 'host_match_type' => 0, 'host_match' => '', 'address_match' => '',
				'tag_name' => '', 'tag_match' => '', 'ignore_sender' => 'on', 'host_template_id' => 0, 'site' => '',
				'location' => '', 'external_id' => '', 'description' => '', 'stream_timeout' => 0),
		)),
		array('/FROM host AS h\s+INNER JOIN stream_hosts AS sh/', array(
			array('id' => 895, 'hostname' => 'nyc-r12-web01', 'host_template_id' => 11, 'host' => 'nyc-r12-web01', 'provider_id' => 905, 'address' => '10.0.0.1', 'tags' => ''),
			array('id' => 895, 'hostname' => 'nyc-r12-web01', 'host_template_id' => 11, 'host' => 'nyc-r12-web01', 'provider_id' => 906, 'address' => '10.0.0.1', 'tags' => ''),
			array('id' => 896, 'hostname' => 'lon-web02', 'host_template_id' => 11, 'host' => 'lon-web02', 'provider_id' => 905, 'address' => '10.0.0.2', 'tags' => ''),
		)),
		array('/SELECT provider\s+FROM stream_providers/', 'telegraf'),
		array('/SELECT id FROM sites WHERE name/', 0),
		array('/FROM host_template_graph/', array(array('graph_template_id' => 64))),
		array('/FROM host_template_snmp_query/', array()),
		array('/SELECT poller_id FROM host WHERE id/', 2),
	);

	$GLOBALS['__flow_returns']['remote_poller_up'] = true;

	expect(stream_apply_rules(array(21, 22)))->toBe(1);

	$update = stream_flow_writes('/^UPDATE host SET/');

	expect($update)->toHaveCount(1);
	expect($update[0]['sql'])->toContain('site_id = ?, location = ?, stream_timeout = ?');
	// The new Site is saved by name; the sql_save() stub hands back the id it was given
	expect($update[0]['params'])->toBe(array(0, 'Rack 12', 900, 895));

	// The new template's Graph Templates are added without Cacti's graph automation
	expect($GLOBALS['__flow_calls']['api_device_update_host_template'] ?? array())->toBeEmpty();
	expect(stream_flow_writes('/SET host_template_id = \?/')[0]['params'])->toBe(array(12, 895));
	expect(stream_flow_writes('/INSERT IGNORE INTO host_graph/')[0]['params'])->toBe(array(895, 64));
	expect($GLOBALS['__flow_calls']['api_device_replicate_out'])->toBe(array(array(895, 2)));
});

it('marks Stream Devices up or down through Cacti\'s Device status', function () {
	$GLOBALS['__test_config'] = array('stream_down_timeout' => '300');

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM host AS h\s+LEFT JOIN stream_hosts AS sh/', array(
			array('id' => 897, 'stream_timeout' => 0, 'age' => 30),
			array('id' => 898, 'stream_timeout' => 0, 'age' => 900),
			array('id' => 899, 'stream_timeout' => 3600, 'age' => 900),
		)),
	);

	expect(stream_update_device_status(1))->toBe(array('up' => 2, 'down' => 1));

	$calls = array_map(function ($args) {
		return $args[1] . ':' . $args[0];
	}, $GLOBALS['__flow_calls']['update_host_status']);

	expect($calls)->toBe(array('897:' . HOST_UP, '898:' . HOST_DOWN, '899:' . HOST_UP));

	// Only a remote Data Collector with its own database mirrors the status
	expect(stream_mirror_device_status(1))->toBe(0);
});

it('counts no Stream Devices, instead of failing, when their query fails', function () {
	$GLOBALS['__test_db_routes'] = [['/FROM host AS h/', false]];

	expect(stream_update_device_status(1))->toBe(['up' => 0, 'down' => 0])
		->and($GLOBALS['__flow_calls']['update_host_status'] ?? [])->toBeEmpty();
});

it('records whether the Stream data of polled Devices arrives, and logs when it stops or resumes', function () {
	$GLOBALS['__test_config']  = array('stream_down_timeout' => '300');
	$GLOBALS['__test_columns'] = stream_flow_availability_columns();

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM host AS h\s+INNER JOIN \(\s+SELECT host_id FROM stream_hosts WHERE host_id > 0\s+UNION\s+SELECT host_id FROM stream_host_links/', array(
			array('id' => 941, 'description' => 'quiet', 'stream_timeout' => 0, 'stream_state' => STREAM_STATE_RECEIVING, 'age' => 900),
			// attached, but its sender was pruned after a week of silence
			array('id' => 945, 'description' => 'pruned', 'stream_timeout' => 0, 'stream_state' => STREAM_STATE_SILENT, 'age' => null),
			array('id' => 942, 'description' => 'back', 'stream_timeout' => 0, 'stream_state' => STREAM_STATE_SILENT, 'age' => 30),
			array('id' => 943, 'description' => 'steady', 'stream_timeout' => 0, 'stream_state' => STREAM_STATE_RECEIVING, 'age' => 30),
			array('id' => 944, 'description' => 'slow', 'stream_timeout' => 3600, 'stream_state' => STREAM_STATE_UNKNOWN, 'age' => 900),
		)),
	);

	expect(stream_update_stream_state())->toBe(3);

	// Every Device's state is written with its time each cycle, as Cacti and spine ignore a state that is not refreshed
	$updates = array_map(function ($call) {
		return $call['params'];
	}, stream_flow_writes('/UPDATE host\s+SET stream_state = \?, stream_state_time = UNIX_TIMESTAMP\(\)/'));

	expect($updates)->toEqualCanonicalizing(array(array(STREAM_STATE_SILENT, 941, 945), array(STREAM_STATE_RECEIVING, 942, 943, 944)));
	expect(stream_flow_logged('/Device\[941\] quiet stopped arriving/'))->toBe(1);
	expect(stream_flow_logged('/Device\[942\] back arrives again/'))->toBe(1);
	expect(stream_flow_logged('/Device\[944\]/'))->toBe(0);
});

function stream_flow_availability_columns(): array {
	return array('host.stream_availability' => true, 'host.stream_state' => true, 'host.stream_state_time' => true);
}

it('leaves the Stream state alone on a Cacti without the Stream Availability columns', function () {
	// A Cacti that predates stream_state_time cannot tell a stale state, so none is written
	$GLOBALS['__test_columns'] = array('host.stream_availability' => true, 'host.stream_state' => true);

	expect(stream_update_stream_state())->toBe(0);
	expect(stream_availability_backfill())->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('adds the Stream Availability columns a Cacti that combines them lacks, untracked', function () {
	if (!function_exists('db_add_column')) {
		function db_add_column($table, $column) {
			$GLOBALS['__flow_calls']['db_add_column'][] = array($table, $column['name'], $column['after']);
		}
	}

	// A Cacti whose poller does not combine them gets none
	if (!function_exists('host_stream_availability')) {
		expect(stream_availability_columns())->toBe(0);

		function host_stream_availability($status, $host, $now, $max_age) {
			return array($status, '', false);
		}
	}

	$GLOBALS['__test_columns'] = array('host.stream_availability' => true);

	expect(stream_availability_columns())->toBe(2);
	expect($GLOBALS['__flow_calls']['db_add_column'])->toBe(array(
		array('host', 'stream_state', 'stream_availability'),
		array('host', 'stream_state_time', 'stream_state'),
	));
	expect($GLOBALS['__flow_calls']['api_plugin_db_add_column'] ?? array())->toBeEmpty();
});

it('gives Devices attached before the upgrade the Stream Availability And, once', function () {
	$GLOBALS['__test_columns'] = stream_flow_availability_columns();
	$GLOBALS['__test_db_affected_rows'] = 2;

	expect(stream_availability_backfill())->toBe(2);
	expect(stream_flow_writes('/SET stream_availability = \?\s+WHERE stream_availability = \?/')[0]['params'])->toBe(array(STREAM_AVAIL_AND, STREAM_AVAIL_NONE, AVAIL_STREAM));
	expect($GLOBALS['__test_config']['stream_availability_defaulted'])->toBe('on');

	// A Device an administrator set back to None afterwards keeps it
	expect(stream_availability_backfill())->toBe(0);
	expect(stream_flow_writes('/SET stream_availability/'))->toHaveCount(1);
});

it('sets the Stream Availability And when a sender is attached to a new Device, not when it is linked again', function () {
	$GLOBALS['__test_columns'] = stream_flow_availability_columns();

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_host_links\s+WHERE host = \?/', array('host' => 'edge1', 'host_id' => 951)),
	);

	stream_attach_link('edge1', 951, 'manual');

	expect(stream_flow_writes('/SET stream_availability = \?/'))->toBeEmpty();

	stream_attach_link('edge1', 952, 'manual');

	expect(stream_flow_writes('/SET stream_availability = \?/')[0]['params'])->toBe(array(STREAM_AVAIL_AND, 952, STREAM_AVAIL_NONE, AVAIL_STREAM));
});
function stream_flow_graph_routes(array $extra = array()): array {
	return array_merge($extra, array(
		array('/FROM graph_templates\) AS graph_templates/', array('graph_templates' => '5:45', 'data_templates' => '4:34', 'query_graphs' => '2:6')),
		array('/SELECT DISTINCT sml\.host_id/', array(array('host_id' => 910))),
		array('/SELECT id, poller_id, availability_method/', array('id' => 910, 'poller_id' => 2, 'availability_method' => 7)),
		array('/SELECT sp\.provider, sml\.provider_id/', array(
			array('provider' => 'gprov', 'provider_id' => 1, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'mem', 'class_index' => '', 'field' => 'used', 'tags' => ''),
			array('provider' => 'gprov', 'provider_id' => 1, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'net', 'class_index' => 'eth0', 'field' => 'rx', 'tags' => ''),
			array('provider' => 'gprov', 'provider_id' => 1, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'net', 'class_index' => 'eth1', 'field' => 'rx', 'tags' => ''),
			array('provider' => 'gprov', 'provider_id' => 1, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'disk', 'class_index' => 'sda', 'field' => 'reads', 'tags' => ''),
			array('provider' => 'other', 'provider_id' => 2, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'net', 'class_index' => 'eth9', 'field' => 'rx', 'tags' => ''),
		)),
		array("/MAX\(CASE WHEN dif\.data_name = 'provider'/", array(
			array('data_template_id' => 31, 'data_source_name' => 'used', 'data_source_type_id' => 1, 'provider' => 'gprov', 'class' => 'mem'),
			array('data_template_id' => 32, 'data_source_name' => 'total', 'data_source_type_id' => 1, 'provider' => 'gprov', 'class' => 'swap'),
		)),
		array('/SELECT DISTINCT gti\.graph_template_id, dtr\.data_template_id/', array(
			array('graph_template_id' => 41, 'data_template_id' => 31, 'data_source_name' => 'used', 'data_source_type_id' => 1),
			array('graph_template_id' => 42, 'data_template_id' => 32, 'data_source_name' => 'total', 'data_source_type_id' => 1),
			array('graph_template_id' => 44, 'data_template_id' => 33, 'data_source_name' => 'rx', 'data_source_type_id' => 2),
			array('graph_template_id' => 45, 'data_template_id' => 34, 'data_source_name' => 'errors', 'data_source_type_id' => 2),
		)),
		array('/FROM snmp_query AS sq\s+INNER JOIN data_input/', array(array('id' => 71))),
		array('/SELECT DISTINCT snmp_index\s+FROM host_snmp_cache/', array()),
		array('/FROM snmp_query_graph/', array(array('id' => 5, 'graph_template_id' => 44), array('id' => 6, 'graph_template_id' => 45))),
		array('/FROM stream_graphs/', 0),
		array('/FROM graph_local/', 0),
		array('/FROM stream_template_associations/', array(
			array('provider' => 'gprov', 'graph_template_id' => 41),
			array('provider' => 'gprov', 'graph_template_id' => 44),
		)),
		array('/SELECT id, hash FROM graph_templates/', array(
			array('id' => 41, 'hash' => array_key_first(stream_graph_shipped_hashes())),
			array('id' => 44, 'hash' => 'locally0built0template0000000000'),
		)),
	));
}

/**
 * The template_state updates written: state => list of [host, class, class_index, field].
 */
function stream_flow_states(): array {
	$states = array();

	foreach (stream_flow_writes('/SET template_state = \?/') as $call) {
		foreach (array_chunk(array_slice($call['params'], 2), 6) as $row) {
			$states[$call['params'][0]][] = array($row[2], $row[3], $row[4], $row[5]);
		}
	}

	return $states;
}

it('writes only the template states that changed', function () {
	$row = function (string $field, ?int $state) {
		$row = array('provider_id' => 1, 'receiver_id' => 1, 'host' => 'g1', 'class' => 'mysql_perf_schema', 'class_index' => 'cacti.host', 'field' => $field);

		return $state === null ? $row : $row + array('template_state' => $state);
	};

	stream_graph_store_states(910, array($row('same', STREAM_TEMPLATE_ASSOCIATED), $row('changed', STREAM_TEMPLATE_NONE), $row('new', 0), $row('unknown', null)),
		array(STREAM_TEMPLATE_ASSOCIATED, STREAM_TEMPLATE_ASSOCIATED, STREAM_TEMPLATE_ASSOCIATED, STREAM_TEMPLATE_NONE));

	expect(stream_flow_states())->toBe(array(
		STREAM_TEMPLATE_ASSOCIATED => array(array('g1', 'mysql_perf_schema', 'cacti.host', 'changed'), array('g1', 'mysql_perf_schema', 'cacti.host', 'new')),
		STREAM_TEMPLATE_NONE       => array(array('g1', 'mysql_perf_schema', 'cacti.host', 'unknown')),
	));
});

it('adds a requires_nonzero query to the Device while all its indexes are idle, so the re-index finds the first to become active', function () {
	stream_cache_set('graph_templates', 'queries', array(77 => array('provider' => 'telegraf', 'class' => 'mysql_perf_schema',
		'requires' => 'table_io_waits_total_fetch', 'requires_nonzero' => 'on')), 300);

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT DISTINCT snmp_index\s+FROM host_snmp_cache/', array()),
		array('/FROM snmp_query_graph/', array()),
	);

	$rows = array(array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'class_index' => 'db:3306.cacti.host', 'field' => 'table_io_waits_total_fetch', 'value' => '0', 'tags' => '[]'));

	expect(stream_graph_query_graphs(910, $rows, array(), false))->toBe(0);
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['run_data_query'] ?? array())->toBe(array());

	stream_cache_reset();
});

it('reads only the required fields of a Stream data query when it only needs its indexes', function () {
	$reads = array();

	$GLOBALS['__test_db_routes'] = array(array('/FROM stream_metrics_last AS sml/', function ($sql, $params) use (&$reads) {
		$reads[] = array('sql' => $sql, 'params' => $params);

		return array();
	}));

	$stream = array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'requires' => 'table_io_waits_total_fetch|table_io_waits_total_insert');

	stream_data_query_indexes(34, $stream);
	stream_data_query_rows(34, $stream);

	expect($reads[0]['sql'])->toContain('AND sml.field IN (?, ?)')
		->and($reads[0]['params'])->toBe(array(34, 'telegraf', 'mysql_perf_schema', 'table_io_waits_total_fetch', 'table_io_waits_total_insert'))
		// The data query itself also takes the tags of the other fields
		->and($reads[1]['sql'])->not->toContain('sml.field IN')
		->and($reads[1]['params'])->toBe(array(34, 'telegraf', 'mysql_perf_schema'));
});

it('creates the graphs whose data has arrived, and only those', function () {
	$GLOBALS['__test_config'] = array('stream_graph_automation' => 'on', 'stream_graph_templates' => 'before');

	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes();

	$GLOBALS['__flow_returns'] = array(
		'get_data_query_array'                => array('stream' => array('provider' => 'gprov', 'class' => 'net')),
		'get_best_data_query_index_type'      => 'ifName',
		'create_complete_graph_from_template' => array('local_graph_id' => 700),
		'remote_poller_up'                    => true,
	);

	expect(stream_create_graphs())->toBe(array('hosts' => 1, 'graphs' => 3));

	// Templates changed since the last run, so every Device is looked at again; the Device is claimed before it is looked at
	expect(stream_flow_writes('/SET graphed = 0 WHERE host_id > 0/'))->toHaveCount(1);
	expect(stream_flow_writes('/SET graphed = 1/')[0]['params'])->toBe(array(910));

	// Memory arrived and swap did not; both interfaces report rx, which one query graph stores, and none reports errors
	expect($GLOBALS['__flow_calls']['create_complete_graph_from_template'])->toBe(array(
		array(41, 910, array(), array()),
		array(44, 910, array('snmp_query_id' => 71, 'snmp_index_on' => 'ifName', 'snmp_query_graph_id' => 5, 'snmp_index' => 'eth0'), array()),
		array(44, 910, array('snmp_query_id' => 71, 'snmp_index_on' => 'ifName', 'snmp_query_graph_id' => 5, 'snmp_index' => 'eth1'), array()),
	));

	expect(stream_flow_writes('/INSERT IGNORE INTO host_graph/')[0]['params'])->toBe(array(910, 41));
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/')[0]['params'])->toBe(array(910, 71, DATA_QUERY_AUTOINDEX_NONE));
	expect($GLOBALS['__flow_calls']['run_data_query'])->toBe(array(array(910, 71)));
	expect(stream_flow_writes('/INSERT IGNORE INTO stream_graphs/'))->toHaveCount(3);
	expect($GLOBALS['__flow_calls']['api_device_replicate_out'])->toBe(array(array(910, 2)));
	expect(stream_flow_logged('/Stream created 3 graphs for Device\[910\]/'))->toBe(1);

	// The shipped Graph Template is associated on import, the locally built one is not
	expect(stream_flow_writes('/INSERT IGNORE INTO stream_template_associations/')[0]['params'])->toBe(array('gprov', 41));

	// Each metric records whether a Graph Template uses it: no template reads disk or the other provider's data
	expect(stream_flow_states())->toBe(array(
		STREAM_TEMPLATE_ASSOCIATED => array(array('g1', 'mem', '', 'used'), array('g1', 'net', 'eth0', 'rx'), array('g1', 'net', 'eth1', 'rx')),
		STREAM_TEMPLATE_NONE       => array(array('g1', 'disk', 'sda', 'reads'), array('g1', 'net', 'eth9', 'rx')),
	));
});

it('creates no graphs of a Graph Template that is not associated, and says its metrics wait for it', function () {
	$GLOBALS['__test_config'] = array('stream_graph_automation' => 'on');

	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes(array(array('/FROM stream_template_associations/', array())));

	$GLOBALS['__flow_returns'] = array(
		'get_data_query_array'                => array('stream' => array('provider' => 'gprov', 'class' => 'net')),
		'create_complete_graph_from_template' => array('local_graph_id' => 702),
	);

	expect(stream_create_graphs())->toBe(array('hosts' => 1, 'graphs' => 0));
	expect($GLOBALS['__flow_calls']['create_complete_graph_from_template'] ?? array())->toBeEmpty();

	// The data query is still added, so its graphs can be made by hand
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toHaveCount(1);
	expect(array_map('count', stream_flow_states()))->toBe(array(STREAM_TEMPLATE_UNASSOCIATED => 3, STREAM_TEMPLATE_NONE => 2));
});

it('associates and disassociates Graph Templates, and looks at every Device again', function () {
	stream_graph_set_associations(array(array('provider' => 'gprov', 'graph_template_id' => 45)), true);
	stream_graph_set_associations(array(), false);
	stream_graph_set_associations(array(array('provider' => 'gprov', 'graph_template_id' => 44)), false);

	$writes = stream_flow_writes('/INTO stream_template_associations/');

	expect($writes)->toHaveCount(2);
	expect($writes[0]['params'])->toBe(array('gprov', 45, 'on'));
	expect($writes[1]['params'])->toBe(array('gprov', 44, ''));
	expect(stream_flow_writes('/SET graphed = 0 WHERE host_id > 0/'))->toHaveCount(2);

	// Candidates list each provider's Graph Templates once, Stream Data first
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes();
	$GLOBALS['__flow_returns']['get_data_query_array'] = array('stream' => array('provider' => 'gprov', 'class' => 'net'));

	expect(stream_graph_candidates())->toBe(array(
		array('provider' => 'gprov', 'graph_template_id' => 41, 'snmp_query_id' => 0),
		array('provider' => 'gprov', 'graph_template_id' => 42, 'snmp_query_id' => 0),
		array('provider' => 'gprov', 'graph_template_id' => 44, 'snmp_query_id' => 71),
		array('provider' => 'gprov', 'graph_template_id' => 45, 'snmp_query_id' => 71),
	));
	expect(count(stream_graph_shipped_hashes()))->toBeGreaterThan(100);
});

it('does not create graphs again, nor while automation is off, and reports a graph Cacti could not create', function () {
	// Off: nothing is read
	expect(stream_create_graphs())->toBe(array('hosts' => 0, 'graphs' => 0));
	expect($GLOBALS['__test_db_calls'])->toBeEmpty();

	// The first run only records the templates
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes();

	expect(stream_graph_check_templates())->toBeFalse();
	expect(stream_graph_check_templates())->toBeFalse();
	expect(stream_flow_writes('/SET graphed = 0/'))->toBeEmpty();

	// A graph made once and deleted since is not made again
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes(array(array('/FROM stream_graphs/', 1)));

	expect(stream_graph_create(912, 41))->toBe(0);
	expect($GLOBALS['__flow_calls']['create_complete_graph_from_template'] ?? array())->toBeEmpty();

	// A graph the Device already has is recorded, not created
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes(array(array('/FROM graph_local/', 650)));

	expect(stream_graph_create(912, 41))->toBe(0);
	expect(stream_flow_writes('/INSERT IGNORE INTO stream_graphs/')[0]['params'])->toBe(array(912, 41, 0, '', 650));

	// A graph Cacti cannot create is logged and tried again when new data arrives
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes();
	$GLOBALS['__test_db_calls']  = array();

	expect(stream_graph_create(912, 44, 71, 'eth0', 5, 'ifName'))->toBe(0);
	expect(stream_flow_writes('/INSERT IGNORE INTO stream_graphs/'))->toBeEmpty();
	expect(stream_flow_logged('/could not create a graph of Graph Template\[44\] for Device\[912\], Data Query\[71\] index eth0/'))->toBe(1);

	// A Device that is gone, or has no metrics, gets nothing
	$GLOBALS['__test_db_routes'] = array(array('/SELECT id, poller_id, availability_method/', array()));

	expect(stream_create_device_graphs(913))->toBe(0);

	$GLOBALS['__test_db_routes'] = array(array('/SELECT id, poller_id, availability_method/', array('id' => 913, 'poller_id' => 1, 'availability_method' => 7)));

	expect(stream_create_device_graphs(913))->toBe(0);
});

it('leaves out telemetry interface graphs that repeat a polled Device\'s SNMP graphs', function () {
	$GLOBALS['__test_db_routes'] = stream_flow_graph_routes(array(
		array('/SELECT sq\.name, sq\.xml_path/', array(array('name' => 'SNMP - Interface Statistics', 'xml_path' => 'interface.xml'))),
	));

	$GLOBALS['__flow_returns']['get_data_query_array'] = array('stream' => array('provider' => 'gprov', 'class' => 'net', 'overlaps' => 'snmp_interface'));

	$rows = array(array('provider' => 'gprov', 'class' => 'net', 'class_index' => 'eth0', 'field' => 'rx', 'tags' => ''));

	expect(stream_graph_query_graphs(914, $rows, stream_graph_keys(914, $rows), true))->toBe(0);

	// The data query is still added, so the graphs can be made on the Create Graphs page
	expect(stream_flow_writes('/INSERT IGNORE INTO host_snmp_query/'))->toHaveCount(1);
	expect($GLOBALS['__flow_calls']['create_complete_graph_from_template'] ?? array())->toBeEmpty();

	// With Create Duplicate Interface Graphs on they are made
	$GLOBALS['__test_config']['stream_attach_duplicates'] = 'on';
	$GLOBALS['__flow_returns']['create_complete_graph_from_template'] = array('local_graph_id' => 701);

	stream_cache_reset();

	expect(stream_graph_query_graphs(914, $rows, stream_graph_keys(914, $rows), true))->toBe(1);
});