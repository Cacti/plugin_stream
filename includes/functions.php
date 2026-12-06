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

require_once(__DIR__ . '/attach.php');
require_once(__DIR__ . '/catalogue.php');
require_once(__DIR__ . '/boost.php');
require_once(__DIR__ . '/collectors.php');
require_once(__DIR__ . '/iot.php');
require_once(__DIR__ . '/rules.php');
require_once(__DIR__ . '/statsd.php');

// Cacti 1.2.32 and develop define the Stream Device availability method
if (!defined('AVAIL_STREAM')) {
	define('AVAIL_STREAM', 7);
}

/**
 * Parses a collectd write_http payload in the JSON format, turns every value
 * into a normalized cache row and stores the batch.  Called from stream.php
 * for collectd providers.
 *
 * collectd labels every value with the type its types.db gives the data
 * source, even when its StoreRates option has already turned counters into
 * per second rates, so the receiver's "collectd Sends Rates" option decides
 * how the values are stored.  See contrib/catalogue/collectd_wire_formats.md.
 *
 * @param string $raw_post    Reference to the raw collectd JSON payload.
 * @param string $host        The sender's address.
 * @param int    $receiver_id The stream_receivers.id that received the payload.
 * @param int    $provider_id The stream_providers.id of the receiver.
 *
 * @return int|false The number of values stored, or false when collectd sent
 *                   its Command (PUTVAL) format instead of JSON.
 */
