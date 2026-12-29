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
		'stream_statistics_history',
		'stream_poller_history',
		'stream_dashboard_cache',
		'stream_device_classes',
		'stream_rule_classes',
		'stream_class_summary',
		'stream_gnmi_gateways',
		'stream_gnmi_targets',
		'stream_gnmi_target_classes',
		'stream_gnmi_credentials',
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

	// Telegraf and collectd by id, and the OTLP, gNMI Gateway, StatsD, AMQP and IoT providers by hash
	expect($providerSeeds)->toHaveCount(17)
		->and(array_column($providerSeeds, 'params'))->toContain(array(
			md5('plugin_stream:provider:otlp_http'), 'OpenTelemetry HTTP/HTTPS', 'otlp', 'http',
		))
		->and(array_column($providerSeeds, 'params'))->toContain(array(
			md5('plugin_stream:provider:openconfig_gnmi_http'), 'gNMI Gateway HTTP/HTTPS', 'openconfig_gnmi', 'http',
		));

	foreach ($providerSeeds as $seed) {
		expect($seed['sql'])->toContain('method, `system`)');

		if (str_contains($seed['sql'], 'ON DUPLICATE KEY')) {
			expect($seed['sql'])->toContain('hash = IF(`system` = 1, VALUES(hash), hash)');
			expect($seed['sql'])->toContain('method = IF(hash = VALUES(hash), VALUES(method), method)');
		}
	}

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

it('turns a varchar tags column into TEXT and leaves a TEXT one alone', function () {
	foreach (array(255 => 1, 2048 => 1, 65535 => 0) as $length => $count) {
		$GLOBALS['__test_db_calls'] = array();

		stream_test_set_db_fetch_cell_prepared_return($length);

		try {
			stream_setup_table();
		} finally {
			stream_test_set_db_fetch_cell_prepared_return(null);
		}

		$alters = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute' && strpos($call['sql'], 'MODIFY `tags`') !== false;
		}));

		expect($alters)->toHaveCount($count, "length $length");

		if ($count) {
			expect($alters[0]['sql'])->toBe('ALTER TABLE `stream_metrics_last` MODIFY `tags` text');
		}
	}
});

it('looks again at the metrics graphed before their template state was recorded', function () {
	stream_setup_table();

	$resets = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && strpos($call['sql'], 'UPDATE stream_metrics_last') !== false;
	}));

	expect($resets)->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $resets[0]['sql']))->toBe('UPDATE stream_metrics_last SET graphed = 0 WHERE host_id > 0 AND graphed = 1 AND template_state = 0');
});

it('indexes stream_metrics_last by provider and host for each sender\'s summary', function () {
	stream_setup_table();

	$indexes = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute' && strpos($call['sql'], 'ALTER TABLE stream_metrics_last ADD INDEX provider_host') === 0;
	}));

	expect($indexes)->toHaveCount(1);
	expect($indexes[0]['sql'])->toBe('ALTER TABLE stream_metrics_last ADD INDEX provider_host (provider_id, host)');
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
		'stream_statistics_history'   => 'time`,`provider_id',
		'stream_poller_history'       => 'time`,`poller_id',
		'stream_dashboard_cache'      => 'name',
		'stream_device_classes'       => 'host_id`,`class',
		'stream_rule_classes'         => 'rule_id`,`class',
		'stream_class_summary'        => 'provider_id`,`host`,`class',
		'stream_gnmi_gateways'        => 'id',
		'stream_gnmi_targets'         => 'id',
		'stream_gnmi_target_classes'  => 'target_id`,`class',
		'stream_gnmi_credentials'     => 'id',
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
it('reports what it could not copy, and copies nothing when there is nothing to copy', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$empty  = sys_get_temp_dir() . '/stream_empty_' . getmypid();
	$source = sys_get_temp_dir() . '/stream_source_' . getmypid();
	$target = sys_get_temp_dir() . '/stream_target_' . getmypid();

	@mkdir($empty);
	@mkdir($source);
	@mkdir($target);
	file_put_contents($source . '/query.xml', '<query/>');
	// A directory where the file would go cannot be written over
	@mkdir($target . '/query.xml');

	try {
		expect(stream_install_queries($empty, $target))->toBe(array('copied' => 0, 'error' => ''))
			->and(stream_install_queries($source, $target)['error'])->toContain('cannot be written');
	} finally {
		@rmdir($target . '/query.xml');
		@unlink($source . '/query.xml');
		array_map('rmdir', array($empty, $source, $target));
	}
});

