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
require_once(__DIR__ . '/graphs.php');
require_once(__DIR__ . '/attach.php');
require_once(__DIR__ . '/catalogue.php');
require_once(__DIR__ . '/boost.php');
require_once(__DIR__ . '/collectors.php');
require_once(__DIR__ . '/iot.php');
require_once(__DIR__ . '/rules.php');
require_once(__DIR__ . '/statsd.php');
require_once(__DIR__ . '/status.php');
require_once(__DIR__ . '/classes.php');
require_once(__DIR__ . '/device_parts.php');

require_once(__DIR__ . '/core.php');

/** The largest body stream.php reads from a Telegraf, collectd or statsd sender, as STREAM_GNMI_MAX_METRICS_BYTES is for a gateway's batch. */
const STREAM_HTTP_MAX_BYTES = 16777216;

/** Memory that a request leaves free, for the end of the request and for what PHP loses between blocks. */
const STREAM_MEMORY_SPARE = 8388608;

/** The most memory one value of a batch takes while it is stored, besides its own row and long names. */
const STREAM_ROW_MEMORY = 2000;

/** The longest names are looked up in DNS within a minute. */
const STREAM_RESOLVE_SECONDS = 5;

/** The default of the Stream setting Maximum New Devices per Request. */
const STREAM_NEW_DEVICES_PER_REQUEST = 25;

/**
 * The memory this request can still use.
 *
 * @return int Bytes; PHP_INT_MAX when PHP has no memory_limit.
 */
function stream_memory_free(): int {
	$limit = ini_parse_quantity((string) ini_get('memory_limit'));

	return $limit > 0 ? max(0, $limit - memory_get_usage() - STREAM_MEMORY_SPARE) : PHP_INT_MAX;
}

/**
 * Makes sure that the next step has enough memory.
 *
 * @param int $bytes What the step can take at most.
 *
 * @return void
 *
 * @throws LengthException When there is less.
 */
function stream_memory_reserve(int $bytes): void {
	if ($bytes > stream_memory_free()) {
		throw new LengthException('The data needs more memory than PHP\'s memory_limit leaves');
	}
}

/**
 * The most memory that decoding a JSON text and encoding its longest string
 * again can take.  A small object takes far more memory than its text, so
 * the length alone does not tell.  Counted are PHP's smallest table for each
 * object and list, a place in a growing table for each comma, and the head
 * of each string.
 *
 * @param string $json The JSON text.
 *
 * @return int Bytes.
 */
function stream_json_memory(string $json): int {
	return 16 * strlen($json) + 440 * substr_count($json, '{') + 240 * substr_count($json, '[')
		+ 110 * substr_count($json, ',') + 20 * substr_count($json, '"');
}

/**
 * Reads the body of the current request.
 *
 * @param int $max The most bytes to take, less when PHP's memory_limit is small.
 *
 * @return string The body.
 *
 * @throws LengthException When it is longer.
 */
function stream_http_body(int $max): string {
	$max  = min($max, intdiv(stream_memory_free(), 4));
	$body = file_get_contents('php://input', false, null, 0, $max + 1);

	if ($body === false || strlen($body) > $max) {
		throw new LengthException('The request is too large');
	}

	return $body;
}

/**
 * Tells from the headers of a request to stream.php which providers its data
 * can be for, so that a receiver accepts the sender before anything of the
 * body is read.  statsd lines come from any agent, Telegraf included.
 *
 * @param string $method The request method.
 * @param string $agent  The User-Agent header.
 * @param bool   $statsd Whether the request asks for the statsd provider.
 *
 * @return array The provider names, the likely one first; none for a request that sends no data.
 */
function stream_http_senders(string $method, string $agent, bool $statsd): array {
	if (!in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
		return array();
	}

	if (stripos($agent, 'collectd') !== false) {
		return array('collectd');
	}

	if (stripos($agent, 'Telegraf') !== false) {
		return $statsd ? array('statsd', 'telegraf') : array('telegraf', 'statsd');
	}

	return array('statsd');
}

/**
 * Determines whether decoded JSON is a batch of a provider: empty, or with
 * at least one metric in the provider's form.
 *
 * @param string $provider telegraf or collectd.
 * @param mixed  $data     The decoded JSON.
 *
 * @return bool True when it is.
 */
