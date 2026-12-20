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
 * Unit coverage for the Data Streams Dashboard's Intropage panels: their
 * definitions, the registration sync and its cleanup, and the panel render
 * guarded by the Data Stream Administration realm.
 *
 * Intropage's registration API comes from a stand-in
 * plugins/intropage/includes/registration.php under a temporary Cacti root.
 * The first test needs it not loaded yet; PHP cannot unload it afterwards.
 */

/**
 * The stand-in Cacti root holding plugins/intropage, written once per process.
 *
 * @return string The root.
 */
function stream_test_intropage_root(): string {
	$root = sys_get_temp_dir() . '/stream-intropage-' . getmypid();
	$file = $root . '/plugins/intropage/includes/registration.php';

	if (!is_file($file)) {
		@mkdir(dirname($file), 0777, true);

		file_put_contents($file, '<?php
			function intropage_get_panel_registrations($plugin) { return $GLOBALS["stream_test_ip"]["registered"]; }
			function intropage_register_panel($panel) { $GLOBALS["stream_test_ip"]["calls"][] = array("register", $panel); return $GLOBALS["stream_test_ip"]["result"]; }
			function intropage_update_panel_registration($id, $fields) { $GLOBALS["stream_test_ip"]["calls"][] = array("update", $id, isset($fields["enabled"])); return true; }
			function intropage_unregister_panel($id) { $GLOBALS["stream_test_ip"]["calls"][] = array("unregister", $id); return true; }
			function intropage_unregister_plugin_panels($plugin) { $GLOBALS["stream_test_ip"]["calls"][] = array("unregister_plugin", $plugin); return 1; }
			function save_panel_result($panel, $user_id) { $GLOBALS["stream_test_ip"]["saved"][] = array($panel, $user_id); }
		');
	}

	return $root;
}

/**
 * Runs a callable with base_path pointing at the stand-in Cacti root, so the
 * plugin finds Intropage there.
 *
 * @param callable $work What to run.
 *
 * @return mixed What it returned.
 */
function stream_test_with_intropage(callable $work) {
	$real = $GLOBALS['config']['base_path'];

	$GLOBALS['config']['base_path'] = stream_test_intropage_root();

	try {
		return $work();
	} finally {
		$GLOBALS['config']['base_path'] = $real;
	}
}

beforeAll(function () {
	if (!defined('HOST_RECOVERING')) {
		define('HOST_RECOVERING', 2);
	}

	if (!function_exists('number_format_i18n')) {
		function number_format_i18n($number, $decimals = 0) {
			return number_format((float) $number, (int) $decimals);
		}
	}

	if (!function_exists('db_table_exists')) {
		function db_table_exists($table, $log = true, $db_conn = false) {
			return !empty($GLOBALS['__test_tables'][$table]);
		}
	}

	require_once __DIR__ . '/../../includes/intropage.php';
});

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['stream_test_ip'] = array('registered' => array(), 'result' => true, 'calls' => array(), 'saved' => array());
});

afterEach(function () {
	unset($GLOBALS['__test_tables']);

	stream_test_reset_db();
});

afterAll(function () {
	$root = sys_get_temp_dir() . '/stream-intropage-' . getmypid();

	@unlink($root . '/plugins/intropage/includes/registration.php');
	@rmdir($root . '/plugins/intropage/includes');
	@rmdir($root . '/plugins/intropage');
	@rmdir($root . '/plugins');
	@rmdir($root);
});

it('does nothing without Intropage', function () {
	if (function_exists('intropage_register_panel')) {
		$this->markTestSkipped('Intropage\'s registration API was loaded by an earlier test in this process.');
	}

	stream_intropage_sync(true);
	stream_intropage_unregister();

	expect($GLOBALS['stream_test_ip']['calls'])->toBe(array());
	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array("DELETE FROM settings\n\t\tWHERE name = ?"));
});

it('registers each offered Dashboard card as a per-user Intropage panel', function () {
	stream_test_with_intropage(fn () => stream_intropage_sync());

	$panels = array_column(array_filter($GLOBALS['stream_test_ip']['calls'], fn ($call) => $call[0] === 'register'), 1);

	expect(array_column($panels, 'panel_id'))->toBe(array_map(fn ($key) => 'stream_dash_' . $key, stream_intropage_cards()));

	foreach ($panels as $panel) {
		expect($panel['plugin'])->toBe('stream');
		expect($panel['level'])->toBe(1);
		expect($panel['update_func'])->toBe('stream_intropage_update');
		expect($panel['include_file'])->toBe('plugins/stream/includes/intropage.php');
		expect(strlen($panel['name']))->toBeLessThanOrEqual(30);
		expect(strlen($panel['description']))->toBeLessThanOrEqual(200);
		expect(preg_match('/^[a-z0-9_]{1,50}$/', $panel['panel_id']))->toBe(1);
	}

	expect($panels[0]['width'])->toBe('half-panel');
	expect($panels[1]['width'])->toBe('quarter-panel');
	expect($GLOBALS['__test_config']['stream_intropage_sync'])->toBe(stream_intropage_hash(stream_intropage_panels()));
});

