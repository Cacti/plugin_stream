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
 *   <class_match>  or a regular expression the class name must match, or
 *   <index_source> 'field' to use the field names of <class>, for metrics
 *                  named by their users (ESPHome, Sparkplug B)
 *   <requires>     a field an index must report to be listed
 *   <requires_nonzero> 'on' when a <requires> field must also have a value
 *                  other than zero, so of instances that are mostly idle,
 *                  such as a database's tables, only the active get graphs;
 *                  an index already cached stays while it is reported
 *   <index_exclude> a regular expression of indexes that get no graphs,
 *                  such as tables a program creates and drops as it runs
 *                  (Cacti's Boost archive tables)
 *   <overlaps>     'snmp_interface' when its graphs repeat a polled Device's
 *                  SNMP interface graphs; automation leaves them out on
 *                  Devices that are also polled (includes/attach.php)
 *
 * Input fields with the query_name 'index' take the index itself, and those
 * with tag:<name> the index's tag of that name, such as its unit.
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

	$keep = ($query['stream']['requires_nonzero'] ?? '') == 'on' ? stream_data_query_cached_indexes((int) $arguments['host_id'], (int) $arguments['snmp_query_id']) : array();
	$tags = stream_select_data_query_index_tags(stream_data_query_rows((int) $arguments['host_id'], $query['stream']), $query['stream'], false, $keep);

	$arguments['result'] = stream_store_data_query_cache((int) $arguments['host_id'], (int) $arguments['snmp_query_id'], $query, array_map('strval', array_keys($tags)), $tags);

	return $arguments;
}

/**
 * The indexes a Device's index cache holds for a data query.
 *
 * @param int $host_id       The Device.
 * @param int $snmp_query_id The data query.
 *
 * @return array The indexes.
 */
function stream_data_query_cached_indexes(int $host_id, int $snmp_query_id): array {
	return array_map('strval', array_column(db_fetch_assoc_prepared('SELECT DISTINCT snmp_index
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $snmp_query_id)) ?: array(), 'snmp_index'));
}

/**
 * Lists the indexes a Stream data query finds for a Device.
 *
 * @param int   $host_id The Device.
 * @param array $stream  The <stream> block of the data query XML file.
 * @param array $keep    Indexes already cached, see stream_select_data_query_indexes().
 *
 * @return array The indexes, sorted.
 */
function stream_data_query_indexes(int $host_id, array $stream, array $keep = array()): array {
	return stream_select_data_query_indexes(stream_data_query_rows($host_id, $stream, true), $stream, false, $keep);
}

/**
 * Reads the stored stream rows a Stream data query picks its indexes from.
 *
 * @param int   $host_id      The Device.
 * @param array $stream       The <stream> block of the data query XML file.
 * @param bool  $indexes_only True when only the indexes are wanted, not the
 *                            tags of each: a query with <requires> then reads
 *                            only the required fields, which decide its
 *                            indexes, instead of every row of a large class.
 *
 * @return array Rows of class, class_index, field, value and tags.
 */
function stream_data_query_rows(int $host_id, array $stream, bool $indexes_only = false): array {
	$provider  = (string) ($stream['provider'] ?? '');
	$source    = (string) ($stream['index_source'] ?? 'class_index');
	$requires  = $indexes_only ? array_values(array_filter(array_map('trim', explode('|', (string) ($stream['requires'] ?? ''))), 'strlen')) : array();
	// A Disabled class lists no indexes
	$sql_where = 'WHERE sml.host_id = ?
		AND sp.provider = ?
		AND ' . stream_class_enabled_sql('sml');
	$params    = array($host_id, $provider);

	if ($source != 'class') {
		$sql_where .= '
		AND sml.class = ?';
		$params[]   = (string) ($stream['class'] ?? '');
	}

	if (cacti_sizeof($requires)) {
		$sql_where .= '
		AND sml.field IN (' . implode(', ', array_fill(0, cacti_sizeof($requires), '?')) . ')';
		$params     = array_merge($params, $requires);
	}

	// The newest row first, whose tags win, so a drive replaced under the same name shows its own serial number
	$rows = db_fetch_assoc_prepared("SELECT sml.class, sml.class_index, sml.field, sml.value, sml.tags
		FROM stream_metrics_last AS sml
		INNER JOIN stream_providers AS sp
		ON sp.id = sml.provider_id
		$sql_where
		ORDER BY sml.last_observed DESC",
		$params);

	return is_array($rows) ? $rows : array();
}

/**
 * Turns a regular expression written without delimiters, as in a data query
 * XML file, into a PCRE pattern delimited by '/'.  Only slashes that are not
 * already escaped are escaped, so both a/b and a\/b match "a/b".
 *
 * @param string $expression The expression.
 *
 * @return string The pattern.
 */
function stream_data_query_pattern(string $expression): string {
	$pattern = '';
	$escaped = false;

	foreach (str_split($expression) as $char) {
		if ($char == '/' && !$escaped) {
			$pattern .= '\\';
		}

		$pattern .= $char;
		$escaped  = $char == '\\' && !$escaped;
	}

	return '/' . $pattern . '/';
}

