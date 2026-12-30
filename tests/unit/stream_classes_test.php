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
 * Unit coverage for the classes a Device collects: how a class first seen is
 * Enabled or Disabled, the upgrade that keeps graphed classes Enabled, and
 * Disabling a class, which removes its graphs, data sources and data queries.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	// stream_require_device_libraries() loads these empty files
	$libraries = sys_get_temp_dir() . '/stream-class-lib-' . getmypid();

	@mkdir($libraries);

	foreach (array('api_device', 'api_automation', 'api_data_source', 'api_graph', 'api_tree', 'data_query',
		'html_tree', 'ping', 'poller', 'reports', 'snmp', 'template', 'utility') as $library) {
		file_put_contents("$libraries/$library.php", '<?php');
	}

	$GLOBALS['config']['library_path'] = $libraries;
});

// The same recording stubs as stream_database_flow_test.php, so either file may define them first
foreach (array('api_graph_remove_multi', 'api_data_source_remove_multi', 'api_device_dq_remove', 'get_data_query_array') as $function) {
	if (!function_exists($function)) {
		eval("function $function(...\$args) { \$GLOBALS['__flow_calls']['$function'][] = \$args; return \$GLOBALS['__flow_returns']['$function'] ?? null; }");
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $db_conn = false) {
		return !empty($GLOBALS['__test_tables'][$table]);
	}
}

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['__flow_calls']   = array();
	$GLOBALS['__flow_returns'] = array();
});

/**
 * The parameters of the recorded statements that match a pattern.
 */
function stream_test_class_writes(string $pattern): array {
	$params = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (in_array($call['fn'], array('db_execute', 'db_execute_prepared'), true) && preg_match($pattern, $call['sql'])) {
			$params[] = $call['params'];
		}
	}

	return $params;
}

it('records a class first seen on a Device as the Device Rule matching its sender says, else as set for every Device, else as the New Classes setting says', function () {
	foreach (array('disabled' => 0, 'enabled' => 1) as $setting => $default) {
		stream_test_reset_db();

		$GLOBALS['__test_config']    = array('stream_class_default' => $setting, 'stream_schema_version' => STREAM_CLASSES_VERSION);
		$GLOBALS['__test_db_routes'] = array(
			array('/LEFT JOIN stream_device_classes AS sdc/', array(
				array('host_id' => 7, 'provider_id' => 1, 'host' => 'db1', 'class' => 'cpu'),
				array('host_id' => 7, 'provider_id' => 1, 'host' => 'db1', 'class' => 'mysql_perf_schema'),
				array('host_id' => 7, 'provider_id' => 1, 'host' => 'db1', 'class' => 'mem'),
				// A second sender of Device 7, which no rule matches, reports cpu too and a class of its own
				array('host_id' => 7, 'provider_id' => 2, 'host' => 'web1', 'class' => 'cpu'),
				array('host_id' => 7, 'provider_id' => 2, 'host' => 'web1', 'class' => 'nginx'),
				array('host_id' => 8, 'provider_id' => 1, 'host' => 'plug', 'class' => 'cpu'),
			)),
			// db1 matches rule 3; no rule matches the others
			array('/FROM stream_hosts AS sh/', function ($sql, $params) {
				return $params == array(1, 'db1') ? array('provider_id' => 1, 'host' => 'db1', 'address' => '', 'tags' => '') : array();
			}),
			array('/FROM stream_device_rules/', array(array('id' => 3, 'enabled' => 'on', 'provider' => '', 'host_match_type' => STREAM_RULE_HOST_ANY, 'host_match' => '', 'address_match' => '', 'tag_name' => '', 'tag_match' => ''))),
			// Rule 3 decides cpu and mysql_perf_schema; for every Device, mem is Enabled
			array('/FROM stream_rule_classes/', function ($sql, $params) {
				return $params[0] == 3
					? array(array('class' => 'cpu', 'enabled' => 1), array('class' => 'mysql_perf_schema', 'enabled' => 0))
					: array(array('class' => 'mem', 'enabled' => 1));
			}),
		);

		expect(stream_classes_discover())->toBe(5);

		// cpu follows db1's rule although web1 reports it too; nginx, which only web1 reports, takes the setting
		expect(stream_test_class_writes('/INSERT IGNORE INTO stream_device_classes/'))->toBe(array(array(
			7, 'cpu', 1, 'rule',
			7, 'mysql_perf_schema', 0, 'rule',
			7, 'mem', 1, 'global',
			7, 'nginx', $default, 'discovered',
			8, 'cpu', $default, 'discovered',
		)));
	}
});