function process_collectd(&$raw_post, $host, $receiver_id, $provider_id = 3) {
	stream_use_main_database();

	if (strpos($raw_post, 'PUTVAL') !== false) {
		if (debounce_run_notification('stream_collectd_putval_' . $host, 14410)) {
			cacti_log(sprintf('WARNING: The collectd stream from %s uses the Command format.  Set \'Format "JSON"\' in the write_http plugin of its collectd.conf and restart collectd.', $host), false, 'STREAM');
		}

		return false;
	}

	$json = json_decode($raw_post, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

	if (!is_array($json)) {
		return 0;
	}

	$rates  = stream_receiver_store_rates((int) $receiver_id);
	$csaves = array();
	$hosts  = array();

	foreach ($json as $r) {
		if (!is_array($r) || !isset($r['values'], $r['plugin'], $r['type']) || !is_array($r['values'])) {
			continue;
		}

		$metric_host = (string) ($r['host'] ?? $host);
		$dsnames     = isset($r['dsnames']) && is_array($r['dsnames']) ? $r['dsnames'] : array();
		$dstypes     = isset($r['dstypes']) && is_array($r['dstypes']) ? $r['dstypes'] : array();

		$values = array();

		foreach ($r['values'] as $index => $value) {
			$values[] = array(
				'dsname' => (string) ($dsnames[$index] ?? ''),
				'dstype' => (string) ($dstypes[$index] ?? ''),
				'value'  => $value,
			);
		}

		$hosts[$metric_host] = true;

		$csaves = array_merge($csaves, stream_collectd_saves(
			array(
				'provider_id'   => $provider_id,
				'receiver_id'   => $receiver_id,
				'host'          => $metric_host,
				'time'          => $r['time'] ?? time(),
				'interval'      => $r['interval'] ?? 0,
				'plugin'        => (string) $r['plugin'],
				'plugin_inst'   => (string) ($r['plugin_instance'] ?? ''),
				'type'          => (string) $r['type'],
				'type_inst'     => (string) ($r['type_instance'] ?? ''),
			),
			$values,
			$rates
		));
	}

	stream_detect_templates_and_store($csaves);

	foreach (array_keys($hosts) as $metric_host) {
		stream_track_device_status($metric_host, $provider_id);
	}

	return cacti_sizeof($csaves);
}

/**
 * Parses one message of collectd's MQTT plugin and stores its values.  The
 * topic is <prefix>/<host>/<plugin>[-<plugin_instance>]/<type>[-<type_instance>]
 * and the payload is "<time>:<value>[:<value>...]" without data source names
 * or types, which come from collectd's types.db through the catalogue.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The MQTT payload.
 * @param int    $receiver_id The stream_receivers.id that received the message.
 * @param int    $provider_id The stream_providers.id of the receiver.
 *
 * @return int The number of values stored.
 */
function process_collectd_mqtt(string $topic, string $payload, $receiver_id, $provider_id = 4): int {
	stream_use_main_database();

	$levels = explode('/', trim($topic, '/'));

	if (cacti_sizeof($levels) < 3) {
		return 0;
	}

	$type_part   = array_pop($levels);
	$plugin_part = array_pop($levels);
	$metric_host = (string) array_pop($levels);

	$plugin = explode('-', $plugin_part, 2);
	$type   = explode('-', $type_part, 2);

	$parts = explode(':', rtrim($payload, "\0\r\n "));

	if (cacti_sizeof($parts) < 2) {
		return 0;
	}

	$time   = array_shift($parts);
	$table  = stream_collectd_types()[$type[0]] ?? array();
	$values = array();

	foreach ($parts as $index => $value) {
		$values[] = array(
			'dsname' => (string) ($table[$index]['dsname'] ?? (cacti_sizeof($parts) == 1 ? 'value' : (string) $index)),
			'dstype' => '',
			'value'  => $value,
		);
	}

	$csaves = stream_collectd_saves(
		array(
			'provider_id'   => $provider_id,
			'receiver_id'   => $receiver_id,
			'host'          => $metric_host,
			'time'          => $time === 'N' ? time() : $time,
			'interval'      => 0,
			'plugin'        => $plugin[0],
			'plugin_inst'   => $plugin[1] ?? '',
			'type'          => $type[0],
			'type_inst'     => $type[1] ?? '',
		),
		$values,
		stream_receiver_store_rates((int) $receiver_id)
	);

	stream_detect_templates_and_store($csaves);
	stream_track_device_status($metric_host, $provider_id);

	return cacti_sizeof($csaves);
}

/**
 * Builds the cache rows of one collectd value list.
 *
 * @param array $list   The identity of the value list: provider_id, receiver_id,
 *                      host, time, interval, plugin, plugin_inst, type, type_inst.
 * @param array $values Per data source: dsname, dstype as sent ('' when the
 *                      transport sends none) and the value.
 * @param bool  $rates  Whether the sender converts counters to rates (StoreRates).
 *
 * @return array The cache rows; values that cannot be graphed are left out.
 */
function stream_collectd_saves(array $list, array $values, bool $rates): array {
	$table = stream_collectd_types()[$list['type']] ?? array();
	$saves = array();

	foreach ($values as $index => $item) {
		$value = stream_numeric_value($item['value']);

		if ($value === null) {
			continue;
		}

		$dsname = $item['dsname'] !== '' ? $item['dsname'] : (string) ($table[$index]['dsname'] ?? 'value');
		$sent   = strtolower($item['dstype'] !== '' ? $item['dstype'] : (string) ($table[$index]['type'] ?? 'gauge'));

		$saves[] = array(
			'sequence'      => 0,
			'provider_id'   => $list['provider_id'],
			'receiver_id'   => $list['receiver_id'],
			'host'          => $list['host'],
			'host_id'       => stream_lookup_host_id($list['host']),
			'date_observed' => date('Y-m-d H:i:s', stream_normalize_timestamp($list['time'])),
			'interval'      => $list['interval'],
			'class'         => $list['plugin'],
			'class_index'   => $list['plugin_inst'],
			'field'         => stream_collectd_field_name($list['plugin'], $list['type'], $list['type_inst'], $dsname),
			'dstype'        => stream_collectd_effective_type($sent, $item['value'], $rates),
			'value'         => $value,
			'tags'          => '',
		);
	}

	return $saves;
}

/**
 * Names the field of a collectd value: the type instance when the type is
 * named after the plugin, otherwise the type with its instance, falling back
 * to the type name; plus the data source name when it is not 'value'.
 *
 * @param string $plugin    The collectd plugin.
 * @param string $type      The collectd type.
 * @param string $type_inst The collectd type instance.
 * @param string $dsname    The data source name within the type.
 *
 * @return string The field name.
 */
function stream_collectd_field_name(string $plugin, string $type, string $type_inst, string $dsname): string {
	if ($type == $plugin) {
		$base = $type_inst;
	} elseif ($type_inst != '') {
		$base = $type . '_' . $type_inst;
	} else {
		$base = $type;
	}

	if ($base == '') {
		$base = $type;
	}

	return $base . ($dsname != 'value' && $dsname != '' ? '_' . $dsname : '');
}

/**
 * Decides the data source type a collectd value is stored with.  Rates that
 * collectd computed (StoreRates true) are gauges whatever collectd calls them;
 * raw counter, derive and absolute values keep their type.  A value of a
 * counting type that is not a whole number can only be a rate.
 *
 * @param string $dstype The collectd type: gauge, counter, derive or absolute.
 * @param mixed  $value  The value as received.
 * @param bool   $rates  Whether the sender converts counters to rates.
 *
 * @return string The data source type in lower case.
 */
function stream_collectd_effective_type(string $dstype, $value, bool $rates): string {
	if (!in_array($dstype, array('counter', 'derive', 'absolute'), true)) {
		return 'gauge';
	}

	if ($rates || (!is_int($value) && !(is_string($value) && preg_match('/^-?[0-9]+$/', $value)))) {
		return 'gauge';
	}

	return $dstype;
}

/**
 * Returns collectd's types.db as recorded in the catalogue: for each type,
 * its data sources with dsname, type, min and max.
 *
 * @return array The types keyed by type name.
 */
function stream_collectd_types(): array {
	$types = stream_catalogue_load('collectd')['types'] ?? array();

	return is_array($types) ? $types : array();
}

/**
 * Determines whether a collectd receiver gets rates (collectd StoreRates
 * true) instead of raw counter values.  Cached for a minute.
 *
 * @param int $receiver_id The stream_receivers.id.
 *
 * @return bool True when the receiver's "collectd Sends Rates" option is on.
 */
function stream_receiver_store_rates(int $receiver_id): bool {
	static $cache = array();

	if (!isset($cache[$receiver_id]) || time() - $cache[$receiver_id]['time'] >= 60) {
		$cache[$receiver_id] = array(
			'rates' => db_fetch_cell_prepared('SELECT store_rates
				FROM stream_receivers
				WHERE id = ?',
				array($receiver_id)) == 'on',
			'time'  => time(),
		);
	}

	return $cache[$receiver_id]['rates'];
}

/**
 * Parses a JSON-formatted Telegraf metrics payload (single metric or a batch
 * under a 'metrics' key), turns every numeric field into a normalized cache
 * row and stores the batch.  Called from stream.php and stream_receiver.php
 * for Telegraf providers.
 *
 * The Device is taken from the agent_host tag (the target of SNMP and other
 * remote inputs), then the host or hostname tag, then the sender.  Telemetry
 * inputs (Cisco model-driven telemetry, gNMI) name the router or switch in
 * their source tag instead, as host is the Telegraf that decoded them.  The
 * class_index is the tag the catalogue names for the measurement.  Telegraf
 * does not send data source types, so they come from the catalogue too.
 *
 * @param string $raw_post    Reference to the raw Telegraf JSON payload.
 * @param string $host        The sender's address, used when no tag names the Device.
 * @param int    $receiver_id The stream_receivers.id that received the payload.
 * @param int    $provider_id The stream_providers.id of the receiver.
 *
 * @return int The number of fields stored.
 */
function process_telegraf(&$raw_post, $host, $receiver_id = 1, $provider_id = 1) {
	stream_use_main_database();

	$raw_json = json_decode($raw_post, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

	if (!is_array($raw_json)) {
		return 0;
	}

	if (isset($raw_json['metrics']) && is_array($raw_json['metrics'])) {
		$pjson = $raw_json['metrics'];
	} elseif (array_is_list($raw_json)) {
		$pjson = $raw_json;
	} else {
		$pjson = array($raw_json);
	}

	$csaves  = array();
	$hosts   = array();
	$metrics = 0;

	foreach ($pjson as $json) {
		if (!is_array($json) || !isset($json['name'], $json['fields']) || !is_array($json['fields'])) {
			continue;
		}

		$tags = isset($json['tags']) && is_array($json['tags']) ? $json['tags'] : array();

		list($catalogue, $class) = stream_telegraf_catalogue_class((string) $json['name'], $tags);

		// Keep only the row the catalogue names when per CPU or per device rows would share the index
		$filter = stream_catalogue_class($catalogue, $class)['filter'] ?? null;

		if (is_array($filter) && (string) ($tags[$filter['tag']] ?? '') !== (string) $filter['value']) {
			continue;
		}

		if (isset($tags['source']) && (isset($tags['path']) || isset($tags['subscription']))) {
			// Telemetry inputs name the router or switch in source; host is the Telegraf that decoded it
			$metric_host = (string) $tags['source'];

			unset($tags['source'], $tags['subscription']);
		} else {
			$metric_host = (string) ($tags['agent_host'] ?? ($tags['host'] ?? ($tags['hostname'] ?? $host)));
		}

		unset($tags['agent_host'], $tags['host'], $tags['hostname']);

		$index_tag   = stream_telegraf_index_tag($class, $tags, $catalogue);
		$class_index = $index_tag !== '' ? (string) $tags[$index_tag] : '';

		unset($tags[$index_tag]);

		$save = array(
			'sequence'      => 0,
			'provider_id'   => $provider_id,
			'receiver_id'   => $receiver_id,
			'host'          => $metric_host,
			'host_id'       => stream_lookup_host_id($metric_host),
			'class'         => $class,
			'class_index'   => $class_index,
			'tags'          => json_encode($tags),
			'date_observed' => date('Y-m-d H:i:s', stream_normalize_timestamp($json['timestamp'] ?? time())),
		);

		foreach ($json['fields'] as $name => $value) {
			$value = stream_numeric_value($value);

			if ($value === null) {
				continue;
			}

			$entry = stream_catalogue_field($catalogue, $class, (string) $name);

			$save['field']  = (string) $name;
			$save['value']  = $value;
			$save['dstype'] = strtolower($entry['type'] ?? 'gauge');
			$save['scale']  = $entry['scale'] ?? 1;

			$csaves[] = $save;
			$metrics++;
		}

		$hosts[$metric_host] = true;
	}

	stream_detect_templates_and_store($csaves);

	foreach (array_keys($hosts) as $metric_host) {
		stream_track_device_status($metric_host, $provider_id);
	}

	return $metrics;
}

/**
 * Finds the catalogue that describes a Telegraf measurement: Telegraf's own
 * inputs, or the telemetry inputs whose measurements are YANG encoding paths
 * (Cisco model-driven telemetry, OpenConfig gNMI).  A telemetry measurement
 * renamed by an alias is found by its path tag, which always carries the
 * encoding path, and is stored under that path.
 *
 * @param string $measurement The measurement name.
 * @param array  $tags        The metric's tags.
 *
 * @return array The catalogue and the class.
 */
function stream_telegraf_catalogue_class(string $measurement, array $tags): array {
	foreach (array('telegraf', 'cisco_mdt', 'openconfig_gnmi') as $catalogue) {
		if (cacti_sizeof(stream_catalogue_class($catalogue, $measurement))) {
			return array($catalogue, $measurement);
		}
	}

	$path = (string) ($tags['path'] ?? '');

	if ($path !== '') {
		foreach (array('cisco_mdt', 'openconfig_gnmi') as $catalogue) {
			if (cacti_sizeof(stream_catalogue_class($catalogue, $path))) {
				return array($catalogue, $path);
			}
		}
	}

	return array('telegraf', $measurement);
}

/**
 * Chooses the tag that distinguishes the instances of a Telegraf measurement:
 * the index the catalogue names for the measurement, otherwise the first of
 * the tags Telegraf commonly uses for that purpose.
 *
 * @param string $class     The measurement name.
 * @param array  $tags      The metric's tags, without the Device tags.
 * @param string $catalogue The catalogue of the measurement.
 *
 * @return string The tag name, or '' when the measurement has a single instance.
 */
function stream_telegraf_index_tag(string $class, array $tags, string $catalogue = 'telegraf'): string {
	$entry = stream_catalogue_class($catalogue, $class);
	$index = (string) ($entry['index'] ?? '');

	if ($index !== '' && isset($tags[$index])) {
		return $index;
	}

	// A catalogued measurement without an index has one instance per Device
	if ($catalogue != 'telegraf' && cacti_sizeof($entry) && $index === '') {
		return '';
	}

	foreach (array('cpu', 'interface', 'ifDescr', 'device', 'name', 'path', 'container_name', 'db', 'server', 'instance') as $candidate) {
		if (isset($tags[$candidate])) {
			return $candidate;
		}
	}

	return '';
}

/**
 * Finds the Cacti Device of a stream host, caching the answer, including a
 * miss, for five minutes so busy streams do not repeat the lookup or the
 * name resolution.  A sender attached to an existing Device finds it
 * first; otherwise a Device whose hostname is the host or its address, a
 * Stream Device before a polled one.  With Attach to Existing Devices off,
 * or for a sender detached by hand, only Stream Devices are found.
 *
 * @param string   $host     The host name or address that the stream reports.
 * @param int|null $remember A Device just created for the host, recorded in
 *                           the cache instead of looking the host up.
 *
 * @return int The host.id, or 0 when no Device matches.
 */
function stream_lookup_host_id(string $host, ?int $remember = null): int {
	static $cache = array();

	$now = time();

	if ($remember !== null) {
		$cache[$host] = array('id' => $remember, 'time' => $now);

		return $remember;
	}

	if (isset($cache[$host]) && $now - $cache[$host]['time'] < 300) {
		return $cache[$host]['id'];
	}

	// A sender attached to an existing Device, such as an SNMP polled router streaming telemetry
	$link = db_fetch_row_prepared('SELECT l.source, h.id AS host_id
		FROM stream_host_links AS l
		LEFT JOIN host AS h
		ON h.id = l.host_id
		AND h.deleted = ""
		WHERE l.host = ?',
		array($host));

	if (!empty($link['host_id'])) {
		$cache[$host] = array('id' => (int) $link['host_id'], 'time' => $now);

		return (int) $link['host_id'];
	}

	$ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);

	// With attaching off, or for a sender detached by hand, polled Devices of the same name are left alone
	$stream_only = stream_attach_mode() == 'off' || ($link['source'] ?? '') == 'detached';

	$id = (int) db_fetch_cell_prepared('SELECT id
		FROM host
		WHERE hostname IN (?, ?)
		AND deleted = ""
		' . ($stream_only ? 'AND availability_method = ' . AVAIL_STREAM : '') . '
		ORDER BY availability_method = ' . AVAIL_STREAM . ' DESC, id
		LIMIT 1',
		array($host, $ip));

	$cache[$host] = array('id' => $id, 'time' => $now);

	return $id;
}

/**
 * Converts a provider timestamp to Unix seconds.  Telegraf can be configured
 * to send seconds, milliseconds, microseconds or nanoseconds.
 *
 * @param mixed $timestamp The timestamp as received.
 *
 * @return int The Unix time in seconds, or the current time for an invalid value.
 */
function stream_normalize_timestamp($timestamp): int {
	if (!is_numeric($timestamp) || $timestamp <= 0) {
		return time();
	}

	$timestamp = (float) $timestamp;

	while ($timestamp > 100000000000) {
		$timestamp /= 1000;
	}

	return (int) $timestamp;
}

/**
 * Converts a field value to the string that is stored, or rejects it.
 *
 * @param mixed $value The value as received.
 *
 * @return string|null The numeric value, 1 or 0 for a boolean, or null for a
 *                     value that cannot be graphed.
 */
function stream_numeric_value($value): ?string {
	if (is_bool($value)) {
		return $value ? '1' : '0';
	}

	if (is_int($value) || (is_float($value) && is_finite($value))) {
		return (string) $value;
	}

	if (is_string($value) && is_numeric($value)) {
		return $value;
	}

	return null;
}

/**
 * Determines whether a string is valid JSON. Used throughout this
 * plugin's receiver-processing code before attempting to decode a
 * payload as JSON.
 *
 * @param string $string The string to check.
 *
 * @return bool True when $string decodes as valid JSON.
 */
function is_json($string) {
	json_decode($string);

	return json_last_error() === JSON_ERROR_NONE;
}

/**
 * Processes a batch of normalized metric cache rows from a Stream
 * receiver: auto-creates approved-but-unknown devices (when host
 * automation is enabled), resolves each metric's mapped graph/data
 * templates via stream_providers_templates, and upserts each metric's
 * latest value into stream_metrics_last. Called from
 * process_collectd()/process_telegraf() (and other provider parsers)
 * after building a batch of parsed metrics.
 *
 * @param array &$saves Reference to the list of normalized metric rows
 *                       to process/store.
 *
 * @return bool Always returns true.
 *
 * @global array $config Cacti global configuration array; used when
 *                        auto-creating a new device via api_device_save().
 */
function stream_detect_templates_and_store(&$saves) {
	global $config;

	static $mapped_templates = array();
	static $added_devices    = array();

	static $data_input_id = false;
	static $data_query_id = false;

	if (!cacti_sizeof($saves)) {
		return true;
	}

	if ($data_input_id === false) {
		$data_input_id = db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array('7ed649bfa9cd627d7482b7700e88db53'));
	}

	if ($data_query_id === false) {
		$data_query_id = db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array('8489967af7ec4addacc6a67ca4e36c16'));
	}

	// The classes each sender reports in this batch, which tell a Windows agent apart
	$batch_classes = array();

	foreach ($saves as $s) {
		$batch_classes[$s['host']][$s['class']] = $s['class'];
	}

	$ensured = array();
	$now     = time();

	foreach ($saves as &$s) {
		$s['class_index'] = (string) ($s['class_index'] ?? '');

		// Find, attach or create the Device of the stream host; misses are retried every five minutes
		if (empty($s['host_id'])) {
			$automation = read_config_option('stream_host_automation') == 'on';
			$create     = false;

			// Like the lookup cache, so a sender detached or relinked by hand is seen again
			if (isset($added_devices[$s['host']]) && $now - $added_devices[$s['host']]['time'] < 300) {
				$s['host_id'] = $added_devices[$s['host']]['id'];
			} elseif (!stream_use_main_database()) {
				// Devices live on the main server; a collector that cannot reach it creates them once it is back online
				if ($automation && debounce_run_notification('stream_offline_' . $config['poller_id'], 3600)) {
					cacti_log(sprintf('NOTE: Data Collector %d is %s, so new Stream senders become Devices once it is online again.', $config['poller_id'], $config['connection']), false, 'STREAM');
				}

				$added_devices[$s['host']] = array('id' => 0, 'time' => $now);
			} else {
				$sender = stream_rule_sender($s, stream_sender_address());
				$device = stream_rule_device($automation ? stream_rule_find(stream_device_rules(), $sender) : null, $sender);

				if ($device['ignore']) {
					if (debounce_run_notification('stream_ignore_' . $s['provider_id'] . '_' . $s['host'], 14400)) {
						cacti_log(sprintf('NOTE: Stream Device Rule %d ignores the sender %s', $device['rule_id'], $s['host']), false, 'STREAM', POLLER_VERBOSITY_MEDIUM);
					}

					$added_devices[$s['host']] = array('id' => 0, 'time' => $now);
					$s['host_id']              = 0;

					continue;
				}

				// A polled Device of the same name, such as an SNMP router streaming telemetry, takes the data
				$link   = stream_attach_link_row((string) $s['host']);
				$attach = stream_attach_resolve((string) $s['host'], $device, stream_attach_mode(), (string) ($link['source'] ?? ''), 'stream_attach_candidates');

				if ($attach['host_id'] > 0) {
					stream_attach_link((string) $s['host'], $attach['host_id'], $attach['rule'] ? 'rule' : 'match', $attach['rule'] ? $device['rule_id'] : 0);
					stream_lookup_host_id((string) $s['host'], $attach['host_id']);

					$added_devices[$s['host']] = array('id' => $attach['host_id'], 'time' => $now);
					$s['host_id']              = $attach['host_id'];
				} elseif ($attach['ambiguous']) {
					stream_attach_ambiguous((string) $s['host'], $attach['ids'], $attach['rule'] ? $device['rule_id'] : 0);

					$added_devices[$s['host']] = array('id' => 0, 'time' => $now);
					$s['host_id']              = 0;

					continue;
				} elseif (!$automation) {
					$added_devices[$s['host']] = array('id' => 0, 'time' => $now);

					continue;
				} else {
					$create = true;
				}
			}

			if ($create) {
				stream_require_device_libraries();

				$template_id = $device['host_template_id'] > 0 ? $device['host_template_id'] : stream_device_template_id($sender['provider'], $s, $batch_classes[$s['host']] ?? array());
				$hostname    = filter_var($s['host'], FILTER_VALIDATE_IP) ? $s['host'] : gethostbyname($s['host']);

				$host_id = (int) api_device_save(
					0, $template_id,                   // Host ID, Host Template ID
					$device['description'] != '' ? $device['description'] : $s['host'], $hostname, // Description, Hostname
					'', 0, '', '', 0, 0,               // SNMP Base Info
					'', AVAIL_STREAM,                  // Disabled, Availability
					0, 0, 0, 0,                        // Ping Data
					'',                                // Notes
					'MD5', '', 'AES', '', '', 5, 1,    // SNMPv3, Threads
					$config['poller_id'],              // Data Collector
					stream_site_id($device['site']),   // Site
					$device['external_id'],            // External ID
					$device['location'],               // Location
					0                                  // Bulk Walk Size
				);

				// Remember failures too, so a rejected host is not retried for every metric
				$added_devices[$s['host']] = array('id' => $host_id, 'time' => $now);

				if ($host_id > 0) {
					api_plugin_hook_function('host_save', array('host_id' => $host_id));

					db_execute_prepared('UPDATE host
						SET status = 3, stream_timeout = ?
						WHERE id = ?',
						array($device['stream_timeout'], $host_id));

					stream_lookup_host_id($s['host'], $host_id);
				}

				$s['host_id'] = $host_id;
			}
		}

		if (empty($s['host_id'])) {
			continue;
		}

		if (!isset($ensured[$s['host_id'] . '|' . $s['host']])) {
			$ensured[$s['host_id'] . '|' . $s['host']] = true;

			if (stream_device_is_polled((int) $s['host_id']) && stream_use_main_database()) {
				stream_attach_ensure((int) $s['host_id'], (string) $s['host'], stream_device_template_id(stream_provider_name((int) $s['provider_id']), $s, $batch_classes[$s['host']] ?? array()));
			}
		}

		// Find the Stream Data Templates mapped to this provider for the field
		$key = "{$s['provider_id']}||{$s['class']}||{$s['field']}";

		if (!isset($mapped_templates[$key])) {
			$input_id = $s['class_index'] == '' ? $data_input_id : $data_query_id;
			$ds_name  = stream_catalogue_field(stream_provider_name((int) $s['provider_id']), $s['class'], $s['field'])['ds_name'] ?? $s['field'];

			$data_template_id = db_fetch_cell_prepared('SELECT dtd.data_template_id
				FROM data_template_data AS dtd
				INNER JOIN data_template_rrd AS dtr
				ON dtr.data_template_id = dtd.data_template_id
				AND dtr.local_data_id = 0
				INNER JOIN stream_providers_templates AS spt
				ON spt.data_template_id = dtd.data_template_id
				WHERE dtr.data_source_name IN (?, ?)
				AND dtd.local_data_id = 0
				AND dtd.data_input_id = ?
				AND spt.provider_id = ?
				LIMIT 1',
				array($ds_name, $s['field'], $input_id, $s['provider_id']));

			$mapped_templates[$key] = array();

			if (!empty($data_template_id)) {
				$mapped_templates[$key] = array_rekey(
					db_fetch_assoc_prepared('SELECT DISTINCT gti.graph_template_id
						FROM graph_templates_item AS gti
						INNER JOIN data_template_rrd AS dtr
						ON dtr.id = gti.task_item_id
						WHERE dtr.data_template_id = ?
						AND gti.local_graph_id = 0',
						array($data_template_id)),
					'graph_template_id', 'graph_template_id'
				);
			}
		}

		/**
		 * Graph creation from the mapped Graph Templates through
		 * create_complete_graph_from_template() is not implemented yet.
		 */
	}

	unset($s);

	$sql_prefix = 'INSERT INTO stream_metrics_last (provider_id, receiver_id, host, host_id, interval_time, dstype, field, class, class_index, value, tags, last_observed) VALUES ';
	$sql_suffix = ' ON DUPLICATE KEY UPDATE host_id=VALUES(host_id), interval_time=VALUES(interval_time), dstype=VALUES(dstype), last_observed=VALUES(last_observed), value=VALUES(value), tags=VALUES(tags)';
	$sql_params = array();
	$sql        = array();

	foreach ($saves as $s) {
		$sql[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';

		// Values are cut to their column sizes, which strict SQL modes would otherwise reject
		$sql_params[] = $s['provider_id'];
		$sql_params[] = $s['receiver_id'];
		$sql_params[] = substr((string) $s['host'], 0, 64);
		$sql_params[] = (int) $s['host_id'];
		$sql_params[] = max(0, min(255, (int) round((float) ($s['interval'] ?? 0))));
		$sql_params[] = substr((string) ($s['dstype'] ?? 'gauge'), 0, 10);
		$sql_params[] = substr((string) $s['field'], 0, 191);
		$sql_params[] = substr((string) $s['class'], 0, 191);
		$sql_params[] = substr($s['class_index'], 0, 191);
		$sql_params[] = substr(stream_rrd_value((string) $s['value'], (string) ($s['dstype'] ?? 'gauge'), (float) ($s['scale'] ?? 1)), 0, 40);
		$sql_params[] = substr((string) ($s['tags'] ?? ''), 0, 255);
		$sql_params[] = $s['date_observed'];
	}

	db_execute_prepared($sql_prefix . implode(', ', $sql) . $sql_suffix, $sql_params);

	// Record which Data Collector heard from each Device; a Device reporting to two of them is stored by its own
	$store = stream_collector_admit($saves);

	if (cacti_sizeof($store)) {
		stream_write_boost($store);
	}

	return true;
}

