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

require_once(__DIR__ . '/cache.php');
require_once(__DIR__ . '/notifications.php');
require_once(__DIR__ . '/sql.php');

/**
 * Writes received stream values to Boost.  Stream data sources have no
 * poller items, so the receivers put every value that belongs to a Stream
 * data source straight into poller_output_boost, and Boost updates the RRD
 * files as it does for polled data.
 *
 * A value belongs to a data source when its Device, provider, class, index
 * and field match.  A Stream Data source names its provider and class in its
 * data input fields; a Stream Data Query source takes them from the <stream>
 * block of its data query file and its index.  Data source names are the
 * catalogue's ds_name of the field.
 */

const STREAM_DS_TYPE_NAMES = array(1 => 'gauge', 2 => 'counter', 3 => 'derive', 4 => 'absolute');

/** The most rows one batch may write to Boost. */
const STREAM_BOOST_MAX_ROWS = 500000;

/** The most memory one data source item of a Device takes in its data source map while that is read. */
const STREAM_DATA_SOURCE_MEMORY = 1500;

/*
 * The sample times a sender may give, relative to this server's clock.  A
 * far future time would block every later update of its RRD file, and a time
 * MySQL cannot store would fail the statement holding the whole batch.  A
 * week back lets an agent replay what it buffered while Cacti was down.
 */
const STREAM_SAMPLE_MAX_FUTURE = 300;
const STREAM_SAMPLE_MAX_AGE    = 604800;

/**
 * Whether sample times are checked against the server clock.  Always on in
 * the plugin; tests that replay captured examples, which carry the time
 * they were captured, turn it off.
 *
 * @param bool|null $enabled The new state, or null to read it.
 *
 * @return bool Whether the check is on.
 */
function stream_sample_window(?bool $enabled = null): bool {
	static $on = true;

	if ($enabled !== null) {
		$on = $enabled;
	}

	return $on;
}

/**
 * Whether a sample time is one the plugin stores.
 *
 * @param int|false $time The Unix time, or false for an unreadable one.
 * @param int|null  $now  The current time, for tests.
 *
 * @return bool True when it is at most STREAM_SAMPLE_MAX_FUTURE seconds ahead
 *              and STREAM_SAMPLE_MAX_AGE seconds behind.
 */
function stream_sample_time_valid($time, ?int $now = null): bool {
	if (!is_int($time)) {
		return false;
	}

	if ($now === null && !stream_sample_window()) {
		return true;
	}

	$now = $now ?? time();

	return $time >= $now - STREAM_SAMPLE_MAX_AGE && $time <= $now + STREAM_SAMPLE_MAX_FUTURE;
}

/**
 * The Unix time of a value: the time the parser recorded, or else its local
 * date_observed, which is ambiguous in the hour repeated when DST ends.
 *
 * @param array $s The cache row.
 *
 * @return int|false The time, or false when it cannot be read.
 */
function stream_sample_time(array $s) {
	if (isset($s['time']) && is_int($s['time'])) {
		return $s['time'];
	}

	return strtotime((string) ($s['date_observed'] ?? ''));
}

/**
 * Leaves out the values of a batch whose sample time is out of range, logging
 * each sender that sent such values once an hour.
 *
 * @param array    $saves The cache rows, with date_observed.
 * @param int|null $now   The current time, for tests.
 *
 * @return array The rows that may be stored.
 */
function stream_sample_times_filter(array $saves, ?int $now = null): array {
	$kept    = array();
	$dropped = array();

	foreach ($saves as $s) {
		$time = stream_sample_time($s);

		if (stream_sample_time_valid($time, $now)) {
			$kept[] = $s;
		} else {
			$dropped[(string) $s['host']][] = (string) ($s['date_observed'] ?? '');
		}
	}

	foreach ($dropped as $host => $times) {
		if (stream_notify('stream_sample_time', md5($host))) {
			cacti_log(sprintf('WARNING: Stream discarded %d values from %s timed %s, more than %d seconds ahead of or %d days behind this server\'s clock.  Check the sender\'s clock.', cacti_sizeof($times), $host, $times[0], STREAM_SAMPLE_MAX_FUTURE, STREAM_SAMPLE_MAX_AGE / 86400), false, 'STREAM');
		}
	}

	return $kept;
}

