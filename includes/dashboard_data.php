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
 * The data of Data Streams > Dashboard.
 *
 * Three tiers keep the dashboard from loading the database:
 *
 *   - Whole-table aggregates of stream_metrics_last, the data sources and
 *     stream_graphs are built by the main server's Stream poller every
 *     STREAM_DASHBOARD_SNAPSHOT_INTERVAL seconds into stream_dashboard_cache,
 *     so no page view scans them.
 *   - Trends come from stream_statistics_history and stream_poller_history,
 *     one row per provider and Data Collector per cycle, read by time index.
 *   - Every data set a card reads is kept STREAM_DASHBOARD_TTL seconds with
 *     stream_cache_get(), in APCu when it is available, so the cards of one
 *     page view, every viewer and every auto-refresh share one query.
 */

require_once(__DIR__ . '/functions.php');
require_once(__DIR__ . '/status.php');

/** Seconds a card's data set is kept before it is read again. */
const STREAM_DASHBOARD_TTL = 60;

/** Seconds between the Stream poller's rebuilds of the whole-table snapshot. */
const STREAM_DASHBOARD_SNAPSHOT_INTERVAL = 300;

/** Seconds of trend history kept, a little over the longest timespan. */
const STREAM_DASHBOARD_RETENTION = 2764800;

/** The most points a trend is drawn with. */
const STREAM_DASHBOARD_BUCKETS = 60;

/** Rows a ranked list keeps. */
const STREAM_DASHBOARD_TOP = 10;

/**
 * The timespans the dashboard offers.
 *
 * @return array Seconds => label.
 */
function stream_dashboard_spans(): array {
	return array(
		3600    => __('Last Hour', 'stream'),
		21600   => __('Last 6 Hours', 'stream'),
		86400   => __('Last Day', 'stream'),
		604800  => __('Last Week', 'stream'),
		2592000 => __('Last 30 Days', 'stream'),
	);
}

/**
 * The polling interval the trends are recorded at, in seconds.
 *
 * @return int The interval, at least 10 seconds.
 */
function stream_dashboard_interval(): int {
	$interval = (int) read_config_option('poller_interval');

	return $interval >= 10 ? $interval : 300;
}

/**
 * Whether the Dashboard's tables exist.  They are created by the plugin's
 * upgrade, which runs from a web page, so until then the Stream poller
 * records no trends and the Dashboard shows no cards, instead of failing on
 * the missing tables.
 *
 * @return bool True when all of them exist.
 */
function stream_dashboard_ready(): bool {
	foreach (array('stream_statistics_history', 'stream_poller_history', 'stream_dashboard_cache') as $table) {
		if (!db_table_exists($table)) {
			return false;
		}
	}

	return true;
}

/**
 * The cycle a time belongs to: the start of its polling interval, so the
 * rows every Data Collector records for one cycle share their time.
 *
 * @param int $time The time.
 *
 * @return int The cycle.
 */
function stream_dashboard_cycle(int $time): int {
	$interval = stream_dashboard_interval();

	return intdiv($time, $interval) * $interval;
}

/**
 * Works out the time window of a timespan: STREAM_DASHBOARD_BUCKETS buckets,
 * or fewer when a bucket would be shorter than a polling cycle, ending with
 * the bucket that holds $now.  The buckets are aligned to their size, so the
 * window, and the cache key built from it, stays the same within a bucket.
 *
 * @param int      $span     The timespan in seconds; an unknown one is a day.
 * @param int      $interval The polling interval in seconds.
 * @param int|null $now      The current time, for tests.
 *
 * @return array span, begin, end, size (seconds per bucket) and count.
 */
function stream_dashboard_window(int $span, int $interval, ?int $now = null): array {
	if (!array_key_exists($span, stream_dashboard_spans())) {
		$span = 86400;
	}

	$now   = $now ?? time();
	$size  = max(max(10, $interval), (int) ceil($span / STREAM_DASHBOARD_BUCKETS));
	$count = max(1, (int) ceil($span / $size));
	$end   = (intdiv($now, $size) + 1) * $size;

	return array(
		'span'  => $span,
		'begin' => $end - $size * $count,
		'end'   => $end,
		'size'  => $size,
		'count' => $count,
	);
}

/**
 * Lays bucketed rows out as a series with one value per bucket.  A bucket
 * without a row is $missing, so a trend shows a gap rather than a zero when
 * nothing was recorded.
 *
 * @param array  $rows    Rows with b, the bucket number, and $column.
 * @param string $column  The column to take.
 * @param int    $count   The number of buckets.
 * @param mixed  $missing The value of a bucket without a row.
 *
 * @return array The series, oldest bucket first.
 */
function stream_dashboard_series(array $rows, string $column, int $count, $missing = null): array {
	$series = array_fill(0, max(0, $count), $missing);

	foreach ($rows as $row) {
		$bucket = isset($row['b']) ? (int) $row['b'] : -1;

		if ($bucket >= 0 && $bucket < $count && isset($row[$column]) && is_numeric($row[$column])) {
			$series[$bucket] = (float) $row[$column];
		}
	}

	return $series;
}

