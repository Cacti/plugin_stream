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
 * The Stream Device Templates in templates/cacti_host_template_*.xml, their
 * Stream data query files in resource/stream_queries, the catalogue and the
 * example payloads in tests/fixtures must agree: every data source a template
 * stores is catalogued, the example data of each provider fills every one of
 * them, and the data queries find the instances the examples report.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/data_query.php';

	// The examples carry the time they were captured
	stream_sample_window(false);
});

afterAll(function () {
	stream_sample_window(true);
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();

	stream_test_set_db_fetch_cell_prepared_return('');
});

const STREAM_TEST_FIELD_PROVIDER = '01a0c1355832025db582d4d096bbd4e0';
const STREAM_TEST_FIELD_CLASS    = '1d85beeb34e5329ca28ce150666e72ad';
const STREAM_TEST_STREAM_DATA    = '7ed649bfa9cd627d7482b7700e88db53';

/**
 * The Device Template files, one per Device Template as Cacti exports them.
 */
function stream_test_template_files(): array {
	return glob(__DIR__ . '/../../templates/cacti_host_template_*.xml');
}

/**
 * The objects of the template files, keyed by type code and hash.  Objects
 * that several Device Templates share appear in each of their files.
 */
function stream_test_templates(): array {
	static $objects = null;

	if ($objects === null) {
		$objects = array();

		foreach (stream_test_template_files() as $file) {
			foreach (simplexml_load_file($file)->children() as $tag => $node) {
				$objects[substr($tag, 5, 2)][substr($tag, 11)] = $node;
			}
		}
	}

	return $objects;
}

/**
 * All the template files as one string.
 */
function stream_test_template_xml(): string {
	return implode("\n", array_map('file_get_contents', stream_test_template_files()));
}

/**
 * The Stream Data templates as provider, class and data source names.
 */
function stream_test_data_templates(): array {
	$templates = array();

	foreach (stream_test_templates()['01'] as $hash => $node) {
		if (substr((string) $node->ds->data_input_id, 11) !== STREAM_TEST_STREAM_DATA) {
			continue;
		}

		$values = array();

		foreach ($node->data->children() as $item) {
			$values[substr((string) $item->data_input_field_id, 11)] = (string) $item->value;
		}

		$names = array();

		foreach ($node->items->children() as $item) {
			$names[] = (string) $item->data_source_name;
		}

		$templates[(string) $node->name] = array(
			'provider' => $values[STREAM_TEST_FIELD_PROVIDER],
			'class'    => $values[STREAM_TEST_FIELD_CLASS],
			'names'    => $names,
		);
	}

	return $templates;
}

/**
 * The Stream data queries as their XML file's <stream> block and fields.
 */
function stream_test_data_queries(): array {
	$queries = array();

	foreach (stream_test_templates()['04'] as $hash => $node) {
		$file     = __DIR__ . '/../../resource/stream_queries/' . basename((string) $node->xml_path);
		$resource = simplexml_load_file($file);
		$mapped   = array();

		foreach ($node->graphs->children() as $graph) {
			foreach ($graph->rrd->children() as $item) {
				$mapped[] = (string) $item->snmp_field_name;
			}
		}

		$fields = array();

		foreach ($resource->fields->children() as $key => $field) {
			$fields[$key] = array('direction' => (string) $field->direction, 'query_name' => (string) $field->query_name);
		}

		$queries[(string) $node->name] = array(
			'stream' => json_decode(json_encode($resource->stream), true),
			'fields' => $fields,
			'mapped' => array_values(array_unique($mapped)),
		);
	}

	return $queries;
}

/**
 * The catalogue field of a class with the given data source name.
 */
function stream_test_field_by_ds_name(string $provider, string $class, string $ds_name): array {
	foreach (stream_catalogue_class($provider, $class)['fields'] ?? array() as $field) {
		if ($field['ds_name'] === $ds_name) {
			return $field;
		}
	}

	return array();
}

/**
 * The rows the receivers stored in stream_metrics_last.
 */
function stream_test_mapping_rows(): array {
	$columns = array('provider_id', 'receiver_id', 'host', 'host_id', 'interval_time', 'dstype', 'field', 'class', 'class_index', 'value', 'tags', 'last_observed');
	$rows    = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0) {
			foreach (array_chunk($call['params'], count($columns)) as $values) {
				$rows[] = array_combine($columns, $values);
			}
		}
	}

	return $rows;
}

/**
 * The fields stored per class.
 */
function stream_test_stored_fields(array $rows): array {
	$fields = array();

	foreach ($rows as $row) {
		$fields[$row['class']][$row['field']] = true;
	}

	return $fields;
}

it('ships seventeen Device Templates with Device Classes and the 1.2.32 hash version', function () {
	$devices = array();

	foreach (stream_test_templates()['02'] as $hash => $node) {
		$devices[(string) $node->name] = (string) $node->class;
	}

	ksort($devices);

	expect($devices)->toEqualCanonicalizing(array(
		'Telegraf Linux Host'         => 'linux',
		'Telegraf MariaDB/MySQL Server' => 'database',
		'collectd Linux Host'         => 'linux',
		'OpenTelemetry Host'          => 'linux',
		'Telegraf Windows Host'       => 'windows',
		'StatsD Application'          => 'application',
		'Telegraf StatsD Application' => 'application',
		'Tasmota Device'              => 'power',
		'Shelly Gen2+ Device'         => 'power',
		'Shelly Gen1 Device'          => 'power',
		'Zigbee2MQTT Device'          => 'facilities',
		'ESPHome Node'                => 'facilities',
		'Sparkplug B Device'          => 'general',
		'Cisco IOS XE Telemetry Device' => 'switch',
		'Cisco IOS XR Telemetry Router' => 'router',
		'Cisco NX-OS Telemetry Switch'  => 'switch',
		'OpenConfig gNMI Device'        => 'router',
	));

	$xml = stream_test_template_xml();

	preg_match_all('/<hash_[0-9]{2}([0-9]{4})[0-9a-f]{32}>/', $xml, $versions);

	expect(array_unique($versions[1]))->toBe(array('0103'));
});

