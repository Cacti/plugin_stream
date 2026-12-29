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
 * Unit coverage for plugin_stream_check_upgrade() in setup.php: the
 * page-guard, the no-drift branch, and the version-drift branch (which
 * updates plugin_config and re-runs table setup).
 */

beforeAll(function () {
	// Cacti reads the realms at the start of a request; the plugin reads them again after registering its own
	if (!function_exists('api_plugin_load_realms')) {
		function api_plugin_load_realms() {
			$GLOBALS['__test_realms_loaded'] = ($GLOBALS['__test_realms_loaded'] ?? 0) + 1;
		}
	}

	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']                     = array();
	$GLOBALS['__test_current_page']                 = '';
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
});

it('does nothing on a page that does not need the version check', function () {
	test_set_current_page('graphs.php');

	plugin_stream_check_upgrade();

	expect($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('does nothing further when the stored version already matches', function () {
	$info = plugin_stream_version();

	test_set_current_page('stream.php');
	stream_test_set_db_fetch_cell_prepared_return($info['version']);
	$GLOBALS['__test_config']['stream_schema_version'] = $info['version'];
	$GLOBALS['__test_config']['stream_upgrade_code']   = $info['version'];
	$GLOBALS['__test_config']['stream_realm_files']    = md5(implode(',', stream_realm_files()));
	$GLOBALS['__test_registered_realms']               = array();

	plugin_stream_check_upgrade();

	unset($GLOBALS['__test_config']['stream_schema_version'], $GLOBALS['__test_config']['stream_upgrade_code'], $GLOBALS['__test_config']['stream_realm_files']);

	$writes = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared';
	});

	expect($writes)->toBeEmpty()
		->and($GLOBALS['__test_registered_realms'])->toBeEmpty();
});

it('registers its realm again when a page was added without a version change', function () {
	$info = plugin_stream_version();

	test_set_current_page('stream_classes.php');
	stream_test_set_db_fetch_cell_prepared_return($info['version']);
	$GLOBALS['__test_config']['stream_schema_version'] = $info['version'];
	$GLOBALS['__test_config']['stream_upgrade_code']   = $info['version'];
	$GLOBALS['__test_config']['stream_realm_files']    = md5('stream_devices.php');
	$GLOBALS['__test_registered_realms']               = array();

	plugin_stream_check_upgrade();

	expect($GLOBALS['__test_registered_realms'])->toHaveCount(1)
		->and(explode(',', $GLOBALS['__test_registered_realms'][0]['file']))->toContain('stream_classes.php')
		->and($GLOBALS['__test_config']['stream_realm_files'])->toBe(md5(implode(',', stream_realm_files())));

	unset($GLOBALS['__test_config']['stream_schema_version'], $GLOBALS['__test_config']['stream_upgrade_code'], $GLOBALS['__test_config']['stream_realm_files']);
});

it('updates plugin_config and re-runs table setup when the version drifts', function () {
	$realBase = $GLOBALS['config']['base_path'];
	$info     = plugin_stream_version();

	// Load the relocated schema library from the real checkout so its functions
	// are defined before we sandbox base_path for the upgrade-time prune.
	require_once $realBase . '/plugins/stream/includes/database.php';

	test_set_current_page('plugins.php');
	stream_test_set_db_fetch_cell_prepared_return('0.0.0');
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));

	// Sandbox base_path (a copy of the real INFO keeps the asserted params
	// identical) so the prune runs against a throwaway tree, never the checkout.
	$base = sys_get_temp_dir() . '/stream-upg-' . uniqid();
	mkdir($base . '/plugins/stream/includes', 0777, true);
	copy($realBase . '/plugins/stream/INFO', $base . '/plugins/stream/INFO');
	file_put_contents($base . '/plugins/stream/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		plugin_stream_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $realBase;
	}

	$updates = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}));

	expect($updates)->toHaveCount(1);
	expect($updates[0]['params'])->toBe(array(
		$info['version'],
		$info['longname'],
		$info['author'],
		$info['homepage'],
		$info['name'],
	));

	$tableCreates = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	});

	expect($tableCreates)->not->toBeEmpty();
	expect($GLOBALS['__test_config']['stream_schema_version'])->toBe($info['version']);
	expect($GLOBALS['__test_config']['stream_upgrade_code'])->toBe($info['version']);

	unset($GLOBALS['__test_config']['stream_schema_version'], $GLOBALS['__test_config']['stream_upgrade_code']);
	$GLOBALS['__test_db_routes'] = array();
});

