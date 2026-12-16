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
 * Native MQTT parsers for IoT devices: Tasmota, Shelly (Gen1 and Gen2+),
 * Zigbee2MQTT, ESPHome and Sparkplug B.  Every physical device becomes its
 * own Stream Device, named by its MQTT topic, friendly name, node or edge
 * node.  Classes and fields follow the catalogue documents in catalogue/;
 * see contrib/catalogue/telemetry_iot_sources.md for the wire formats.
 *
 * These devices send no timestamps, or the device's local time without a
 * time zone, so values are stored at the time they arrive.  Sparkplug B
 * metrics carry UTC timestamps, which are used.
 */

/** The longest class, class_index and field that stream_metrics_last stores. */
const STREAM_IOT_NAME_LENGTH = 191;

/*
 * The parsers remember discovery configs, Sparkplug births and aliases for
 * as long as a receiver runs.  Their keys are chosen by the publishers, so
 * each map keeps at most this many edge nodes or devices, and this many
 * entries each; the oldest make room.
 */
const STREAM_IOT_MAX_NODES   = 1000;
const STREAM_IOT_MAX_ENTRIES = 10000;

require_once(__DIR__ . '/cache.php');
require_once(__DIR__ . '/notifications.php');

/**
 * Turns an IoT value into a number: numbers as they are, booleans and the
 * usual on/off words as 1 or 0.
 *
 * @param mixed $value The value as received.
 *
 * @return string|null The number, or null when the value cannot be graphed.
 */
function stream_iot_value($value): ?string {
	if (is_string($value)) {
		$word = strtolower(trim($value));

		if (in_array($word, array('on', 'true', 'online', 'open', 'detected', 'wet', 'yes'), true)) {
			return '1';
		}

		if (in_array($word, array('off', 'false', 'offline', 'closed', 'clear', 'dry', 'no'), true)) {
			return '0';
		}
	}

	return stream_numeric_value($value);
}

/**
 * Builds the cache row of one IoT value.  Its type and scale come from the
 * catalogue unless the parser knows better.
 *
 * @param array  $base      provider_id, receiver_id, provider, host, class,
 *                          class_index, tags and date_observed.
 * @param string $catalogue The catalogue class of the field.
 * @param string $field     The field.
 * @param mixed  $value     The value as received.
 * @param array  $override  dstype and scale to use instead of the catalogue's.
 *
 * @return array|null The row, or null when the value cannot be graphed.
 */
function stream_iot_row(array $base, string $catalogue, string $field, $value, array $override = array()): ?array {
	$value = stream_iot_value($value);

	if ($value === null || $field === '') {
		return null;
	}

	$field = substr($field, 0, STREAM_IOT_NAME_LENGTH);
	$entry = stream_catalogue_field($base['provider'], $catalogue, $field);

	$row = $base;

	unset($row['provider']);

	$row['sequence']    = 0;
	$row['class_index'] = substr((string) $base['class_index'], 0, STREAM_IOT_NAME_LENGTH);
	$row['host_id']     = stream_receiver_lookup_host_id((int) ($base['receiver_id'] ?? 0), (string) $base['host']);
	$row['field']       = $field;
	$row['value']       = $value;
	$row['dstype']      = $override['dstype'] ?? strtolower($entry['type'] ?? 'gauge');
	$row['scale']       = $override['scale'] ?? ($entry['scale'] ?? 1);

	return $row;
}

/**
 * Flattens nested JSON objects into fields joined with _, as the catalogue
 * names them (aenergy.total becomes aenergy_total).  Lists are left out.
 *
 * @param array  $object The JSON object.
 * @param string $prefix The prefix of nested fields.
 *
 * @return array Field => scalar value.
 */
function stream_iot_flatten(array $object, string $prefix = ''): array {
	$fields = array();

	foreach ($object as $name => $value) {
		if (is_array($value)) {
			if (!array_is_list($value)) {
				$fields += stream_iot_flatten($value, $prefix . $name . '_');
			}
		} elseif ($value !== null) {
			$fields[$prefix . $name] = $value;
		}
	}

	return $fields;
}

/**
 * Stores the rows of one message and refreshes the summary of its devices.
 *
 * @param array $rows        The cache rows.
 * @param int   $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function stream_iot_store(array $rows, int $provider_id): int {
	$rows = array_values(array_filter($rows));

	if (!cacti_sizeof($rows)) {
		return 0;
	}

	stream_detect_templates_and_store($rows);

	foreach (array_unique(array_column($rows, 'host')) as $host) {
		stream_track_device_status($host, $provider_id);
	}

	return cacti_sizeof($rows);
}

/**
 * The base of the cache rows of one message.
 *
 * @param int    $provider_id The stream_providers.id.
 * @param int    $receiver_id The stream_receivers.id.
 * @param string $provider    The provider name, which is its catalogue.
 * @param string $host        The device.
 * @param array  $tags        Tags kept with the values.
 * @param int    $time        The Unix time of the values.
 *
 * @return array The base row.
 */