it('ships one file per Device Template, named and self contained as Cacti exports it', function () {
	$files = array();

	foreach (stream_test_template_files() as $file) {
		$xml   = simplexml_load_file($file);
		$hosts = array();
		$have  = array();

		foreach ($xml->children() as $tag => $node) {
			$have[substr($tag, 5)] = true;

			if (substr($tag, 5, 2) == '02') {
				$hosts[] = (string) $node->name;
			}
		}

		expect($hosts)->toHaveCount(1);

		$files[basename($file)] = $hosts[0];

		// Every hash the file refers to is defined in the same file, at the top or inside an object
		preg_match_all('/<hash_([0-9]{2}[0-9]{4}[0-9a-f]{32})>/', file_get_contents($file), $defined);

		$have += array_fill_keys($defined[1], true);

		preg_match_all('/>hash_([0-9]{2}[0-9]{4}[0-9a-f]{32})</', file_get_contents($file), $refs);

		foreach (array_unique($refs[1]) as $ref) {
			expect($have)->toHaveKey($ref, basename($file) . " refers to hash_$ref without defining it");
		}
	}

	expect($files)->toBe(array(
		'cacti_host_template_cisco_ios_xe_telemetry_device.xml' => 'Cisco IOS XE Telemetry Device',
		'cacti_host_template_cisco_ios_xr_telemetry_router.xml' => 'Cisco IOS XR Telemetry Router',
		'cacti_host_template_cisco_nx-os_telemetry_switch.xml'  => 'Cisco NX-OS Telemetry Switch',
		'cacti_host_template_collectd_linux_host.xml'          => 'collectd Linux Host',
		'cacti_host_template_esphome_node.xml'                 => 'ESPHome Node',
		'cacti_host_template_openconfig_gnmi_device.xml'       => 'OpenConfig gNMI Device',
		'cacti_host_template_opentelemetry_host.xml'           => 'OpenTelemetry Host',
		'cacti_host_template_shelly_gen1_device.xml'           => 'Shelly Gen1 Device',
		'cacti_host_template_shelly_gen2_device.xml'           => 'Shelly Gen2+ Device',
		'cacti_host_template_sparkplug_b_device.xml'           => 'Sparkplug B Device',
		'cacti_host_template_statsd_application.xml'           => 'StatsD Application',
		'cacti_host_template_tasmota_device.xml'               => 'Tasmota Device',
		'cacti_host_template_telegraf_linux_host.xml'          => 'Telegraf Linux Host',
		'cacti_host_template_telegraf_mariadbmysql_server.xml' => 'Telegraf MariaDB/MySQL Server',
		'cacti_host_template_telegraf_statsd_application.xml'  => 'Telegraf StatsD Application',
		'cacti_host_template_telegraf_windows_host.xml'        => 'Telegraf Windows Host',
		'cacti_host_template_zigbee2mqtt_device.xml'           => 'Zigbee2MQTT Device',
	));
});

it('formats each graph legend for what its values mean', function () {
	$objects = stream_test_templates();
	$formats = array();
	$graphs  = array();

	foreach ($objects['00'] as $graph) {
		$label = (string) $graph->graph->vertical_label;

		foreach ($graph->items->children() as $item) {
			if ((string) $item->graph_type_id === '9') {
				$text = (string) $objects['06'][substr((string) $item->gprint_id, 11)]->gprint_text;

				$formats[$label][$text]               = true;
				$graphs[(string) $graph->name][$text] = true;
			}
		}
	}

	expect(array_keys($formats['percent']))->toBe(array('%8.2lf %%'))
		->and(array_keys($formats['sectors']))->toBe(array('%8.0lf'))
		->and(array_keys($formats['degrees']))->toBe(array('%8.2lf'))
		->and(array_keys($formats['bytes per second']))->toBe(array('%8.2lf %s'))
		// Threads created per second beside cached threads keeps its SI prefix rather than rounding to 0
		->and(array_keys($formats['threads']))->toEqualCanonicalizing(array('%8.0lf', '%8.2lf %s'))
		// A heartbeat period of 0.25 seconds keeps its decimals beside the replica's counts
		->and(array_keys($graphs['Telegraf - MySQL Replica State']))->toEqualCanonicalizing(array('%8.0lf', '%8.2lf'));
});

it('stores only catalogued data sources in every Stream Data template', function () {
	$templates = stream_test_data_templates();

	expect($templates)->not->toBe(array());

	foreach ($templates as $name => $template) {
		foreach ($template['names'] as $ds_name) {
			expect(stream_test_field_by_ds_name($template['provider'], $template['class'], $ds_name))
				->not->toBe(array(), "$name stores $ds_name, which {$template['provider']} {$template['class']} does not catalogue");
		}
	}
});

