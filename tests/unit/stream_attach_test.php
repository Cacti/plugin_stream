<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for senders attached to existing, polled Devices: how they
 * are found, when none or several match, and which telemetry graphs would
 * repeat SNMP ones.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/attach.php';
});

it('finds Devices by hostname, description and SNMP system name, also as the first label of a qualified name', function () {
	expect(stream_attach_where('hostname', 'asr9k-pe1'))->toBe(array('((h.hostname = ? OR h.hostname LIKE ?))', array('asr9k-pe1', 'asr9k-pe1.%')));
	expect(stream_attach_where('description', 'asr9k-pe1'))->toBe(array('(h.description = ?)', array('asr9k-pe1')));
	expect(stream_attach_where('sysname', 'asr9k-pe1'))->toBe(array('((h.snmp_sysName = ? OR h.snmp_sysName LIKE ?))', array('asr9k-pe1', 'asr9k-pe1.%')));

	list($sql, $args) = stream_attach_where('any', 'n9k_leaf%1');

	expect($sql)->toBe('((h.hostname = ? OR h.hostname LIKE ?) OR h.description = ? OR (h.snmp_sysName = ? OR h.snmp_sysName LIKE ?))');
	// LIKE wildcards in a name are matched literally
	expect($args)->toBe(array('n9k_leaf%1', 'n9k\_leaf\%1.%', 'n9k_leaf%1', 'n9k_leaf%1', 'n9k\_leaf\%1.%'));

	expect(stream_attach_where('bogus', 'x'))->toBe(array('0 = 1', array()));
});

it('attaches to the one Device that matches, by a rule first and then by the setting', function () {
	$calls  = array();
	$finder = function ($column, $value) use (&$calls) {
		$calls[] = array($column, $value);

		return array('asr9k-pe1' => array(12), 'pe1.nyc' => array(31, 31), 'twin' => array(5, 9))[$value] ?? array();
	};

	$none = array('attach_match' => '', 'attach_value' => '');
	$rule = array('attach_match' => 'sysname', 'attach_value' => 'pe1.nyc');

	expect(stream_attach_resolve('asr9k-pe1', $none, 'extended', '', $finder))->toBe(array('host_id' => 12, 'ids' => array(12), 'rule' => false, 'ambiguous' => false));
	expect($calls)->toBe(array(array('any', 'asr9k-pe1')));

	// A rule looks by its own column and value, and the same Device found twice is one Device
	expect(stream_attach_resolve('asr9k-pe1', $rule, 'off', '', $finder))->toBe(array('host_id' => 31, 'ids' => array(31), 'rule' => true, 'ambiguous' => false));

	// Several Devices: none is chosen
	expect(stream_attach_resolve('twin', $none, 'extended', '', $finder))->toBe(array('host_id' => 0, 'ids' => array(5, 9), 'rule' => false, 'ambiguous' => true));

	// ...unless exactly one of them is polled at the sender's own address
	$hostnames = function ($ids) {
		return array(5 => 'twin', 9 => '192.0.2.9');
	};

	expect(stream_attach_resolve('twin', $none, 'extended', '', $finder, '192.0.2.9', $hostnames))->toBe(array('host_id' => 9, 'ids' => array(5, 9), 'rule' => false, 'ambiguous' => false));
	expect(stream_attach_resolve('twin', $none, 'extended', '', $finder, '192.0.2.7', $hostnames)['ambiguous'])->toBeTrue();

	// No match leaves the sender to become a Stream Device
	expect(stream_attach_resolve('web01', $none, 'extended', '', $finder)['host_id'])->toBe(0);
	expect(stream_attach_resolve('web01', $none, 'extended', '', $finder)['ambiguous'])->toBeFalse();
});