function stream_iot_base(int $provider_id, int $receiver_id, string $provider, string $host, array $tags = array(), int $time = 0): array {
	return array(
		'provider_id'   => $provider_id,
		'receiver_id'   => $receiver_id,
		'provider'      => $provider,
		'host'          => substr($host, 0, 64),
		'class'         => '',
		'class_index'   => '',
		'tags'          => json_encode($tags),
		'time'          => $time > 0 ? $time : time(),
		'date_observed' => date('Y-m-d H:i:s', $time > 0 ? $time : time()),
	);
}

/**
 * Splits an MQTT topic into its levels.
 *
 * @param string $topic The topic.
 *
 * @return array The levels.
 */
function stream_iot_levels(string $topic): array {
	return array_values(array_filter(explode('/', trim($topic, '/')), 'strlen'));
}

/**
 * Parses Tasmota telemetry: tele/<topic>/SENSOR and tele/<topic>/STATE.
 * The device is the Tasmota topic.  Each SENSOR object is a class named as
 * it arrives (ENERGY, BME280, DS18B20-1), so several sensors of a kind stay
 * apart; STATE is one class with its Wifi object flattened.  Multi channel
 * energy monitors send a list per channel or an object per phase: powers,
 * currents and energies are summed, voltage, frequency and power factor
 * taken from the first channel.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The JSON payload.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function process_tasmota(string $topic, string $payload, int $receiver_id, int $provider_id): int {
	$levels = stream_iot_levels($topic);
	$type   = strtoupper((string) array_pop($levels));

	if ($type != 'SENSOR' && $type != 'STATE') {
		return 0;
	}

	// %prefix% can come before or after %topic% in a custom FullTopic
	$levels = array_values(array_filter($levels, function ($level) {
		return $level != 'tele';
	}));

	$host = (string) end($levels);
	$json = json_decode($payload, true, 16, JSON_BIGINT_AS_STRING);

	if ($host === '' || !is_array($json)) {
		return 0;
	}

	stream_use_main_database();

	$rows = array();
	$base = stream_iot_base($provider_id, $receiver_id, 'tasmota', $host);

	if ($type == 'STATE') {
		$base['class'] = 'STATE';

		foreach (stream_iot_flatten($json) as $field => $value) {
			$rows[] = stream_iot_row($base, 'STATE', $field, $value);
		}

		return stream_iot_store($rows, $provider_id);
	}

	$summed = array('Power', 'ApparentPower', 'ReactivePower', 'Current', 'Total', 'Today', 'Yesterday', 'Period', 'ExportActive');

	// The graphs show hPa and degrees C, Tasmota's defaults; SetOption8 and SetOption24 change the units of the whole message
	$temp_unit     = strtoupper((string) ($json['TempUnit'] ?? 'C'));
	$pressure_unit = strtolower((string) ($json['PressureUnit'] ?? 'hPa'));

	foreach ($json as $class => $object) {
		if (!is_array($object) || array_is_list($object)) {
			continue;
		}

		$catalogue = preg_replace('/-[^-]+$/', '', (string) $class);
		$row_base  = $base;

		$row_base['class'] = substr((string) $class, 0, STREAM_IOT_NAME_LENGTH);

		if (isset($object['Id']) && is_scalar($object['Id'])) {
			$row_base['tags'] = json_encode(array('Id' => (string) $object['Id']));
		}

		foreach ($object as $field => $value) {
			// The 1-Wire serial number is kept as a tag, never graphed
			if ($field === 'Id') {
				continue;
			}

			// Multi channel energy monitors send a list per channel, or a dict per phase
			if (is_array($value)) {
				if ($catalogue != 'ENERGY') {
					continue;
				}

				$numbers = array_values(array_filter(array_map(function ($item) {
					return is_array($item) ? null : stream_iot_value($item);
				}, array_values($value)), 'is_string'));

				if (!cacti_sizeof($numbers)) {
					continue;
				}

				$value = in_array($field, $summed, true) ? (string) array_sum($numbers) : $numbers[0];
			}

			$rows[] = stream_iot_row($row_base, $catalogue, (string) $field, stream_tasmota_unit_value((string) $field, $value, $temp_unit, $pressure_unit));
		}
	}

	return stream_iot_store($rows, $provider_id);
}

/**
 * Converts a Tasmota temperature to degrees C and a pressure to hPa, the
 * units its graphs show, from the TempUnit and PressureUnit of its message.
 *
 * @param string $field         The field name.
 * @param mixed  $value         The value as received.
 * @param string $temp_unit     TempUnit, upper case: C or F.
 * @param string $pressure_unit PressureUnit, lower case: hpa, mmhg or inhg.
 *
 * @return mixed The converted value, or the value unchanged.
 */