it('names a resource file with catalogued fields for every Stream data query', function () {
	$queries = stream_test_data_queries();

	expect($queries)->toHaveCount(170);

	foreach ($queries as $name => $query) {
		$class = $query['stream']['catalogue_class'] ?? $query['stream']['class'];

		// Metrics named by their users have one value each, which no catalogue can list
		if (($query['stream']['index_source'] ?? '') == 'field') {
			expect(array_column(array_filter($query['fields'], function ($field) {
				return $field['direction'] == 'output';
			}), 'query_name'))->toBe(array('value'), "$name stores one value per metric");

			continue;
		}

		foreach ($query['fields'] as $key => $field) {
			if ($field['direction'] == 'output') {
				expect(stream_catalogue_field($query['stream']['catalogue'], $class, $field['query_name']))
					->not->toBe(array(), "$name field {$field['query_name']} is not catalogued");
			}
		}

		foreach ($query['mapped'] as $key) {
			expect($query['fields'])->toHaveKey($key);
		}
	}
});

it('fills every Telegraf data source from the Telegraf examples', function () {
	foreach (array('telegraf_linux_host.json', 'telegraf_windows_host.json', 'telegraf_apps.json') as $fixture) {
		$payload = file_get_contents(__DIR__ . '/../fixtures/' . $fixture);

		process_telegraf($payload, '198.51.100.1', 2, 1);
	}

	$rows   = stream_test_mapping_rows();
	$stored = stream_test_stored_fields($rows);

	foreach (stream_test_data_templates() as $name => $template) {
		if ($template['provider'] != 'telegraf') {
			continue;
		}

		foreach ($template['names'] as $ds_name) {
			$field = stream_test_field_by_ds_name('telegraf', $template['class'], $ds_name)['field'];

			expect($stored[$template['class']] ?? array())->toHaveKey($field);
		}
	}

	$indexes = array();

	foreach (stream_test_data_queries() as $name => $query) {
		if (($query['stream']['catalogue'] ?? '') != 'telegraf') {
			continue;
		}

		$class = $query['stream']['class'];

		foreach ($query['fields'] as $field) {
			if ($field['direction'] == 'output') {
				expect($stored[$class] ?? array())->toHaveKey($field['query_name']);
			}
		}

		$indexes[$name] = stream_select_data_query_indexes(array_filter($rows, function ($row) use ($class) {
			return $row['class'] == $class;
		}), $query['stream']);
	}

	ksort($indexes);

	expect($indexes)->toEqualCanonicalizing(array(
		'Telegraf - CPU'                       => array('cpu-total', 'cpu0', 'cpu1', 'cpu2', 'cpu3'),
		'Telegraf - Disk Space'                => array('/', '/dev', '/home', '/mnt', '/net'),
		'Telegraf - Disk I/O'                  => array('centos/var_log', 'sda', 'sda1'),
		'Telegraf - Interface'                 => array('eth0'),
		'Telegraf - SMART Drive Health'        => array('nvme0', 'sda', 'sdb'),
		'Telegraf - SMART NVMe Health Log'     => array('nvme0'),
		'Telegraf - SMART SATA Drive Errors'   => array('sda', 'sdb'),
		'Telegraf - SMART Raw Error Rates'     => array('sda', 'sdb'),
		'Telegraf - SMART SSD Life'            => array('sda'),
		'Telegraf - Disk Space Used Percent'   => array('/', '/dev', '/home', '/mnt', '/net'),
		'Telegraf - CPU Frequency'             => array('0', '1'),
		'Telegraf - MySQL Configured Limits'   => array('127.0.0.1:3306'),
		'Telegraf - Nginx'                     => array('localhost'),
		'Telegraf - MySQL'                     => array('127.0.0.1:3306'),
		'Telegraf - MySQL Connections'         => array('127.0.0.1:3306'),
		'Telegraf - MySQL Query Execution'     => array('127.0.0.1:3306'),
		'Telegraf - MySQL Handlers'            => array('127.0.0.1:3306'),
		'Telegraf - MySQL Command Counters'    => array('127.0.0.1:3306'),
		'Telegraf - MySQL Files and Tables'    => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Buffer Pool'  => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB I/O'          => array('127.0.0.1:3306'),
		'Telegraf - MySQL Server Specific'     => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Metrics'      => array('127.0.0.1:3306'),
		'Telegraf - MySQL Replication'         => array('127.0.0.1:3306'),
		'Telegraf - MySQL Galera Cluster'      => array('127.0.0.1:3306'),
		'Telegraf - MySQL MyISAM and Aria Caches' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Statements and Rows' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Prepared Statements' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Schema Commands'     => array('127.0.0.1:3306'),
		'Telegraf - MySQL Administrative Commands' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Show Commands'       => array('127.0.0.1:3306'),
		'Telegraf - MySQL Accounts and Privileges' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Handler Detail'      => array('127.0.0.1:3306'),
		'Telegraf - MySQL Connection and Thread Detail' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Server Detail'       => array('127.0.0.1:3306'),
		'Telegraf - MySQL Binary Log'          => array('127.0.0.1:3306'),
		'Telegraf - MySQL Replication Primary' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Semi-Sync Replication' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Replica Health'      => array('127.0.0.1:3306'),
		'Telegraf - MySQL TLS'                 => array('127.0.0.1:3306'),
		'Telegraf - MySQL Query Cache and Cache Blocks' => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Status'       => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Buffer Pool Detail' => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Internals'    => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Change Buffer' => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Compression and Encryption' => array('127.0.0.1:3306'),
		'Telegraf - MySQL Galera Node'         => array('127.0.0.1:3306'),
		'Telegraf - MySQL Performance Schema Lost' => array('127.0.0.1:3306'),
		'Telegraf - MariaDB Feature Usage'     => array('127.0.0.1:3306'),
		'Telegraf - MariaDB MyRocks Rows and Keys' => array('127.0.0.1:3306'),
		'Telegraf - MariaDB MyRocks I/O and Compaction' => array('127.0.0.1:3306'),
		'Telegraf - MariaDB MyRocks Caches'    => array('127.0.0.1:3306'),
		'Telegraf - MySQL InnoDB Metrics Detail' => array('127.0.0.1:3306'),
		// Idle tables, indexes and events (all counts zero) are left out
		'Telegraf - MySQL Table I/O'           => array('127.0.0.1:3306.cacti.host'),
		'Telegraf - MySQL Index I/O'           => array('127.0.0.1:3306.cacti.host.NONE', '127.0.0.1:3306.cacti.host.PRIMARY'),
		'Telegraf - MySQL Table Lock Waits'    => array('127.0.0.1:3306.cacti.host'),
		'Telegraf - MySQL Wait Events'         => array('127.0.0.1:3306.wait/io/file/innodb/innodb_data_file'),
		'Telegraf - MySQL File I/O'            => array('127.0.0.1:3306.wait/io/file/innodb/innodb_data_file'),
		'Telegraf - Redis'                     => array('localhost'),
		'Telegraf - Redis Keyspace'            => array('db1'),
		'Telegraf - Container CPU'             => array('zen_ritchie'),
		'Telegraf - Container Memory'          => array('zen_ritchie'),
		'Telegraf - Container Network'         => array('zen_ritchie'),
		'Telegraf - Container Block I/O'       => array('zen_ritchie'),
		'Telegraf Windows - CPU'               => array('0', '1', '_Total'),
		'Telegraf Windows - Logical Disk'      => array('C:', '_Total'),
		'Telegraf Windows - Physical Disk'     => array('0 C:'),
		'Telegraf Windows - Interface'         => array('Intel[R] Ethernet Connection I219-LM'),
		'Telegraf Windows - Paging File'       => array('_Total'),
	));

	// Docker's per CPU and per device rows share the container index; only the totals are kept
	$docker = array_filter($rows, function ($row) {
		return $row['class'] == 'docker_container_cpu' && $row['field'] == 'usage_total';
	});

	expect(array_column($docker, 'value'))->toBe(array('117319068'));
	expect(array_unique(array_column(array_filter($rows, function ($row) {
		return $row['class'] == 'docker_container_net';
	}), 'tags')))->toHaveCount(1);

	// Each drive's identity tags reach the index cache through the SMART queries' tag inputs
	$smart = stream_test_data_queries()['Telegraf - SMART Drive Health'];
	$tags  = stream_select_data_query_index_tags(array_filter($rows, fn ($row) => $row['class'] == 'smart_device'), $smart['stream']);

	expect(stream_data_query_tag_inputs($smart))->toBe(array('model' => 'model', 'serial_no' => 'serial_no', 'wwn' => 'wwn', 'capacity' => 'capacity'))
		->and($tags['sda']['serial_no'])->toBe('1338094E3D78')
		->and($tags['sda']['model'])->toBe('MTFDDAK256MAM-1K1')
		->and($tags['nvme0']['model'])->toBe('CT1000P3PSSD8');
});