/**
 * The key of a value in the data source map.
 *
 * @param int    $host_id     The Device.
 * @param string $provider    The provider name.
 * @param string $class       The class.
 * @param string $class_index The index, or '*' for any index.
 * @param string $field       The field.
 *
 * @return string The key.
 */
function stream_data_source_key(int $host_id, string $provider, string $class, string $class_index, string $field): string {
	return implode("\x1f", array($host_id, $provider, $class, $class_index, $field));
}

/**
 * Builds the data source map of a Device from its Stream data sources.
 *
 * @param int   $host_id The Device.
 * @param array $plain   Stream Data sources: local_data_id, data_source_name,
 *                       data_source_type_id, provider and class.
 * @param array $indexed Stream Data Query sources: local_data_id, snmp_query_id,
 *                       snmp_index, data_source_name and data_source_type_id.
 * @param array $streams The <stream> blocks of the data queries, by snmp_query_id.
 *
 * @return array Keys from stream_data_source_key() to lists of data sources,
 *               each with local_data_id, rrd_name, type and scale.
 */
function stream_build_data_source_map(int $host_id, array $plain, array $indexed, array $streams): array {
	$map = array();

	foreach ($plain as $row) {
		$provider = (string) ($row['provider'] ?? '');
		$class    = (string) ($row['class'] ?? '');
		$field    = stream_catalogue_field_by_ds_name($provider, $class, $row['data_source_name']);
		$key      = stream_data_source_key($host_id, $provider, $class, '', $field['field'] ?? $row['data_source_name']);

		$map[$key][] = stream_data_source_target($row, $field);
	}

	foreach ($indexed as $row) {
		$stream = $streams[$row['snmp_query_id']] ?? array();

		if (!cacti_sizeof($stream)) {
			continue;
		}

		$provider  = (string) ($stream['provider'] ?? '');
		$catalogue = (string) ($stream['catalogue'] ?? $provider);
		$class     = (string) ($stream['class'] ?? ($stream['catalogue_class'] ?? ''));
		$field     = stream_catalogue_field_by_ds_name($catalogue, $class, $row['data_source_name']);
		$name      = $field['field'] ?? $row['data_source_name'];

		if (($stream['index_source'] ?? 'class_index') == 'class') {
			$key = stream_data_source_key($host_id, $provider, (string) $row['snmp_index'], '*', $name);
		} elseif (($stream['index_source'] ?? '') == 'field') {
			// One data source per user named metric.  A user chosen name that happens to match a catalogue entry
			// says nothing about its unit, so each sample keeps the scale its parser set from discovery
			$key   = stream_data_source_key($host_id, $provider, $class, '', (string) $row['snmp_index']);
			$field = array();
		} else {
			$key = stream_data_source_key($host_id, $provider, $class, (string) $row['snmp_index'], $name);
		}

		$map[$key][] = stream_data_source_target($row, $field);
	}

	return $map;
}

/**
 * One data source a value is written to.
 *
 * @param array $row   The data source row.
 * @param array $field The catalogue field it stores, if catalogued.
 *
 * @return array local_data_id, rrd_name, type and scale.
 */
function stream_data_source_target(array $row, array $field): array {
	return array(
		'local_data_id' => (int) $row['local_data_id'],
		'rrd_name'      => (string) $row['data_source_name'],
		'type'          => STREAM_DS_TYPE_NAMES[(int) $row['data_source_type_id']] ?? 'gauge',
		'scale'         => isset($field['scale']) ? (float) $field['scale'] : null,
	);
}

/**
 * Returns the data source map of a Device, read from the database and kept
 * for a minute.
 *
 * @param int $host_id The Device.
 *
 * @return array The map, see stream_build_data_source_map().
 */