function stream_tasmota_unit_value(string $field, $value, string $temp_unit, string $pressure_unit) {
	if (!is_numeric($value)) {
		return $value;
	}

	if ($temp_unit == 'F' && in_array($field, array('Temperature', 'DewPoint'), true)) {
		return round(((float) $value - 32) * 5 / 9, 2);
	}

	$to_hpa = array('mmhg' => 1.333224, 'inhg' => 33.863886, 'kpa' => 10);

	if (isset($to_hpa[$pressure_unit]) && in_array($field, array('Pressure', 'SeaPressure'), true)) {
		return round((float) $value * $to_hpa[$pressure_unit], 2);
	}

	return $value;
}

/**
 * Parses Shelly MQTT messages of every generation.  The device is its MQTT
 * prefix, which defaults to the device id (shellies/<id> on Gen1).
 *
 *   Gen2+  <prefix>/status/<component>:<id> with the component's status,
 *          <prefix>/events/rpc with NotifyStatus partial updates
 *   Gen1   shellies/<id>/<component>/<i>[/<field>] with one value per topic,
 *          shellies/<id>/sensor/<field> and shellies/<id>/<field>
 *
 * The component is the class and its id the class_index; nested status
 * objects are flattened (aenergy.total becomes aenergy_total).  A tag gen
 * of 1 or 2 tells the generations apart for the Device Templates.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The payload.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function process_shelly(string $topic, string $payload, int $receiver_id, int $provider_id): int {
	$levels = stream_iot_levels($topic);
	$status = array_search('status', $levels, true);
	$events = array_search('events', $levels, true);

	if ($status !== false && $status > 0 && isset($levels[$status + 1]) && !isset($levels[$status + 2])) {
		$json = json_decode($payload, true, 16, JSON_BIGINT_AS_STRING);

		if (!is_array($json)) {
			return 0;
		}

		return stream_shelly_gen2($levels[$status - 1], array($levels[$status + 1] => $json), $receiver_id, $provider_id);
	}

	if ($events !== false && $events > 0 && ($levels[$events + 1] ?? '') == 'rpc') {
		$json = json_decode($payload, true, 16, JSON_BIGINT_AS_STRING);

		if (!is_array($json) || !in_array($json['method'] ?? '', array('NotifyStatus', 'NotifyFullStatus'), true) || !is_array($json['params'] ?? null)) {
			return 0;
		}

		return stream_shelly_gen2($levels[$events - 1], $json['params'], $receiver_id, $provider_id);
	}

	return stream_shelly_gen1($levels, $payload, $receiver_id, $provider_id);
}

/**
 * Stores Gen2+ component statuses.
 *
 * @param string $host        The device.
 * @param array  $components  Component key (switch:0, sys) => status.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function stream_shelly_gen2(string $host, array $components, int $receiver_id, int $provider_id): int {
	stream_use_main_database();

	$rows = array();
	$base = stream_iot_base($provider_id, $receiver_id, 'shelly', $host, array('gen' => 2));

	foreach ($components as $key => $status) {
		if (!is_array($status) || !preg_match('/^([a-z0-9_]+)(?::(\d+))?$/', (string) $key, $match)) {
			continue;
		}

		$row_base = $base;

		$row_base['class']       = $match[1];
		$row_base['class_index'] = $match[2] ?? '';

		unset($status['id']);

		foreach (stream_iot_flatten($status) as $field => $value) {
			$rows[] = stream_iot_row($row_base, $match[1], $field, $value);
		}
	}

	return stream_iot_store($rows, $provider_id);
}

/**
 * Stores a Gen1 value, one per topic.
 *
 * @param array  $levels      The topic levels.
 * @param string $payload     The value.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function stream_shelly_gen1(array $levels, string $payload, int $receiver_id, int $provider_id): int {
	$start = array_search('shellies', $levels, true);
	$start = $start === false ? 0 : $start + 1;
	$host  = (string) ($levels[$start] ?? '');
	$rest  = array_slice($levels, $start + 1);

	if ($host === '' || !cacti_sizeof($rest)) {
		return 0;
	}

	$component = $rest[0];

	if (in_array($component, array('relay', 'emeter', 'roller', 'light', 'white'), true) && isset($rest[1]) && ctype_digit($rest[1])) {
		$class = $component == 'white' ? 'light' : $component;
		$index = $rest[1];
		$field = $rest[2] ?? 'state';

		if (isset($rest[3])) {
			return 0;
		}
	} elseif ($component == 'sensor' && isset($rest[1]) && !isset($rest[2])) {
		$class = 'sensor';
		$index = '';
		$field = $rest[1];
	} elseif (in_array($component, array('temperature', 'overtemperature', 'voltage'), true) && !isset($rest[1])) {
		$class = 'device';
		$index = '';
		$field = $component;
	} else {
		return 0;
	}

	stream_use_main_database();

	$base = stream_iot_base($provider_id, $receiver_id, 'shelly', $host, array('gen' => 1));

	$base['class']       = $class;
	$base['class_index'] = $index;

	return stream_iot_store(array(stream_iot_row($base, $class, $field, trim($payload))), $provider_id);
}

/**
 * Parses Zigbee2MQTT device state: <base_topic>/<friendly_name> with a flat
 * JSON object.  The device is the friendly name, which may contain /; the
 * bridge topics and the availability, set and get topics are left out.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The JSON payload.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 * @param string $base_topic  The base topic, zigbee2mqtt by default.
 *
 * @return int The number of values stored.
 */
