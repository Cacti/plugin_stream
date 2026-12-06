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
 * Senders attached to existing Devices.
 *
 * A router or switch is often polled over SNMP and streams telemetry too.
 * Its telemetry then belongs on the polled Device instead of a Stream
 * Device of its own.  Such a Device keeps its availability method, so
 * Cacti's poller, spine or cmd.php, keeps polling it and deciding whether
 * it is up, and an administrator keeps choosing its Data Collector.  Its
 * Stream data sources have no poller items, so the poller never sees them;
 * the receivers write them to Boost, and thold hears of them going silent.
 *
 * stream_host_links records which sender feeds which existing Device:
 *
 *   source 'match'     found by hostname, address, description or SNMP
 *                      system name (the Attach to Existing Devices setting)
 *          'rule'      a Device Rule's Attach To Existing Device
 *          'manual'    linked on Data Streams > Devices
 *          'ambiguous' several Devices matched, so none was chosen
 *          'detached'  unlinked by hand, so it is never attached again
 *
 * When a sender attaches, the Device also gets the data queries and Graph
 * Templates of the Device Template the sender would have had, without
 * changing its own Device Template.
 */

// Cacti 1.2.32 and develop define the Stream Device availability method
if (!defined('AVAIL_STREAM')) {
	define('AVAIL_STREAM', 7);
}

/**
 * How senders find existing Devices that are not Stream Devices.
 *
 * @return string 'off', 'hostname' (hostname or address) or 'extended'
 *                (also description and SNMP system name).
 */
function stream_attach_mode(): string {
	$mode = (string) read_config_option('stream_attach');

	return in_array($mode, array('off', 'hostname', 'extended'), true) ? $mode : 'extended';
}

/**
 * The Device columns a sender can be matched against.
 *
 * @return array column => label.
 */
function stream_attach_columns(): array {
	return array(
		'any'         => __('Hostname, Description or SNMP System Name', 'stream'),
		'hostname'    => __('Hostname', 'stream'),
		'description' => __('Description', 'stream'),
		'sysname'     => __('SNMP System Name', 'stream'),
	);
}

/**
 * Builds the condition that finds Devices named like a sender.  A hostname
 * or SNMP system name also matches as the first label of a fully qualified
 * name, as telemetry carries the name configured on the router, such as
 * asr9k-pe1, while the Device is often entered as asr9k-pe1.example.com.
 *
 * @param string $column 'any', 'hostname', 'description' or 'sysname'.
 * @param string $value  The name to look for.
 *
 * @return array The SQL condition and its parameters.
 */
function stream_attach_where(string $column, string $value): array {
	$like  = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $value) . '.%';
	$where = array();
	$args  = array();

	if ($column == 'any' || $column == 'hostname') {
		$where[] = '(h.hostname = ? OR h.hostname LIKE ?)';
		array_push($args, $value, $like);
	}

	if ($column == 'any' || $column == 'description') {
		$where[] = 'h.description = ?';
		$args[]  = $value;
	}

	if ($column == 'any' || $column == 'sysname') {
		$where[] = '(h.snmp_sysName = ? OR h.snmp_sysName LIKE ?)';
		array_push($args, $value, $like);
	}

	return array(cacti_sizeof($where) ? '(' . implode(' OR ', $where) . ')' : '0 = 1', $args);
}

/**
 * Finds the Devices other than Stream Devices that a sender could attach to.
 *
 * @param string $column 'any', 'hostname', 'description' or 'sysname'.
 * @param string $value  The name to look for.
 *
 * @return array The Device ids.
 */
function stream_attach_candidates(string $column, string $value): array {
	if ($value == '') {
		return array();
	}

	list($where, $args) = stream_attach_where($column, $value);

	$ids = db_fetch_assoc_prepared("SELECT h.id
		FROM host AS h
		WHERE $where
		AND h.deleted = ''
		AND h.availability_method != ?
		ORDER BY h.id",
		array_merge($args, array(AVAIL_STREAM)));

	return array_map('intval', array_column(is_array($ids) ? $ids : array(), 'id'));
}