/**
 * Adds up rows by one of their columns, keeping only the rows of a provider
 * when one is chosen.
 *
 * @param array  $rows     Rows with provider_id, $key and $value.
 * @param string $key      The column to group by.
 * @param string $value    The column to add up.
 * @param int    $provider The provider, or 0 for all.
 *
 * @return array Key => total, largest first.
 */
function stream_dashboard_fold(array $rows, string $key, string $value, int $provider = 0): array {
	$totals = array();

	foreach ($rows as $row) {
		if ($provider > 0 && (int) ($row['provider_id'] ?? 0) !== $provider) {
			continue;
		}

		$group          = (string) ($row[$key] ?? '');
		$totals[$group] = ($totals[$group] ?? 0) + (int) ($row[$value] ?? 0);
	}

	arsort($totals);

	return $totals;
}

/**
 * Keeps the largest entries of a ranking and adds the rest up as one entry.
 *
 * @param array  $totals Key => total, largest first.
 * @param int    $keep   Entries to keep.
 * @param string $other  The key of the rest.
 *
 * @return array Key => total.
 */
function stream_dashboard_top(array $totals, int $keep, string $other): array {
	if (cacti_sizeof($totals) <= $keep) {
		return $totals;
	}

	$top  = array_slice($totals, 0, $keep, true);
	$rest = array_sum(array_slice($totals, $keep, null, true));

	if ($rest > 0) {
		$top[$other] = ($top[$other] ?? 0) + $rest;
	}

	return $top;
}

/**
 * Changes totals into donut segments with percentages of their sum.
 *
 * @param array $totals   Key => total.
 * @param array $labels   Key => label; keys without one are shown as is.
 * @param array $severity Key => severity token, for status breakdowns.
 *
 * @return array The segments, empty when the sum is zero.
 */
function stream_dashboard_segments(array $totals, array $labels = array(), array $severity = array()): array {
	$sum      = array_sum($totals);
	$segments = array();

	if ($sum <= 0) {
		return $segments;
	}

	foreach ($totals as $key => $total) {
		if ($total <= 0) {
			continue;
		}

		$segment = array(
			'percent' => $total / $sum * 100,
			'label'   => sprintf('%s (%s)', $labels[$key] ?? (string) $key, number_format_i18n($total, 0)),
		);

		if (isset($severity[$key])) {
			$segment['severity'] = $severity[$key];
		}

		$segments[] = $segment;
	}

	return $segments;
}

/**
 * The cache key of a data set, by its name and arguments.
 *
 * @param string $name The data set.
 * @param array  $args Its arguments.
 *
 * @return string The key.
 */
function stream_dashboard_key(string $name, array $args = array()): string {
	return $name . (cacti_sizeof($args) ? ':' . implode(':', array_map('strval', $args)) : '');
}

/**
 * The providers, for names and the Provider filter.
 *
 * @return array Id => row of name, provider, method and enabled.
 */