function process_zigbee2mqtt(string $topic, string $payload, int $receiver_id, int $provider_id, string $base_topic = 'zigbee2mqtt'): int {
	$topic = trim($topic, '/');
	$base  = trim($base_topic, '/');

	if ($base !== '' && strpos($topic, $base . '/') === 0) {
		$name = substr($topic, strlen($base) + 1);
	} else {
		$name = implode('/', array_slice(stream_iot_levels($topic), 1));
	}

	if ($name === '' || $name == 'bridge' || strpos($name, 'bridge/') === 0 || preg_match('#/(availability|set|get)(/.*)?$#', $name)) {
		return 0;
	}

	$json = json_decode($payload, true, 16, JSON_BIGINT_AS_STRING);

	if (!is_array($json) || array_is_list($json)) {
		return 0;
	}

	stream_use_main_database();

	$rows = array();
	$row  = stream_iot_base($provider_id, $receiver_id, 'zigbee2mqtt', $name);

	$row['class'] = 'device';

	foreach ($json as $field => $value) {
		if (!is_array($value)) {
			$rows[] = stream_iot_row($row, 'device', (string) $field, $value);
		}
	}

	return stream_iot_store($rows, $provider_id);
}

/**
 * Parses ESPHome MQTT messages: <topic_prefix>/<component>/<object_id>/state
 * with a plain value, and the Home Assistant discovery configs
 * (homeassistant/<component>/[<node_id>/]<object_id>/config) that give each
 * state topic its unit and state class.  The device is the last level of the
 * topic prefix, which defaults to the node name.
 *
 * Sensors are class sensor; sensors whose state class is total or
 * total_increasing, or that the catalogue knows as totals, are class
 * sensor_total; binary sensors and switches keep their component.  The
 * field is the object id, and tags carry the unit and name.  Totals in kWh,
 * Wh, m3 or L are stored a thousand times larger, as RRDtool counts only
 * whole numbers.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The payload.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function process_esphome(string $topic, string $payload, int $receiver_id, int $provider_id): int {
	static $discovery = array();
	static $totals    = array();

	$levels = stream_iot_levels($topic);
	$count  = cacti_sizeof($levels);

	if ($count >= 4 && $levels[$count - 1] == 'config') {
		if (!isset($discovery[$receiver_id])) {
			$discovery[$receiver_id] = array();
		}

		stream_esphome_discovery($discovery[$receiver_id], $payload);

		return 0;
	}

	if ($count < 4 || $levels[$count - 1] != 'state' || !in_array($levels[$count - 3], array('sensor', 'binary_sensor', 'switch'), true)) {
		return 0;
	}

	$component = $levels[$count - 3];
	$object_id = $levels[$count - 2];
	$host      = $levels[$count - 4];
	$meta      = $discovery[$receiver_id][trim($topic, '/')] ?? array();
	$catalog   = stream_catalogue_field('esphome', 'sensor', $object_id);
	$class     = $component;
	$unit      = (string) ($meta['unit'] ?? ($catalog['unit'] ?? ''));
	$override  = array();

	if ($component == 'sensor') {
		$state_class = (string) ($meta['state_class'] ?? '');
		$total       = in_array($state_class, array('total', 'total_increasing'), true) || ($state_class === '' && strtoupper($catalog['type'] ?? '') == 'DERIVE');

		if ($total) {
			$class    = 'sensor_total';
			$scaled   = array('kWh' => 'Wh', 'Wh' => 'mWh', 'm³' => 'L', 'm3' => 'L', 'L' => 'mL');
			$override = array('dstype' => 'derive', 'scale' => isset($scaled[$unit]) ? 1000 : 1);
			$unit     = $scaled[$unit] ?? $unit;

			// A retained state can arrive before its discovery config and be stored as a sensor; it is a total.
			// Only a Device the receiver allows has its stored values changed
			if (!isset($totals[$receiver_id][$host . '/' . $object_id]) && stream_receiver_host_allowed((int) $receiver_id, (string) $host)) {
				if (!isset($totals[$receiver_id])) {
					$totals[$receiver_id] = array();
				}

				stream_bounded_set($totals[$receiver_id], $host . '/' . $object_id, true, STREAM_IOT_MAX_ENTRIES);

				stream_use_main_database();

				db_execute_prepared('DELETE FROM stream_metrics_last
					WHERE provider_id = ?
					AND receiver_id = ?
					AND host = ?
					AND class = "sensor"
					AND field = ?',
					array($provider_id, $receiver_id, $host, $object_id));
			}
		} else {
			$override = array('dstype' => 'gauge', 'scale' => 1);
		}
	}

	stream_use_main_database();

	$base = stream_iot_base($provider_id, $receiver_id, 'esphome', $host, array_filter(array(
		'unit' => $unit,
		'name' => (string) ($meta['name'] ?? ''),
	), 'strlen'));

	$base['class'] = $class;

	return stream_iot_store(array(stream_iot_row($base, $class == 'sensor_total' ? 'sensor' : $class, $object_id, trim($payload), $override)), $provider_id);
}

/**
 * Remembers the unit, state class and name of an ESPHome entity from its
 * Home Assistant discovery config, which may use abbreviated keys and a ~
 * base topic.  An empty config removes the entity.
 *
 * @param array|null $discovery State topic => unit, state_class and name.
 * @param string     $payload   The config.
 *
 * @return void
 */
