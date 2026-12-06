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
 * Data Collector ownership of Stream Devices.  Cacti does not let anyone
 * move a Stream Device to another Data Collector; the Device moves itself
 * when its sender starts reporting to a Stream receiver on another
 * collector.  Each collector records the Devices it hears from in
 * stream_host_collectors, and the main server decides once per polling
 * cycle whether a Device moves, is still moving, or needs a person because
 * the evidence is contradictory.
 */

/**
 * The states a Device can be in.  The escalated states stop automatic moves
 * and are logged, mailed and shown on Data Streams > Devices.
 *
 * @return array State => array(label, escalated).
 */
function stream_collector_states(): array {
	return array(
		'ok'                 => array(__('OK', 'stream'), false),
		'moving'             => array(__('Moving', 'stream'), false),
		'overlap'            => array(__('Checking Two Collectors', 'stream'), false),
		'dual'               => array(__('Reporting to Two Collectors', 'stream'), true),
		'identity'           => array(__('Two Senders, One Name', 'stream'), true),
		'shared_broker'      => array(__('Shared Broker Topic', 'stream'), true),
		'flapping'           => array(__('Moving Too Often', 'stream'), true),
		'collector_disabled' => array(__('Collector Disabled', 'stream'), true),
		'collector_missing'  => array(__('Unknown Collector', 'stream'), true),
		'move_off'           => array(__('Move Needed', 'stream'), true),
		'sync_pending'       => array(__('Waiting for Collector', 'stream'), false),
		'sync_failed'        => array(__('Collector Not Up', 'stream'), true),
	);
}

/**
 * Tells whether a state needs a person.
 *
 * @param string $state The state.
 *
 * @return bool True for an escalated state.
 */
function stream_collector_escalated(string $state): bool {
	$states = stream_collector_states();

	return isset($states[$state]) && $states[$state][1];
}

/**
 * The states in which only the Device's own Data Collector stores its data.
 * Storing both streams would write the same times twice, or mix two
 * senders' counters into one data source.
 *
 * @return array The states.
 */
function stream_collector_exclusive_states(): array {
	return array('dual', 'identity', 'shared_broker');
}

/**
 * A number of seconds as a short duration, such as 1h 5m or 40s.
 *
 * @param int $seconds The seconds.
 *
 * @return string The duration.
 */
function stream_collector_duration(int $seconds): string {
	$seconds = max(0, $seconds);

	if ($seconds < 60) {
		return $seconds . 's';
	}

	if ($seconds < 3600) {
		return intdiv($seconds, 60) . 'm';
	}

	if ($seconds < 86400) {
		return intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm';
	}

	return intdiv($seconds, 86400) . 'd ' . intdiv($seconds % 86400, 3600) . 'h';
}

/**
 * The Stream Device Down Timeout in seconds.  A collector that has not
 * heard from a Device for this long no longer counts as reporting it.
 *
 * @return int Seconds.
 */
function stream_collector_default_timeout(): int {
	$timeout = (int) read_config_option('stream_down_timeout');

	return $timeout > 0 ? $timeout : 300;
}

/**
 * Records which Devices this Data Collector heard from in a batch, and
 * drops the rows of Devices whose data only their own collector may store.
 * A collector that cannot reach the main server records nothing, as the
 * main server decides ownership.
 *
 * @param array $saves The batch, after Devices were found.
 *
 * @return array The rows to store.
 */
