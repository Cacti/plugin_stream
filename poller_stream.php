#!/usr/bin/env php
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

require(__DIR__ . '/../../include/cli_check.php');
require_once($config['library_path'] . '/poller.php');
require_once($config['library_path'] . '/data_query.php');
require_once(__DIR__ . '/includes/functions.php');
require_once(__DIR__ . '/includes/data_query.php');
require_once(__DIR__ . '/includes/graphs.php');
require_once(__DIR__ . '/includes/status.php');
require_once(__DIR__ . '/includes/dashboard_data.php');
require_once(__DIR__ . '/includes/intropage.php');

stream_require_core_support('The Stream poller');

/* let PHP run just as long as it has to */
ini_set('max_execution_time', '0');

error_reporting(E_ALL);
$dir = __DIR__;
chdir($dir);

global $config, $database_default;

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$debug    = false;
$force    = false;
$start    = microtime(true);

/* the cycle this run belongs to, from when it started, for every row of the Dashboard's trends */
$cycle    = stream_dashboard_cycle((int) $start);

/* the main server's Dashboard tables, which the upgrade creates; a remote collector checks when it writes, on the main database */
$dashboard = $config['poller_id'] == 1 && stream_dashboard_ready();

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			list($arg, $value) = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--version':
			case '-V':
			case '-v':
				display_version();

				exit(0);
			case '--help':
			case '-H':
			case '-h':
				display_help();

				exit(0);
			case '--force':
				$force = true;

				break;
			case '--debug':
				$debug = true;

				break;
			default:
				print 'ERROR: Invalid Parameter ' . $parameter . PHP_EOL . PHP_EOL;
				display_help();

				exit(1);
		}
	}
}

stream_debug('Checking for Purge Actions');

/* silently end if the registered process is still running, or process table missing */
if (!$force) {
	if (!register_process_start('stream', 'poller', $config['poller_id'], 300)) {
		cacti_log('INFO: Another stream poller session is already running', false, 'MAINTENANCE', POLLER_VERBOSITY_LOW);

		exit(0);
	}
}

/* stream statistics cover every Data Collector, as they all write to the main server */
if ($config['poller_id'] == 1) {
	require_once(__DIR__ . '/includes/install.php');

	stream_recheck_templates();

	$last_start = read_config_option('stream_poller_laststart');
	if (empty($last_start)) {
		$last_start = time();
	}

	$start = time();

	set_config_option('stream_poller_laststart', $start);

	update_stream_statistics($dashboard ? $cycle : 0);

	/* latest values of metrics that stopped arriving */
	$purged = stream_metrics_last_purge();

	/* rows of senders that stopped reporting, whose names senders choose, once an hour */
	if (time() - (int) read_config_option('stream_prune_laststart') >= 3600) {
		set_config_option('stream_prune_laststart', time());

		$pruned = stream_prune_senders();

		stream_debug(sprintf('Pruned %d senders, %d links and %d classes', $pruned['hosts'], $pruned['links'], $pruned['classes']));
	}

	/* perform maintenance at midnight */
	if (date('z', $last_start) != date('z', $start)) {
		stream_maintenance();
	}
}

$reindexed  = 0;
$purged     = $purged ?? 0;
$graphs     = array('hosts' => 0, 'graphs' => 0);
$statsd     = 0;
$silent     = 0;
$status     = array('up' => 0, 'down' => 0);
$collectors = array('moved' => 0, 'escalated' => 0);