/**
 * Prepares a value for its data source type.  The value is first multiplied
 * by the catalogue's scale for the field, which turns decimal totals such as
 * seconds or kWh into whole numbers of a finer unit.  RRDtool accepts only
 * whole numbers for COUNTER and DERIVE data sources, so those are then
 * rounded.  Whole numbers, including 64 bit values kept as strings, are left
 * as they are when there is no scale.
 *
 * @param string $value  The numeric value.
 * @param string $dstype The data source type in lower case.
 * @param float  $scale  The catalogue scale of the field.
 *
 * @return string The value to store.
 */
function stream_rrd_value(string $value, string $dstype, float $scale = 1.0): string {
	if ($scale != 1.0) {
		$value = (string) ((float) $value * $scale);
	}

	if (!in_array($dstype, array('counter', 'derive'), true) || preg_match('/^-?[0-9]+$/', $value)) {
		return $value;
	}

	return sprintf('%.0f', round((float) $value));
}

/**
 * Names the Stream Device Template (templates/cacti_host_template_*.xml)
 * suited to a new Device, from the provider and the first metric it sent.
 *
 * @param string $provider The provider name.
 * @param array  $s        The metric row that found the new Device.
 * @param array  $classes  The classes the Device sent in the same batch.
 *                         A Windows Telegraf agent can send cpu or mem before
 *                         its win_* measurements.
 *
 * @return string The template key, or '' when no template fits.
 */