it('Enables the classes an gNMI Gateway Device subscribes to, even where the New Classes setting would Disable them', function () {
	$GLOBALS['__test_tables']    = array('stream_gnmi_target_classes' => true);
	$GLOBALS['__test_config']    = array('stream_class_default' => 'disabled', 'stream_schema_version' => STREAM_CLASSES_VERSION);
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_target_classes/', array(
			array('provider_id' => 9, 'name' => 'srl1', 'class' => 'cpu'),
			array('provider_id' => 9, 'name' => 'srl1', 'class' => 'memory'),
		)),
		// cpu was recorded Disabled by the setting before the subscription was known; mem was set by hand
		array('/INNER JOIN stream_device_classes AS sdc/', array(
			array('host_id' => 132, 'provider_id' => 9, 'host' => 'srl1', 'class' => 'cpu'),
			array('host_id' => 132, 'provider_id' => 9, 'host' => 'srl1', 'class' => 'ifcounters'),
		)),
		array('/LEFT JOIN stream_device_classes AS sdc/', array(
			array('host_id' => 132, 'provider_id' => 9, 'host' => 'srl1', 'class' => 'memory'),
			array('host_id' => 132, 'provider_id' => 9, 'host' => 'srl1', 'class' => 'temperature'),
			// Another sender of the same name is not the gateway
			array('host_id' => 7, 'provider_id' => 1, 'host' => 'srl1', 'class' => 'cpu'),
		)),
	);

	expect(stream_classes_discover())->toBe(3)
		->and(stream_test_class_writes('/UPDATE stream_device_classes/'))->toBe(array(array(132, 'cpu')))
		->and(stream_test_class_writes('/UPDATE stream_metrics_last\s+SET graphed = 0/'))->toBe(array(array(132, 'cpu')))
		->and(stream_test_class_writes('/INSERT IGNORE INTO stream_device_classes/'))->toBe(array(array(
			132, 'memory', 1, 'gnmi',
			132, 'temperature', 0, 'discovered',
			7, 'cpu', 0, 'discovered',
		)));

	unset($GLOBALS['__test_tables']);
});

it('keeps the classes Devices graph Enabled when an install upgrades to classes, and does it once', function () {
	stream_cache_set('graph_templates', 'queries', array(4 => array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'index_source' => 'class_index')), 300);

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/did\.value AS class/', array(array('local_data_id' => 11, 'host_id' => 7, 'class' => 'cpu', 'snmp_query_id' => 0, 'snmp_index' => ''))),
		array('/dl\.snmp_query_id > 0/', array(array('local_data_id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1'))),
		array('/SELECT DISTINCT host_id, class\s+FROM stream_metrics_last/', array(
			array('host_id' => 7, 'class' => 'cpu'),
			array('host_id' => 7, 'class' => 'mysql_perf_schema'),
			array('host_id' => 7, 'class' => 'mysql_variables'),
		)),
	);

	expect(stream_classes_seed())->toBe(3);

	expect(stream_test_class_writes('/INSERT IGNORE INTO stream_device_classes/'))->toBe(array(array(
		7, 'cpu', 1, 'upgrade',
		7, 'mysql_perf_schema', 1, 'upgrade',
		7, 'mysql_variables', 0, 'upgrade',
	)));

	$GLOBALS['__test_db_calls'] = array();

	expect(stream_classes_seed())->toBe(0)
		->and(stream_test_class_writes('/stream_device_classes/'))->toBe(array());
});

