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
 * Up/down status of Stream Devices.  Cacti does not poll them, so a Stream
 * Device is up while its senders keep reporting and down once nothing has
 * arrived for longer than its timeout.
 */

// Cacti 1.2.32 and 1.3.0 define these with the host Stream Availability columns
if (!defined('STREAM_AVAIL_NONE')) {
	define('STREAM_AVAIL_NONE', 0);
	define('STREAM_AVAIL_AND', 1);
	define('STREAM_AVAIL_OR', 2);
}

if (!defined('STREAM_STATE_UNKNOWN')) {
	define('STREAM_STATE_UNKNOWN', 0);
	define('STREAM_STATE_RECEIVING', 1);
	define('STREAM_STATE_SILENT', 2);
}

/**
 * The data input methods of Stream data sources, Stream Data and Stream Data
 * (Indexed), as a list for IN ().
 *
 * @return string The ids, or 0 when neither is installed.
 */
function stream_data_source_inputs(): string {
	$inputs = array_column(db_fetch_assoc("SELECT id FROM data_input WHERE hash IN ('7ed649bfa9cd627d7482b7700e88db53', '8489967af7ec4addacc6a67ca4e36c16')") ?: [], 'id');

	return cacti_sizeof($inputs) ? implode(', ', array_map('intval', $inputs)) : '0';
}

/**
 * The SQL that works out a data source's state: device_disabled, never,
 * device_down, orphaned, silent or receiving.  A disabled Device's values
 * are discarded, as Cacti collects nothing for it.  A data source that has
 * received nothing for longer than its Device's timeout is orphaned while
 * the Device's sender still reports, as when a sender stops sending a
 * class or an instance, and silent when the sender stopped too.  A sender's
 * last report is recorded at most once a minute, so it counts as reporting
 * for a minute past the timeout.
 *
 * @param int $default The Stream Device Down Timeout setting, in seconds.
 *
 * @return string The SQL expression.
 */
function stream_data_source_state_sql(int $default): string {
	$timeout = 'IF(h.stream_timeout > 0, h.stream_timeout, ' . $default . ')';

	return 'CASE
		WHEN h.disabled = "on" THEN "device_disabled"
		WHEN s.local_data_id IS NULL THEN "never"
		WHEN h.status = ' . HOST_DOWN . ' THEN "device_down"
		WHEN TIMESTAMPDIFF(SECOND, s.last_received, NOW()) > ' . $timeout . ' THEN
			IF(EXISTS (SELECT 1
				FROM stream_hosts AS shs
				WHERE shs.host_id = h.id
				AND shs.last_received > NOW() - INTERVAL (' . $timeout . ' + 60) SECOND), "orphaned", "silent")
		ELSE "receiving"
		END';
}

/**
 * The states whose data sources can be removed here: those that stopped
 * receiving, and those that never received a value.
 *
 * @return array The states.
 */
function stream_data_source_removable_states(): array {
	return array('orphaned', 'silent', 'never');
}

/**
 * Picks, of posted data source ids, the Stream data sources that are still
 * Orphaned, Silent or Never Received, so a page left open cannot remove
 * one that has started receiving.
 *
 * @param array $ids   The data sources.
 * @param array $hosts Expected Device by data source id when rechecking under lock.
 *
 * @return array The removable ids.
 */
function stream_data_source_removable(array $ids, array $hosts = array()): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

	if (!cacti_sizeof($ids)) {
		return array();
	}

	$default = (int) read_config_option('stream_down_timeout');
	$default = $default > 0 ? $default : 300;
	$state   = stream_data_source_state_sql($default);
	$keep    = array();

	foreach (array_chunk($ids, STREAM_SQL_ROWS) as $chunk) {
		$rows = db_fetch_assoc_prepared("SELECT dl.id, dl.host_id
			FROM data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			INNER JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN stream_data_source_status AS s
			ON s.local_data_id = dl.id
			WHERE dl.id IN (" . implode(', ', array_fill(0, cacti_sizeof($chunk), '?')) . ')
			AND dtd.data_input_id IN (' . stream_data_source_inputs() . ")
			AND $state IN ('" . implode("', '", stream_data_source_removable_states()) . "')",
			$chunk) ?: array();

		// Only the Devices the user may see, as Manage on Data Streams > Devices allows
		foreach ($rows as $row) {
			if ($hosts && ($hosts[$row['id']] ?? null) !== (int) $row['host_id']) {
				continue;
			}

			if (!function_exists('is_device_allowed') || is_device_allowed((int) $row['host_id'])) {
				$keep[] = (int) $row['id'];
			}
		}
	}

	return $keep;
}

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
		[$poller_id, AVAIL_STREAM]) ?: [];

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
		[$poller_id, AVAIL_STREAM]) ?: [];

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
 * The host columns of Stream Availability, which Cacti 1.2.32 and 1.3.0 add.
 *
 * @return array Column name => definition for db_add_column().
 */
