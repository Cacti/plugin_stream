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
 * Classes a Device collects.
 *
 * A sender reports its metrics in classes, such as cpu, disk or
 * mysql_perf_schema.  Each class a Device's senders report is recorded in
 * stream_device_classes as Enabled or Disabled.  The metrics of a Disabled
 * class still arrive and are shown on Data Streams > Device Metrics, but
 * nothing is collected from them: no graphs, data sources or data query
 * indexes are created, and their values are not written to Boost.
 *
 * A class first seen on a Device takes the state that the first Device Rule
 * matching the Device's sender gives it (stream_rule_classes); a class an
 * gNMI Gateway Device subscribes to through its gNMI Gateway is Enabled, as the
 * administrator chose it for that device; else the Stream setting New
 * Classes.  Installs upgrading from a version without
 * classes keep the classes they graph Enabled.
 *
 * source: 'discovered' first seen, state from the setting
 *         'rule'       first seen, state from a Device Rule
 *         'gnmi'       first seen, Enabled as its gNMI Gateway Device subscribes to it
 *         'upgrade'    recorded by the upgrade to classes
 *         'manual'     set on Data Streams > Devices or applied from a rule
 */

/**
 * The schema version that has the class tables.
 */
const STREAM_CLASSES_VERSION = '1.8';

/**
 * Whether the upgrade that adds classes has run.  The Stream poller and the
 * receivers run new code as soon as its files are in place, but the upgrade
 * only runs when a page that checks for it is opened; until then every class
 * counts as Enabled, as before classes.  Cached for five minutes.
 *
 * @return bool True once the class tables exist.
 */
function stream_classes_ready(): bool {
	return (bool) stream_cache_get('classes', 'ready', 300, function () {
		return version_compare((string) read_config_option('stream_schema_version', true), STREAM_CLASSES_VERSION, '>=');
	});
}

/**
 * Whether a class no Device Rule decides is Enabled when first seen.
 *
 * @return bool True for Enabled.
 */
function stream_class_default_enabled(): bool {
	return read_config_option('stream_class_default') == 'enabled';
}

/**
 * The Disabled classes of a Device, cached for a minute so long-running
 * receivers see a change within a minute.
 *
 * @param int $host_id The Device.
 *
 * @return array Class => true.
 */
function stream_classes_disabled(int $host_id): array {
	if ($host_id <= 0 || !stream_classes_ready()) {
		return array();
	}

	return stream_cache_get('classes', (string) $host_id, 60, function () use ($host_id) {
		$rows = db_fetch_assoc_prepared('SELECT class
			FROM stream_device_classes
			WHERE host_id = ?
			AND enabled = 0',
			array($host_id));

		return array_fill_keys(array_column(is_array($rows) ? $rows : array(), 'class'), true);
	});
}

/**
 * The Enabled classes of a Device, read from the database.
 *
 * @param int $host_id The Device.
 *
 * @return array Class => true.
 */
function stream_classes_enabled(int $host_id): array {
	$rows = db_fetch_assoc_prepared('SELECT class
		FROM stream_device_classes
		WHERE host_id = ?
		AND enabled = 1',
		array($host_id));

	return array_fill_keys(array_column(is_array($rows) ? $rows : array(), 'class'), true);
}

/**
 * Forgets the cached classes and data source map of a Device, so this
 * process and, with APCu, the receivers sharing its cache read them again.
 *
 * @param int $host_id The Device.
 *
 * @return void
 */
function stream_classes_forget(int $host_id): void {
	stream_cache_delete('classes', (string) $host_id);
	stream_cache_delete('dsmap', (string) $host_id);
}

/**
 * The SQL condition, on a stream_metrics_last row aliased $alias, that its
 * class is Enabled on its Device; always true before the upgrade to classes.
 *
 * @param string $alias The table alias.
 *
 * @return string The condition.
 */
function stream_class_enabled_sql(string $alias = 'sml'): string {
	if (!stream_classes_ready()) {
		return '1 = 1';
	}

	return "EXISTS (SELECT 1
		FROM stream_device_classes AS sdc
		WHERE sdc.host_id = $alias.host_id
		AND sdc.class = $alias.class
		AND sdc.enabled = 1)";
}

/**
 * The class states a Device Rule gives classes first seen on the Devices of
 * the senders it matches.  Rule 0 holds the states set for every Device on
 * Data Streams > Classes, which apply when no rule decides a class.
 *
 * @param int $rule_id The rule, or 0 for every Device.
 *
 * @return array Class => true for Enabled or false for Disabled.
 */
function stream_rule_class_states(int $rule_id): array {
	if ($rule_id < 0) {
		return array();
	}

	return stream_cache_get('rule_classes', (string) $rule_id, 60, function () use ($rule_id) {
		$states = array();

		foreach (db_fetch_assoc_prepared('SELECT class, enabled
			FROM stream_rule_classes
			WHERE rule_id = ?',
			array($rule_id)) ?: array() as $row) {
			$states[$row['class']] = (int) $row['enabled'] == 1;
		}

		return $states;
	});
}

/**
 * The first enabled Device Rule that matches a sender.  Addresses are not
 * resolved by DNS here; a rule matching on networks matches senders whose
 * address the receivers recorded.
 *
 * @param int    $provider_id The sender's provider.
 * @param string $host        The sender's name.
 *
 * @return int The rule, or 0 when none matches.
 */