function stream_esphome_discovery(?array &$discovery, string $payload): void {
	$discovery = $discovery ?? array();
	$config    = json_decode($payload, true);

	if (!is_array($config)) {
		return;
	}

	$base  = (string) ($config['~'] ?? '');
	$state = (string) ($config['stat_t'] ?? ($config['state_topic'] ?? ''));

	if ($base !== '') {
		$state = str_replace('~', $base, $state);
	}

	$state = trim($state, '/');

	if ($state === '') {
		return;
	}

	$discovery[$state] = array(
		'unit'        => (string) ($config['unit_of_meas'] ?? ($config['unit_of_measurement'] ?? '')),
		'state_class' => (string) ($config['stat_cla'] ?? ($config['state_class'] ?? '')),
		'name'        => (string) ($config['name'] ?? ''),
	);

	// Entities are named by the devices, so only the most recent are remembered
	while (cacti_sizeof($discovery) > STREAM_IOT_MAX_ENTRIES) {
		unset($discovery[array_key_first($discovery)]);
	}
}

/**
 * Reads a protobuf varint.
 *
 * @param string $buffer The message.
 * @param int    $pos    The position, advanced past the varint.
 *
 * @return int The value; 64 bit values above PHP_INT_MAX come out negative,
 *             as their two's complement.
 */
function stream_protobuf_varint(string $buffer, int &$pos): int {
	$value = 0;
	$shift = 0;
	$size  = strlen($buffer);

	while ($pos < $size && $shift < 64) {
		$byte   = ord($buffer[$pos++]);
		$value |= ($byte & 0x7f) << $shift;
		$shift += 7;

		if ($byte < 0x80) {
			return $value;
		}
	}

	throw new UnexpectedValueException('Truncated protobuf varint');
}

/**
 * Splits a protobuf message into its fields.
 *
 * @param string $buffer The message.
 *
 * @return array Rows of field number, wire type and value: an int for
 *               varints, raw bytes otherwise.
 */
function stream_protobuf_fields(string $buffer): array {
	$fields = array();
	$pos    = 0;
	$size   = strlen($buffer);

	while ($pos < $size) {
		$key  = stream_protobuf_varint($buffer, $pos);
		$wire = $key & 7;

		switch ($wire) {
			case 0:
				$value = stream_protobuf_varint($buffer, $pos);
				break;
			case 1:
			case 5:
				$length = $wire == 1 ? 8 : 4;
				break;
			case 2:
				$length = stream_protobuf_varint($buffer, $pos);
				break;
			default:
				throw new UnexpectedValueException('Unsupported protobuf wire type ' . $wire);
		}

		if ($wire != 0) {
			// A length beyond the message, or a 64 bit varint read as negative, would move backwards forever
			if ($length < 0 || $length > $size - $pos) {
				throw new UnexpectedValueException('Truncated protobuf field');
			}

			$value = substr($buffer, $pos, $length);
			$pos  += $length;
		}

		$fields[] = array($key >> 3, $wire, $value);
	}

	return $fields;
}

