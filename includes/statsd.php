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

require_once(__DIR__ . '/notifications.php');

/*
 * Native statsd.  Senders send raw events, <name>:<value>|<type>[|@<rate>]
 * [|#<tag>:<value>,...], which are aggregated per sender and flush interval
 * the way the etsy statsd daemon does (see catalogue/statsd.json).  The UDP
 * and MQTT receivers aggregate in memory; HTTPS requests are stateless, so
 * their aggregation state is kept in stream_statsd_state and flushed by the
 * Stream poller.
 *
 * An aggregation state is an array of:
 *   since    - when the interval started
 *   address  - the sender's address, when known
 *   counters - name => sum of value/rate
 *   gauges   - name => value, kept between flushes
 *   timers   - type (ms, h, d) => name => ['values' => [...], 'count' => scaled count]
 *   sets     - name => value => true
 *   tags     - name => tags of its last event
 *   seen     - type|name => when it last had events, for idle metrics
 */

/* how long idle counters, timers and sets are sent as 0 and gauges repeated */
define('STREAM_STATSD_IDLE_TTL', 3600);

/* timers keep at most this many values per flush for their statistics */
define('STREAM_STATSD_MAX_VALUES', 10000);

/*
 * Metric names, set values and senders are chosen by senders, so the state
 * of a receiver is capped: events of a metric, set value or sender beyond
 * these limits are dropped and logged until older ones go idle.
 */
define('STREAM_STATSD_MAX_METRICS', 10000);
define('STREAM_STATSD_MAX_SET_VALUES', 10000);
define('STREAM_STATSD_MAX_SENDERS', 1000);

/**
 * Cleans a metric name the way etsy statsd does.
 *
 * @param string $name The name as received.
 *
 * @return string The name: whitespace becomes _, / becomes -, and anything
 *                outside [A-Za-z0-9_.;=-] is removed.
 */
function stream_statsd_sanitize(string $name): string {
	$name = preg_replace('/\s+/', '_', $name);
	$name = str_replace('/', '-', $name);

	return preg_replace('/[^A-Za-z0-9_.;=\-]/', '', $name);
}

/**
 * Parses statsd lines.
 *
 * @param string $payload One or more lines.
 *
 * @return array Events of name, type (c, g, ms, h, d or s), value (a float,
 *               or a string for sets), rate, relative (a gauge +/- change)
 *               and tags.  Malformed lines and values are skipped.
 */
function stream_statsd_parse(string $payload): array {
	$events = array();

	foreach (preg_split('/\r?\n/', $payload) as $line) {
		$line = trim($line);

		if ($line === '' || strpos($line, ':') === false) {
			continue;
		}

		$name = stream_statsd_sanitize(substr($line, 0, strpos($line, ':')));
		$rest = substr($line, strpos($line, ':') + 1);
		$tags = array();

		if ($name === '') {
			continue;
		}

		// DogStatsD tags (|#name:value,...) end the line and hold colons of their own
		$pos = strpos($rest, '|#');

		if ($pos !== false) {
			foreach (explode(',', substr($rest, $pos + 2)) as $tag) {
				$kv = explode(':', $tag, 2);

				if ($kv[0] !== '') {
					$tags[$kv[0]] = $kv[1] ?? '';
				}
			}

			$rest = substr($rest, 0, $pos);
		}

		// name:1|c:2|c joins several values; each part keeps its own type and options
		foreach (explode(':', $rest) as $part) {
			$fields = explode('|', $part);

			if (cacti_sizeof($fields) < 2) {
				continue;
			}

			$value = trim($fields[0]);
			$type  = strtolower(trim($fields[1]));
			$rate  = 1.0;

			if (!in_array($type, array('c', 'g', 'ms', 'h', 'd', 's'), true)) {
				continue;
			}

			foreach (array_slice($fields, 2) as $option) {
				if (strpos($option, '@') === 0 && is_numeric(substr($option, 1))) {
					$rate = (float) substr($option, 1);
				}
			}

			if ($rate <= 0 || $rate > 1) {
				$rate = 1.0;
			}

			if ($type == 's') {
				if ($value === '') {
					continue;
				}
			} elseif (!is_numeric($value) || !is_finite((float) $value)) {
				continue;
			}

			$events[] = array(
				'name'     => $name,
				'type'     => $type,
				'value'    => $type == 's' ? $value : (float) $value,
				'rate'     => $rate,
				'relative' => $type == 'g' && ($value[0] == '+' || $value[0] == '-'),
				'tags'     => $tags,
			);
		}
	}

	return $events;
}

