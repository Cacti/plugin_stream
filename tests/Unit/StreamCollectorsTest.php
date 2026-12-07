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
 * Unit coverage for where a Stream Device belongs: when it moves to the Data
 * Collector that receives it, and when the evidence needs a person.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/collectors.php';
});

function collector_row(int $poller_id, int $run_start, int $last_received, int $batches = 10, string $address = '', int $receiver_id = 0): array {
	return array(
		'poller_id'     => $poller_id,
		'receiver_id'   => $receiver_id > 0 ? $receiver_id : $poller_id,
		'address'       => $address,
		'run_start'     => $run_start,
		'last_received' => $last_received,
		'batches'       => $batches,
	);
}

function collector_decide(array $rows, array $options = array()): array {
	$now     = 100000;
	$device  = ($options['device'] ?? array()) + array('id' => 7, 'poller_id' => 1, 'disabled' => '', 'stream_timeout' => 0);
	$pollers = $options['pollers'] ?? array(1 => array('name' => 'Main', 'disabled' => ''), 2 => array('name' => 'Remote', 'disabled' => ''), 3 => array('name' => 'Edge', 'disabled' => ''));

	return stream_collector_decide($device, $rows, $pollers, $options['receivers'] ?? array(), 300, $options['moves'] ?? 0, 3, $options['auto_move'] ?? true, $now, $options['previous'] ?? 'ok', $options['since'] ?? 0);
}

it('keeps a Device on the Data Collector that receives it', function () {
	$decision = collector_decide(array(collector_row(1, 90000, 99990)));

	expect($decision['state'])->toBe('ok');
});

it('moves a Device once only another Data Collector receives it', function () {
	// Main last heard from it ten minutes ago; Remote has for five minutes
	$decision = collector_decide(array(
		collector_row(1, 50000, 99400),
		collector_row(2, 99700, 99990, 6),
	));

	expect($decision)->toBe(array('state' => 'move', 'target' => 2, 'detail' => 'Moved to Data Collector Remote'));
});

it('moves a Device as soon as its old Data Collector stops, within the timeout', function () {
	// Main heard from it every 50 seconds until 350 seconds ago
	$decision = collector_decide(array(
		collector_row(1, 50000, 99650, 1000),
		collector_row(2, 99660, 99990, 6),
	));

	expect($decision['state'])->toBe('move');
	expect($decision['target'])->toBe(2);
});

it('waits for a second batch before moving', function () {
	$decision = collector_decide(array(
		collector_row(1, 50000, 99400),
		collector_row(2, 99990, 99990, 1),
	));

	expect($decision['state'])->toBe('moving');
	expect($decision['target'])->toBe(2);
});

it('checks two Data Collectors receiving a Device before escalating', function () {
	$rows = array(
		collector_row(1, 50000, 99990, 100, '10.0.0.5'),
		collector_row(2, 99000, 99995, 30, '10.0.0.5'),
	);

	$first = collector_decide($rows);
	$soon  = collector_decide($rows, array('previous' => 'overlap', 'since' => 99900));
	$later = collector_decide($rows, array('previous' => 'overlap', 'since' => 99700));

	expect($first['state'])->toBe('overlap');
	expect(stream_collector_escalated('overlap'))->toBeFalse();
	expect($soon['state'])->toBe('overlap');
	expect($later['state'])->toBe('dual');
	expect($later['target'])->toBe(0);
	expect(stream_collector_escalated('dual'))->toBeTrue();
});

it('escalates two senders that report the same name', function () {
	$decision = collector_decide(array(
		collector_row(1, 50000, 99990, 100, '10.0.0.5'),
		collector_row(2, 99000, 99995, 30, '10.0.9.9'),
	), array('previous' => 'overlap', 'since' => 99000));

	expect($decision['state'])->toBe('identity');
	expect($decision['detail'])->toContain('10.0.0.5')->toContain('10.0.9.9');
});

