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
 * Unit coverage for the native IoT parsers against the published examples
 * in tests/fixtures/iot.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';

	// The examples carry the time they were captured
	stream_sample_window(false);
});

afterAll(function () {
	stream_sample_window(true);
});

beforeEach(function () {
	$GLOBALS['__test_db_calls'] = array();
});

afterEach(function () {
	// A test that sets a receiver policy must not leave it to the next test
	$GLOBALS['__test_db_routes'] = array();

	stream_cache_delete('receiver_policy', '13');
});

/**
 * The messages of a fixture file.
 */
function stream_iot_fixture(string $name): array {
	return json_decode(file_get_contents(__DIR__ . '/../fixtures/iot/' . $name), true);
}

/**
 * The rows the parsers stored, as host => class => class_index => field => row.
 */
function stream_iot_stored(): array {
	$columns = array('provider_id', 'receiver_id', 'host', 'host_id', 'interval_time', 'dstype', 'field', 'class', 'class_index', 'value', 'tags', 'last_observed');
	$stored  = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0) {
			foreach (array_chunk($call['params'], count($columns)) as $values) {
				$row = array_combine($columns, $values);

				$stored[$row['host']][$row['class']][$row['class_index']][$row['field']] = $row;
			}
		}
	}

	return $stored;
}

it('decodes the Sparkplug B payloads Eclipse Tahu encodes', function () {
	$messages = stream_iot_fixture('sparkplug.json');
	$dbirth   = stream_sparkplug_decode(base64_decode($messages[1]['payload_base64']));
	$metrics  = array_column($dbirth['metrics'], null, 'name');

	expect($metrics['Hydraulic Pressure']['value'])->toBe('151.25');
	expect($metrics['Hydraulic Pressure']['properties'])->toBe(array('engUnit' => 'bar'));
	expect($metrics['Motor Running']['value'])->toBe('1');
	expect($metrics['Oil Temperature Offset']['value'])->toBe('-5');
	expect($metrics['Drift']['value'])->toBe('-123456');
	expect($metrics['Position']['value'])->toBe('-9000000000');
	expect($metrics['Odometer']['value'])->toBe('18446744073709551000');
	expect($metrics['Trim']['value'])->toBe('-100');
	expect($metrics['State']['value'])->toBeNull();
	expect($metrics['Cycle Count']['alias'])->toBe(11);

	$ddata = stream_sparkplug_decode(base64_decode($messages[2]['payload_base64']));

	expect($ddata['metrics'][0]['name'])->toBeNull();
	expect($ddata['metrics'][0]['datatype'])->toBe(0);
	expect($ddata['metrics'][0]['value'])->toBeNull();
	expect($ddata['metrics'][5]['is_historical'])->toBeTrue();
	expect(fn() => stream_sparkplug_decode("\x0a\xff"))->toThrow(UnexpectedValueException::class);

	// A length that decodes negative must not move the reader backwards
	expect(fn() => stream_sparkplug_decode("\x0a\xf5\xff\xff\xff\xff\xff\xff\xff\xff\x01"))->toThrow(UnexpectedValueException::class);
	expect(fn() => stream_sparkplug_decode("\x11\x01\x02"))->toThrow(UnexpectedValueException::class);
});

it('stores Sparkplug B metrics by the names their births gave the aliases', function () {
	foreach (stream_iot_fixture('sparkplug.json') as $message) {
		process_sparkplug($message['topic'], base64_decode($message['payload_base64']), 8, 21);
	}

	$stored = stream_iot_stored();
	$press  = $stored['line3-gateway/press-07']['device'][''];

	expect($press['Hydraulic Pressure']['value'])->toBe('152.75');
	expect(json_decode($press['Hydraulic Pressure']['tags'], true))->toBe(array('unit' => 'bar', 'group' => 'Plant1'));
	expect($press['Oil Temperature Offset']['value'])->toBe('-7');
	expect($press['Motor Running']['value'])->toBe('0');
	expect($press['Odometer']['value'])->toBe('18446744073709551610');
	expect($press)->not->toHaveKey('State');
	expect($press)->not->toHaveKey('Properties/Serial');
	expect($press['Hydraulic Pressure']['last_observed'])->toBe(date('Y-m-d H:i:s', 1764986460));

	$node = $stored['line3-gateway']['node'][''];

	expect($node['CPU Temperature']['value'])->toBe('47.5');
	expect($node['Uptime']['value'])->toBe('180');
	expect($node)->not->toHaveKey('Node Control/Rebirth');
});