it('removes the graphs, data sources and data queries of a class it Disables, and lets them be created again once Enabled', function () {
	stream_cache_set('graph_templates', 'queries', array(
		4 => array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'index_source' => 'class_index'),
		5 => array('provider' => 'telegraf', 'class' => 'cpu', 'index_source' => 'class_index'),
	), 300);

	$GLOBALS['__test_db_affected_rows'] = 1;
	$GLOBALS['__test_db_routes']        = array(
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/did\.value AS class/', array(array('local_data_id' => 11, 'host_id' => 7, 'class' => 'mem', 'snmp_query_id' => 0, 'snmp_index' => ''))),
		array('/dl\.snmp_query_id > 0/', array(
			array('local_data_id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1'),
			array('local_data_id' => 22, 'host_id' => 7, 'snmp_query_id' => 5, 'snmp_index' => 'cpu0'),
		)),
		array('/WHERE dl\.id IN/', array(array('id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1'))),
		array('/FROM graph_templates_item AS gti/', array(array('local_graph_id' => 31))),
		array('/FROM data_local\s+WHERE host_id = \?\s+AND snmp_query_id = \?/', 0),
		array('/FROM host_snmp_query WHERE host_id/', 1, 1),
		array('/FROM host_snmp_query WHERE host_id/', 0),
	);

	$result = stream_classes_set(7, array('mysql_perf_schema'), false);

	expect($result['classes'])->toBe(1)
		->and($result['graphs'])->toBe(1)
		->and($result['data_sources'])->toBe(1)
		->and($result['queries'])->toBe(1)
		->and($GLOBALS['__flow_calls']['api_graph_remove_multi'])->toBe(array(array(array(31))))
		->and($GLOBALS['__flow_calls']['api_data_source_remove_multi'])->toBe(array(array(array(21))))
		->and($GLOBALS['__flow_calls']['api_device_dq_remove'])->toBe(array(array(7, 4)));

	// The graph is no longer recorded as created, so it comes back if the class is Enabled again
	expect(preg_grep('/DELETE FROM stream_graphs WHERE local_graph_id IN \(31\)/', array_column($GLOBALS['__test_db_calls'], 'sql')))->not->toBeEmpty()
		->and(stream_test_class_writes('/INSERT INTO stream_device_classes/')[0])->toBe(array(7, 'mysql_perf_schema', 0, 'manual'));

	$GLOBALS['__test_db_calls'] = array();

	stream_classes_set(7, array('mysql_perf_schema'), true);

	expect(stream_test_class_writes('/UPDATE stream_metrics_last\s+SET graphed = 0/'))->toBe(array(array(7, 'mysql_perf_schema')));
});

it('collects every class as before while the upgrade to classes has not run, as the poller runs new code first', function () {
	$GLOBALS['__test_config'] = array('stream_schema_version' => '1.7');

	expect(stream_class_enabled_sql('sml'))->toBe('1 = 1')
		->and(stream_classes_disabled(7))->toBe(array())
		->and(stream_classes_discover())->toBe(0);

	stream_cache_reset();
	$GLOBALS['__test_config'] = array('stream_schema_version' => STREAM_CLASSES_VERSION);

	expect(stream_class_enabled_sql('sml'))->toContain('FROM stream_device_classes');
});

it('deletes the latest values of a removed instance by what its data query is indexed by', function () {
	stream_cache_set('graph_templates', 'queries', array(
		4 => array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'index_source' => 'class_index'),
		6 => array('provider' => 'telegraf', 'class' => 'gauges', 'index_source' => 'field'),
		8 => array('provider' => 'esphome', 'class' => '', 'index_source' => 'class'),
	), 300);

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/dl\.snmp_query_id > 0/', array(
			array('local_data_id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1.PRIMARY'),
			array('local_data_id' => 22, 'host_id' => 7, 'snmp_query_id' => 6, 'snmp_index' => 'queue_depth'),
			array('local_data_id' => 23, 'host_id' => 7, 'snmp_query_id' => 8, 'snmp_index' => 'sensor_temperature'),
		)),
		array('/WHERE dl\.id IN/', array(
			array('id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1.PRIMARY'),
			array('id' => 22, 'host_id' => 7, 'snmp_query_id' => 6, 'snmp_index' => 'queue_depth'),
			array('id' => 23, 'host_id' => 7, 'snmp_query_id' => 8, 'snmp_index' => 'sensor_temperature'),
		)),
	);

	stream_remove_data_sources(array(21, 22, 23), false, true);

	$deletes = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (strpos($call['sql'], 'DELETE FROM stream_metrics_last') === 0) {
			$deletes[] = array(preg_replace('/\s+/', ' ', $call['sql']), $call['params']);
		}
	}

	expect($deletes)->toBe(array(
		array('DELETE FROM stream_metrics_last WHERE host_id = ? AND class = ? AND last_observed < NOW() - INTERVAL ? SECOND AND class_index = ?', array(7, 'mysql_perf_schema', 300, 'db.t1.PRIMARY')),
		array('DELETE FROM stream_metrics_last WHERE host_id = ? AND class = ? AND last_observed < NOW() - INTERVAL ? SECOND AND field = ?', array(7, 'gauges', 300, 'queue_depth')),
		array('DELETE FROM stream_metrics_last WHERE host_id = ? AND class = ? AND last_observed < NOW() - INTERVAL ? SECOND', array(7, 'sensor_temperature', 300)),
	));
});

