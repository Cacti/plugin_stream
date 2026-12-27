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
require_once(__DIR__ . '/sql.php');

/**
 * Graphs from received data.  A Device gets a graph because the data the
 * graph shows has arrived, not because its Device Template lists the Graph
 * Template.  The main server's Stream poller looks at the Devices whose
 * metrics are new (stream_metrics_last.graphed = 0) and creates:
 *
 *   - a Stream Data graph when, for every Data Template the Graph Template
 *     uses, a field that one of its data sources stores has arrived, and
 *   - the graphs of a Stream Data Query whose provider the Device sends, for
 *     each index the query finds, on the same rule per index.
 *
 * Whether a field belongs to a data source is decided exactly as Boost
 * decides where to write it (stream_build_data_source_map()), so a graph is
 * only made where values will be stored.  A graph created once is recorded
 * in stream_graphs and not created again after an administrator deletes it.
 * Interface graphs that repeat a polled Device's SNMP ones are left out
 * unless Create Duplicate Interface Graphs is on.
 *
 * Only Graph Templates associated with the provider on Data Streams >
 * Templates are created, so a template still being built makes no graphs.
 * The Graph Templates of the plugin's own Device Templates, recognized by
 * the hashes in templates/*.xml, are associated when they are imported;
 * anything else starts not associated.  Every metric of a Device looked at
 * records whether a Graph Template uses it (template_state), which Data
 * Streams > All Metrics and Device Metrics show to find data no template uses.
 * A metric an administrator ignores there (stream_metrics_ignored) is shown
 * as an Ignored Data Source instead of No Graph Template.
 */

/** stream_metrics_last.template_state: not looked at yet, no Graph Template uses the metric, one does but is not associated, one is associated. */
const STREAM_TEMPLATE_UNCHECKED  = 0;
const STREAM_TEMPLATE_NONE       = 1;
const STREAM_TEMPLATE_UNASSOCIATED = 2;
const STREAM_TEMPLATE_ASSOCIATED = 3;

/**
 * Joins the ignored metrics onto stream_metrics_last AS smu and
 * stream_providers AS sp; smi.provider is NULL unless the metric is ignored.
 *
 * @return string The LEFT JOIN clause.
 */
function stream_metrics_ignored_join(): string {
	return 'LEFT JOIN stream_metrics_ignored AS smi
		ON smi.provider = sp.provider
		AND smi.class = smu.class
		AND smi.field = smu.field';
}

/**
 * The SQL expression of a metric's template state.  An ignored metric that
 * a Graph Template graphs anyway is still shown as Graphed.
 *
 * @return string The expression, on stream_metrics_last AS smu joined by
 *                stream_metrics_ignored_join().
 */
function stream_metrics_template_sql(): string {
	return 'CASE
		WHEN smi.provider IS NOT NULL AND (smu.host_id = 0 OR smu.template_state <> ' . STREAM_TEMPLATE_ASSOCIATED . ') THEN "ignored"
		WHEN smu.host_id = 0 THEN "no_device"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_NONE . ' THEN "no_template"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_UNASSOCIATED . ' THEN "not_associated"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_ASSOCIATED . ' THEN "associated"
		ELSE "unchecked"
		END';
}

/** Devices looked at per Stream poller run; the rest wait for the next run. */
const STREAM_GRAPH_HOSTS_PER_RUN = 200;

/**
 * Creates the graphs of the Devices with new metrics.  Runs on the main
 * server, where Cacti creates graphs, for every Data Collector's Devices.
 *
 * @param int $limit Devices to look at in this run.
 *
 * @return array Numbers of Devices looked at and graphs created.
 */