/**
 * A new, empty aggregation state.
 *
 * @param int $now The start of the interval.
 *
 * @return array The state.
 */
function stream_statsd_state(int $now): array {
	return array(
		'since'    => $now,
		'address'  => '',
		'counters' => array(),
		'gauges'   => array(),
		'timers'   => array(),
		'sets'     => array(),
		'tags'     => array(),
		'seen'     => array(),
	);
}

/**
 * Adds events to an aggregation state.  Events of a new metric beyond
 * STREAM_STATSD_MAX_METRICS, and new values of a set beyond
 * STREAM_STATSD_MAX_SET_VALUES, are dropped.
 *
 * @param array $state  The state.
 * @param array $events Events from stream_statsd_parse().
 * @param int   $now    The time they arrived.
 *
 * @return int The number of events dropped.
 */
function stream_statsd_add(array &$state, array $events, int $now): int {
	$dropped = 0;

	foreach ($events as $e) {
		$name = $e['name'];
		$seen = $e['type'] . '|' . $name;

		if (!isset($state['seen'][$seen]) && cacti_sizeof($state['seen']) >= STREAM_STATSD_MAX_METRICS) {
			$dropped++;

			continue;
		}

		switch ($e['type']) {
			case 'c':
				$state['counters'][$name] = ($state['counters'][$name] ?? 0) + $e['value'] / $e['rate'];

				break;
			case 'g':
				$state['gauges'][$name] = $e['relative'] ? ($state['gauges'][$name] ?? 0) + $e['value'] : $e['value'];

				break;
			case 's':
				$value = (string) $e['value'];

				if (!isset($state['sets'][$name][$value]) && cacti_sizeof($state['sets'][$name] ?? []) >= STREAM_STATSD_MAX_SET_VALUES) {
					$dropped++;

					break;
				}

				$state['sets'][$name][$value] = true;

				break;
			default:
				$timer = &$state['timers'][$e['type']][$name];

				if (!isset($timer)) {
					$timer = array('values' => array(), 'count' => 0);
				}

				if (cacti_sizeof($timer['values']) < STREAM_STATSD_MAX_VALUES) {
					$timer['values'][] = $e['value'];
				}

				$timer['count'] += 1 / $e['rate'];

				unset($timer);
		}

		if (cacti_sizeof($e['tags'])) {
			$state['tags'][$name] = $e['tags'];
		}

		$state['seen'][$seen] = $now;
	}

	return $dropped;
}

/**
 * Logs, once an hour per receiver, that statsd events were dropped at a cap.
 *
 * @param int    $dropped  The number dropped.
 * @param string $receiver The receiver, for the log and the debounce key.
 * @param string $what     What reached its cap.
 *
 * @return void
 */
function stream_statsd_log_dropped(int $dropped, string $receiver, string $what): void {
	if ($dropped > 0 && stream_notify('stream_statsd_cap', $receiver . ':' . md5($what))) {
		cacti_log(sprintf('WARNING: Stream statsd receiver %s dropped %d events: %s.', $receiver, $dropped, $what), false, 'STREAM');
	}
}

/**
 * Summarises the values of a timer, histogram or distribution as etsy statsd
 * does (lib/process_metrics.js).
 *
 * @param array $values      The values received in the interval.
 * @param float $count       The number of values, scaled by the sample rate.
 * @param float $interval    The interval in seconds.
 * @param array $percentiles The percent thresholds, such as 90.
 *
 * @return array Statistic name => value.
 */