/**
 * Encodes a protobuf field: its key, then a varint or a length and bytes.
 */
function stream_test_pb(int $number, int $wire, $value): string {
	$varint = function (int $v): string {
		$out = '';

		do {
			$byte = $v & 0x7f;
			$v  >>= 7;
			$out .= chr($v ? $byte | 0x80 : $byte);
		} while ($v);

		return $out;
	};

	return $varint(($number << 3) | $wire) . ($wire == 0 ? $varint($value) : ($wire == 2 ? $varint(strlen($value)) . $value : $value));
}

it('skips Sparkplug B metrics whose fields have the wrong wire type instead of stopping on a TypeError', function () {
	// An Int8 metric whose int_value is length delimited, a name sent as a varint, and a property type sent as bytes
	$metrics = array(
		stream_test_pb(1, 2, 'Bad Int') . stream_test_pb(4, 0, 1) . stream_test_pb(10, 2, 'xy'),
		stream_test_pb(1, 0, 5) . stream_test_pb(4, 0, 9) . stream_test_pb(12, 5, pack('g', 1.5)),
		stream_test_pb(1, 2, 'Good') . stream_test_pb(4, 0, 3) . stream_test_pb(10, 0, 42)
			. stream_test_pb(9, 2, stream_test_pb(1, 2, 'engUnit') . stream_test_pb(2, 2, stream_test_pb(1, 2, 'x') . stream_test_pb(3, 2, 'zz'))),
	);

	$payload = stream_test_pb(1, 0, 1764986460000);

	foreach ($metrics as $metric) {
		$payload .= stream_test_pb(2, 2, $metric);
	}

	// Retained, the same message arrives again at every reconnect
	expect(process_sparkplug('spBv1.0/Plant9/NBIRTH/edge-bad', $payload, 8, 21))->toBe(1)
		->and(process_sparkplug('spBv1.0/Plant9/NBIRTH/edge-bad', $payload, 8, 21))->toBe(1);

	$node = stream_iot_stored()['edge-bad']['node'][''];

	expect(array_keys($node))->toBe(array('Good'))
		->and($node['Good']['value'])->toBe('42');
});

it('skips a message a parser fails on instead of stopping the receiver, and logs it', function () {
	$GLOBALS['__test_cacti_log'] = array();

	expect(stream_receiver_guard(8, 'topic spBv1.0/x', function () {
		return 1 & 'not a number';
	}))->toBe(0);

	expect(stream_receiver_guard(8, 'topic tele/plug', fn () => 3))->toBe(3);
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Stream Receiver 8 skipped a message from topic spBv1.0/x: TypeError');
});

it('converts Tasmota temperatures in F and pressures in mmHg or inHg to the C and hPa its graphs show', function () {
	process_tasmota('tele/weather/SENSOR', '{"BME280":{"Temperature":77.0,"DewPoint":50,"Pressure":29.92,"Humidity":40},"TempUnit":"F","PressureUnit":"inHg"}', 9, 22);
	process_tasmota('tele/garden/SENSOR', '{"BMP280":{"Temperature":21.5,"Pressure":760},"TempUnit":"C","PressureUnit":"mmHg"}', 9, 22);

	$stored = stream_iot_stored();

	expect($stored['weather']['BME280']['']['Temperature']['value'])->toBe('25')
		->and($stored['weather']['BME280']['']['DewPoint']['value'])->toBe('10')
		->and($stored['weather']['BME280']['']['Pressure']['value'])->toBe('1013.21')
		->and($stored['weather']['BME280']['']['Humidity']['value'])->toBe('40')
		->and($stored['garden']['BMP280']['']['Temperature']['value'])->toBe('21.5')
		->and($stored['garden']['BMP280']['']['Pressure']['value'])->toBe('1013.25');
});