it('stores a sender\'s class names as a JSON list that fits its column, however many classes it reports', function () {
	$classes = array('cpu', 'mem', 'mysql', 'mysql_innodb');

	for ($i = 0; $i < 200; $i++) {
		$classes[] = sprintf('mysql_perf_schema_table_io_waits_%03d', $i);
	}

	$json = stream_bounded_class_names($classes);

	expect(strlen($json))->toBeLessThanOrEqual(2048)
		->and(array_slice(json_decode($json, true), 0, 4))->toBe(array('cpu', 'mem', 'mysql', 'mysql_innodb'))
		->and(stream_bounded_class_names(array()))->toBe('');
});

it('rebuilds the class summary every five minutes, dropping what is no longer stored', function () {
	$GLOBALS['__test_config'] = array('stream_class_summary_time' => (string) (time() - 60));

	expect(stream_class_summary_due())->toBeFalse()
		->and(stream_test_class_writes('/stream_class_summary/'))->toBe(array());

	$now = time();

	expect(stream_class_summary_due($now + 300))->toBeTrue();

	$sql = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => strpos($sql, 'stream_class_summary') !== false));

	expect($sql[0])->toContain('REPLACE INTO stream_class_summary')->toContain('GROUP BY provider_id, host, class')
		->and($sql[1])->toContain('DELETE FROM stream_class_summary')
		->and((int) $GLOBALS['__test_config']['stream_class_summary_time'])->toBeGreaterThanOrEqual($now);
});

it('drops stale class summary rows by the database clock, which may be behind PHP\'s', function () {
	$database = date('Y-m-d H:i:s', time() - 30);
	$read     = null;

	$GLOBALS['__test_db_routes'] = array(array('/^SELECT NOW\(\)$/', function () use ($database, &$read) {
		// How many summary writes came before the clock was read
		$read = count(stream_test_class_writes('/stream_class_summary/'));

		return $database;
	}));

	stream_class_summary_refresh();

	expect($read)->toBe(0)
		->and(stream_test_class_writes('/DELETE FROM stream_class_summary\s+WHERE updated < \?/'))->toBe(array(array($database)))
		->and((int) $GLOBALS['__test_config']['stream_class_summary_time'])->toBeGreaterThan(time() - 5);
});