function stream_data_source_map(int $host_id): array {
	return stream_cache_get('dsmap', (string) $host_id, 60, function () use ($host_id) {
		return stream_load_data_source_map($host_id);
	});
}

/**
 * Reads the data source map of a Device from the database.  See
 * stream_data_source_map(), which caches it for a minute.
 *
 * @param int $host_id The Device.
 *
 * @return array The map, see stream_build_data_source_map().
 *
 * @throws LengthException When memory_limit leaves too little for it.
 */
function stream_load_data_source_map(int $host_id): array {
	global $config;

	$needed = STREAM_DATA_SOURCE_MEMORY * (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_local AS dl
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id = dl.id
		WHERE dl.host_id = ?',
		array($host_id));

	// A batch can hold values of many Devices.  The maps kept so far go before they take most of the memory, and are read again when needed
	if (memory_get_usage() + $needed > 3 * (stream_memory_free() - $needed)) {
		stream_cache_release('dsmap');
	}

	stream_memory_reserve($needed);

	$plain = db_fetch_assoc_prepared("SELECT dl.id AS local_data_id, dtr.data_source_name, dtr.data_source_type_id,
		MAX(CASE WHEN dif.data_name = 'provider' THEN did.value END) AS provider,
		MAX(CASE WHEN dif.data_name = 'class' THEN did.value END) AS class
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN data_input AS di
		ON di.id = dtd.data_input_id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id = dl.id
		INNER JOIN data_input_data AS did
		ON did.data_template_data_id = dtd.id
		INNER JOIN data_input_fields AS dif
		ON dif.id = did.data_input_field_id
		WHERE dl.host_id = ?
		AND di.type_id = ?
		AND dtd.active = 'on'
		GROUP BY dl.id, dtr.data_source_name, dtr.data_source_type_id",
		array($host_id, DATA_INPUT_TYPE_STREAM));

	$indexed = db_fetch_assoc_prepared("SELECT dl.id AS local_data_id, dl.snmp_query_id, dl.snmp_index,
		dtr.data_source_name, dtr.data_source_type_id
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN data_input AS di
		ON di.id = dtd.data_input_id
		INNER JOIN data_template_rrd AS dtr
		ON dtr.local_data_id = dl.id
		WHERE dl.host_id = ?
		AND di.type_id = ?
		AND dtd.active = 'on'",
		array($host_id, DATA_INPUT_TYPE_STREAM_QUERY));

	$streams = array();

	if (cacti_sizeof($indexed)) {
		include_once($config['library_path'] . '/data_query.php');

		foreach (array_unique(array_column($indexed, 'snmp_query_id')) as $snmp_query_id) {
			$query = get_data_query_array($snmp_query_id);

			$streams[$snmp_query_id] = isset($query['stream']) && is_array($query['stream']) ? $query['stream'] : array();
		}
	}

	return stream_build_data_source_map($host_id, is_array($plain) ? $plain : array(), is_array($indexed) ? $indexed : array(), $streams);
}

/**
 * Turns the cache rows of a batch into Boost rows for the Stream data
 * sources they belong to.
 *
 * @param array         $saves    The cache rows: provider_id, host_id, class,
 *                                class_index, field, value, dstype, date_observed.
 * @param callable      $lookup   Returns the data source map of a Device.
 * @param callable|null $disabled Returns the Disabled classes of a Device,
 *                                whose values are not collected.
 *
 * @return array The Boost rows: local_data_id, rrd_name, time (Unix seconds),
 *               output.  A
 *               rate meant for a COUNTER or DERIVE data source is left out.
 */