function stream_create_graphs(int $limit = STREAM_GRAPH_HOSTS_PER_RUN): array {
	$stats = array('hosts' => 0, 'graphs' => 0);

	if (read_config_option('stream_graph_automation') != 'on') {
		return $stats;
	}

	stream_graph_check_templates();

	// Rows of a sender detached from a polled Device are never graphed, so they must not take a Device's place here
	$hosts = db_fetch_assoc_prepared('SELECT DISTINCT sml.host_id
		FROM stream_metrics_last AS sml
		INNER JOIN host AS h
		ON h.id = sml.host_id
		WHERE sml.graphed = 0
		AND sml.host_id > 0
		AND h.deleted = ""
		AND h.disabled = ""
		AND NOT ' . stream_detached_sql('sml') . '
		ORDER BY sml.host_id
		LIMIT ' . max(1, $limit));

	foreach (is_array($hosts) ? $hosts : array() as $host) {
		$host_id = (int) $host['host_id'];

		// A removal holds the Device; it is looked at again next run, as its metrics stay unclaimed
		if (!cacti_sizeof(stream_device_lock(array($host_id), 0))) {
			continue;
		}

		try {
			// Claimed first, so metrics arriving meanwhile wait for the next run instead of being skipped; a class not
			// recorded yet waits too, for the next run's discovery to Enable or Disable it
			db_execute_prepared('UPDATE stream_metrics_last
				SET graphed = 1
				WHERE host_id = ?
				AND graphed = 0' . (stream_classes_ready() ? '
				AND EXISTS (SELECT 1
					FROM stream_device_classes AS sdc
					WHERE sdc.host_id = stream_metrics_last.host_id
					AND sdc.class = stream_metrics_last.class)' : ''),
				array($host_id));

			$stats['hosts']++;
			$stats['graphs'] += stream_create_device_graphs($host_id);
		} finally {
			stream_device_unlock(array($host_id));
		}
	}

	return $stats;
}

/**
 * Looks at every Device's metrics again when Graph Templates, Data Templates
 * or data queries were added or removed, such as by importing a Device
 * Template, so data that arrived before its templates gets its graphs.
 *
 * @return bool True when the Devices are looked at again.
 */
function stream_graph_check_templates(): bool {
	$row = db_fetch_row('SELECT
		(SELECT CONCAT(COUNT(*), ":", IFNULL(MAX(id), 0)) FROM graph_templates) AS graph_templates,
		(SELECT CONCAT(COUNT(*), ":", IFNULL(MAX(id), 0)) FROM data_template) AS data_templates,
		(SELECT CONCAT(COUNT(*), ":", IFNULL(MAX(id), 0)) FROM snmp_query_graph) AS query_graphs');

	$signature = md5(implode('|', is_array($row) ? $row : array()));
	$previous  = read_config_option('stream_graph_templates');

	if ($previous == $signature) {
		return false;
	}

	set_config_option('stream_graph_templates', $signature);

	// Templates of the plugin's own Device Templates are associated as they are imported
	stream_graph_associate_shipped();

	if ($previous == '') {
		return false;
	}

	db_execute('UPDATE stream_metrics_last SET graphed = 0 WHERE host_id > 0 AND graphed = 1');

	return true;
}

/**
 * Creates the graphs a Device's received data is ready for.
 *
 * @param int $host_id The Device.
 *
 * @return int The number of graphs created.
 */
function stream_create_device_graphs(int $host_id): int {
	$host = db_fetch_row_prepared('SELECT id, poller_id, availability_method
		FROM host
		WHERE id = ?
		AND deleted = ""',
		array($host_id));

	if (!cacti_sizeof($host)) {
		return 0;
	}

	// A Disabled class gets no graphs, data sources or data query indexes, nor does a sender detached from a polled Device
	$rows = db_fetch_assoc_prepared('SELECT sp.provider, sml.provider_id, sml.receiver_id, sml.host, sml.class, sml.class_index, sml.field, sml.value, sml.tags, sml.template_state, sml.dstype
		FROM stream_metrics_last AS sml
		INNER JOIN stream_providers AS sp
		ON sp.id = sml.provider_id
		WHERE sml.host_id = ?
		AND ' . stream_class_enabled_sql('sml') . ((int) $host['availability_method'] != AVAIL_STREAM ? '
		AND NOT ' . stream_detached_sql('sml') : ''),
		array($host_id));

	$rows = is_array($rows) ? $rows : array();

	if (!cacti_sizeof($rows)) {
		return 0;
	}

	stream_require_device_libraries();

	$received  = stream_graph_keys($host_id, $rows);
	$created   = 0;
	$consumers = array();

	$plain = stream_graph_plain_templates();

	foreach (stream_graph_ready_plain($host_id, $plain['data_sources'], $plain['graphs'], $received, $consumers) as $graph_template_id) {
		if (stream_graph_associated((string) ($plain['providers'][$graph_template_id] ?? ''), $graph_template_id)) {
			$created += stream_graph_create($host_id, $graph_template_id);
		}
	}

	$created += stream_graph_query_graphs($host_id, $rows, $received, (int) $host['availability_method'] != AVAIL_STREAM, $consumers);

	stream_graph_store_states($host_id, $rows, stream_graph_metric_states($host_id, $rows, $consumers));

	if ($created) {
		// New data sources take Boost writes once the receivers reload the Device's map, within a minute
		stream_cache_delete('dsmap', (string) $host_id);

		// A remote Data Collector keeps a copy of its Devices for when it cannot reach the main server
		if ($host['poller_id'] > 1) {
			api_device_cache_crc_update($host['poller_id']);

			if (remote_poller_up($host['poller_id'])) {
				api_device_replicate_out($host_id, $host['poller_id']);
			}
		}

		cacti_log(sprintf('NOTE: Stream created %d graphs for Device[%d] from the data it received', $created, $host_id), false, 'STREAM');
	}

	return $created;
}

/**
 * The keys, as Boost builds them, of the metrics a Device has received.  A
 * metric also answers keys for any index, which data queries indexed by
 * class name use.
 *
 * @param int   $host_id The Device.
 * @param array $rows    Rows of provider, class, class_index and field.
 *
 * @return array Key => true or the set of received OTLP data source types.
 */
function stream_graph_keys(int $host_id, array $rows): array {
	$keys = array();

	foreach ($rows as $row) {
		$provider = (string) $row['provider'];
		$class    = (string) $row['class'];
		$field    = (string) $row['field'];

		foreach (array((string) $row['class_index'], '*') as $index) {
			$key = stream_data_source_key($host_id, $provider, $class, $index, $field);

			if ($provider === 'otlp') {
				$keys[$key][$row['dstype'] ?? 'gauge'] = true;
			} else {
				$keys[$key] = true;
			}
		}
	}

	return $keys;
}

/**
 * The Stream Data templates and the Graph Templates that use them, read once
 * every five minutes.
 *
 * @return array 'data_sources': rows of data_template_id, data_source_name,
 *               data_source_type_id, provider and class; 'graphs':
 *               graph_template_id => list of data_template_ids; 'providers':
 *               graph_template_id => the provider of its Stream Data templates.
 */
function stream_graph_plain_templates(): array {
	return stream_cache_get('graph_templates', 'plain', 300, function () {
		$data_sources = db_fetch_assoc_prepared("SELECT dtd.data_template_id, dtr.data_source_name, dtr.data_source_type_id,
			MAX(CASE WHEN dif.data_name = 'provider' THEN did.value END) AS provider,
			MAX(CASE WHEN dif.data_name = 'class' THEN did.value END) AS class
			FROM data_template_data AS dtd
			INNER JOIN data_input AS di
			ON di.id = dtd.data_input_id
			INNER JOIN data_template_rrd AS dtr
			ON dtr.data_template_id = dtd.data_template_id
			AND dtr.local_data_id = 0
			INNER JOIN data_input_data AS did
			ON did.data_template_data_id = dtd.id
			INNER JOIN data_input_fields AS dif
			ON dif.id = did.data_input_field_id
			WHERE dtd.local_data_id = 0
			AND di.type_id = ?
			GROUP BY dtd.data_template_id, dtr.data_source_name, dtr.data_source_type_id",
			array(DATA_INPUT_TYPE_STREAM));

		$data_sources = is_array($data_sources) ? $data_sources : array();
		$graphs       = array();
		$template_of  = array();
		$providers    = array();

		foreach ($data_sources as $row) {
			$template_of[(int) $row['data_template_id']] = (string) $row['provider'];
		}

		foreach (stream_graph_template_data_sources() as $row) {
			$graphs[(int) $row['graph_template_id']][(int) $row['data_template_id']] = (int) $row['data_template_id'];
		}

		// The provider whose data a Stream Data graph shows, which it is associated with
		foreach ($graphs as $graph_template_id => $data_template_ids) {
			foreach ($data_template_ids as $data_template_id) {
				if (isset($template_of[$data_template_id])) {
					$providers[$graph_template_id] = $template_of[$data_template_id];

					break;
				}
			}
		}

		return array(
			'data_sources' => $data_sources,
			'graphs'       => array_map('array_values', $graphs),
			'providers'    => $providers,
		);
	});
}

/**
 * The data sources of every Graph Template: rows of graph_template_id,
 * data_template_id, data_source_name and data_source_type_id.
 *
 * @return array The rows.
 */
function stream_graph_template_data_sources(): array {
	$rows = db_fetch_assoc('SELECT DISTINCT gti.graph_template_id, dtr.data_template_id, dtr.data_source_name, dtr.data_source_type_id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		WHERE gti.local_graph_id = 0
		AND dtr.local_data_id = 0');

	return is_array($rows) ? $rows : array();
}

/**
 * Picks the Graph Templates of Stream Data templates whose data has arrived:
 * every Data Template a Graph Template uses must be a Stream Data template
 * with at least one field received.
 *
 * @param int   $host_id      The Device.
 * @param array $data_sources Stream Data template data sources, see
 *                            stream_graph_plain_templates().
 * @param array $graphs       graph_template_id => data_template_ids.
 * @param array $received     The Device's keys, see stream_graph_keys().
 * @param array $consumers    Filled with key => graph_template_id =>
 *                            provider, the Graph Templates that would store
 *                            each key.
 *
 * @return array The ready graph_template_ids.
 */
function stream_graph_ready_plain(int $host_id, array $data_sources, array $graphs, array $received, array &$consumers = array()): array {
	$stream = array();
	$ready  = array();
	$users  = array();

	foreach ($graphs as $graph_template_id => $data_template_ids) {
		foreach ($data_template_ids as $data_template_id) {
			$users[$data_template_id][] = (int) $graph_template_id;
		}
	}

	foreach ($data_sources as $row) {
		$data_template_id = (int) $row['data_template_id'];

		$stream[$data_template_id] = true;

		foreach (stream_graph_row_keys($host_id, $row + array('local_data_id' => $data_template_id), null) as $key) {
			if (!stream_graph_type_matches($received, $key, $row)) {
				continue;
			}

			foreach ($users[$data_template_id] ?? array() as $graph_template_id) {
				$consumers[$key][$graph_template_id] = (string) $row['provider'];
			}

			if (isset($received[$key])) {
				$ready[$data_template_id] = true;
			}
		}
	}

	$templates = array();

	foreach ($graphs as $graph_template_id => $data_template_ids) {
		if (!cacti_sizeof($data_template_ids)) {
			continue;
		}

		foreach ($data_template_ids as $data_template_id) {
			if (!isset($stream[$data_template_id]) || !isset($ready[$data_template_id])) {
				continue 2;
			}
		}

		$templates[] = (int) $graph_template_id;
	}

	return $templates;
}

/**
 * Match the aggregation Boost will write. Only OTLP reports different
 * aggregations for the same field.
 *
 * @param array  $received The Device's keys from stream_graph_keys().
 * @param string $key      The field key.
 * @param array  $row      The target data source.
 *
 * @return bool Whether a reported aggregation is compatible with the target.
 */
function stream_graph_type_matches(array $received, string $key, array $row): bool {
	if (!is_array($received[$key] ?? null)) {
		return true;
	}

	$type = STREAM_DS_TYPE_NAMES[(int) $row['data_source_type_id']] ?? 'gauge';

	return isset($received[$key][$type]);
}

/**
 * Tells whether a data source would receive one of the Device's metrics.
 *
 * @param int        $host_id  The Device.
 * @param array      $row      A Stream Data source row (provider and class),
 *                             or with $stream a Stream Data Query source row
 *                             (snmp_query_id and snmp_index).
 * @param array|null $stream   The data query's <stream> block, for a query row.
 * @param array      $received The Device's keys, see stream_graph_keys().
 *
 * @return bool True when one of its keys was received.
 */
function stream_graph_row_received(int $host_id, array $row, ?array $stream, array $received): bool {
	foreach (stream_graph_row_keys($host_id, $row, $stream) as $key) {
		if (isset($received[$key]) && stream_graph_type_matches($received, $key, $row)) {
			return true;
		}
	}

	return false;
}

/**
 * The keys of the metrics a data source would store, as Boost maps them.
 *
 * @param int        $host_id The Device.
 * @param array      $row     See stream_graph_row_received().
 * @param array|null $stream  The data query's <stream> block, for a query row.
 *
 * @return array The keys.
 */
function stream_graph_row_keys(int $host_id, array $row, ?array $stream): array {
	if ($stream === null) {
		$map = stream_build_data_source_map($host_id, array($row), array(), array());
	} else {
		$map = stream_build_data_source_map($host_id, array(), array($row), array((int) $row['snmp_query_id'] => $stream));
	}

	return array_map('strval', array_keys($map));
}

/**
 * Tells whether the data of one index of a Stream Data Query graph has
 * arrived: for every Data Template of the Graph Template, a field of the
 * index that one of its data sources stores.
 *
 * @param int    $host_id       The Device.
 * @param int    $snmp_query_id The data query.
 * @param array  $stream        Its <stream> block.
 * @param string $index         The index.
 * @param array  $data_sources  The Graph Template's data sources: rows of
 *                              data_template_id, data_source_name and
 *                              data_source_type_id.
 * @param array  $received      The Device's keys, see stream_graph_keys().
 * @param array  $consumers     Filled as in stream_graph_ready_plain().
 *
 * @return bool True when the graph's data has arrived.
 */
function stream_graph_index_ready(int $host_id, int $snmp_query_id, array $stream, string $index, array $data_sources, array $received, array &$consumers = array()): bool {
	$templates = array();

	foreach ($data_sources as $row) {
		$data_template_id = (int) $row['data_template_id'];

		$templates[$data_template_id] = $templates[$data_template_id] ?? false;

		foreach (stream_graph_row_keys($host_id, array(
			'local_data_id'       => 0,
			'snmp_query_id'       => $snmp_query_id,
			'snmp_index'          => $index,
			'data_source_name'    => (string) $row['data_source_name'],
			'data_source_type_id' => (int) $row['data_source_type_id'],
		), $stream) as $key) {
			if (!stream_graph_type_matches($received, $key, $row)) {
				continue;
			}

			if (isset($row['graph_template_id'])) {
				$consumers[$key][(int) $row['graph_template_id']] = (string) ($stream['provider'] ?? '');
			}

			if (isset($received[$key])) {
				$templates[$data_template_id] = true;
			}
		}
	}

	return cacti_sizeof($templates) > 0 && !in_array(false, $templates, true);
}

/**
 * The Stream Data Queries with their <stream> blocks, read once every five
 * minutes.
 *
 * @return array snmp_query_id => <stream> block.
 */
function stream_graph_queries(): array {
	return stream_cache_get('graph_templates', 'queries', 300, function () {
		$queries = array();

		$ids = db_fetch_assoc_prepared('SELECT sq.id
			FROM snmp_query AS sq
			INNER JOIN data_input AS di
			ON di.id = sq.data_input_id
			WHERE di.type_id = ?
			ORDER BY sq.id',
			array(DATA_INPUT_TYPE_STREAM_QUERY));

		foreach (is_array($ids) ? $ids : array() as $row) {
			$query = get_data_query_array($row['id']);

			if (isset($query['stream']) && is_array($query['stream']) && ($query['stream']['provider'] ?? '') != '') {
				$queries[(int) $row['id']] = $query['stream'];
			}
		}

		return $queries;
	});
}

/**
 * Adds the Stream Data Queries whose data a Device sends and creates their
 * graphs for the indexes whose data has arrived.
 *
 * @param int   $host_id  The Device.
 * @param array $rows     The Device's metrics: provider, class, class_index, field and tags.
 * @param array $received The Device's keys, see stream_graph_keys().
 * @param bool  $polled    True for a Device that Cacti also polls.
 * @param array $consumers Filled as in stream_graph_ready_plain().
 *
 * @return int The number of graphs created.
 */
function stream_graph_query_graphs(int $host_id, array $rows, array $received, bool $polled, array &$consumers = array()): int {
	$providers = array_flip(array_column($rows, 'provider'));
	$created   = 0;
	$own       = array();

	if ($polled) {
		// The Device's own data queries tell which telemetry graphs would repeat SNMP ones
		$own = db_fetch_assoc_prepared('SELECT sq.name, sq.xml_path
			FROM host_snmp_query AS hsq
			INNER JOIN snmp_query AS sq
			ON sq.id = hsq.snmp_query_id
			INNER JOIN data_input AS di
			ON di.id = sq.data_input_id
			WHERE hsq.host_id = ?
			AND di.type_id != ?',
			array($host_id, DATA_INPUT_TYPE_STREAM_QUERY));

		$own = is_array($own) ? $own : array();
	}

	foreach (stream_graph_queries() as $snmp_query_id => $stream) {
		if (!isset($providers[$stream['provider']])) {
			continue;
		}

		$query_rows = stream_graph_query_rows($rows, $stream);
		$nonzero    = ($stream['requires_nonzero'] ?? '') == 'on';
		$keep       = $nonzero ? stream_data_query_cached_indexes($host_id, $snmp_query_id) : array();
		$indexes    = stream_select_data_query_indexes($query_rows, $stream, false, $keep);

		// Indexes still idle under <requires_nonzero> get no graphs, but their metrics have a template waiting
		$idle = $nonzero ? array_values(array_diff(stream_select_data_query_indexes($query_rows, $stream, true), $indexes)) : array();

		if (!cacti_sizeof($indexes) && !cacti_sizeof($idle)) {
			continue;
		}

		// Added even while every index is idle, so the re-index finds the first to become active
		stream_graph_add_query($host_id, $snmp_query_id, $indexes);

		// Their data is still used, so the metrics count as having a template
		$overlaps = $polled && read_config_option('stream_attach_duplicates') != 'on' && stream_query_overlaps($stream, $own);

		$query_graphs = db_fetch_assoc_prepared('SELECT id, graph_template_id
			FROM snmp_query_graph
			WHERE snmp_query_id = ?
			ORDER BY id',
			array($snmp_query_id));

		if (!cacti_sizeof($query_graphs)) {
			continue;
		}

		$index_on = (string) get_best_data_query_index_type($host_id, $snmp_query_id);

		foreach ($query_graphs as $query_graph) {
			$data_sources = array_values(array_filter(stream_graph_template_data_sources_cached(), function ($row) use ($query_graph) {
				return (int) $row['graph_template_id'] == (int) $query_graph['graph_template_id'];
			}));

			$associated = stream_graph_associated((string) $stream['provider'], (int) $query_graph['graph_template_id']);

			foreach ($indexes as $index) {
				$ready = stream_graph_index_ready($host_id, $snmp_query_id, $stream, (string) $index, $data_sources, $received, $consumers);

				if ($ready && $associated && !$overlaps) {
					$created += stream_graph_create($host_id, (int) $query_graph['graph_template_id'], $snmp_query_id, (string) $index, (int) $query_graph['id'], $index_on);
				}
			}

			foreach ($idle as $index) {
				stream_graph_index_ready($host_id, $snmp_query_id, $stream, (string) $index, $data_sources, $received, $consumers);
			}
		}
	}

	return $created;
}

/**
 * Picks the metrics a Stream Data Query reads its indexes from, as
 * stream_data_query_rows() does in the database: the provider's metrics, of
 * the query's class unless the query is indexed by class name.
 *
 * @param array $rows   The Device's metrics: provider, class, class_index, field and tags.
 * @param array $stream The data query's <stream> block.
 *
 * @return array The rows.
 */
function stream_graph_query_rows(array $rows, array $stream): array {
	$provider = (string) ($stream['provider'] ?? '');
	$by_class = ($stream['index_source'] ?? 'class_index') != 'class';
	$class    = (string) ($stream['class'] ?? '');

	return array_values(array_filter($rows, function ($row) use ($provider, $by_class, $class) {
		return $row['provider'] == $provider && (!$by_class || $row['class'] == $class);
	}));
}

/**
 * Gives a Device a Device Template's data queries and Graph Templates, so
 * they are listed on the Device and the Create Graphs page, without creating
 * graphs: those follow their data.  Cacti's own template change runs graph
 * automation for every Graph Template, which is what Stream Devices avoid.
 * Stream data queries are re-run by the Stream poller, so their re-index
 * method is None.
 *
 * @param int $host_id     The Device.
 * @param int $template_id The Device Template.
 *
 * @return array Numbers of data queries and Graph Templates added.
 */
function stream_associate_template(int $host_id, int $template_id): array {
	$stats = array('queries' => 0, 'graph_templates' => 0);

	if ($template_id <= 0) {
		return $stats;
	}

	$graph_templates = array_column(db_fetch_assoc_prepared('SELECT graph_template_id
		FROM host_template_graph
		WHERE host_template_id = ?',
		[$template_id]) ?: [], 'graph_template_id');

	$data_queries = array_column(db_fetch_assoc_prepared('SELECT snmp_query_id
		FROM host_template_snmp_query
		WHERE host_template_id = ?',
		[$template_id]) ?: [], 'snmp_query_id');

	foreach ($graph_templates as $graph_template_id) {
		db_execute_prepared('INSERT IGNORE INTO host_graph
			(host_id, graph_template_id)
			VALUES (?, ?)',
			array($host_id, $graph_template_id));

		$stats['graph_templates'] += db_affected_rows();
	}

	foreach ($data_queries as $snmp_query_id) {
		db_execute_prepared('INSERT IGNORE INTO host_snmp_query
			(host_id, snmp_query_id, reindex_method)
			VALUES (?, ?, ?)',
			array($host_id, $snmp_query_id, DATA_QUERY_AUTOINDEX_NONE));

		$stats['queries'] += db_affected_rows();

		// On a remote Data Collector Cacti prints the query log for its remote agent
		ob_start();

		run_data_query($host_id, $snmp_query_id);

		ob_end_clean();
	}

	return $stats;
}

/**
 * Changes the Device Template of an existing Stream Device, as a Device Rule
 * does, without Cacti's graph automation; see stream_associate_template().
 * Plugins hear of it through Cacti's device_template_change hook.
 *
 * @param int $host_id     The Device.
 * @param int $template_id The Device Template.
 *
 * @return void
 */
function stream_device_set_template(int $host_id, int $template_id): void {
	db_execute_prepared('UPDATE host
		SET host_template_id = ?
		WHERE id = ?
		AND deleted = ""',
		array($template_id, $host_id));

	stream_associate_template($host_id, $template_id);

	api_plugin_hook_function('device_template_change', array('device_id' => $host_id, 'device_template_id' => $template_id));

	$poller_id = (int) db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id = ?', array($host_id));

	// A remote Data Collector keeps a copy of its Devices for when it cannot reach the main server
	if ($poller_id > 1) {
		api_device_cache_crc_update($poller_id);

		if (remote_poller_up($poller_id)) {
			api_device_replicate_out($host_id, $poller_id);
		}
	}
}

/**
 * The data sources of every Graph Template, read once every five minutes.
 *
 * @return array See stream_graph_template_data_sources().
 */
function stream_graph_template_data_sources_cached(): array {
	return stream_cache_get('graph_templates', 'data_sources', 300, 'stream_graph_template_data_sources');
}

/**
 * Adds a Stream Data Query to a Device and fills its index cache when the
 * indexes changed.  Stream data queries are re-run by the Stream poller, so
 * Cacti's re-index methods do not apply.
 *
 * @param int   $host_id       The Device.
 * @param int   $snmp_query_id The data query.
 * @param array $indexes       The indexes its data has.
 *
 * @return void
 */
function stream_graph_add_query(int $host_id, int $snmp_query_id, array $indexes): void {
	db_execute_prepared('INSERT IGNORE INTO host_snmp_query
		(host_id, snmp_query_id, reindex_method)
		VALUES (?, ?, ?)',
		array($host_id, $snmp_query_id, DATA_QUERY_AUTOINDEX_NONE));

	$cached = stream_data_query_cached_indexes($host_id, $snmp_query_id);

	$indexes = array_map('strval', $indexes);

	sort($indexes, SORT_STRING);
	sort($cached, SORT_STRING);

	if ($indexes != $cached) {
		// On a remote Data Collector Cacti prints the query log for its remote agent; this caller has no use for it
		ob_start();

		run_data_query($host_id, $snmp_query_id);

		ob_end_clean();
	}
}

/**
 * Creates one graph unless the Device has it, or had it: a graph created
 * from received data and later deleted is not created again.
 *
 * @param int    $host_id             The Device.
 * @param int    $graph_template_id   The Graph Template.
 * @param int    $snmp_query_id       The data query, or 0.
 * @param string $snmp_index          The index, or ''.
 * @param int    $snmp_query_graph_id The data query graph, or 0.
 * @param string $index_on            The data query field the index is read from.
 *
 * @return int 1 when the graph was created, otherwise 0.
 */
function stream_graph_create(int $host_id, int $graph_template_id, int $snmp_query_id = 0, string $snmp_index = '', int $snmp_query_graph_id = 0, string $index_on = ''): int {
	$snmp_index = substr($snmp_index, 0, 191);

	$recorded = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM stream_graphs
		WHERE host_id = ?
		AND graph_template_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?',
		array($host_id, $graph_template_id, $snmp_query_id, $snmp_index));

	if ($recorded > 0) {
		return 0;
	}

	$local_graph_id = (int) db_fetch_cell_prepared('SELECT id
		FROM graph_local
		WHERE host_id = ?
		AND graph_template_id = ?
		AND snmp_query_id = ?
		AND snmp_index = ?
		LIMIT 1',
		array($host_id, $graph_template_id, $snmp_query_id, $snmp_index));

	$created = 0;

	if ($local_graph_id == 0) {
		if ($snmp_query_id > 0) {
			$query = array(
				'snmp_query_id'       => $snmp_query_id,
				'snmp_index_on'       => $index_on,
				'snmp_query_graph_id' => $snmp_query_graph_id,
				'snmp_index'          => $snmp_index,
			);
		} else {
			$query = array();

			// As Cacti lists a Device's Graph Templates on its page
			db_execute_prepared('INSERT IGNORE INTO host_graph
				(host_id, graph_template_id)
				VALUES (?, ?)',
				array($host_id, $graph_template_id));
		}

		$suggested = array();
		$result    = create_complete_graph_from_template($graph_template_id, $host_id, $query, $suggested);

		$local_graph_id = (int) (is_array($result) ? ($result['local_graph_id'] ?? 0) : 0);

		if ($local_graph_id == 0) {
			cacti_log(sprintf('WARNING: Stream could not create a graph of Graph Template[%d] for Device[%d]%s', $graph_template_id, $host_id, $snmp_query_id ? sprintf(', Data Query[%d] index %s', $snmp_query_id, $snmp_index) : ''), false, 'STREAM');

			return 0;
		}

		$created = 1;
	}

	db_execute_prepared('INSERT IGNORE INTO stream_graphs
		(host_id, graph_template_id, snmp_query_id, snmp_index, local_graph_id)
		VALUES (?, ?, ?, ?, ?)',
		array($host_id, $graph_template_id, $snmp_query_id, $snmp_index, $local_graph_id));

	return $created;
}

/**
 * The Graph Templates associated with each provider, read once a minute.
 *
 * @return array 'provider|graph_template_id' => true.
 */
function stream_graph_associations(): array {
	return stream_cache_get('graph_templates', 'associations', 60, function () {
		$rows = db_fetch_assoc('SELECT provider, graph_template_id
			FROM stream_template_associations
			WHERE associated = "on"');

		$associated = array();

		foreach (is_array($rows) ? $rows : array() as $row) {
			$associated[$row['provider'] . '|' . $row['graph_template_id']] = true;
		}

		return $associated;
	});
}

/**
 * Tells whether the graphs of a Graph Template are created from a
 * provider's data.
 *
 * @param string $provider          The provider name, such as telegraf.
 * @param int    $graph_template_id The Graph Template.
 *
 * @return bool True when it is associated.
 */
function stream_graph_associated(string $provider, int $graph_template_id): bool {
	return isset(stream_graph_associations()[$provider . '|' . $graph_template_id]);
}

/**
 * Works out, for each of a Device's metrics, whether a Graph Template would
 * store it, and whether that template is associated with the provider.
 *
 * @param int   $host_id   The Device.
 * @param array $rows      The Device's metrics.
 * @param array $consumers key => graph_template_id => provider.
 *
 * @return array Row number => STREAM_TEMPLATE_NONE, _UNASSOCIATED or _ASSOCIATED.
 */
function stream_graph_metric_states(int $host_id, array $rows, array $consumers): array {
	$states = array();

	foreach ($rows as $i => $row) {
		$users = array();

		foreach (array((string) $row['class_index'], '*') as $index) {
			$users += $consumers[stream_data_source_key($host_id, (string) $row['provider'], (string) $row['class'], $index, (string) $row['field'])] ?? array();
		}

		$state = cacti_sizeof($users) ? STREAM_TEMPLATE_UNASSOCIATED : STREAM_TEMPLATE_NONE;

		foreach ($users as $graph_template_id => $provider) {
			if (stream_graph_associated($provider, (int) $graph_template_id)) {
				$state = STREAM_TEMPLATE_ASSOCIATED;

				break;
			}
		}

		$states[$i] = $state;
	}

	return $states;
}

/**
 * Records the template state of a Device's metrics for Data Streams >
 * Metrics, a few hundred rows per statement.  Rows read with their stored
 * template_state are only written when it changes, as a Device can send tens
 * of thousands of metrics, such as a database server's tables and indexes.
 *
 * @param int   $host_id The Device.
 * @param array $rows    The Device's metrics, with provider_id, receiver_id,
 *                       host, class, class_index, field and optionally
 *                       template_state.
 * @param array $states  Row number => state.
 *
 * @return void
 */
function stream_graph_store_states(int $host_id, array $rows, array $states): void {
	$by_state = array();

	foreach ($states as $i => $state) {
		if (isset($rows[$i]['template_state']) && (int) $rows[$i]['template_state'] === (int) $state) {
			continue;
		}

		$by_state[$state][] = $rows[$i];
	}

	foreach ($by_state as $state => $members) {
		foreach (array_chunk($members, 500) as $chunk) {
			$params = array($state, $host_id);

			foreach ($chunk as $row) {
				array_push($params, $row['provider_id'], $row['receiver_id'], $row['host'], $row['class'], $row['class_index'], $row['field']);
			}

			db_execute_prepared('UPDATE stream_metrics_last
				SET template_state = ?
				WHERE host_id = ?
				AND (provider_id, receiver_id, host, class, class_index, field) IN (' . implode(', ', array_fill(0, cacti_sizeof($chunk), '(?, ?, ?, ?, ?, ?)')) . ')',
				$params);
		}
	}
}

/**
 * The hashes of the Graph Templates the plugin ships in templates/*.xml,
 * as Cacti stores them once imported.
 *
 * @return array Hash => true.
 */
function stream_graph_shipped_hashes(): array {
	static $hashes = null;

	if ($hashes === null) {
		$hashes = array();

		foreach (glob(dirname(__DIR__) . '/templates/*.xml') ?: array() as $file) {
			if (preg_match_all('/<hash_00[0-9]{4}([0-9a-f]{32})>/', (string) file_get_contents($file), $matches)) {
				$hashes += array_fill_keys($matches[1], true);
			}
		}
	}

	return $hashes;
}

/**
 * Lists the Graph Templates that can show each provider's data: those of
 * Stream Data templates naming the provider, and those of the Stream Data
 * Queries reading it.
 *
 * @return array Rows of provider, graph_template_id and snmp_query_id (0 for
 *               a Stream Data graph), one per provider and Graph Template.
 */
function stream_graph_candidates(): array {
	$plain      = stream_graph_plain_templates();
	$stream     = array_flip(array_map('intval', array_column($plain['data_sources'], 'data_template_id')));
	$candidates = array();

	foreach ($plain['graphs'] as $graph_template_id => $data_template_ids) {
		// Every Data Template of the graph must be a Stream Data template
		if (!cacti_sizeof($data_template_ids) || cacti_sizeof(array_diff_key(array_flip($data_template_ids), $stream)) || !isset($plain['providers'][$graph_template_id])) {
			continue;
		}

		$provider = $plain['providers'][$graph_template_id];

		$candidates[$provider . '|' . $graph_template_id] = array('provider' => $provider, 'graph_template_id' => (int) $graph_template_id, 'snmp_query_id' => 0);
	}

	foreach (stream_graph_queries() as $snmp_query_id => $query) {
		$graphs = db_fetch_assoc_prepared('SELECT graph_template_id
			FROM snmp_query_graph
			WHERE snmp_query_id = ?',
			array($snmp_query_id));

		foreach (is_array($graphs) ? $graphs : array() as $graph) {
			$key = $query['provider'] . '|' . $graph['graph_template_id'];

			if (!isset($candidates[$key])) {
				$candidates[$key] = array('provider' => (string) $query['provider'], 'graph_template_id' => (int) $graph['graph_template_id'], 'snmp_query_id' => (int) $snmp_query_id);
			}
		}
	}

	return array_values($candidates);
}

/**
 * Associates the Graph Templates of the plugin's own Device Templates with
 * their providers, once: a template an administrator disassociated, or one
 * built or imported from elsewhere, is left alone.
 *
 * @return int The number of associations added.
 */
function stream_graph_associate_shipped(): int {
	$shipped = stream_graph_shipped_hashes();

	if (!cacti_sizeof($shipped)) {
		return 0;
	}

	$hashes = array_rekey(db_fetch_assoc('SELECT id, hash FROM graph_templates'), 'id', 'hash');
	$rows   = array();

	foreach (stream_graph_candidates() as $candidate) {
		if (isset($shipped[$hashes[$candidate['graph_template_id']] ?? ''])) {
			$rows[] = array($candidate['provider'], $candidate['graph_template_id']);
		}
	}

	if (!cacti_sizeof($rows)) {
		return 0;
	}

	stream_execute_rows('INSERT IGNORE INTO stream_template_associations
		(provider, graph_template_id, associated, source)
		VALUES ', '(?, ?, "on", "shipped")', $rows);

	stream_cache_delete('graph_templates', 'associations');

	return cacti_sizeof($rows);
}

/**
 * Associates or disassociates Graph Templates with providers, as Data
 * Streams > Templates does, and has the Stream poller look at every
 * Device again, so newly associated templates get their graphs.
 *
 * @param array $pairs      Rows of provider and graph_template_id.
 * @param bool  $associated True to associate.
 *
 * @return void
 */
function stream_graph_set_associations(array $pairs, bool $associated): void {
	$rows = array();

	foreach ($pairs as $pair) {
		$rows[] = array(substr((string) $pair['provider'], 0, 40), (int) $pair['graph_template_id'], $associated ? 'on' : '');
	}

	if (!cacti_sizeof($rows)) {
		return;
	}

	stream_execute_rows('INSERT INTO stream_template_associations
		(provider, graph_template_id, associated, source)
		VALUES ', '(?, ?, ?, "manual")', $rows, ' ON DUPLICATE KEY UPDATE
			associated = VALUES(associated),
			source = VALUES(source),
			changed = NOW()');

	stream_cache_delete('graph_templates', 'associations');

	db_execute('UPDATE stream_metrics_last SET graphed = 0 WHERE host_id > 0');
}
