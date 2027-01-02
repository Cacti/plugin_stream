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
 * Unit coverage for the parts of a Device: what is Stream and what is
 * polled, and removing the Stream part, the polled part or the whole Device
 * of an SNMP polled router that a sender also feeds.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	// stream_require_device_libraries() loads these empty files
	$libraries = sys_get_temp_dir() . '/stream-parts-lib-' . getmypid();

	@mkdir($libraries);

	foreach (array('api_device', 'api_automation', 'api_data_source', 'api_graph', 'api_tree', 'data_query',
		'html_tree', 'ping', 'poller', 'reports', 'snmp', 'template', 'utility') as $library) {
		file_put_contents("$libraries/$library.php", '<?php');
	}

	$GLOBALS['config']['library_path'] = $libraries;
});

// The same recording stubs as stream_database_flow_test.php, so either file may define them first
if (!defined('AVAIL_SNMP')) {
	define('AVAIL_SNMP', 2);
}

foreach (array('api_graph_remove_multi', 'api_data_source_remove_multi', 'api_device_dq_remove', 'api_device_remove_multi', 'api_device_cache_crc_update', 'api_device_replicate_out', 'remote_poller_up', 'get_data_query_array') as $function) {
	if (!function_exists($function)) {
		eval("function $function(...\$args) { \$GLOBALS['__flow_calls']['$function'][] = \$args; return \$GLOBALS['__flow_returns']['$function'] ?? null; }");
	}
}

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['__flow_calls']     = array();
	$GLOBALS['__flow_returns']   = array();
	$GLOBALS['__test_cacti_log'] = array();
});

/**
 * A polled router, Device 12 on Data Collector 2, that sender r1 feeds: two
 * Stream data sources graphed by graph 41 of Stream Graph Template 7 and
 * listed by Stream Data Query 4, and an SNMP data source graphed by graph 42
 * and listed by SNMP Data Query 9.
 *
 * @param int $method The Device's availability method.
 *
 * @return array The routes.
 */
function stream_test_parts_routes(int $method): array {
	return array(
		array('/FROM host\s+WHERE id = \?\s+AND deleted/', array('id' => 12, 'description' => 'Router <1>', 'hostname' => 'r1.example.com', 'availability_method' => $method, 'poller_id' => 2)),
		array('/FROM data_input WHERE hash IN/', array(array('id' => 5))),
		array('/data_input_id NOT IN \(5\)/', array(array('id' => 31))),
		array('/WHERE dl\.host_id = \?\s+AND dtd\.data_input_id IN \(5\)/', array(array('id' => 21), array('id' => 22))),
		array('/SELECT DISTINCT gti\.graph_template_id/', array(array('graph_template_id' => 7))),
		// Graph 41 shows the Stream data sources; the polled one has no graph
		array('/FROM graph_templates_item AS gti/', function ($sql) {
			return strpos($sql, 'IN (21, 22)') !== false ? array(array('local_graph_id' => 41)) : array();
		}),
		array('/FROM graph_local\s+WHERE host_id = \?/', array(array('id' => 41), array('id' => 42))),
		array('/FROM host_snmp_query AS hsq/', array(
			array('snmp_query_id' => 4, 'type_id' => DATA_INPUT_TYPE_STREAM_QUERY),
			array('snmp_query_id' => 9, 'type_id' => 3),
		)),
		array('/FROM stream_hosts\s+WHERE host_id = \?\s+UNION/', array(array('host' => 'r1'))),
		array('/FROM host_snmp_query WHERE host_id/', 1),
	);
}

/**
 * The SQL of the recorded statements that match a pattern.
 */
function stream_test_parts_writes(string $pattern): array {
	$found = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (in_array($call['fn'], array('db_execute', 'db_execute_prepared'), true) && preg_match($pattern, $call['sql'])) {
			$found[] = array(preg_replace('/\s+/', ' ', $call['sql']), $call['params']);
		}
	}

	return $found;
}

it('splits a polled Device fed by a sender into its Stream and polled parts', function () {
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_SNMP);

	$parts = stream_device_parts(12);

	expect($parts['stream'])->toBeFalse()
		->and($parts['senders'])->toBe(array('r1'))
		->and($parts['parts']['stream'])->toBe(array('data_sources' => array(21, 22), 'graphs' => array(41), 'queries' => array(4)))
		->and($parts['parts']['polled'])->toBe(array('data_sources' => array(31), 'graphs' => array(42), 'queries' => array(9)))
		->and($parts['mixed'])->toBe(array())
		->and(stream_graph_template_ids())->toBe(array(7));

	// A graph showing Stream and polled data is in both parts, so removing either does not leave it broken
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_SNMP);

	array_unshift($GLOBALS['__test_db_routes'], array('/FROM graph_templates_item AS gti/', array(array('local_graph_id' => 41))));

	$parts = stream_device_parts(12);

	expect($parts['mixed'])->toBe(array(41))
		->and($parts['parts']['stream']['graphs'])->toBe(array(41))
		->and($parts['parts']['polled']['graphs'])->toBe(array(42, 41));

	$GLOBALS['__test_db_routes'] = array();

	expect(stream_device_parts(99))->toBe(array());
});