function stream_boost_rows(array $saves, callable $lookup, ?callable $disabled = null): array {
	$rows     = array();
	$disabled = $disabled ?? 'stream_classes_disabled';

	foreach ($saves as $s) {
		if (empty($s['host_id'])) {
			continue;
		}

		// A Disabled class still arrives and is shown, but nothing is collected from it
		if (isset($disabled((int) $s['host_id'])[(string) $s['class']])) {
			continue;
		}

		$provider = stream_provider_name((int) $s['provider_id']);

		foreach (stream_boost_targets($s, $lookup((int) $s['host_id'])) as $target) {
			// A Collector can send a delta instead of a cumulative sum under the same metric name.
			// A DERIVE data source would then take the difference of two deltas.
			if ($provider === 'otlp' && ($s['dstype'] ?? 'gauge') !== $target['type']) {
				continue;
			}

			// collectd StoreRates sends rates, which a counting data source cannot store
			if (($s['dstype'] ?? 'gauge') == 'gauge' && ($target['type'] == 'counter' || $target['type'] == 'derive') && $provider == 'collectd') {
				if (stream_notify('stream_rates', $target['local_data_id'])) {
					cacti_log(sprintf('WARNING: Stream data source %d stores collectd %s as %s, but the collectd receiver sends rates.  Set StoreRates false in collectd and clear collectd Sends Rates on the receiver.', $target['local_data_id'], $s['field'], strtoupper($target['type'])), false, 'STREAM');
				}

				continue;
			}

			$time = stream_sample_time($s);

			// A time Boost or the RRD file cannot take would hold up every later value of the file
			if (!stream_sample_time_valid($time)) {
				continue;
			}

			$key  = $target['local_data_id'] . '|' . $target['rrd_name'] . '|' . $time;

			$rows[$key] = array(
				'local_data_id' => $target['local_data_id'],
				'rrd_name'      => $target['rrd_name'],
				'time'          => $time,
				// A catalogued field has its scale; a user named metric brings its own from the parser.  A counter's
				// first sample after its server restarted is unknown, so the next one is a rate from the new start
				'output'        => !empty($s['restarted']) && ($target['type'] == 'counter' || $target['type'] == 'derive')
					? 'U' : stream_rrd_value((string) $s['value'], $target['type'], $target['scale'] ?? (float) ($s['scale'] ?? 1)),
			);
		}
	}

	return array_values($rows);
}

/**
 * The data source items a value is written to.
 *
 * @param array $save The cache row.
 * @param array $map  The data source map of its Device.
 *
 * @return array The items, see stream_data_source_target().
 */
function stream_boost_targets(array $save, array $map): array {
	$host_id  = (int) $save['host_id'];
	$provider = stream_provider_name((int) $save['provider_id']);

	return $map[stream_data_source_key($host_id, $provider, (string) $save['class'], (string) ($save['class_index'] ?? ''), (string) $save['field'])]
		?? ($map[stream_data_source_key($host_id, $provider, (string) $save['class'], '*', (string) $save['field'])] ?? array());
}

/**
 * Refuses a batch that would write more than STREAM_BOOST_MAX_ROWS rows to
 * Boost, before anything of it is stored.  Each sample time of a data source
 * writes all its items, so a few values can write many rows.
 *
 * @param array $saves The cache rows of the batch.
 *
 * @return void
 *
 * @throws LengthException When it would write more.
 */
function stream_boost_limit(array $saves): void {
	// Even with hundreds of items for each value
	if (cacti_sizeof($saves) < 1000) {
		return;
	}

	$samples = array();
	$rows    = 0;

	foreach (stream_boost_devices($saves) as $host_id => $members) {
		$map   = stream_data_source_map($host_id);
		$items = array_count_values(array_column(array_merge(...array_values($map)), 'local_data_id'));

		foreach ($members as $i) {
			foreach (stream_boost_targets($saves[$i], $map) as $target) {
				$sample = $target['local_data_id'] . '|' . stream_sample_time($saves[$i]);

				if (!isset($samples[$sample])) {
					$samples[$sample] = true;
					$rows += $items[$target['local_data_id']];
				}
			}

			if ($rows > STREAM_BOOST_MAX_ROWS) {
				throw new LengthException('The batch writes too many data source values');
			}
		}
	}
}

