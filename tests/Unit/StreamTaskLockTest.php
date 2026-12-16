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
 * Unit coverage for includes/task_lock.php: Stream locks are tasks in
 * Cacti's process registry on a host-aware Cacti, and named locks otherwise.
 */

beforeAll(function () {
	if (!function_exists('register_process')) {
		function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
			$GLOBALS['__test_register_process'][] = array($tasktype, $taskname, $taskid, $pid, $timeout);

			return array_shift($GLOBALS['__test_register_process_returns']) ?? true;
		}
	}

	if (!function_exists('db_fetch_insert_id')) {
		function db_fetch_insert_id() {
			return $GLOBALS['__test_insert_id'] ?? 0;
		}
	}

	require_once __DIR__ . '/../../includes/task_lock.php';
});

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['__test_register_process']         = array();
	$GLOBALS['__test_register_process_returns'] = array();
	$GLOBALS['__test_insert_id']                = 0;
	$GLOBALS['stream_task_lock_clock']          = static fn (int $usec): float => 0.0;

	unset($GLOBALS['stream_task_registry_hostname'], $GLOBALS['stream_task_registry_converted'], $GLOBALS['stream_task_ids'], $GLOBALS['stream_lock_leases']);
});

afterEach(function () {
	unset($GLOBALS['stream_task_lock_clock'], $GLOBALS['stream_task_registry_hostname'], $GLOBALS['stream_task_registry_converted'], $GLOBALS['stream_task_ids'], $GLOBALS['stream_lock_leases'], $GLOBALS['stream_task_shutdown'], $GLOBALS['stream_task_shutdown_registrar']);
});

function stream_test_task_registry(): void {
	// Any defined function stands in for core's registry host name lookup
	$GLOBALS['stream_task_registry_hostname']  = 'gethostname';
	$GLOBALS['stream_task_registry_converted'] = true;
	$GLOBALS['stream_task_shutdown_registrar'] = static function (string $callback): void {
		$GLOBALS['__test_shutdown'][] = $callback;
	};
	$GLOBALS['__test_columns']['processes.hostname'] = true;
}

it('takes and releases a registry task on a host-aware Cacti, without a named lock', function () {
	stream_test_task_registry();
	$GLOBALS['__test_insert_id'] = 41;

	expect(stream_lock('upgrade', 'cacti_stream_upgrade', 0, 3600))->toBeTrue();

	stream_unlock('cacti_stream_upgrade');

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'DELETE FROM processes')));

	expect($GLOBALS['__test_register_process'])->toBe(array(array('stream_lock', 'upgrade', 0, getmypid(), 3600)))
		->and(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_contains((string) $sql, '_LOCK(')))->toBeEmpty()
		->and(end($deletes)['params'])->toBe(array(41, 'stream_lock', 'upgrade', 0))
		->and($GLOBALS['stream_lock_leases'] ?? array())->toBe(array());
});

it('reports a registry task another process holds as not taken', function () {
	stream_test_task_registry();
	$GLOBALS['__test_register_process_returns'] = array(false, false);

	expect(stream_lock('device_quota', 'cacti_stream_device_quota', 0, 60))->toBeFalse()
		->and(array_filter(array_column($GLOBALS['__test_db_calls'], 'sql'), fn ($sql) => str_contains((string) $sql, 'GET_LOCK')))->toBeEmpty();

	// Not held, so nothing is released
	stream_unlock('cacti_stream_device_quota');

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->not->toContain('SELECT RELEASE_LOCK(?)');
});

it('keeps the named lock on a Cacti without the host-aware registry', function () {
	$GLOBALS['__test_db_routes'] = array(array('/SELECT GET_LOCK/', 1));

	expect(stream_lock('device_quota', 'cacti_stream_device_quota', 10, 60))->toBeTrue();

	stream_unlock('cacti_stream_device_quota');

	expect($GLOBALS['__test_register_process'])->toBe(array())
		->and(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array('SELECT GET_LOCK(?, 10)', 'SELECT RELEASE_LOCK(?)'))
		->and(array_column($GLOBALS['__test_db_calls'], 'params'))->toBe(array(array('cacti_stream_device_quota'), array('cacti_stream_device_quota')));
});

it('releases a named lock as a named lock even when the registry becomes ready before the release', function () {
	$GLOBALS['__test_db_routes'] = array(array('/SELECT GET_LOCK/', 1));

	expect(stream_lock('device_abc', 'cacti_stream_device_abc', 10, 600))->toBeTrue();

	// Device creation loads more of Cacti between the lock and its release
	stream_test_task_registry();

	stream_unlock('cacti_stream_device_abc');

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array('SELECT GET_LOCK(?, 10)', 'SELECT RELEASE_LOCK(?)'))
		->and($GLOBALS['stream_lock_leases'])->toBe(array());
});

it('releases nothing for a named lock this process did not take', function () {
	$GLOBALS['__test_db_routes'] = array(array('/SELECT GET_LOCK/', 0));

	expect(stream_lock('device_quota', 'cacti_stream_device_quota', 10, 60))->toBeFalse();

	stream_unlock('cacti_stream_device_quota');

	expect(array_column($GLOBALS['__test_db_calls'], 'sql'))->toBe(array('SELECT GET_LOCK(?, 10)'));
});