/**
 * Picks the indexes out of stored stream rows.  The <stream> block decides
 * what an index is:
 *
 *   index_source class_index  the class_index values of <class> (default)
 *   index_source class        class names, optionally only those matching
 *                             the <class_match> regular expression or
 *                             carrying the <filter> tag value
 *   index_source field        the field names of <class>, for providers
 *                             whose metric names are chosen by their users
 *
 * A <requires> field keeps only the indexes that report that field, so a
 * graph is made only where its data exists.  Alternatives are separated by
 * |, for queries whose indexes are different objects reporting different
 * fields, such as the NX-OS BGP peer statistics and address families.  With
 * <requires_nonzero> on, the field must also have a value other than zero;
 * $all lists the indexes regardless, including those <index_exclude> leaves
 * out, for telling which metrics a query's templates would store.  An index in
 * $keep, one the Device's index cache already has, only has to report a
 * required field, so counters that a restart of the server sets back to
 * zero do not drop the indexes of existing graphs.
 *
 * @param array $rows   Rows with class, class_index, field, value and tags.
 * @param array $stream The <stream> block of the data query XML file.
 * @param bool  $all    True to ignore <requires_nonzero> and <index_exclude>.
 * @param array $keep   Indexes already cached for the Device.
 *
 * @return array The distinct indexes, sorted.
 */
function stream_select_data_query_indexes(array $rows, array $stream, bool $all = false, array $keep = array()): array {
	return array_map('strval', array_keys(stream_select_data_query_index_tags($rows, $stream, $all, $keep)));
}

/**
 * Picks the indexes out of stored stream rows, with the tags of each, which
 * input fields named tag:<name> show.  See stream_select_data_query_indexes().
 *
 * @param array $rows   Rows with class, class_index, field, value and tags.
 * @param array $stream The <stream> block of the data query XML file.
 * @param bool  $all    True to ignore <requires_nonzero> and <index_exclude>.
 * @param array $keep   Indexes already cached for the Device.
 *
 * @return array Index => tags, sorted by index.
 */
