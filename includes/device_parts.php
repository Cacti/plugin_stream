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
 * The parts of a Device.
 *
 * A Stream Device holds only what its senders feed.  A polled Device, such
 * as an SNMP polled router, can also have senders attached, and so holds a
 * Stream part, its Stream graphs, data sources and data queries, beside the
 * polled part Cacti's poller collects.  Data Streams > Devices removes
 * either part, or the whole Device.
 */

/**
 * The Graph Templates that graph Stream data sources.
 *
 * @return array The Graph Template ids.
 */
function stream_graph_template_ids(): array {
	return array_map('intval', array_column(db_fetch_assoc('SELECT DISTINCT gti.graph_template_id
		FROM graph_templates_item AS gti
		INNER JOIN data_template_rrd AS dtr
		ON dtr.id = gti.task_item_id
		INNER JOIN data_template_data AS dtd
		ON dtd.data_template_id = dtr.data_template_id
		AND dtd.local_data_id = 0
		WHERE gti.local_graph_id = 0
		AND gti.graph_template_id > 0
		AND dtd.data_input_id IN (' . stream_data_source_inputs() . ')') ?: array(), 'graph_template_id'));
}

/**
 * What a Device holds, split into its Stream and polled parts.
 *
 * @param int $host_id The Device.
 *
 * @return array description, hostname, stream (true for a Stream Device),
 *               senders, mixed (the graphs showing both Stream and polled
 *               data, which are in both parts), and for each part 'stream'
 *               and 'polled' the data_sources, graphs and queries (ids).
 */
function stream_device_parts(int $host_id): array {
	$host = db_fetch_row_prepared('SELECT id, description, hostname, availability_method, poller_id
		FROM host
		WHERE id = ?
		AND deleted = ""',
		array($host_id));

	if (!cacti_sizeof($host)) {
		return array();
	}

	$inputs = stream_data_source_inputs();

	$stream_ds = array_map('intval', array_column(db_fetch_assoc_prepared("SELECT dl.id
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dl.host_id = ?
		AND dtd.data_input_id IN ($inputs)",
		array($host_id)) ?: array(), 'id'));

	$polled_ds = array_map('intval', array_column(db_fetch_assoc_prepared("SELECT dl.id
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dl.host_id = ?
		AND dtd.data_input_id NOT IN ($inputs)",
		array($host_id)) ?: array(), 'id'));

	$stream_graphs = array_map('intval', array_column(stream_graphs_of_data_sources($stream_ds), 'local_graph_id'));

	// A graph showing both Stream and polled data would be left broken by removing either part, so it is in both
	$mixed = array_values(array_intersect($stream_graphs, array_map('intval', array_column(stream_graphs_of_data_sources($polled_ds), 'local_graph_id'))));

	// A graph is in the polled part unless it shows only Stream data, such as a graph without data sources
	$polled_graphs = array_values(array_unique(array_merge(array_diff(array_map('intval', array_column(db_fetch_assoc_prepared('SELECT id
		FROM graph_local
		WHERE host_id = ?',
		array($host_id)) ?: array(), 'id')), $stream_graphs), $mixed)));

	$queries = db_fetch_assoc_prepared('SELECT hsq.snmp_query_id, di.type_id
		FROM host_snmp_query AS hsq
		INNER JOIN snmp_query AS sq
		ON sq.id = hsq.snmp_query_id
		LEFT JOIN data_input AS di
		ON di.id = sq.data_input_id
		WHERE hsq.host_id = ?',
		array($host_id)) ?: array();

	$stream_queries = array();
	$polled_queries = array();

	foreach ($queries as $query) {
		if ((int) $query['type_id'] == DATA_INPUT_TYPE_STREAM_QUERY) {
			$stream_queries[] = (int) $query['snmp_query_id'];
		} else {
			$polled_queries[] = (int) $query['snmp_query_id'];
		}
	}

	$senders = array_column(db_fetch_assoc_prepared('SELECT host
		FROM stream_hosts
		WHERE host_id = ?
		UNION
		SELECT host
		FROM stream_host_links
		WHERE host_id = ?
		AND source != "detached"
		AND source != "ambiguous"',
		array($host_id, $host_id)) ?: array(), 'host');

	sort($senders, SORT_NATURAL | SORT_FLAG_CASE);

	return array(
		'id'          => (int) $host['id'],
		'description' => (string) $host['description'],
		'hostname'    => (string) $host['hostname'],
		'poller_id'   => (int) $host['poller_id'],
		'stream'      => (int) $host['availability_method'] == AVAIL_STREAM,
		'senders'     => $senders,
		'mixed'       => $mixed,
		'parts'       => array(
			'stream' => array('data_sources' => $stream_ds, 'graphs' => $stream_graphs, 'queries' => $stream_queries),
			'polled' => array('data_sources' => $polled_ds, 'graphs' => $polled_graphs, 'queries' => $polled_queries),
		),
	);
}

/**
 * Forgets what Stream recorded about a Device: its classes, created graphs,
 * collector state and the senders that fed it, which are looked up again.
 *
 * @param int   $host_id The Device.
 * @param array $senders The senders' names.
 *
 * @return void
 */
function stream_device_forget(int $host_id, array $senders): void {
	db_execute_prepared('DELETE FROM stream_device_classes WHERE host_id = ?', array($host_id));
	db_execute_prepared('DELETE FROM stream_graphs WHERE host_id = ?', array($host_id));
	db_execute_prepared('DELETE FROM stream_collector_state WHERE host_id = ?', array($host_id));
	db_execute_prepared('DELETE FROM stream_host_collectors WHERE host_id = ?', array($host_id));
	db_execute_prepared('UPDATE stream_metrics_last SET host_id = 0 WHERE host_id = ?', array($host_id));
	db_execute_prepared('UPDATE stream_hosts SET host_id = 0 WHERE host_id = ?', array($host_id));

	foreach ($senders as $sender) {
		stream_attach_forget((string) $sender);
	}

	stream_classes_forget($host_id);
	stream_cache_delete('polled', (string) $host_id);
}

/**
 * Removes the Stream part of a polled Device: its Stream graphs, data
 * sources, data queries with their index cache and Stream Graph Templates.
 * Its senders are detached, so they never attach to it again; with Device
 * Automation on, a sender that still reports gets a Stream Device of its
 * own.  The polled part is left as it is.
 *
 * @param int $host_id The Device.
 *
 * @return array Numbers of graphs, data_sources and queries removed.
 */
function stream_device_remove_stream_locked(int $host_id): array {
	$parts = stream_device_parts($host_id);

	if (!cacti_sizeof($parts) || $parts['stream']) {
		return array('graphs' => 0, 'data_sources' => 0, 'queries' => 0);
	}

	require_once(__DIR__ . '/rules.php');

	stream_require_device_libraries();

	$removed = stream_remove_data_sources($parts['parts']['stream']['data_sources'], true);

	foreach ($parts['parts']['stream']['queries'] as $snmp_query_id) {
		if (db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))) {
			api_device_dq_remove($host_id, $snmp_query_id);

			$removed['queries']++;
		}
	}

	$templates = stream_graph_template_ids();

	if (cacti_sizeof($templates)) {
		db_execute_prepared('DELETE FROM host_graph
			WHERE host_id = ?
			AND graph_template_id IN (' . implode(', ', $templates) . ')',
			array($host_id));
	}

	foreach ($parts['senders'] as $sender) {
		stream_attach_unlink((string) $sender);
	}

	if (stream_availability_supported()) {
		db_execute_prepared('UPDATE host SET stream_availability = ? WHERE id = ?', array(STREAM_AVAIL_NONE, $host_id));
	}

	stream_device_forget($host_id, $parts['senders']);

	cacti_log(sprintf('NOTE: Stream removed the Stream part of Device[%d]: %d graphs, %d data sources, %d data queries', $host_id, $removed['graphs'], $removed['data_sources'], $removed['queries']), false, 'STREAM');

	return array('graphs' => $removed['graphs'], 'data_sources' => $removed['data_sources'], 'queries' => $removed['queries']);
}

/**
 * Removes the polled part of a Device that senders also feed: the graphs,
 * data sources and data queries Cacti's poller collects, and its other Graph
 * Templates.  The Device becomes a Stream Device, up while its senders
 * report, and keeps its Stream part.
 *
 * @param int $host_id The Device.
 *
 * @return array Numbers of graphs, data_sources and queries removed.
 */
function stream_device_remove_polled_locked(int $host_id): array {
	$parts   = stream_device_parts($host_id);
	$removed = array('graphs' => 0, 'data_sources' => 0, 'queries' => 0);

	if (!cacti_sizeof($parts) || $parts['stream'] || !cacti_sizeof($parts['senders'])) {
		return $removed;
	}

	require_once(__DIR__ . '/rules.php');

	stream_require_device_libraries();

	$polled = $parts['parts']['polled'];

	if (cacti_sizeof($polled['graphs'])) {
		api_graph_remove_multi($polled['graphs']);
	}

	if (cacti_sizeof($polled['data_sources'])) {
		api_data_source_remove_multi($polled['data_sources']);
	}

	foreach ($polled['queries'] as $snmp_query_id) {
		api_device_dq_remove($host_id, $snmp_query_id);
	}

	$templates = stream_graph_template_ids();

	db_execute_prepared('DELETE FROM host_graph
		WHERE host_id = ?' . (cacti_sizeof($templates) ? '
		AND graph_template_id NOT IN (' . implode(', ', $templates) . ')' : ''),
		array($host_id));

	db_execute_prepared('UPDATE host
		SET availability_method = ?
		WHERE id = ?',
		array(AVAIL_STREAM, $host_id));

	if (stream_availability_supported()) {
		db_execute_prepared('UPDATE host SET stream_availability = ? WHERE id = ?', array(STREAM_AVAIL_NONE, $host_id));
	}

	stream_cache_delete('polled', (string) $host_id);

	// A remote Data Collector keeps a copy of its Devices for when it cannot reach the main server
	if ($parts['poller_id'] > 1) {
		api_device_cache_crc_update($parts['poller_id']);

		if (remote_poller_up($parts['poller_id'])) {
			api_device_replicate_out($host_id, $parts['poller_id']);
		}
	}

	$removed = array('graphs' => cacti_sizeof($polled['graphs']), 'data_sources' => cacti_sizeof($polled['data_sources']), 'queries' => cacti_sizeof($polled['queries']));

	cacti_log(sprintf('NOTE: Stream removed the polled part of Device[%d], which is now a Stream Device: %d graphs, %d data sources, %d data queries', $host_id, $removed['graphs'], $removed['data_sources'], $removed['queries']), false, 'STREAM');

	return $removed;
}

/**
 * Deletes a Device with all its graphs and data sources, and forgets what
 * Stream recorded about it.  With Device Automation on, a sender that still
 * reports gets a Device again.
 *
 * @param int $host_id The Device.
 *
 * @return bool True when the Device was deleted.
 */
function stream_device_delete_locked(int $host_id): bool {
	$parts = stream_device_parts($host_id);

	if (!cacti_sizeof($parts)) {
		return false;
	}

	require_once(__DIR__ . '/rules.php');

	stream_require_device_libraries();

	api_device_remove_multi(array($host_id));

	db_execute_prepared('DELETE FROM stream_host_links WHERE host_id = ? AND source != "detached"', array($host_id));

	stream_device_forget($host_id, $parts['senders']);

	cacti_log(sprintf('NOTE: Stream deleted Device[%d] %s', $host_id, $parts['description']), false, 'STREAM');

	return true;
}

/**
 * Runs a removal from a Device while stream_device_lock() holds it, so the
 * Stream poller does not create its graphs from what is being removed.
 *
 * @param int      $host_id The Device.
 * @param callable $remove  The removal.
 * @param mixed    $busy    What to return when the Device stays locked.
 *
 * @return mixed What the removal returns, or $busy.
 */
function stream_device_parts_locked(int $host_id, callable $remove, $busy) {
	$locked = stream_device_lock(array($host_id));

	if (!cacti_sizeof($locked)) {
		cacti_log(sprintf('WARNING: Stream could not remove part of Device[%d] while its graphs were being created; try again', $host_id), false, 'STREAM');

		return $busy;
	}

	try {
		return $remove($host_id);
	} finally {
		stream_device_unlock($locked);
	}
}

/**
 * Removes the Stream part of a polled Device; see
 * stream_device_remove_stream_locked().
 *
 * @param int $host_id The Device.
 *
 * @return array|null Numbers of graphs, data_sources and queries removed, or
 *                    null when the Device stayed busy.
 */
function stream_device_remove_stream(int $host_id): ?array {
	return stream_device_parts_locked($host_id, 'stream_device_remove_stream_locked', null);
}

/**
 * Removes the polled part of a Device; see stream_device_remove_polled_locked().
 *
 * @param int $host_id The Device.
 *
 * @return array|null Numbers of graphs, data_sources and queries removed, or
 *                    null when the Device stayed busy.
 */
function stream_device_remove_polled(int $host_id): ?array {
	return stream_device_parts_locked($host_id, 'stream_device_remove_polled_locked', null);
}

/**
 * Deletes a Device; see stream_device_delete_locked().
 *
 * @param int $host_id The Device.
 *
 * @return bool True when the Device was deleted.
 */
function stream_device_delete(int $host_id): bool {
	return stream_device_parts_locked($host_id, 'stream_device_delete_locked', false);
}
