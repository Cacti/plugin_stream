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
 * State keyed by names senders choose is capped, and the tables keyed by
 * them are pruned once senders stop reporting.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	stream_test_reset_db();

	$GLOBALS['__test_cacti_log'] = array();
});

function stream_test_statsd_event(string $name, string $type = 'c', $value = 1.0): array {
	return array('name' => $name, 'type' => $type, 'value' => $value, 'rate' => 1.0, 'relative' => false, 'tags' => array());
}

it('makes room for a new key by dropping the oldest', function () {
	$map = array('a' => 1, 'b' => 2);

	expect(stream_bounded_set($map, 'b', 3, 2))->toBeFalse()
		->and(stream_bounded_set($map, 'c', 4, 2))->toBeTrue()
		->and($map)->toBe(array('b' => 3, 'c' => 4));
});

it('keeps at most STREAM_CACHE_MAX_ENTRIES entries per cache, dropping expired ones first', function () {
	$store = &stream_cache_store();

	stream_cache_set('flood', 'expired', 1, -1);
	stream_cache_set('flood', 'first', 1, 300);

	for ($i = 0; count($store['flood']) < STREAM_CACHE_MAX_ENTRIES; $i++) {
		stream_cache_set('flood', "sender-$i", 1, 300);
	}

	stream_cache_set('flood', 'one-more', 1, 300);

	expect($store['flood'])->toHaveCount(STREAM_CACHE_MAX_ENTRIES)
		->toHaveKey('first')->toHaveKey('one-more')->not->toHaveKey('expired');

	// With nothing expired, the oldest makes room
	stream_cache_set('flood', 'and-another', 1, 300);

	expect($store['flood'])->toHaveCount(STREAM_CACHE_MAX_ENTRIES)->toHaveKey('and-another')->not->toHaveKey('first');

	stream_cache_reset();
});

it('drops statsd events of new metrics and set values beyond the caps, and keeps the others', function () {
	$state  = stream_statsd_state(1000);
	$events = array();

	for ($i = 0; $i < STREAM_STATSD_MAX_METRICS; $i++) {
		$events[] = stream_test_statsd_event("m$i");
	}

	expect(stream_statsd_add($state, $events, 1000))->toBe(0);
	expect(stream_statsd_add($state, array(stream_test_statsd_event('new.metric'), stream_test_statsd_event('m1')), 1001))->toBe(1);
	expect($state['counters'])->not->toHaveKey('new.metric')
		->and($state['counters']['m1'])->toEqual(2);

	$state  = stream_statsd_state(1000);
	$events = array();

	for ($i = 0; $i <= STREAM_STATSD_MAX_SET_VALUES; $i++) {
		$events[] = stream_test_statsd_event('users', 's', "user$i");
	}

	expect(stream_statsd_add($state, $events, 1000))->toBe(1)
		->and($state['sets']['users'])->toHaveCount(STREAM_STATSD_MAX_SET_VALUES);
});

it('aggregates at most STREAM_STATSD_MAX_SENDERS senders in a receiver', function () {
	$states = array();

	for ($i = 0; $i < STREAM_STATSD_MAX_SENDERS; $i++) {
		$states["host$i"] = stream_statsd_state(1000);
	}

	stream_statsd_collect($states, "a:1|c|#host:intruder\nb:1|c|#host:host7", '192.0.2.1', '192.0.2.1', 1000);

	expect($states)->toHaveCount(STREAM_STATSD_MAX_SENDERS)->not->toHaveKey('intruder')
		->and($states['host7']['counters'])->toHaveKey('b');
	expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('dropped 1 events');
});

it('remembers at most STREAM_IOT_MAX_ENTRIES ESPHome discovery configs', function () {
	$discovery = array();

	for ($i = 0; $i <= STREAM_IOT_MAX_ENTRIES; $i++) {
		stream_esphome_discovery($discovery, json_encode(array('stat_t' => "node/sensor/s$i/state", 'unit_of_meas' => 'W')));
	}

	expect($discovery)->toHaveCount(STREAM_IOT_MAX_ENTRIES)
		->not->toHaveKey('node/sensor/s0/state')
		->toHaveKey('node/sensor/s' . STREAM_IOT_MAX_ENTRIES . '/state');
});

it('prunes the senders, links and classes left behind, at least a week old', function () {
	$GLOBALS['__test_db_affected_rows'] = array(5000, 3, 2, 1, 7);

	expect(stream_prune_senders(null, 5000))->toBe(array('hosts' => 5003, 'links' => 3, 'classes' => 7));

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect($sql)->toHaveCount(5);
	expect($sql[0])->toContain('DELETE FROM stream_hosts')->toContain('LIMIT 5000');
	expect($sql[2])->toContain('h.id IS NULL');
	expect($sql[3])->toContain('l.source = "ambiguous"')->toContain('sh.host IS NULL');
	expect($sql[4])->toContain('DELETE FROM stream_classes_detected');
	expect($GLOBALS['__test_db_calls'][0]['params'])->toBe(array(604800));
});
