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

/**
 * Stream data queries.  A Stream data query (data input type
 * DATA_INPUT_TYPE_STREAM_QUERY) has no script or SNMP table to walk: its
 * indexes are the instances a provider streams for the Device, which the
 * receivers keep in stream_metrics_last.  Its XML file, in
 * resource/stream_queries, names them in a <stream> block:
 *
 *   <provider>     the stream_providers.provider that sends the data
 *   <class>        the class whose class_index values are the indexes, or
 *   <index_source> 'class' to use the class names themselves, filtered by
 *   <filter>       a <tag> and <value> the metric must carry (Telegraf's
 *                  statsd metrics, whose measurement is the metric name)
 *
 * Input fields with the query_name 'index' take the index itself.
 */

/**
 * Hook implementation for Cacti's 'run_data_query' filter.  Cacti calls it
 * for data query types it does not run itself; this runs Stream data
 * queries and leaves every other type alone.
 *
 * @param array $arguments 'result', 'host_id' and 'snmp_query_id'.
 *
 * @return array The arguments, with 'result' true when indexes were found.
 */
function stream_run_data_query($arguments) {
	// Cacti also calls the hook without a 'result' to announce a finished re-index; only answer queries
	if (!is_array($arguments) || !array_key_exists('result', $arguments) || empty($arguments['host_id']) || empty($arguments['snmp_query_id'])) {
		return $arguments;
	}

	$type_id = db_fetch_cell_prepared('SELECT di.type_id
		FROM snmp_query AS sq
		INNER JOIN data_input AS di
		ON di.id = sq.data_input_id
		WHERE sq.id = ?',
		array($arguments['snmp_query_id']));

	if ($type_id != DATA_INPUT_TYPE_STREAM_QUERY) {
		return $arguments;
	}

	$query = get_data_query_array($arguments['snmp_query_id']);

	if (!cacti_sizeof($query) || !isset($query['stream']) || !is_array($query['stream'])) {
		cacti_log(sprintf('ERROR: Stream Data Query[%d] has no <stream> definition in its XML file', $arguments['snmp_query_id']), false, 'STREAM');

		$arguments['result'] = false;

		return $arguments;
	}

	$indexes = stream_data_query_indexes((int) $arguments['host_id'], $query['stream']);

	$arguments['result'] = stream_store_data_query_cache((int) $arguments['host_id'], (int) $arguments['snmp_query_id'], $query, $indexes);

	return $arguments;
}

/**
 * Lists the indexes a Stream data query finds for a Device.
 *
 * @param int   $host_id The Device.
 * @param array $stream  The <stream> block of the data query XML file.
 *
 * @return array The indexes, sorted.
 */
function stream_data_query_indexes(int $host_id, array $stream): array {
	$provider = (string) ($stream['provider'] ?? '');
	$source   = (string) ($stream['index_source'] ?? 'class_index');

	if ($source == 'class') {
		$rows = db_fetch_assoc_prepared('SELECT DISTINCT sml.class, sml.tags
			FROM stream_metrics_last AS sml
			INNER JOIN stream_providers AS sp
			ON sp.id = sml.provider_id
			WHERE sml.host_id = ?
			AND sp.provider = ?',
			array($host_id, $provider));
	} else {
		$rows = db_fetch_assoc_prepared('SELECT DISTINCT sml.class_index
			FROM stream_metrics_last AS sml
			INNER JOIN stream_providers AS sp
			ON sp.id = sml.provider_id
			WHERE sml.host_id = ?
			AND sp.provider = ?
			AND sml.class = ?
			AND sml.class_index != ""',
			array($host_id, $provider, (string) ($stream['class'] ?? '')));
	}

	return stream_select_data_query_indexes(is_array($rows) ? $rows : array(), $stream);
}

/**
 * Picks the indexes out of stored stream rows, applying the data query's
 * tag filter when it indexes class names.
 *
 * @param array $rows   Rows with class_index, or class and tags.
 * @param array $stream The <stream> block of the data query XML file.
 *
 * @return array The distinct indexes, sorted.
 */
function stream_select_data_query_indexes(array $rows, array $stream): array {
	$source  = (string) ($stream['index_source'] ?? 'class_index');
	$filter  = isset($stream['filter']) && is_array($stream['filter']) ? $stream['filter'] : array();
	$indexes = array();

	foreach ($rows as $row) {
		if ($source == 'class') {
			if (cacti_sizeof($filter)) {
				$tags = json_decode((string) ($row['tags'] ?? ''), true);

				if (!is_array($tags) || (string) ($tags[$filter['tag'] ?? ''] ?? '') !== (string) ($filter['value'] ?? '')) {
					continue;
				}
			}

			$index = (string) ($row['class'] ?? '');
		} else {
			$index = (string) ($row['class_index'] ?? '');
		}

		if ($index !== '') {
			$indexes[$index] = $index;
		}
	}

	ksort($indexes, SORT_NATURAL);

	return array_values($indexes);
}