it('imports every Device Template with Cacti\'s import_template.php, logging those that fail', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$base  = sys_get_temp_dir() . '/stream_cacti_' . getmypid();
	$saved = $GLOBALS['config']['base_path'];

	@mkdir($base . '/cli', 0755, true);
	// The fake import fails for one template, and passes the profile through
	file_put_contents($base . '/cli/import_template.php', '<?php foreach ($argv as $a) { if (strpos($a, "tasmota") !== false) { echo "bad template"; exit(1); } } exit(0);');

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_db_routes']    = array(array('/FROM data_source_profiles\s+WHERE step = 60/', 3));
	$GLOBALS['__test_cacti_log']    = array();

	try {
		expect(stream_import_profile_id())->toBe(3);

		$result = stream_import_templates(PHP_BINARY);
		$all    = count(glob(__DIR__ . '/../../templates/cacti_host_template_*.xml'));

		expect($result['failed'])->toBe(array('cacti_host_template_tasmota_device.xml'))
			->and(count($result['imported']))->toBe($all - 1)
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('could not import cacti_host_template_tasmota_device.xml: bad template');
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		@unlink($base . '/cli/import_template.php');
		@rmdir($base . '/cli');
		@rmdir($base);
	}
});

it('imports the Device Templates in the background after an install, or says how to do it by hand', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$GLOBALS['__test_config'] = array('path_php_binary' => '');

	expect(stream_import_templates_start())->toBeFalse();

	stream_install_resources();

	$GLOBALS['__test_config'] = array('path_php_binary' => PHP_BINARY);
	$GLOBALS['__test_db_calls'] = array();

	expect(stream_import_templates_start())->toBeTrue();

	stream_install_resources();

	$background = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'exec_background';
	}));

	expect($background)->toHaveCount(2)
		->and($background[0]['args'])->toContain('stream_import_templates.php');
});

it('finds the Device Templates an upgrade has to import: new, changed, or missing from Cacti', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$dir = sys_get_temp_dir() . '/stream_templates_' . getmypid();
	@mkdir($dir);

	$present = '00010391f4455bc27c25f8e1dd243834e4397e';
	$absent  = '0001036d0bd7f7b37bc8b28ddc1f9b4b3b2c3c';
	$object  = fn ($hash, $body = '') => "\t<hash_$hash>\n$body\t</hash_$hash>\n";
	$files   = array(
		'recorded'  => '<cacti>' . "\n" . $object($present) . '</cacti>',
		'changed'   => '<cacti>' . "\n" . $object($present) . $object('02' . substr($present, 2)) . '</cacti>',
		// A graph item listed in <items> carries hash_00 too, but is not a Graph Template
		'unrecorded_present' => '<cacti>' . "\n" . $object($present, "\t\t<items>hash_$absent</items>\n") . $object('030103' . str_repeat('a', 32)) . '</cacti>',
		'unrecorded_missing' => '<cacti>' . "\n" . $object($present) . $object($absent) . '</cacti>',
	);

	foreach ($files as $name => $xml) {
		file_put_contents("$dir/cacti_host_template_$name.xml", $xml);
	}

	$GLOBALS['__test_config'] = array(
		'stream_template_md5_recorded' => md5($files['recorded']),
		'stream_template_md5_changed'  => md5('the file as it was'),
	);

	// Cacti has the Graph Template of $present and the Device Template, but not that of $absent
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM (graph_templates|host_template)\s+WHERE hash IN/', function ($sql, $params) {
			return array_map(fn ($hash) => array('hash' => $hash), array_values(array_intersect($params, array('91f4455bc27c25f8e1dd243834e4397e'))));
		}),
	);

	try {
		expect(array_map('basename', stream_templates_pending($dir)))->toBe(array(
			'cacti_host_template_changed.xml',
			'cacti_host_template_unrecorded_missing.xml',
		));

		// A template Cacti already has is recorded, so a later change to it is found by its checksum
		expect($GLOBALS['__test_config']['stream_template_md5_unrecorded_present'])->toBe(md5($files['unrecorded_present']))
			->and($GLOBALS['__test_config'])->not->toHaveKey('stream_template_md5_unrecorded_missing');
	} finally {
		array_map('unlink', glob($dir . '/*.xml') ?: array());
		@rmdir($dir);
	}
});