it('offers each provider only the transports a receiver parses it from', function () {
	expect(stream_provider_methods('telegraf'))->toBe(array('http', 'mqtt', 'amqp'))
		->and(stream_provider_methods('statsd'))->toContain('udp')
		->and(stream_provider_methods('tasmota'))->toBe(array('mqtt'))
		->and(stream_provider_methods('sparkplug'))->toBe(array('mqtt'))
		->and(stream_provider_methods('unknown'))->toBe(array());
});

it('stores Tasmota sensors and state by device topic', function () {
	foreach (stream_iot_fixture('tasmota.json') as $message) {
		process_tasmota($message['topic'], $message['payload'], 9, 22);
	}

	$stored = stream_iot_stored();

	expect($stored['sonoff-pow']['STATE']['']['Wifi_Signal']['value'])->toBe('-48');
	expect($stored['sonoff-pow']['STATE']['']['POWER']['value'])->toBe('1');
	expect($stored['sonoff-pow']['ENERGY']['']['Total']['dstype'])->toBe('derive');
	expect($stored['sonoff-pow']['ENERGY']['']['Total']['value'])->toBe('3185');
	expect($stored['meter3p']['ENERGY']['']['Power']['value'])->toBe('342');
	expect($stored['meter3p']['ENERGY']['']['Voltage']['value'])->toBe('230');
	expect($stored['meter3p']['ENERGY']['']['Factor']['value'])->toBe('0.88');
	expect($stored['meter2t']['ENERGY']['']['Total']['value'])->toBe('34');
	expect($stored['boiler']['DS18B20-2']['']['Temperature']['value'])->toBe('61.3');
	expect($stored['boiler']['DS18B20-2']['']['Temperature']['tags'])->toBe('{"Id":"0316A279B6FF"}');
	expect($stored['boiler']['DS18B20-2'][''])->not->toHaveKey('Id');
	expect($stored['airq']['PMS5003']['']['PM2.5']['value'])->toBe('2');
	expect(array_keys($stored['climate']))->toBe(array('DHT11', 'SHT3X'));
	expect($stored)->not->toHaveKey('LWT');
});

it('stores Shelly components of every generation', function () {
	foreach (array_merge(stream_iot_fixture('shelly_gen2.json'), stream_iot_fixture('shelly_gen1.json')) as $message) {
		process_shelly($message['topic'], $message['payload'], 10, 23);
	}

	$stored = stream_iot_stored();
	$em     = $stored['shellypro3em-aabbccddeeff'];

	expect($em['em']['0']['total_act_power']['value'])->not->toBe('');
	expect($em['emdata']['0']['total_act']['dstype'])->toBe('derive');
	expect($em['temperature']['0']['tC']['value'])->toBe('46.3');
	expect($em['wifi']['']['rssi']['value'])->toBe('-57');
	expect(json_decode($em['wifi']['']['rssi']['tags'], true))->toBe(array('gen' => 2));

	$strip = $stored['shellypstripg4-aabbccddeeff']['switch'];

	expect(array_map('strval', array_keys($strip)))->toBe(array('0', '1', '2', '3'));
	expect($strip['3']['aenergy_total']['value'])->toBe('18440297');
	expect($strip['3']['apower']['value'])->toBe('17.2');
	expect($strip['0']['output']['value'])->toBe('1');

	expect($stored['shelly2pmg3-cover-aabbccddeeff'])->toHaveKey('cover');

	expect($stored['shelly1pm-A4CF12F45E32']['relay']['0']['state']['value'])->toBe('1');
	expect($stored['shelly1pm-A4CF12F45E32']['relay']['0']['energy']['dstype'])->toBe('derive');
	expect($stored['shelly1pm-A4CF12F45E32']['device']['']['temperature']['value'])->toBe('48.62');
	expect($stored['shellyem-B8D61A8B3F21']['emeter']['0']['total']['value'])->toBe('3104523400');
	expect($stored['shellyht-6A9F1C']['sensor']['']['humidity']['value'])->toBe('46.5');
	expect(json_decode($stored['shellyht-6A9F1C']['sensor']['']['humidity']['tags'], true))->toBe(array('gen' => 1));
	expect($stored['shellyswitch25-C45BBE5F07A1']['roller']['0']['pos']['value'])->toBe('62');
	expect($stored)->not->toHaveKey('announce');
});