function stream_collector_admit(array $saves): array {
	global $config;

	if (!stream_use_main_database()) {
		return $saves;
	}

	$poller_id = (int) ($config['poller_id'] ?? 1);
	$hosts     = array();

	foreach ($saves as $s) {
		if (empty($s['host_id'])) {
			continue;
		}

		$time = strtotime((string) ($s['date_observed'] ?? '')) ?: time();

		if (!isset($hosts[$s['host_id']]) || $time > $hosts[$s['host_id']]['sample']) {
			$hosts[$s['host_id']] = array('receiver_id' => (int) $s['receiver_id'], 'sample' => $time);
		}
	}

	if (!cacti_sizeof($hosts)) {
		return $saves;
	}

	$admission = array();

	foreach ($hosts as $host_id => $host) {
		stream_collector_record((int) $host_id, $poller_id, $host['receiver_id'], $host['sample'], stream_collector_device_timeout((int) $host_id));

		$admission[$host_id] = stream_collector_accepts((int) $host_id, $poller_id);
	}

	$dropped   = 0;
	$discarded = array();
	$kept      = array();

	foreach ($saves as $s) {
		if (!empty($s['host_id']) && $admission[$s['host_id']] != 'store') {
			if ($admission[$s['host_id']] == 'disabled') {
				$discarded[$s['host_id']] = ($discarded[$s['host_id']] ?? 0) + 1;
			} else {
				$dropped++;
			}

			continue;
		}

		$kept[] = $s;
	}

	if ($dropped > 0 && debounce_run_notification('stream_exclusive_' . $poller_id, 3600)) {
		cacti_log(sprintf('WARNING: Data Collector %d dropped %d Stream values of Devices that report to more than one Data Collector.  See Data Streams > Devices.', $poller_id, $dropped), false, 'STREAM');
	}

	// A disabled Device collects nothing, as in Cacti, but its sender still reporting is worth knowing
	foreach ($discarded as $host_id => $values) {
		db_execute_prepared('UPDATE stream_host_collectors
			SET discarded = discarded + ?, last_discarded = UNIX_TIMESTAMP()
			WHERE host_id = ?
			AND poller_id = ?',
			array($values, $host_id, $poller_id));

		if (debounce_run_notification('stream_disabled_' . $host_id, 86400)) {
			cacti_log(sprintf('NOTE: Stream Device[%d] is disabled, but its sender still reports to Data Collector %d.  Its values are discarded.  See Data Streams > Devices.', $host_id, $poller_id), false, 'STREAM');
		}
	}

	return $kept;
}

/**
 * The Stream Device Down Timeout of a Device: its own, or the Stream
 * setting.  Cached for five minutes.
 *
 * @param int $host_id The Device.
 *
 * @return int Seconds.
 */
function stream_collector_device_timeout(int $host_id): int {
	static $cache = array();

	$now = time();

	if (!isset($cache[$host_id]) || $now - $cache[$host_id]['time'] >= 300) {
		$cache[$host_id] = array(
			'timeout' => (int) db_fetch_cell_prepared('SELECT stream_timeout FROM host WHERE id = ?', array($host_id)),
			'time'    => $now,
		);
	}

	return $cache[$host_id]['timeout'] > 0 ? $cache[$host_id]['timeout'] : stream_collector_default_timeout();
}

/**
 * Records that a Data Collector heard from a Device.  A batch whose newest
 * sample is older than the Device's timeout is a backlog, such as a broker
 * queue drained after a receiver restarts, and does not count as the Device
 * reporting to the collector.  A gap longer than the timeout starts a new
 * run, whose length and batch count tell the main server how often the
 * sender reports.
 *
 * @param int $host_id     The Device.
 * @param int $poller_id   The Data Collector.
 * @param int $receiver_id The Stream receiver.
 * @param int $sample      The newest sample time of the batch.
 * @param int $timeout     The Device's Stream Device Down Timeout.
 *
 * @return void
 */
function stream_collector_record(int $host_id, int $poller_id, int $receiver_id, int $sample, int $timeout): void {
	$address = stream_sender_address();

	if ($sample < time() - $timeout) {
		db_execute_prepared('INSERT INTO stream_host_collectors
			(host_id, poller_id, receiver_id, address, stale_batches, last_stale)
			VALUES (?, ?, ?, ?, 1, UNIX_TIMESTAMP())
			ON DUPLICATE KEY UPDATE
				stale_batches = stale_batches + 1,
				last_stale = VALUES(last_stale)',
			array($host_id, $poller_id, $receiver_id, $address));

		return;
	}

	// run_start and batches read the previous last_received, so they come first
	db_execute_prepared('INSERT INTO stream_host_collectors
		(host_id, poller_id, receiver_id, address, run_start, last_received, last_sample, batches)
		VALUES (?, ?, ?, ?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), ?, 1)
		ON DUPLICATE KEY UPDATE
			run_start = IF(last_received < UNIX_TIMESTAMP() - ?, UNIX_TIMESTAMP(), run_start),
			batches = IF(last_received < UNIX_TIMESTAMP() - ?, 1, batches + 1),
			receiver_id = VALUES(receiver_id),
			address = IF(VALUES(address) != "", VALUES(address), address),
			last_sample = GREATEST(last_sample, VALUES(last_sample)),
			last_received = VALUES(last_received)',
		array($host_id, $poller_id, $receiver_id, $address, $sample, $timeout, $timeout));
}