function stream_class_sender_rule_id(int $provider_id, string $host): int {
	require_once(__DIR__ . '/rules.php');

	$sender = db_fetch_row_prepared('SELECT sh.provider_id, sh.host, sh.address,
		' . stream_sender_tags_sql('sh') . ' AS tags
		FROM stream_hosts AS sh
		WHERE sh.provider_id = ?
		AND sh.host = ?',
		array($provider_id, $host));

	if (!cacti_sizeof($sender)) {
		return 0;
	}

	$match = stream_rule_find(stream_device_rules(), stream_rule_sender($sender, (string) $sender['address'], false));

	return $match !== null ? (int) $match['rule']['id'] : 0;
}

/**
 * The SQL condition, on a stream_metrics_last row aliased $alias, that its
 * sender was detached from the polled Device the row still names.  A
 * receiver keeps a sender's Device cached for up to five minutes, so after
 * the Stream part of a Device is removed its rows can name the Device for a
 * while; they must not give it Stream graphs again.
 *
 * @param string $alias The table alias.
 *
 * @return string The condition.
 */
function stream_detached_sql(string $alias = 'sml'): string {
	return "EXISTS (SELECT 1
		FROM stream_host_links AS shl
		INNER JOIN host AS hd
		ON hd.id = $alias.host_id
		WHERE shl.host = $alias.host
		AND shl.source = 'detached'
		AND hd.availability_method != " . AVAIL_STREAM . ')';
}

/**
 * Records the classes that Devices report for the first time, Enabled or
 * Disabled as the Device Rule matching each Device's sender says, else as
 * the New Classes setting says.  Only metrics graph automation has not
 * looked at yet are read, which new metrics are; graph automation only
 * looks at metrics whose class is recorded.  Run by the main server's
 * Stream poller before graphs are created.
 *
 * @return int The number of classes recorded.
 */