it('records each template it imports, and imports only the pending ones after an upgrade', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$base  = sys_get_temp_dir() . '/stream_cacti_up_' . getmypid();
	$saved = $GLOBALS['config']['base_path'];
	$file  = realpath(__DIR__ . '/../../templates/cacti_host_template_esphome_node.xml');

	@mkdir($base . '/cli', 0755, true);
	file_put_contents($base . '/cli/import_template.php', '<?php exit(0);');

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_config']       = array();
	$GLOBALS['__test_db_calls']     = array();

	try {
		expect(stream_import_templates(PHP_BINARY, array($file))['imported'])->toBe(array('cacti_host_template_esphome_node.xml'))
			->and($GLOBALS['__test_config']['stream_template_md5_esphome_node'])->toBe(md5_file($file));

		// The graphs of the file's Graph Templates, and only those, take their template items' GPRINT presets
		$push = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => strpos($call['sql'], 'SET gi.gprint_id = ti.gprint_id') !== false));

		preg_match_all('/^\t<hash_00[0-9]{4}([0-9a-f]{32})>/m', file_get_contents($file), $graphs);

		expect($push)->toHaveCount(1)
			->and($push[0]['params'])->toEqualCanonicalizing(array_unique($graphs[1]))
			->and($push[0]['params'])->not->toBeEmpty()
			// A graph keeps its own preset where a Graph Item Input binds gprint_id
			->and(preg_replace('/\s+/', ' ', $push[0]['sql']))->toContain("AND NOT EXISTS ( SELECT 1 FROM graph_template_input_defs AS gtid INNER JOIN graph_template_input AS gtin ON gtin.id = gtid.graph_template_input_id WHERE gtid.graph_template_item_id = ti.id AND gtin.column_name = 'gprint_id' )");

		// Every shipped template recorded but one, which changed since it was imported
		$GLOBALS['__test_config'] = array('path_php_binary' => PHP_BINARY);

		foreach (stream_template_files() as $template) {
			$GLOBALS['__test_config'][stream_template_setting($template)] = md5_file($template);
		}

		$mysql = realpath(__DIR__ . '/../../templates/cacti_host_template_telegraf_mariadbmysql_server.xml');

		$GLOBALS['__test_config']['stream_template_md5_telegraf_mariadbmysql_server'] = md5('the previous release');
		$GLOBALS['__test_db_calls'] = array();
		$GLOBALS['__test_cacti_log'] = array();

		stream_upgrade_resources();

		$background = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'));

		expect($background)->toHaveCount(1)
			->and($background[0]['args'])->toContain('stream_import_templates.php')
			->and($background[0]['args'])->toContain('--pending')
			->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('importing 1 new or changed Device Templates in the background: cacti_host_template_telegraf_mariadbmysql_server.xml');

		// The import it started, or one an install started, is still running: no second import
		expect($GLOBALS['__test_config']['stream_template_import'])->toBeGreaterThan(time() - 5);

		$GLOBALS['__test_db_calls'] = array();

		stream_upgrade_resources();

		expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'))->toBeEmpty();

		// The first worker had already selected its files when the upgrade ran.
		$routes = $GLOBALS['__test_db_routes'] ?? array();
		$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));

		try {
			stream_recheck_templates();

			expect($GLOBALS['__test_config']['stream_template_recheck'])->toBe('on')
				->and(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'))->toBeEmpty();

			$GLOBALS['__test_config']['stream_template_import'] = '';
			stream_recheck_templates();
			stream_recheck_templates();

			$retry = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'));

			expect($retry)->toHaveCount(1)
				->and($retry[0]['args'])->toContain('--pending')
				->and($GLOBALS['__test_config']['stream_template_recheck'])->toBe('');

			// If the active worker caught the change, a recheck must start nothing.
			stream_upgrade_resources();
			$GLOBALS['__test_config']['stream_template_import'] = '';
			$GLOBALS['__test_config']['stream_template_md5_telegraf_mariadbmysql_server'] = md5_file($mysql);
			$GLOBALS['__test_db_calls'] = array();
			stream_recheck_templates();

			expect($GLOBALS['__test_config']['stream_template_recheck'])->toBe('')
				->and(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'))->toBeEmpty();
		} finally {
			$GLOBALS['__test_db_routes'] = $routes;
		}

		// Nothing pending, nothing started
		$GLOBALS['__test_config']['stream_template_import'] = '';
		$GLOBALS['__test_config']['stream_template_md5_telegraf_mariadbmysql_server'] = md5_file($mysql);
		$GLOBALS['__test_db_calls'] = array();

		stream_upgrade_resources();

		expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'))->toBeEmpty();
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		@unlink($base . '/cli/import_template.php');
		@rmdir($base . '/cli');
		@rmdir($base);
	}
});
it('refreshes existing providers by hash without changing their enabled state', function () {
	stream_test_set_db_fetch_cell_prepared_return(40);

	try {
		stream_setup_table();
	} finally {
		stream_test_set_db_fetch_cell_prepared_return(null);
	}

	$updates = array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return str_starts_with($sql, 'UPDATE stream_providers');
	});

	expect($updates)->toHaveCount(13);

	foreach ($updates as $sql) {
		expect($sql)->toContain('`system` = 1');
		expect($sql)->not->toContain('enabled');
	}
});