/**
 * Tells whether this Data Collector may store a Device's data.  It may,
 * unless the Device is disabled, which in Cacti collects nothing, or it
 * reports to more than one collector and this is not the Device's own.  A
 * polled Device that senders are attached to keeps the Data Collector an
 * administrator chose, so whichever collector receives its senders stores
 * their data.  Answers are cached for a minute.
 *
 * @param int $host_id   The Device.
 * @param int $poller_id This Data Collector.
 *
 * @return string 'store', 'disabled' or 'exclusive'.
 */
function stream_collector_accepts(int $host_id, int $poller_id): string {
	static $cache = array();

	$now = time();

	if (!isset($cache[$host_id]) || $now - $cache[$host_id]['time'] >= 60) {
		$row = db_fetch_row_prepared('SELECT h.poller_id, h.disabled, h.availability_method, IFNULL(scs.state, "ok") AS state
			FROM host AS h
			LEFT JOIN stream_collector_state AS scs
			ON scs.host_id = h.id
			WHERE h.id = ?',
			array($host_id));

		$cache[$host_id] = array(
			'poller_id' => (int) ($row['poller_id'] ?? 0),
			'disabled'  => ($row['disabled'] ?? '') == 'on',
			'state'     => (string) ($row['state'] ?? 'ok'),
			'polled'    => (int) ($row['availability_method'] ?? AVAIL_STREAM) != AVAIL_STREAM,
			'time'      => $now,
		);
	}

	if ($cache[$host_id]['disabled']) {
		return 'disabled';
	}

	if (!$cache[$host_id]['polled'] && $cache[$host_id]['poller_id'] != $poller_id && in_array($cache[$host_id]['state'], stream_collector_exclusive_states(), true)) {
		return 'exclusive';
	}

	return 'store';
}

/**
 * Decides what happens to a Device's Data Collector.
 *
 * A collector is live while it keeps hearing from the Device about as often
 * as the sender reports: within the grace period, or one and a half of the
 * sender's intervals for slow senders, measured from the collector's run.
 * When the only live collector is another one, and it has received at least
 * two batches, the Device moves there.  A sender switching collectors can
 * briefly reach both, so two live collectors are only a conflict once they
 * stay live together for the grace period over successive polling cycles.
 *
 * @param array  $device         Row of id, poller_id, disabled and stream_timeout.
 * @param array  $rows           The Device's stream_host_collectors rows.
 * @param array  $pollers        poller.id => row of name and disabled.
 * @param array  $receivers      stream_receivers.id => row of server, port and topic.
 * @param int    $default        The Stream Device Down Timeout.
 * @param int    $recent_moves   Moves of the Device in the last day.
 * @param int    $move_limit     Moves allowed in a day.
 * @param bool   $auto_move      Whether moves are automatic.
 * @param int    $now            The current Unix time.
 * @param string $previous       The Device's state after the last polling cycle.
 * @param int    $previous_since When the Device entered that state.
 *
 * @return array state, target (the collector to move to, or 0) and detail.
 */