if (stream_use_main_database()) {
	/* stream devices move themselves to the data collector that receives their data, decided on the main server */
	if ($config['poller_id'] == 1) {
		$collectors = stream_collector_evaluate();
	}

	/* statsd values posted over HTTPS are aggregated between polling cycles */
	$statsd = stream_statsd_flush_http((int) $config['poller_id']);

	/* classes a Device reports for the first time are Enabled or Disabled before data queries and graphs read them */
	if ($config['poller_id'] == 1) {
		stream_classes_discover();

		/* each sender's metrics per class, which Data Streams > Classes and Device Rules read */
		if (stream_classes_ready()) {
			stream_class_summary_due();
		}

		/* the tags of senders that have not reported since the upgrade, for Device Rules; once each */
		stream_hosts_tags_backfill();

		/* the previous API Keys of gNMI Gateways whose grace period after a rotation ended */
		require_once(__DIR__ . '/includes/gnmi.php');
		stream_gnmi_expire_keys();
	}

	/* stream devices are not polled, so their data queries are re-run here when their instances change */
	$reindexed = stream_reindex_devices((int) $config['poller_id']);

	/* graphs are created where their data has arrived, on the main server for every Data Collector */
	if ($config['poller_id'] == 1) {
		$graphs = stream_create_graphs();
	}

	/* stream devices are up while their senders keep reporting */
	$status = stream_update_device_status((int) $config['poller_id']);

	stream_mirror_device_status((int) $config['poller_id']);

	/* polled devices with senders attached record whether their stream data arrives, which their Stream Availability combines with the poller's check */
	if ($config['poller_id'] == 1) {
		stream_availability_columns();

		stream_availability_backfill();

		stream_update_stream_state();
	}

	stream_mirror_stream_state((int) $config['poller_id']);

	/* thresholds of data sources that stopped receiving values show them as unknown */
	$silent = stream_poller_output_silent((int) $config['poller_id']);

	/* the Dashboard's whole-table aggregates, so its page views do not scan the tables */
	if ($config['poller_id'] == 1 && $dashboard) {
		stream_dashboard_snapshot_refresh();

		/* the Dashboard's Intropage panels stay registered; nothing is written while they are unchanged */
		stream_intropage_sync();
	}
} else {
	cacti_log(sprintf('NOTE: Data Collector %d is %s, so Stream Device status and data queries wait until it is online again.', $config['poller_id'], $config['connection']), false, 'STREAM', POLLER_VERBOSITY_MEDIUM);
}

$end = microtime(true);

/* what this cycle did, for the Dashboard's trends; written on the main database, where readiness is checked */
if (stream_use_main_database()) {
	stream_dashboard_record_poller($cycle, (int) $config['poller_id'], array(
		'runtime'       => $end - $start,
		'statsd'        => $statsd,
		'reindexed'     => $reindexed,
		'graph_devices' => $graphs['hosts'],
		'graphs'        => $graphs['graphs'],
		'purged'        => $purged,
		'silent'        => $silent,
		'moved'         => $collectors['moved'],
		'escalated'     => $collectors['escalated'],
	));
}

cacti_log(sprintf('STREAM STATS: Time:%0.2f StatsD:%d Reindexed:%d GraphDevices:%d GraphsCreated:%d MetricsPurged:%d DevicesUp:%d DevicesDown:%d SilentDataSources:%d DevicesMoved:%d DevicesEscalated:%d', $end - $start, $statsd, $reindexed, $graphs['hosts'], $graphs['graphs'], $purged, $status['up'], $status['down'], $silent, $collectors['moved'], $collectors['escalated']), false, 'SYSTEM');

if (!$force) {
	unregister_process('stream', 'poller', $config['poller_id']);
}

/**
 * Runs daily housekeeping on the Stream tables: rows of deleted data
 * sources, Devices and collectors, old collector events, and an OPTIMIZE
 * TABLE on stream_metrics_last.  Called from this script's main flow once
 * daily, on the primary poller, right after midnight.
 *
 * @return void
 */