function stream_statsd_timer_stats(array $values, float $count, float $interval, array $percentiles): array {
	$stats = array(
		'count'    => $count,
		'count_ps' => $interval > 0 ? $count / $interval : 0,
	);

	$n = cacti_sizeof($values);

	if (!$n) {
		return $stats;
	}

	sort($values, SORT_NUMERIC);

	$cumulative = array();
	$squares    = array();
	$sum        = 0;
	$sum_sq     = 0;

	foreach ($values as $i => $v) {
		$sum         += $v;
		$sum_sq      += $v * $v;
		$cumulative[] = $sum;
		$squares[]    = $sum_sq;
	}

	$mean = $sum / $n;
	$mid  = intdiv($n, 2);
	$var  = 0;

	foreach ($values as $v) {
		$var += ($v - $mean) * ($v - $mean);
	}

	$stats += array(
		'lower'       => $values[0],
		'upper'       => $values[$n - 1],
		'mean'        => $mean,
		'median'      => $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2,
		'std'         => sqrt($var / $n),
		'sum'         => $sum,
		'sum_squares' => $sum_sq,
	);

	foreach ($percentiles as $pct) {
		$within = (int) round(abs($pct) / 100 * $n);

		if ($within == 0) {
			continue;
		}

		$key = str_replace('.', '_', (string) abs($pct));

		if ($pct > 0) {
			$psum  = $cumulative[$within - 1];
			$psq   = $squares[$within - 1];
			$bound = $values[$within - 1];
			$label = $key;
			$limit = 'upper_';
		} else {
			$psum  = $sum - ($n > $within ? $cumulative[$n - $within - 1] : 0);
			$psq   = $sum_sq - ($n > $within ? $squares[$n - $within - 1] : 0);
			$bound = $values[$n - $within];
			$label = 'top' . $key;
			$limit = 'lower_';
		}

		$stats['count_' . $label]       = $within;
		$stats['mean_' . $label]        = $psum / $within;
		$stats[$limit . $label]         = $bound;
		$stats['sum_' . $label]         = $psum;
		$stats['sum_squares_' . $label] = $psq;
	}

	return $stats;
}

/**
 * Finds the emitter class of a metric name, the longest catalogued class
 * that is a dot separated prefix of it, such as envoy.cluster.
 *
 * @param string $name The metric name.
 * @param array  $tags Its tags.
 *
 * @return array|null Array of class, index (the instance) and leaf (the
 *                    rest of the name), or null when no emitter class fits.
 */
function stream_statsd_emitter(string $name, array $tags): ?array {
	static $classes = null;

	if ($classes === null) {
		$classes = array();

		foreach (stream_catalogue_load('statsd')['classes'] ?? array() as $class) {
			if (strpos($class['class'], 'statsd_') !== 0) {
				$classes[$class['class']] = $class;
			}
		}

		uksort($classes, function ($a, $b) {
			return strlen($b) - strlen($a);
		});
	}

	foreach ($classes as $prefix => $class) {
		if ($name !== $prefix && strpos($name, $prefix . '.') !== 0) {
			continue;
		}

		$rest  = (string) substr($name, strlen($prefix) + 1);
		$index = (string) ($class['index'] ?? '');

		if ($index === '' || isset($tags[$index])) {
			return array('class' => $prefix, 'index' => $index !== '' ? (string) $tags[$index] : '', 'leaf' => $rest);
		}

		// The instance is the text between the class and a catalogued field
		foreach ($class['fields'] ?? array() as $field) {
			$leaf = preg_replace('/\.(count|mean|median|upper|upper_90)$/', '', $field['field']);

			if ($leaf !== '' && substr($rest, -strlen($leaf) - 1) === '.' . $leaf) {
				return array('class' => $prefix, 'index' => substr($rest, 0, -strlen($leaf) - 1), 'leaf' => $leaf);
			}
		}

		$parts = explode('.', $rest, 2);

		return array('class' => $prefix, 'index' => $parts[0], 'leaf' => $parts[1] ?? '');
	}

	return null;
}

/**
 * Ends an aggregation interval.
 *
 * @param array $state The state; counters, timers and sets are emptied and
 *                     metrics idle for longer than STREAM_STATSD_IDLE_TTL
 *                     are forgotten.
 * @param int   $now   The end of the interval.
 *
 * @return array Rows of class, class_index, field, value, dstype and tags.
 *               Each metric gives rows of its generic class (statsd_counter
 *               and so on, indexed by the metric name) and, when it has one,
 *               of its emitter class.
 */