function stream_device_template_key(string $provider, array $s, array $classes = array()): string {
	$tags = json_decode((string) ($s['tags'] ?? ''), true);

	switch ($provider) {
		case 'telegraf':
			if (is_array($tags) && isset($tags['metric_type'])) {
				return 'telegraf_statsd_application';
			}

			// Telemetry encoding paths name the operating system of the router or switch
			foreach (array_merge(array((string) $s['class']), $classes) as $class) {
				if (strpos((string) $class, 'Cisco-IOS-XE-') === 0) {
					return 'cisco_iosxe';
				} elseif (strpos((string) $class, 'Cisco-IOS-XR-') === 0) {
					return 'cisco_iosxr';
				} elseif (cacti_sizeof(stream_catalogue_class('cisco_mdt', (string) $class))) {
					return 'cisco_nxos';
				}
			}

			foreach (array_merge(array((string) $s['class']), $classes) as $class) {
				if (strpos((string) $class, 'win_') === 0) {
					return 'telegraf_windows';
				}
			}

			return 'telegraf_linux';
		case 'collectd':
			return 'collectd_linux';
		case 'statsd':
			return 'statsd_application';
		case 'tasmota':
			return 'tasmota_device';
		case 'shelly':
			return (string) ($tags['gen'] ?? '') === '1' ? 'shelly_gen1' : 'shelly_gen2';
		case 'zigbee2mqtt':
			return 'zigbee2mqtt_device';
		case 'esphome':
			return 'esphome_node';
		case 'sparkplug':
			return 'sparkplug_device';
	}

	return '';
}