function stream_availability_column_definitions(): array {
	return array(
		'stream_availability' => array('name' => 'stream_availability', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'availability_method'),
		'stream_state'        => array('name' => 'stream_state', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_availability'),
		'stream_state_time'   => array('name' => 'stream_state_time', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_state'),
	);
}

/**
 * Tells whether Cacti has the Stream Availability columns of the host table,
 * which combine a polled Device's own availability check with its Stream
 * data.
 *
 * @return bool True when all of them exist.
 */
function stream_availability_supported(): bool {
	foreach (array_keys(stream_availability_column_definitions()) as $column) {
		if (!db_column_exists('host', $column)) {
			return false;
		}
	}

	return true;
}

/**
 * Adds the Stream Availability columns a Cacti that combines them lacks, as
 * when it was already at 1.2.32 before they were added to its upgrade.  They
 * are Cacti's columns, so they are added untracked and stay when the plugin
 * is uninstalled.  A Cacti whose poller does not combine them gets none.
 *
 * @return int The number of columns added.
 */
function stream_availability_columns(): int {
	if (!function_exists('host_stream_availability') || !function_exists('db_add_column')) {
		return 0;
	}

	$added = 0;

	foreach (stream_availability_column_definitions() as $name => $column) {
		if (!db_column_exists('host', $name)) {
			db_add_column('host', $column);

			$added++;
		}
	}

	return $added;
}

/**
 * The Stream Availability choices of the Device form.
 *
 * @return array Value => label.
 */
function stream_availability_options(): array {
	return array(
		STREAM_AVAIL_NONE => __('None', 'stream'),
		STREAM_AVAIL_AND  => __('And - Down when its Stream data is silent', 'stream'),
		STREAM_AVAIL_OR   => __('Or - Up while its Stream data arrives', 'stream'),
	);
}

/**
 * Decides whether the Stream data of polled Devices arrives, from how long
 * ago it last did.
 *
 * @param array $devices         Rows of id, stream_timeout (0 uses the
 *                               default) and age: the seconds since data
 *                               last arrived, or null when the sender's row
 *                               was pruned after a week of silence.
 * @param int   $default_timeout The Stream setting, in seconds.
 *
 * @return array Device id => STREAM_STATE_RECEIVING or STREAM_STATE_SILENT.
 */
function stream_state_rows(array $devices, int $default_timeout): array {
	$states = array();

	foreach ($devices as $device) {
		// A sender silent for a week is pruned but stays attached, and is still silent
		if ($device['age'] === null || $device['age'] === '') {
			$states[(int) $device['id']] = STREAM_STATE_SILENT;

			continue;
		}

		$timeout = (int) $device['stream_timeout'] > 0 ? (int) $device['stream_timeout'] : $default_timeout;

		$states[(int) $device['id']] = max(0, (int) $device['age']) <= $timeout ? STREAM_STATE_RECEIVING : STREAM_STATE_SILENT;
	}

	return $states;
}

/**
 * Records, in host.stream_state, whether the Stream data of each polled
 * Device that senders are attached to arrives, so that Cacti and spine can
 * combine it with the Device's own check as its Stream Availability asks.
 * Every Device's stream_state_time is refreshed too, as Cacti and spine
 * ignore a state older than two polling cycles, such as one left by a
 * disabled plugin.  Logs once when a Device's Stream data stops or resumes.
 * Run once per polling cycle on the main server, which holds the senders of
 * every Data Collector.
 *
 * @return int The number of Devices whose state changed.
 */
function stream_update_stream_state(): int {
	if (!stream_availability_supported()) {
		return 0;
	}

	// Attached Devices stay in the list after their sender is pruned, so their state keeps being refreshed
	$devices = db_fetch_assoc_prepared('SELECT h.id, h.description, h.stream_timeout, h.stream_state,
		TIMESTAMPDIFF(SECOND, MAX(sh.last_received), NOW()) AS age
		FROM host AS h
		INNER JOIN (
			SELECT host_id FROM stream_hosts WHERE host_id > 0
			UNION
			SELECT host_id FROM stream_host_links WHERE host_id > 0
		) AS a
		ON a.host_id = h.id
		LEFT JOIN stream_hosts AS sh
		ON sh.host_id = h.id
		WHERE h.availability_method != ?
		AND h.deleted = ""
		GROUP BY h.id, h.description, h.stream_timeout, h.stream_state',
		array(AVAIL_STREAM));

	$devices = is_array($devices) ? $devices : array();
	$default = (int) read_config_option('stream_down_timeout');

	if ($default <= 0) {
		$default = 300;
	}

	$states   = stream_state_rows($devices, $default);
	$by_state = array();
	$count    = 0;

	foreach ($devices as $device) {
		$state = $states[(int) $device['id']];

		$by_state[$state][] = (int) $device['id'];

		if ($state == (int) $device['stream_state']) {
			continue;
		}

		$count++;

		if ($state == STREAM_STATE_SILENT) {
			cacti_log(sprintf('WARNING: Stream data from Device[%d] %s stopped arriving %d seconds ago', $device['id'], $device['description'], $device['age']), false, 'STREAM');
		} elseif ($state == STREAM_STATE_RECEIVING && (int) $device['stream_state'] == STREAM_STATE_SILENT) {
			cacti_log(sprintf('NOTE: Stream data from Device[%d] %s arrives again', $device['id'], $device['description']), false, 'STREAM');
		}
	}

	foreach ($by_state as $state => $ids) {
		foreach (array_chunk($ids, 500) as $chunk) {
			db_execute_prepared('UPDATE host
				SET stream_state = ?, stream_state_time = UNIX_TIMESTAMP()
				WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($chunk), '?')) . ')',
				array_merge(array($state), $chunk));
		}
	}

	return $count;
}