function stream_statsd_flush(array &$state, int $now): array {
	$interval = max(1, $now - (int) $state['since']);
	$classes  = array('c' => 'statsd_counter', 'g' => 'statsd_gauge', 's' => 'statsd_set',
		'ms' => 'statsd_timer', 'h' => 'statsd_histogram', 'd' => 'statsd_distribution');
	$stats    = array();

	foreach ($state['seen'] as $key => $last) {
		list($type, $name) = explode('|', $key, 2);

		if ($now - $last > STREAM_STATSD_IDLE_TTL) {
			unset($state['seen'][$key], $state['tags'][$name]);

			if ($type == 'g') {
				unset($state['gauges'][$name]);
			}

			continue;
		}

		switch ($type) {
			case 'c':
				$count = $state['counters'][$name] ?? 0;
				$stats[] = array($type, $name, array('count' => $count, 'rate' => $count / $interval));

				break;
			case 'g':
				$stats[] = array($type, $name, array('value' => $state['gauges'][$name]));

				break;
			case 's':
				$stats[] = array($type, $name, array('count' => cacti_sizeof($state['sets'][$name] ?? array())));

				break;
			default:
				$timer = $state['timers'][$type][$name] ?? array('values' => array(), 'count' => 0);
				$stats[] = array($type, $name, stream_statsd_timer_stats($timer['values'], (float) $timer['count'], $interval, $type == 'd' ? array(90, 95, 99) : array(90)));
		}
	}

	$rows = array();

	foreach ($stats as list($type, $name, $values)) {
		$class = $classes[$type];
		$tags  = $state['tags'][$name] ?? array();

		foreach ($values as $stat => $value) {
			$entry  = stream_catalogue_field('statsd', $class, $stat);
			$rows[] = array(
				'class'       => $class,
				'class_index' => $name,
				'field'       => $stat,
				'value'       => $value,
				'dstype'      => strtolower($entry['type'] ?? 'gauge'),
				'tags'        => $tags,
			);
		}

		$emitter = stream_statsd_emitter($name, $tags);

		if ($emitter !== null && !($type == 'g' && $emitter['leaf'] === '')) {
			foreach ($values as $stat => $value) {
				$field  = $type == 'g' ? $emitter['leaf'] : ($emitter['leaf'] !== '' ? $emitter['leaf'] . '.' . $stat : $stat);
				$entry  = stream_catalogue_field('statsd', $emitter['class'], $field);

				if (!cacti_sizeof($entry)) {
					$entry = stream_catalogue_field('statsd', $class, $stat);
				}

				$rows[] = array(
					'class'       => $emitter['class'],
					'class_index' => $emitter['index'],
					'field'       => $field,
					'value'       => $value,
					'dstype'      => strtolower($entry['type'] ?? 'gauge'),
					'tags'        => $tags,
				);
			}
		}
	}

	$state['since']    = $now;
	$state['counters'] = array();
	$state['timers']   = array();
	$state['sets']     = array();

	return $rows;
}

/**
 * Stores the rows of a flush as the values of one sender.
 *
 * @param array  $rows        Rows from stream_statsd_flush().
 * @param string $host        The sender, as its Device is named.
 * @param string $address     The sender's address, or ''.
 * @param int    $receiver_id The receiver.
 * @param int    $provider_id The provider.
 * @param int    $now         The end of the interval.
 *
 * @return int The number of values stored.
 */