/**
 * Finds the Stream Device Template for a new Device.  The templates have
 * fixed hashes, md5 of 'plugin_stream:host_template:<key>', so they are found
 * however they were imported.
 *
 * @param string $provider The provider name.
 * @param array  $s        The metric row that found the new Device.
 * @param array  $classes  The classes the Device sent in the same batch.
 *
 * @return int The host_template.id, or 0 when no template fits or it is not imported.
 */
function stream_device_template_id(string $provider, array $s, array $classes = array()): int {
	static $ids = array();

	$key = stream_device_template_key($provider, $s, $classes);

	if ($key === '') {
		return 0;
	}

	if (!isset($ids[$key])) {
		$id = (int) db_fetch_cell_prepared('SELECT id
			FROM host_template
			WHERE hash = ?',
			array(md5('plugin_stream:host_template:' . $key)));

		// Templates can be imported while a receiver runs, so only a found template is cached
		if ($id == 0) {
			return 0;
		}

		$ids[$key] = $id;
	}

	return $ids[$key];
}

/**
 * Returns the provider name of a provider id, such as 'telegraf' or
 * 'collectd', which is also the provider's catalogue document name.
 *
 * @param int $provider_id The stream_providers.id.
 *
 * @return string The provider name, or '' for an unknown provider.
 */