it('does not look further when attaching is off or by hostname only, or the sender was detached by hand', function () {
	$calls  = 0;
	$finder = function ($column, $value) use (&$calls) {
		$calls++;

		return array(12);
	};

	$none = array('attach_match' => '', 'attach_value' => '');

	// By hostname or address is the plain lookup every sender already makes
	expect(stream_attach_resolve('asr9k-pe1', $none, 'hostname', '', $finder)['host_id'])->toBe(0);
	expect(stream_attach_resolve('asr9k-pe1', $none, 'off', '', $finder)['host_id'])->toBe(0);
	expect(stream_attach_resolve('asr9k-pe1', array('attach_match' => 'any', 'attach_value' => 'asr9k-pe1'), 'extended', 'detached', $finder)['host_id'])->toBe(0);
	expect($calls)->toBe(0);

	// An earlier ambiguous match is looked at again, so renaming a Device resolves it
	expect(stream_attach_resolve('asr9k-pe1', $none, 'extended', 'ambiguous', $finder)['host_id'])->toBe(12);
});

it('leaves out interface graphs only on Devices that already have an SNMP interface query', function () {
	$interface = array('overlaps' => 'snmp_interface');
	$snmp      = array(array('name' => 'SNMP - Interface Statistics', 'xml_path' => '<path_cacti>/resource/snmp_queries/interface.xml'));
	$other     = array(array('name' => 'Host MIB - Processor', 'xml_path' => '<path_cacti>/resource/host_mib/hrprocessor.xml'));

	expect(stream_query_overlaps($interface, $snmp))->toBeTrue();
	expect(stream_query_overlaps($interface, $other))->toBeFalse();
	expect(stream_query_overlaps(array(), $snmp))->toBeFalse();
});

it('marks every interface Stream data query as repeating SNMP interface graphs, and no other', function () {
	$overlapping = array();

	foreach (glob(__DIR__ . '/../../resource/stream_queries/*.xml') as $file) {
		$xml = simplexml_load_file($file);

		if ((string) $xml->stream->overlaps == 'snmp_interface') {
			$overlapping[] = basename($file, '.xml');
		}
	}

	sort($overlapping);

	expect($overlapping)->toBe(array(
		'cisco_mdt_nx_intf',
		'cisco_mdt_xe_if',
		'cisco_mdt_xe_if_stats',
		'cisco_mdt_xr_counters',
		'cisco_mdt_xr_counters_all',
		'cisco_mdt_xr_rate',
		'collectd_interface',
		'openconfig_gnmi_oc_interface_casts',
		'openconfig_gnmi_oc_interfaces',
		'otlp_network',
		'telegraf_net',
		'telegraf_win_net',
	));
});

it('never lets a receiver with an old Device cached undo a link made by hand or a detach', function () {
	$links = function () {
		return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'db_execute_prepared' && strpos($call['sql'], 'INTO stream_host_links') !== false;
		}));
	};

	// Device 9 is polled
	stream_test_set_db_fetch_cell_prepared_return('2');

	foreach (array('manual', 'rule', 'detached') as $n => $source) {
		$GLOBALS['__test_db_calls'] = array();
		$GLOBALS['__test_db_fetch_row_prepared_return'] = array('host' => 'r1', 'host_id' => 5, 'source' => $source, 'host_template_ids' => '');

		stream_attach_ensure(9, 'r' . $n, 0);

		expect($links())->toBe(array());
	}

	// A link found by name follows the sender to the Device it now reaches
	$GLOBALS['__test_db_calls'] = array();
	$GLOBALS['__test_db_fetch_row_prepared_return'] = array('host' => 'r9', 'host_id' => 5, 'source' => 'match', 'host_template_ids' => '');

	stream_attach_ensure(9, 'r9', 0);

	expect($links())->toHaveCount(1);
	expect($links()[0]['params'])->toBe(array('r9', 9, 'match', 0));

	$GLOBALS['__test_db_fetch_row_prepared_return'] = array();
	stream_test_set_db_fetch_cell_prepared_return('');
});