function stream_dashboard_providers(): array {
	return stream_cache_get('dashboard', 'providers', STREAM_DASHBOARD_TTL, function () {
		$providers = array();

		foreach (db_fetch_assoc('SELECT id, name, provider, method, enabled
			FROM stream_providers
			ORDER BY name') ?: [] as $row) {
			$providers[(int) $row['id']] = $row;
		}

		return $providers;
	});
}

/**
 * Each sender, counted by provider, Data Collector, Receiver, whether it
 * has a Device and how long ago its data last arrived.
 *
 * @return array Rows of provider_id, poller_id, receiver_id, managed, fresh,
 *               senders, metrics and records.
 */
function stream_dashboard_senders(): array {
	return stream_cache_get('dashboard', 'senders', STREAM_DASHBOARD_TTL, function () {
		return db_fetch_assoc('SELECT provider_id, poller_id, receiver_id,
			IF(host_id > 0, 1, 0) AS managed,
			CASE
				WHEN last_received >= NOW() - INTERVAL 1 MINUTE THEN "m1"
				WHEN last_received >= NOW() - INTERVAL 5 MINUTE THEN "m5"
				WHEN last_received >= NOW() - INTERVAL 15 MINUTE THEN "m15"
				WHEN last_received >= NOW() - INTERVAL 1 HOUR THEN "h1"
				ELSE "old"
			END AS fresh,
			COUNT(*) AS senders,
			SUM(metrics) AS metrics,
			SUM(records) AS records
			FROM stream_hosts
			GROUP BY provider_id, poller_id, receiver_id, managed, fresh') ?: [];
	});
}

/**
 * The senders with the most metrics.
 *
 * @param int $provider The provider, or 0 for all.
 *
 * @return array Rows of host, host_id, provider_id, metrics, classes, age
 *               and description.
 */
function stream_dashboard_top_senders(int $provider): array {
	return stream_cache_get('dashboard', stream_dashboard_key('top_senders', array($provider)), STREAM_DASHBOARD_TTL, function () use ($provider) {
		$sql_where  = '';
		$sql_params = array();

		if ($provider > 0) {
			$sql_where    = 'WHERE sh.provider_id = ?';
			$sql_params[] = $provider;
		}

		return db_fetch_assoc_prepared("SELECT sh.host, sh.host_id, sh.provider_id, sh.metrics, sh.classes,
			TIMESTAMPDIFF(SECOND, sh.last_received, NOW()) AS age,
			h.description
			FROM stream_hosts AS sh
			LEFT JOIN host AS h
			ON h.id = sh.host_id
			$sql_where
			ORDER BY sh.metrics DESC, sh.host
			LIMIT " . STREAM_DASHBOARD_TOP,
			$sql_params) ?: [];
	});
}

/**
 * The status of the Stream Devices, and the Stream state of the polled
 * Devices senders are attached to.
 *
 * @param int $provider The provider, or 0 for all.
 *
 * @return array stream (rows of status, disabled and total) and attached
 *               (stream_state => total, empty on a Cacti without Stream
 *               Availability).
 */
function stream_dashboard_devices(int $provider): array {
	return stream_cache_get('dashboard', stream_dashboard_key('devices', array($provider)), STREAM_DASHBOARD_TTL, function () use ($provider) {
		$sql_where  = '';
		$sql_params = array(AVAIL_STREAM);

		if ($provider > 0) {
			$sql_where    = 'AND h.id IN (SELECT host_id FROM stream_hosts WHERE provider_id = ?)';
			$sql_params[] = $provider;
		}

		$stream = db_fetch_assoc_prepared("SELECT h.status, h.disabled, COUNT(*) AS total
			FROM host AS h
			WHERE h.availability_method = ?
			AND h.deleted = ''
			$sql_where
			GROUP BY h.status, h.disabled",
			$sql_params) ?: [];

		$attached = array();

		if (stream_availability_supported()) {
			$params = array(AVAIL_STREAM);

			if ($provider > 0) {
				$params[] = $provider;
			}

			$attached = array_rekey(db_fetch_assoc_prepared('SELECT h.stream_state, COUNT(*) AS total
				FROM host AS h
				WHERE h.availability_method != ?
				AND h.deleted = ""
				AND h.id IN (
					SELECT host_id
					FROM stream_hosts
					WHERE host_id > 0
					' . ($provider > 0 ? 'AND provider_id = ?' : '') . '
				)
				GROUP BY h.stream_state',
				$params), 'stream_state', 'total');
		}

		return array('stream' => $stream, 'attached' => $attached);
	});
}

/**
 * The Receivers with their status, as Data Streams > Receivers shows it.
 * Only enabled Receivers and those with senders are listed.
 *
 * @return array Rows of id, name, provider_id, poller_id, method, enabled,
 *               records, age, status, status_class and status_title.
 */
function stream_dashboard_receivers(): array {
	// the statuses are translated, so each language has its own entry
	$locale = defined('CACTI_LOCALE') ? (string) CACTI_LOCALE : '';

	return stream_cache_get('dashboard', stream_dashboard_key('receivers', array($locale)), STREAM_DASHBOARD_TTL, function () {
		$receivers = db_fetch_assoc('SELECT sr.*, sp.method, sp.provider, sp.enabled AS provider_enabled,
			TIMESTAMPDIFF(SECOND, sr.last_observed, NOW()) AS age
			FROM stream_receivers AS sr
			INNER JOIN stream_providers AS sp
			ON sp.id = sr.provider_id
			WHERE sr.enabled = "on"
			OR EXISTS (SELECT 1 FROM stream_hosts AS sh WHERE sh.receiver_id = sr.id)
			ORDER BY sr.name') ?: [];

		$primary = array_flip(array_column(db_fetch_assoc('SELECT MIN(sr.id) AS id
			FROM stream_receivers AS sr
			INNER JOIN stream_providers AS sp
			ON sp.id = sr.provider_id
			WHERE sp.method = "http"
			AND sp.enabled = "on"
			AND sr.enabled = "on"
			GROUP BY sp.provider, sr.poller_id') ?: [], 'id'));

		$processes = array();

		if (db_table_exists('processes')) {
			foreach (db_fetch_assoc('SELECT taskname, pid, started, TIMESTAMPDIFF(SECOND, last_update, NOW()) AS age
				FROM processes
				WHERE tasktype = "stream"') ?: [] as $p) {
				$processes[$p['taskname']] = $p;
			}
		}

		$rows = array();

		foreach ($receivers as $r) {
			list($status, $class, $title) = stream_receiver_status($r, $primary, $processes);

			// only what the cards show is kept, so no secret reaches the cache
			$rows[] = array(
				'id'           => (int) $r['id'],
				'name'         => $r['name'],
				'provider_id'  => (int) $r['provider_id'],
				'poller_id'    => (int) $r['poller_id'],
				'method'       => $r['method'],
				'enabled'      => $r['enabled'],
				'records'      => (int) $r['records'],
				'age'          => $r['age'] === null ? null : (int) $r['age'],
				'status'       => $status,
				'status_class' => $class,
				'status_title' => $title,
			);
		}

		return $rows;
	});
}

/**
 * The Data Collectors, by id.
 *
 * @return array Id => name.
 */
function stream_dashboard_pollers(): array {
	return stream_cache_get('dashboard', 'pollers', STREAM_DASHBOARD_TTL, function () {
		return array_rekey(db_fetch_assoc('SELECT id, name
			FROM poller
			ORDER BY id'), 'id', 'name');
	});
}

/**
 * Where the Stream Devices stand with their Data Collectors: the moves and
 * escalations in progress and the batches that arrived late or were thrown
 * away.
 *
 * @return array states (state => total), totals (batches, stale_batches,
 *               discarded) and offenders (rows of host_id, description,
 *               poller_id, batches, stale_batches and discarded).
 */
function stream_dashboard_collectors(): array {
	return stream_cache_get('dashboard', 'collectors', STREAM_DASHBOARD_TTL, function () {
		$states = array_rekey(db_fetch_assoc('SELECT state, COUNT(*) AS total
			FROM stream_collector_state
			GROUP BY state'), 'state', 'total');

		$totals = db_fetch_row('SELECT COALESCE(SUM(batches), 0) AS batches,
			COALESCE(SUM(stale_batches), 0) AS stale_batches,
			COALESCE(SUM(discarded), 0) AS discarded
			FROM stream_host_collectors');

		$offenders = db_fetch_assoc('SELECT c.host_id, h.description, c.poller_id, c.batches, c.stale_batches, c.discarded
			FROM stream_host_collectors AS c
			LEFT JOIN host AS h
			ON h.id = c.host_id
			WHERE c.stale_batches > 0
			OR c.discarded > 0
			ORDER BY c.discarded DESC, c.stale_batches DESC
			LIMIT ' . STREAM_DASHBOARD_TOP) ?: [];

		return array(
			'states'    => $states,
			'totals'    => is_array($totals) && cacti_sizeof($totals) ? $totals : array('batches' => 0, 'stale_batches' => 0, 'discarded' => 0),
			'offenders' => $offenders,
		);
	});
}

/**
 * How Device Automation is set up and what it did in the last hour.
 *
 * @return array settings, created (Devices in the last hour), limit, rules
 *               (enabled Device Rules) and links (source => senders).
 */
function stream_dashboard_automation(): array {
	return stream_cache_get('dashboard', 'automation', STREAM_DASHBOARD_TTL, function () {
		return array(
			'settings' => array(
				'host'   => read_config_option('stream_host_automation') == 'on',
				'graph'  => read_config_option('stream_graph_automation') == 'on',
				'attach' => read_config_option('stream_attach') == 'on',
			),
			'created' => (int) array_sum(stream_device_creation_buckets(intdiv(time(), 60))),
			'limit'   => (int) read_config_option('stream_max_new_devices'),
			'rules'   => (int) db_fetch_cell('SELECT COUNT(*)
				FROM stream_device_rules
				WHERE enabled = "on"'),
			'links'   => array_rekey(db_fetch_assoc('SELECT source, COUNT(*) AS total
				FROM stream_host_links
				GROUP BY source'), 'source', 'total'),
		);
	});
}

/**
 * The per provider trends of a window: active series, senders, classes and
 * metrics, averaged per bucket.
 *
 * @param array $window   The window (stream_dashboard_window()).
 * @param int   $provider The provider, or 0 for all.
 *
 * @return array Rows of b, provider_id, records, devices, devices_unmanaged,
 *               classes and metrics.
 */
function stream_dashboard_history(array $window, int $provider): array {
	$key = stream_dashboard_key('history', array($window['begin'], $window['size'], $window['count'], $provider));

	return stream_cache_get('dashboard', $key, STREAM_DASHBOARD_TTL, function () use ($window, $provider) {
		$sql_params = array($window['begin'], $window['size'], $window['begin'], $window['end']);
		$sql_where  = '';

		if ($provider > 0) {
			$sql_where    = 'AND provider_id = ?';
			$sql_params[] = $provider;
		}

		return db_fetch_assoc_prepared("SELECT FLOOR((time - ?) / ?) AS b, provider_id,
			AVG(records) AS records,
			AVG(devices) AS devices,
			AVG(devices_unmanaged) AS devices_unmanaged,
			AVG(classes) AS classes,
			AVG(metrics) AS metrics
			FROM stream_statistics_history
			WHERE time >= ?
			AND time < ?
			$sql_where
			GROUP BY b, provider_id",
			$sql_params) ?: [];
	});
}

/**
 * Adds the per provider trend rows up per bucket.
 *
 * @param array $rows Rows from stream_dashboard_history().
 *
 * @return array Rows of b and the summed columns.
 */
function stream_dashboard_history_totals(array $rows): array {
	$totals = array();

	foreach ($rows as $row) {
		$b = (int) $row['b'];

		if (!isset($totals[$b])) {
			$totals[$b] = array('b' => $b, 'records' => 0.0, 'devices' => 0.0, 'devices_unmanaged' => 0.0, 'classes' => 0.0, 'metrics' => 0.0);
		}

		foreach (array('records', 'devices', 'devices_unmanaged', 'classes', 'metrics') as $column) {
			$totals[$b][$column] += (float) ($row[$column] ?? 0);
		}
	}

	return array_values($totals);
}

/**
 * What the Stream poller did in each bucket of a window, all Data
 * Collectors together, and each Data Collector's latest cycle.
 *
 * @param array $window The window.
 *
 * @return array buckets (rows of b, runtime, runtime_max, graphs, up, down,
 *               silent, moved, escalated, purged and reindexed) and latest
 *               (rows of poller_id, time and runtime).
 */
function stream_dashboard_poller_history(array $window): array {
	$key = stream_dashboard_key('poller', array($window['begin'], $window['size'], $window['count']));

	return stream_cache_get('dashboard', $key, STREAM_DASHBOARD_TTL, function () use ($window) {
		$buckets = db_fetch_assoc_prepared('SELECT FLOOR((t.time - ?) / ?) AS b,
			AVG(t.runtime) AS runtime,
			MAX(t.runtime) AS runtime_max,
			SUM(t.graphs) AS graphs,
			AVG(t.up) AS up,
			AVG(t.down) AS down,
			AVG(t.silent) AS silent,
			SUM(t.moved) AS moved,
			SUM(t.escalated) AS escalated,
			SUM(t.purged) AS purged,
			SUM(t.reindexed) AS reindexed
			FROM (
				SELECT time,
					MAX(runtime) AS runtime,
					SUM(graphs) AS graphs,
					SUM(devices_up) AS up,
					SUM(devices_down) AS down,
					SUM(silent) AS silent,
					SUM(moved) AS moved,
					SUM(escalated) AS escalated,
					SUM(purged) AS purged,
					SUM(reindexed) AS reindexed
				FROM stream_poller_history
				WHERE time >= ?
				AND time < ?
				GROUP BY time
			) AS t
			GROUP BY b',
			[$window['begin'], $window['size'], $window['begin'], $window['end']]) ?: [];

		$latest = db_fetch_assoc('SELECT ph.poller_id, ph.time, ph.runtime
			FROM stream_poller_history AS ph
			INNER JOIN (
				SELECT poller_id, MAX(time) AS time
				FROM stream_poller_history
				GROUP BY poller_id
			) AS l
			ON l.poller_id = ph.poller_id
			AND l.time = ph.time
			ORDER BY ph.poller_id') ?: [];

		return array('buckets' => $buckets, 'latest' => $latest);
	});
}

/**
 * The Data Collector moves and escalations of a window, per bucket, and the
 * latest of them.
 *
 * @param array $window The window.
 *
 * @return array buckets (rows of b, kind and total; kind is move, resolved
 *               or escalated) and recent (rows of time, event, host_id,
 *               description, from_poller_id, to_poller_id and detail).
 */
function stream_dashboard_events(array $window): array {
	$key = stream_dashboard_key('events', array($window['begin'], $window['size'], $window['count']));

	return stream_cache_get('dashboard', $key, STREAM_DASHBOARD_TTL, function () use ($window) {
		$buckets = db_fetch_assoc_prepared('SELECT FLOOR((time - ?) / ?) AS b,
			CASE
				WHEN event = "move" THEN "move"
				WHEN event = "resolved" THEN "resolved"
				ELSE "escalated"
			END AS kind,
			COUNT(*) AS total
			FROM stream_collector_events
			WHERE time >= ?
			AND time < ?
			GROUP BY b, kind',
			[$window['begin'], $window['size'], $window['begin'], $window['end']]) ?: [];

		$recent = db_fetch_assoc_prepared('SELECT e.time, e.event, e.host_id, h.description, e.from_poller_id, e.to_poller_id, e.detail
			FROM stream_collector_events AS e
			LEFT JOIN host AS h
			ON h.id = e.host_id
			WHERE e.time >= ?
			ORDER BY e.time DESC, e.id DESC
			LIMIT ' . STREAM_DASHBOARD_TOP,
			[$window['begin']]) ?: [];

		return array('buckets' => $buckets, 'recent' => $recent);
	});
}

/**
 * An empty snapshot: what the cards show before the first one is built.
 *
 * @return array The snapshot.
 */
function stream_dashboard_snapshot_empty(): array {
	return array(
		'time'         => 0,
		'states'       => array(),
		'dstypes'      => array(),
		'intervals'    => array(),
		'fresh'        => array(),
		'classes'      => array(),
		'data_sources' => array(),
		'stale'        => array('buckets' => array(), 'states' => array(), 'purged' => 0, 'devices' => array()),
		'graphs'       => array('total' => 0, 'day' => 0, 'devices' => 0),
		'templates'    => array(),
	);
}

/**
 * Builds the whole-table aggregates: each stored metric (series) by
 * provider and template state, data source type, sender interval and age,
 * the classes with the most series, the state of the Stream data sources
 * and the graphs created from Stream data.  Reads all of
 * stream_metrics_last, so only the Stream poller runs it, every
 * STREAM_DASHBOARD_SNAPSHOT_INTERVAL seconds, and a page view only when
 * there is no snapshot yet.
 *
 * @return array The snapshot.
 */
function stream_dashboard_snapshot_build(): array {
	$snapshot         = stream_dashboard_snapshot_empty();
	$snapshot['time'] = time();

	$rows = db_fetch_assoc('SELECT smu.provider_id,
		' . stream_metrics_template_sql() . ' AS state,
		IF(smu.dstype = "", "UNKNOWN", UPPER(smu.dstype)) AS dstype,
		smu.interval_time,
		CASE
			WHEN smu.last_observed >= NOW() - INTERVAL 5 MINUTE THEN "m5"
			WHEN smu.last_observed >= NOW() - INTERVAL 1 HOUR THEN "h1"
			WHEN smu.last_observed >= NOW() - INTERVAL 1 DAY THEN "d1"
			ELSE "old"
		END AS fresh,
		COUNT(*) AS total
		FROM stream_metrics_last AS smu
		INNER JOIN stream_providers AS sp
		ON sp.id = smu.provider_id
		' . stream_metrics_ignored_join() . '
		GROUP BY smu.provider_id, state, dstype, smu.interval_time, fresh') ?: [];

	foreach (array('states' => 'state', 'dstypes' => 'dstype', 'intervals' => 'interval_time', 'fresh' => 'fresh') as $name => $column) {
		foreach ($rows as $row) {
			$provider = (int) $row['provider_id'];
			$group    = (string) $row[$column];

			$snapshot[$name][$provider][$group] = ($snapshot[$name][$provider][$group] ?? 0) + (int) $row['total'];
		}
	}

	// every class is counted, then only the largest are kept per provider and for all of them
	$all = array();

	foreach (db_fetch_assoc('SELECT provider_id, class, COUNT(*) AS series, COUNT(DISTINCT host) AS senders
		FROM stream_metrics_last
		GROUP BY provider_id, class') ?: [] as $row) {
		$provider = (int) $row['provider_id'];
		$class    = (string) $row['class'];

		$snapshot['classes'][$provider][] = array($class, (int) $row['series'], (int) $row['senders']);

		$all[$class] = array($class, ($all[$class][1] ?? 0) + (int) $row['series'], ($all[$class][2] ?? 0) + (int) $row['senders']);
	}

	$snapshot['classes'][0] = array_values($all);

	foreach ($snapshot['classes'] as $provider => $list) {
		usort($list, function ($a, $b) {
			return ($b[1] <=> $a[1]) ?: strcmp($a[0], $b[0]);
		});

		$snapshot['classes'][$provider] = array_slice($list, 0, STREAM_DASHBOARD_TOP);
	}

	$default = (int) read_config_option('stream_down_timeout');
	$default = $default > 0 ? $default : 300;

	$snapshot['data_sources'] = array_map('intval', array_rekey(db_fetch_assoc('SELECT ' . stream_data_source_state_sql($default) . ' AS state, COUNT(*) AS total
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN host AS h
		ON h.id = dl.host_id
		LEFT JOIN stream_data_source_status AS s
		ON s.local_data_id = dl.id
		WHERE dtd.data_input_id IN (' . stream_data_source_inputs() . ')
		AND h.deleted = ""
		GROUP BY 1'), 'state', 'total'));

	$snapshot['stale'] = stream_dashboard_stale_build($default);

	$graphs = db_fetch_row('SELECT COUNT(*) AS total,
		COALESCE(SUM(created >= NOW() - INTERVAL 1 DAY), 0) AS day,
		COUNT(DISTINCT host_id) AS devices
		FROM stream_graphs');

	if (is_array($graphs) && cacti_sizeof($graphs)) {
		$snapshot['graphs'] = array_map('intval', $graphs);
	}

	foreach (db_fetch_assoc('SELECT gt.name, COUNT(*) AS total
		FROM stream_graphs AS sg
		INNER JOIN graph_templates AS gt
		ON gt.id = sg.graph_template_id
		GROUP BY gt.id, gt.name
		ORDER BY total DESC, gt.name
		LIMIT ' . STREAM_DASHBOARD_TOP) ?: [] as $row) {
		$snapshot['templates'][] = array((string) $row['name'], (int) $row['total']);
	}

	return $snapshot;
}

/**
 * The Stream data sources that receive nothing, Orphaned, Silent or down
 * with their Device, by how long ago they last received a value, how many
 * have had their metrics purged from the latest values (Keep Latest Metric
 * Values), so Data Streams > Device Metrics no longer lists them, and the
 * Devices with the most.
 *
 * @param int $default The Stream Device Down Timeout setting, in seconds.
 *
 * @return array buckets (age bucket => total), states (state => total),
 *               purged and devices (rows of host_id, description, orphaned,
 *               silent and oldest, the seconds since the oldest last value).
 */
function stream_dashboard_stale_build(int $default): array {
	$stale     = array('buckets' => array(), 'states' => array(), 'purged' => 0, 'devices' => array());
	$retention = (int) stream_metrics_retention();
	$base      = 'SELECT dl.host_id, ' . stream_data_source_state_sql($default) . ' AS state,
			TIMESTAMPDIFF(SECOND, s.last_received, NOW()) AS age
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN host AS h
		ON h.id = dl.host_id
		LEFT JOIN stream_data_source_status AS s
		ON s.local_data_id = dl.id
		WHERE dtd.data_input_id IN (' . stream_data_source_inputs() . ')
		AND h.deleted = ""';

	foreach (db_fetch_assoc("SELECT st.state,
			CASE
				WHEN st.age < 3600 THEN 'h1'
				WHEN st.age < 86400 THEN 'd1'
				WHEN st.age < 604800 THEN 'd7'
				ELSE 'older'
			END AS bucket,
			SUM(st.age > $retention) AS purged,
			COUNT(*) AS total
		FROM ($base) AS st
		WHERE st.state IN ('orphaned', 'silent', 'device_down')
		GROUP BY st.state, bucket") ?: array() as $row) {
		$stale['buckets'][$row['bucket']] = ($stale['buckets'][$row['bucket']] ?? 0) + (int) $row['total'];
		$stale['states'][$row['state']]   = ($stale['states'][$row['state']] ?? 0) + (int) $row['total'];
		$stale['purged']                 += (int) $row['purged'];
	}

	foreach (db_fetch_assoc("SELECT st.host_id, h.description,
			SUM(st.state = 'orphaned') AS orphaned,
			SUM(st.state IN ('silent', 'device_down')) AS silent,
			MAX(st.age) AS oldest
		FROM ($base) AS st
		INNER JOIN host AS h
		ON h.id = st.host_id
		WHERE st.state IN ('orphaned', 'silent', 'device_down')
		GROUP BY st.host_id, h.description
		ORDER BY COUNT(*) DESC, h.description
		LIMIT " . STREAM_DASHBOARD_TOP) ?: array() as $row) {
		$stale['devices'][] = array((int) $row['host_id'], (string) $row['description'], (int) $row['orphaned'], (int) $row['silent'], (int) $row['oldest']);
	}

	return $stale;
}

/**
 * Builds the snapshot and stores it in stream_dashboard_cache.
 *
 * @return array The snapshot.
 */
function stream_dashboard_snapshot_store(): array {
	$snapshot = stream_dashboard_snapshot_build();

	db_execute_prepared('REPLACE INTO stream_dashboard_cache
		(name, value, updated)
		VALUES (?, ?, ?)',
		array('snapshot', json_encode($snapshot), $snapshot['time']));

	return $snapshot;
}

/**
 * Rebuilds the snapshot when it is older than its interval.  Called by the
 * main server's Stream poller every cycle.
 *
 * @param int|null $now The current time, for tests.
 *
 * @return bool True when it was rebuilt.
 */
function stream_dashboard_snapshot_refresh(?int $now = null): bool {
	$now     = $now ?? time();
	$updated = (int) db_fetch_cell_prepared('SELECT updated
		FROM stream_dashboard_cache
		WHERE name = ?',
		array('snapshot'));

	if ($now - $updated < STREAM_DASHBOARD_SNAPSHOT_INTERVAL) {
		return false;
	}

	stream_dashboard_snapshot_store();

	return true;
}

/**
 * The snapshot the cards read.  Before the Stream poller has built one, the
 * first page view builds it, one request at a time: the others wait for it
 * and then read what it stored.
 *
 * @return array The snapshot.
 */
function stream_dashboard_snapshot(): array {
	return stream_cache_get('dashboard', 'snapshot', STREAM_DASHBOARD_TTL, function () {
		$read = function () {
			$value = db_fetch_cell_prepared('SELECT value
				FROM stream_dashboard_cache
				WHERE name = ?',
				array('snapshot'));

			$snapshot = is_string($value) && $value !== '' ? json_decode($value, true) : null;

			return is_array($snapshot) ? array_merge(stream_dashboard_snapshot_empty(), $snapshot) : null;
		};

		$snapshot = $read();

		if ($snapshot !== null) {
			return $snapshot;
		}

		if (!stream_lock('dashboard_snapshot', 'cacti_stream_dashboard_snapshot', 30, 600)) {
			return stream_dashboard_snapshot_empty();
		}

		$snapshot = $read() ?? stream_dashboard_snapshot_store();

		stream_unlock('cacti_stream_dashboard_snapshot');

		return $snapshot;
	});
}

/**
 * Adds up a per provider part of the snapshot, for one provider or all.
 *
 * @param array $part     Provider => key => total.
 * @param int   $provider The provider, or 0 for all.
 *
 * @return array Key => total, largest first.
 */
function stream_dashboard_snapshot_part(array $part, int $provider): array {
	$totals = array();

	foreach ($part as $id => $groups) {
		if ($provider > 0 && (int) $id !== $provider) {
			continue;
		}

		foreach ((array) $groups as $key => $total) {
			$totals[(string) $key] = ($totals[(string) $key] ?? 0) + (int) $total;
		}
	}

	arsort($totals);

	return $totals;
}

/**
 * Records one Stream poller cycle: the statistics of each provider, and zero
 * for an enabled provider without data, so its trend falls instead of
 * breaking off.  Run by the main server's Stream poller.
 *
 * @param int   $time  The cycle, aligned to the polling interval.
 * @param array $stats Rows of provider_id, feeds, records, devices,
 *                     devices_unmanaged, classes and metrics.
 *
 * @return void
 */
function stream_dashboard_record_statistics(int $time, array $stats): void {
	$rows = array();

	foreach ($stats as $s) {
		$rows[(int) $s['provider_id']] = array($time, (int) $s['provider_id'], (int) $s['feeds'], (int) $s['records'], (int) $s['devices'], (int) $s['devices_unmanaged'], (int) $s['classes'], (int) $s['metrics']);
	}

	foreach (db_fetch_assoc('SELECT id FROM stream_providers WHERE enabled = "on"') ?: [] as $p) {
		if (!isset($rows[(int) $p['id']])) {
			$rows[(int) $p['id']] = array($time, (int) $p['id'], 0, 0, 0, 0, 0, 0);
		}
	}

	if (!cacti_sizeof($rows)) {
		return;
	}

	ksort($rows);

	stream_execute_rows('INSERT INTO stream_statistics_history
		(time, provider_id, feeds, records, devices, devices_unmanaged, classes, metrics)
		VALUES ',
		'(?, ?, ?, ?, ?, ?, ?, ?)',
		array_values($rows),
		' ON DUPLICATE KEY UPDATE
			feeds = VALUES(feeds),
			records = VALUES(records),
			devices = VALUES(devices),
			devices_unmanaged = VALUES(devices_unmanaged),
			classes = VALUES(classes),
			metrics = VALUES(metrics)');
}

/**
 * Records a Data Collector's Stream poller cycle, with the stored status of
 * its Stream Devices.  Readiness is checked here, on the database the row is
 * written to: a remote collector's CLI only reaches the main server after
 * stream_use_main_database() switched it, and the plugin's tables are not
 * replicated to collectors.  Until the upgrade has created the tables,
 * nothing is written and a note is logged once an hour.
 *
 * @param int   $cycle     The cycle, aligned to the polling interval.
 * @param int   $poller_id The Data Collector.
 * @param array $data      What the cycle did (see stream_dashboard_record_cycle()).
 *
 * @return bool True when the cycle was recorded.
 */
function stream_dashboard_record_poller(int $cycle, int $poller_id, array $data): bool {
	if (!stream_dashboard_ready()) {
		if (stream_notify('stream_dashboard_not_ready', $poller_id)) {
			cacti_log(sprintf('NOTE: The Data Streams Dashboard tables do not exist yet, so Data Collector %d records no Dashboard trends until the plugin upgrade runs.  Opening any Data Streams page runs it.', $poller_id), false, 'STREAM');
		}

		return false;
	}

	// the stored status, after Cacti's failure and recovery counts, as the status cards show it
	$stored = stream_dashboard_collector_status($poller_id);

	stream_dashboard_record_cycle($cycle, $poller_id, array_merge($data, array(
		'devices_up'   => $stored['up'],
		'devices_down' => $stored['down'],
	)));

	return true;
}

/**
 * The stored status of a Data Collector's enabled Stream Devices: host.status
 * after Cacti's failure and recovery counts, which the status cards show,
 * rather than this cycle's raw receive checks.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return array up and down.
 */
function stream_dashboard_collector_status(int $poller_id): array {
	$row = db_fetch_row_prepared('SELECT COALESCE(SUM(status = ?), 0) AS up,
		COALESCE(SUM(status = ?), 0) AS down
		FROM host
		WHERE poller_id = ?
		AND availability_method = ?
		AND disabled = ""
		AND deleted = ""',
		array(HOST_UP, HOST_DOWN, $poller_id, AVAIL_STREAM));

	return array(
		'up'   => (int) ($row['up'] ?? 0),
		'down' => (int) ($row['down'] ?? 0),
	);
}

/**
 * Records what a Data Collector's Stream poller did in a cycle.
 *
 * @param int   $time      The cycle, aligned to the polling interval.
 * @param int   $poller_id The Data Collector.
 * @param array $cycle     runtime, statsd, reindexed, graph_devices, graphs,
 *                         purged, devices_up, devices_down, silent, moved
 *                         and escalated.
 *
 * @return void
 */
function stream_dashboard_record_cycle(int $time, int $poller_id, array $cycle): void {
	$columns = array('statsd', 'reindexed', 'graph_devices', 'graphs', 'purged', 'devices_up', 'devices_down', 'silent', 'moved', 'escalated');
	$values  = array($time, $poller_id, round((float) ($cycle['runtime'] ?? 0), 3));

	foreach ($columns as $column) {
		$values[] = max(0, (int) ($cycle[$column] ?? 0));
	}

	db_execute_prepared('REPLACE INTO stream_poller_history
		(time, poller_id, runtime, ' . implode(', ', $columns) . ')
		VALUES (' . implode(', ', array_fill(0, cacti_sizeof($values), '?')) . ')',
		$values);
}

/**
 * Removes trend history older than STREAM_DASHBOARD_RETENTION, in chunks.
 *
 * @param int|null $now   The current time, for tests.
 * @param int      $chunk Rows removed per statement.
 *
 * @return int The rows removed.
 */
function stream_dashboard_purge(?int $now = null, int $chunk = 5000): int {
	$before  = ($now ?? time()) - STREAM_DASHBOARD_RETENTION;
	$chunk   = max(1, $chunk);
	$removed = 0;

	foreach (array('stream_statistics_history', 'stream_poller_history') as $table) {
		do {
			db_execute_prepared("DELETE FROM $table
				WHERE time < ?
				LIMIT $chunk",
				array($before));

			$affected = (int) db_affected_rows();
			$removed += $affected;
		} while ($affected >= $chunk);
	}

	return $removed;
}