it('fills every collectd Linux Host data source from the collectd example', function () {
	$payload = file_get_contents(__DIR__ . '/../fixtures/collectd_linux_host.json');

	process_collectd($payload, '198.51.100.1', 105, 3);

	$rows   = stream_test_mapping_rows();
	$stored = stream_test_stored_fields($rows);

	foreach (stream_test_data_templates() as $name => $template) {
		if ($template['provider'] != 'collectd') {
			continue;
		}

		foreach ($template['names'] as $ds_name) {
			$field = stream_test_field_by_ds_name('collectd', $template['class'], $ds_name)['field'];

			expect($stored[$template['class']] ?? array())->toHaveKey($field);
		}
	}

	$indexes = array();

	foreach (stream_test_data_queries() as $name => $query) {
		if (($query['stream']['catalogue'] ?? '') != 'collectd') {
			continue;
		}

		$class = $query['stream']['class'];

		foreach ($query['fields'] as $field) {
			if ($field['direction'] == 'output') {
				expect($stored[$class] ?? array())->toHaveKey($field['query_name']);
			}
		}

		$indexes[$name] = stream_select_data_query_indexes(array_filter($rows, function ($row) use ($class) {
			return $row['class'] == $class;
		}), $query['stream']);
	}

	expect($indexes)->toBe(array(
		'collectd - CPU'        => array('0', '1'),
		'collectd - Filesystem' => array('root'),
		'collectd - Disk I/O'   => array('sda'),
		'collectd - Interface'  => array('eth0'),
	));
});