/**
 * Decodes a Sparkplug B payload (sparkplug_b.proto of Eclipse Tahu): its
 * timestamp, seq and metrics.  Each metric has its name, alias, timestamp,
 * datatype, is_historical, is_null, value and properties.  Values are read
 * by datatype: signed integers come as their two's complement, as Tahu
 * encodes them, and unsigned 64 bit integers above PHP_INT_MAX as strings.
 *
 * @param string $payload The protobuf payload.
 *
 * @return array timestamp, seq and metrics.
 */
function stream_sparkplug_decode(string $payload): array {
	$decoded = array('timestamp' => 0, 'seq' => null, 'metrics' => array());

	foreach (stream_protobuf_fields($payload) as list($number, $wire, $value)) {
		if ($number == 1 && $wire == 0) {
			$decoded['timestamp'] = $value;
		} elseif ($number == 2 && $wire == 2) {
			$decoded['metrics'][] = stream_sparkplug_metric($value);
		} elseif ($number == 3 && $wire == 0) {
			$decoded['seq'] = $value;
		}
	}

	return $decoded;
}

/**
 * Decodes one Sparkplug B Metric.  A field sent with another wire type than
 * the specification gives it is ignored, so a malformed metric has no name,
 * alias or value rather than one of the wrong type.
 *
 * @param string $buffer The Metric message.
 *
 * @return array name, alias, timestamp, datatype, is_historical, is_null,
 *               value, properties and raw, the value fields by number, to read
 *               with the datatype of the metric's birth when it has none.
 */
function stream_sparkplug_metric(string $buffer): array {
	$metric = array('name' => null, 'alias' => null, 'timestamp' => 0, 'datatype' => 0, 'is_historical' => false, 'is_null' => false, 'value' => null, 'properties' => array());
	$raw    = array();

	// The wire type of each field: 0 varint, 1 fixed64, 2 length delimited, 5 fixed32
	$wires = array(1 => 2, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 7 => 0, 9 => 2, 10 => 0, 11 => 0, 12 => 5, 13 => 1, 14 => 0);

	foreach (stream_protobuf_fields($buffer) as list($number, $wire, $value)) {
		if (!isset($wires[$number]) || $wires[$number] !== $wire) {
			continue;
		}

		switch ($number) {
			case 1:
				$metric['name'] = $value;
				break;
			case 2:
				$metric['alias'] = $value;
				break;
			case 3:
				$metric['timestamp'] = $value;
				break;
			case 4:
				$metric['datatype'] = $value;
				break;
			case 5:
				$metric['is_historical'] = (bool) $value;
				break;
			case 7:
				$metric['is_null'] = (bool) $value;
				break;
			case 9:
				$metric['properties'] = stream_sparkplug_properties($value);
				break;
			default:
				$raw[$number] = $value;
		}
	}

	$metric['raw']   = $raw;
	$metric['value'] = stream_sparkplug_value((int) $metric['datatype'], $raw);

	return $metric;
}

/**
 * Reads a metric value by its Sparkplug datatype.
 *
 * @param int   $datatype The DataType: 1-4 Int8..Int64, 5-8 UInt8..UInt64,
 *                        9 Float, 10 Double, 11 Boolean.
 * @param array $raw      The value fields by number: 10 int_value,
 *                        11 long_value, 12 float_value, 13 double_value,
 *                        14 boolean_value (also used by PropertyValue,
 *                        renumbered by the caller).
 *
 * @return string|null The value, or null for other datatypes.
 */
function stream_sparkplug_value(int $datatype, array $raw): ?string {
	// A value field of the wrong wire type is no value, rather than a TypeError
	foreach (array(10 => 'is_int', 11 => 'is_int', 12 => 'is_string', 13 => 'is_string', 14 => 'is_int') as $number => $check) {
		if (isset($raw[$number]) && !$check($raw[$number])) {
			unset($raw[$number]);
		}
	}

	$widths = array(1 => 8, 2 => 16, 3 => 32);

	if (isset($widths[$datatype]) && isset($raw[10])) {
		$value = $raw[10] & 0xffffffff;
		$limit = 1 << ($widths[$datatype] - 1);

		$value = $value & ((1 << $widths[$datatype]) - 1);

		return (string) ($value >= $limit ? $value - ($limit << 1) : $value);
	}

	if ($datatype == 4 && isset($raw[11])) {
		return (string) $raw[11];
	}

	if ($datatype >= 5 && $datatype <= 7 && isset($raw[10])) {
		return (string) ($raw[10] & 0xffffffff);
	}

	if ($datatype == 8 && isset($raw[11])) {
		return sprintf('%u', $raw[11]);
	}

	if ($datatype == 9 && isset($raw[12]) && strlen($raw[12]) == 4) {
		return (string) unpack('g', $raw[12])[1];
	}

	if ($datatype == 10 && isset($raw[13]) && strlen($raw[13]) == 8) {
		return (string) unpack('e', $raw[13])[1];
	}

	if ($datatype == 11 && isset($raw[14])) {
		return $raw[14] ? '1' : '0';
	}

	return null;
}