function stream_statsd_store(array $rows, string $host, string $address, int $receiver_id, int $provider_id, int $now): int {
	if (!cacti_sizeof($rows)) {
		return 0;
	}

	stream_sender_address($address);

	$saves   = array();
	$host_id = stream_receiver_lookup_host_id($receiver_id, $host);

	foreach ($rows as $row) {
		$value = stream_numeric_value($row['value']);

		if ($value === null) {
			continue;
		}

		$saves[] = array(
			'sequence'      => 0,
			'provider_id'   => $provider_id,
			'receiver_id'   => $receiver_id,
			'host'          => $host,
			'host_id'       => $host_id,
			'class'         => $row['class'],
			'class_index'   => $row['class_index'],
			'tags'          => (string) json_encode($row['tags'], JSON_INVALID_UTF8_SUBSTITUTE),
			'time'          => $now,
			'date_observed' => date('Y-m-d H:i:s', $now),
			'field'         => $row['field'],
			'value'         => $value,
			'dstype'        => $row['dstype'],
			'scale'         => 1,
		);
	}

	stream_detect_templates_and_store($saves);
	stream_track_device_status($host, $provider_id);

	return cacti_sizeof($saves);
}

/**
 * The sender an event belongs to: its host tag when it has one, otherwise
 * the address it came from.
 *
 * @param array  $event   The event.
 * @param string $default The address or MQTT topic host.
 *
 * @return string The sender.
 */
function stream_statsd_sender(array $event, string $default): string {
	$host = $event['tags']['host'] ?? ($event['tags']['hostname'] ?? $default);

	return substr((string) $host, 0, 64);
}

/**
 * Groups statsd events by sender, leaving out senders the receiver's
 * Allowed Devices do not cover, so they never take one of the
 * STREAM_STATSD_MAX_SENDERS aggregation slots.  Storing checks the
 * receiver policy again.
 *
 * @param array  $events      The parsed events.
 * @param string $default     The sender of events without a host tag.
 * @param int    $receiver_id The receiver, or 0 to allow every sender.
 *
 * @return array Sender => events.
 */
function stream_statsd_allowed_groups(array $events, string $default, int $receiver_id): array {
	$patterns = $receiver_id > 0 ? (string) (stream_receiver_policy($receiver_id)['allowed_hosts'] ?? '') : '';
	$groups   = array();
	$refused  = array();

	foreach ($events as $e) {
		$host = stream_statsd_sender($e, $default);

		if (isset($refused[$host]) || !stream_host_allowed($host, $patterns)) {
			$refused[$host] = true;

			continue;
		}

		$groups[$host][] = $e;
	}

	if (cacti_sizeof($refused) && stream_notify('stream_refused', $receiver_id)) {
		cacti_log(sprintf('WARNING: Stream Receiver %d dropped statsd events of %d Device names that its Allowed Devices do not cover, such as %s', $receiver_id, cacti_sizeof($refused), stream_log_safe((string) key($refused))), false, 'STREAM');
	}

	return $groups;
}

/**
 * Aggregates statsd lines in memory for the UDP and MQTT receivers.
 *
 * @param array  $states  Sender => state, updated.
 * @param string $payload The lines.
 * @param string $sender  The default sender (address or topic host).
 * @param string $address The address the lines came from, or ''.
 * @param int    $now     The time they arrived.
 * @param int    $receiver_id The UDP receiver, whose Allowed Networks are
 *                            checked for each packet before it is merged.
 *
 * @return int The number of events.
 */
function stream_statsd_collect(array &$states, string $payload, string $sender, string $address, int $now, int $receiver_id = 0): int {
	// Aggregates keep only the latest address, so a packet is checked before it is merged
	if ($address !== '' && $receiver_id > 0 && !stream_address_allowed($address, (string) (stream_receiver_policy($receiver_id)['allowed_networks'] ?? ''))) {
		if (stream_notify('stream_refused_network', $receiver_id)) {
			cacti_log(sprintf('WARNING: Stream Receiver %d dropped statsd packets from %s, which is outside its Allowed Networks', $receiver_id, $address), false, 'STREAM');
		}

		return 0;
	}

	$events = stream_statsd_parse($payload);
	$groups = stream_statsd_allowed_groups($events, $sender, $receiver_id);

	$dropped = 0;
	$senders = 0;

	foreach ($groups as $host => $list) {
		if (!isset($states[$host])) {
			if (cacti_sizeof($states) >= STREAM_STATSD_MAX_SENDERS) {
				$senders += cacti_sizeof($list);

				continue;
			}

			$states[$host] = stream_statsd_state($now);
		}

		if ($address !== '') {
			$states[$host]['address'] = $address;
		}

		$dropped += stream_statsd_add($states[$host], $list, $now);
	}

	stream_statsd_log_dropped($senders, 'UDP/MQTT/AMQP', sprintf('it already aggregates %d senders', STREAM_STATSD_MAX_SENDERS));
	stream_statsd_log_dropped($dropped, 'UDP/MQTT/AMQP', sprintf('a sender reached %d metrics or a set %d values', STREAM_STATSD_MAX_METRICS, STREAM_STATSD_MAX_SET_VALUES));

	return cacti_sizeof($events);
}