it('lists an index of a requires_nonzero query once a required count is not zero', function () {
	$stream = array('class' => 'mysql_perf_schema', 'requires' => 'table_io_waits_total_fetch|table_io_waits_total_insert', 'requires_nonzero' => 'on');
	$rows   = array();

	foreach (array(array('cacti.host', '0', '12'), array('cacti.poller', '3', '0'), array('cacti.idle', '0', '0')) as $row) {
		$rows[] = array('class' => 'mysql_perf_schema', 'class_index' => $row[0], 'field' => 'table_io_waits_total_fetch', 'value' => $row[1], 'tags' => '{}');
		$rows[] = array('class' => 'mysql_perf_schema', 'class_index' => $row[0], 'field' => 'table_io_waits_total_insert', 'value' => $row[2], 'tags' => '{}');
		$rows[] = array('class' => 'mysql_perf_schema', 'class_index' => $row[0], 'field' => 'table_io_waits_seconds_total_fetch', 'value' => '5', 'tags' => '{}');
	}

	expect(stream_select_data_query_indexes($rows, $stream))->toBe(array('cacti.host', 'cacti.poller'));

	// Every index, for telling which metrics the query's templates store once active
	expect(stream_select_data_query_indexes($rows, $stream, true))->toBe(array('cacti.host', 'cacti.idle', 'cacti.poller'));

	// An index already cached stays while it is reported, so a restart that zeroes the counters keeps its graphs
	expect(stream_select_data_query_indexes($rows, $stream, false, array('cacti.idle', 'cacti.dropped')))->toBe(array('cacti.host', 'cacti.idle', 'cacti.poller'));

	// Without requires_nonzero a required field only has to be reported
	unset($stream['requires_nonzero']);

	expect(stream_select_data_query_indexes($rows, $stream))->toBe(array('cacti.host', 'cacti.idle', 'cacti.poller'));
});

it('leaves out tables stamped with a date or time, which Boost and FlowView create by the thousands, from the table and index queries', function () {
	$queries = stream_test_data_queries();
	$rows    = array();
	$kept    = array('db:3306.cacti.plugin_flowview_raw', 'db:3306.cacti.poller_output_boost', 'db:3306.cacti.poller_output_boost_arch_x', 'db:3306.cacti.weathermap_2024');
	$stamped = array('db:3306.cacti.poller_output_boost_arch_1798246871', 'db:3306.cacti.poller_output_boost_arch_1798246871.PRIMARY',
		'db:3306.cacti.plugin_flowview_raw_202635915', 'db:3306.cacti.plugin_flowview_raw_202635915.keycol');

	foreach (array_merge($kept, $stamped) as $index) {
		foreach (array('table_io_waits_total_fetch', 'index_io_waits_total_fetch', 'sql_lock_waits_total_read_normal') as $field) {
			$rows[] = array('class' => 'mysql_perf_schema', 'class_index' => $index, 'field' => $field, 'value' => '5', 'tags' => '[]');
		}
	}

	sort($kept);

	foreach (array('Telegraf - MySQL Table I/O', 'Telegraf - MySQL Index I/O', 'Telegraf - MySQL Table Lock Waits') as $name) {
		expect(stream_select_data_query_indexes($rows, $queries[$name]['stream']))->toBe($kept, $name);
	}

	// An expression that does not compile leaves every index
	expect(stream_select_data_query_indexes($rows, array('index_exclude' => '(')))->toHaveCount(8);

	// Listing every index, to tell which metrics have a template, includes those left out on purpose
	expect(stream_select_data_query_indexes($rows, $queries['Telegraf - MySQL Table I/O']['stream'], true))->toHaveCount(8);

	// A slash is escaped once, whether or not the expression already escapes it
	$paths = array(array('class' => 'x', 'class_index' => 'foo/bar', 'field' => 'f', 'tags' => '[]'), array('class' => 'x', 'class_index' => 'foo/baz', 'field' => 'f', 'tags' => '[]'));

	foreach (array('^foo\/bar$', '^foo/bar$', '^foo\\\\?/bar$') as $expression) {
		expect(stream_select_data_query_indexes($paths, array('index_exclude' => $expression)))->toBe(array('foo/baz'), $expression);
	}

	expect(stream_data_query_pattern('a\/b/c\\\\/d'))->toBe('/a\/b\/c\\\\\/d/');
});

it('lists NX-OS BGP peer statistics and address families, which report different fields, as BGP Peer indexes', function () {
	$query = stream_test_data_queries()['Cisco NX-OS - BGP Peers'];
	$peer  = 'sys/bgp/inst/dom-default/peer-[10.0.0.5]/ent-[10.0.0.5]';
	$rows  = array();

	// NX-OS DME reports each object with its own dn: the peer statistics and each address family
	foreach (array(
		array($peer . '/peerstats', 'msgRcvd'),
		array($peer . '/peerstats', 'updateRcvd'),
		array($peer . '/af-[ipv4-ucast]', 'acceptedPaths'),
		array($peer . '/af-[ipv4-ucast]', 'pfxSent'),
		array('sys/bgp/inst/dom-default', 'routerId'),
	) as $row) {
		$rows[] = array('class' => 'sys/bgp', 'class_index' => $row[0], 'field' => $row[1], 'tags' => '{}');
	}

	expect(stream_select_data_query_indexes($rows, $query['stream']))->toBe(array(
		$peer . '/af-[ipv4-ucast]',
		$peer . '/peerstats',
	));
});