it('lists every class with its senders, Devices, data sources and Enabled and Disabled Devices', function () {
	stream_cache_set('graph_templates', 'queries', array(4 => array('provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'index_source' => 'class_index')), 300);

	$GLOBALS['__test_config']    = array('stream_schema_version' => STREAM_CLASSES_VERSION);
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT COUNT\(\*\) FROM stream_class_summary/', 3),
		array('/GROUP BY scs\.provider_id, sp\.provider, scs\.class/', function ($sql, $params) {
			expect($params)->toBe(array(1, 'db1'));

			return array(
				array('provider_id' => 1, 'provider' => 'telegraf', 'class' => 'cpu', 'senders' => 2, 'devices' => 2, 'metrics' => 40, 'fields' => 10, 'graphed' => 40, 'last_observed' => '2026-12-27 10:00:00'),
				array('provider_id' => 1, 'provider' => 'telegraf', 'class' => 'mysql_perf_schema', 'senders' => 1, 'devices' => 1, 'metrics' => 900, 'fields' => 12, 'graphed' => 0, 'last_observed' => '2026-12-27 10:00:00'),
			);
		}),
		array('/SELECT DISTINCT scs\.provider_id, scs\.class, scs\.host_id/', array(
			array('provider_id' => 1, 'class' => 'cpu', 'host_id' => 7),
			array('provider_id' => 1, 'class' => 'cpu', 'host_id' => 8),
			array('provider_id' => 1, 'class' => 'mysql_perf_schema', 'host_id' => 7),
		)),
		array('/FROM stream_device_classes\s+WHERE host_id IN/', array(
			array('host_id' => 7, 'class' => 'cpu', 'enabled' => 1),
			array('host_id' => 8, 'class' => 'cpu', 'enabled' => 0),
			array('host_id' => 7, 'class' => 'mysql_perf_schema', 'enabled' => 0),
		)),
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/did\.value AS class/', array(array('local_data_id' => 11, 'host_id' => 7, 'class' => 'cpu', 'snmp_query_id' => 0, 'snmp_index' => '', 'index_source' => ''))),
		array('/dl\.snmp_query_id > 0/', array(array('local_data_id' => 21, 'host_id' => 7, 'snmp_query_id' => 4, 'snmp_index' => 'db.t1'))),
		array('/FROM stream_rule_classes/', array(array('class' => 'mysql_perf_schema', 'enabled' => 0))),
	);

	$classes = stream_class_overview('1', 'db1');

	expect(array_keys($classes))->toBe(array('1|cpu', '1|mysql_perf_schema'))
		->and(array_intersect_key($classes['1|cpu'], array_flip(array('senders', 'enabled', 'disabled', 'data_sources', 'global'))))->toBe(array('senders' => 2, 'enabled' => 1, 'disabled' => 1, 'data_sources' => 1, 'global' => -1))
		->and(array_intersect_key($classes['1|mysql_perf_schema'], array_flip(array('enabled', 'disabled', 'data_sources', 'global'))))->toBe(array('enabled' => 0, 'disabled' => 1, 'data_sources' => 1, 'global' => 0));
});

it('sets what Devices get for a class they report for the first time, and finds the Devices that report it', function () {
	stream_class_global_set(array('cpu', 'mem', 'cpu', ''), true);

	expect(stream_test_class_writes('/INSERT INTO stream_rule_classes/'))->toBe(array(array(0, 'cpu', 1, 0, 'mem', 1)));

	$GLOBALS['__test_db_calls'] = array();

	stream_class_global_set(array('cpu'), null);

	expect(stream_test_class_writes('/DELETE FROM stream_rule_classes\s+WHERE rule_id = 0/'))->toBe(array(array('cpu')));

	stream_class_global_set(array(), false);
});

it('prunes the classes of deleted Devices and rules, but keeps those set for every Device', function () {
	stream_classes_prune();

	$sql = array_map(fn ($sql) => preg_replace('/\s+/', ' ', $sql), array_column($GLOBALS['__test_db_calls'], 'sql'));

	expect($sql)->toContain('DELETE sdc FROM stream_device_classes AS sdc LEFT JOIN host AS h ON h.id = sdc.host_id WHERE h.id IS NULL')
		->and($sql)->toContain('DELETE src FROM stream_rule_classes AS src LEFT JOIN stream_device_rules AS r ON r.id = src.rule_id WHERE r.id IS NULL AND src.rule_id > 0');
});

it('lists a Device\'s classes with their state, metrics, data sources and graphs', function () {
	stream_cache_set('graph_templates', 'queries', array(), 300);

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT class, enabled, source, changed\s+FROM stream_device_classes/', array(
			array('class' => 'cpu', 'enabled' => 1, 'source' => 'upgrade', 'changed' => '2026-12-27 10:00:00'),
			array('class' => 'kernel_vmstat', 'enabled' => 0, 'source' => 'discovered', 'changed' => '2026-12-27 10:00:00'),
		)),
		array('/GROUP BY class/', array(
			array('class' => 'cpu', 'metrics' => 40, 'last_observed' => '2026-12-27 10:00:00'),
			array('class' => 'smart_device', 'metrics' => 5, 'last_observed' => '2026-12-27 10:00:00'),
		)),
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/did\.value AS class/', array(array('local_data_id' => 11, 'host_id' => 7, 'class' => 'cpu', 'snmp_query_id' => 0, 'snmp_index' => '', 'index_source' => ''))),
		array('/FROM graph_templates_item AS gti/', array(array('local_graph_id' => 41, 'local_data_id' => 11), array('local_graph_id' => 42, 'local_data_id' => 11))),
	);

	$classes = stream_device_class_rows(7);

	expect(array_keys($classes))->toBe(array('cpu', 'kernel_vmstat', 'smart_device'))
		->and(array_intersect_key($classes['cpu'], array_flip(array('enabled', 'metrics', 'data_sources', 'graphs'))))->toBe(array('enabled' => 1, 'metrics' => 40, 'data_sources' => 1, 'graphs' => 2))
		->and($classes['kernel_vmstat']['enabled'])->toBe(0)
		// Reported, but not recorded yet: the next Stream poller cycle Enables or Disables it
		->and($classes['smart_device']['enabled'])->toBe(-1)
		->and(stream_graphs_of_data_sources(array(11, 0)))->toBe(array(array('local_graph_id' => 41, 'local_data_id' => 11), array('local_graph_id' => 42, 'local_data_id' => 11)))
		->and(stream_graphs_of_data_sources(array()))->toBe(array());
});