/**
 * Flushes the in-memory states of the UDP and MQTT receivers.
 *
 * @param array $states      Sender => state, updated.
 * @param int   $receiver_id The receiver.
 * @param int   $provider_id The provider.
 * @param int   $now         The end of the interval.
 *
 * @return int The number of values stored.
 */
function stream_statsd_flush_all(array &$states, int $receiver_id, int $provider_id, int $now): int {
	$stored = 0;

	foreach ($states as $host => &$state) {
		$rows    = stream_statsd_flush($state, $now);
		$stored += stream_statsd_store($rows, (string) $host, (string) $state['address'], $receiver_id, $provider_id, $now);

		if (!cacti_sizeof($state['seen'])) {
			unset($states[$host]);
		}
	}
	unset($state);

	return $stored;
}

/**
 * The most memory that parsing statsd lines and adding them to a sender's
 * state can take.  Every event has a : and a |, and a tag ends with a comma.
 *
 * @param string $payload The lines.
 *
 * @return int Bytes.
 */
function stream_statsd_memory(string $payload): int {
	return 18 * strlen($payload) + 1200 * min(substr_count($payload, ':'), substr_count($payload, '|'))
		+ 60 * (substr_count($payload, ':') + substr_count($payload, '|') + substr_count($payload, "\n")) + 160 * substr_count($payload, ',');
}

/**
 * Makes sure that the next step with a sender's state has enough memory, and
 * ends the transaction when it has not.
 *
 * @param int $bytes What the step can take at most.
 *
 * @return void
 *
 * @throws LengthException When there is less.
 */
function stream_statsd_reserve(int $bytes): void {
	try {
		stream_memory_reserve($bytes);
	} catch (LengthException $e) {
		db_execute('ROLLBACK');

		throw $e;
	}
}

/**
 * Adds statsd lines posted over HTTPS to the stored aggregation state of
 * their senders.  Each sender's state row is locked while it is updated, so
 * concurrent requests do not lose events.
 *
 * @param string $payload     The lines.
 * @param string $address     The client address.
 * @param array  $receiver    The receiver.
 *
 * @return int The number of events.
 */
function stream_statsd_http(string $payload, string $address, array $receiver): int {
	stream_memory_reserve(stream_statsd_memory($payload));

	$now    = time();
	$events = stream_statsd_parse($payload);
	$groups = stream_statsd_allowed_groups($events, $address, (int) $receiver['id']);

	$dropped = 0;
	$senders = 0;

	foreach ($groups as $host => $list) {
		db_execute('START TRANSACTION');

		// What the sender has stored can be larger than its request, so its size is known before it is read
		$length = (int) db_fetch_cell_prepared('SELECT LENGTH(state)
			FROM stream_statsd_state
			WHERE receiver_id = ?
			AND host = ?
			FOR UPDATE',
			array($receiver['id'], $host));

		stream_statsd_reserve(3 * $length);

		$stored = (string) db_fetch_cell_prepared('SELECT state
			FROM stream_statsd_state
			WHERE receiver_id = ?
			AND host = ?
			FOR UPDATE',
			array($receiver['id'], $host));

		stream_statsd_reserve(stream_json_memory($stored));

		$state = $stored != '' ? json_decode($stored, true) : null;

		if (!is_array($state)) {
			// A new sender only while the receiver holds fewer than the cap
			if ($stored == '' && db_fetch_cell_prepared('SELECT COUNT(*)
				FROM stream_statsd_state
				WHERE receiver_id = ?',
				array($receiver['id'])) >= STREAM_STATSD_MAX_SENDERS) {
				db_execute('ROLLBACK');

				$senders += cacti_sizeof($list);

				continue;
			}

			$state = stream_statsd_state($now);
		}

		$state['address'] = $address;

		$dropped += stream_statsd_add($state, $list, $now);

		$encoded = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);

		// Keep the stored state rather than replace it with nothing
		if ($encoded === false) {
			db_execute('ROLLBACK');

			continue;
		}

		// The next request and the poller read it again
		stream_statsd_reserve(stream_json_memory($encoded));

		db_execute_prepared('INSERT INTO stream_statsd_state
			(receiver_id, host, state, last_updated)
			VALUES (?, ?, ?, NOW())
			ON DUPLICATE KEY UPDATE state = VALUES(state), last_updated = VALUES(last_updated)',
			array($receiver['id'], $host, $encoded));

		db_execute('COMMIT');
	}

	stream_statsd_log_dropped($senders, (string) $receiver['id'], sprintf('it already aggregates %d senders', STREAM_STATSD_MAX_SENDERS));
	stream_statsd_log_dropped($dropped, (string) $receiver['id'], sprintf('a sender reached %d metrics or a set %d values', STREAM_STATSD_MAX_METRICS, STREAM_STATSD_MAX_SET_VALUES));

	return cacti_sizeof($events);
}

