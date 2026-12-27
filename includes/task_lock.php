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
 * Locks held in Cacti's process registry instead of a named lock.
 * Loaded by includes/core.php.
 */

if (!defined('STREAM_TASK_TYPE')) {
	// Kept apart from the 'stream' task type, which the receiver status pages list
	define('STREAM_TASK_TYPE', 'stream_lock');
}

/**
 * Take a Stream lock: a task in Cacti's process registry where that admits
 * one holder across a database cluster, and the named lock otherwise.
 * Release it with stream_unlock().
 *
 * @param string $task    Registry task name, at most 40 characters.
 * @param string $name    Named lock used where the registry cannot be.
 * @param int    $wait    Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout Seconds after which a registry entry counts as abandoned.
 *
 * @return bool Whether this process holds the lock.
 */
function stream_lock(string $task, string $name, int $wait, int $timeout): bool {
	$registered = stream_task_lock($task, 0, $wait, $timeout);

	if ($registered !== null) {
		if ($registered) {
			$GLOBALS['stream_lock_leases'][$name] = $task;
		}

		return $registered;
	}

	if ((int) db_fetch_cell_prepared('SELECT GET_LOCK(?, ' . max(0, $wait) . ')', array($name)) !== 1) {
		return false;
	}

	// Remembered so the release uses the same backend, whatever loads in between
	$GLOBALS['stream_lock_leases'][$name] = false;

	return true;
}

/**
 * Locks Devices against each other's graph creation and removal: the Stream
 * poller creates a Device's graphs while holding its lock, and every removal
 * of its graphs, data sources or classes takes it too, so neither works from
 * what the other is changing.  A process may take a Device it holds again;
 * Devices are locked in id order, so two processes cannot wait on each other.
 *
 * @param array $host_ids The Devices.
 * @param int   $wait     Seconds to wait for each Device; 0 tries once.
 *
 * @return array The Devices locked, to pass to stream_device_unlock().
 */
function stream_device_lock(array $host_ids, int $wait = 60): array {
	$ids  = array_values(array_unique(array_filter(array_map('intval', $host_ids))));
	$held = array();

	sort($ids);

	foreach ($ids as $host_id) {
		if (isset($GLOBALS['stream_device_locks'][$host_id])) {
			$GLOBALS['stream_device_locks'][$host_id]++;
			$held[] = $host_id;
		} elseif (stream_lock('graphs_' . $host_id, 'cacti_stream_graphs_' . $host_id, $wait, 600)) {
			$GLOBALS['stream_device_locks'][$host_id] = 1;
			$held[] = $host_id;
		}
	}

	return $held;
}

/**
 * Releases Devices taken by stream_device_lock().
 *
 * @param array $host_ids The Devices it returned.
 *
 * @return void
 */
function stream_device_unlock(array $host_ids): void {
	foreach ($host_ids as $host_id) {
		$host_id = (int) $host_id;

		if (!isset($GLOBALS['stream_device_locks'][$host_id])) {
			continue;
		}

		if (--$GLOBALS['stream_device_locks'][$host_id] <= 0) {
			unset($GLOBALS['stream_device_locks'][$host_id]);

			stream_unlock('cacti_stream_graphs_' . $host_id);
		}
	}
}

/**
 * Release a lock taken by stream_lock(), through the backend that took it.
 * A lock this process does not hold is left alone.
 *
 * @param string $name The named lock passed to stream_lock().
 *
 * @return void
 */
function stream_unlock(string $name): void {
	if (!array_key_exists($name, $GLOBALS['stream_lock_leases'] ?? array())) {
		return;
	}

	$task = $GLOBALS['stream_lock_leases'][$name];

	unset($GLOBALS['stream_lock_leases'][$name]);

	if ($task === false) {
		db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', array($name));
	} else {
		stream_task_unlock($task, 0);
	}
}

/**
 * Hold a Stream task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (Cacti/plugin_syslog#502). The registry admits one holder
 * across the cluster only on a host-aware Cacti (1.3.0 and later): its
 * processes table is InnoDB with a unique task key, register_process()
 * reports whether its insert won, and poller maintenance only prunes the
 * entries its own host registered. Cacti 1.2.x poller maintenance prunes
 * every entry whose pid is not running locally, including a live holder on
 * another host (Cacti/cacti#9360), so there the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. Cacti's poller maintenance
 * removes the entry of a holder that died on this host. An entry older than
 * $timeout seconds is retired as well, so $timeout must exceed the longest
 * legitimate run. A held task is released at shutdown if its holder did not
 * release it.
 *
 * @param string $task    Task name, unique among Stream locks.
 * @param int    $taskid  The instance of the task.
 * @param int    $wait    Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function stream_task_lock(string $task, int $taskid, int $wait, int $timeout): ?bool {
	if (!stream_task_registry_ready()) {
		return null;
	}

	$clock    = $GLOBALS['stream_task_lock_clock'] ?? 'stream_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (stream_task_register($task, $taskid, $timeout)) {
			return true;
		}

		$swept = db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
			array(STREAM_TASK_TYPE, $task, $taskid));

		if ($swept && db_affected_rows() > 0 && stream_task_register($task, $taskid, $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Pause, then read the time, for stream_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['stream_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function stream_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by stream_task_lock(). Only the entry this process
 * registered is removed, by its row id, so a holder whose entry was retired
 * cannot release its successor, even one with the same pid on another host.
 *
 * @param string $task   Task name passed to stream_task_lock().
 * @param int    $taskid Task id passed to stream_task_lock().
 *
 * @return bool Whether this process's entry was removed.
 */