it('keeps each sender\'s tags from its batch, merged over its values, for Device Rules', function () {
	$senders = stream_sender_tags(array(
		array('provider_id' => 1, 'host' => 'db1', 'tags' => '{"site":"nyc","cpu":"cpu0"}'),
		array('provider_id' => 1, 'host' => 'db1', 'tags' => '{"site":"nyc","cpu":"cpu0"}'),
		array('provider_id' => 1, 'host' => 'db1', 'tags' => '{"site":"nyc","device":"sda"}'),
		array('provider_id' => 2, 'host' => 'plug', 'tags' => ''),
		array('provider_id' => 2, 'host' => 'web', 'tags' => 'not json'),
	));

	expect($senders)->toBe(array('1|db1' => array('site' => 'nyc', 'cpu' => 'cpu0', 'device' => 'sda')))
		->and(stream_sender_tags())->toBe($senders);

	$GLOBALS['__test_columns'] = array('stream_hosts.tags' => true);

	expect(stream_sender_tags_sql('sh'))->toStartWith('IFNULL(sh.tags, (SELECT sml.tags');

	expect(stream_hosts_tags_backfill())->toBe(1)
		->and(stream_test_class_writes('/UPDATE stream_hosts AS sh\s+SET sh\.tags = IFNULL/'))->toHaveCount(1)
		->and(end($GLOBALS['__test_db_calls'])['sql'])->toContain('WHERE sh.tags IS NULL');

	stream_cache_reset();
	$GLOBALS['__test_columns']  = array();
	$GLOBALS['__test_db_calls'] = array();

	expect(stream_sender_tags_sql('sh'))->toStartWith('(SELECT sml.tags')
		->and(stream_hosts_tags_backfill())->toBe(0)
		->and($GLOBALS['__test_db_calls'])->toBe(array());
});
it('locks Devices in id order, again for a holder, and frees them when the last holder lets go', function () {
	$held = stream_device_lock(array(7, 3, 7, 0));

	expect($held)->toBe(array(3, 7))
		->and(stream_device_lock(array(7)))->toBe(array(7))
		->and($GLOBALS['stream_device_locks'])->toBe(array(3 => 1, 7 => 2));

	stream_device_unlock(array(7));

	expect($GLOBALS['stream_device_locks'])->toBe(array(3 => 1, 7 => 1));

	stream_device_unlock($held);
	stream_device_unlock(array(5));

	$locks = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains((string) $call['sql'], '_LOCK(')));

	expect($GLOBALS['stream_device_locks'] ?? array())->toBe(array())
		->and(array_column($locks, 'params'))->toBe(array(array('cacti_stream_graphs_3'), array('cacti_stream_graphs_7'), array('cacti_stream_graphs_3'), array('cacti_stream_graphs_7')));
});

it('changes no classes and removes nothing on a Device whose graphs are being created', function () {
	$GLOBALS['__test_config']    = array('stream_schema_version' => STREAM_CLASSES_VERSION);
	$GLOBALS['__test_db_routes'] = array(
		array('/GET_LOCK/', 0),
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/SELECT dl\.id, dl\.host_id, dl\.snmp_query_id/', array(array('id' => 11, 'host_id' => 7, 'snmp_query_id' => 0, 'snmp_index' => ''))),
	);

	expect(stream_classes_set(7, array('cpu'), false))->toBe(array('classes' => 0, 'graphs' => 0, 'data_sources' => 0, 'queries' => 0, 'indexes' => 0))
		->and(stream_remove_data_sources(array(11), true))->toBe(array('graphs' => 0, 'data_sources' => 0, 'queries' => 0, 'indexes' => 0))
		->and(stream_test_class_writes('/stream_device_classes|stream_graphs|stream_data_source_status/'))->toBe(array())
		->and($GLOBALS['__flow_calls']['api_data_source_remove_multi'] ?? array())->toBe(array());
});