/**
 * Decodes a Sparkplug B PropertySet into key => value for the scalar
 * properties, such as the engineering unit that Ignition sends as engUnit.
 *
 * @param string $buffer The PropertySet message.
 *
 * @return array Property => value.
 */
function stream_sparkplug_properties(string $buffer): array {
	$keys   = array();
	$values = array();

	foreach (stream_protobuf_fields($buffer) as list($number, $wire, $value)) {
		if ($number == 1 && $wire == 2) {
			$keys[] = $value;
		} elseif ($number == 2 && $wire == 2) {
			$type = 0;
			$raw  = array();

			foreach (stream_protobuf_fields($value) as list($pnumber, $pwire, $pvalue)) {
				if ($pnumber == 1 && $pwire == 0) {
					$type = (int) $pvalue;
				} elseif ($pnumber >= 3 && $pnumber <= 7) {
					// PropertyValue numbers its values 3-7; Metric numbers them 10-14
					$raw[$pnumber + 7] = $pvalue;
				} elseif ($pnumber == 8 && $pwire == 2) {
					$raw['string'] = $pvalue;
				}
			}

			$values[] = in_array($type, array(12, 14), true) ? ($raw['string'] ?? null) : stream_sparkplug_value($type, $raw);
		}
	}

	$properties = array();

	foreach ($keys as $position => $key) {
		if (isset($values[$position])) {
			$properties[$key] = $values[$position];
		}
	}

	return $properties;
}

/**
 * Parses Sparkplug B messages: spBv1.0/<group_id>/<type>/<edge_node_id>
 * [/<device_id>].  Birth messages name the metrics behind the aliases that
 * data messages use, and give the datatype that data messages should leave
 * out, per edge node, for as long as the receiver runs; data
 * whose alias no birth defined waits for the next birth, which a primary
 * host application or the edge node's operator can request.
 *
 * The device is the edge node for node messages and <edge_node_id>/
 * <device_id> for device messages; the class is node or device and the
 * field the metric name.  Numeric and boolean metrics are stored as gauges,
 * as Sparkplug does not mark totals; historical, null and control metrics
 * (Node Control/, Device Control/, Properties/) are left out.
 *
 * @param string $topic       The MQTT topic.
 * @param string $payload     The protobuf payload.
 * @param int    $receiver_id The stream_receivers.id.
 * @param int    $provider_id The stream_providers.id.
 *
 * @return int The number of values stored.
 */