function stream_provider_name(int $provider_id): string {
	static $names = array();

	if (!isset($names[$provider_id])) {
		$names[$provider_id] = (string) db_fetch_cell_prepared('SELECT provider
			FROM stream_providers
			WHERE id = ?',
			array($provider_id));
	}

	return $names[$provider_id];
}

/**
 * Makes the plugin write to the main Cacti server, as Cacti's design wants
 * of every Data Collector: Boost output, Devices, Device status and Stream
 * data all live there.  On a remote Data Collector that is online, web
 * requests already use the main server, and CLI processes are switched to it
 * as Cacti's own CLI tools do.  An offline or recovering collector keeps
 * using its local database; Cacti's recovery later moves its Boost output to
 * the main server.
 *
 * @return bool True when writes reach the main server.
 */
function stream_use_main_database(): bool {
	global $config;

	static $main = null;

	if ($main === null) {
		if (($config['poller_id'] ?? 1) <= 1) {
			$main = true;
		} elseif (($config['connection'] ?? 'online') != 'online') {
			$main = false;
		} else {
			if (empty($config['is_web'])) {
				db_switch_remote_to_main();
			}

			$main = true;
		}
	}

	return $main;
}

/**
 * Remembers the address of the sender of the current request, for Stream
 * Device Rules that match addresses.  Only the HTTPS endpoint knows it; an
 * MQTT or AMQP message only reveals the broker.
 *
 * @param string|null $address The address to remember, or null to read it.
 *
 * @return string The remembered address, or ''.
 */
