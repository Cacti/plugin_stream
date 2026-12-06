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

require_once(__DIR__ . '/constants.php');

/*
 * Up/down status of Stream Devices.  Cacti does not poll them, so a Stream
 * Device is up while its senders keep reporting and down once nothing has
 * arrived for longer than its timeout.
 */

/**
 * The timeouts offered by the Stream setting and the Device form.
 *
 * @return array Seconds => label.
 */
function stream_timeout_options(): array {
	return array(
		60   => __('%d Minute', 1, 'stream'),
		120  => __('%d Minutes', 2, 'stream'),
		300  => __('%d Minutes', 5, 'stream'),
		600  => __('%d Minutes', 10, 'stream'),
		900  => __('%d Minutes', 15, 'stream'),
		1800 => __('%d Minutes', 30, 'stream'),
		3600 => __('%d Hour', 1, 'stream'),
		7200 => __('%d Hours', 2, 'stream'),
	);
}

/**
 * Decides the status of Stream Devices from how long ago data arrived.
 *
 * @param array $devices         Rows of id, stream_timeout (0 uses the
 *                               default) and age: the seconds since data
 *                               last arrived, or null if none ever has.
 * @param int   $default_timeout The Stream setting, in seconds.
 *
 * @return array Rows of host_id, status (HOST_UP or HOST_DOWN) and message.
 *               Devices that never received data are left out, so they
 *               stay Unknown instead of going down as soon as they are
 *               created.
 */
function stream_device_status_rows(array $devices, int $default_timeout): array {
	$rows = array();

	foreach ($devices as $device) {
		if ($device['age'] === null || $device['age'] === '') {
			continue;
		}

		$timeout = (int) $device['stream_timeout'] > 0 ? (int) $device['stream_timeout'] : $default_timeout;
		$age     = max(0, (int) $device['age']);

		if ($age <= $timeout) {
			$rows[] = array(
				'host_id' => (int) $device['id'],
				'status'  => HOST_UP,
				'message' => sprintf('Stream data received %d seconds ago', $age),
			);
		} else {
			$rows[] = array(
				'host_id' => (int) $device['id'],
				'status'  => HOST_DOWN,
				'message' => sprintf('No Stream data received for %d seconds (timeout %d seconds)', $age, $timeout),
			);
		}
	}

	return $rows;
}

/**
 * Updates the status of the Stream Devices of a Data Collector through
 * Cacti's update_host_status(), so the Ping Failure and Recovery Counts,
 * availability statistics and Device DOWN/recovered events work as for
 * polled Devices.  Run once per polling cycle.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return array The number of Devices found up and down.
 */
function stream_update_device_status(int $poller_id): array {
	global $config;

	include_once($config['library_path'] . '/ping.php');

	$devices = db_fetch_assoc_prepared('SELECT h.id, h.stream_timeout,
		TIMESTAMPDIFF(SECOND, MAX(sh.last_received), NOW()) AS age
		FROM host AS h
		LEFT JOIN stream_hosts AS sh
		ON sh.host_id = h.id
		WHERE h.poller_id = ?
		AND h.availability_method = ?
		AND h.disabled = ""
		AND h.deleted = ""
		GROUP BY h.id, h.stream_timeout',
		array($poller_id, AVAIL_STREAM));

	$default = (int) read_config_option('stream_down_timeout');

	if ($default <= 0) {
		$default = 300;
	}

	$counts = array('up' => 0, 'down' => 0);

	foreach (stream_device_status_rows($devices, $default) as $row) {
		$ping = new Net_Ping();

		$ping->ping_status   = 0.000;
		$ping->ping_response = $row['message'];
		$ping->snmp_status   = 0.000;
		$ping->snmp_response = $row['message'];

		update_host_status($row['status'], $row['host_id'], $ping, AVAIL_STREAM, false);

		$counts[$row['status'] == HOST_UP ? 'up' : 'down']++;
	}

	return $counts;
}

/**
 * Copies the status of the Stream Devices of a remote Data Collector from
 * the main server into the collector's own host table.  Cacti pushes that
 * table's status to the main server every polling cycle, so it must hold the
 * same values.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return int The number of Devices copied.
 */
function stream_mirror_device_status(int $poller_id): int {
	global $local_db_cnn_id;

	if ($poller_id <= 1 || !is_object($local_db_cnn_id)) {
		return 0;
	}

	$devices = db_fetch_assoc_prepared('SELECT id, status, status_event_count, status_fail_date, status_rec_date,
		status_last_error, min_time, max_time, cur_time, avg_time, total_polls, failed_polls, availability
		FROM host
		WHERE poller_id = ?
		AND availability_method = ?
		AND deleted = ""',
		array($poller_id, AVAIL_STREAM));

	foreach ($devices as $d) {
		$id = array_shift($d);

		db_execute_prepared('UPDATE host
			SET status = ?, status_event_count = ?, status_fail_date = ?, status_rec_date = ?,
			status_last_error = ?, min_time = ?, max_time = ?, cur_time = ?, avg_time = ?,
			total_polls = ?, failed_polls = ?, availability = ?
			WHERE id = ?',
			array_merge(array_values($d), array($id)), true, $local_db_cnn_id);
	}

	return cacti_sizeof($devices);
}

/**
 * The Keep Latest Metric Values choices, in seconds.
 *
 * @return array Seconds => label.
 */
function stream_metrics_retention_options(): array {
	return array(
		3600   => __('1 Hour', 'stream'),
		21600  => __('%d Hours', 6, 'stream'),
		86400  => __('1 Day', 'stream'),
		259200 => __('%d Days', 3, 'stream'),
		604800 => __('1 Week', 'stream'),
	);
}

/**
 * How long the latest values of a metric that stops arriving are kept.
 *
 * @return int Seconds.
 */
function stream_metrics_retention(): int {
	$seconds = (int) read_config_option('stream_metrics_retention');

	return isset(stream_metrics_retention_options()[$seconds]) ? $seconds : 86400;
}

/**
 * The label of the Keep Latest Metric Values setting.
 *
 * @return string The label.
 */
function stream_metrics_retention_label(): string {
	return stream_metrics_retention_options()[stream_metrics_retention()];
}