it('loads the poller library before deciding, as the HTTPS receiver bootstrap does not', function () {
	global $config;

	$library = sys_get_temp_dir() . '/stream-task-lock-' . getmypid();
	$saved   = $config['library_path'] ?? null;

	@mkdir($library);
	file_put_contents($library . '/poller.php', '<?php $GLOBALS[\'__test_poller_loaded\'] = true;');

	$config['library_path'] = $library;

	try {
		// This stand-in library has no host-aware registry, so the named lock is kept
		expect(stream_task_registry_ready())->toBeFalse()
			->and($GLOBALS['__test_poller_loaded'] ?? false)->toBeTrue();
	} finally {
		$config['library_path'] = $saved;

		unlink($library . '/poller.php');
		rmdir($library);
		unset($GLOBALS['__test_poller_loaded']);
	}
});

it('takes a registry task over once its abandoned entry is swept', function () {
	stream_test_task_registry();
	$GLOBALS['__test_insert_id']                = 42;
	$GLOBALS['__test_register_process_returns'] = array(false, true);
	$GLOBALS['__test_db_affected_rows']         = array(1);

	expect(stream_task_lock('upgrade', 0, 0, 3600))->toBeTrue()
		->and($GLOBALS['__test_register_process'])->toHaveCount(2)
		->and($GLOBALS['stream_task_ids'])->toBe(array('upgrade:0' => 42));

	$sweep = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'UNIX_TIMESTAMP(started) + timeout')));

	expect($sweep[0]['params'])->toBe(array('stream_lock', 'upgrade', 0));
});

it('waits in quarter seconds for another holder, then gives up at the deadline', function () {
	stream_test_task_registry();
	$GLOBALS['__test_register_process_returns'] = array(false, false, false, false, false, false);
	$GLOBALS['__test_db_affected_rows']         = 0;
	$GLOBALS['__test_clock']                    = array('now' => 100.0, 'sleeps' => array());
	$GLOBALS['stream_task_lock_clock']          = static function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['__test_clock']['sleeps'][] = $usec;
			$GLOBALS['__test_clock']['now'] += $usec / 1000000;
		}

		return $GLOBALS['__test_clock']['now'];
	};

	expect(stream_task_lock('device_quota', 0, 1, 60))->toBeFalse()
		->and($GLOBALS['__test_clock']['sleeps'])->toBe(array(250000, 250000, 250000, 250000))
		->and($GLOBALS['__test_register_process'])->toHaveCount(5);

	unset($GLOBALS['__test_clock']);
});

it('reads the real clock', function () {
	$before = microtime(true);

	expect(stream_task_lock_clock(0))->toBeGreaterThanOrEqual($before);
});

it('releases no registry task this process does not hold', function () {
	expect(stream_task_unlock('upgrade', 0))->toBeFalse()
		->and($GLOBALS['__test_db_calls'])->toBe(array());
});

it('uses the registry only once the processes table is InnoDB with the unique task key', function (array|false $table, bool $ready) {
	$GLOBALS['stream_task_registry_hostname']        = 'gethostname';
	$GLOBALS['__test_columns']['processes.hostname'] = true;
	$GLOBALS['__test_db_routes']                     = array(array('/FROM information_schema\.TABLES/', $table));

	expect(stream_task_registry_ready())->toBe($ready)
		->and($GLOBALS['stream_task_registry_converted'])->toBe($ready);
})->with(array(
	'converted'           => array(array('ENGINE' => 'InnoDB', 'task_key' => 3), true),
	'still MEMORY'        => array(array('ENGINE' => 'MEMORY', 'task_key' => 0), false),
	'InnoDB, no task key' => array(array('ENGINE' => 'InnoDB', 'task_key' => 0), false),
	'query failed'        => array(false, false),
));

it('holds no task when the registry row id is unavailable, and says so', function () {
	stream_test_task_registry();
	$GLOBALS['__test_cacti_log'] = array();

	expect(stream_task_register('upgrade', 0, 3600))->toBeFalse()
		->and($GLOBALS['stream_task_ids'] ?? array())->toBe(array())
		->and($GLOBALS['__test_cacti_log'][0])->toContain('Stream task upgrade:0 was registered');
});

it('releases every registry task at shutdown and keeps the named lock leases', function () {
	stream_test_task_registry();
	$GLOBALS['__test_shutdown']    = array();
	$GLOBALS['__test_insert_id']   = 51;
	$GLOBALS['stream_lock_leases'] = array('cacti_stream_device_quota' => false);

	expect(stream_lock('upgrade', 'cacti_stream_upgrade', 0, 3600))->toBeTrue();

	$GLOBALS['__test_insert_id'] = 52;

	expect(stream_lock('dashboard_snapshot', 'cacti_stream_dashboard_snapshot', 0, 600))->toBeTrue()
		->and($GLOBALS['__test_shutdown'])->toBe(array('stream_task_release_all'));

	stream_task_release_all();

	$deletes = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_contains($call['sql'] ?? '', 'WHERE id = ?')));

	expect(array_column($deletes, 'params'))->toBe(array(array(51, 'stream_lock', 'upgrade', 0), array(52, 'stream_lock', 'dashboard_snapshot', 0)))
		->and($GLOBALS['stream_task_ids'])->toBe(array())
		->and($GLOBALS['stream_lock_leases'])->toBe(array('cacti_stream_device_quota' => false));
});