function stream_sender_address(?string $address = null): string {
	static $current = '';

	if ($address !== null) {
		$current = filter_var($address, FILTER_VALIDATE_IP) ? $address : '';
	}

	return $current;
}

/**
 * Refreshes a reporting host's summary row in stream_hosts (record/class/
 * metric counts, class names, mapped tag names present, last-observed
 * time), throttled to once per minute per provider and host to avoid
 * excessive writes on high-frequency streams.  Called from the provider
 * parsers after storing a batch of metrics for a host.
 *
 * @param string $host        The reporting host's name.
 * @param int    $provider_id The stream_providers.id the metrics came from.
 *
 * @return bool Always returns true.
 */
function stream_track_device_status($host, $provider_id = 0) {
	global $config;

	static $device_last_update = array();

	$key = $provider_id . '|' . $host;

	if (isset($device_last_update[$key]) && time() - $device_last_update[$key] < 60) {
		return true;
	}

	$tag_names = stream_rule_tag_names(stream_device_rules());

	$metrics = db_fetch_row_prepared('SELECT provider_id, host,
		MAX(receiver_id) AS receiver_id,
		MAX(host_id) AS host_id,
		COUNT(*) AS records,
		COUNT(DISTINCT class) AS classes,
		COUNT(DISTINCT field) AS metrics,
		GROUP_CONCAT(DISTINCT class) AS class_names,
		GROUP_CONCAT(DISTINCT tags) AS tags,
		MAX(last_observed) AS last_observed
		FROM stream_metrics_last
		WHERE host = ?
		AND provider_id = ?
		GROUP BY provider_id, host',
		array($host, $provider_id));

	if (cacti_sizeof($metrics)) {
		$tags = array();

		foreach ($tag_names as $tag) {
			if ($tag != '' && strpos((string) $metrics['tags'], "\"$tag\":") !== false) {
				$tags[] = $tag;
			}
		}

		$tag_data    = cacti_sizeof($tags) ? json_encode($tags) : '';
		$class_names = $metrics['class_names'] != '' ? json_encode(explode(',', $metrics['class_names'])) : '';

		db_execute_prepared('INSERT INTO stream_hosts
			(provider_id, receiver_id, poller_id, host, host_id, host_tags, records, classes, metrics, class_names, last_observed, last_received, address)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
			ON DUPLICATE KEY UPDATE
				receiver_id = VALUES(receiver_id),
				poller_id = VALUES(poller_id),
				host_id = VALUES(host_id),
				host_tags = VALUES(host_tags),
				records = VALUES(records),
				classes = VALUES(classes),
				metrics = VALUES(metrics),
				class_names = VALUES(class_names),
				last_observed = VALUES(last_observed),
				last_received = VALUES(last_received),
				address = IF(VALUES(address) != "", VALUES(address), address)',
			array(
				$metrics['provider_id'],
				$metrics['receiver_id'],
				$config['poller_id'],
				$metrics['host'],
				$metrics['host_id'],
				substr($tag_data, 0, 255),
				$metrics['records'],
				$metrics['classes'],
				$metrics['metrics'],
				substr($class_names, 0, 2048),
				$metrics['last_observed'],
				stream_sender_address()
			)
		);
	}

	$device_last_update[$key] = time();

	return true;
}