it('runs an upgrade again when the version was stamped but the upgrade did not finish', function () {
	$info = plugin_stream_version();

	require_once $GLOBALS['config']['base_path'] . '/plugins/stream/includes/database.php';

	test_set_current_page('stream.php');
	stream_test_set_db_fetch_cell_prepared_return($info['version']);

	// Another request holds the upgrade lock
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 0));

	plugin_stream_check_upgrade();

	expect(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	}))->toBeEmpty();

	// The lock is free: setup runs again, plugin_config is left as it is, and the upgrade is recorded as finished
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));

	$base = sys_get_temp_dir() . '/stream-upg-' . uniqid();
	$real = $GLOBALS['config']['base_path'];
	mkdir($base . '/plugins/stream/includes', 0777, true);
	copy($real . '/plugins/stream/INFO', $base . '/plugins/stream/INFO');
	file_put_contents($base . '/plugins/stream/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		// One class write fails. Release the upgrade lock but leave the version pending.
		unset($GLOBALS['__test_config']['stream_classes_seeded']);
		$GLOBALS['__test_db_routes'][] = ['/SELECT DISTINCT host_id, class\s+FROM stream_metrics_last/', [['host_id' => 7, 'class' => 'cpu']]];
		$GLOBALS['__test_db_execute_result'] = fn ($sql) => !str_contains($sql, 'INSERT IGNORE INTO stream_device_classes');

		plugin_stream_check_upgrade();

		expect($GLOBALS['__test_config']['stream_schema_version'] ?? null)->toBeNull()
			->and($GLOBALS['__test_config']['stream_upgrade_code'] ?? null)->toBeNull()
			->and(preg_grep('/RELEASE_LOCK/', array_column($GLOBALS['__test_db_calls'], 'sql')))->toHaveCount(1);

		$GLOBALS['__test_db_calls']          = [];
		$GLOBALS['__test_db_execute_result'] = true;
		plugin_stream_check_upgrade();
	} finally {
		$GLOBALS['__test_db_execute_result'] = true;
		$GLOBALS['config']['base_path']      = $real;
	}

	$calls = $GLOBALS['__test_db_calls'];

	expect(array_filter($calls, function ($call) {
		return $call['fn'] === 'api_plugin_db_table_create';
	}))->not->toBeEmpty();
	expect(array_filter($calls, function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'UPDATE plugin_config') !== false;
	}))->toBeEmpty();
	expect(array_filter($calls, function ($call) {
		return strpos($call['sql'] ?? '', 'RELEASE_LOCK') !== false;
	}))->toHaveCount(1);
	expect($GLOBALS['__test_config']['stream_schema_version'])->toBe($info['version']);
	expect($GLOBALS['__test_config']['stream_upgrade_code'])->toBe($info['version']);

	unset($GLOBALS['__test_config']['stream_schema_version'], $GLOBALS['__test_config']['stream_upgrade_code']);
	$GLOBALS['__test_db_routes'] = array();
});

it('keeps the version of its upgrade code equal to INFO, so a release bumps them together', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/stream/includes/database.php';

	$info = plugin_stream_version();

	expect(stream_running_versions())->toBe(array('setup' => $info['version'], 'database' => $info['version']));
});

it('leaves the upgrade to a later request while PHP still runs the code of another version', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/stream/includes/database.php';

	test_set_current_page('stream_dashboard.php');
	stream_test_set_db_fetch_cell_prepared_return('1.2.5');
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));
	$GLOBALS['__test_cacti_log'] = array();

	// INFO already names a newer version than the code that is running
	$real = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/stream-upg-' . uniqid();
	mkdir($base . '/plugins/stream/includes', 0777, true);
	file_put_contents($base . '/plugins/stream/includes/database.php', "<?php\n");
	file_put_contents($base . '/plugins/stream/INFO', str_replace('version = ' . STREAM_SETUP_VERSION, 'version = 99.0.0', (string) file_get_contents($real . '/plugins/stream/INFO')));
	$GLOBALS['config']['base_path'] = $base;

	try {
		plugin_stream_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $real;
	}

	$calls = $GLOBALS['__test_db_calls'];

	expect(array_filter($calls, fn ($call) => $call['fn'] === 'api_plugin_db_table_create'))->toBeEmpty();
	expect(array_filter($calls, fn ($call) => str_contains($call['sql'] ?? '', 'GET_LOCK') || str_contains($call['sql'] ?? '', 'UPDATE plugin_config')))->toBeEmpty();
	expect($GLOBALS['__test_config']['stream_schema_version'] ?? null)->toBeNull();
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Stream plugin files are version 99.0.0, but PHP still runs the code of version ' . STREAM_SETUP_VERSION);

	$GLOBALS['__test_db_routes'] = array();
});