function stream_collector_decide(array $device, array $rows, array $pollers, array $receivers, int $default, int $recent_moves, int $move_limit, bool $auto_move, int $now, string $previous = 'ok', int $previous_since = 0): array {
	$current = (int) $device['poller_id'];
	$timeout = (int) ($device['stream_timeout'] ?? 0) > 0 ? (int) $device['stream_timeout'] : $default;
	$grace   = min(300, $timeout);

	$ok = array('state' => 'ok', 'target' => 0, 'detail' => '');

	if (($device['disabled'] ?? '') == 'on') {
		return $ok;
	}

	$live = array();

	foreach ($rows as $row) {
		$age = $now - (int) $row['last_received'];

		if ((int) $row['last_received'] <= 0 || $age > $timeout) {
			continue;
		}

		$batches  = (int) $row['batches'];
		$interval = $batches >= 2 ? ((int) $row['last_received'] - (int) $row['run_start']) / ($batches - 1) : $timeout;

		if ($age <= max($grace, min($timeout, 1.5 * $interval))) {
			$live[] = $row;
		}
	}

	if (!cacti_sizeof($live)) {
		return $ok;
	}

	// The collector that heard from the Device last first
	usort($live, function ($a, $b) {
		return (int) $b['last_received'] <=> (int) $a['last_received'];
	});

	if (cacti_sizeof($live) > 1) {
		$a = $live[1];
		$b = $live[0];

		$ra = $receivers[$a['receiver_id']] ?? array();
		$rb = $receivers[$b['receiver_id']] ?? array();

		if (($ra['server'] ?? '') != '' && ($ra['server'] ?? '') == ($rb['server'] ?? '') && ($ra['port'] ?? '') == ($rb['port'] ?? '') && ($ra['topic'] ?? '') == ($rb['topic'] ?? '')) {
			$conflict = array('state' => 'shared_broker', 'target' => 0, 'detail' => sprintf('Receivers %d and %d on Data Collectors %d and %d subscribe to the same broker topic %s', $a['receiver_id'], $b['receiver_id'], $a['poller_id'], $b['poller_id'], $ra['topic']));
		} elseif ($a['address'] != '' && $b['address'] != '' && $a['address'] != $b['address']) {
			$conflict = array('state' => 'identity', 'target' => 0, 'detail' => sprintf('Senders %s and %s report the same name to Data Collectors %d and %d', $a['address'], $b['address'], $a['poller_id'], $b['poller_id']));
		} else {
			$conflict = array('state' => 'dual', 'target' => 0, 'detail' => sprintf('Data Collectors %d and %d both receive the Device\'s data', $a['poller_id'], $b['poller_id']));
		}

		if (in_array($previous, stream_collector_exclusive_states(), true) || ($previous == 'overlap' && $now - $previous_since >= $grace)) {
			return $conflict;
		}

		return array('state' => 'overlap', 'target' => 0, 'detail' => sprintf('Data Collectors %d and %d both receive the Device; checking whether it is switching over', $a['poller_id'], $b['poller_id']));
	}

	$newest = $live[0];
	$target = (int) $newest['poller_id'];

	if ($target == $current) {
		return $ok;
	}

	if (!isset($pollers[$target])) {
		return array('state' => 'collector_missing', 'target' => $target, 'detail' => sprintf('Data Collector %d receives the Device\'s data but is not a known Data Collector', $target));
	}

	if (($pollers[$target]['disabled'] ?? '') == 'on') {
		return array('state' => 'collector_disabled', 'target' => $target, 'detail' => sprintf('Data Collector %s receives the Device\'s data but is disabled', $pollers[$target]['name']));
	}

	if ((int) $newest['batches'] < 2) {
		return array('state' => 'moving', 'target' => $target, 'detail' => sprintf('Waiting for more data on Data Collector %s', $pollers[$target]['name']));
	}

	if ($recent_moves >= $move_limit) {
		return array('state' => 'flapping', 'target' => $target, 'detail' => sprintf('The Device moved %d times in the last day', $recent_moves));
	}

	if (!$auto_move) {
		return array('state' => 'move_off', 'target' => $target, 'detail' => sprintf('Data Collector %s receives the Device\'s data, but automatic moves are off', $pollers[$target]['name']));
	}

	return array('state' => 'move', 'target' => $target, 'detail' => sprintf('Moved to Data Collector %s', $pollers[$target]['name']));
}

/**
 * Moves a Stream Device to another Data Collector, as Cacti does when a
 * Device's Data Collector changes: the old remote collector drops it, or is
 * told to once it is reachable, and the new one receives a copy.
 *
 * @param int $host_id The Device.
 * @param int $from    The old Data Collector.
 * @param int $to      The new Data Collector.
 *
 * @return bool False when the new remote collector is not up to receive
 *              its copy, which is then retried every polling cycle.
 */