it('allows a disabled Device the display setting hides, and no Device policy denies', function (bool $core_ignores_setting) {
	$session  = $_SESSION ?? null;
	$_SESSION = array('sess_user_id' => 3);

	// 7 is enabled, 8 enabled and denied, 9 disabled, 10 disabled and denied
	stream_test_device_access(array(8, 10), array(9, 10), $core_ignores_setting);

	expect(stream_allowed_hosts(array(7, 8, 9, 10)))->toBe(array(7, 9));

	$_SESSION = array();

	expect(stream_allowed_hosts(array(7, 8, 9, 10)))->toBe(array(7, 8, 9, 10));

	$_SESSION = $session;
})->with(array('Cacti 1.2' => true, 'develop' => false));

it('changes only the Devices the user may see', function () {
	if (!function_exists('is_device_allowed')) {
		function is_device_allowed($host_id, $user = 0) {
			return !in_array((int) $host_id, $GLOBALS['__test_denied_devices'] ?? array(), true);
		}
	}

	$session = $_SESSION ?? null;

	$GLOBALS['__test_denied_devices'] = array(8);
	$_SESSION                         = array('sess_user_id' => 3);

	expect(stream_allowed_hosts(array(7, '8', 9, 7)))->toBe(array(7, 9));

	// The poller runs as no user, and may change every Device
	$_SESSION = array();

	expect(stream_allowed_hosts(array(7, 8)))->toBe(array(7, 8));

	$_SESSION = $session;

	unset($GLOBALS['__test_denied_devices']);
});
it('purges, now, the latest values of the metrics a sender stopped sending, and refreshes its counts', function () {
	$GLOBALS['__test_config']    = array('stream_down_timeout' => 600, 'stream_metrics_retention' => 86400);
	$GLOBALS['__test_db_routes'] = array(
		// The Device has no timeout of its own, so the Stream setting applies
		array('/SELECT IFNULL\(h\.stream_timeout, 0\)/', 0),
		array('/SELECT COUNT\(\*\)\s+FROM stream_metrics_last\s+WHERE provider_id = \?/', function ($sql, $params) {
			expect($params)->toBe(array(1, 'vmhost5', 600));

			return 79070;
		}),
		array('/SELECT COUNT\(\*\)\s+FROM stream_metrics_last\s+WHERE last_observed/', 12),
	);

	expect(stream_sender_stale_timeout(1, 'vmhost5'))->toBe(600)
		->and(stream_sender_stale_count(1, 'vmhost5'))->toBe(79070)
		->and(stream_metrics_last_purge_count())->toBe(12);

	// Two full chunks, then the rest
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_cacti_log']        = array();
	$GLOBALS['__test_db_affected_rows'] = array(2, 2, 1);

	expect(stream_sender_purge(1, 'vmhost5', 2))->toBe(5)
		->and(stream_test_class_writes('/DELETE FROM stream_metrics_last/'))->toHaveCount(3)
		->and(stream_test_class_writes('/UPDATE stream_hosts AS sh\s+SET sh\.records/'))->toBe(array(array(1, 'vmhost5')));

	// Nothing stopped: nothing to refresh
	$GLOBALS['__test_db_calls']         = array();
	$GLOBALS['__test_db_affected_rows'] = 0;

	expect(stream_sender_purge(1, 'vmhost5'))->toBe(0)
		->and(stream_test_class_writes('/UPDATE stream_hosts/'))->toBe(array());
});
it('keeps bulk actions within the classes each Device reports', function () {
	$GLOBALS['__test_db_routes'] = [
		['/SELECT host_id, class\s+FROM stream_device_classes/', [
			['host_id' => '7', 'class' => 'cpu'],
			['host_id' => '9', 'class' => 'disk'],
		]],
	];

	expect(stream_classes_by_host(['cpu', 'disk']))->toBe([7 => ['cpu'], 9 => ['disk']])
		->and(stream_classes_by_host([]))->toBe([]);
});