it('stores Zigbee2MQTT device state by friendly name', function () {
	foreach (stream_iot_fixture('zigbee2mqtt.json') as $message) {
		process_zigbee2mqtt($message['topic'], $message['payload'], 11, 24);
	}

	$stored = stream_iot_stored();

	expect(array_keys($stored))->toBe(array('living_room/climate', 'kitchen_plug', 'hall_motion', 'front_door', 'office_trv', 'bedroom_air'));
	expect($stored['living_room/climate']['device']['']['pressure']['value'])->toBe('1009.4');
	expect($stored['kitchen_plug']['device']['']['state']['value'])->toBe('1');
	expect($stored['kitchen_plug']['device']['']['energy']['value'])->toBe('3920');
	expect($stored['hall_motion']['device']['']['occupancy']['value'])->toBe('0');
	expect($stored['hall_motion']['device'][''])->not->toHaveKey('update');
	expect($stored['front_door']['device']['']['contact']['value'])->toBe('1');
	expect($stored['office_trv']['device'][''])->not->toHaveKey('system_mode');
});

it('stores ESPHome sensors with the unit and state class of their discovery config', function () {
	// A retained state that arrives before its discovery config is stored as a sensor, and removed once it turns out to be a total
	process_esphome('esphome/livingroom/sensor/total_daily_energy/state', '1.200', 12, 25);

	foreach (stream_iot_fixture('esphome.json') as $message) {
		process_esphome($message['topic'], $message['payload'], 12, 25);
	}

	$stored = stream_iot_stored()['livingroom'];

	expect($stored['sensor']['']['wifi_signal']['value'])->toBe('-61');
	expect(json_decode($stored['sensor']['']['wifi_signal']['tags'], true))->toBe(array('unit' => 'dBm', 'name' => 'WiFi Signal'));
	expect($stored['sensor']['']['uptime']['value'])->toBe('3601');
	expect($stored['sensor_total']['']['total_daily_energy']['value'])->toBe('1234');
	expect($stored['sensor_total']['']['total_daily_energy']['dstype'])->toBe('derive');
	expect(json_decode($stored['sensor_total']['']['total_daily_energy']['tags'], true)['unit'])->toBe('Wh');
	expect($stored['sensor_total']['']['water_meter']['value'])->toBe('15234500');
	expect(json_decode($stored['sensor_total']['']['water_meter']['tags'], true)['unit'])->toBe('mL');
	expect($stored['binary_sensor']['']['motion']['value'])->toBe('1');
	expect($stored['switch']['']['relay']['value'])->toBe('0');
	expect($stored['sensor'][''])->not->toHaveKey('broken');

	$removed = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM stream_metrics_last') === 0;
	});

	expect(array_column($removed, 'params'))->toBe(array(array(25, 12, 'livingroom', 'total_daily_energy'), array(25, 12, 'livingroom', 'water_meter')));
});

it('changes no stored ESPHome values of a Device the receiver does not allow', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT allowed_hosts, allowed_networks/', array('allowed_hosts' => 'kitchen', 'allowed_networks' => '')),
	);

	process_esphome('esphome/attic/sensor/total_daily_energy/state', '1.200', 13, 25);

	foreach (stream_iot_fixture('esphome.json') as $message) {
		// The discovery configs name their device in the payload too, so both must move to the refused Device
		process_esphome(str_replace('livingroom', 'attic', $message['topic']), str_replace('livingroom', 'attic', $message['payload']), 13, 25);
	}

	$removed = array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'DELETE FROM stream_metrics_last') === 0;
	});

	expect($removed)->toBe(array())
		->and(stream_iot_stored())->not->toHaveKey('attic');
});

it('subscribes to every topic a receiver lists', function () {
	expect(stream_mqtt_topic_filters('telegraf'))->toBe(array('telegraf/#'));
	expect(stream_mqtt_topic_filters('esphome, homeassistant/'))->toBe(array('esphome/#', 'homeassistant/#'));
	expect(stream_mqtt_topic_filters('shellies, +/status/#, +/events/rpc'))->toBe(array('shellies/#', '+/status/#', '+/events/rpc'));
	expect(stream_mqtt_topic_filters(''))->toBe(array());
});