/**
 * Copies the Stream Availability, Stream state and its time of the polled
 * Devices of a remote Data Collector from the main server into the
 * collector's own host table, which its poller reads.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return int The number of Devices copied.
 */
function stream_mirror_stream_state(int $poller_id): int {
	global $local_db_cnn_id;

	if ($poller_id <= 1 || !is_object($local_db_cnn_id) || !stream_availability_supported()) {
		return 0;
	}

	$devices = db_fetch_assoc_prepared('SELECT id, stream_availability, stream_state, stream_state_time
		FROM host
		WHERE poller_id = ?
		AND availability_method != ?
		AND (stream_availability != 0 OR stream_state != 0)
		AND deleted = ""',
		array($poller_id, AVAIL_STREAM));

	foreach (is_array($devices) ? $devices : array() as $d) {
		db_execute_prepared('UPDATE host
			SET stream_availability = ?, stream_state = ?, stream_state_time = ?
			WHERE id = ?',
			array($d['stream_availability'], $d['stream_state'], $d['stream_state_time'], $d['id']), true, $local_db_cnn_id);
	}

	return cacti_sizeof($devices);
}

/**
 * Gives a polled Device that a sender has just been attached to the Stream
 * Availability And, so it goes down when its Stream data stops, unless an
 * administrator already chose one.  Stream Devices are left alone.
 *
 * @param int $host_id The Device.
 *
 * @return void
 */
function stream_availability_default(int $host_id): void {
	if (!stream_availability_supported()) {
		return;
	}

	db_execute_prepared('UPDATE host
		SET stream_availability = ?
		WHERE id = ?
		AND stream_availability = ?
		AND availability_method != ?',
		array(STREAM_AVAIL_AND, $host_id, STREAM_AVAIL_NONE, AVAIL_STREAM));
}

/**
 * Gives the polled Devices that senders were attached to before Cacti had
 * the Stream Availability columns the Stream Availability And, once, the
 * first polling cycle the columns exist.  Devices attached later get it as
 * they are attached, and a Device set back to None stays that way.
 *
 * @return int The number of Devices given And.
 */
function stream_availability_backfill(): int {
	if (!stream_availability_supported() || read_config_option('stream_availability_defaulted') == 'on') {
		return 0;
	}

	db_execute_prepared('UPDATE host
		SET stream_availability = ?
		WHERE stream_availability = ?
		AND availability_method != ?
		AND id IN (
			SELECT host_id
			FROM stream_host_links
			WHERE host_id > 0
		)',
		array(STREAM_AVAIL_AND, STREAM_AVAIL_NONE, AVAIL_STREAM));

	$count = (int) db_affected_rows();

	set_config_option('stream_availability_defaulted', 'on');

	if ($count > 0) {
		cacti_log(sprintf('NOTE: Stream Availability set to And on %d polled Devices with senders attached', $count), false, 'STREAM');
	}

	return $count;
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