/**
 * Groups a batch by Device, so the data source map of one Device after the
 * other is needed.
 *
 * @param array $saves The cache rows of the batch.
 *
 * @return array Device => the keys of its rows; rows without a Device are left out.
 */
function stream_boost_devices(array $saves): array {
	$devices = array();

	foreach ($saves as $i => $s) {
		if (!empty($s['host_id'])) {
			$devices[(int) $s['host_id']][] = $i;
		}
	}

	return $devices;
}

/**
 * Writes the values of a batch that belong to Stream data sources to Boost.
 *
 * @param array $saves The cache rows of the batch.
 *
 * @return int|false The number of values written, or false when Boost
 *                   did not take them all.
 */
function stream_write_boost(array $saves) {
	$parts = array();

	foreach (stream_boost_devices($saves) as $host_id => $members) {
		$part = array();

		foreach ($members as $i) {
			$part[] = $saves[$i];
		}

		$part = stream_boost_rows($part, 'stream_data_source_map');

		if (cacti_sizeof($part)) {
			$parts[$host_id] = $part;
		}
	}

	if (!cacti_sizeof($parts)) {
		return 0;
	}

	$rows = array_merge(...array_values($parts));

	stream_record_received($rows);

	if (read_config_option('stream_poller_output') == 'on') {
		stream_poller_output($rows);
	}

	if (read_config_option('boost_rrd_update_enable') != 'on') {
		if (stream_notify('stream_boost_disabled')) {
			cacti_log('WARNING: Stream data sources need Boost.  Enable On Demand RRD Updating under Settings > Performance.', false, 'STREAM');
		}

		return 0;
	}

	$written = true;

	foreach (stream_boost_statements($parts, 'stream_data_source_map', STREAM_SQL_ROWS) as $statement) {
		// Epoch seconds keep the time right when the PHP and MySQL time zones differ
		$written = stream_execute_rows('INSERT INTO poller_output_boost
			(local_data_id, rrd_name, time, output)
			VALUES ',
			'(?, ?, FROM_UNIXTIME(?), ?)',
			$statement,
			' ON DUPLICATE KEY UPDATE output = IF(VALUES(output) = \'U\', output, VALUES(output))',
			cacti_sizeof($statement)) && $written;
	}

	// A sender that can resend the batch must, or the samples Boost did not take are lost from the RRD files
	return $written ? cacti_sizeof($rows) : false;
}

/**
 * Yields the statements that write a batch to Boost, about $size rows each,
 * so a batch is never held in memory a second time.
 *
 * Boost updates a Stream RRD file with a value for every data source item a
 * graph uses, so an item the batch has no value for, such as a status
 * variable only another server version has, gets an unknown value.  Without
 * it every update of the file would be a value short and RRDtool would
 * refuse it.  An unknown value never replaces one that another batch already
 * staged for the same time.
 *
 * A statement holds every value of a data source and time, real or unknown:
 * Boost rotates poller_output_boost by renaming it, which waits for a
 * statement, so a sample is never split between the table Boost takes and
 * the new one.  Each statement is in primary key order, so receivers writing
 * at once lock rows in the same order.
 *
 * @param array    $parts  Device => its Boost rows, from stream_boost_rows().
 * @param callable $lookup Returns the data source map of a Device.
 * @param int      $size   The rows a statement should hold; the values of
 *                         one data source and time are kept whole.
 *
 * @return Generator The statements' rows: local_data_id, rrd_name, time and output.
 */