function stream_task_unlock(string $task, int $taskid): bool {
	$key = $task . ':' . $taskid;
	$id  = $GLOBALS['stream_task_ids'][$key] ?? null;

	unset($GLOBALS['stream_task_ids'][$key]);

	if ($id === null) {
		return false;
	}

	return db_execute_prepared('DELETE FROM processes
		WHERE id = ?
		AND tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		array($id, STREAM_TASK_TYPE, $task, $taskid)) && db_affected_rows() > 0;
}

/**
 * Whether the registry can admit exactly one holder across a cluster: only
 * on a host-aware Cacti (cacti_process_registry_hostname(), Cacti 1.3.0 and
 * later) whose processes table carries the hostname column and has been
 * converted to InnoDB with the unique task key. A version number alone is not
 * enough, as a 1.3.0 development build can predate the host-aware registry.
 *
 * Unit tests name another function in $GLOBALS['stream_task_registry_hostname']
 * to stand in for cacti_process_registry_hostname().
 *
 * @return bool
 */
function stream_task_registry_ready(): bool {
	global $config;

	$host = $GLOBALS['stream_task_registry_hostname'] ?? 'cacti_process_registry_hostname';

	// The HTTPS receiver's bootstrap does not load the poller library; without it this request would pick named locks while CLI receivers use the registry
	if (!function_exists($host) && $host === 'cacti_process_registry_hostname' && !empty($config['library_path']) && is_readable($config['library_path'] . '/poller.php')) {
		require_once($config['library_path'] . '/poller.php');
	}

	// Cacti 1.2.x prunes other hosts' live entries (Cacti/cacti#9360), so it keeps the named lock
	if (!function_exists($host)) {
		return false;
	}

	return stream_task_registry_converted() && db_column_exists('processes', 'hostname');
}

/**
 * Whether the processes table is InnoDB with the unique `task` key. The
 * answer is cached for the process in $GLOBALS['stream_task_registry_converted'];
 * unset it to check again.
 *
 * @return bool
 */
function stream_task_registry_converted(): bool {
	if (!isset($GLOBALS['stream_task_registry_converted'])) {
		$table = db_fetch_row("SELECT t.ENGINE,
			(SELECT COUNT(*)
				FROM information_schema.STATISTICS AS s
				WHERE s.TABLE_SCHEMA = t.TABLE_SCHEMA
				AND s.TABLE_NAME = t.TABLE_NAME
				AND s.INDEX_NAME = 'task'
				AND s.NON_UNIQUE = 0) AS task_key
			FROM information_schema.TABLES AS t
			WHERE t.TABLE_SCHEMA = SCHEMA()
			AND t.TABLE_NAME = 'processes'");

		$engine   = is_array($table) ? (string) ($table['ENGINE'] ?? '') : '';
		$task_key = is_array($table) ? (int) ($table['task_key'] ?? 0) : 0;

		$GLOBALS['stream_task_registry_converted'] = strcasecmp($engine, 'InnoDB') === 0 && $task_key === 3;
	}

	return (bool) $GLOBALS['stream_task_registry_converted'];
}

/**
 * Register this process on a task and keep the row id it was given, which
 * identifies this holder for release. The first task held installs
 * stream_task_release_all() as a shutdown function.
 *
 * @param string $task    Task name.
 * @param int    $taskid  Task id.
 * @param int    $timeout Seconds after which the entry counts as abandoned.
 *
 * @return bool True only when this insert won.
 */
function stream_task_register(string $task, int $taskid, int $timeout): bool {
	if (!register_process(STREAM_TASK_TYPE, $task, $taskid, (int) getmypid(), $timeout)) {
		return false;
	}

	// The id of this connection's own insert: a read back could see a successor's row, or a lagging replica.
	$id = (int) db_fetch_insert_id();

	if ($id <= 0) {
		// Nothing identifies the row safely, so it is left for the timeout, or for poller maintenance once this process exits.
		cacti_log(sprintf('WARNING: Stream task %s:%d was registered, but its process registry row id is unavailable.', $task, $taskid), false, 'STREAM');

		return false;
	}

	$GLOBALS['stream_task_ids'][$task . ':' . $taskid] = $id;

	if (empty($GLOBALS['stream_task_shutdown'])) {
		$registrar = $GLOBALS['stream_task_shutdown_registrar'] ?? 'register_shutdown_function';

		$registrar('stream_task_release_all');

		$GLOBALS['stream_task_shutdown'] = true;
	}

	return true;
}

/**
 * Release every task this process still holds. Installed as a shutdown
 * function, so a holder that exits on an error or without its own release
 * does not leave its entry for the timeout.
 *
 * @return void
 */
function stream_task_release_all(): void {
	foreach (array_keys($GLOBALS['stream_task_ids'] ?? array()) as $key) {
		list($task, $taskid) = explode(':', (string) $key, 2);

		stream_task_unlock($task, (int) $taskid);
	}

	// Named locks end with the connection; only the registry leases are gone
	$GLOBALS['stream_lock_leases'] = array_filter($GLOBALS['stream_lock_leases'] ?? array(), fn ($lease) => $lease === false);
}