it('escalates receivers on two Data Collectors that share a broker topic', function () {
	$receivers = array(
		11 => array('server' => 'mqtt.example.com', 'port' => 1883, 'topic' => 'telegraf'),
		12 => array('server' => 'mqtt.example.com', 'port' => 1883, 'topic' => 'telegraf'),
	);

	$decision = collector_decide(array(
		collector_row(1, 50000, 99990, 100, '', 11),
		collector_row(2, 99000, 99995, 30, '', 12),
	), array('receivers' => $receivers, 'previous' => 'dual', 'since' => 99000));

	expect($decision['state'])->toBe('shared_broker');
});

it('does not escalate a sender that briefly reported elsewhere and came back', function () {
	// Remote heard from it for a minute, 15 minutes ago, within a one hour timeout
	$decision = collector_decide(array(
		collector_row(1, 50000, 99990, 1000),
		collector_row(2, 99000, 99060, 3),
	), array('device' => array('stream_timeout' => 3600), 'previous' => 'overlap', 'since' => 99000));

	expect($decision['state'])->toBe('ok');
});

it('follows a sender that reports less often than the grace period', function () {
	// Every 600 seconds to Remote, with a 30 minute Device timeout
	$decision = collector_decide(array(
		collector_row(1, 10000, 98500, 100),
		collector_row(2, 98200, 99400, 3),
	), array('device' => array('stream_timeout' => 1800)));

	expect($decision['state'])->toBe('move');
	expect($decision['target'])->toBe(2);
});

it('stops moving a Device that moves too often', function () {
	$decision = collector_decide(array(
		collector_row(1, 50000, 99400),
		collector_row(2, 99700, 99990, 6),
	), array('moves' => 3));

	expect($decision['state'])->toBe('flapping');
	expect(stream_collector_escalated('flapping'))->toBeTrue();
});

it('does not move a Device to a disabled or unknown Data Collector', function () {
	$disabled = collector_decide(array(collector_row(2, 99700, 99990, 6)), array(
		'pollers' => array(1 => array('name' => 'Main', 'disabled' => ''), 2 => array('name' => 'Remote', 'disabled' => 'on')),
	));

	$unknown = collector_decide(array(collector_row(9, 99700, 99990, 6)));

	expect($disabled['state'])->toBe('collector_disabled');
	expect($unknown['state'])->toBe('collector_missing');
});

it('flags a needed move when automatic moves are off', function () {
	$decision = collector_decide(array(collector_row(2, 99700, 99990, 6)), array('auto_move' => false));

	expect($decision['state'])->toBe('move_off');
	expect($decision['target'])->toBe(2);
});

it('leaves silent and disabled Devices alone', function () {
	$silent   = collector_decide(array(collector_row(2, 90000, 99000)));
	$disabled = collector_decide(array(collector_row(2, 99700, 99990, 6)), array('device' => array('disabled' => 'on')));

	expect($silent['state'])->toBe('ok');
	expect($disabled['state'])->toBe('ok');
});
it('discards the values of a disabled Device and keeps a reporting Device on its own collector', function () {
	$GLOBALS['__test_db_fetch_row_prepared_return'] = array('poller_id' => 1, 'disabled' => 'on', 'state' => 'ok');
	$disabled = stream_collector_accepts(9001, 1);

	$GLOBALS['__test_db_fetch_row_prepared_return'] = array('poller_id' => 2, 'disabled' => '', 'state' => 'dual');
	$other = stream_collector_accepts(9002, 1);
	$own   = stream_collector_accepts(9002, 2);

	$GLOBALS['__test_db_fetch_row_prepared_return'] = array('poller_id' => 2, 'disabled' => '', 'state' => 'moving');
	$moving = stream_collector_accepts(9003, 1);

	unset($GLOBALS['__test_db_fetch_row_prepared_return']);

	expect($disabled)->toBe('disabled');
	expect($other)->toBe('exclusive');
	expect($own)->toBe('store');
	expect($moving)->toBe('store');
});