function stream_boost_statements(array $parts, callable $lookup, int $size): Generator {
	$statement = array();

	foreach ($parts as $host_id => $rows) {
		$items = array_fill_keys(array_column($rows, 'local_data_id'), array());

		foreach ($lookup((int) $host_id) as $targets) {
			foreach ($targets as $target) {
				if (isset($items[$target['local_data_id']])) {
					$items[$target['local_data_id']][$target['rrd_name']] = array($target['local_data_id'], $target['rrd_name'], 0, 'U');
				}
			}
		}

		usort($rows, function ($a, $b) {
			return $a['local_data_id'] <=> $b['local_data_id'] ?: $a['time'] <=> $b['time'];
		});

		$sample = array();

		foreach ($rows as $i => $row) {
			$sample[$row['rrd_name']] = array($row['local_data_id'], $row['rrd_name'], $row['time'], $row['output']);

			if (isset($rows[$i + 1]) && $rows[$i + 1]['local_data_id'] == $row['local_data_id'] && $rows[$i + 1]['time'] == $row['time']) {
				continue;
			}

			foreach (array_diff_key($items[$row['local_data_id']], $sample) as $name => $unknown) {
				$unknown[2]    = $row['time'];
				$sample[$name] = $unknown;
			}

			if (cacti_sizeof($statement) && cacti_sizeof($statement) + cacti_sizeof($sample) > $size) {
				yield stream_boost_key_order($statement);

				$statement = array();
			}

			array_push($statement, ...array_values($sample));

			$sample = array();
		}
	}

	if (cacti_sizeof($statement)) {
		yield stream_boost_key_order($statement);
	}
}

/**
 * Sorts the rows of a statement by the primary key of poller_output_boost.
 *
 * @param array $rows Rows of local_data_id, rrd_name, time and output.
 *
 * @return array The rows.
 */
function stream_boost_key_order(array $rows): array {
	usort($rows, function ($a, $b) {
		return array($a[0], $a[1], $a[2]) <=> array($b[0], $b[1], $b[2]);
	});

	return $rows;
}

/**
 * Turns Boost rows into the $rrd_update_array that Cacti hands the
 * poller_output hook: path => local_data_id, data_template_id and
 * times => time => rrd_name => value.  Plugins such as thold read only the
 * first time of each data source, so there is one array per sample time.
 *
 * @param array    $rows   Boost rows: local_data_id, rrd_name, time, output.
 * @param callable $source Returns path and data_template_id of a local_data_id.
 *
 * @return array The arrays, oldest sample time first.
 */
function stream_poller_output_arrays(array $rows, callable $source): array {
	$arrays = array();

	foreach ($rows as $row) {
		$ds   = $source((int) $row['local_data_id']);
		$path = $ds['path'];

		$arrays[$row['time']][$path]['local_data_id']    = (int) $row['local_data_id'];
		$arrays[$row['time']][$path]['data_template_id'] = (int) $ds['data_template_id'];
		$arrays[$row['time']][$path]['times'][$row['time']][$row['rrd_name']] = $row['output'];
	}

	ksort($arrays, SORT_NUMERIC);

	return array_values($arrays);
}

/**
 * The RRD path and data template of a data source, cached per process.
 *
 * @param int $local_data_id The data source.
 *
 * @return array path and data_template_id.
 */
function stream_poller_output_source(int $local_data_id): array {
	static $sources = array();

	if (!isset($sources[$local_data_id])) {
		$row = db_fetch_row_prepared('SELECT data_template_id, data_source_path
			FROM data_template_data
			WHERE local_data_id = ?',
			array($local_data_id));

		$sources[$local_data_id] = array(
			'path'             => cacti_sizeof($row) ? str_replace('<path_rra>', read_config_option('path_rra') != '' ? read_config_option('path_rra') : $GLOBALS['config']['rra_path'], $row['data_source_path']) : (string) $local_data_id,
			'data_template_id' => (int) ($row['data_template_id'] ?? 0),
		);
	}

	return $sources[$local_data_id];
}

/**
 * Hands the values of a batch to the plugins that read polled values through
 * Cacti's poller_output hook, such as thold, as Cacti's poller does for
 * polled data sources.  Each sample time gets its own call, oldest first, so
 * rates and ABSOLUTE counts are worked out sample by sample.
 *
 * @param array $rows Boost rows: local_data_id, rrd_name, time, output.
 *
 * @return int The number of hook calls.
 */