function process_sparkplug(string $topic, string $payload, int $receiver_id, int $provider_id): int {
	static $aliases = array();
	static $births  = array();

	$levels = stream_iot_levels($topic);
	$start  = array_search('spBv1.0', $levels, true);

	if ($start === false || !isset($levels[$start + 3])) {
		return 0;
	}

	$group = $levels[$start + 1];
	$type  = $levels[$start + 2];
	$edge  = $levels[$start + 3];
	$dev   = $levels[$start + 4] ?? '';

	if (!in_array($type, array('NBIRTH', 'NDATA', 'DBIRTH', 'DDATA'), true)) {
		return 0;
	}

	try {
		$decoded = stream_sparkplug_decode($payload);
	} catch (Throwable $e) {
		// A malformed message, retained ones included, is skipped; it must not stop the receiver
		if (stream_notify('stream_sparkplug', $receiver_id)) {
			cacti_log(sprintf('WARNING: Stream receiver %d could not decode a Sparkplug B %s message on %s: %s', $receiver_id, $type, $topic, $e->getMessage()), false, 'STREAM');
		}

		return 0;
	}

	$node = $receiver_id . '/' . $group . '/' . $edge;

	// Groups, edge nodes, devices and metric names are chosen by the publishers, so the maps are capped
	if ($type == 'NBIRTH' || !isset($aliases[$node])) {
		stream_bounded_set($aliases, $node, $type == 'NBIRTH' ? array() : ($aliases[$node] ?? array()), STREAM_IOT_MAX_NODES);
	}

	if ($type == 'NBIRTH' || !isset($births[$node])) {
		stream_bounded_set($births, $node, $type == 'NBIRTH' ? array() : ($births[$node] ?? array()), STREAM_IOT_MAX_NODES);
	}

	// Births define each metric's alias, datatype and unit; data messages should carry only the alias and value
	if ($type == 'NBIRTH' || $type == 'DBIRTH') {
		if (!isset($births[$node][$dev])) {
			stream_bounded_set($births[$node], $dev, array(), STREAM_IOT_MAX_NODES);
		}

		foreach ($decoded['metrics'] as $metric) {
			if ($metric['name'] === null) {
				continue;
			}

			$known = array(
				'name'     => $metric['name'],
				'datatype' => (int) $metric['datatype'],
				'unit'     => (string) ($metric['properties']['engUnit'] ?? ($metric['properties']['EngUnit'] ?? '')),
			);

			stream_bounded_set($births[$node][$dev], $metric['name'], $known, STREAM_IOT_MAX_ENTRIES);

			if ($metric['alias'] !== null) {
				stream_bounded_set($aliases[$node], $metric['alias'], $known, STREAM_IOT_MAX_ENTRIES);
			}
		}
	}

	stream_use_main_database();

	$host    = $dev === '' ? $edge : $edge . '/' . $dev;
	$rows    = array();
	$missing = 0;

	foreach ($decoded['metrics'] as $metric) {
		$known = $metric['alias'] !== null ? ($aliases[$node][$metric['alias']] ?? array()) : array();
		$name  = $metric['name'] ?? ($known['name'] ?? null);

		if ($name === null) {
			$missing++;

			continue;
		}

		$known = $known ?: ($births[$node][$dev][$name] ?? array());
		$value = $metric['value'];

		if ((int) $metric['datatype'] == 0 && !empty($known['datatype'])) {
			$value = stream_sparkplug_value($known['datatype'], $metric['raw']);
		}

		if ($metric['is_historical'] || $metric['is_null'] || $value === null || preg_match('#^(Node Control|Device Control|Properties)/#', $name)) {
			continue;
		}

		$unit = (string) ($metric['properties']['engUnit'] ?? ($metric['properties']['EngUnit'] ?? ($known['unit'] ?? '')));
		$time = (int) ($metric['timestamp'] ?: $decoded['timestamp']);
		$base = stream_iot_base($provider_id, $receiver_id, 'sparkplug', $host, array_filter(array('unit' => $unit, 'group' => $group), 'strlen'), $time > 0 ? stream_normalize_timestamp($time) : 0);

		$base['class'] = $dev === '' ? 'node' : 'device';

		$rows[] = stream_iot_row($base, $base['class'], $name, $value, array('dstype' => 'gauge', 'scale' => 1));
	}

	if ($missing > 0 && stream_notify('stream_sparkplug_alias', $node)) {
		cacti_log(sprintf('NOTE: Stream receiver %d got %d Sparkplug B metrics from %s/%s by alias before its birth message.  They are stored once the edge node sends its birth again (Node Control/Rebirth).', $receiver_id, $missing, $group, $edge), false, 'STREAM');
	}

	return stream_iot_store($rows, $provider_id);
}

/**
 * Hands an MQTT message to the parser of an IoT provider.
 *
 * @param array  $receiver The receiver: id, provider_id, provider and topic.
 * @param string $topic    The MQTT topic.
 * @param string $payload  The payload.
 *
 * @return int|null The number of values stored, or null when the provider
 *                  is not an IoT provider.
 */
function stream_iot_dispatch(array $receiver, string $topic, string $payload): ?int {
	$id          = (int) $receiver['id'];
	$provider_id = (int) $receiver['provider_id'];

	switch ($receiver['provider'] ?? '') {
		case 'tasmota':
			return process_tasmota($topic, $payload, $id, $provider_id);
		case 'shelly':
			return process_shelly($topic, $payload, $id, $provider_id);
		case 'zigbee2mqtt':
			$filters = stream_mqtt_topic_filters((string) ($receiver['topic'] ?? ''));

			return process_zigbee2mqtt($topic, $payload, $id, $provider_id, preg_replace('#/[\#+].*$#', '', $filters[0] ?? 'zigbee2mqtt/#'));
		case 'esphome':
			return process_esphome($topic, $payload, $id, $provider_id);
		case 'sparkplug':
			return process_sparkplug($topic, $payload, $id, $provider_id);
	}

	return null;
}

/**
 * The MQTT subscriptions of a receiver topic.  The topic can list several,
 * separated by commas; a topic without wildcards subscribes to everything
 * below it.
 *
 * @param string $topic The receiver topic, such as 'esphome, homeassistant'
 *                      or '+/status/#'.
 *
 * @return array The topic filters.
 */
function stream_mqtt_topic_filters(string $topic): array {
	$filters = array();

	foreach (explode(',', $topic) as $part) {
		$part = trim($part);

		if ($part === '') {
			continue;
		}

		$filters[] = strpbrk($part, '#+') !== false ? $part : rtrim($part, '/') . '/#';
	}

	return array_values(array_unique($filters));
}