function stream_classes_discover(): int {
	if (!stream_classes_ready()) {
		return 0;
	}

	stream_classes_gnmi_enable();

	$rows = db_fetch_assoc('SELECT DISTINCT sml.host_id, sml.provider_id, sml.host, sml.class
		FROM stream_metrics_last AS sml
		LEFT JOIN stream_device_classes AS sdc
		ON sdc.host_id = sml.host_id
		AND sdc.class = sml.class
		WHERE sml.graphed = 0
		AND sml.host_id > 0
		AND sdc.host_id IS NULL
		AND NOT ' . stream_detached_sql('sml'));

	if (!cacti_sizeof($rows)) {
		return 0;
	}

	$default    = stream_class_default_enabled();
	$global     = stream_rule_class_states(0);
	$subscribed = stream_classes_gnmi_subscribed();
	$values     = array();
	$gnmi       = array();
	$rules   = array();
	$seen    = array();
	$ruled   = array();

	// Each class follows the rule of the sender that reported it; of several senders on a Device, Enable wins
	foreach ($rows as $row) {
		$host_id = (int) $row['host_id'];
		$class   = (string) $row['class'];
		$sender  = (int) $row['provider_id'] . '|' . $row['host'];

		if (!isset($rules[$sender])) {
			$rule_id        = stream_class_sender_rule_id((int) $row['provider_id'], (string) $row['host']);
			$rules[$sender] = $rule_id > 0 ? stream_rule_class_states($rule_id) : array();
		}

		$seen[$host_id][$class] = true;

		if (isset($subscribed[$sender][$class])) {
			$gnmi[$host_id][$class] = true;
		}

		if (array_key_exists($class, $rules[$sender])) {
			$ruled[$host_id][$class] = ($ruled[$host_id][$class] ?? false) || $rules[$sender][$class];
		}
	}

	foreach ($seen as $host_id => $classes) {
		foreach (array_keys($classes) as $class) {
			$class = (string) $class;

			// The matching rule decides first, then the choice made for every Device, then the New Classes setting
			if (isset($ruled[$host_id]) && array_key_exists($class, $ruled[$host_id])) {
				$values[] = array($host_id, $class, $ruled[$host_id][$class] ? 1 : 0, 'rule');
			} elseif (isset($gnmi[$host_id][$class])) {
				$values[] = array($host_id, $class, 1, 'gnmi');
			} elseif (array_key_exists($class, $global)) {
				$values[] = array($host_id, $class, $global[$class] ? 1 : 0, 'global');
			} else {
				$values[] = array($host_id, $class, $default ? 1 : 0, 'discovered');
			}
		}
	}

	stream_execute_rows('INSERT IGNORE INTO stream_device_classes
		(host_id, class, enabled, source)
		VALUES ',
		'(?, ?, ?, ?)',
		$values);

	foreach (array_keys($seen) as $host_id) {
		stream_classes_forget($host_id);
	}

	return cacti_sizeof($values);
}

/**
 * The classes each gNMI Gateway Device subscribes to through its gNMI Gateway,
 * by the sender its data arrives as: the gNMI Gateway provider and the
 * device's name.
 *
 * @return array '<provider id>|<name>' => array(class => true).
 */
function stream_classes_gnmi_subscribed(): array {
	if (!db_table_exists('stream_gnmi_target_classes')) {
		return array();
	}

	$subscribed = array();

	foreach (db_fetch_assoc('SELECT sp.id AS provider_id, t.name, tc.class
		FROM stream_gnmi_target_classes AS tc
		INNER JOIN stream_gnmi_targets AS t
		ON t.id = tc.target_id
		INNER JOIN stream_providers AS sp
		ON sp.provider = "openconfig_gnmi"') ?: array() as $row) {
		$subscribed[$row['provider_id'] . '|' . $row['name']][(string) $row['class']] = true;
	}

	return $subscribed;
}

/**
 * Enables the classes an gNMI Gateway Device subscribes to that were recorded
 * Disabled only by the New Classes setting, as when the device was added
 * before its classes were chosen.  A state set by a rule or an administrator
 * is kept.
 *
 * @return void
 */
function stream_classes_gnmi_enable(): void {
	$subscribed = stream_classes_gnmi_subscribed();

	if (!cacti_sizeof($subscribed)) {
		return;
	}

	// Only the gNMI devices' senders and the classes they subscribe to are read, however large the install
	$rows = array();

	foreach ($subscribed as $sender => $classes) {
		list($provider_id, $name) = explode('|', $sender, 2);

		$classes = array_keys($classes);

		$found = db_fetch_assoc_prepared('SELECT DISTINCT sml.host_id, sml.provider_id, sml.host, sml.class
			FROM stream_metrics_last AS sml
			INNER JOIN stream_device_classes AS sdc
			ON sdc.host_id = sml.host_id
			AND sdc.class = sml.class
			WHERE sml.provider_id = ?
			AND sml.host = ?
			AND sml.class IN (' . implode(', ', array_fill(0, cacti_sizeof($classes), '?')) . ')
			AND sml.host_id > 0
			AND sdc.enabled = 0
			AND sdc.source = "discovered"',
			array_merge(array((int) $provider_id, $name), $classes));

		$rows = array_merge($rows, $found ?: array());
	}

	foreach ($rows as $row) {
		if (isset($subscribed[$row['provider_id'] . '|' . $row['host']][(string) $row['class']])) {
			db_execute_prepared('UPDATE stream_device_classes
				SET enabled = 1, source = "gnmi"
				WHERE host_id = ?
				AND class = ?
				AND source = "discovered"',
				array((int) $row['host_id'], (string) $row['class']));

			// Graph automation looks again at the metrics it passed over while the class was Disabled
			db_execute_prepared('UPDATE stream_metrics_last
				SET graphed = 0
				WHERE host_id = ?
				AND class = ?',
				array((int) $row['host_id'], (string) $row['class']));

			stream_classes_forget((int) $row['host_id']);
		}
	}
}

/**
 * Records, once, the classes of every Device when an install upgrades to
 * classes: those its Stream data sources use are Enabled, so the Device
 * keeps collecting them, and the others are Disabled.
 *
 * @return int The number of classes recorded.
 */
function stream_classes_seed(): int {
	if (read_config_option('stream_classes_seeded') == 'on') {
		return 0;
	}

	$classes = array();

	foreach (stream_data_source_classes() as $ds) {
		$classes[(int) $ds['host_id']][(string) $ds['class']] = 1;
	}

	foreach (db_fetch_assoc('SELECT DISTINCT host_id, class
		FROM stream_metrics_last
		WHERE host_id > 0') ?: array() as $row) {
		$classes[(int) $row['host_id']][(string) $row['class']] ??= 0;
	}

	$values = array();

	foreach ($classes as $host_id => $states) {
		foreach ($states as $class => $enabled) {
			if ($class !== '') {
				$values[] = array($host_id, $class, $enabled, 'upgrade');
			}
		}
	}

	if (!stream_execute_rows('INSERT IGNORE INTO stream_device_classes
		(host_id, class, enabled, source)
		VALUES ',
		'(?, ?, ?, ?)',
		$values)) {
		cacti_log('WARNING: Stream could not save all Device classes. The upgrade will retry.', false, 'STREAM');

		return 0;
	}

	set_config_option('stream_classes_seeded', 'on');

	return cacti_sizeof($values);
}

/**
 * The class of each Stream data source: a Stream Data source's class input
 * field, or the class of its Stream Data Query, which for a query indexed
 * by class name is the index itself.
 *
 * @param array $host_ids The Devices, or every Device when empty.
 *
 * @return array Rows of local_data_id, host_id, class, snmp_query_id and snmp_index.
 */
function stream_data_source_classes(array $host_ids = array()): array {
	global $config;

	if (!function_exists('get_data_query_array')) {
		require_once($config['library_path'] . '/data_query.php');
	}

	require_once(__DIR__ . '/status.php');
	require_once(__DIR__ . '/graphs.php');

	$host_ids = array_values(array_filter(array_map('intval', $host_ids)));
	$hosts    = cacti_sizeof($host_ids) ? ' AND dl.host_id IN (' . implode(', ', $host_ids) . ')' : '';
	$inputs   = stream_data_source_inputs();

	$plain = db_fetch_assoc("SELECT dl.id AS local_data_id, dl.host_id, did.value AS class, 0 AS snmp_query_id, '' AS snmp_index, '' AS index_source
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN data_input_fields AS dif
		ON dif.data_input_id = dtd.data_input_id
		AND dif.data_name = 'class'
		AND dif.input_output = 'in'
		INNER JOIN data_input_data AS did
		ON did.data_input_field_id = dif.id
		AND did.data_template_data_id = dtd.id
		WHERE dtd.data_input_id IN ($inputs)
		AND dl.snmp_query_id = 0
		$hosts") ?: array();

	$indexed = db_fetch_assoc("SELECT dl.id AS local_data_id, dl.host_id, dl.snmp_query_id, dl.snmp_index
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dtd.data_input_id IN ($inputs)
		AND dl.snmp_query_id > 0
		$hosts") ?: array();

	$queries = stream_graph_queries();
	$rows    = $plain;

	foreach ($indexed as $ds) {
		$stream = $queries[(int) $ds['snmp_query_id']] ?? null;

		if ($stream === null) {
			continue;
		}

		$ds['index_source'] = (string) ($stream['index_source'] ?? 'class_index');
		$ds['class']        = $ds['index_source'] == 'class' ? (string) $ds['snmp_index'] : (string) ($stream['class'] ?? '');
		$rows[]             = $ds;
	}

	return $rows;
}

/**
 * The classes of a Device with what each holds, for Data Streams > Devices.
 *
 * @param int $host_id The Device.
 *
 * @return array Class => enabled, source, changed, metrics, last_observed,
 *               data_sources and graphs.
 */
function stream_device_class_rows(int $host_id): array {
	$classes = array();

	foreach (db_fetch_assoc_prepared('SELECT class, enabled, source, changed
		FROM stream_device_classes
		WHERE host_id = ?',
		array($host_id)) ?: array() as $row) {
		$classes[$row['class']] = array('enabled' => (int) $row['enabled'], 'source' => $row['source'], 'changed' => $row['changed'], 'metrics' => 0, 'last_observed' => '', 'data_sources' => 0, 'graphs' => 0);
	}

	foreach (db_fetch_assoc_prepared('SELECT class, COUNT(*) AS metrics, MAX(last_observed) AS last_observed
		FROM stream_metrics_last
		WHERE host_id = ?
		GROUP BY class',
		array($host_id)) ?: array() as $row) {
		$classes[$row['class']] ??= array('enabled' => -1, 'source' => '', 'changed' => '', 'metrics' => 0, 'last_observed' => '', 'data_sources' => 0, 'graphs' => 0);
		$classes[$row['class']]['metrics']       = (int) $row['metrics'];
		$classes[$row['class']]['last_observed'] = $row['last_observed'];
	}

	$data_sources = stream_data_source_classes(array($host_id));
	$by_ds        = array();

	foreach ($data_sources as $ds) {
		$classes[$ds['class']] ??= array('enabled' => -1, 'source' => '', 'changed' => '', 'metrics' => 0, 'last_observed' => '', 'data_sources' => 0, 'graphs' => 0);
		$classes[$ds['class']]['data_sources']++;
		$by_ds[(int) $ds['local_data_id']] = $ds['class'];
	}

	foreach (stream_graphs_of_data_sources(array_keys($by_ds), true) as $graph) {
		$classes[$by_ds[(int) $graph['local_data_id']]]['graphs']++;
	}

	ksort($classes, SORT_NATURAL | SORT_FLAG_CASE);

	return $classes;
}

/**
 * The graphs that use data sources.
 *
 * @param array $local_data_ids The data sources.
 * @param bool  $pairs          True for each graph once per data source it
 *                              uses (rows of local_graph_id and local_data_id),
 *                              false for each graph once.
 *
 * @return array The rows.
 */
function stream_graphs_of_data_sources(array $local_data_ids, bool $pairs = false): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $local_data_ids))));

	if (!cacti_sizeof($ids)) {
		return array();
	}

	$rows = array();

	foreach (array_chunk($ids, STREAM_SQL_ROWS) as $chunk) {
		$rows = array_merge($rows, db_fetch_assoc('SELECT DISTINCT gti.local_graph_id' . ($pairs ? ', dtr.local_data_id' : '') . '
			FROM graph_templates_item AS gti
			INNER JOIN data_template_rrd AS dtr
			ON dtr.id = gti.task_item_id
			WHERE gti.local_graph_id > 0
			AND dtr.local_data_id IN (' . implode(', ', $chunk) . ')') ?: array());
	}

	if (!$pairs) {
		$rows = array_values(array_intersect_key($rows, array_unique(array_column($rows, 'local_graph_id'))));
	}

	return $rows;
}

/**
 * Removes Stream data sources and the graphs that use them, and the data
 * query indexes they leave unused.  The graphs are no longer recorded as
 * created, so Stream creates them again if their metrics return to an
 * Enabled class.
 *
 * @param array $local_data_ids The data sources.
 * @param bool  $queries        True to also remove a Stream Data Query from
 *                              a Device once none of its data sources are left.
 * @param bool  $stale          True to also delete the latest values of the
 *                              removed instances that stopped arriving, so
 *                              the data query does not list them again.
 *
 * @return array Numbers of graphs, data_sources, queries and indexes removed.
 */
function stream_remove_data_sources(array $local_data_ids, bool $queries, bool $stale = false): array {
	global $config;

	$removed = array('graphs' => 0, 'data_sources' => 0, 'queries' => 0, 'indexes' => 0);
	$ids     = array_values(array_unique(array_filter(array_map('intval', $local_data_ids))));

	if (!cacti_sizeof($ids)) {
		return $removed;
	}

	require_once(__DIR__ . '/rules.php');
	require_once(__DIR__ . '/status.php');

	stream_require_device_libraries();

	$sources = array();

	foreach (array_chunk($ids, STREAM_SQL_ROWS) as $chunk) {
		$sources = array_merge($sources, db_fetch_assoc('SELECT dl.id, dl.host_id, dl.snmp_query_id, dl.snmp_index
			FROM data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			WHERE dl.id IN (' . implode(', ', $chunk) . ')
			AND dtd.data_input_id IN (' . stream_data_source_inputs() . ')') ?: array());
	}

	// Only Stream data sources are removed here, whatever ids were posted
	$ids = array_map('intval', array_column($sources, 'id'));

	if (!cacti_sizeof($ids)) {
		return $removed;
	}

	// A Device whose graphs are being created waits; one still busy after that keeps its data sources for now
	$locked  = stream_device_lock(array_column($sources, 'host_id'));
	$sources = array_values(array_filter($sources, function ($ds) use ($locked) {
		return in_array((int) $ds['host_id'], $locked, true);
	}));

	try {
		// Receivers can update last_received while we wait for graph creation.
		if ($stale && cacti_sizeof($sources)) {
			$hosts = array_map('intval', array_column($sources, 'host_id', 'id'));
			$keep  = array_flip(stream_data_source_removable(array_keys($hosts), $hosts));

			$sources = array_filter($sources, function ($ds) use ($keep) {
				return isset($keep[$ds['id']]);
			});
		}

		return cacti_sizeof($sources) ? stream_remove_locked_data_sources($sources, $queries, $stale) : $removed;
	} finally {
		stream_device_unlock($locked);
	}
}

/**
 * Removes Stream data sources whose Devices stream_device_lock() holds, as
 * stream_remove_data_sources() describes.
 *
 * @param array $sources Rows of id, host_id, snmp_query_id and snmp_index.
 * @param bool  $queries See stream_remove_data_sources().
 * @param bool  $stale   See stream_remove_data_sources().
 *
 * @return array Numbers of graphs, data_sources, queries and indexes removed.
 */
function stream_remove_locked_data_sources(array $sources, bool $queries, bool $stale): array {
	$removed = array('graphs' => 0, 'data_sources' => 0, 'queries' => 0, 'indexes' => 0);
	$ids     = array_map('intval', array_column($sources, 'id'));
	$classes = array();

	foreach (stream_data_source_classes(array_unique(array_column($sources, 'host_id'))) as $ds) {
		$classes[(int) $ds['local_data_id']] = $ds;
	}

	$default  = (int) read_config_option('stream_down_timeout');
	$default  = $default > 0 ? $default : 300;
	$timeouts = array();

	// The stale latest values go first, so a graph run reading the Device now finds neither them nor, below, graphs to replace
	foreach ($stale ? $sources : array() as $ds) {
		$host_id = (int) $ds['host_id'];
		$class   = (string) ($classes[(int) $ds['id']]['class'] ?? '');

		if ($class === '') {
			continue;
		}

		if (!isset($timeouts[$host_id])) {
			$timeout            = (int) db_fetch_cell_prepared('SELECT stream_timeout FROM host WHERE id = ?', array($host_id));
			$timeouts[$host_id] = $timeout > 0 ? $timeout : $default;
		}

		$where  = 'host_id = ? AND class = ? AND last_observed < NOW() - INTERVAL ? SECOND';
		$params = array($host_id, $class, $timeouts[$host_id]);
		$source = (string) ($classes[(int) $ds['id']]['index_source'] ?? '');

		// The index is the class name, the field, or the instance, as the query's <index_source> says
		if ((int) $ds['snmp_query_id'] > 0 && $source == 'field') {
			$where   .= ' AND field = ?';
			$params[] = (string) $ds['snmp_index'];
		} elseif ((int) $ds['snmp_query_id'] > 0 && $source != 'class') {
			$where   .= ' AND class_index = ?';
			$params[] = (string) $ds['snmp_index'];
		}

		db_execute_prepared("DELETE FROM stream_metrics_last WHERE $where", $params);
	}

	$graphs = array_map('intval', array_column(stream_graphs_of_data_sources($ids), 'local_graph_id'));

	if (cacti_sizeof($graphs)) {
		api_graph_remove_multi($graphs);

		// Forgotten once removed, so Stream creates them again only if their metrics return
		foreach (array_chunk($graphs, STREAM_SQL_ROWS) as $chunk) {
			db_execute('DELETE FROM stream_graphs WHERE local_graph_id IN (' . implode(', ', $chunk) . ')');
		}
	}

	api_data_source_remove_multi($ids);

	foreach (array_chunk($ids, STREAM_SQL_ROWS) as $chunk) {
		db_execute('DELETE FROM stream_data_source_status WHERE local_data_id IN (' . implode(', ', $chunk) . ')');
	}

	$removed['graphs']       = cacti_sizeof($graphs);
	$removed['data_sources'] = cacti_sizeof($ids);

	$hosts = array();

	foreach ($sources as $ds) {
		$host_id       = (int) $ds['host_id'];
		$snmp_query_id = (int) $ds['snmp_query_id'];

		$hosts[$host_id] = true;

		if ($snmp_query_id <= 0) {
			continue;
		}

		$left = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM data_local
			WHERE host_id = ?
			AND snmp_query_id = ?
			AND snmp_index = ?',
			array($host_id, $snmp_query_id, $ds['snmp_index']));

		if (!$left) {
			db_execute_prepared('DELETE FROM host_snmp_cache
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND snmp_index = ?',
				array($host_id, $snmp_query_id, $ds['snmp_index']));

			$removed['indexes'] += db_affected_rows() > 0 ? 1 : 0;
		}

		if ($queries && !db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))
			&& db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))) {
			api_device_dq_remove($host_id, $snmp_query_id);

			$removed['queries']++;
		}
	}

	foreach (array_keys($hosts) as $host_id) {
		stream_classes_forget($host_id);
	}

	return $removed;
}