function stream_collector_move(int $host_id, int $from, int $to): bool {
	stream_require_device_libraries();

	db_execute_prepared('UPDATE host
		SET poller_id = ?
		WHERE id = ?
		AND deleted = ""',
		array($to, $host_id));

	if ($from > 1 && $from != $to) {
		api_device_purge_from_remote($host_id, $from);
	}

	api_device_cache_crc_update($from);
	api_device_cache_crc_update($to);

	return stream_collector_replicate($host_id, $to);
}

/**
 * Copies a Device to its remote Data Collector.
 *
 * @param int $host_id   The Device.
 * @param int $poller_id The Data Collector.
 *
 * @return bool True when copied, or when the main server is the collector.
 */
function stream_collector_replicate(int $host_id, int $poller_id): bool {
	if ($poller_id <= 1) {
		return true;
	}

	stream_require_device_libraries();

	return api_device_replicate_out($host_id, $poller_id) !== false;
}

/**
 * Decides and applies the Data Collector of every Stream Device.  Runs on
 * the main server once per polling cycle.
 *
 * @return array The number of Devices moved and escalated.
 */
function stream_collector_evaluate(): array {
	$stats = array('moved' => 0, 'escalated' => 0);

	$devices = db_fetch_assoc_prepared('SELECT id, description, poller_id, disabled, stream_timeout
		FROM host
		WHERE availability_method = ?
		AND deleted = ""',
		array(AVAIL_STREAM));

	if (!cacti_sizeof($devices)) {
		return $stats;
	}

	$rows = array();

	foreach (db_fetch_assoc('SELECT * FROM stream_host_collectors') as $row) {
		$rows[$row['host_id']][] = $row;
	}

	$pollers   = array_rekey(db_fetch_assoc('SELECT id, name, disabled FROM poller'), 'id', array('name', 'disabled'));
	$receivers = array_rekey(db_fetch_assoc('SELECT id, server, port, topic FROM stream_receivers'), 'id', array('server', 'port', 'topic'));
	$states    = array_rekey(db_fetch_assoc('SELECT host_id, state, since, sync_poller_id, sync_since FROM stream_collector_state'), 'host_id', array('state', 'since', 'sync_poller_id', 'sync_since'));

	$moves = array_rekey(
		db_fetch_assoc('SELECT host_id, COUNT(*) AS moves
			FROM stream_collector_events
			WHERE event = "move"
			AND time > UNIX_TIMESTAMP() - 86400
			GROUP BY host_id'),
		'host_id', 'moves'
	);

	$limit     = (int) read_config_option('stream_move_limit');
	$auto_move = read_config_option('stream_auto_move') == 'on';
	$default   = stream_collector_default_timeout();
	$now       = (int) db_fetch_cell('SELECT UNIX_TIMESTAMP()');

	foreach ($devices as $device) {
		$previous   = $states[$device['id']]['state'] ?? 'ok';
		$sync       = (int) ($states[$device['id']]['sync_poller_id'] ?? 0);
		$sync_since = (int) ($states[$device['id']]['sync_since'] ?? 0);

		// A remote collector that was not up when the Device moved to it receives its copy once it is
		if ($sync > 0) {
			if ((int) $device['poller_id'] != $sync) {
				$sync = 0;
			} elseif (stream_collector_replicate((int) $device['id'], $sync)) {
				cacti_log(sprintf('NOTE: Stream Device[%d] %s was copied to Data Collector %d.', $device['id'], $device['description'], $sync), false, 'STREAM');

				$sync = 0;
			}
		}

		$decision = stream_collector_decide($device, $rows[$device['id']] ?? array(), $pollers, $receivers, $default, (int) ($moves[$device['id']] ?? 0), $limit > 0 ? $limit : 3, $auto_move, $now, $previous, (int) ($states[$device['id']]['since'] ?? 0));

		if ($decision['state'] == 'move') {
			if (!stream_collector_move((int) $device['id'], (int) $device['poller_id'], $decision['target'])) {
				$sync       = $decision['target'];
				$sync_since = $now;
			}

			stream_collector_event((int) $device['id'], 'move', (int) $device['poller_id'], $decision['target'], $decision['detail']);

			cacti_log(sprintf('NOTE: Stream Device[%d] %s moved from Data Collector %d to %d, which receives its data.', $device['id'], $device['description'], $device['poller_id'], $decision['target']), false, 'STREAM');

			$stats['moved']++;

			$device['poller_id'] = $decision['target'];
			$decision['state']   = 'ok';
		}

		if ($decision['state'] == 'ok' && $sync > 0) {
			$decision = array(
				'state'  => $now - $sync_since > 3600 ? 'sync_failed' : 'sync_pending',
				'target' => $sync,
				'detail' => sprintf('Data Collector %s is not up, so the Device is copied to it once it is', $pollers[$sync]['name'] ?? $sync),
			);
		}

		if (stream_collector_escalated($decision['state'])) {
			$stats['escalated']++;
		}

		if ($decision['state'] == 'ok') {
			if ($previous != 'ok') {
				db_execute_prepared('DELETE FROM stream_collector_state WHERE host_id = ?', array($device['id']));

				if (stream_collector_escalated($previous)) {
					stream_collector_event((int) $device['id'], 'resolved', (int) $device['poller_id'], 0, $previous);

					cacti_log(sprintf('NOTE: Stream Device[%d] %s no longer needs attention for its Data Collector.', $device['id'], $device['description']), false, 'STREAM');
				}
			}

			continue;
		}

		db_execute_prepared('INSERT INTO stream_collector_state
			(host_id, state, target_poller_id, detail, since, sync_poller_id, sync_since)
			VALUES (?, ?, ?, ?, UNIX_TIMESTAMP(), ?, ?)
			ON DUPLICATE KEY UPDATE
				since = IF(state = VALUES(state), since, VALUES(since)),
				state = VALUES(state),
				target_poller_id = VALUES(target_poller_id),
				detail = VALUES(detail),
				sync_poller_id = VALUES(sync_poller_id),
				sync_since = VALUES(sync_since)',
			array($device['id'], $decision['state'], $decision['target'], substr($decision['detail'], 0, 255), $sync, $sync > 0 ? $sync_since : 0));

		if ($previous != $decision['state'] && stream_collector_escalated($decision['state'])) {
			stream_collector_event((int) $device['id'], $decision['state'], (int) $device['poller_id'], $decision['target'], $decision['detail']);

			stream_collector_escalate($device, $decision);
		}
	}

	return $stats;
}

/**
 * Records a move or an escalation in the history.
 *
 * @param int    $host_id The Device.
 * @param string $event   'move', 'resolved' or an escalated state.
 * @param int    $from    The Device's Data Collector.
 * @param int    $to      The Data Collector involved, or 0.
 * @param string $detail  What happened.
 *
 * @return void
 */
function stream_collector_event(int $host_id, string $event, int $from, int $to, string $detail): void {
	db_execute_prepared('INSERT INTO stream_collector_events
		(host_id, time, event, from_poller_id, to_poller_id, detail)
		VALUES (?, UNIX_TIMESTAMP(), ?, ?, ?, ?)',
		array($host_id, $event, $from, $to, substr($detail, 0, 255)));
}

/**
 * Tells people that a Device needs them: a warning in the Cacti log and,
 * when the Stream setting names addresses, an email.
 *
 * @param array $device   Row of id, description and poller_id.
 * @param array $decision The decision.
 *
 * @return void
 */
function stream_collector_escalate(array $device, array $decision): void {
	$states = stream_collector_states();
	$label  = $states[$decision['state']][0];

	cacti_log(sprintf('WARNING: Stream Device[%d] %s needs attention: %s. %s.', $device['id'], $device['description'], $label, $decision['detail']), false, 'STREAM');

	$to = trim((string) read_config_option('stream_escalation_email'));

	if ($to == '' || !function_exists('send_mail')) {
		return;
	}

	$subject = __('Cacti Stream Device %s needs attention: %s', $device['description'], $label, 'stream');

	$body = __('Stream Device %s (Device ID %d, Data Collector %d) needs attention.', $device['description'], $device['id'], $device['poller_id'], 'stream') . "\n\n" .
		$label . ': ' . $decision['detail'] . "\n\n" .
		__('Automatic Data Collector moves of this Device stop until this is resolved.  See Data Streams > Devices.', 'stream') . "\n";

	send_mail($to, '', $subject, $body);
}