it('checks for an upgrade on every page of the plugin, not only the console', function () {
	foreach (array('stream_dashboard.php', 'stream_devices.php', 'index.php') as $page) {
		$GLOBALS['__test_db_calls'] = array();

		test_set_current_page($page);
		plugin_stream_check_upgrade();

		expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'FROM plugin_config')))->toHaveCount(1);
	}

	foreach (array('graphs.php', 'stream_receiver.php', 'poller_stream.php') as $page) {
		$GLOBALS['__test_db_calls'] = array();

		test_set_current_page($page);
		plugin_stream_check_upgrade();

		expect($GLOBALS['__test_db_calls'])->toBeEmpty();
	}
});

it('reads the realms again after registering its own, so the page being opened is allowed at once', function () {
	$GLOBALS['__test_registered_realms'] = array();
	$GLOBALS['__test_realms_loaded']     = 0;

	stream_setup_realm();

	expect($GLOBALS['__test_registered_realms'])->toHaveCount(1);
	expect(explode(',', $GLOBALS['__test_registered_realms'][0]['file']))->toBe(stream_realm_files());
	expect($GLOBALS['__test_realms_loaded'])->toBe(1);
});

it('upgrades again when older cached code stamped the version without the code marker', function () {
	$info = plugin_stream_version();

	require_once $GLOBALS['config']['base_path'] . '/plugins/stream/includes/database.php';

	// what 1.2.6 code, still in the opcode cache, leaves after reading the new INFO
	test_set_current_page('stream_dashboard.php');
	stream_test_set_db_fetch_cell_prepared_return($info['version']);
	$GLOBALS['__test_config']['stream_schema_version'] = $info['version'];
	unset($GLOBALS['__test_config']['stream_upgrade_code']);
	$GLOBALS['__test_db_routes'] = array(array('/GET_LOCK/', 1));

	$real = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/stream-upg-' . uniqid();
	mkdir($base . '/plugins/stream/includes', 0777, true);
	copy($real . '/plugins/stream/INFO', $base . '/plugins/stream/INFO');
	file_put_contents($base . '/plugins/stream/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	try {
		plugin_stream_check_upgrade();
	} finally {
		$GLOBALS['config']['base_path'] = $real;
	}

	expect(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'api_plugin_db_table_create'))->not->toBeEmpty();
	expect($GLOBALS['__test_config']['stream_upgrade_code'])->toBe($info['version']);

	unset($GLOBALS['__test_config']['stream_schema_version'], $GLOBALS['__test_config']['stream_upgrade_code']);
	$GLOBALS['__test_db_routes'] = array();
});

it('upgrades an install recorded at the 1.3 release once, importing its new templates', function () {
	require_once $GLOBALS['config']['base_path'] . '/plugins/stream/includes/database.php';

	$recorded = '1.3';
	$config   = $GLOBALS['__test_config'] ?? array();

	$GLOBALS['__test_config']['stream_schema_version'] = $recorded;
	$GLOBALS['__test_config']['stream_upgrade_code']   = $recorded;
	$GLOBALS['__test_config']['path_php_binary']       = PHP_BINARY;

	// plugin_config holds what the last upgrade wrote to it
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM plugin_config/', function () use (&$recorded) {
			return $recorded;
		}),
		array('/GET_LOCK/', 1),
	);

	$real = $GLOBALS['config']['base_path'];
	$base = sys_get_temp_dir() . '/stream-upg-' . uniqid();
	mkdir($base . '/plugins/stream/includes', 0777, true);
	copy($real . '/plugins/stream/INFO', $base . '/plugins/stream/INFO');
	file_put_contents($base . '/plugins/stream/includes/database.php', "<?php\n");
	$GLOBALS['config']['base_path'] = $base;

	$upgrade = function () use (&$recorded): array {
		$GLOBALS['__test_db_calls'] = array();
		test_set_current_page('stream.php');
		plugin_stream_check_upgrade();

		foreach ($GLOBALS['__test_db_calls'] as $call) {
			if (str_contains($call['sql'] ?? '', 'UPDATE plugin_config')) {
				$recorded = $call['params'][0];
			}
		}

		return array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'exec_background'));
	};

	try {
		$first  = $upgrade();
		$second = $upgrade();
		$writes = array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared');
		$info   = plugin_stream_version();
		$stamp  = $GLOBALS['__test_config']['stream_upgrade_code'];
	} finally {
		$GLOBALS['config']['base_path'] = $real;
		$GLOBALS['__test_config']       = $config;
		$GLOBALS['__test_db_routes']    = array();
	}

	expect($first)->toHaveCount(1)
		->and($first[0]['args'])->toContain('stream_import_templates.php')->toContain('--pending')
		->and($recorded)->toBe($info['version'])
		->and($stamp)->toBe($info['version'])
		->and($second)->toBeEmpty()
		->and($writes)->toBeEmpty();
});
