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
 * Unit coverage for stream_setup_table() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/database.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();
});

it('creates every stream table via the plugin table-creation API', function () {
	stream_setup_table();

	$createdTables = array_values(array_map(function ($call) {
		return $call['table'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	})));

	expect($createdTables)->toEqualCanonicalizing(array(
		'stream_providers',
		'stream_receivers',
		'stream_template_associations',
		'stream_metrics',
		'stream_metrics_last',
		'stream_graphs',
		'stream_metrics_ignored',
		'stream_hosts',
		'stream_classes_detected',
		'stream_data_source_status',
		'stream_host_collectors',
		'stream_collector_state',
		'stream_collector_events',
		'stream_statsd_state',
		'stream_device_rules',
		'stream_host_links',
		'stream_api_keys',
	));

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'api_plugin_db_table_create') {
			expect($call['plugin'])->toBe('stream');
		}
	}
});

it('seeds the built-in stream providers and their default receivers', function () {
	stream_setup_table();

	$providerSeeds = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INTO stream_providers') !== false;
	});

	// Telegraf and collectd by id, and the StatsD, AMQP and IoT providers by hash
	expect($providerSeeds)->toHaveCount(15);

	$receiverSeeds = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INTO stream_receivers') !== false;
	});

	expect($receiverSeeds)->toHaveCount(4);
});

it('widens the field columns that older installs created 40 characters wide', function () {
	stream_test_set_db_fetch_cell_prepared_return(40);

	try {
		stream_setup_table();
	} finally {
		stream_test_set_db_fetch_cell_prepared_return(null);
	}

	$alters = array_values(array_map(function ($call) {
		return $call['sql'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && strpos($call['sql'], 'MODIFY `field`') !== false;
	})));

	expect($alters)->toBe(array(
		"ALTER TABLE `stream_metrics` MODIFY `field` varchar(191) DEFAULT ''",
		"ALTER TABLE `stream_metrics_last` MODIFY `field` varchar(191) NOT NULL DEFAULT ''",
	));
});

it('creates every table with the expected primary key', function () {
	stream_setup_table();

	$primaries = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'api_plugin_db_table_create') {
			$primaries[$call['table']] = $call['data']['primary'];

			// Cacti puts the comment into CREATE TABLE unescaped, so a quote breaks the install
			expect((string) ($call['data']['comment'] ?? ''))->not->toMatch("/['\"\\\\]/");
		}
	}

	// stream_create_definition() normalizes the array primary key to the
	// backtick-joined scalar form api_plugin_db_table_create() emits, so a
	// mistyped or reordered composite key is caught here.
	expect($primaries)->toBe(array(
		'stream_providers'            => 'id',
		'stream_receivers'            => 'id',
		'stream_api_keys'             => 'id',
		'stream_template_associations' => 'provider`,`graph_template_id',
		'stream_metrics'              => 'sequence',
		'stream_metrics_last'         => 'provider_id`,`receiver_id`,`host`,`class`,`class_index`,`field',
		'stream_graphs'               => 'host_id`,`graph_template_id`,`snmp_query_id`,`snmp_index',
		'stream_metrics_ignored'      => 'provider`,`class`,`field',
		'stream_hosts'                => 'provider_id`,`host',
		'stream_classes_detected'     => 'provider_id`,`class',
		'stream_data_source_status'   => 'local_data_id',
		'stream_host_collectors'      => 'host_id`,`poller_id',
		'stream_collector_state'      => 'host_id',
		'stream_collector_events'     => 'id',
		'stream_statsd_state'         => 'receiver_id`,`host',
		'stream_device_rules'         => 'id',
		'stream_host_links'           => 'host',
	));
});

it('adds the Default Device Rule once, and only when there are no rules', function () {
	$saved = $GLOBALS['__test_config'] ?? array();
	$GLOBALS['__test_config'] = array();

	$seeds = function () {
		return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'INTO stream_device_rules') !== false;
		}));
	};

	try {
		stream_setup_table();

		expect($seeds())->toHaveCount(1)
			->and($seeds()[0]['params'])->toBe(array(1, 'Default Device Rule', 'on', '|tag:site|', '|tag:location|', 'any', '|host|'))
			->and($GLOBALS['__test_config']['stream_host_automation'])->toBe('on');

		$GLOBALS['__test_db_calls'] = array();
		stream_setup_table();

		expect($seeds())->toHaveCount(0);
	} finally {
		$GLOBALS['__test_config'] = $saved;
	}
});

it('copies the Stream Data Query files into Cacti, leaving identical ones alone', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$source = __DIR__ . '/../../resource/stream_queries';
	$target = sys_get_temp_dir() . '/stream_queries_' . getmypid();
	$count  = count(glob($source . '/*.xml'));

	try {
		expect(stream_install_queries($source, $target))->toBe(array('copied' => $count, 'error' => ''))
			->and(stream_install_queries($source, $target))->toBe(array('copied' => 0, 'error' => ''))
			->and(stream_install_queries($source, '/nonexistent/stream_queries')['error'])->not->toBe('');
	} finally {
		array_map('unlink', glob($target . '/*.xml') ?: array());
		@rmdir($target);
	}
});