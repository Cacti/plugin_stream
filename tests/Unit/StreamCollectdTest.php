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
 * Unit coverage for the collectd parsers.  collectd labels values with their
 * types.db type even when StoreRates has turned counters into rates, and its
 * MQTT plugin sends no type at all.  Hosts are IP addresses so that no test
 * resolves a name, and every test uses its own receiver id because the
 * receiver's StoreRates option is cached.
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

	stream_test_set_db_fetch_cell_prepared_return('');
});

/**
 * Returns the rows stored in stream_metrics_last, keyed by class.field.
 */
function stream_test_collectd_rows(): array {
	$columns = array('provider_id', 'receiver_id', 'host', 'host_id', 'interval_time', 'dstype', 'field', 'class', 'class_index', 'value', 'tags', 'last_observed');
	$rows    = array();

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if ($call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INSERT INTO stream_metrics_last') === 0) {
			foreach (array_chunk($call['params'], count($columns)) as $values) {
				$row = array_combine($columns, $values);

				$rows[$row['class'] . '.' . $row['field']] = $row;
			}
		}
	}

	return $rows;
}

it('names fields after the type instance, the type and the data source', function () {
	expect(stream_collectd_field_name('cpu', 'cpu', 'user', 'value'))->toBe('user')
		->and(stream_collectd_field_name('interface', 'if_octets', '', 'rx'))->toBe('if_octets_rx')
		->and(stream_collectd_field_name('memory', 'memory', 'used', 'value'))->toBe('used')
		->and(stream_collectd_field_name('df', 'df_complex', 'free', 'value'))->toBe('df_complex_free')
		->and(stream_collectd_field_name('load', 'load', '', 'shortterm'))->toBe('load_shortterm')
		->and(stream_collectd_field_name('uptime', 'uptime', '', 'value'))->toBe('uptime');
});

it('stores rates as gauges whatever collectd calls them', function () {
	expect(stream_collectd_effective_type('derive', 1234, false))->toBe('derive')
		->and(stream_collectd_effective_type('counter', '18446744073709551615', false))->toBe('counter')
		->and(stream_collectd_effective_type('absolute', 5, false))->toBe('absolute')
		->and(stream_collectd_effective_type('derive', 1234, true))->toBe('gauge')
		->and(stream_collectd_effective_type('derive', 12.5, false))->toBe('gauge')
		->and(stream_collectd_effective_type('gauge', 3, false))->toBe('gauge');
});

it('keeps raw write_http counters and 64 bit values intact', function () {
	$payload = '[{"values":[1000,18446744073709551615],"dstypes":["derive","derive"],"dsnames":["rx","tx"],"time":1764979200.000,"interval":10.000,"host":"192.0.2.30","plugin":"interface","plugin_instance":"eth0","type":"if_octets","type_instance":""},'
		. '{"values":[0.5,null],"dstypes":["gauge","gauge"],"dsnames":["shortterm","midterm"],"time":1764979200.000,"interval":10.000,"host":"192.0.2.30","plugin":"load","plugin_instance":"","type":"load","type_instance":""}]';

	expect(process_collectd($payload, '198.51.100.1', 101, 3))->toBe(3);

	$rows = stream_test_collectd_rows();

	expect(array_keys($rows))->toEqualCanonicalizing(array('interface.if_octets_rx', 'interface.if_octets_tx', 'load.load_shortterm'))
		->and($rows['interface.if_octets_rx']['dstype'])->toBe('derive')
		->and($rows['interface.if_octets_rx']['class_index'])->toBe('eth0')
		->and($rows['interface.if_octets_rx']['interval_time'])->toBe(10)
		->and($rows['interface.if_octets_tx']['value'])->toBe('18446744073709551615')
		->and($rows['load.load_shortterm']['dstype'])->toBe('gauge');
});

it('stores write_http rates as gauges when the receiver says collectd sends rates', function () {
	stream_test_set_db_fetch_cell_prepared_return('on');

	$payload = '[{"values":[812.4,0],"dstypes":["derive","derive"],"dsnames":["rx","tx"],"time":1764979200.000,"interval":10.000,"host":"192.0.2.30","plugin":"interface","plugin_instance":"eth0","type":"if_octets","type_instance":""}]';

	process_collectd($payload, '198.51.100.1', 102, 3);

	$rows = stream_test_collectd_rows();

	expect($rows['interface.if_octets_rx']['dstype'])->toBe('gauge')
		->and($rows['interface.if_octets_tx']['dstype'])->toBe('gauge');
});

it('reads MQTT messages, taking data source names and types from types.db', function () {
	expect(process_collectd_mqtt('collectd/192.0.2.30/interface-eth0/if_octets', "1764979200.000:1000:2000\0", 103, 4))->toBe(2)
		->and(process_collectd_mqtt('collectd/192.0.2.30/cpu-0/cpu-user', '1764979200.000:51234', 103, 4))->toBe(1);

	$rows = stream_test_collectd_rows();

	expect(array_keys($rows))->toEqualCanonicalizing(array('interface.if_octets_rx', 'interface.if_octets_tx', 'cpu.user'))
		->and($rows['interface.if_octets_tx']['value'])->toBe('2000')
		->and($rows['interface.if_octets_tx']['dstype'])->toBe('derive')
		->and($rows['interface.if_octets_tx']['host'])->toBe('192.0.2.30')
		->and($rows['cpu.user']['class_index'])->toBe('0')
		->and($rows['cpu.user']['last_observed'])->toBe(date('Y-m-d H:i:s', 1764979200));
});

it('rejects the Command format and messages without values', function () {
	$putval = 'PUTVAL "host/load/load" interval=10.000 1764979200.000:0.5:0.4:0.3';

	expect(process_collectd($putval, '198.51.100.1', 104, 3))->toBeFalse()
		->and(process_collectd_mqtt('collectd/192.0.2.30/load/load', '', 104, 4))->toBe(0)
		->and(process_collectd_mqtt('load', '1764979200:1', 104, 4))->toBe(0)
		->and(stream_test_collectd_rows())->toBe(array());
});