function stream_select_data_query_index_tags(array $rows, array $stream, bool $all = false, array $keep = array()): array {
	$source   = (string) ($stream['index_source'] ?? 'class_index');
	$filter   = isset($stream['filter']) && is_array($stream['filter']) ? $stream['filter'] : array();
	$match    = (string) ($stream['class_match'] ?? '');
	$requires = array_filter(array_map('trim', explode('|', (string) ($stream['requires'] ?? ''))), 'strlen');
	$nonzero  = !$all && cacti_sizeof($requires) && ($stream['requires_nonzero'] ?? '') == 'on';
	// Indexes left out on purpose still count as having a template when every index is listed
	$exclude  = (string) ($stream['index_exclude'] ?? '');
	$exclude  = $exclude != '' && !$all ? stream_data_query_pattern($exclude) : '';

	// An invalid expression excludes nothing rather than every index
	if ($exclude != '') {
		set_error_handler(function () {
			return true;
		});

		$valid = preg_match($exclude, '') !== false;

		restore_error_handler();

		if (!$valid) {
			static $logged = array();

			if (!isset($logged[$exclude])) {
				$logged[$exclude] = true;

				cacti_log(sprintf('WARNING: Stream Data Query <index_exclude> %s is not a valid regular expression and is ignored', $stream['index_exclude']), false, 'STREAM');
			}

			$exclude = '';
		}
	}

	$keep     = array_flip(array_map('strval', $keep));
	$indexes  = array();
	$present  = array();

	foreach ($rows as $row) {
		$tags = json_decode((string) ($row['tags'] ?? ''), true);
		$tags = is_array($tags) ? $tags : array();

		if ($source == 'class') {
			if (cacti_sizeof($filter) && (string) ($tags[$filter['tag'] ?? ''] ?? '') !== (string) ($filter['value'] ?? '')) {
				continue;
			}

			if ($match != '' && !preg_match(stream_data_query_pattern($match), (string) ($row['class'] ?? ''))) {
				continue;
			}

			$index = (string) ($row['class'] ?? '');
		} elseif ($source == 'field') {
			$index = (string) ($row['field'] ?? '');
		} else {
			$index = (string) ($row['class_index'] ?? '');
		}

		if ($index === '') {
			continue;
		}

		if ($exclude != '' && preg_match($exclude, $index) === 1) {
			continue;
		}

		if (!cacti_sizeof($requires) || (in_array((string) ($row['field'] ?? ''), $requires, true) && (!$nonzero || isset($keep[$index]) || (float) ($row['value'] ?? 0) != 0))) {
			$present[$index] = true;
		}

		$indexes[$index] = ($indexes[$index] ?? array()) + $tags;
	}

	$indexes = array_intersect_key($indexes, $present);

	ksort($indexes, SORT_NATURAL);

	return $indexes;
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
 * @param array $tags          Index => tags, for input fields whose
 *                             query_name is tag:<name>, such as a unit.
 *
 * @return bool True when there are indexes.
 */
function stream_store_data_query_cache(int $host_id, int $snmp_query_id, array $query, array $indexes, array $tags = array()): bool {
	$inputs = array();

	foreach ($query['fields'] ?? array() as $field_name => $field) {
		$query_name = (string) ($field['query_name'] ?? '');

		if (($field['direction'] ?? '') == 'input' && ($query_name == 'index' || strpos($query_name, 'tag:') === 0)) {
			$inputs[$field_name] = $query_name;
		}
	}

	db_execute_prepared('UPDATE host_snmp_cache
		SET present = 0
		WHERE host_id = ?
		AND snmp_query_id = ?',
		array($host_id, $snmp_query_id));

	foreach ($indexes as $index) {
		foreach ($inputs as $field_name => $query_name) {
			$value = $query_name == 'index' ? $index : (string) ($tags[$index][substr($query_name, 4)] ?? '');

			db_execute_prepared('INSERT INTO host_snmp_cache
				(host_id, snmp_query_id, field_name, field_value, snmp_index, oid, present)
				VALUES (?, ?, ?, ?, ?, "", 1)
				ON DUPLICATE KEY UPDATE
					field_value = VALUES(field_value),
					present = 1',
				array($host_id, $snmp_query_id, $field_name, $value, $index));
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

		$cached = stream_data_query_cached_indexes((int) $q['host_id'], (int) $q['snmp_query_id']);
		$inputs = stream_data_query_tag_inputs($query);

		if (cacti_sizeof($inputs)) {
			// The tags of each index are read as the data query reads them, so a replaced drive's serial number is cached again
			$tags    = stream_select_data_query_index_tags(stream_data_query_rows((int) $q['host_id'], $query['stream']), $query['stream'], false, $cached);
			$indexes = array_map('strval', array_keys($tags));
		} else {
			$tags    = array();
			$indexes = stream_data_query_indexes((int) $q['host_id'], $query['stream'], $cached);
		}

		sort($indexes, SORT_STRING);
		sort($cached, SORT_STRING);

		if ($indexes != $cached || (cacti_sizeof($inputs) && stream_data_query_tags_changed((int) $q['host_id'], (int) $q['snmp_query_id'], $inputs, $tags))) {
			// On a remote Data Collector Cacti prints the query log for its remote agent; this caller has no use for it
			ob_start();

			run_data_query($q['host_id'], $q['snmp_query_id']);

			ob_end_clean();

			// An index that became active, such as a table first used, has its graphs made by the next graph run
			if (cacti_sizeof(array_diff($indexes, $cached))) {
				db_execute_prepared('UPDATE stream_metrics_last
					SET graphed = 0
					WHERE host_id = ?
					AND graphed = 1',
					array($q['host_id']));
			}

			$reindexed++;
		}
	}

	return $reindexed;
}

/**
 * The input fields of a data query that show a tag of each index, such as
 * a drive's model or serial number.
 *
 * @param array $query The data query XML file as an array.
 *
 * @return array Field name => tag name.
 */
function stream_data_query_tag_inputs(array $query): array {
	$inputs = array();

	foreach ($query['fields'] ?? array() as $field_name => $field) {
		$query_name = (string) ($field['query_name'] ?? '');

		if (($field['direction'] ?? '') == 'input' && strpos($query_name, 'tag:') === 0) {
			$inputs[$field_name] = substr($query_name, 4);
		}
	}

	return $inputs;
}

/**
 * Tells whether the tag values a Device's index cache holds for a data query
 * differ from the tags its indexes report now, or are missing, as when the
 * query gained a tag input after the cache was filled.
 *
 * @param int   $host_id       The Device.
 * @param int   $snmp_query_id The data query.
 * @param array $inputs        Field name => tag name, see stream_data_query_tag_inputs().
 * @param array $tags          Index => tags, see stream_select_data_query_index_tags().
 *
 * @return bool True when the cache should be filled again.
 */
function stream_data_query_tags_changed(int $host_id, int $snmp_query_id, array $inputs, array $tags): bool {
	$cached = array();

	$rows = db_fetch_assoc_prepared('SELECT snmp_index, field_name, field_value
		FROM host_snmp_cache
		WHERE host_id = ?
		AND snmp_query_id = ?
		AND field_name IN (' . implode(', ', array_fill(0, cacti_sizeof($inputs), '?')) . ')',
		array_merge(array($host_id, $snmp_query_id), array_map('strval', array_keys($inputs))));

	foreach (is_array($rows) ? $rows : array() as $row) {
		$cached[(string) $row['snmp_index']][(string) $row['field_name']] = (string) $row['field_value'];
	}

	foreach ($tags as $index => $index_tags) {
		foreach ($inputs as $field_name => $tag) {
			if (($cached[(string) $index][(string) $field_name] ?? null) !== (string) ($index_tags[$tag] ?? '')) {
				return true;
			}
		}
	}

	return false;
}