it('finds each Telegraf statsd metric with the data query of its type', function () {
	$payload = file_get_contents(__DIR__ . '/../fixtures/telegraf_statsd.json');

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$rows    = stream_test_mapping_rows();
	$stored  = stream_test_stored_fields($rows);
	$indexes = array();

	foreach (stream_test_data_queries() as $name => $query) {
		if (($query['stream']['catalogue'] ?? '') != 'telegraf_statsd') {
			continue;
		}

		$found = stream_select_data_query_indexes($rows, $query['stream']);

		foreach ($found as $index) {
			foreach ($query['fields'] as $field) {
				if ($field['direction'] == 'output') {
					expect($stored[$index] ?? array())->toHaveKey($field['query_name']);
				}
			}
		}

		$indexes[$name] = $found;
	}

	expect($indexes)->toBe(array(
		'Telegraf StatsD - Counters' => array('api_requests'),
		'Telegraf StatsD - Gauges'   => array('queue_depth'),
		'Telegraf StatsD - Timings'  => array('db_query'),
		'Telegraf StatsD - Sets'     => array('unique_users'),
	));
});

it('picks the Device Template of new Devices by provider and the metric that found them', function () {
	$xml = stream_test_template_xml();

	$cases = array(
		array('telegraf', array('class' => 'cpu', 'tags' => '{}'), 'telegraf_linux', 'Telegraf Linux Host'),
		array('telegraf', array('class' => 'win_cpu', 'tags' => '{}'), 'telegraf_windows', 'Telegraf Windows Host'),
		array('telegraf', array('class' => 'mysql', 'tags' => '{}'), 'telegraf_mysql', 'Telegraf MariaDB/MySQL Server'),
		array('telegraf', array('class' => 'api_requests', 'tags' => '{"metric_type":"counter"}'), 'telegraf_statsd_application', 'Telegraf StatsD Application'),
		array('otlp', array('class' => 'system.uptime', 'tags' => ''), 'otlp_host', 'OpenTelemetry Host'),
		array('openconfig_gnmi', array('class' => 'cpu', 'tags' => ''), 'openconfig_gnmi', 'OpenConfig gNMI Device'),
		array('collectd', array('class' => 'cpu', 'tags' => ''), 'collectd_linux', 'collectd Linux Host'),
		array('statsd', array('class' => 'statsd_counter', 'tags' => ''), 'statsd_application', 'StatsD Application'),
	);

	foreach ($cases as list($provider, $row, $key, $name)) {
		expect(stream_device_template_key($provider, $row))->toBe($key)
			->and($xml)->toMatch('/<hash_020103' . md5('plugin_stream:host_template:' . $key) . '>\s*<name>' . preg_quote($name, '/') . '<\/name>/');
	}

	// A Windows agent may send the cpu input before its win_* measurements in the same batch
	expect(stream_device_template_key('telegraf', array('class' => 'cpu', 'tags' => '{}'), array('cpu', 'win_mem')))->toBe('telegraf_windows')
		->and(stream_device_template_key('telegraf', array('class' => 'cpu', 'tags' => '{}'), array('cpu', 'mysql_innodb')))->toBe('telegraf_mysql')
		->and(stream_device_template_key('telegraf', array('class' => 'cpu', 'tags' => '{}'), array('win_cpu', 'mysql')))->toBe('telegraf_windows')
		->and(stream_device_template_key('telegraf', array('class' => 'cpu', 'tags' => '{}'), array('cpu', 'mysqlx_status')))->toBe('telegraf_linux')
		->and(stream_device_template_key('unknown', array('class' => 'cpu', 'tags' => '')))->toBe('');
});

it('makes the MariaDB/MySQL Server template carry the Linux host and application templates by reference', function () {
	$templates = stream_test_templates();
	$host      = null;
	$linux     = null;

	foreach ($templates['02'] as $node) {
		if ((string) $node->name == 'Telegraf MariaDB/MySQL Server') {
			$host = $node;
		} elseif ((string) $node->name == 'Telegraf Linux Host') {
			$linux = $node;
		}
	}

	$graphs  = explode('|', (string) $host->graph_templates);
	$queries = explode('|', (string) $host->data_queries);

	expect(array_diff(explode('|', (string) $linux->graph_templates), $graphs))->toBe(array())
		->and(array_diff(explode('|', (string) $linux->data_queries), $queries))->toBe(array())
		->and($queries)->toHaveCount(count(explode('|', (string) $linux->data_queries)) + 45);
});