/**
 * Enables or Disables classes of a Device.  Enabling has graph automation
 * look at the classes' metrics again, so their graphs and data sources are
 * created with the next Stream poller cycle.  Disabling removes the
 * classes' graphs and data sources, and the Stream Data Queries that only
 * list them, with their index cache.
 *
 * @param int    $host_id The Device.
 * @param array  $classes The classes.
 * @param bool   $enabled True to Enable.
 * @param string $source  Who decided: 'manual' or 'rule'.
 *
 * @return array Numbers of classes changed and of graphs, data_sources,
 *               queries and indexes removed.
 */
function stream_classes_set(int $host_id, array $classes, bool $enabled, string $source = 'manual'): array {
	$classes = array_values(array_unique(array_filter(array_map('strval', $classes), 'strlen')));
	$result  = array('classes' => 0, 'graphs' => 0, 'data_sources' => 0, 'queries' => 0, 'indexes' => 0);

	if ($host_id <= 0 || !cacti_sizeof($classes)) {
		return $result;
	}

	// The Device's graph creation must not work from the classes and graphs changed here
	$locked = stream_device_lock(array($host_id));

	if (!cacti_sizeof($locked)) {
		cacti_log(sprintf('WARNING: Stream could not change the classes of Device[%d] while its graphs were being created; try again', $host_id), false, 'STREAM');

		return $result;
	}

	try {
		return stream_classes_set_locked($host_id, $classes, $enabled, $source, $result);
	} finally {
		stream_device_unlock($locked);
	}
}