/**
 * Decides whether a new sender attaches to an existing Device.  A Device
 * Rule's Attach To Existing Device comes first, then the Attach to Existing
 * Devices setting.  A sender detached by hand is never attached again.
 *
 * @param string   $sender     The sender's name.
 * @param array    $device     The result of stream_rule_device().
 * @param string   $mode       The Attach to Existing Devices setting.
 * @param string   $previous   The source of the sender's stream_host_links row, or ''.
 * @param callable $candidates Finds Devices: ($column, $value) => ids.
 *
 * @return array host_id (0 for none), ids (every Device that matched), rule
 *               (whether a rule decided) and ambiguous.
 */
function stream_attach_resolve(string $sender, array $device, string $mode, string $previous, callable $candidates): array {
	$none = array('host_id' => 0, 'ids' => array(), 'rule' => false, 'ambiguous' => false);

	if ($previous == 'detached') {
		return $none;
	}

	if (($device['attach_match'] ?? '') != '') {
		$ids  = $candidates($device['attach_match'], (string) ($device['attach_value'] ?? $sender));
		$rule = true;
	} elseif ($mode == 'extended') {
		$ids  = $candidates('any', $sender);
		$rule = false;
	} else {
		return $none;
	}

	$ids = array_values(array_unique(array_map('intval', $ids)));

	return array(
		'host_id'   => cacti_sizeof($ids) == 1 ? $ids[0] : 0,
		'ids'       => $ids,
		'rule'      => $rule,
		'ambiguous' => cacti_sizeof($ids) > 1,
	);
}

/**
 * The stream_host_links row of a sender.
 *
 * @param string $sender The sender's name.
 *
 * @return array The row, or an empty array.
 */
function stream_attach_link_row(string $sender): array {
	$row = db_fetch_row_prepared('SELECT *
		FROM stream_host_links
		WHERE host = ?',
		array(substr($sender, 0, 64)));

	return is_array($row) ? $row : array();
}

/**
 * Attaches a sender to an existing Device.
 *
 * @param string $sender  The sender's name.
 * @param int    $host_id The Device.
 * @param string $source  'match', 'rule' or 'manual'.
 * @param int    $rule_id The Device Rule, for 'rule'.
 *
 * @return void
 */
function stream_attach_link(string $sender, int $host_id, string $source, int $rule_id = 0): void {
	db_execute_prepared('INSERT INTO stream_host_links
		(host, host_id, source, rule_id, host_template_ids, detail, created)
		VALUES (?, ?, ?, ?, "", "", NOW())
		ON DUPLICATE KEY UPDATE
			host_template_ids = IF(host_id = VALUES(host_id), host_template_ids, ""),
			host_id = VALUES(host_id),
			source = VALUES(source),
			rule_id = VALUES(rule_id),
			detail = "",
			created = VALUES(created)',
		array(substr($sender, 0, 64), $host_id, $source, $rule_id));

	// Values already stored under the sender belong to the Device now
	db_execute_prepared('UPDATE stream_metrics_last
		SET host_id = ?
		WHERE host = ?',
		array($host_id, $sender));

	db_execute_prepared('UPDATE stream_hosts
		SET host_id = ?
		WHERE host = ?',
		array($host_id, $sender));

	$description = db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($host_id));

	cacti_log(sprintf('NOTE: Stream sender %s attached to Device[%d] %s (%s)', $sender, $host_id, $description, $source), false, 'STREAM');
}

/**
 * Records that several Devices match a sender, so it attaches to none and
 * gets no Device of its own until an administrator decides.
 *
 * @param string $sender  The sender's name.
 * @param array  $ids     The Devices that matched.
 * @param int    $rule_id The Device Rule that matched, or 0.
 *
 * @return void
 */
function stream_attach_ambiguous(string $sender, array $ids, int $rule_id = 0): void {
	$detail = implode(',', array_map('intval', $ids));

	db_execute_prepared('INSERT INTO stream_host_links
		(host, host_id, source, rule_id, detail, created)
		VALUES (?, 0, "ambiguous", ?, ?, NOW())
		ON DUPLICATE KEY UPDATE
			host_id = 0,
			source = "ambiguous",
			rule_id = VALUES(rule_id),
			detail = VALUES(detail)',
		array(substr($sender, 0, 64), $rule_id, substr($detail, 0, 255)));

	if (!debounce_run_notification('stream_ambiguous_' . $sender, 86400)) {
		return;
	}

	$message = sprintf('Stream sender %s matches the Devices %s, so its data is not stored.  Link it to one of them on Data Streams > Devices, or make the names unique.', $sender, $detail);

	cacti_log('WARNING: ' . $message, false, 'STREAM');

	$to = trim((string) read_config_option('stream_escalation_email'));

	if ($to != '' && function_exists('send_mail')) {
		send_mail($to, '', __('Cacti Stream sender %s matches several Devices', $sender, 'stream'), $message . "\n");
	}
}