function stream_maintenance() {
	db_execute('DELETE s
		FROM stream_data_source_status AS s
		LEFT JOIN data_local AS dl
		ON dl.id = s.local_data_id
		WHERE dl.id IS NULL');

	/* collectors that stopped hearing from a device a week ago, and devices that are gone, no longer matter */
	db_execute('DELETE c
		FROM stream_host_collectors AS c
		LEFT JOIN host AS h
		ON h.id = c.host_id
		WHERE h.id IS NULL
		OR GREATEST(c.last_received, c.last_stale) < UNIX_TIMESTAMP() - 604800');

	db_execute('DELETE s
		FROM stream_collector_state AS s
		LEFT JOIN host AS h
		ON h.id = s.host_id
		WHERE h.id IS NULL');

	db_execute('DELETE FROM stream_collector_events
		WHERE time < UNIX_TIMESTAMP() - 2592000');

	/* the Dashboard's trends beyond its longest timespan */
	if (stream_dashboard_ready()) {
		stream_dashboard_purge();
	}

	/* graphs of deleted Devices; a deleted graph of an existing Device stays recorded, so it is not created again */
	db_execute('DELETE g
		FROM stream_graphs AS g
		LEFT JOIN host AS h
		ON h.id = g.host_id
		WHERE h.id IS NULL');

	/* classes of deleted Devices and of deleted Device Rules */
	stream_classes_prune();

	db_execute('OPTIMIZE TABLE stream_metrics_last');
}

/**
 * Recomputes and stores rolling 5-minute feed/device/class/metric
 * statistics per provider and per receiver (into stream_providers and
 * stream_receivers), records the provider statistics of the cycle for the
 * Dashboard's trends, and refreshes the stream_classes_detected summary
 * table used to populate class/field selection UIs. Called from this
 * script's main flow on every run of the primary poller.
 *
 * @param int $cycle The cycle, aligned to the polling interval; 0 records
 *                   no trend.
 *
 * @return void
 */
function update_stream_statistics(int $cycle = 0) {
	$provider_stats = db_fetch_assoc("SELECT provider_id,
		COUNT(DISTINCT receiver_id) AS feeds,
		COUNT(*) AS records,
		COUNT(DISTINCT host) AS devices,
		SUM(CASE WHEN host_id = 0 THEN 1 ELSE 0 END) AS devices_unmanaged,
		COUNT(DISTINCT class) AS classes,
		COUNT(DISTINCT field) AS metrics,
		MAX(last_observed) AS last_observed
		FROM stream_metrics_last
		WHERE last_observed > now() - interval 5 minute
		GROUP BY provider_id");

	if (cacti_sizeof($provider_stats)) {
		foreach($provider_stats as $s) {
			db_execute_prepared('UPDATE stream_providers
				SET feeds = ?, devices = ?, devices_unmanaged = ?,
				records = ?, classes = ?, metrics = ?,
				last_observed = ?
				WHERE id = ?',
				array(
					$s['feeds'],
					$s['devices'],
					$s['devices_unmanaged'],
					$s['records'],
					$s['classes'],
					$s['metrics'],
					$s['last_observed'],
					$s['provider_id']
				)
			);
		}
	}

	if ($cycle > 0) {
		stream_dashboard_record_statistics($cycle, $provider_stats);
	}

	$receiver_stats = db_fetch_assoc("SELECT receiver_id,
		COUNT(*) AS records,
		COUNT(DISTINCT host) AS devices,
		SUM(CASE WHEN host_id = 0 THEN 1 ELSE 0 END) AS devices_unmanaged,
		COUNT(DISTINCT class) AS classes,
		COUNT(DISTINCT field) AS metrics,
		MAX(last_observed) AS last_observed
		FROM stream_metrics_last
		WHERE last_observed > now() - interval 5 minute
		GROUP BY receiver_id");

	if (cacti_sizeof($receiver_stats)) {
		foreach($receiver_stats as $s) {
			db_execute_prepared('UPDATE stream_receivers
				SET devices = ?, devices_unmanaged = ?,
				records = ?, classes = ?, metrics = ?,
				last_observed = ?
				WHERE id = ?',
				array(
					$s['devices'],
					$s['devices_unmanaged'],
					$s['records'],
					$s['classes'],
					$s['metrics'],
					$s['last_observed'],
					$s['receiver_id']
				)
			);
		}
	}

	/* detected classes, which read the whole table, once an hour */
	if (time() - (int) read_config_option('stream_classes_laststart') < 3600) {
		return;
	}

	set_config_option('stream_classes_laststart', time());

	db_execute('INSERT INTO stream_classes_detected
		SELECT provider_id, class, GROUP_CONCAT(DISTINCT field), NOW() AS last_observed
		FROM stream_metrics_last
		GROUP BY provider_id, class
		ON DUPLICATE KEY UPDATE fields = VALUES(fields), last_observed = VALUES(last_observed)');
}

/**
 * Writes $message to standard output, prefixed 'DEBUG:', when this
 * script was invoked with the '--debug' option. Called throughout this
 * script to trace progress.
 *
 * @param string $message The message to print when debugging is enabled.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled, set from this
 *                      script's own CLI argument parsing.
 */
function stream_debug($message) {
	global $debug;

	if ($debug) {
		print "DEBUG: " . trim($message) . PHP_EOL;
	}
}

/**
 * display_version - displays version information
 *
 * Called from this script's own CLI argument parsing when
 * '--version'/'-V'/'-v' is passed, and from display_help() before
 * printing usage text.
 *
 * @return void
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Stream Poller, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays the usage of the function
 *
 * Called from this script's own CLI argument parsing when
 * '--help'/'-H'/'-h' is passed, or when an unrecognized argument was
 * given.
 *
 * @return void
 */
function display_help() {
	display_version();

	print PHP_EOL;
	print 'usage: poller_stream.php [--force] [--debug]' . PHP_EOL . PHP_EOL;
	print 'Cacti\'s Stream Plugin Poller.  This poller is responsible for executing' . PHP_EOL;
	print 'periodic statistics gathering activities for the Stream plugin' . PHP_EOL . PHP_EOL;
	print 'Optional:' . PHP_EOL;
	print '    --force   - Force immediate execution, e.g. for testing.' . PHP_EOL;
	print '    --debug   - Display verbose output during execution.' . PHP_EOL . PHP_EOL;
}