/**
 * Flushes the stored aggregation state of the HTTPS statsd receivers of a
 * Data Collector.  Run by the Stream poller every polling cycle.
 *
 * @param int $poller_id The Data Collector.
 *
 * @return int The number of values stored.
 */
function stream_statsd_flush_http(int $poller_id): int {
	$now    = time();
	$stored = 0;

	$senders = db_fetch_assoc_prepared('SELECT ss.receiver_id, ss.host, sr.provider_id
		FROM stream_statsd_state AS ss
		INNER JOIN stream_receivers AS sr
		ON sr.id = ss.receiver_id
		WHERE sr.poller_id = ?',
		[$poller_id]) ?: [];

	foreach ($senders as $s) {
		db_execute('START TRANSACTION');

		$state = json_decode((string) db_fetch_cell_prepared('SELECT state
			FROM stream_statsd_state
			WHERE receiver_id = ?
			AND host = ?
			FOR UPDATE',
			array($s['receiver_id'], $s['host'])), true);

		if (!is_array($state)) {
			db_execute('COMMIT');

			continue;
		}

		$rows    = stream_statsd_flush($state, $now);
		$encoded = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);

		if ($encoded === false) {
			db_execute('ROLLBACK');

			continue;
		}

		if (cacti_sizeof($state['seen'])) {
			db_execute_prepared('UPDATE stream_statsd_state
				SET state = ?
				WHERE receiver_id = ?
				AND host = ?',
				array($encoded, $s['receiver_id'], $s['host']));
		} else {
			db_execute_prepared('DELETE FROM stream_statsd_state
				WHERE receiver_id = ?
				AND host = ?',
				array($s['receiver_id'], $s['host']));
		}

		db_execute('COMMIT');

		$stored += stream_statsd_store($rows, $s['host'], (string) ($state['address'] ?? ''), (int) $s['receiver_id'], (int) $s['provider_id'], $now);
	}

	return $stored;
}

/**
 * Whether a payload looks like statsd lines.
 *
 * @param string $payload The payload.
 *
 * @return bool True when its first line is a statsd line.
 */
function stream_statsd_detect(string $payload): bool {
	$line = strtok(ltrim($payload), "\n");

	return $line !== false && preg_match('/^[^:|\s]+:[^|]*\|(c|g|ms|h|d|s)(\||$)/', trim($line)) === 1;
}

/**
 * The address part of a datagram's peer name.
 *
 * @param string $peer The peer, 192.0.2.1:5000 or [2001:db8::1]:5000.
 *
 * @return string The address.
 */
function stream_statsd_peer_address(string $peer): string {
	$pos = strrpos($peer, ':');

	$address = $pos !== false ? substr($peer, 0, $pos) : $peer;

	return trim($address, '[]');
}
