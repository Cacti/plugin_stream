#!/usr/bin/env php
<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2024 The Cacti Group                                 |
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
include_once(CACTI_PATH_LIBRARY . '/poller.php');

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

if ($config['poller_id'] == 1) {
	$last_start = read_config_option('stream_poller_laststart');

	if (empty($last_start)) {
		$last_start = time();
		$start      = time();
	}

	set_config_option('stream_poller_laststart', $start);

	update_stream_statistics();

	/* perform maintenance at midnight */
	if (date('z', $last_start) != date('z', $start)) {
		stream_maintenance();
	}
}

$end = microtime(true);

cacti_log(sprintf('STREAM STATS: Time:%0.2f', $end - $start), false, 'SYSTEM');

if (!$force) {
	unregister_process('stream', 'poller', $config['poller_id']);
}

function stream_maintenance() {
	db_execute('OPTIMIZE TABLE stream_metrics_last');
}

function update_stream_statistics() {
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

	/* detected classes */
	db_execute('INSERT INTO stream_classes_detected
		SELECT provider_id, class, GROUP_CONCAT(DISTINCT field), NOW() AS last_observed
		FROM stream_metrics_last
		GROUP BY provider_id, class
		ON DUPLICATE KEY UPDATE fields = VALUES(fields), last_observed = VALUES(last_observed)');
}

function stream_debug($message) {
	global $debug;

	if ($debug) {
		print "DEBUG: " . trim($message) . PHP_EOL;
	}
}

/**
 * display_version - displays version information
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Stream Poller, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays the usage of the function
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