/**
 * Enables or Disables classes of a Device that stream_device_lock() holds,
 * as stream_classes_set() describes.
 *
 * @param int    $host_id The Device.
 * @param array  $classes The classes, unique and not empty.
 * @param bool   $enabled True to Enable.
 * @param string $source  Who decided.
 * @param array  $result  The counts, all 0.
 *
 * @return array The counts.
 */
function stream_classes_set_locked(int $host_id, array $classes, bool $enabled, string $source, array $result): array {
	$values = array();

	foreach ($classes as $class) {
		$values[] = array($host_id, $class, $enabled ? 1 : 0, $source);
	}

	$saved = stream_execute_rows('INSERT INTO stream_device_classes
		(host_id, class, enabled, source)
		VALUES ',
		'(?, ?, ?, ?)',
		$values,
		' ON DUPLICATE KEY UPDATE
			changed = IF(enabled = VALUES(enabled), changed, NOW()),
			source = IF(enabled = VALUES(enabled), source, VALUES(source)),
			enabled = VALUES(enabled)');

	if (!$saved) {
		// Some rows may have succeeded on retry. Keep all graphs until the entire selection is saved.
		stream_classes_forget($host_id);
		cacti_log(sprintf('WARNING: Stream could not save all classes of Device[%d]. Try again.', $host_id), false, 'STREAM');

		return $result;
	}

	$result['classes'] = cacti_sizeof($classes);
	$in                = implode(', ', array_fill(0, cacti_sizeof($classes), '?'));

	if ($enabled) {
		if (!db_execute_prepared("UPDATE stream_metrics_last
			SET graphed = 0
			WHERE host_id = ?
			AND class IN ($in)",
			array_merge(array($host_id), $classes))) {
			$result['classes'] = 0;
			cacti_log(sprintf('WARNING: Stream could not reset graph creation for Device[%d]. Try again.', $host_id), false, 'STREAM');
		}

		stream_classes_forget($host_id);

		return $result;
	}

	$wanted = array_flip($classes);
	$ids    = array();

	foreach (stream_data_source_classes(array($host_id)) as $ds) {
		if (isset($wanted[$ds['class']])) {
			$ids[] = (int) $ds['local_data_id'];
		}
	}

	$result = array_merge($result, stream_remove_data_sources($ids, true));

	// A query whose indexes are all idle has no data sources but still lists them; Disabling removes it as well
	require_once(__DIR__ . '/graphs.php');
	require_once(__DIR__ . '/rules.php');

	// stream_remove_data_sources() loads Cacti's device API only when it has data sources to remove
	stream_require_device_libraries();

	foreach (stream_graph_queries() as $snmp_query_id => $stream) {
		$by_class = ($stream['index_source'] ?? 'class_index') == 'class';

		if (!$by_class && !isset($wanted[(string) ($stream['class'] ?? '')])) {
			continue;
		}

		if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))) {
			continue;
		}

		if ($by_class) {
			db_execute_prepared("DELETE FROM host_snmp_cache
				WHERE host_id = ?
				AND snmp_query_id = ?
				AND snmp_index IN ($in)",
				array_merge(array($host_id, $snmp_query_id), $classes));

			$result['indexes'] += (int) db_affected_rows();

			if (db_fetch_cell_prepared('SELECT COUNT(*) FROM host_snmp_cache WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))) {
				continue;
			}
		}

		if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM data_local WHERE host_id = ? AND snmp_query_id = ?', array($host_id, $snmp_query_id))) {
			api_device_dq_remove($host_id, $snmp_query_id);

			$result['queries']++;
		}
	}

	stream_classes_forget($host_id);

	return $result;
}