/**
 * Finds the enabled HTTP/HTTPS receiver of a provider on a data collector.
 *
 * @param string $provider  The provider name, for example 'telegraf' or 'collectd'.
 * @param int    $poller_id The data collector that received the request.
 *
 * @return array The receiver row with its provider_id, or an empty array when
 *               the provider has no enabled HTTP/HTTPS receiver there.
 */
function stream_http_receiver(string $provider, int $poller_id): array {
	$receiver = db_fetch_row_prepared('SELECT sr.id, sr.provider_id, sr.token
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		WHERE sp.provider = ?
		AND sp.method = "http"
		AND sp.enabled = "on"
		AND sr.enabled = "on"
		AND sr.poller_id = ?
		ORDER BY sr.id
		LIMIT 1',
		array($provider, $poller_id));

	return is_array($receiver) ? $receiver : array();
}

/**
 * Returns the bearer token of the current HTTP request.  Web servers expose
 * the Authorization header differently, so every known location is checked.
 *
 * @return string The token, or '' when the request has no bearer token.
 */
function stream_request_bearer_token(): string {
	$header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

	if ($header === '' && function_exists('getallheaders')) {
		foreach (getallheaders() as $name => $value) {
			if (strcasecmp($name, 'Authorization') === 0) {
				$header = $value;

				break;
			}
		}
	}

	if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string) $header, $matches)) {
		return $matches[1];
	}

	return '';
}

/**
 * Determines whether the current request may post to an HTTP/HTTPS receiver:
 * a receiver without a token accepts every request, otherwise the request
 * must present the same bearer token.
 *
 * @param array $receiver The receiver row from stream_http_receiver().
 *
 * @return bool True when the request is authorized.
 */
function stream_http_request_authorized(array $receiver): bool {
	$token = (string) ($receiver['token'] ?? '');

	if ($token === '') {
		return true;
	}

	return hash_equals($token, stream_request_bearer_token());
}

/**
 * Determines whether an MQTT client library is available. The Stream plugin
 * does not bundle one: it uses php-mqtt/client from Cacti's own Composer
 * dependencies, which Cacti 1.2.32 and later include.
 *
 * @return bool True when the php-mqtt/client classes can be loaded.
 */
function stream_mqtt_available(): bool {
	return class_exists('PhpMqtt\Client\MqttClient');
}

/**
 * Determines whether an AMQP client library is available. Cacti does not
 * include one, so AMQP receivers need php-amqplib/php-amqplib added to
 * Cacti's Composer dependencies (see the README).
 *
 * @return bool True when the php-amqplib classes can be loaded.
 */
function stream_amqp_available(): bool {
	return class_exists('PhpAmqpLib\Connection\AMQPStreamConnection');
}

/**
 * Processes one AMQP message.  Telegraf and collectd messages carry their
 * host; a statsd message's sender is its host tag or the routing key.
 *
 * @param array      $receiver      The receiver, with its provider name.
 * @param string     $body          The message body.
 * @param string     $routing_key   The message's routing key.
 * @param array|null $statsd_states The statsd aggregation states, updated.
 *
 * @return int The number of values or events taken.
 */
function stream_amqp_dispatch(array $receiver, string $body, string $routing_key, ?array &$statsd_states): int {
	switch ($receiver['provider']) {
		case 'telegraf':
			return (int) process_telegraf($body, $routing_key, $receiver['id'], $receiver['provider_id']);
		case 'collectd':
			return (int) process_collectd($body, $routing_key, $receiver['id'], $receiver['provider_id']);
		case 'statsd':
			if (!is_array($statsd_states)) {
				$statsd_states = array();
			}

			return stream_statsd_collect($statsd_states, $body, $routing_key !== '' ? $routing_key : 'amqp', '', time());
	}

	return 0;
}

/**
 * Determines whether a stream receiver (and its associated provider) is
 * currently enabled, caching the result per-receiver for up to one
 * minute to avoid repeated database lookups on high-frequency streams.
 * Called from stream_receiver.php before processing an incoming payload
 * for a given receiver.
 *
 * @param int $id The stream_receivers.id to check.
 *
 * @return bool True when both the receiver and its provider are enabled.
 */
function is_receiver_enabled($id) {
	static $last_checked = array();
	static $last_status  = array();

	$check = true;

	if (!isset($last_checked[$id])) {
		$last_checked[$id] = time();
	} elseif (time() - $last_checked[$id] < 60) {
		$check = false;
	}

	if ($check) {
		$enabled = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM stream_providers AS sp
			INNER JOIN stream_receivers AS sr
			ON sr.provider_id = sp.id
			WHERE sr.id = ?
			AND sp.enabled = "on"
			AND sr.enabled = "on"',
			array($id));

		$last_status[$id] = $enabled;
		$last_checked[$id] = time();
	} else {
		$enabled = $last_status[$id];
	}

	if ($enabled && api_plugin_is_enabled('stream')) {
		return true;
	} else {
		return false;
	}
}

