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
 * Unit coverage for native statsd: parsing, etsy-compatible aggregation,
 * idle metrics and emitter classes.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

function stream_test_statsd_rows(array $rows): array {
	$out = array();

	foreach ($rows as $r) {
		$out[$r['class'] . '|' . $r['class_index'] . '|' . $r['field']] = array($r['value'], $r['dstype']);
	}

	return $out;
}

it('parses statsd lines like the statsd daemon', function () {
	$events = stream_statsd_parse("api.hits:1|c|@0.1|#env:prod,host:web01\nhuge:1e999|c\nqueue depth:5|g\nqueue depth:-2|g\nlatency:3|ms:4|ms\nusers:alice|s\nbad line\nx:abc|c\ny:1|q\n/a/b:1|d");

	expect(array_map(function ($e) {
		return array($e['name'], $e['type'], $e['value'], $e['rate'], $e['relative'], $e['tags']);
	}, $events))->toBe(array(
		array('api.hits', 'c', 1.0, 0.1, false, array('env' => 'prod', 'host' => 'web01')),
		array('queue_depth', 'g', 5.0, 1.0, false, array()),
		array('queue_depth', 'g', -2.0, 1.0, true, array()),
		array('latency', 'ms', 3.0, 1.0, false, array()),
		array('latency', 'ms', 4.0, 1.0, false, array()),
		array('users', 's', 'alice', 1.0, false, array()),
		array('-a-b', 'd', 1.0, 1.0, false, array()),
	));

	expect(stream_statsd_detect("api.hits:1|c\n"))->toBeTrue();
	expect(stream_statsd_detect('{"metrics":[]}'))->toBeFalse();
	expect(stream_statsd_peer_address('[2001:db8::1]:5000'))->toBe('2001:db8::1');
});

it('flushes nothing, instead of warning, when the stored senders cannot be read', function () {
	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(array('/FROM stream_statsd_state AS ss/', false));

	expect(stream_statsd_flush_http(1))->toBe(0);

	stream_test_reset_db();
});

it('summarises timers like etsy statsd', function () {
	$stats = stream_statsd_timer_stats(array(10, 1, 9, 2, 8, 3, 7, 4, 6, 5), 20.0, 10.0, array(90, -10));

	expect($stats['count'])->toBe(20.0);
	expect($stats['count_ps'])->toBe(2.0);
	expect($stats['lower'])->toBe(1);
	expect($stats['upper'])->toBe(10);
	expect($stats['mean'])->toBe(5.5);
	expect($stats['median'])->toBe(5.5);
	expect(round($stats['std'], 6))->toBe(round(sqrt(8.25), 6));
	expect($stats['sum'])->toBe(55);
	expect($stats['sum_squares'])->toBe(385);
	expect(array($stats['count_90'], $stats['upper_90'], $stats['sum_90'], $stats['mean_90'], $stats['sum_squares_90']))->toBe(array(9, 9, 45, 5, 285));
	expect(array($stats['count_top10'], $stats['lower_top10'], $stats['sum_top10']))->toBe(array(1, 10, 10));
});

it('aggregates a flush interval and keeps sending idle metrics', function () {
	$state = stream_statsd_state(1000);

	stream_statsd_add($state, stream_statsd_parse("hits:1|c|@0.5\nhits:3|c\ndepth:10|g\ndepth:+5|g\nusers:a|s\nusers:b|s\nusers:a|s\nt:20|ms\nt:40|ms"), 1010);

	$rows = stream_test_statsd_rows(stream_statsd_flush($state, 1060));

	expect($rows['statsd_counter|hits|count'])->toBe(array(5.0, 'absolute'));
	expect($rows['statsd_counter|hits|rate'])->toBe(array(5.0 / 60, 'gauge'));
	expect($rows['statsd_gauge|depth|value'])->toBe(array(15.0, 'gauge'));
	expect($rows['statsd_set|users|count'])->toBe(array(2, 'gauge'));
	expect($rows['statsd_timer|t|count'])->toBe(array(2.0, 'absolute'));
	expect($rows['statsd_timer|t|mean'][0])->toBe(30.0);

	// Idle: counters and sets go to 0, timers report only their count, gauges repeat
	$idle = stream_test_statsd_rows(stream_statsd_flush($state, 1120));

	expect($idle['statsd_counter|hits|count'][0])->toBe(0);
	expect($idle['statsd_set|users|count'][0])->toBe(0);
	expect($idle['statsd_gauge|depth|value'][0])->toBe(15.0);
	expect(array_keys(array_filter($idle, function ($k) {
		return strpos($k, 'statsd_timer|t|') === 0;
	}, ARRAY_FILTER_USE_KEY)))->toBe(array('statsd_timer|t|count', 'statsd_timer|t|count_ps'));

	// Metrics idle for longer than the TTL are forgotten
	expect(stream_statsd_flush($state, 1010 + STREAM_STATSD_IDLE_TTL + 1))->toBe(array());
	expect($state['seen'])->toBe(array());
});

it('adds the catalogued emitter class of a metric', function () {
	$state = stream_statsd_state(0);

	stream_statsd_add($state, stream_statsd_parse("envoy.cluster.backend.upstream_cx_total:4|c\nenvoy.cluster.backend.upstream_cx_active:7|g"), 30);

	$rows = stream_test_statsd_rows(stream_statsd_flush($state, 60));

	expect($rows['envoy.cluster|backend|upstream_cx_total.count'])->toBe(array(4.0, 'absolute'));
	expect($rows['envoy.cluster|backend|upstream_cx_active'])->toBe(array(7.0, 'gauge'));
	expect($rows['statsd_counter|envoy.cluster.backend.upstream_cx_total|count'])->toBe(array(4.0, 'absolute'));
	expect(stream_statsd_emitter('unknown.metric', array()))->toBeNull();
});

it('names a statsd sender over AMQP by its routing key unless it sends a host tag', function () {
	$states   = null;
	$receiver = array('id' => 10, 'provider_id' => 10, 'provider' => 'statsd');

	expect(stream_amqp_dispatch($receiver, "a.hits:1|c\nb.hits:1|c|#host:tagged", 'web07', $states))->toBe(2);
	expect(array_keys($states))->toBe(array('web07', 'tagged'));
	expect(stream_amqp_dispatch(array('provider' => 'unknown') + $receiver, 'x:1|c', 'web07', $states))->toBe(0);
});