it('lists for each IoT device only the instances of the readings it sends', function () {
	$providers = array(21 => 'sparkplug', 22 => 'tasmota', 23 => 'shelly', 24 => 'zigbee2mqtt', 25 => 'esphome');

	foreach (array('tasmota.json' => 22, 'shelly_gen2.json' => 23, 'shelly_gen1.json' => 23, 'zigbee2mqtt.json' => 24, 'esphome.json' => 25, 'sparkplug.json' => 21) as $fixture => $provider_id) {
		foreach (json_decode(file_get_contents(__DIR__ . '/../fixtures/iot/' . $fixture), true) as $message) {
			$payload = isset($message['payload_base64']) ? base64_decode($message['payload_base64']) : $message['payload'];

			stream_iot_dispatch(array('id' => 7, 'provider_id' => $provider_id, 'provider' => $providers[$provider_id], 'topic' => ''), $message['topic'], $payload);
		}
	}

	$rows  = stream_test_mapping_rows();
	$found = array();

	foreach (stream_test_data_queries() as $name => $query) {
		$provider = $query['stream']['provider'];

		if (!in_array($provider, $providers, true)) {
			continue;
		}

		$hosts = array();

		foreach ($rows as $row) {
			if ($providers[$row['provider_id']] == $provider && (($query['stream']['index_source'] ?? '') == 'class' || $row['class'] == $query['stream']['class'])) {
				$hosts[$row['host']][] = $row;
			}
		}

		foreach ($hosts as $host => $host_rows) {
			$indexes = stream_select_data_query_indexes($host_rows, $query['stream']);

			if (cacti_sizeof($indexes)) {
				$found[$name][$host] = implode(',', $indexes);
			}
		}
	}

	expect($found['Tasmota - Temperature Sensors'])->toBe(array(
		'climate' => 'DHT11,SHT3X', 'garage' => 'AM2301,BMP280', 'boiler' => 'DS18B20-1,DS18B20-2', 'airq' => 'HTU21'));
	expect($found['Tasmota - Humidity Sensors'])->toBe(array('climate' => 'DHT11,SHT3X', 'garage' => 'AM2301', 'airq' => 'HTU21'));
	expect($found['Tasmota - Pressure Sensors'])->toBe(array('garage' => 'BMP280'));
	expect($found['Tasmota - Energy Monitor'])->toBe(array('sonoff-pow' => 'ENERGY', 'meter3p' => 'ENERGY', 'meter2t' => 'ENERGY'));
	expect($found['Tasmota - Particulate Sensors'])->toBe(array('airq' => 'PMS5003'));

	expect($found['Shelly - Switch Power'])->toBe(array('shelly2pmg3-aabbccddeeff' => '0,1', 'shellypstripg4-aabbccddeeff' => '0,1,2,3'));
	expect($found['Shelly - Switch Temperature'])->toBe(array('shelly2pmg3-aabbccddeeff' => '0,1'));
	expect($found['Shelly - Three Phase Meter'])->toBe(array('shellypro3em-aabbccddeeff' => '0'));
	expect($found['Shelly - Three Phase Energy'])->toBe(array('shellypro3em-aabbccddeeff' => '0'));
	expect($found['Shelly - Cover'])->toHaveKey('shelly2pmg3-cover-aabbccddeeff');
	expect($found['Shelly Gen1 - Relay Power'])->toBe(array('shelly1pm-A4CF12F45E32' => '0'));
	expect($found['Shelly Gen1 - Energy Meter'])->toBe(array('shellyem-B8D61A8B3F21' => '0'));
	expect($found['Shelly Gen1 - Humidity'])->toBe(array('shellyht-6A9F1C' => 'sensor'));
	expect($found['Shelly Gen1 - Device Temperature'])->toBe(array('shelly1pm-A4CF12F45E32' => 'device'));

	expect($found['Zigbee2MQTT - Link Quality'])->toHaveCount(6);
	expect(array_keys($found['Zigbee2MQTT - Battery']))->toBe(array('living_room/climate', 'hall_motion', 'front_door', 'office_trv'));
	expect(array_keys($found['Zigbee2MQTT - Energy']))->toBe(array('kitchen_plug'));
	expect(array_keys($found['Zigbee2MQTT - Thermostat']))->toBe(array('office_trv'));
	expect(array_keys($found['Zigbee2MQTT - Carbon Dioxide']))->toBe(array('bedroom_air'));

	expect($found['ESPHome - Sensors'])->toBe(array('livingroom' => 'temperature,uptime,wifi_signal'));
	expect($found['ESPHome - Totals'])->toBe(array('livingroom' => 'total_daily_energy,water_meter'));
	expect($found['Sparkplug B - Device Metrics']['line3-gateway/press-07'])->toBe('Cycle Count,Drift,Hydraulic Pressure,Motor Running,Odometer,Oil Temperature Offset,Position,Trim');
	expect($found['Sparkplug B - Edge Node Metrics'])->toBe(array('line3-gateway' => 'CPU Temperature,Uptime,bdSeq'));

	// The data templates every device of a kind has are filled by the examples
	$stored = stream_test_stored_fields($rows);

	foreach (stream_test_data_templates() as $name => $template) {
		if (!in_array($template['provider'], $providers, true)) {
			continue;
		}

		foreach ($template['names'] as $ds_name) {
			expect($stored[$template['class']] ?? array())->toHaveKey(stream_test_field_by_ds_name($template['provider'], $template['class'], $ds_name)['field']);
		}
	}
});
it('stores Cisco telemetry by the router or switch Telegraf decoded it for, and lists the instances of each path', function () {
	$payload = file_get_contents(__DIR__ . '/../fixtures/telegraf_cisco_mdt.json');

	process_telegraf($payload, '198.51.100.1', 2, 1);

	$rows   = stream_test_mapping_rows();
	$hosts  = array_values(array_unique(array_column($rows, 'host')));
	$stored = array();

	foreach ($rows as $row) {
		$stored[$row['host']][$row['class']][$row['class_index']][$row['field']] = $row;
	}

	// Rows are written in primary key order
	expect($hosts)->toEqualCanonicalizing(array('cat9300-access-1', 'asr9k-pe1', 'n9k-leaf1'));

	// Aliased measurements are stored under the encoding path of their path tag
	expect($stored['cat9300-access-1'])->toHaveKey('Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization');
	expect($stored['cat9300-access-1'])->not->toHaveKey('xe_cpu');
	expect($stored['n9k-leaf1']['sys/intf'])->toHaveKey('sys/intf/phys-[eth1/1]/dbgIfOut');

	$xe = $stored['cat9300-access-1']['Cisco-IOS-XE-interfaces-oper:interfaces/interface/statistics']['GigabitEthernet1/0/1'];

	expect($xe['in_octets']['dstype'])->toBe('counter');
	expect($xe['rx_kbps']['dstype'])->toBe('gauge');
	expect(json_decode($xe['in_octets']['tags'], true))->toBe(array('path' => 'Cisco-IOS-XE-interfaces-oper:interfaces/interface/statistics'));
	expect($stored['asr9k-pe1']['Cisco-IOS-XR-ipv4-bgp-oper:bgp/instances/instance/instance-active/default-vrf/neighbors/neighbor']['192.0.2.2']['update_messages_in']['dstype'])->toBe('derive');

	$found = array();

	foreach (stream_test_data_queries() as $name => $query) {
		if (($query['stream']['catalogue'] ?? '') != 'cisco_mdt') {
			continue;
		}

		foreach ($hosts as $host) {
			$host_rows = array_filter($rows, function ($row) use ($host, $query) {
				return $row['host'] == $host && (($query['stream']['index_source'] ?? '') == 'class' || $row['class'] == $query['stream']['class']);
			});

			$indexes = stream_select_data_query_indexes($host_rows, $query['stream']);

			if (cacti_sizeof($indexes)) {
				$found[$name][$host] = implode(',', $indexes);
			}
		}

		// Every value a query graphs is stored for the instances the example reports
		foreach ($query['fields'] as $field) {
			if ($field['direction'] == 'output' && isset($found[$name])) {
				$class = $query['stream']['class'] ?? $query['stream']['catalogue_class'];
				$names = array();

				foreach ($rows as $row) {
					if ($row['class'] == $class) {
						$names[$row['field']] = true;
					}
				}

				expect($names)->toHaveKey($field['query_name'], "$name stores {$field['query_name']}");
			}
		}
	}

	$ios_xe = 'cat9300-access-1';

	expect($found)->toBe(array(
		'Cisco IOS XE - Interface Statistics'           => array($ios_xe => 'GigabitEthernet1/0/1,TenGigabitEthernet1/1/1'),
		'Cisco IOS XE - Interfaces'                     => array($ios_xe => 'Vlan10'),
		'Cisco IOS XE - CPU'                            => array($ios_xe => 'Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization'),
		'Cisco IOS XE - Memory Pools'                   => array($ios_xe => 'Processor,lsmpi_io'),
		'Cisco IOS XE - Environment Sensors'            => array($ios_xe => 'Temp: Coretemp,V1: 12v'),
		'Cisco IOS XE - Transceivers'                   => array($ios_xe => 'TenGigabitEthernet1/1/1'),
		'Cisco IOS XE - BGP Neighbors'                  => array($ios_xe => '10.0.0.2'),
		'Cisco IOS XE - PoE Ports'                      => array($ios_xe => 'GigabitEthernet1/0/5'),
		'Cisco IOS XR - Interface Counters'             => array('asr9k-pe1' => 'Bundle-Ether1,HundredGigE0/0/0/0'),
		'Cisco IOS XR - Interface Data Rates'           => array('asr9k-pe1' => 'HundredGigE0/0/0/0'),
		'Cisco IOS XR - CPU'                            => array('asr9k-pe1' => '0/RSP0/CPU0'),
		'Cisco IOS XR - Memory'                         => array('asr9k-pe1' => '0/RSP0/CPU0'),
		'Cisco IOS XR - BGP Neighbors'                  => array('asr9k-pe1' => '192.0.2.2'),
		'Cisco IOS XR - Optics'                         => array('asr9k-pe1' => 'Optics0/0/0/0'),
		'Cisco IOS XR - Environment Sensors'            => array('asr9k-pe1' => 'Inlet0'),
		'Cisco NX-OS - Interface Counters'              => array('n9k-leaf1' => 'sys/intf/phys-[eth1/1]/dbgIfIn,sys/intf/phys-[eth1/1]/dbgIfOut'),
		'Cisco NX-OS - CPU'                             => array('n9k-leaf1' => 'sys/procsys/syscpusummary'),
		'Cisco NX-OS - Memory'                          => array('n9k-leaf1' => 'sys/procsys/sysmem'),
		'Cisco NX-OS - Temperature Sensors'             => array('n9k-leaf1' => 'sys/ch/supslot-1/sup/sensor-1'),
		'Cisco NX-OS - Fans'                            => array('n9k-leaf1' => 'sys/ch/ftslot-1/ft/fan-1'),
		'Cisco NX-OS - Power Supplies'                  => array('n9k-leaf1' => 'sys/ch/psuslot-1/psu'),
		'Cisco NX-OS - BGP Peers'                       => array('n9k-leaf1' => 'sys/bgp/inst/dom-default/peer-[10.0.0.5]/ent-[10.0.0.5]'),
		'Cisco NX-OS - System Resources'                => array('n9k-leaf1' => 'show system resources'),
	));

	// Each operating system gets its Device Template
	$keys = array();

	foreach ($hosts as $host) {
		$first = array_values(array_filter($rows, function ($row) use ($host) {
			return $row['host'] == $host;
		}))[0];

		$keys[$host] = stream_device_template_key('telegraf', $first, array_column(array_filter($rows, function ($row) use ($host) {
			return $row['host'] == $host;
		}), 'class'));
	}

	expect($keys)->toEqualCanonicalizing(array('cat9300-access-1' => 'cisco_iosxe', 'asr9k-pe1' => 'cisco_iosxr', 'n9k-leaf1' => 'cisco_nxos'));
});