it('registers again only when the panels changed, keeps disabled ones disabled and withdraws old ones', function () {
	$panels = stream_intropage_panels();

	foreach ($panels as $panel) {
		$GLOBALS['stream_test_ip']['registered'][] = array('panel_id' => $panel['panel_id'], 'enabled' => 1);
	}

	$GLOBALS['__test_config']['stream_intropage_sync'] = stream_intropage_hash($panels);

	stream_test_with_intropage(fn () => stream_intropage_sync());

	expect($GLOBALS['stream_test_ip']['calls'])->toBe(array());

	$GLOBALS['stream_test_ip']['registered'][1]['enabled'] = 0;
	$GLOBALS['stream_test_ip']['registered'][]             = array('panel_id' => 'stream_dash_gone', 'enabled' => 1);

	stream_test_with_intropage(fn () => stream_intropage_sync());

	$calls = $GLOBALS['stream_test_ip']['calls'];

	expect(array_values(array_filter($calls, fn ($call) => $call[0] === 'update')))->toBe(array(array('update', $panels[1]['panel_id'], false)));
	expect(array_values(array_filter($calls, fn ($call) => $call[0] === 'unregister')))->toBe(array(array('unregister', 'stream_dash_gone')));
	expect(array_filter($calls, fn ($call) => $call[0] === 'register'))->toHaveCount(cacti_sizeof($panels) - 1);
});

it('keeps the sync state unrecorded when Intropage refuses a panel, so the next poll tries again', function () {
	$GLOBALS['stream_test_ip']['result'] = array('The name is too long.');

	stream_test_with_intropage(fn () => stream_intropage_sync(true));

	expect($GLOBALS['__test_config']['stream_intropage_sync'] ?? null)->toBeNull();
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Unable to register the Intropage panel stream_dash_overview');
});

it('withdraws its panels and forgets the sync state on uninstall', function () {
	stream_test_with_intropage(fn () => stream_intropage_unregister());

	expect($GLOBALS['stream_test_ip']['calls'])->toBe(array(array('unregister_plugin', 'stream')));
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array('stream_intropage_sync'));
});

it('shows a panel only to users with the Data Stream Administration realm', function () {
	expect(stream_intropage_realm_allowed(0))->toBeFalse();
	expect(stream_intropage_realm_allowed(5))->toBeFalse();

	$GLOBALS['__test_db_routes'] = array(array('/FROM plugin_realms/', function ($sql, $params) {
		expect($params)->toBe(array('stream', 'stream_dashboard.php'));

		return '7';
	}));

	expect(stream_intropage_realm_allowed(5))->toBeTrue();

	$GLOBALS['__test_db_routes'] = array();

	stream_intropage_update(array('panel_id' => 'stream_dash_overview', 'id' => 3), 5);

	$saved = $GLOBALS['stream_test_ip']['saved'][0];

	expect($saved[1])->toBe(5);
	expect($saved[0]['alarm'])->toBe('grey');
	expect($saved[0]['data'])->toContain('Data Stream Administration permission');
	expect($saved[0]['data'])->not->toContain('ccTiles');
});

it('renders a panel from the Dashboard card, with its alarm and a link to the Dashboard', function () {
	stream_test_load_card_api();
	stream_test_dashboard_data();

	$GLOBALS['__test_tables']   = array('stream_statistics_history' => true, 'stream_poller_history' => true, 'stream_dashboard_cache' => true, 'processes' => true);
	$GLOBALS['__test_db_routes'][] = array('/FROM plugin_realms/', '7');

	stream_intropage_update(array('panel_id' => 'stream_dash_overview', 'id' => 3), 5);
	stream_intropage_update(array('panel_id' => 'stream_dash_nope', 'id' => 4), 5);

	$overview = $GLOBALS['stream_test_ip']['saved'][0][0];
	$unknown  = $GLOBALS['stream_test_ip']['saved'][1][0];

	expect($overview['alarm'])->toBe('red');
	expect($overview['data'])->toContain('class="streamIntropagePanel"')->toContain('ccTiles')->toContain('plugins/stream/stream_dashboard.php')->toContain('stream_dashboard.css?v=');
	expect($overview['data'])->not->toContain('ccCardHeader');
	expect($unknown['alarm'])->toBe('grey');
	expect($unknown['data'])->toContain('no longer available');

	expect(stream_intropage_alarm('warn'))->toBe('yellow');
	expect(stream_intropage_alarm('up'))->toBe('green');
	expect(stream_intropage_card_key('thold_dash_overview'))->toBe('');
});

it('shows a waiting notice until the upgrade has created the Dashboard tables', function () {
	$GLOBALS['__test_tables'] = array();

	expect(stream_intropage_render('overview')['data'])->toContain('waiting for the Data Streams upgrade');
});