it('keeps graphs and clears stale class decisions after a partial disable write', function () {
	$GLOBALS['__test_config']['stream_schema_version'] = STREAM_CLASSES_VERSION;
	$GLOBALS['__test_db_routes'] = [
		['/FROM data_input WHERE hash IN/', [['id' => 5]]],
		['/did\.value AS class/', [['local_data_id' => 11, 'host_id' => 7, 'class' => 'disk']]],
		['/WHERE dl\.id IN/', [['id' => 11, 'host_id' => 7, 'snmp_query_id' => 0, 'snmp_index' => '']]],
		['/FROM stream_device_classes\s+WHERE host_id/', [['class' => 'cpu']]],
	];

	stream_cache_set('classes', '7', [], 60);

	// The bulk write and the retry of disk fail. Only cpu was saved.
	$GLOBALS['__test_db_execute_result'] = fn ($sql, $params) => !str_contains($sql, 'INSERT INTO stream_device_classes') || !in_array('disk', $params, true);
	$result = stream_classes_set(7, ['cpu', 'disk'], false);

	expect($result['classes'])->toBe(0)
		->and(stream_test_class_writes('/INSERT INTO stream_device_classes/'))->toHaveCount(3)
		->and($GLOBALS['__flow_calls']['api_data_source_remove_multi'] ?? [])->toBe([])
		->and($GLOBALS['__flow_calls']['api_graph_remove_multi'] ?? [])->toBe([])
		->and(stream_classes_disabled(7))->toBe(['cpu' => true])
		->and($GLOBALS['stream_device_locks'] ?? [])->toBe([]);
});

it('retries class seeding after a failed write', function () {
	$GLOBALS['__test_db_routes'] = [
		['/SELECT DISTINCT host_id, class\s+FROM stream_metrics_last/', [['host_id' => 7, 'class' => 'cpu']]],
	];
	$GLOBALS['__test_db_execute_result'] = false;

	expect(stream_classes_seed())->toBe(0)
		->and($GLOBALS['__test_config']['stream_classes_seeded'] ?? null)->toBeNull();

	$GLOBALS['__test_db_execute_result'] = true;

	expect(stream_classes_seed())->toBe(1)
		->and(stream_classes_seed())->toBe(0);
});

it('keeps data sources that resume reporting or move while waiting for a Device lock', function () {
	$GLOBALS['__test_db_routes'] = [
		['/FROM data_input WHERE hash IN/', [['id' => 5]]],
		['/SELECT dl\.id, dl\.host_id, dl\.snmp_query_id/', [
			['id' => 11, 'host_id' => 7, 'snmp_query_id' => 0, 'snmp_index' => ''],
			['id' => 12, 'host_id' => 7, 'snmp_query_id' => 0, 'snmp_index' => ''],
			['id' => 13, 'host_id' => 7, 'snmp_query_id' => 0, 'snmp_index' => ''],
		]],
		['/LEFT JOIN stream_data_source_status AS s/', function ($sql, $params) {
			expect($GLOBALS['stream_device_locks'])->toBe([7 => 1])
				->and($params)->toBe([11, 12, 13]);

			// Source 11 is receiving again and 12 now belongs to a different Device.
			return [['id' => 12, 'host_id' => 9], ['id' => 13, 'host_id' => 7]];
		}],
	];

	$result = stream_remove_data_sources([11, 12, 13], false, true);

	expect($result['data_sources'])->toBe(1)
		->and($GLOBALS['__flow_calls']['api_data_source_remove_multi'])->toBe([[[13]]])
		->and($GLOBALS['stream_device_locks'] ?? [])->toBe([]);
});

it('reports a failed change or reset of the defaults for new Devices', function () {
	$GLOBALS['__test_db_execute_result'] = false;

	expect(stream_class_global_set(['cpu'], true))->toBeFalse()
		->and(stream_class_global_set(['cpu'], null))->toBeFalse();
});

it('reports an incomplete enable when graph creation cannot be reset', function () {
	$GLOBALS['__test_db_execute_result'] = fn ($sql) => !str_contains($sql, 'UPDATE stream_metrics_last');

	expect(stream_classes_set(7, ['cpu'], true)['classes'])->toBe(0)
		->and(stream_test_class_writes('/UPDATE stream_metrics_last/'))->toBe([[7, 'cpu']])
		->and($GLOBALS['stream_device_locks'] ?? [])->toBe([]);
});