/**
 * Detaches a sender from its Device.  The sender is never attached again;
 * its next data makes a Stream Device of its own when Device Automation is
 * on.  The Device keeps the graphs and data sources the sender fed, which
 * stop receiving.  Receivers notice within five minutes.
 *
 * @param string $sender The sender's name.
 *
 * @return void
 */
function stream_attach_unlink(string $sender): void {
	db_execute_prepared('INSERT INTO stream_host_links
		(host, host_id, source, host_template_ids, detail, created)
		VALUES (?, 0, "detached", "", "", NOW())
		ON DUPLICATE KEY UPDATE
			host_id = 0,
			source = "detached",
			host_template_ids = "",
			detail = "",
			created = VALUES(created)',
		array(substr($sender, 0, 64)));

	db_execute_prepared('UPDATE stream_metrics_last
		SET host_id = 0
		WHERE host = ?',
		array($sender));

	db_execute_prepared('UPDATE stream_hosts
		SET host_id = 0
		WHERE host = ?',
		array($sender));

	cacti_log(sprintf('NOTE: Stream sender %s detached from its Device', $sender), false, 'STREAM');
}

/**
 * Tells whether a Device is polled by Cacti's poller, as opposed to a
 * Stream Device that only its senders feed.  Cached for five minutes.
 *
 * @param int $host_id The Device.
 *
 * @return bool True for a Device that is not a Stream Device.
 */
function stream_device_is_polled(int $host_id): bool {
	static $cache = array();

	$now = time();

	if (!isset($cache[$host_id]) || $now - $cache[$host_id]['time'] >= 300) {
		$method = db_fetch_cell_prepared('SELECT availability_method FROM host WHERE id = ?', array($host_id));

		$cache[$host_id] = array('polled' => $method !== false && $method !== null && (int) $method != AVAIL_STREAM, 'time' => $now);
	}

	return $cache[$host_id]['polled'];
}

/**
 * Makes sure a polled Device fed by a sender is linked to it and has the
 * data queries and Graph Templates of the sender's Device Template.  A
 * sender can find a polled Device by its hostname or address without ever
 * being attached, so this runs for every sender of a batch, once per
 * process.  A link made by hand or by a rule to another Device, or a
 * detached sender, is the administrator's choice: a receiver that still
 * has the old Device cached must not undo it.
 *
 * @param int    $host_id     The Device.
 * @param string $sender      The sender's name.
 * @param int    $template_id The Device Template the sender would have had, or 0.
 *
 * @return void
 */
function stream_attach_ensure(int $host_id, string $sender, int $template_id): void {
	static $done = array();

	$key = $host_id . '|' . $sender . '|' . $template_id;

	if (isset($done[$key]) || !stream_device_is_polled($host_id)) {
		return;
	}

	$done[$key] = true;

	$link = stream_attach_link_row($sender);

	if (cacti_sizeof($link) && (int) $link['host_id'] != $host_id && in_array($link['source'], array('manual', 'rule', 'detached'), true)) {
		return;
	}

	if (!cacti_sizeof($link) || (int) $link['host_id'] != $host_id) {
		stream_attach_link($sender, $host_id, 'match');

		$link = stream_attach_link_row($sender);
	}

	$applied = array_filter(explode(',', (string) ($link['host_template_ids'] ?? '')));

	if ($template_id <= 0 || in_array((string) $template_id, $applied, true)) {
		return;
	}

	stream_overlay_template($host_id, $template_id);

	$applied[] = (string) $template_id;

	db_execute_prepared('UPDATE stream_host_links
		SET host_template_ids = ?
		WHERE host = ?',
		array(implode(',', $applied), substr($sender, 0, 64)));
}

/**
 * Tells whether a data query's graphs repeat graphs the Device already gets
 * from SNMP: an interface query on a Device with an SNMP interface query.
 *
 * @param array $stream  The data query's <stream> block.
 * @param array $queries The Device's other data queries: rows of name and xml_path.
 *
 * @return bool True when the graphs would be duplicates.
 */