function stream_poller_output(array $rows): int {
	$times = array();

	foreach ($rows as $row) {
		$times[$row['time']][] = $row;
	}

	ksort($times, SORT_NUMERIC);

	foreach ($times as $time => $samples) {
		// One sample time at a time, as the arrays of a long batch take more memory than its rows
		foreach (stream_poller_output_arrays($samples, 'stream_poller_output_source') as $rrd_update_array) {
			api_plugin_hook_function('poller_output', $rrd_update_array);
		}
	}

	return cacti_sizeof($times);
}

/**
 * Records when each data source of a batch received a value and the time of
 * its newest sample, for the Data Sources page and silent data source checks.
 *
 * @param array $rows Boost rows: local_data_id, rrd_name, time, output.
 *
 * @return void
 */
function stream_record_received(array $rows): void {
	$newest = array();

	foreach ($rows as $row) {
		$newest[$row['local_data_id']] = max($newest[$row['local_data_id']] ?? 0, (int) $row['time']);
	}

	ksort($newest);

	$values = array();

	foreach ($newest as $local_data_id => $time) {
		$values[] = array($local_data_id, $time);
	}

	stream_execute_rows('INSERT INTO stream_data_source_status
		(local_data_id, last_received, last_sample)
		VALUES ',
		'(?, NOW(), FROM_UNIXTIME(?))',
		$values,
		' ON DUPLICATE KEY UPDATE
			last_received = VALUES(last_received),
			last_sample = GREATEST(last_sample, VALUES(last_sample))');
}

/**
 * Picks the data sources that have gone silent: no value for longer than
 * their Device's Stream Device Down Timeout.
 *
 * @param array $data_sources    Rows of local_data_id, age (seconds since the
 *                               last value) and stream_timeout (0 for the
 *                               Stream setting).
 * @param int   $default_timeout The Stream setting, in seconds.
 *
 * @return array The silent local_data_ids.
 */
function stream_silent_data_sources(array $data_sources, int $default_timeout): array {
	$silent = array();

	foreach ($data_sources as $ds) {
		$timeout = (int) $ds['stream_timeout'] > 0 ? (int) $ds['stream_timeout'] : $default_timeout;

		if ((int) $ds['age'] > $timeout) {
			$silent[] = (int) $ds['local_data_id'];
		}
	}

	return $silent;
}

/**
 * Hands thold and the other poller_output plugins an unknown value ('U') for
 * every silent data source of a Data Collector's Devices that are up, both
 * Stream Devices and polled Devices that senders are attached to, so their
 * thresholds show the value as unavailable instead of keeping the last
 * one.  A Device that is down is left to Cacti's Device status.  Run once
 * per polling cycle.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return int The number of silent data sources.
 */
function stream_poller_output_silent(int $poller_id): int {
	if (read_config_option('stream_poller_output') != 'on') {
		return 0;
	}

	$data_sources = db_fetch_assoc_prepared('SELECT s.local_data_id, h.stream_timeout,
		TIMESTAMPDIFF(SECOND, s.last_received, NOW()) AS age
		FROM stream_data_source_status AS s
		INNER JOIN data_local AS dl
		ON dl.id = s.local_data_id
		INNER JOIN host AS h
		ON h.id = dl.host_id
		WHERE h.poller_id = ?
		AND h.status = ?
		AND h.disabled = ""
		AND h.deleted = ""',
		[$poller_id, HOST_UP]) ?: [];

	$default = (int) read_config_option('stream_down_timeout');
	$silent  = stream_silent_data_sources($data_sources, $default > 0 ? $default : 300);

	if (!cacti_sizeof($silent)) {
		return 0;
	}

	$rows = array();
	$now  = time();

	foreach (db_fetch_assoc('SELECT local_data_id, data_source_name
		FROM data_template_rrd
		WHERE local_data_id IN (' . implode(', ', array_map('intval', $silent)) . ')') ?: [] as $rrd) {
		$rows[] = array('local_data_id' => (int) $rrd['local_data_id'], 'rrd_name' => $rrd['data_source_name'], 'time' => $now, 'output' => 'U');
	}

	stream_poller_output($rows);

	return cacti_sizeof($silent);
}