/**
 * The Devices, of those given, the current user may see, which are the ones
 * Stream lets them change.  Everyone may, where Cacti has no Device
 * permissions or no user is logged in, such as the poller.
 *
 * @param array $host_ids The Devices.
 *
 * @return array The allowed Devices.
 */
function stream_allowed_hosts(array $host_ids): array {
	$host_ids = array_values(array_unique(array_map('intval', $host_ids)));

	return array_values(array_filter($host_ids, 'stream_device_allowed'));
}

/**
 * Tells whether Device permissions let the current user change a Device.
 * The user's Hide Disabled Devices setting, which is_device_allowed() also
 * applies, only chooses what is listed, so it is not considered.
 *
 * @param int $host_id The Device.
 *
 * @return bool True when allowed, as everything is where Cacti has no Device
 *              permissions or no user is logged in.
 */
function stream_device_allowed(int $host_id): bool {
	if (!function_exists('is_device_allowed') || empty($_SESSION['sess_user_id'])) {
		return true;
	}

	// Cacti 1.2 takes false as a third argument to ignore the setting; develop has two and ignores it
	/** @var callable $core_allows */
	$core_allows = 'is_device_allowed';

	if ($core_allows($host_id, 0, false)) {
		return true;
	}

	// The setting only hides disabled Devices, so for any other the answer stands
	if (db_fetch_cell_prepared('SELECT disabled FROM host WHERE id = ? AND deleted = ""', array($host_id)) != 'on') {
		return false;
	}

	$user_id = (int) $_SESSION['sess_user_id'];

	if (!auth_valid_user($user_id)) {
		return false;
	}

	// The permission conditions get_allowed_devices() applies, and the tables they name
	$sql_where = 'WHERE h.id = ' . $host_id . ' AND h.deleted = ""';

	if (!get_simple_device_perms($user_id)) {
		$sql_where = get_policy_where(read_config_option('graph_auth_method'), get_policies($user_id), $sql_where);
	}

	return db_fetch_cell("SELECT COUNT(DISTINCT h.id)
		FROM host AS h
		LEFT JOIN graph_local AS gl
		ON h.id = gl.host_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host_template AS ht
		ON h.host_template_id = ht.id
		$sql_where") > 0;
}

/**
 * Tells whether the current user manages Devices in Cacti itself.  The
 * plugin's realm covers what Stream created; deleting a Device, or what
 * Cacti's poller collects from it, takes the permission Cacti's own Devices
 * page takes.
 *
 * @return bool True when allowed.
 */
function stream_device_management_allowed(): bool {
	// Sites/Devices/Data, the realm of host.php and data_sources.php on Cacti 1.2 and develop
	return (bool) is_realm_allowed(3);
}

/**
 * Removes every class record of Devices that no longer exist.  Run by the
 * daily Stream maintenance.
 *
 * @return void
 */
function stream_classes_prune(): void {
	db_execute('DELETE sdc
		FROM stream_device_classes AS sdc
		LEFT JOIN host AS h
		ON h.id = sdc.host_id
		WHERE h.id IS NULL');

	db_execute('DELETE src
		FROM stream_rule_classes AS src
		LEFT JOIN stream_device_rules AS r
		ON r.id = src.rule_id
		WHERE r.id IS NULL
		AND src.rule_id > 0');
}

/**
 * Rebuilds stream_class_summary, each sender's metrics per class, which Data
 * Streams > Classes and the Classes tab of Device Rules read instead of
 * counting every latest value on each page view.  Run by the main server's
 * Stream poller every five minutes, and by those pages when it is empty.
 *
 * @return int The number of rows written.
 */
function stream_class_summary_refresh(): int {
	$start = time();

	// The rows are stamped by the database, so its clock decides which of them are stale
	$cutoff = db_fetch_cell('SELECT NOW()');

	db_execute('REPLACE INTO stream_class_summary
		(provider_id, host, class, host_id, metrics, fields, graphed, last_observed, updated)
		SELECT provider_id, host, class, MAX(host_id), COUNT(*), COUNT(DISTINCT field),
			SUM(template_state = ' . STREAM_TEMPLATE_ASSOCIATED . '), MAX(last_observed), NOW()
		FROM stream_metrics_last
		GROUP BY provider_id, host, class');

	$rows = (int) db_affected_rows();

	// What is no longer stored, such as a purged class or a pruned sender, goes
	db_execute_prepared('DELETE FROM stream_class_summary
		WHERE updated < ?',
		array($cutoff));

	set_config_option('stream_class_summary_time', $start);

	return $rows;
}

/**
 * Rebuilds the class summary when it is five minutes old.
 *
 * @param int|null $now The current time, for tests.
 *
 * @return bool True when it was rebuilt.
 */
function stream_class_summary_due(?int $now = null): bool {
	$now = $now ?? time();

	if ($now - (int) read_config_option('stream_class_summary_time', true) < 300) {
		return false;
	}

	stream_class_summary_refresh();

	return true;
}

/**
 * Every class received, for Data Streams > Classes: its senders, Devices,
 * metrics and graphed metrics from the class summary, its Devices that
 * Enable or Disable it, its data sources, and the state set for every
 * Device.
 *
 * @param string $provider A provider id, or '' for all.
 * @param string $sender   A sender, or '' for all.
 *
 * @return array 'provider_id|class' => provider_id, provider, class,
 *               senders, devices, metrics, fields, graphed, last_observed,
 *               enabled, disabled, data_sources and global (1, 0 or -1
 *               for the New Classes setting).
 */
function stream_class_overview(string $provider = '', string $sender = ''): array {
	if (!db_fetch_cell('SELECT COUNT(*) FROM stream_class_summary')) {
		stream_class_summary_refresh();
	}

	$where  = array();
	$params = array();

	if ($provider !== '') {
		$where[]  = 'scs.provider_id = ?';
		$params[] = (int) $provider;
	}

	if ($sender !== '') {
		$where[]  = 'scs.host = ?';
		$params[] = $sender;
	}

	$classes = array();
	$hosts   = array();

	foreach (db_fetch_assoc_prepared('SELECT scs.provider_id, IFNULL(sp.provider, "") AS provider, scs.class,
		COUNT(*) AS senders, COUNT(DISTINCT IF(scs.host_id > 0, scs.host_id, NULL)) AS devices,
		SUM(scs.metrics) AS metrics, MAX(scs.fields) AS fields, SUM(scs.graphed) AS graphed,
		MAX(scs.last_observed) AS last_observed
		FROM stream_class_summary AS scs
		LEFT JOIN stream_providers AS sp
		ON sp.id = scs.provider_id
		' . (cacti_sizeof($where) ? 'WHERE ' . implode(' AND ', $where) : '') . '
		GROUP BY scs.provider_id, sp.provider, scs.class',
		$params) ?: array() as $row) {
		$key = $row['provider_id'] . '|' . $row['class'];

		$classes[$key] = array(
			'provider_id'   => (int) $row['provider_id'],
			'provider'      => (string) $row['provider'],
			'class'         => (string) $row['class'],
			'senders'       => (int) $row['senders'],
			'devices'       => (int) $row['devices'],
			'metrics'       => (int) $row['metrics'],
			'fields'        => (int) $row['fields'],
			'graphed'       => (int) $row['graphed'],
			'last_observed' => (string) $row['last_observed'],
			'enabled'       => 0,
			'disabled'      => 0,
			'data_sources'  => 0,
			'global'        => -1,
		);
	}

	// GROUP_CONCAT would cut the Devices of a common class short, so they are read as pairs
	foreach (db_fetch_assoc_prepared('SELECT DISTINCT scs.provider_id, scs.class, scs.host_id
		FROM stream_class_summary AS scs
		WHERE scs.host_id > 0' . (cacti_sizeof($where) ? '
		AND ' . implode(' AND ', $where) : ''),
		$params) ?: array() as $row) {
		$hosts[(int) $row['host_id']][$row['class']][] = $row['provider_id'] . '|' . $row['class'];
	}

	if (!cacti_sizeof($classes)) {
		return array();
	}

	// A class is Enabled or Disabled per Device, so the counts are of the Devices that report it here
	foreach (array_chunk(array_keys($hosts), 500) as $chunk) {
		foreach (db_fetch_assoc('SELECT host_id, class, enabled
			FROM stream_device_classes
			WHERE host_id IN (' . implode(', ', $chunk) . ')') ?: array() as $row) {
			foreach ($hosts[(int) $row['host_id']][$row['class']] ?? array() as $key) {
				$classes[$key][(int) $row['enabled'] == 1 ? 'enabled' : 'disabled']++;
			}
		}
	}

	foreach (stream_data_source_classes(array_keys($hosts)) as $ds) {
		foreach ($hosts[(int) $ds['host_id']][$ds['class']] ?? array() as $key) {
			$classes[$key]['data_sources']++;
		}
	}

	$global = stream_rule_class_states(0);

	foreach ($classes as $key => $info) {
		if (array_key_exists($info['class'], $global)) {
			$classes[$key]['global'] = $global[$info['class']] ? 1 : 0;
		}
	}

	return $classes;
}

/**
 * Sets the state a class takes on every Device that reports it for the
 * first time when no Device Rule decides it, or leaves it to the New
 * Classes setting.
 *
 * @param array     $classes The classes.
 * @param bool|null $enabled True to Enable, false to Disable, null for the setting.
 *
 * @return bool True when all defaults were saved.
 */
function stream_class_global_set(array $classes, ?bool $enabled): bool {
	$classes = array_values(array_unique(array_filter(array_map('strval', $classes), 'strlen')));

	if (!cacti_sizeof($classes)) {
		return true;
	}

	if ($enabled === null) {
		$saved = db_execute_prepared('DELETE FROM stream_rule_classes
			WHERE rule_id = 0
			AND class IN (' . implode(', ', array_fill(0, cacti_sizeof($classes), '?')) . ')',
			$classes);
	} else {
		$values = array();

		foreach ($classes as $class) {
			$values[] = array(0, $class, $enabled ? 1 : 0);
		}

		$saved = stream_execute_rows('INSERT INTO stream_rule_classes
			(rule_id, class, enabled)
			VALUES ',
			'(?, ?, ?)',
			$values,
			' ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)');
	}

	stream_cache_delete('rule_classes', '0');

	return $saved;
}

/**
 * The Devices that report classes, for Enabling or Disabling a class on
 * every Device.
 *
 * @param array $classes The classes.
 *
 * @return array Reported classes by Device id.
 */
function stream_classes_by_host(array $classes): array {
	$classes = array_values(array_unique(array_filter(array_map('strval', $classes), 'strlen')));

	if (!cacti_sizeof($classes)) {
		return array();
	}

	$by_host = array();

	foreach (db_fetch_assoc_prepared('SELECT host_id, class
		FROM stream_device_classes
		WHERE class IN (' . implode(', ', array_fill(0, cacti_sizeof($classes), '?')) . ')
		ORDER BY host_id, class',
		$classes) ?: array() as $row) {
		$by_host[(int) $row['host_id']][] = $row['class'];
	}

	return $by_host;
}