function stream_query_overlaps(array $stream, array $queries): bool {
	if (($stream['overlaps'] ?? '') != 'snmp_interface') {
		return false;
	}

	foreach ($queries as $q) {
		if (stripos((string) $q['name'], 'interface') !== false || stripos((string) $q['xml_path'], 'interface') !== false) {
			return true;
		}
	}

	return false;
}

/**
 * Adds a Device Template's data queries and Graph Templates to a Device
 * without changing its own Device Template, and creates their graphs as
 * Cacti does for a new Device: the template graphs, and the graphs of the
 * enabled Graph Rules.  Interface graphs that repeat the Device's SNMP
 * interface graphs are left out unless Create Duplicate Interface Graphs is
 * on; their data query is still added, so they can be created by hand.
 *
 * @param int $host_id     The Device.
 * @param int $template_id The Device Template.
 *
 * @return array Numbers of data queries and Graph Templates added, and data
 *               queries whose graphs were left out.
 */
function stream_overlay_template(int $host_id, int $template_id): array {
	$stats = array('queries' => 0, 'graph_templates' => 0, 'skipped' => 0);

	$host = db_fetch_row_prepared('SELECT id, host_template_id, poller_id
		FROM host
		WHERE id = ?
		AND deleted = ""',
		array($host_id));

	if (!cacti_sizeof($host) || (int) $host['host_template_id'] == $template_id) {
		return $stats;
	}

	stream_require_device_libraries();

	$graph_templates = array_column(db_fetch_assoc_prepared('SELECT graph_template_id
		FROM host_template_graph
		WHERE host_template_id = ?',
		array($template_id)), 'graph_template_id');

	$data_queries = array_column(db_fetch_assoc_prepared('SELECT snmp_query_id
		FROM host_template_snmp_query
		WHERE host_template_id = ?',
		array($template_id)), 'snmp_query_id');

	// The Device's own data queries tell which telemetry graphs would repeat SNMP ones
	$own_queries = db_fetch_assoc_prepared('SELECT sq.name, sq.xml_path
		FROM host_snmp_query AS hsq
		INNER JOIN snmp_query AS sq
		ON sq.id = hsq.snmp_query_id
		INNER JOIN data_input AS di
		ON di.id = sq.data_input_id
		WHERE hsq.host_id = ?
		AND di.type_id != ?',
		array($host_id, DATA_INPUT_TYPE_STREAM_QUERY));

	foreach ($graph_templates as $graph_template_id) {
		db_execute_prepared('INSERT IGNORE INTO host_graph
			(host_id, graph_template_id)
			VALUES (?, ?)',
			array($host_id, $graph_template_id));

		$stats['graph_templates'] += db_affected_rows();
	}

	foreach ($data_queries as $snmp_query_id) {
		// Stream data queries are re-run by poller_stream.php, so Cacti's re-index methods do not apply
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

	foreach ($graph_templates as $graph_template_id) {
		automation_execute_graph_template($host_id, $graph_template_id);
	}

	foreach ($data_queries as $snmp_query_id) {
		$query = get_data_query_array($snmp_query_id);

		if (read_config_option('stream_attach_duplicates') != 'on' && stream_query_overlaps((array) ($query['stream'] ?? array()), is_array($own_queries) ? $own_queries : array())) {
			$stats['skipped']++;

			continue;
		}

		automation_execute_data_query($host_id, $snmp_query_id);
	}

	// A remote Data Collector keeps a copy of its Devices for when it cannot reach the main server
	if ($host['poller_id'] > 1) {
		api_device_cache_crc_update($host['poller_id']);

		if (remote_poller_up($host['poller_id'])) {
			api_device_replicate_out($host_id, $host['poller_id']);
		}
	}

	cacti_log(sprintf('NOTE: Stream Device Template[%d] added %d data queries and %d Graph Templates to Device[%d]%s', $template_id, $stats['queries'], $stats['graph_templates'], $host_id, $stats['skipped'] ? sprintf(', leaving out the graphs of %d interface queries its SNMP graphs repeat', $stats['skipped']) : ''), false, 'STREAM');

	return $stats;
}