it('records the pre-import checksum if an upgrade replaces an XML file during import', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$base   = sys_get_temp_dir() . '/stream-overlap-' . uniqid();
	$file   = $base . '/cacti_host_template_overlap.xml';
	$saved  = $GLOBALS['config']['base_path'];
	$config = $GLOBALS['__test_config'] ?? array();

	mkdir($base . '/cli', 0755, true);
	file_put_contents($file, 'old');
	file_put_contents($base . '/cli/import_template.php', '<?php file_put_contents(substr($argv[1], 11), "new");');

	try {
		$GLOBALS['config']['base_path'] = $base;
		stream_import_templates(PHP_BINARY, array($file));

		expect(file_get_contents($file))->toBe('new')
			->and($GLOBALS['__test_config'][stream_template_setting($file)])->toBe(md5('old'));
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		$GLOBALS['__test_config']       = $config;
		unlink($file);
		unlink($base . '/cli/import_template.php');
		rmdir($base . '/cli');
		rmdir($base);
	}
});

it('gives every column a type Cacti 1.2 accepts, and makes the nullable gNMI timestamps NULL', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT IS_NULLABLE/', 'NO'),
	);

	stream_setup_table();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'api_plugin_db_table_create') {
			foreach ($call['data']['columns'] as $column) {
				// db_is_safe_column_type() of Cacti 1.2 refuses any other word in a type, such as NULL
				expect(preg_match('/^([A-Za-z]+)\s*(?:\((.*)\))?\s*((?:\s+(?:unsigned|signed|zerofill|binary))*)$/i', trim($column['type'])))
					->toBe(1, $call['table'] . '.' . $column['name'] . ' has type ' . $column['type']);
			}
		}
	}

	$alters = array_values(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), function ($sql) {
		return strpos((string) $sql, 'timestamp NULL DEFAULT NULL') !== false;
	}));

	expect($alters)->toContain('ALTER TABLE `stream_gnmi_gateways` MODIFY `last_seen` timestamp NULL DEFAULT NULL')
		->and($alters)->toContain('ALTER TABLE `stream_gnmi_targets` MODIFY `last_update` timestamp NULL DEFAULT NULL')
		->and($alters)->toHaveCount(6);
});

it('makes a gNMI Gateway added without a choice Disabled, also in a table version 1.9 created', function () {
	$default = "'on'";

	$GLOBALS['__test_db_routes'] = array(
		// Creating the table brings an existing one in line on newer Cacti
		array('/SELECT COLUMN_DEFAULT/', function () use (&$default) {
			return in_array('stream_gnmi_gateways', array_column($GLOBALS['__test_db_calls'], 'table'), true) ? "''" : $default;
		}),
	);

	$alters = function () {
		return array_values(preg_grep('/ALTER COLUMN `?enabled/', array_map('strval', array_column($GLOBALS['__test_db_calls'], 'sql'))));
	};

	stream_setup_table();

	$created = array_column(array_column(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create' && $call['table'] === 'stream_gnmi_gateways';
	}), 'data'), 'columns');

	expect(array_column($created[0], 'default', 'name')['enabled'])->toBe('')
		->and($alters())->toBe(array("ALTER TABLE stream_gnmi_gateways ALTER COLUMN enabled SET DEFAULT ''"))
		// An installed 1.9 is upgraded only by a later version
		->and(version_compare(STREAM_DATABASE_VERSION, '1.9', '>'))->toBeTrue();

	// Gateways that registered themselves and were never given a device wait as new ones do
	$disabled = function () {
		return array_values(preg_grep("/UPDATE stream_gnmi_gateways\\s+SET enabled = ''/", array_map('strval', array_column($GLOBALS['__test_db_calls'], 'sql'))));
	};

	expect($disabled())->toHaveCount(1)
		->and($disabled()[0])->toContain("registration = 'database'")->toContain('api_key_id = 0')->toContain('NOT IN (SELECT gateway_id FROM stream_gnmi_targets)');

	// MariaDB quotes the default it reports, MySQL does not
	foreach (array("''", '') as $default) {
		stream_test_reset_db();
		$GLOBALS['__test_db_routes'] = array(array('/SELECT COLUMN_DEFAULT/', $default));
		stream_setup_table();

		expect($alters())->toBe(array())
			->and($disabled())->toBe(array());
	}
});
