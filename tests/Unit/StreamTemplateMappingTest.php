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

it('ships five Device Templates with Device Classes and the 1.2.32 hash version', function () {
	$devices = array();

	foreach (stream_test_templates()['02'] as $hash => $node) {
		$devices[(string) $node->name] = (string) $node->class;
	}

	ksort($devices);

	expect($devices)->toEqualCanonicalizing(array(
		'Telegraf Linux Host'         => 'linux',
		'collectd Linux Host'         => 'linux',
		'Telegraf Windows Host'       => 'windows',
		'StatsD Application'          => 'application',
		'Telegraf StatsD Application' => 'application',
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
		'cacti_host_template_collectd_linux_host.xml'          => 'collectd Linux Host',
		'cacti_host_template_statsd_application.xml'           => 'StatsD Application',
		'cacti_host_template_telegraf_linux_host.xml'          => 'Telegraf Linux Host',
		'cacti_host_template_telegraf_statsd_application.xml'  => 'Telegraf StatsD Application',
		'cacti_host_template_telegraf_windows_host.xml'        => 'Telegraf Windows Host',
	));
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

	expect($queries)->toHaveCount(29);

	foreach ($queries as $name => $query) {
		$class = $query['stream']['class'] ?? $query['stream']['catalogue_class'];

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
		'Telegraf - Nginx'                     => array('localhost'),
		'Telegraf - MySQL'                     => array('127.0.0.1:3306'),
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
		array('telegraf', array('class' => 'api_requests', 'tags' => '{"metric_type":"counter"}'), 'telegraf_statsd_application', 'Telegraf StatsD Application'),
		array('collectd', array('class' => 'cpu', 'tags' => ''), 'collectd_linux', 'collectd Linux Host'),
		array('statsd', array('class' => 'statsd_counter', 'tags' => ''), 'statsd_application', 'StatsD Application'),
	);

	foreach ($cases as list($provider, $row, $key, $name)) {
		expect(stream_device_template_key($provider, $row))->toBe($key)
			->and($xml)->toMatch('/<hash_020103' . md5('plugin_stream:host_template:' . $key) . '>\s*<name>' . preg_quote($name, '/') . '<\/name>/');
	}

	// A Windows agent may send the cpu input before its win_* measurements in the same batch
	expect(stream_device_template_key('telegraf', array('class' => 'cpu', 'tags' => '{}'), array('cpu', 'win_mem')))->toBe('telegraf_windows')
		->and(stream_device_template_key('unknown', array('class' => 'cpu', 'tags' => '')))->toBe('');
});