it('leaves a Device whose graphs are being created as it is', function () {
	$GLOBALS['__test_db_routes'] = array_merge(array(array('/GET_LOCK/', 0)), stream_test_parts_routes(AVAIL_SNMP));

	expect(stream_device_remove_polled(12))->toBeNull()
		->and(stream_device_remove_stream(12))->toBeNull()
		->and(stream_device_delete(12))->toBeFalse()
		->and($GLOBALS['__flow_calls']['api_graph_remove_multi'] ?? array())->toBe(array())
		->and($GLOBALS['__flow_calls']['api_device_remove_multi'] ?? array())->toBe(array());
});

it('removes the Stream part of a polled Device and detaches its sender, and keeps the polled part', function () {
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_SNMP);
	$GLOBALS['__test_columns']   = array('host.stream_availability' => true, 'host.stream_state' => true, 'host.stream_state_time' => true);

	$removed = stream_device_remove_stream(12);

	expect($removed['queries'])->toBe(1)
		->and($GLOBALS['__flow_calls']['api_device_dq_remove'])->toBe(array(array(12, 4)))
		->and($GLOBALS['__flow_calls']['api_device_remove_multi'] ?? array())->toBe(array());

	expect(stream_test_parts_writes('/DELETE FROM host_graph/'))->toBe(array(array('DELETE FROM host_graph WHERE host_id = ? AND graph_template_id IN (7)', array(12))))
		->and(stream_test_parts_writes('/INSERT INTO stream_host_links/')[0][1])->toBe(array('r1'))
		->and(stream_test_parts_writes('/UPDATE host SET stream_availability = \?/')[0][1])->toBe(array(STREAM_AVAIL_NONE, 12))
		->and(stream_test_parts_writes('/DELETE FROM stream_device_classes WHERE host_id = \?/')[0][1])->toBe(array(12))
		->and(stream_test_parts_writes('/DELETE FROM stream_graphs WHERE host_id = \?/')[0][1])->toBe(array(12));

	// A Stream Device has no polled part to keep, so it is deleted instead
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_STREAM);
	$GLOBALS['__test_db_calls']  = array();

	expect(stream_device_remove_stream(12))->toBe(array('graphs' => 0, 'data_sources' => 0, 'queries' => 0))
		->and(stream_test_parts_writes('/stream_host_links/'))->toBe(array());
});

it('removes the polled part of a Device its sender feeds, which becomes a Stream Device', function () {
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_SNMP);

	expect(stream_device_remove_polled(12))->toBe(array('graphs' => 1, 'data_sources' => 1, 'queries' => 1))
		->and($GLOBALS['__flow_calls']['api_graph_remove_multi'])->toBe(array(array(array(42))))
		->and($GLOBALS['__flow_calls']['api_data_source_remove_multi'])->toBe(array(array(array(31))))
		->and($GLOBALS['__flow_calls']['api_device_dq_remove'])->toBe(array(array(12, 9)))
		->and($GLOBALS['__flow_calls']['api_device_cache_crc_update'])->toBe(array(array(2)));

	expect(stream_test_parts_writes('/DELETE FROM host_graph/'))->toBe(array(array('DELETE FROM host_graph WHERE host_id = ? AND graph_template_id NOT IN (7)', array(12))))
		->and(stream_test_parts_writes('/UPDATE host\s+SET availability_method = \?/')[0][1])->toBe(array(AVAIL_STREAM, 12));

	// Without a sender the Device would have nothing left to feed it
	$routes = stream_test_parts_routes(AVAIL_SNMP);
	$routes[8] = array('/FROM stream_hosts\s+WHERE host_id = \?\s+UNION/', array());

	$GLOBALS['__test_db_routes'] = $routes;
	$GLOBALS['__flow_calls']     = array();

	expect(stream_device_remove_polled(12))->toBe(array('graphs' => 0, 'data_sources' => 0, 'queries' => 0))
		->and($GLOBALS['__flow_calls'])->toBe(array());
});

it('copies a Device whose polled part was removed to its remote Data Collector when that is up', function (int $poller_id, bool $up, array $crc, array $replicated) {
	$routes = stream_test_parts_routes(AVAIL_SNMP);
	$routes[0][1]['poller_id'] = $poller_id;

	$GLOBALS['__test_db_routes'] = $routes;
	$GLOBALS['__flow_returns']['remote_poller_up'] = $up;

	stream_device_remove_polled(12);

	expect($GLOBALS['__flow_calls']['api_device_cache_crc_update'] ?? array())->toBe($crc)
		->and($GLOBALS['__flow_calls']['api_device_replicate_out'] ?? array())->toBe($replicated);
})->with(array(
	'remote collector up'   => array(2, true, array(array(2)), array(array(12, 2))),
	'remote collector down' => array(2, false, array(array(2)), array()),
	'main server'           => array(1, true, array(), array()),
));

it('deletes a Device and forgets what Stream recorded about it, so its sender looks its Device up again', function () {
	$GLOBALS['__test_db_routes'] = stream_test_parts_routes(AVAIL_STREAM);

	stream_cache_set('host', 'r1', 12, 300);

	expect(stream_device_delete(12))->toBeTrue()
		->and($GLOBALS['__flow_calls']['api_device_remove_multi'])->toBe(array(array(array(12))))
		->and(stream_test_parts_writes('/DELETE FROM stream_host_links WHERE host_id = \?/')[0][1])->toBe(array(12))
		->and(stream_test_parts_writes('/UPDATE stream_metrics_last SET host_id = 0 WHERE host_id = \?/')[0][1])->toBe(array(12));

	stream_cache_fetch('host', 'r1', $found);

	expect($found)->toBeFalse();

	$GLOBALS['__test_db_routes'] = array();

	expect(stream_device_delete(99))->toBeFalse();
});