/**
 * Replaces a Device's index cache for a Stream data query, the way Cacti's
 * own data query types refresh host_snmp_cache: rows are marked absent,
 * the current indexes written, and the rows still absent removed.
 *
 * @param int   $host_id       The Device.
 * @param int   $snmp_query_id The data query.
 * @param array $query         The data query XML file as an array.
 * @param array $indexes       The indexes found.
 *
 * @return bool True when there are indexes.
 */
function stream_store_data_query_cache(int $host_id, int $snmp_query_id, array $query, array $indexes): bool {
	$inputs = array();

	foreach ($query['fields'] ?? array() as $field_name => $field) {
		if (($field['direction'] ?? '') == 'input' && ($field['query_name'] ?? '') == 'index') {
			$inputs[] = $field_name;
		}
	}

	db_execute_prepared('UPDATE host_snmp_cache
		SET present = 0
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $snmp_query_id));

	foreach ($indexes as $index) {
		foreach ($inputs as $field_name) {
			db_execute_prepared('INSERT INTO host_snmp_cache
				(host_id, snmp_query_id, field_name, field_value, snmp_index, oid, present)
				VALUES (?, ?, ?, ?, ?, "", 1)
				ON DUPLICATE KEY UPDATE
					field_value = VALUES(field_value),
					present = 1',
				array($host_id, $snmp_query_id, $field_name, $index, $index));
		}
	}

	db_execute_prepared('DELETE FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND present = 0',
		array($host_id, $snmp_query_id));

	return cacti_sizeof($indexes) > 0;
}

/**
 * Re-runs the Stream data queries of a Data Collector's Devices whose
 * streamed instances no longer match their index cache.  Cacti's pollers
 * re-index Devices they poll; Stream Devices are not polled, so this runs
 * from poller_stream.php instead.  Instances stay in stream_metrics_last
 * until they are purged, so an instance that stops reporting keeps its
 * index until then; after that its graphs and data sources become orphans,
 * which Cacti shows as usual.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return int The number of data queries re-run.
 */
function stream_reindex_devices(int $poller_id): int {
	// Cacti's re-index methods assume a polled Device, so Stream data queries always use None
	db_execute_prepared('UPDATE host_snmp_query AS hsq
		INNER JOIN snmp_query AS sq
		ON sq.id = hsq.snmp_query_id
		INNER JOIN data_input AS di
		ON di.id = sq.data_input_id
		SET hsq.reindex_method = ?
		WHERE di.type_id = ?
		AND hsq.reindex_method != ?',
		array(DATA_QUERY_AUTOINDEX_NONE, DATA_INPUT_TYPE_STREAM_QUERY, DATA_QUERY_AUTOINDEX_NONE));

	$queries = db_fetch_assoc_prepared('SELECT hsq.host_id, hsq.snmp_query_id
		FROM host_snmp_query AS hsq
		INNER JOIN host AS h
		ON h.id = hsq.host_id
		INNER JOIN snmp_query AS sq
		ON sq.id = hsq.snmp_query_id
		INNER JOIN data_input AS di
		ON di.id = sq.data_input_id
		WHERE di.type_id = ?
		AND h.poller_id = ?
		AND h.disabled = ""
		AND h.deleted = ""',
		array(DATA_INPUT_TYPE_STREAM_QUERY, $poller_id));

	$reindexed = 0;

	foreach (is_array($queries) ? $queries : array() as $q) {
		$query = get_data_query_array($q['snmp_query_id']);

		if (!isset($query['stream']) || !is_array($query['stream'])) {
			continue;
		}

		$indexes = stream_data_query_indexes((int) $q['host_id'], $query['stream']);

		$cached = array_column(db_fetch_assoc_prepared('SELECT DISTINCT snmp_index
			FROM host_snmp_cache
			WHERE host_id = ?
			AND snmp_query_id = ?',
			array($q['host_id'], $q['snmp_query_id'])), 'snmp_index');

		sort($indexes, SORT_STRING);
		sort($cached, SORT_STRING);

		if ($indexes != $cached) {
			// On a remote Data Collector Cacti prints the query log for its remote agent; this caller has no use for it
			ob_start();

			run_data_query($q['host_id'], $q['snmp_query_id']);

			ob_end_clean();

			$reindexed++;
		}
	}

	return $reindexed;
}
