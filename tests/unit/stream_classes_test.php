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

it('records a class first seen on a Device as the Device Rule matching its sender says, else as the New Classes setting says', function () {
	foreach (array('disabled' => 0, 'enabled' => 1) as $setting => $default) {
		stream_test_reset_db();

		$GLOBALS['__test_config']    = array('stream_class_default' => $setting, 'stream_schema_version' => STREAM_CLASSES_VERSION);
		$GLOBALS['__test_db_routes'] = array(
			array('/LEFT JOIN stream_device_classes AS sdc/', array(
				array('host_id' => 7, 'class' => 'cpu'),
				array('host_id' => 7, 'class' => 'mysql_perf_schema'),
				array('host_id' => 7, 'class' => 'mem'),
				array('host_id' => 8, 'class' => 'cpu'),
			)),
			// Device 7's sender matches rule 3; Device 8 has no sender a rule matches
			array('/FROM stream_hosts AS sh/', function ($sql, $params) {
				return $params[0] == 7 ? array('provider_id' => 1, 'host' => 'db1', 'address' => '', 'tags' => '') : array();
			}),
			array('/FROM stream_device_rules/', array(array('id' => 3, 'enabled' => 'on', 'provider' => '', 'host_match_type' => STREAM_RULE_HOST_ANY, 'host_match' => '', 'address_match' => '', 'tag_name' => '', 'tag_match' => ''))),
			array('/FROM stream_rule_classes/', array(array('class' => 'cpu', 'enabled' => 1), array('class' => 'mysql_perf_schema', 'enabled' => 0))),
		);

		expect(stream_classes_discover())->toBe(4);

		expect(stream_test_class_writes('/INSERT IGNORE INTO stream_device_classes/'))->toBe(array(array(
			7, 'cpu', 1, 'rule',
			7, 'mysql_perf_schema', 0, 'rule',
			7, 'mem', $default, 'discovered',
			8, 'cpu', $default, 'discovered',
		)));
	}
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