function stream_http_metrics(string $provider, $data): bool {
	if (!is_array($data)) {
		return false;
	}

	if ($provider === 'telegraf') {
		$list = $data['metrics'] ?? (array_is_list($data) ? $data : array($data));
		$keys = array('name', 'fields');
	} else {
		$list = $data;
		$keys = array('values', 'plugin', 'type');
	}

	if (!is_array($list)) {
		return false;
	}

	foreach ($list as $metric) {
		if (is_array($metric) && !array_diff($keys, array_keys($metric))) {
			return true;
		}
	}

	return !cacti_sizeof($list);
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
 * @param string|array $raw_post The collectd JSON payload, or the same decoded.
 * @param string $host        The sender's address.
 * @param int    $receiver_id The stream_receivers.id that received the payload.
 * @param int    $provider_id The stream_providers.id of the receiver.
 *
 * @return int|false The number of values stored, or false when collectd sent
 *                   its Command (PUTVAL) format instead of JSON.
 */
function process_collectd(&$raw_post, $host, $receiver_id, $provider_id = 3) {
	stream_use_main_database();

	if (is_string($raw_post) && strpos($raw_post, 'PUTVAL') !== false) {
		if (stream_notify('stream_collectd_putval', $host)) {
			cacti_log(sprintf('WARNING: The collectd stream from %s uses the Command format.  Set \'Format "JSON"\' in the write_http plugin of its collectd.conf and restart collectd.', $host), false, 'STREAM');
		}

		return false;
	}

	$json = is_array($raw_post) ? $raw_post : json_decode($raw_post, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

	if (!is_array($json)) {
		return 0;
	}

	$rates  = stream_receiver_store_rates((int) $receiver_id);
	$csaves = array();
	$hosts  = array();
	$needed = 0;

	foreach ($json as $r) {
		if (!is_array($r) || !isset($r['values'], $r['plugin'], $r['type']) || !is_array($r['values'])) {
			continue;
		}

		$metric_host = (string) ($r['host'] ?? $host);
		$dsnames     = isset($r['dsnames']) && is_array($r['dsnames']) ? $r['dsnames'] : array();
		$dstypes     = isset($r['dstypes']) && is_array($r['dstypes']) ? $r['dstypes'] : array();

		$values = array();
		$count  = cacti_sizeof($r['values']);
		$names  = strlen($metric_host) + strlen((string) $r['plugin']) + strlen((string) $r['type']) + strlen((string) ($r['type_instance'] ?? ''));

		// Storing the batch, and first the rows of this item
		$needed += $count * (STREAM_ROW_MEMORY + 4 * $names);

		stream_memory_reserve($needed + $count * (STREAM_ROW_MEMORY + $names));

		foreach ($r['values'] as $index => $value) {
			$values[] = array(
				'dsname' => (string) ($dsnames[$index] ?? ''),
				'dstype' => (string) ($dstypes[$index] ?? ''),
				'value'  => $value,
			);
		}

		$hosts[$metric_host] = true;

		array_push($csaves, ...stream_collectd_saves(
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
	$time  = stream_normalize_timestamp($list['time']);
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
			'host_id'       => stream_receiver_lookup_host_id((int) $list['receiver_id'], (string) $list['host']),
			// The Unix time decides where the value goes; the local time string repeats an hour when DST ends
			'time'          => $time,
			'date_observed' => date('Y-m-d H:i:s', $time),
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
	return (bool) stream_cache_get('rates', (string) $receiver_id, 60, function () use ($receiver_id) {
		return db_fetch_cell_prepared('SELECT store_rates
			FROM stream_receivers
			WHERE id = ?',
			array($receiver_id)) == 'on';
	});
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
 * @param string|array $raw_post The Telegraf JSON payload, or the same decoded.
 * @param string $host        The sender's address, used when no tag names the Device.
 * @param int    $receiver_id The stream_receivers.id that received the payload.
 * @param int    $provider_id The stream_providers.id of the receiver.
 *
 * @return int|false The number of fields stored, or false when they could
 *                   not be stored, so a sender that can retry does.
 */
function process_telegraf(&$raw_post, $host, $receiver_id = 1, $provider_id = 1) {
	stream_use_main_database();

	$raw_json = is_array($raw_post) ? $raw_post : json_decode($raw_post, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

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
	$needed  = 0;
	$longest = 0;

	$tags_stored = 0;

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

		// The server whose uptime tells when this row's counters started again, read before index tags are taken out
		$restart = stream_catalogue_class($catalogue, $class)['restart'] ?? null;
		$restart = is_array($restart) && isset($tags[$restart['tag'] ?? '']) ? array(
			'class'    => (string) $restart['class'],
			'field'    => (string) $restart['field'],
			'instance' => stream_bounded_index((string) $tags[$restart['tag']]),
		) : null;

		$index_tags  = stream_telegraf_index_tags($class, $tags, $catalogue);
		$class_index = stream_bounded_index(implode('.', array_map(function ($tag) use ($tags) {
			return (string) $tags[$tag];
		}, $index_tags)));

		foreach ($index_tags as $tag) {
			unset($tags[$tag]);
		}

		$prefix = stream_telegraf_field_prefix($class, $tags, $catalogue);

		// Fields another class catalogues under a prefix, such as MySQL variables as mysql's variable_<name>, are stored there
		$store_as = stream_catalogue_class($catalogue, $class)['store_as'] ?? null;
		$store_as = is_array($store_as) && ($store_as['class'] ?? '') !== '' ? $store_as : null;

		$time = stream_normalize_timestamp($json['timestamp'] ?? time());

		$save = array(
			'sequence'      => 0,
			'provider_id'   => $provider_id,
			'receiver_id'   => $receiver_id,
			'host'          => $metric_host,
			'host_id'       => stream_receiver_lookup_host_id((int) $receiver_id, (string) $metric_host),
			'class'         => $class,
			'class_index'   => $class_index,
			'tags'          => json_encode($tags),
			'time'          => $time,
			'date_observed' => date('Y-m-d H:i:s', $time),
		);

		// The tags of a sender's metrics are decoded and merged, and one metric's are decoded again to shorten them
		$tag_memory = stream_json_memory((string) $save['tags']);
		$needed += $tag_memory;
		$longest = max($longest, $tag_memory);

		$tags_length = min(strlen((string) $save['tags']), STREAM_VALUE_TAGS_LENGTH);

		foreach ($json['fields'] as $name => $value) {
			$value = stream_numeric_value($value);

			if ($value === null) {
				continue;
			}

			$name  = $prefix . $name;
			$entry = stream_catalogue_field($catalogue, $class, (string) $name);

			$save['class'] = $class;

			if ($store_as !== null) {
				$stored = stream_catalogue_field($catalogue, (string) $store_as['class'], (string) ($store_as['field_prefix'] ?? '') . $name);

				if (cacti_sizeof($stored)) {
					$save['class'] = (string) $store_as['class'];
					$name          = (string) ($store_as['field_prefix'] ?? '') . $name;
					$entry         = $stored;
				}
			}

			$save['field']  = (string) $name;
			$save['value']  = $value;
			$save['dstype'] = strtolower($entry['type'] ?? 'gauge');
			$save['scale']  = $entry['scale'] ?? 1;

			if ($restart !== null && ($save['dstype'] == 'counter' || $save['dstype'] == 'derive')) {
				$save['restart'] = $restart;
			} else {
				unset($save['restart']);
			}

			$csaves[] = $save;
			$metrics++;

			// Storing the batch takes more than the rows built so far
			$needed += STREAM_ROW_MEMORY + 4 * (strlen($metric_host) + strlen($class) + strlen((string) $name));

			stream_memory_reserve($needed + $longest);

			$tags_stored += $tags_length;

			if ($tags_stored > STREAM_BATCH_TAGS_LENGTH) {
				throw new LengthException('The tags stored with the values of the batch are too large');
			}
		}

		$hosts[$metric_host] = true;
	}

	if (!stream_detect_templates_and_store($csaves)) {
		return false;
	}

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
 * encoding path, and is stored under that path.  A metric with source and
 * path tags comes from a telemetry input, so the telemetry catalogues are
 * looked at first: gNMI's cpu class is not Telegraf's cpu input.
 *
 * @param string $measurement The measurement name.
 * @param array  $tags        The metric's tags.
 *
 * @return array The catalogue and the class.
 */
function stream_telegraf_catalogue_class(string $measurement, array $tags): array {
	$catalogues = array('telegraf', 'cisco_mdt', 'openconfig_gnmi');

	// Telemetry inputs tag the router in source and the encoding path in path; their cpu is not Telegraf's cpu
	if (isset($tags['source'], $tags['path'])) {
		$catalogues = array('openconfig_gnmi', 'cisco_mdt', 'telegraf');
	}

	foreach ($catalogues as $catalogue) {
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
 * Keeps a metric's tags, a JSON object, within the stored length as valid
 * JSON.  Cutting the text would leave it undecodable, so every tag of the
 * index would go missing from the data query input fields; instead the
 * longest values are left out until the rest fit.
 *
 * @param string   $tags The tags as JSON.
 * @param int|null $max  The bytes they may take, STREAM_TAGS_LENGTH by default.
 *
 * @return string The tags, at most $max bytes.
 */
function stream_bounded_tags(string $tags, ?int $max = null): string {
	$max = $max ?? STREAM_TAGS_LENGTH;

	if (strlen($tags) <= $max) {
		return $tags;
	}

	$decoded = json_decode($tags, true);

	if (!is_array($decoded)) {
		return '';
	}

	$sizes = array_map(function ($value) {
		return strlen((string) json_encode($value));
	}, $decoded);

	arsort($sizes);

	$length = strlen((string) json_encode($decoded));

	// Encoded again only once enough is removed, as a sender can set very many tags
	foreach ($sizes as $name => $size) {
		$length -= strlen((string) json_encode((string) $name)) + $size + 2;

		unset($decoded[$name]);

		if ($length <= $max) {
			$json = (string) json_encode($decoded);

			if (strlen($json) <= $max) {
				return $json;
			}
		}
	}

	return '';
}

/**
 * The length stream_metrics_last.tags has on this install, read once an
 * hour.  An install that took a development build of the current version
 * before the column became TEXT keeps 255 or 2048 characters until its
 * next upgrade; storing more would fail in strict SQL mode.
 *
 * @return int The length, at most STREAM_VALUE_TAGS_LENGTH, or 255 when it cannot be read.
 */
function stream_tags_length(): int {
	$length = (int) stream_cache_get('schema', 'tags_length', 3600, function () {
		return (int) db_fetch_cell_prepared('SELECT CHARACTER_MAXIMUM_LENGTH
			FROM information_schema.COLUMNS
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = ?
			AND COLUMN_NAME = ?',
			array('stream_metrics_last', 'tags'));
	});

	return $length > 0 ? min($length, STREAM_VALUE_TAGS_LENGTH) : 255;
}

/**
 * A sender's class names as the JSON list stream_hosts.class_names stores,
 * within its 2048 characters.  Cutting the text would leave it undecodable,
 * so the last names are left out until the list fits; the flyout of Data
 * Streams > Devices lists every class from the latest values.
 *
 * @param array $classes The class names, sorted.
 *
 * @return string The JSON list, or '' for none.
 */
function stream_bounded_class_names(array $classes): string {
	$classes = array_values(array_map('strval', $classes));

	while (cacti_sizeof($classes)) {
		$json = (string) json_encode($classes);

		if (strlen($json) <= 2048) {
			return $json;
		}

		array_pop($classes);
	}

	return '';
}

/**
 * Keeps an index within the 191 characters that stream_metrics,
 * stream_metrics_last and Cacti's host_snmp_cache store.  A longer one,
 * such as a composite server.schema.table.index of long names, keeps its
 * start and ends in an md5 of the whole value, so the stored rows, the
 * graphs and Boost all use the same key and two long indexes that differ
 * only at the end stay apart.
 *
 * @param string $index The index.
 *
 * @return string The index, at most 191 bytes.
 */
function stream_bounded_index(string $index): string {
	if (strlen($index) <= 191) {
		return $index;
	}

	return mb_strcut($index, 0, 158, 'UTF-8') . '~' . md5($index);
}

/**
 * Chooses the tags that distinguish the instances of a Telegraf measurement:
 * the index the catalogue names for the measurement, otherwise the first of
 * the tags Telegraf commonly uses for that purpose.  A catalogue index may
 * name several tags separated by commas, for a measurement that carries
 * different kinds of rows, such as mysql_perf_schema's tables, indexes and
 * events; the index is then the values of those the metric carries, in
 * that order, joined with '.' (cacti.host, cacti.host.PRIMARY).
 *
 * @param string $class     The measurement name.
 * @param array  $tags      The metric's tags, without the Device tags.
 * @param string $catalogue The catalogue of the measurement.
 *
 * @return array The tag names, empty when the measurement has a single instance.
 */
function stream_telegraf_index_tags(string $class, array $tags, string $catalogue = 'telegraf'): array {
	$entry = stream_catalogue_class($catalogue, $class);
	$index = (string) ($entry['index'] ?? '');

	$named = array_values(array_filter(array_map('trim', explode(',', $index)), function ($tag) use ($tags) {
		return $tag !== '' && isset($tags[$tag]);
	}));

	if (cacti_sizeof($named)) {
		return $named;
	}

	// A catalogued measurement without an index has one instance per Device
	if ($catalogue != 'telegraf' && cacti_sizeof($entry) && $index === '') {
		return array();
	}

	foreach (array('cpu', 'interface', 'ifDescr', 'device', 'name', 'path', 'container_name', 'db', 'server', 'instance') as $candidate) {
		// win_perf_counters names the one instance of objects such as Memory and System '------'
		if (isset($tags[$candidate]) && !($candidate == 'instance' && $tags[$candidate] === '------')) {
			return array($candidate);
		}
	}

	return array();
}

/**
 * Builds the prefix that the catalogue's field_prefix tags give a Telegraf
 * metric's field names, and removes those tags.  Some inputs send the same
 * field names in rows that a tag tells apart, such as mysql_perf_schema's
 * lock wait counts and times (perf_query) and file reads and writes (mode);
 * the tag's value becomes part of the field name so each is a field of its
 * own: sql_lock_waits_seconds_total_read_normal, write_file_events_total.
 *
 * @param string $class     The measurement name.
 * @param array  $tags      The metric's tags; the prefix tags are removed.
 * @param string $catalogue The catalogue of the measurement.
 *
 * @return string The prefix, each tag value followed by '_', or ''.
 */
function stream_telegraf_field_prefix(string $class, array &$tags, string $catalogue = 'telegraf'): string {
	$prefix = '';

	foreach (stream_catalogue_class($catalogue, $class)['field_prefix'] ?? array() as $tag) {
		if (isset($tags[$tag]) && (string) $tags[$tag] !== '') {
			$prefix .= (string) $tags[$tag] . '_';

			unset($tags[$tag]);
		}
	}

	return $prefix;
}

/**
 * Finds the Cacti Device of a stream host, caching the answer, including a
 * miss, for five minutes so busy streams do not repeat the lookup or the
 * name resolution.  A sender attached to an existing Device finds it
 * first; otherwise a Device whose hostname is the host or its address, a
 * Stream Device before a polled one.  With Attach to Existing Devices or
 * Device Automation off, or for a sender detached by hand, only Stream
 * Devices are found.
 *
 * @param string   $host     The host name or address that the stream reports.
 * @param int|null $remember A Device just created for the host, recorded in
 *                           the cache instead of looking the host up.
 *
 * @return int The host.id, or 0 when no Device matches.
 */
function stream_lookup_host_id(string $host, ?int $remember = null): int {
	if ($remember !== null) {
		stream_cache_set('host', $host, $remember, 300);

		return $remember;
	}

	$host_id = (int) stream_cache_get('host', $host, 300, function () use ($host) {
		// A sender attached to an existing Device, such as an SNMP polled router streaming telemetry
		$link = db_fetch_row_prepared('SELECT l.source, h.id AS host_id
			FROM stream_host_links AS l
			LEFT JOIN host AS h
			ON h.id = l.host_id
			AND h.deleted = ""
			WHERE l.host = ?',
			array($host));

		if (!empty($link['host_id'])) {
			return (int) $link['host_id'];
		}

		$ip = stream_resolve_host($host);

		// With attaching or Device Automation off, or for a sender detached by hand, polled Devices of the same name are left alone
		$stream_only = stream_attach_mode() == 'off' || read_config_option('stream_host_automation') != 'on' || ($link['source'] ?? '') == 'detached';

		return (int) db_fetch_cell_prepared('SELECT id
			FROM host
			WHERE hostname IN (?, ?)
			AND deleted = ""
			' . ($stream_only ? 'AND availability_method = ' . AVAIL_STREAM : '') . '
			ORDER BY availability_method = ' . AVAIL_STREAM . ' DESC, id
			LIMIT 1',
			array($host, $ip));
	});

	// Not looked up in DNS, so a later batch asks again
	if ($host_id == 0 && stream_resolve_waits($host)) {
		stream_cache_delete('host', $host);
	}

	return $host_id;
}

/**
 * Converts a provider timestamp to Unix seconds.  Telegraf can be configured
 * to send seconds, milliseconds, microseconds or nanoseconds, which are told
 * apart by their size.  Infinite, NaN and values too large for any of those
 * units are invalid; they never loop or overflow.
 *
 * @param mixed $timestamp The timestamp as received.
 *
 * @return int The Unix time in seconds, or the current time for an invalid value.
 */
function stream_normalize_timestamp($timestamp): int {
	if (!is_numeric($timestamp)) {
		return time();
	}

	$timestamp = (float) $timestamp;

	if (!is_finite($timestamp) || $timestamp <= 0) {
		return time();
	}

	if ($timestamp > 1e17) {
		$timestamp /= 1e9;
	} elseif ($timestamp > 1e14) {
		$timestamp /= 1e6;
	} elseif ($timestamp > 1e11) {
		$timestamp /= 1e3;
	}

	// Past the nanoseconds of year 5138, so no unit fits
	if ($timestamp > 1e11) {
		return time();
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
 * templates (no longer: graphs follow the data, see includes/graphs.php), and upserts each metric's
 * latest value into stream_metrics_last. Called from
 * process_collectd()/process_telegraf() (and other provider parsers)
 * after building a batch of parsed metrics.
 *
 * @param array &$saves Reference to the list of normalized metric rows
 *                       to process/store.
 *
 * @return bool Whether the latest metric values were stored, and Boost took
 *              the values of their data sources.
 *
 * @global array $config Cacti global configuration array; used when
 *                        auto-creating a new device via api_device_save().
 */
function stream_detect_templates_and_store(&$saves) {
	global $config;

	stream_accepted_senders(array());

	if (!cacti_sizeof($saves)) {
		return true;
	}

	// A receiver's key or broker login is trusted only for the Device names and networks the receiver allows
	$saves = stream_receiver_policy_filter($saves, stream_sender_address());

	$accepted = array();

	foreach ($saves as $s) {
		$accepted[(int) ($s['provider_id'] ?? 0) . '|' . $s['host']] = true;
	}

	stream_accepted_senders(array_keys($accepted));

	// Each sender's tags, read here from the batch, are kept with the sender for Device Rules, instead of searching its latest values
	stream_sender_tags($saves);

	// Values timed far from this server's clock would block their RRD file or fail the batch
	$saves = stream_sample_times_filter($saves);

	if (!cacti_sizeof($saves)) {
		return true;
	}

	// The classes each sender reports in this batch, which tell a Windows agent apart
	$batch_classes = array();

	foreach ($saves as $s) {
		$batch_classes[$s['host']][$s['class']] = $s['class'];
	}

	$ensured = array();
	$devices = stream_new_devices_per_batch();
	$waiting = array();

	foreach ($saves as &$s) {
		$s['class_index'] = (string) ($s['class_index'] ?? '');

		// Find, attach or create the Device of the stream host; misses are retried every five minutes
		if (empty($s['host_id'])) {
			$automation = read_config_option('stream_host_automation') == 'on';
			$create     = false;

			// Like the lookup cache, so a sender detached or relinked by hand is seen again
			$added = stream_cache_fetch('added', (string) $s['host'], $found);

			if ($found) {
				$s['host_id'] = (int) $added;
			} elseif ($devices <= 0 || stream_resolve_waits((string) $s['host'])) {
				// Not remembered, so a later batch finds, attaches or creates its Device
				$waiting[$s['host']] = true;

				continue;
			} elseif (!stream_use_main_database()) {
				// Devices live on the main server; a collector that cannot reach it creates them once it is back online
				if ($automation && stream_notify('stream_offline', $config['poller_id'])) {
					cacti_log(sprintf('NOTE: Data Collector %d is %s, so new Stream senders become Devices once it is online again.', $config['poller_id'], $config['connection']), false, 'STREAM');
				}

				stream_cache_set('added', (string) $s['host'], 0, 300);
			} else {
				$sender = stream_rule_sender($s, stream_sender_address());
				$device = stream_rule_device($automation ? stream_rule_find(stream_device_rules(), $sender) : null, $sender);

				if ($device['ignore']) {
					if (stream_notify('stream_ignore', $s['provider_id'] . ':' . $s['host'])) {
						cacti_log(sprintf('NOTE: Stream Device Rule %d ignores the sender %s', $device['rule_id'], $s['host']), false, 'STREAM', POLLER_VERBOSITY_MEDIUM);
					}

					stream_cache_set('added', (string) $s['host'], 0, 300);
					$s['host_id']              = 0;

					continue;
				}

				// Attaching to an existing Device is part of Device Automation, so while it is off no sender changes a Device
				if (!$automation) {
					stream_cache_set('added', (string) $s['host'], 0, 300);

					continue;
				}

				// A polled Device of the same name, such as an SNMP router streaming telemetry, takes the data
				$link   = stream_attach_link_row((string) $s['host']);
				$attach = stream_attach_resolve((string) $s['host'], $device, stream_attach_mode(), (string) ($link['source'] ?? ''), 'stream_attach_candidates', (string) $sender['address'], 'stream_attach_hostnames');

				if ($attach['host_id'] > 0) {
					stream_attach_link((string) $s['host'], $attach['host_id'], $attach['rule'] ? 'rule' : 'match', $attach['rule'] ? $device['rule_id'] : 0);
					stream_lookup_host_id((string) $s['host'], $attach['host_id']);

					stream_cache_set('added', (string) $s['host'], $attach['host_id'], 300);
					$s['host_id']              = $attach['host_id'];
				} elseif ($attach['ambiguous']) {
					stream_attach_ambiguous((string) $s['host'], $attach['ids'], $attach['rule'] ? $device['rule_id'] : 0);

					stream_cache_set('added', (string) $s['host'], 0, 300);
					$s['host_id']              = 0;

					continue;
				} else {
					$create = true;
				}
			}

			// Workers receiving the same new sender at once must not each create a Device for it
			$hash = $create ? md5((string) $s['host']) : '';
			$lock = $create ? 'cacti_stream_device_' . $hash : '';

			if ($create) {
				// A timeout while another worker is still creating it, or an error; a later batch retries the sender
				if (!stream_lock('device_' . $hash, $lock, 10, 600)) {
					continue;
				}

				stream_cache_delete('host', (string) $s['host']);

				$existing = stream_lookup_host_id((string) $s['host']);

				if ($existing > 0) {
					stream_unlock($lock);

					stream_cache_set('added', (string) $s['host'], $existing, 300);

					$s['host_id'] = $existing;
					$create       = false;
				}
			}

			// The hourly maximum is checked and its slot taken atomically, so concurrent workers cannot exceed it
			if ($create && !stream_device_creation_reserve()) {
				stream_unlock($lock);

				stream_cache_set('added', (string) $s['host'], 0, 300);

				continue;
			}

			if ($create) {
				$devices--;

				stream_require_device_libraries();

				$template_id = $device['host_template_id'] > 0 ? $device['host_template_id'] : stream_device_template_id($sender['provider'], $s, $batch_classes[$s['host']] ?? array());
				$hostname    = stream_resolve_host((string) $s['host']);

				// The template is set by stream_api_device_save(), so Cacti's automation does not create its graphs; data does
				stream_device_template_pending($template_id);

				$host_id = (int) api_device_save(
					0, 0,                              // Host ID, Host Template ID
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

				stream_device_template_pending(0);

				// Remember failures too, so a rejected host is not retried for every metric
				stream_cache_set('added', (string) $s['host'], $host_id, 300);

				if ($host_id > 0) {
					if ($template_id > 0) {
						stream_associate_template($host_id, $template_id);

						api_plugin_hook_function('device_template_change', array('device_id' => $host_id, 'device_template_id' => $template_id));
					}

					api_plugin_hook_function('host_save', array('host_id' => $host_id));

					db_execute_prepared('UPDATE host
						SET status = 3, stream_timeout = ?
						WHERE id = ?',
						array($device['stream_timeout'], $host_id));

					stream_lookup_host_id($s['host'], $host_id);
				}

				stream_unlock($lock);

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
	}

	unset($s);

	if (cacti_sizeof($waiting) && read_config_option('stream_host_automation') == 'on' && stream_notify('stream_device_batch')) {
		cacti_log(sprintf('NOTE: Stream Device Automation created %d Devices from one request, %s.  The values of %d more new senders, such as %s, are stored, and later requests find or create their Devices.', stream_new_devices_per_batch() - $devices, $devices <= 0 ? 'the Maximum New Devices per Request' : 'as looking up names in DNS took too long', cacti_sizeof($waiting), stream_log_safe((string) array_key_first($waiting))), false, 'STREAM');
	}

	stream_boost_limit($saves);

	$saves = stream_counter_restarts($saves);

	$stored = stream_store_metrics_last($saves);

	// Record which Data Collector heard from each Device; a Device reporting to two of them is stored by its own
	$store = stream_collector_admit($saves);

	// Writing them again is harmless, as both are keyed upserts
	if (cacti_sizeof($store) && stream_write_boost($store) === false) {
		return false;
	}

	return $stored;
}

/**
 * Marks the samples of counters that span a restart of the server they come
 * from, so Boost stores them as unknown instead of a rate across the
 * restart.  A counter that a restart sets back to zero falls, which a
 * COUNTER or DERIVE data source already turns into an unknown value or a
 * wrap, but one that was small, or that the server counts quickly after it
 * starts, can climb past its old value before the next sample, and RRDtool
 * then draws a spike.  The catalogue's restart entry names the class and
 * field that report the server's uptime (for MariaDB and MySQL, the mysql
 * class's uptime, or uptime_since_flush_status, which FLUSH STATUS also
 * resets) and the tag naming the server.  The server started at the time of
 * its latest uptime sample less the uptime; a counter whose previous sample
 * is older than that spans the restart.  The value is still stored as the
 * metric's latest value, so the next sample is a rate from it.
 *
 * @param array $saves The normalized metric rows of a batch; rows of a
 *                     catalogued counter carry restart: class, field and
 *                     instance.
 *
 * @return array The rows, those spanning a restart with restarted true.
 */
function stream_counter_restarts(array $saves): array {
	$groups = array();

	foreach ($saves as $i => $s) {
		if (isset($s['restart']) && is_array($s['restart'])) {
			$key = implode("\x1f", array((int) $s['provider_id'], (int) $s['receiver_id'], (string) $s['host'], $s['restart']['class'], $s['restart']['field'], $s['restart']['instance']));

			$groups[$key][] = $i;
		}
	}

	// The uptime samples of this batch, the newest of each server
	$uptimes = array();

	foreach (cacti_sizeof($groups) ? $saves : array() as $s) {
		$key = implode("\x1f", array((int) $s['provider_id'], (int) $s['receiver_id'], (string) $s['host'], $s['class'], $s['field'], (string) ($s['class_index'] ?? '')));

		if (isset($groups[$key]) && (int) $s['time'] >= ($uptimes[$key]['time'] ?? 0)) {
			$uptimes[$key] = array('time' => (int) $s['time'], 'start' => (int) $s['time'] - (int) round((float) $s['value']));
		}
	}

	foreach ($groups as $key => $members) {
		$first  = $saves[$members[0]];
		$marker = $first['restart'];

		// The uptime in this batch is the newest, otherwise the one stored last
		$start = $uptimes[$key]['start'] ?? null;

		if ($start === null) {
			$uptime = db_fetch_row_prepared('SELECT value, last_observed
				FROM stream_metrics_last
				WHERE provider_id = ?
				AND receiver_id = ?
				AND host = ?
				AND field = ?
				AND class = ?
				AND class_index = ?',
				array((int) $first['provider_id'], (int) $first['receiver_id'], substr((string) $first['host'], 0, 64), $marker['field'], $marker['class'], $marker['instance']));

			if (!cacti_sizeof($uptime) || !is_numeric($uptime['value'])) {
				continue;
			}

			$start = (int) strtotime((string) $uptime['last_observed']) - (int) round((float) $uptime['value']);
		}

		$newest = max(array_map(function ($i) use ($saves) {
			return (int) $saves[$i]['time'];
		}, $members));

		// Every counter has been sampled since a restart this long ago
		if ($start <= 0 || $newest - $start > 3600) {
			continue;
		}

		$classes = array();

		foreach ($members as $i) {
			$classes[(string) $saves[$i]['class']] = true;
		}

		// The counters not sampled since the server started, two seconds allowed for the rounding of the uptime and times
		$stale = array();

		foreach (array_keys($classes) as $class) {
			$rows = db_fetch_assoc_prepared('SELECT field, class_index
				FROM stream_metrics_last
				WHERE provider_id = ?
				AND receiver_id = ?
				AND host = ?
				AND class = ?
				AND last_observed < ?',
				array((int) $first['provider_id'], (int) $first['receiver_id'], substr((string) $first['host'], 0, 64), $class, date('Y-m-d H:i:s', $start - 2)));

			foreach (is_array($rows) ? $rows : array() as $row) {
				$stale[$class . "\x1f" . $row['class_index'] . "\x1f" . $row['field']] = true;
			}
		}

		foreach ($members as $i) {
			if (isset($stale[$saves[$i]['class'] . "\x1f" . ($saves[$i]['class_index'] ?? '') . "\x1f" . $saves[$i]['field']]) && (int) $saves[$i]['time'] >= $start) {
				$saves[$i]['restarted'] = true;
			}
		}
	}

	return $saves;
}

/**
 * Holds the Device Template of the Stream Device being created, which
 * stream_api_device_save() writes into the new Device.  api_device_save()
 * is given no template, so Cacti does not run its graph automation for the
 * template's Graph Templates: a Stream Device's graphs are created once
 * their data arrives (includes/graphs.php).
 *
 * @param int|null $template_id The template to hold, 0 to clear, or null to read.
 *
 * @return int The held template, or 0.
 */
function stream_device_template_pending(?int $template_id = null): int {
	static $pending = 0;

	if ($template_id !== null) {
		$pending = $template_id;
	}

	return $pending;
}

/**
 * Upserts the latest value of every metric of a batch into
 * stream_metrics_last, in chunks and in primary key order, so a large batch
 * stays under MySQL's limit of 65,535 bound values per statement and
 * concurrent receivers lock rows in the same order.  A metric whose Device
 * changes is marked for graph creation again (see includes/graphs.php);
 * graphed is assigned before host_id, as MySQL assigns left to right.
 *
 * @param array $saves The normalized metric rows.
 *
 * @return bool True when every chunk was written.
 */
function stream_store_metrics_last(array $saves): bool {
	$rows        = array();
	$tags_length = stream_tags_length();
	$tags        = '';
	$bounded     = '';
	$longest     = 0;

	foreach ($saves as $s) {
		// The fields of a metric have the same tags
		if ($tags !== (string) ($s['tags'] ?? '')) {
			$tags    = (string) $s['tags'];
			$bounded = stream_bounded_tags($tags, $tags_length);
			$longest = max($longest, strlen($bounded));
		}

		$row = array(
			(int) $s['provider_id'],
			(int) $s['receiver_id'],
			substr((string) $s['host'], 0, 64),
			(int) $s['host_id'],
			max(0, min(255, (int) round((float) ($s['interval'] ?? 0)))),
			substr((string) ($s['dstype'] ?? 'gauge'), 0, 10),
			substr((string) $s['field'], 0, 191),
			substr((string) $s['class'], 0, 191),
			substr((string) ($s['class_index'] ?? ''), 0, 191),
			// Values are cut to their column sizes, which strict SQL modes would otherwise reject
			substr(stream_rrd_value((string) $s['value'], (string) ($s['dstype'] ?? 'gauge'), (float) ($s['scale'] ?? 1)), 0, 40),
			$bounded,
			$s['date_observed'],
		);

		// The last value of a metric repeated in the batch wins, as it did in one statement
		$rows[implode("\x1f", array($row[0], $row[1], $row[2], $row[7], $row[8], $row[6]))] = $row;
	}

	ksort($rows, SORT_STRING);

	return stream_execute_rows('INSERT INTO stream_metrics_last
		(provider_id, receiver_id, host, host_id, interval_time, dstype, field, class, class_index, value, tags, last_observed)
		VALUES ',
		'(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array_values($rows),
		' ON DUPLICATE KEY UPDATE
			graphed = IF(host_id = VALUES(host_id) AND dstype = VALUES(dstype), graphed, 0),
			host_id = VALUES(host_id),
			interval_time = VALUES(interval_time),
			dstype = VALUES(dstype),
			last_observed = VALUES(last_observed),
			value = VALUES(value),
			tags = VALUES(tags)',
		// Rows with long tags make a long statement
		min(STREAM_SQL_ROWS, intdiv(4194304, $longest + 1)));
}

/**
 * Deletes the latest values of metrics that have not arrived for longer than
 * the retention, a few thousand rows at a time so receivers writing the
 * table are not held up.  Stream Data Query indexes come from these values,
 * so an instance that stops reporting loses its index once purged, and its
 * graphs become orphans, as an SNMP index that disappears does.
 *
 * @param int|null $retention Seconds, or null for the Stream setting.
 * @param int      $chunk     Rows per statement.
 *
 * @return int The number of rows deleted.
 */
function stream_metrics_last_purge(?int $retention = null, int $chunk = 5000): int {
	$retention = $retention ?? stream_metrics_retention();
	$deleted   = 0;

	do {
		db_execute_prepared('DELETE FROM stream_metrics_last
			WHERE last_observed < NOW() - INTERVAL ? SECOND
			LIMIT ' . max(1, $chunk),
			array($retention));

		$rows     = (int) db_affected_rows();
		$deleted += $rows;
	} while ($rows >= $chunk);

	return $deleted;
}

/**
 * How many latest values stream_metrics_last_purge() would delete now.
 *
 * @return int The values older than Keep Latest Metric Values.
 */
function stream_metrics_last_purge_count(): int {
	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM stream_metrics_last
		WHERE last_observed < NOW() - INTERVAL ? SECOND',
		array(stream_metrics_retention()));
}

/**
 * The seconds after which a sender's metric has stopped: its Device's
 * Stream Device Down Timeout, else the Stream setting, else five minutes.
 *
 * @param int    $provider_id The sender's provider.
 * @param string $host        The sender's name.
 *
 * @return int Seconds.
 */
function stream_sender_stale_timeout(int $provider_id, string $host): int {
	$timeout = (int) db_fetch_cell_prepared('SELECT IFNULL(h.stream_timeout, 0)
		FROM stream_hosts AS sh
		LEFT JOIN host AS h
		ON h.id = sh.host_id
		WHERE sh.provider_id = ?
		AND sh.host = ?',
		array($provider_id, $host));

	if ($timeout <= 0) {
		$timeout = (int) read_config_option('stream_down_timeout');
	}

	return $timeout > 0 ? $timeout : 300;
}

/**
 * How many latest values of a sender's metrics have stopped arriving, which
 * stream_sender_purge() deletes.
 *
 * @param int    $provider_id The sender's provider.
 * @param string $host        The sender's name.
 *
 * @return int The values.
 */
function stream_sender_stale_count(int $provider_id, string $host): int {
	return (int) db_fetch_cell_prepared('SELECT COUNT(*)
		FROM stream_metrics_last
		WHERE provider_id = ?
		AND host = ?
		AND last_observed < NOW() - INTERVAL ? SECOND',
		array($provider_id, $host, stream_sender_stale_timeout($provider_id, $host)));
}

/**
 * Deletes, now, the latest values of the metrics a sender stopped sending:
 * those that have not arrived for longer than stream_sender_stale_timeout(),
 * such as the classes of a MariaDB performance_schema that was turned off.
 * Keep Latest Metric Values would only purge them later.  Graphs, data
 * sources and RRD files are kept; a metric that arrives again is listed
 * again.  The sender's counts on Data Streams > Devices are refreshed at
 * once instead of with its next batch.
 *
 * @param int    $provider_id The sender's provider.
 * @param string $host        The sender's name.
 * @param int    $chunk       Rows per statement.
 *
 * @return int The values deleted.
 */
function stream_sender_purge(int $provider_id, string $host, int $chunk = 5000): int {
	$timeout = stream_sender_stale_timeout($provider_id, $host);
	$deleted = 0;

	do {
		db_execute_prepared('DELETE FROM stream_metrics_last
			WHERE provider_id = ?
			AND host = ?
			AND last_observed < NOW() - INTERVAL ? SECOND
			LIMIT ' . max(1, $chunk),
			array($provider_id, $host, $timeout));

		$rows     = (int) db_affected_rows();
		$deleted += $rows;
	} while ($rows >= $chunk);

	if ($deleted > 0) {
		db_execute_prepared('UPDATE stream_hosts AS sh
			SET sh.records = (SELECT COUNT(*) FROM stream_metrics_last AS sml WHERE sml.provider_id = sh.provider_id AND sml.host = sh.host),
			sh.classes = (SELECT COUNT(DISTINCT sml.class) FROM stream_metrics_last AS sml WHERE sml.provider_id = sh.provider_id AND sml.host = sh.host),
			sh.metrics = (SELECT COUNT(DISTINCT sml.field) FROM stream_metrics_last AS sml WHERE sml.provider_id = sh.provider_id AND sml.host = sh.host)
			WHERE sh.provider_id = ?
			AND sh.host = ?',
			array($provider_id, $host));

		cacti_log(sprintf('NOTE: Stream purged %d latest values that sender %s stopped sending', $deleted, stream_log_safe($host)), false, 'STREAM');
	}

	return $deleted;
}

/**
 * Removes the rows senders leave behind once they stop reporting, a few
 * thousand at a time: stream_hosts rows of senders silent for longer than
 * the age, links to Devices that were deleted, links of ambiguous senders
 * that are gone, and detected classes no longer received.  Links made by
 * hand or by a rule to Devices that exist, and detached senders, are kept.
 *
 * @param int|null $age   Seconds, a week by default, the longest Keep Latest
 *                        Metric Values choice.
 * @param int      $chunk Rows per statement.
 *
 * @return array The number of hosts, links and classes removed.
 */
function stream_prune_senders(?int $age = null, int $chunk = 5000): array {
	$age     = $age ?? 604800;
	$removed = array('hosts' => 0, 'links' => 0, 'classes' => 0);

	do {
		db_execute_prepared('DELETE FROM stream_hosts
			WHERE last_received < NOW() - INTERVAL ? SECOND
			LIMIT ' . max(1, $chunk),
			array($age));

		$rows              = (int) db_affected_rows();
		$removed['hosts'] += $rows;
	} while ($rows >= $chunk);

	db_execute('DELETE l
		FROM stream_host_links AS l
		LEFT JOIN host AS h
		ON h.id = l.host_id
		WHERE l.host_id > 0
		AND h.id IS NULL');

	$removed['links'] += (int) db_affected_rows();

	db_execute_prepared('DELETE l
		FROM stream_host_links AS l
		LEFT JOIN stream_hosts AS sh
		ON sh.host = l.host
		WHERE l.source = "ambiguous"
		AND sh.host IS NULL
		AND l.created < NOW() - INTERVAL ? SECOND',
		array($age));

	$removed['links'] += (int) db_affected_rows();

	db_execute_prepared('DELETE FROM stream_classes_detected
		WHERE last_observed < NOW() - INTERVAL ? SECOND',
		array($age));

	$removed['classes'] = (int) db_affected_rows();

	return $removed;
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

			// A database server's agent sends its host metrics and the mysql input together
			foreach (array_merge(array((string) $s['class']), $classes) as $class) {
				if ((string) $class === 'mysql' || strpos((string) $class, 'mysql_') === 0) {
					return 'telegraf_mysql';
				}
			}

			return 'telegraf_linux';
		case 'otlp':
			return 'otlp_host';
		case 'openconfig_gnmi':
			return 'openconfig_gnmi';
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
	return (string) stream_cache_get('provider', (string) $provider_id, 600, function () use ($provider_id) {
		return (string) db_fetch_cell_prepared('SELECT provider
			FROM stream_providers
			WHERE id = ?',
			array($provider_id));
	});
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

	// Only a sender whose values were just stored may keep a Device up
	if (!isset(stream_accepted_senders()[(int) $provider_id . '|' . $host])) {
		return true;
	}

	// Once a minute per sender, however many workers receive it
	if (!stream_cache_once('status', $provider_id . '|' . $host, 60)) {
		return true;
	}

	// Without APCu each HTTP request is a new process, so the sender's summary row is the shared marker
	if (!stream_cache_shared()) {
		$age = db_fetch_cell_prepared('SELECT TIMESTAMPDIFF(SECOND, last_received, NOW())
			FROM stream_hosts
			WHERE provider_id = ?
			AND host = ?',
			array($provider_id, $host));

		if ($age !== '' && $age !== null && $age !== false) {
			if ((int) $age < 60) {
				// Look again when the row turns a minute old, not a minute from now
				stream_cache_set('status', $provider_id . '|' . $host, true, max(1, 60 - (int) $age));

				return true;
			}

			// Of the workers that found it a minute old, only the one whose update claims it counts
			db_execute_prepared('UPDATE stream_hosts
				SET last_received = NOW()
				WHERE provider_id = ?
				AND host = ?
				AND last_received <= NOW() - INTERVAL 60 SECOND',
				array($provider_id, $host));

			if (!db_affected_rows()) {
				return true;
			}
		}
	}

	$tag_names = stream_rule_tag_names(stream_device_rules());

	$metrics = db_fetch_row_prepared('SELECT provider_id, host,
		MAX(receiver_id) AS receiver_id,
		MAX(host_id) AS host_id,
		COUNT(*) AS records,
		COUNT(DISTINCT class) AS classes,
		COUNT(DISTINCT field) AS metrics,
		MAX(last_observed) AS last_observed
		FROM stream_metrics_last
		WHERE host = ?
		AND provider_id = ?
		GROUP BY provider_id, host',
		array($host, $provider_id));

	if (cacti_sizeof($metrics)) {
		// The tags the batch just stored, merged over its values; a batch without tags keeps those stored before
		$sender_tags = stream_sender_tags()[(int) $provider_id . '|' . $host] ?? array();
		$tags        = array();

		foreach ($tag_names as $tag) {
			if ($tag != '' && array_key_exists($tag, $sender_tags)) {
				$tags[] = $tag;
			}
		}

		// GROUP_CONCAT stops at group_concat_max_len, 1024 bytes by default, which a sender with many classes passes
		$class_list = array_column(db_fetch_assoc_prepared('SELECT DISTINCT class
			FROM stream_metrics_last
			WHERE host = ?
			AND provider_id = ?
			ORDER BY class',
			array($host, $provider_id)) ?: array(), 'class');

		$tag_data    = cacti_sizeof($tags) ? json_encode($tags) : '';
		$tag_json    = cacti_sizeof($sender_tags) ? stream_bounded_tags((string) json_encode($sender_tags)) : '';
		$class_names = stream_bounded_class_names($class_list);
		$stored      = stream_hosts_tags_stored();

		// A Device's Site and Location follow the tags they are read from, as a sender is moved or retagged
		$refresh = false;

		if ($stored && cacti_sizeof($sender_tags)) {
			$before = json_decode((string) db_fetch_cell_prepared('SELECT tags
				FROM stream_hosts
				WHERE provider_id = ?
				AND host = ?',
				array($provider_id, $host)), true);
			$before = is_array($before) ? $before : array();

			// Batches carry different tags, so the latest are merged over those kept before
			$merged   = $sender_tags + $before;
			$tag_json = stream_bounded_tags((string) json_encode($merged));

			$refresh = (int) $metrics['host_id'] > 0
				&& read_config_option('stream_host_automation') == 'on'
				&& stream_rule_tags_changed($before, $sender_tags, $tag_names);

			$sender_tags = $merged;
		}

		db_execute_prepared('INSERT INTO stream_hosts
			(provider_id, receiver_id, poller_id, host, host_id, host_tags, records, classes, metrics, class_names, last_observed, last_received, address' . ($stored ? ', tags' : '') . ')
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?' . ($stored ? ', ?' : '') . ')
			ON DUPLICATE KEY UPDATE
				receiver_id = VALUES(receiver_id),
				poller_id = VALUES(poller_id),
				host_id = VALUES(host_id),
				host_tags = IF(VALUES(host_tags) != "" OR ' . ($tag_json !== '' ? '1' : '0') . ', VALUES(host_tags), host_tags),
				records = VALUES(records),
				classes = VALUES(classes),
				metrics = VALUES(metrics),
				class_names = VALUES(class_names),
				last_observed = VALUES(last_observed),
				last_received = VALUES(last_received),
				address = IF(VALUES(address) != "", VALUES(address), address)' . ($stored ? ',
				tags = IF(VALUES(tags) != "", VALUES(tags), tags)' : ''),
			array_merge(array(
				$metrics['provider_id'],
				$metrics['receiver_id'],
				$config['poller_id'],
				$metrics['host'],
				$metrics['host_id'],
				substr($tag_data, 0, 255),
				$metrics['records'],
				$metrics['classes'],
				$metrics['metrics'],
				$class_names,
				$metrics['last_observed'],
				stream_sender_address()
			), $stored ? array($tag_json) : array())
		);

		if ($refresh) {
			stream_rule_refresh_device((int) $metrics['host_id'], array(
				'host'        => (string) $host,
				'address'     => stream_sender_address(),
				'provider_id' => (int) $provider_id,
				'provider'    => stream_provider_name((int) $provider_id),
				'tags'        => $sender_tags,
			));
		}
	}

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
	return stream_cache_get('receiver', $provider . '|' . $poller_id, 60, function () use ($provider, $poller_id) {
		return stream_http_receiver_row($provider, $poller_id);
	});
}

/**
 * Reads the enabled HTTP/HTTPS receiver of a provider on a data collector.
 * See stream_http_receiver(), which caches it for a minute.
 *
 * @param string $provider  The provider name.
 * @param int    $poller_id The data collector.
 *
 * @return array The receiver row, or an empty array.
 */
function stream_http_receiver_row(string $provider, int $poller_id): array {
	$receiver = db_fetch_row_prepared('SELECT sr.id, sr.provider_id, sr.auth_method, sr.token, sr.username, sr.password, sr.allowed_hosts, sr.allowed_networks, sp.method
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

	// No receiver stays an empty array, so the request is answered 404 rather than 401
	return is_array($receiver) && cacti_sizeof($receiver) ? stream_receiver_hash_secrets($receiver) : array();
}

/**
 * The stored form of an HTTP/HTTPS receiver's API Key or password.  These
 * only need to be checked, never sent on, so only their SHA-256 hash is
 * kept.  MQTT and AMQP receivers log in to their broker with theirs, so
 * those stay as entered.
 *
 * @param string $secret The secret, or its stored form.
 *
 * @return string 'sha256:' and the hash, or '' for no secret.
 */
function stream_secret_hash(string $secret): string {
	if ($secret === '' || stream_secret_is_hashed($secret)) {
		return $secret;
	}

	return 'sha256:' . hash('sha256', $secret);
}

/**
 * Tells whether a stored secret is a hash from stream_secret_hash().
 *
 * @param string $stored The stored secret.
 *
 * @return bool True for a hash.
 */
function stream_secret_is_hashed(string $stored): bool {
	return preg_match('/^sha256:[0-9a-f]{64}$/', $stored) === 1;
}

/**
 * Compares a presented secret with a stored one, hashed or not, in constant
 * time.
 *
 * @param string $stored    The stored secret.
 * @param string $presented The secret the sender presented.
 *
 * @return bool True when they match.
 */
function stream_secret_matches(string $stored, string $presented): bool {
	if (stream_secret_is_hashed($stored)) {
		// Always hash what was presented, so presenting the stored hash itself never matches
		return hash_equals($stored, 'sha256:' . hash('sha256', $presented));
	}

	return hash_equals($stored, $presented);
}

/**
 * Hashes a receiver's API Key and password, so the copy kept in the shared
 * APCu cache holds no cleartext secret even before an upgrade hashed them.
 *
 * @param array $receiver The receiver row.
 *
 * @return array The receiver.
 */
function stream_receiver_hash_secrets(array $receiver): array {
	foreach (array('token', 'password') as $field) {
		$receiver[$field] = stream_secret_hash((string) ($receiver[$field] ?? ''));
	}

	return $receiver;
}

/**
 * Forgets the cached HTTP/HTTPS receivers and receiver policies, so a
 * disabled, deleted or changed receiver or provider takes effect at once
 * rather than when its cache entry expires.
 *
 * @param array $receiver_ids The receivers whose policies changed.
 * @param array $providers    Provider names to forget as well, such as those
 *                            of providers just deleted.
 *
 * @return void
 */
function stream_receiver_cache_forget(array $receiver_ids = array(), array $providers = array()): void {
	$providers = array_unique(array_merge($providers, array_column((array) db_fetch_assoc('SELECT DISTINCT provider FROM stream_providers'), 'provider')));
	$pollers   = array_column((array) db_fetch_assoc('SELECT id FROM poller'), 'id');

	foreach ($providers as $provider) {
		foreach ($pollers as $poller_id) {
			stream_cache_delete('receiver', $provider . '|' . $poller_id);
		}
	}

	foreach ($receiver_ids as $receiver_id) {
		stream_cache_delete('receiver_policy', (string) (int) $receiver_id);
	}
}

/**
 * Converts the stored secrets of a provider's receivers when the provider's
 * transport changes.  HTTP/HTTPS receivers keep only hashes, so their
 * cleartext secrets are hashed; a broker needs the secrets themselves, so
 * hashes it could never send are cleared and those receivers disabled until
 * their credentials are entered again.
 *
 * @param int    $provider_id The provider.
 * @param string $method      Its new transport: http, mqtt, amqp or udp.
 *
 * @return int The receivers disabled for want of their credentials.
 */
function stream_provider_secrets_convert(int $provider_id, string $method): int {
	$hashed = "'^sha256:[0-9a-f]{64}$'";

	if ($method == 'http') {
		db_execute_prepared("UPDATE stream_receivers
			SET token = IF(token != '' AND token NOT REGEXP $hashed, CONCAT('sha256:', SHA2(token, 256)), token),
			password = IF(password != '' AND password NOT REGEXP $hashed, CONCAT('sha256:', SHA2(password, 256)), password)
			WHERE provider_id = ?",
			array($provider_id));

		return 0;
	}

	$disabled = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_receivers
		WHERE provider_id = ?
		AND (token REGEXP $hashed OR password REGEXP $hashed)",
		array($provider_id));

	if ($disabled > 0) {
		db_execute_prepared("UPDATE stream_receivers
			SET enabled = '',
			token = IF(token REGEXP $hashed, '', token),
			password = IF(password REGEXP $hashed, '', password)
			WHERE provider_id = ?
			AND (token REGEXP $hashed OR password REGEXP $hashed)",
			array($provider_id));
	}

	return $disabled;
}

/**
 * Splits an allow-list of a receiver, separated by commas or white space.
 *
 * @param string $list The list.
 *
 * @return array Its non empty entries.
 */
function stream_list_split(string $list): array {
	return array_values(array_filter(array_map('trim', (array) preg_split('/[\s,]+/', $list)), function (string $entry): bool {
		return $entry !== '';
	}));
}

/**
 * Converts an address or network address to its binary form, treating an
 * IPv4-mapped IPv6 address as the IPv4 address it holds.
 *
 * @param string $address The address.
 *
 * @return string|false The packed address, or false when it is not one.
 */
function stream_address_pack(string $address) {
	$packed = @inet_pton($address);

	if ($packed !== false && strlen($packed) == 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		return substr($packed, 12);
	}

	return $packed;
}

/**
 * Tells whether an entry of an Allowed Networks list is an address or a
 * network in CIDR notation.
 *
 * @param string $network The entry.
 *
 * @return bool True when it is valid.
 */
function stream_network_valid(string $network): bool {
	$parts  = explode('/', $network, 2);
	$packed = stream_address_pack($parts[0]);

	if ($packed === false) {
		return false;
	}

	return !isset($parts[1]) || (ctype_digit($parts[1]) && (int) $parts[1] <= strlen($packed) * 8);
}

/**
 * Tells whether an address is in a receiver's Allowed Networks.  An empty
 * list allows every address.
 *
 * @param string $address  The sender's address.
 * @param string $networks The Allowed Networks: addresses and CIDR networks.
 *
 * @return bool True when the address is allowed.
 */
function stream_address_allowed(string $address, string $networks): bool {
	$list = stream_list_split($networks);

	if (!cacti_sizeof($list)) {
		return true;
	}

	$ip = stream_address_pack($address);

	if ($ip === false) {
		return false;
	}

	foreach ($list as $network) {
		if (!stream_network_valid($network)) {
			continue;
		}

		$parts = explode('/', $network, 2);
		$net   = stream_address_pack($parts[0]);

		if (strlen($net) !== strlen($ip)) {
			continue;
		}

		$bits  = isset($parts[1]) ? (int) $parts[1] : strlen($net) * 8;
		$bytes = intdiv($bits, 8);
		$rest  = $bits % 8;

		if (substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
			continue;
		}

		if ($rest > 0 && ((ord($ip[$bytes]) ^ ord($net[$bytes])) & (0xFF << (8 - $rest)) & 0xFF)) {
			continue;
		}

		return true;
	}

	return false;
}

/**
 * Tells whether a Device name is covered by a receiver's Allowed Devices,
 * shell wildcard patterns compared without regard to case.  An empty list
 * allows every name.
 *
 * @param string $host     The Device name the sender reports.
 * @param string $patterns The Allowed Devices.
 *
 * @return bool True when the name is allowed.
 */
function stream_host_allowed(string $host, string $patterns): bool {
	$list = stream_list_split($patterns);

	if (!cacti_sizeof($list)) {
		return true;
	}

	foreach ($list as $pattern) {
		if (fnmatch(strtolower($pattern), strtolower($host), FNM_NOESCAPE)) {
			return true;
		}
	}

	return false;
}

/**
 * Tells whether a receiver's Allowed Devices cover a Device name.  Parsers
 * check it before anything that looks the name up or changes stored data,
 * as well as when the values are stored.
 *
 * @param int    $receiver_id The receiver, or 0 to allow every name.
 * @param string $host        The Device name the sender reports.
 *
 * @return bool True when the name is allowed.
 */
function stream_receiver_host_allowed(int $receiver_id, string $host): bool {
	if ($receiver_id <= 0) {
		return true;
	}

	return stream_host_allowed($host, (string) (stream_receiver_policy($receiver_id)['allowed_hosts'] ?? ''));
}

/**
 * Looks up the Device of a sender only when the receiver allows the name, so
 * a refused name never triggers a host lookup, including DNS.
 *
 * @param int    $receiver_id The receiver.
 * @param string $host        The Device name the sender reports.
 *
 * @return int The Device, or 0 for none or a refused name.
 */
function stream_receiver_lookup_host_id(int $receiver_id, string $host): int {
	return stream_receiver_host_allowed($receiver_id, $host) ? stream_lookup_host_id($host) : 0;
}

/**
 * The Allowed Devices and Allowed Networks of a receiver, cached for a
 * minute.
 *
 * @param int $receiver_id The receiver.
 *
 * @return array allowed_hosts and allowed_networks, or an empty array.
 */
function stream_receiver_policy(int $receiver_id): array {
	if ($receiver_id <= 0) {
		return array();
	}

	return stream_cache_get('receiver_policy', (string) $receiver_id, 60, function () use ($receiver_id) {
		$policy = db_fetch_row_prepared('SELECT allowed_hosts, allowed_networks
			FROM stream_receivers
			WHERE id = ?',
			array($receiver_id));

		return is_array($policy) ? $policy : array();
	});
}

/**
 * Drops the values of Device names a receiver's Allowed Devices do not
 * cover, and every value when the sender's address is outside its Allowed
 * Networks.  Only HTTP/HTTPS and UDP know the sender's address; over MQTT
 * and AMQP it is the broker, so Allowed Networks do not apply there.
 *
 * @param array  $saves   The normalized values, each with its receiver_id.
 * @param string $address The sender's address, or '' when unknown.
 *
 * @return array The values that may be stored.
 */
function stream_receiver_policy_filter(array $saves, string $address): array {
	$policies = array();
	$kept     = array();
	$refused  = array();

	foreach ($saves as $s) {
		$receiver_id = (int) ($s['receiver_id'] ?? 0);

		if (!isset($policies[$receiver_id])) {
			$policies[$receiver_id] = stream_receiver_policy($receiver_id);
		}

		$policy = $policies[$receiver_id];

		$allowed = stream_host_allowed((string) $s['host'], (string) ($policy['allowed_hosts'] ?? ''))
			&& ($address === '' || stream_address_allowed($address, (string) ($policy['allowed_networks'] ?? '')));

		if ($allowed) {
			$kept[] = $s;
		} else {
			$refused[$receiver_id][(string) $s['host']] = true;
		}

	}

	foreach ($refused as $receiver_id => $hosts) {
		if (stream_notify('stream_refused', $receiver_id)) {
			cacti_log(sprintf('WARNING: Stream Receiver %d dropped the values of %d Device names from %s that its Allowed Devices or Allowed Networks do not cover, such as %s', $receiver_id, cacti_sizeof($hosts), $address !== '' ? $address : 'its broker', stream_log_safe((string) key($hosts))), false, 'STREAM');
		}
	}

	return $kept;
}

/**
 * The senders whose values the latest batch stored after the receiver
 * policy, as provider id and sender joined by '|'.  The parsers refresh
 * Device status right after storing a batch, and only for these, so a
 * refused sender, or one whose message held no values, never keeps a Device
 * up.  Only the latest batch is kept, so memory stays bounded.
 *
 * @param array|null $keys The senders of a new batch, or null to read them.
 *
 * @return array Sender => true.
 */
function stream_accepted_senders(?array $keys = null): array {
	static $accepted = array();

	if ($keys !== null) {
		$accepted = array_fill_keys($keys, true);
	}

	return $accepted;
}

/**
 * The tags each sender of the latest batch reported, merged over its
 * values: a value's own tags, such as a CPU or disk name, and the tags every
 * value carries, such as site or location.  Only the latest batch is kept,
 * so memory stays bounded.
 *
 * @param array|null $saves The values of a new batch, or null to read them.
 *
 * @return array Provider id and sender joined by '|' => tags.
 */
function stream_sender_tags(?array $saves = null): array {
	static $senders = array();

	if ($saves !== null) {
		$senders = array();
		$seen    = array();

		foreach ($saves as $s) {
			$key  = (int) ($s['provider_id'] ?? 0) . '|' . ($s['host'] ?? '');
			$json = (string) ($s['tags'] ?? '');

			// Values of one sender mostly repeat the same tags, which are decoded once
			if ($json === '' || isset($seen[$key][$json])) {
				continue;
			}

			$seen[$key][$json] = true;
			$tags              = json_decode($json, true);

			if (is_array($tags)) {
				$senders[$key] = $senders[$key] ?? array();
				$senders[$key] += $tags;
			}
		}
	}

	return $senders;
}

/**
 * Whether stream_hosts keeps each sender's tags, which installs have once
 * their upgrade ran.  Cached for an hour.
 *
 * @return bool True when the column exists.
 */
function stream_hosts_tags_stored(): bool {
	return (bool) stream_cache_get('schema', 'hosts_tags', 3600, function () {
		return db_column_exists('stream_hosts', 'tags');
	});
}

/**
 * The SQL of a sender's tags for Device Rules: those stream_hosts keeps,
 * else, for a sender stream_hosts_tags_backfill() has not reached yet, its
 * newest latest value's.  A sender known to have no tags keeps '', so it is
 * not searched for them again.
 *
 * @param string $alias The stream_hosts alias.
 *
 * @return string The SQL expression.
 */
function stream_sender_tags_sql(string $alias = 'sh'): string {
	$newest = "(SELECT sml.tags
		FROM stream_metrics_last AS sml
		WHERE sml.host = $alias.host
		AND sml.provider_id = $alias.provider_id
		AND sml.tags != ''
		ORDER BY sml.last_observed DESC
		LIMIT 1)";

	return stream_hosts_tags_stored() ? "IFNULL($alias.tags, $newest)" : $newest;
}

/**
 * Stores the tags of the senders stream_hosts has none for yet, those that
 * have not reported since the upgrade, from their newest latest value, or ''
 * when they have none.  Only those senders are searched, once.
 *
 * @return int The senders updated.
 */
function stream_hosts_tags_backfill(): int {
	if (!stream_hosts_tags_stored()) {
		return 0;
	}

	db_execute("UPDATE stream_hosts AS sh
		SET sh.tags = IFNULL((SELECT sml.tags
			FROM stream_metrics_last AS sml
			WHERE sml.host = sh.host
			AND sml.provider_id = sh.provider_id
			AND sml.tags != ''
			ORDER BY sml.last_observed DESC
			LIMIT 1), '')
		WHERE sh.tags IS NULL");

	return (int) db_affected_rows();
}

/**
 * Makes text a sender chose safe to log: no control characters, which could
 * forge log lines, and at most $length characters.
 *
 * @param string $text   The text.
 * @param int    $length The longest text kept.
 *
 * @return string The text.
 */
function stream_log_safe(string $text, int $length = 100): string {
	return substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text), 0, $length);
}

/**
 * Tells whether a broker address is this server, where credentials never
 * cross the network.
 *
 * @param string $server The broker's host name or address.
 *
 * @return bool True for localhost or a loopback address.
 */
function stream_server_is_local(string $server): bool {
	$server = strtolower(trim($server, " \t[]"));

	if ($server === '' || $server === 'localhost' || $server === '::1') {
		return true;
	}

	return filter_var($server, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strncmp($server, '127.', 4) === 0;
}

/**
 * Resolves a sender's name to an address.  Names a sender chose that are not
 * valid host names are never looked up in DNS.
 *
 * @param string $host The name or address.
 *
 * @return string The address, or the name when it does not resolve.
 */
function stream_resolve_host(string $host): string {
	if (!stream_resolvable($host) || stream_resolve_waits($host)) {
		return $host;
	}

	return (string) stream_cache_get('address', $host, 300, function () use ($host) {
		$start   = hrtime(true);
		$address = gethostbyname($host);

		stream_resolve_exhausted((hrtime(true) - $start) / 1e9);

		return $address;
	});
}

/**
 * Tells whether a sender's name is one to look up in DNS.
 *
 * @param string $host The name or address.
 *
 * @return bool False for an address and for what is no valid host name.
 */
function stream_resolvable(string $host): bool {
	return !filter_var($host, FILTER_VALIDATE_IP) && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
}

/**
 * Tells whether a name is still to be looked up in DNS, but not now, as
 * lookups took too long.
 *
 * @param string $host The name or address.
 *
 * @return bool True when its address is unknown until a later request.
 */
function stream_resolve_waits(string $host): bool {
	if (!stream_resolve_exhausted() || !stream_resolvable($host)) {
		return false;
	}

	stream_cache_fetch('address', $host, $found);

	return !$found;
}

/**
 * Tells whether DNS lookups took STREAM_RESOLVE_SECONDS within the last
 * minute.  A batch waits for the lookup of each new name in it, so until the
 * minute is over names are no longer looked up.
 *
 * @param float $seconds How long another lookup took.
 *
 * @return bool True when names are not looked up for now.
 */
function stream_resolve_exhausted(float $seconds = 0): bool {
	static $since = 0, $spent = 0;

	if (time() - $since >= 60) {
		$since = time();
		$spent = 0;
	}

	$spent += $seconds;

	return $spent >= STREAM_RESOLVE_SECONDS;
}

/**
 * How many Devices one request or message may make Device Automation
 * create.  Creating a Device takes tens of milliseconds, and the sender waits.
 *
 * @return int The Stream setting Maximum New Devices per Request, its default when it is not a positive number.
 */
function stream_new_devices_per_batch(): int {
	$limit = (int) read_config_option('stream_new_devices_per_request');

	return $limit > 0 ? $limit : STREAM_NEW_DEVICES_PER_REQUEST;
}

/**
 * Takes one of the Stream setting Maximum New Devices per Hour, which caps
 * how many Devices senders can make Device Automation create.  The check
 * and the count are made under one lock shared by every worker and
 * receiver, so concurrent creations cannot exceed the maximum.  A slot is
 * taken before the Device is created, so a failed creation still counts.
 *
 * @return bool True when a Device may be created; 0 means no limit.
 */
function stream_device_creation_reserve(): bool {
	$limit = (int) read_config_option('stream_max_new_devices', true);

	if ($limit <= 0) {
		return true;
	}

	if (!stream_lock('device_quota', 'cacti_stream_device_quota', 10, 60)) {
		return false;
	}

	$minute  = intdiv(time(), 60);
	$buckets = stream_device_creation_buckets($minute);
	$created = (int) array_sum($buckets);

	if ($created < $limit) {
		$buckets[$minute] = ($buckets[$minute] ?? 0) + 1;

		set_config_option('stream_device_creations', (string) json_encode($buckets));
	}

	stream_unlock('cacti_stream_device_quota');

	if ($created < $limit) {
		return true;
	}

	if (stream_notify('stream_device_limit')) {
		cacti_log(sprintf('WARNING: Stream Device Automation created %d Devices in the last hour, the Maximum New Devices per Hour.  New senders wait until the hour has passed.', $created), false, 'STREAM');
	}

	return false;
}

/**
 * The Devices Device Automation created in each of the last 60 minutes.
 * One count per minute keeps the setting small whatever the maximum is,
 * well inside the 4096 characters Cacti allows a setting.
 *
 * @param int $minute The current minute, Unix time divided by 60.
 *
 * @return array Minute => Devices created.
 */
function stream_device_creation_buckets(int $minute): array {
	$stored  = json_decode((string) read_config_option('stream_device_creations', true), true);
	$buckets = array();

	foreach (is_array($stored) ? $stored : array() as $at => $count) {
		if ((int) $at > $minute - 60 && (int) $at <= $minute) {
			$buckets[(int) $at] = (int) $count;
		}
	}

	return $buckets;
}

/**
 * Returns the bearer token of the current HTTP request.  Web servers expose
 * the Authorization header differently, so every known location is checked.
 *
 * @return string The token, or '' when the request has no bearer token.
 */
function stream_request_bearer_token(): string {
	if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', stream_request_authorization(), $matches)) {
		return $matches[1];
	}

	return '';
}

/**
 * Returns the Authorization header of the current HTTP request, from
 * wherever the web server put it.
 *
 * @return string The header value, or '' when the request has none.
 */
function stream_request_authorization(): string {
	$header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');

	if ($header === '' && function_exists('getallheaders')) {
		foreach (getallheaders() as $name => $value) {
			if (strcasecmp($name, 'Authorization') === 0) {
				$header = $value;

				break;
			}
		}
	}

	return (string) $header;
}

/**
 * Returns the HTTP Basic user name and password of the current request.
 * PHP fills PHP_AUTH_USER/PHP_AUTH_PW under mod_php; other servers only pass
 * the Authorization header on.
 *
 * @return array The user name and password, or an empty array when the
 *               request has no Basic credentials.
 */
function stream_request_basic_credentials(): array {
	if (isset($_SERVER['PHP_AUTH_USER'])) {
		return array((string) $_SERVER['PHP_AUTH_USER'], (string) ($_SERVER['PHP_AUTH_PW'] ?? ''));
	}

	if (preg_match('/^\s*Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', stream_request_authorization(), $matches)) {
		$decoded = base64_decode($matches[1], true);

		if ($decoded !== false && strpos($decoded, ':') !== false) {
			return explode(':', $decoded, 2);
		}
	}

	return array();
}

/**
 * The Authentication Methods a receiver can use over each transport.  HTTP
 * and HTTPS senders can present an API Key as a bearer token or HTTP Basic
 * credentials; MQTT brokers take a token or API key in the login fields (see
 * stream_mqtt_credentials()) and may allow anonymous clients; AMQP always
 * logs in to its broker; a UDP sender cannot authenticate at all.
 *
 * @param string $method The provider's method: http, mqtt, amqp or udp.
 *
 * @return array The Authentication Methods, the transport's default first.
 */
function stream_receiver_auth_methods(string $method): array {
	switch ($method) {
		case 'http':
			return array('token', 'userpass', 'none');
		case 'mqtt':
			return array('userpass', 'token', 'none');
		case 'amqp':
			return array('userpass');
		default:
			return array('none');
	}
}

/**
 * The display names of the receiver Authentication Methods.
 *
 * @return array Authentication Method => display name.
 */
function stream_receiver_auth_labels(): array {
	return array(
		'none'     => __('None', 'stream'),
		'token'    => __('API Key', 'stream'),
		'userpass' => __('User Name and Password', 'stream'),
	);
}

/**
 * The Authentication Method a receiver uses.  Receivers saved before it
 * could be chosen have none stored and keep their transport's default: an
 * API Key over HTTP/HTTPS and broker credentials over MQTT and AMQP.
 *
 * @param array $receiver The receiver, with its provider's method.
 *
 * @return string none, token or userpass.
 */
function stream_receiver_auth_method(array $receiver): string {
	$auth = (string) ($receiver['auth_method'] ?? '');

	if ($auth !== '') {
		return $auth;
	}

	return stream_receiver_auth_methods((string) ($receiver['method'] ?? ''))[0];
}

/**
 * The user name and password an MQTT receiver logs in to its broker with.
 * MQTT 3.1.1, the only version php-mqtt/client speaks, has no token field,
 * so brokers take a token or API key in the login fields: with a User Name,
 * the API Key is sent as the password (EMQX JWT authentication, Mosquitto
 * JWT plugins); without one, the API Key is the user name and no password
 * is sent (flespi).  MQTT does not allow a password without a user name.
 *
 * @param array $receiver The receiver, with its auth_method, username,
 *                        password and token.
 *
 * @return array The user name and password, each null when not sent.
 */
function stream_mqtt_credentials(array $receiver): array {
	$username = (string) ($receiver['username'] ?? '');

	switch (stream_receiver_auth_method($receiver + array('method' => 'mqtt'))) {
		case 'userpass':
			return array($username !== '' ? $username : null, $username !== '' ? (string) ($receiver['password'] ?? '') : null);
		case 'token':
			$token = (string) ($receiver['token'] ?? '');

			if ($username !== '') {
				return array($username, $token);
			}

			return array($token !== '' ? $token : null, null);
	}

	return array(null, null);
}

/**
 * The characters an API Key may hold.  HTTP/HTTPS senders present it as an
 * RFC 6750 bearer token; MQTT brokers may issue any printable text.
 *
 * @param string $method The provider's method.
 *
 * @return string The validation regex, without delimiters.
 */
function stream_receiver_token_pattern(string $method): string {
	// form_input_validate() adds no modifiers, so "\z" rather than "$" keeps out a trailing newline
	return $method == 'http' ? '^[A-Za-z0-9._~+\/=-]*\z' : '^[\x20-\x7E]*\z';
}

/**
 * Determines whether the current request may post to an HTTP/HTTPS receiver
 * by the receiver's Authentication Method: the API Key as a bearer token,
 * the User Name and Password as HTTP Basic credentials, or nothing at all.
 * A receiver whose API Key or credentials are not set accepts nothing.
 *
 * @param array $receiver The receiver row from stream_http_receiver().
 *
 * @return bool True when the request is authorized.
 */
function stream_http_request_authorized(array $receiver): bool {
	switch (stream_receiver_auth_method($receiver + array('method' => 'http'))) {
		case 'none':
			return true;
		case 'userpass':
			$username = (string) ($receiver['username'] ?? '');
			$password = (string) ($receiver['password'] ?? '');

			if ($username === '' || $password === '') {
				return false;
			}

			$credentials = stream_request_basic_credentials();

			if (!cacti_sizeof($credentials)) {
				return false;
			}

			// Compare both, so the time taken does not tell which one was wrong
			$user_ok = hash_equals($username, (string) $credentials[0]);
			$pass_ok = stream_secret_matches($password, (string) $credentials[1]);

			return $user_ok && $pass_ok;
		case 'token':
			$token = (string) ($receiver['token'] ?? '');

			if ($token === '') {
				return false;
			}

			return stream_secret_matches($token, stream_request_bearer_token());
	}

	return false;
}

/**
 * Tells why a receiver may not accept data.  Its Authentication Method must
 * be one its transport supports, an API Key receiver needs its key, and a
 * User Name and Password receiver needs both, other than the well known
 * guest/guest.  A receiver set to None accepts data from any sender that can
 * reach it, which is the administrator's choice; a UDP statsd receiver can
 * only use None and is created disabled and listening on 127.0.0.1 only.
 *
 * @param array $receiver The receiver with its provider's method, its
 *                        auth_method, token, username and password.
 *
 * @return string Why it may not accept data, or '' when it may.
 */
function stream_receiver_auth_problem(array $receiver): string {
	$method = (string) ($receiver['method'] ?? '');
	$auth   = stream_receiver_auth_method($receiver);

	if ($method !== '' && !in_array($auth, stream_receiver_auth_methods($method), true)) {
		return __('A %s receiver cannot use the %s Authentication Method.', strtoupper($method), stream_receiver_auth_labels()[$auth] ?? $auth, 'stream');
	}

	switch ($auth) {
		case 'token':
			// gNMI Gateways present Data Streams > API Keys, so their receiver needs no key of its own
			if ((string) ($receiver['token'] ?? '') === '' && ($receiver['provider'] ?? '') !== 'openconfig_gnmi') {
				return __('A receiver using an API Key needs the API Key before it accepts data.', 'stream');
			}

			break;
		case 'userpass':
			$username = (string) ($receiver['username'] ?? '');
			$password = (string) ($receiver['password'] ?? '');

			if ($username === '' || $password === '') {
				return __('A receiver using a User Name and Password needs both before it accepts data.', 'stream');
			}

			if ($username === 'guest' && stream_secret_matches($password, 'guest')) {
				return __('A receiver may not use the default guest/guest credentials.', 'stream');
			}

			break;
	}

	return '';
}

/**
 * Draws a credential input that never holds the stored value.  To its right
 * it tells whether a value is stored and, when one is, offers to clear it;
 * stream_form_secret() reads the field back, keeping the stored value when
 * the field is left blank.
 *
 * @param string $name       The field name.
 * @param bool   $stored     Whether a value is stored.
 * @param int    $max_length The longest value accepted.
 * @param int    $size       The input's width in characters.
 *
 * @return string The field's HTML.
 */
function stream_secret_field_html(string $name, bool $stored, int $max_length, int $size): string {
	$class = 'ui-state-default ui-corner-all';

	if (!empty($_SESSION['sess_error_fields'][$name])) {
		$class .= ' txtErrorTextBox';

		unset($_SESSION['sess_error_fields'][$name]);
	}

	// A value typed before a failed save is not drawn back into the page either
	unset($_SESSION['sess_field_values'][$name], $_SESSION['sess_field_values'][$name . '_clear']);

	$html = "<input type='password' autocomplete='new-password' class='$class' id='$name' name='$name' size='$size' maxlength='$max_length' value=''" . ($stored ? " placeholder='********'" : '') . '>';

	if ($stored) {
		$html .= " <span class='streamSecretState' id='{$name}_state'><i class='fa fa-check-circle deviceUp'></i> " . __('Set', 'stream') . '</span>';
		$html .= " <span class='nowrap'><label class='checkboxSwitch' title='" . __esc('Clear the stored value', 'stream') . "'><input class='formCheckbox' type='checkbox' id='{$name}_clear' name='{$name}_clear' aria-checked='false'><span class='checkboxSlider checkboxRound'></span></label>";
		$html .= "<label class='checkboxLabel' for='{$name}_clear'>" . __('Clear', 'stream') . '</label></span>';
	} else {
		$html .= " <span class='streamSecretState' id='{$name}_state'><i class='fa fa-times-circle deviceDown'></i> " . __('Not Set', 'stream') . '</span>';
	}

	return $html;
}

/**
 * The value to save for a password field drawn with 'secret' set, which
 * never holds the stored value: a typed value replaces it, a blank field
 * keeps it, and the field's clear checkbox blanks it.
 *
 * @param string $field  The field name.
 * @param string $stored The stored value.
 *
 * @return string The value to save.
 */
function stream_form_secret(string $field, string $stored): string {
	if (function_exists('form_secret_value')) {
		return form_secret_value($field, $stored);
	}

	$submitted = (string) get_nfilter_request_var($field);

	if ($submitted !== '') {
		return $submitted;
	}

	return isset_request_var($field . '_clear') ? '' : $stored;
}

/**
 * The enabled MQTT, UDP and AMQP receivers of a Data Collector that the
 * receiver service runs.  A receiver without the credentials it needs is
 * left out, and its children are stopped, with the reason logged once an hour.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return array|false The receivers, with their provider's method, or false
 *                     when they could not be read.
 */
function stream_daemon_receivers(int $poller_id) {
	$streams = db_fetch_assoc_prepared('SELECT sr.*, sp.provider, sp.method
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		WHERE sr.enabled = "on"
		AND sp.enabled = "on"
		AND sp.method IN ("mqtt", "udp", "amqp")
		AND sr.poller_id = ?',
		array($poller_id));

	if ($streams === false) {
		return false;
	}

	$runnable = array();

	foreach ((array) $streams as $stream) {
		$problem = stream_receiver_auth_problem($stream);

		if ($problem !== '') {
			if (stream_notify('stream_receiver_auth', $stream['id'])) {
				cacti_log(sprintf('ERROR: Stream Receiver %d (%s) is not started.  %s  Set it under Data Streams > Receivers.', $stream['id'], $stream['name'], $problem), false, 'STREAM');
			}

			continue;
		}

		$runnable[] = $stream;
	}

	return $runnable;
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

			return stream_statsd_collect($statsd_states, $body, $routing_key !== '' ? $routing_key : 'amqp', '', time(), (int) $receiver['id']);
	}

	return 0;
}

/**
 * Handles one message of a long running receiver so that an error, such as
 * a parser meeting a malformed payload, skips that message instead of
 * stopping the receiver.  A retained MQTT message would otherwise stop it
 * again every time the service restarted it.
 *
 * @param int      $receiver_id The receiver.
 * @param string   $source      Where the message came from, for the log.
 * @param callable $work        Handles the message, returning a count.
 *
 * @return int The count, or 0 when the message failed.
 */
function stream_receiver_guard(int $receiver_id, string $source, callable $work): int {
	try {
		return (int) $work();
	} catch (Throwable $e) {
		if (stream_notify('stream_receiver_error', $receiver_id)) {
			cacti_log(sprintf('ERROR: Stream Receiver %d skipped a message from %s: %s: %s in %s line %d', $receiver_id, $source, get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine()), false, 'STREAM');
		}

		return 0;
	}
}

/**
 * The transports a provider can be received over: the HTTPS endpoint
 * parses Telegraf, collectd and StatsD, the UDP receiver only StatsD, the
 * AMQP receiver the three of them, and the IoT providers' native parsers
 * run only in the MQTT receiver.
 *
 * @param string $provider The provider name.
 *
 * @return array The methods: http, mqtt, udp and amqp.
 */
function stream_provider_methods(string $provider): array {
	switch ($provider) {
		case 'telegraf':
		case 'collectd':
			return array('http', 'mqtt', 'amqp');
		case 'otlp':
		case 'openconfig_gnmi':
			return array('http');
		case 'statsd':
			return array('http', 'mqtt', 'udp', 'amqp');
		case 'tasmota':
		case 'shelly':
		case 'zigbee2mqtt':
		case 'esphome':
		case 'sparkplug':
			return array('mqtt');
	}

	return array();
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
	$enabled = stream_cache_get('receiver_enabled', (string) $id, 60, function () use ($id) {
		return (int) db_fetch_cell_prepared('SELECT COUNT(*)
			FROM stream_providers AS sp
			INNER JOIN stream_receivers AS sr
			ON sr.provider_id = sp.id
			WHERE sr.id = ?
			AND sp.enabled = "on"
			AND sr.enabled = "on"',
			array($id));
	});

	if ($enabled && api_plugin_is_enabled('stream')) {
		return true;
	} else {
		return false;
	}
}


/**
 * Prints a table row saying that Device Automation is off, with a link to
 * its setting, so administrators know why senders do not become Devices.
 * Prints nothing while it is on.
 *
 * @param int $colspan The columns the row spans.
 *
 * @return void
 */
function stream_automation_notice(int $colspan = 1): void {
	global $config;

	if (read_config_option('stream_host_automation') == 'on') {
		return;
	}

	print "<tr class='even'><td colspan='" . $colspan . "'><span class='deviceDown'>" . __('Device Automation is off, so new senders do not become Devices and Device Rules are not used.', 'stream') . "</span> <a class='pic linkEditMain' href='" . html_escape($config['url_path'] . 'settings.php?tab=stream') . "'>" . __('Turn it on under Settings > Stream.', 'stream') . '</a></td></tr>';
}

/**
 * Explain the last authenticated OTLP batch without changing service status.
 *
 * @param string $summary The last batch recorded by this Receiver.
 *
 * @return string Localized text for the status tooltip.
 */
function stream_otlp_status_title(string $summary): string {
	$batch = json_decode($summary, true);

	if (empty($batch['time']) || !is_int($batch['time']) || !isset($batch['status'])) {
		return __('No OTLP batch recorded yet.', 'stream');
	}

	$time = gmdate('Y-m-d H:i:s', $batch['time']);

	if ($batch['status'] !== 200) {
		return sprintf(__('Last OTLP request at %1$s UTC returned HTTP %2$d.', 'stream'), $time, (int) $batch['status']);
	}

	$host        = (int) ($batch['host'] ?? 0);
	$unsupported = (int) ($batch['unsupported'] ?? 0);
	$invalid     = (int) ($batch['invalid'] ?? 0);
	$filtered    = (int) ($batch['filtered'] ?? 0);

	return sprintf(__('OTLP at %1$s UTC. Accepted %2$d, rejected %3$d. Host %4$d, unsupported %5$d, invalid %6$d, filtered %7$d.', 'stream'),
		$time, (int) ($batch['accepted'] ?? 0), $host + $unsupported + $invalid + $filtered, $host, $unsupported, $invalid, $filtered);
}

/**
 * Tells whether a Stream Receiver takes data now.  An HTTP/HTTPS receiver is
 * up while the web server is, but only the first enabled one of a provider
 * on a Data Collector receives its streams.  An MQTT, AMQP or UDP receiver
 * is a service process that registers itself in Cacti's process table and
 * beats once a minute.
 *
 * @param array $r         The receiver, with its provider's provider, method
 *                         and provider_enabled.
 * @param array $primary   The ids of the HTTP/HTTPS receivers that take
 *                         their provider's streams, as keys.
 * @param array $processes The receiver processes of every Data Collector,
 *                         which register on the main server, keyed by task
 *                         name, with pid, started and age (seconds since the
 *                         last heartbeat).
 *
 * @return array The label, the CSS class and the tooltip.
 */
function stream_receiver_status(array $r, array $primary, array $processes): array {
	if ($r['enabled'] != 'on') {
		return array(__('Disabled', 'stream'), 'deviceDisabled', '');
	}

	if (($r['provider_enabled'] ?? '') != 'on') {
		return array(__('Provider Disabled', 'stream'), 'deviceDisabled', __('Its Provider is disabled under Data Streams > Providers, so it takes no data.', 'stream'));
	}

	$problem = stream_receiver_auth_problem($r);

	if ($problem !== '') {
		return array(__('Blocked', 'stream'), 'deviceDown', $problem);
	}

	if ($r['method'] == 'http') {
		if (!isset($primary[$r['id']])) {
			return array(__('Standby', 'stream'), 'deviceRecovering', __('Another enabled HTTP/HTTPS Receiver of this provider on the same Data Collector has a lower id, and it takes the streams.', 'stream'));
		}

		if (($r['provider'] ?? '') === 'otlp') {
			return array(__('Up', 'stream'), 'deviceUp', stream_otlp_status_title($r['otlp_last_batch'] ?? ''));
		}

		return array(__('Up', 'stream'), 'deviceUp', __('The web server receives its streams, so it is up while the web server is.', 'stream'));
	}

	$process = $processes['child:' . $r['id']] ?? null;

	if ($process === null) {
		return array(__('Not Running', 'stream'), 'deviceDown', __('The receiver service has not started it, or it stopped.  Check the Cacti log and the receiver service.', 'stream'));
	}

	if ((int) $process['age'] > 180) {
		return array(__('Not Responding', 'stream'), 'deviceDown', __('Process %s has not reported for %s.', $process['pid'], stream_collector_duration((int) $process['age']), 'stream'));
	}

	return array(__('Running', 'stream'), 'deviceUp', __('Process %s, running since %s.', $process['pid'], $process['started'], 'stream'));
}

/**
 * Draws a status as Cacti's own device status pill (deviceStatus and a
 * device state class), so each theme draws it as it draws a Device's status.
 *
 * @param string $text  The label.
 * @param string $class deviceUp, deviceRecovering, deviceDown, deviceError,
 *                      deviceDisabled, deviceUnknown or empty.
 * @param string $title The tooltip.
 *
 * @return string The pill HTML.
 */
function stream_status_pill(string $text, string $class, string $title = ''): string {
	$states = array('deviceUp', 'deviceRecovering', 'deviceDown', 'deviceError', 'deviceDisabled', 'deviceUnknown');
	$state  = in_array($class, $states, true) ? $class : 'deviceUnknown';

	return '<span class="deviceStatus streamPill ' . $state . '"' . ($title != '' ? ' title="' . html_escape($title) . '"' : '') . '>' . html_escape($text) . '</span>';
}

/**
 * Prints the stylesheet of the status pills.  It is printed with the page,
 * as a page reached through Cacti's ajax navigation keeps the head it had.
 *
 * @return void
 */
function stream_status_styles(): void {
	print get_md5_include_css('plugins/stream/css/stream.css');
}

/**
 * Tells whether Device filters are drawn as Cacti's autocomplete dropdown,
 * as html_host_filter() decides: always on Cacti 1.3, and on 1.2 unless the
 * Classic theme, which has no select2, or the Autocomplete setting is off.
 *
 * @param string|null $version The Cacti version, CACTI_VERSION when null.
 *
 * @return bool True for the autocomplete dropdown.
 */
function stream_autocomplete_enabled(?string $version = null): bool {
	$version = $version ?? (defined('CACTI_VERSION') ? CACTI_VERSION : '1.3.0');

	if (version_compare($version, '1.3.0', '>=')) {
		return true;
	}

	return get_selected_theme() != 'classic' && read_config_option('autocomplete_enabled') !== '0';
}

/**
 * Prints a Device filter dropdown.  With autocomplete it is Cacti's select2
 * callback dropdown holding only the chosen value, which asks the page's
 * $action for the matches of what is typed; otherwise a dropdown of every
 * value $options returns.
 *
 * @param string    $id           The element id and request variable.
 * @param string    $action       The page action that prints the matches as JSON.
 * @param string    $selected     The chosen value, -1 for All.
 * @param string    $label        The label of the chosen value.
 * @param callable  $options      Returns value => label of every choice, only
 *                                called without autocomplete.
 * @param bool|null $autocomplete Whether to autocomplete, as
 *                                stream_autocomplete_enabled() decides when null.
 *
 * @return void
 */
function stream_device_filter(string $id, string $action, string $selected, string $label, callable $options, ?bool $autocomplete = null): void {
	if ($autocomplete ?? stream_autocomplete_enabled()) {
		print "<select id='" . html_escape($id) . "' name='" . html_escape($id) . "' class='select2-callback' data-action='" . html_escape($action) . "'>";
		print "<option value='" . html_escape($selected) . "' selected>" . html_escape($selected == '-1' ? __('All', 'stream') : $label) . '</option>';
		print '</select>';

		return;
	}

	print "<select id='" . html_escape($id) . "' name='" . html_escape($id) . "'>";
	print "<option value='-1'" . ($selected == '-1' ? ' selected' : '') . '>' . __('All', 'stream') . '</option>';

	foreach ($options() as $value => $text) {
		print "<option value='" . html_escape((string) $value) . "'" . ((string) $value === $selected ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select>';
}

/**
 * The text typed into an autocomplete dropdown, and how many matches it shows.
 *
 * @return array The search term and the row limit.
 */
function stream_autocomplete_term(): array {
	$term  = (string) get_filter_request_var('term', FILTER_CALLBACK, array('options' => 'sanitize_search_string'));
	$limit = (int) read_config_option('autocomplete_rows');

	return array($term, $limit > 0 ? $limit : 30);
}

/**
 * Prints, as the JSON Cacti's autocomplete dropdown reads, the sender
 * hostnames of a table that match the typed text, after All when nothing is
 * typed.  Labels are escaped, as Cacti's dropdown decodes them once.
 *
 * @param string $table stream_metrics_last or stream_hosts.
 *
 * @return void
 */
function stream_ajax_senders(string $table): void {
	$table = $table == 'stream_hosts' ? 'stream_hosts' : 'stream_metrics_last';

	list($term, $limit) = stream_autocomplete_term();

	$return = $term == '' ? array(array('label' => __('All', 'stream'), 'value' => __('All', 'stream'), 'id' => '-1')) : array();

	$hosts = db_fetch_assoc_prepared("SELECT DISTINCT host
		FROM $table
		WHERE host LIKE ?
		ORDER BY host
		LIMIT " . $limit,
		array('%' . $term . '%'));

	foreach (is_array($hosts) ? $hosts : array() as $host) {
		$return[] = array('label' => html_escape($host['host']), 'value' => html_escape($host['host']), 'id' => $host['host']);
	}

	print json_encode($return);
}

/**
 * Prints, as the JSON Cacti's autocomplete dropdown reads, the Devices the
 * user may see that match the typed text and $sql_where, as
 * get_allowed_ajax_hosts() does on Cacti 1.2.  Cacti 1.3's version returns
 * them instead of printing, so the plugin prints its own.
 *
 * @param string $sql_where   Conditions on host AS h.
 * @param bool   $include_all True to start with All when nothing is typed.
 *
 * @return void
 */
function stream_ajax_devices(string $sql_where, bool $include_all): void {
	list($term, $limit) = stream_autocomplete_term();

	if ($term != '') {
		$sql_where .= ($sql_where != '' ? ' AND ' : '') . '(h.hostname LIKE ' . db_qstr("%$term%") . ' OR h.description LIKE ' . db_qstr("%$term%") . ')';
	}

	$return = $term == '' && $include_all ? array(array('label' => __('All', 'stream'), 'value' => __('All', 'stream'), 'id' => '-1')) : array();

	$total_rows = -1;
	$hosts      = get_allowed_devices($sql_where, 'description', (string) $limit, $total_rows);

	foreach (is_array($hosts) ? $hosts : array() as $host) {
		$return[] = array('label' => html_escape(strip_domain($host['description'])), 'value' => html_escape($host['description']), 'id' => $host['id']);
	}

	print json_encode($return);
}

/**
 * Tells whether a list page request carries any of its filter, paging or
 * sorting variables, as opposed to opening the page.
 *
 * @param array $names The request variables.
 *
 * @return bool True when one of them is set.
 */
function stream_list_request_has(array $names): bool {
	foreach ($names as $name) {
		if (isset_request_var($name)) {
			return true;
		}
	}

	return false;
}