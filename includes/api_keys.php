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
 * API Keys for HTTP/HTTPS Stream Receivers (Data Streams > API Keys).  Cacti
 * generates the key, shows it once and keeps only its hash, in the key and
 * in the token of each receiver that takes it, so stream.php checks it as it
 * checks a key entered on the receiver.  MQTT and AMQP brokers issue their
 * own keys, so only HTTP/HTTPS receivers take these.
 */

/**
 * Generates an API Key.
 *
 * @return array 'prefix' (shown in lists to tell keys apart), 'token' (the
 *               key, shown once) and 'hash' (what is kept).
 */
function stream_api_key_generate(): array {
	$prefix = bin2hex(random_bytes(4));
	$token  = 'cacti_stream_' . $prefix . '_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

	return array(
		'prefix' => $prefix,
		'token'  => $token,
		'hash'   => 'sha256:' . hash('sha256', $token),
	);
}

/**
 * The HTTP/HTTPS receivers, which can take an API Key.
 *
 * @return array|null Receiver names keyed by id, or null when they cannot be read.
 */
function stream_api_key_receiver_choices(): ?array {
	$rows = db_fetch_assoc('SELECT sr.id, sr.name
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		WHERE sp.method = "http"
		ORDER BY sr.name');

	return is_array($rows) ? array_rekey($rows, 'id', 'name') : null;
}

/**
 * The receivers that take a key.
 *
 * A failed read is null, not an empty list, so that it is never taken for a
 * key no receiver takes.
 *
 * @param int $key_id The key.
 *
 * @return array|null Receiver ids, or null when they cannot be read.
 */
function stream_api_key_receivers(int $key_id): ?array {
	$rows = db_fetch_assoc_prepared('SELECT id FROM stream_receivers WHERE api_key_id = ?', [$key_id]);

	return is_array($rows) ? array_map('intval', array_column($rows, 'id')) : null;
}

/**
 * Gives a key's hash to the receivers chosen for it, and takes it from the
 * ones no longer chosen.  A receiver left without a key takes data from no
 * one, so it is disabled.
 *
 * @param int    $key_id       The key.
 * @param string $hash         The key's hash.
 * @param array  $receiver_ids The receivers that take the key.
 *
 * @return bool false, and nothing changed, when the receivers cannot be read.
 */
function stream_api_key_assign(int $key_id, string $hash, array $receiver_ids): bool {
	// 0 marks the receivers whose key was typed in by hand, which no API Key manages
	if ($key_id <= 0) {
		return true;
	}

	$choices  = stream_api_key_receiver_choices();
	$previous = stream_api_key_receivers($key_id);

	if ($choices === null || $previous === null) {
		return false;
	}

	$receiver_ids = array_values(array_intersect(array_map('intval', $receiver_ids), array_keys($choices)));

	foreach (array_diff($previous, $receiver_ids) as $id) {
		db_execute_prepared('UPDATE stream_receivers
			SET token = "", api_key_id = 0, enabled = ""
			WHERE id = ?
			AND api_key_id = ?',
			array($id, $key_id));
	}

	foreach ($receiver_ids as $id) {
		db_execute_prepared('UPDATE stream_receivers
			SET token = ?, auth_method = "token", api_key_id = ?
			WHERE id = ?',
			array($hash, $key_id, $id));
	}

	// Receivers must stop taking the old key now, not when their cached copy expires
	stream_receiver_cache_forget(array_unique(array_merge($previous, $receiver_ids)));

	return true;
}

/**
 * Replaces a key with a new one, in the key and in its receivers.  Senders
 * using the old key are refused from then on.
 *
 * @param int $key_id The key.
 *
 * @return string The new key, to be shown once, or '' when there is no such
 *                key or its receivers cannot be read.
 */
function stream_api_key_refresh(int $key_id): string {
	if ($key_id <= 0 || !db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_api_keys WHERE id = ?', [$key_id])) {
		return '';
	}

	// Read the receivers before changing the key, so a failed read leaves the old key working on them
	$receivers = stream_api_key_receivers($key_id);

	if ($receivers === null || stream_api_key_receiver_choices() === null) {
		return '';
	}

	$key = stream_api_key_generate();

	db_execute_prepared('UPDATE stream_api_keys
		SET prefix = ?, hash = ?, refreshed = NOW()
		WHERE id = ?',
		[$key['prefix'], $key['hash'], $key_id]);

	if (!stream_api_key_assign($key_id, $key['hash'], $receivers)) {
		return '';
	}

	return $key['token'];
}

/**
 * Deletes keys.  Their receivers are left without a key, and disabled.  A key
 * whose receivers cannot be read is kept, as they would still take it.
 *
 * @param array $key_ids The keys.
 *
 * @return bool false when a key was kept.
 */
function stream_api_key_delete(array $key_ids): bool {
	$deleted = true;

	foreach (array_filter(array_map('intval', $key_ids), function ($id) {
		return $id > 0;
	}) as $key_id) {
		if (!stream_api_key_assign($key_id, '', [])) {
			$deleted = false;

			continue;
		}

		db_execute_prepared('DELETE FROM stream_api_keys WHERE id = ?', [$key_id]);
	}

	return $deleted;
}

/**
 * The gNMI Gateways that keys belong to: a gateway's current key, and its
 * previous one during the grace period after a rotation.  Such keys are
 * created and rotated on Metric Gateways > Gateways, not here.
 *
 * @return array Key id => id, name and previous (whether it is the
 *               gateway's previous key) of its gateway, and for a previous
 *               key expires (when its grace period ends) and remaining
 *               (seconds until then, 0 once ended).
 */
function stream_api_key_gateways(): array {
	if (!db_table_exists('stream_gnmi_gateways') || !db_column_exists('stream_gnmi_gateways', 'previous_api_key_id')) {
		return array();
	}

	$gateways = array();

	// The database's clock decides, as it decides when the key stops working
	foreach (db_fetch_assoc('SELECT id, name, api_key_id, previous_api_key_id, previous_key_expires,
		GREATEST(0, IFNULL(TIMESTAMPDIFF(SECOND, NOW(), previous_key_expires), 0)) AS remaining
		FROM stream_gnmi_gateways
		WHERE api_key_id > 0
		OR previous_api_key_id > 0') ?: array() as $g) {
		if ((int) $g['previous_api_key_id'] > 0) {
			$gateways[(int) $g['previous_api_key_id']] = array('id' => (int) $g['id'], 'name' => (string) $g['name'], 'previous' => true,
				'expires' => (string) $g['previous_key_expires'], 'remaining' => (int) $g['remaining']);
		}

		if ((int) $g['api_key_id'] > 0) {
			$gateways[(int) $g['api_key_id']] = array('id' => (int) $g['id'], 'name' => (string) $g['name'], 'previous' => false);
		}
	}

	return $gateways;
}

/**
 * Formats the time left before a key expires, largest unit first, leaving
 * out the larger units that are zero: 1D:2H:45M, 2H:45M, 45M or <1M.
 *
 * @param int $seconds The seconds left.
 *
 * @return string The time left.
 */
function stream_api_key_ttl(int $seconds): string {
	if ($seconds < 60) {
		return '<1M';
	}

	$days    = intdiv($seconds, 86400);
	$hours   = intdiv($seconds % 86400, 3600);
	$minutes = intdiv($seconds % 3600, 60);

	if ($days > 0) {
		return sprintf('%dD:%dH:%dM', $days, $hours, $minutes);
	}

	return $hours > 0 ? sprintf('%dH:%dM', $hours, $minutes) : sprintf('%dM', $minutes);
}

/**
 * Why a key cannot be deleted: Receivers take it, it is a gNMI Gateway's
 * current key, or a gateway's previous key still in its grace period.
 *
 * @param int    $key_id    The key.
 * @param string $receivers The Receivers that take it, comma separated.
 * @param array  $gateways  stream_api_key_gateways().
 *
 * @return string The reason, or '' when it may be deleted.
 */
function stream_api_key_in_use(int $key_id, string $receivers, array $gateways): string {
	if ($receivers !== '') {
		return __('Receivers %s take it; choose other keys for them first', $receivers, 'stream');
	}

	$gateway = $gateways[$key_id] ?? null;

	if ($gateway === null) {
		return '';
	}

	if (!$gateway['previous']) {
		return __('gNMI Gateway %s uses it; rotate the gateway\'s key, or delete the gateway', $gateway['name'], 'stream');
	}

	return $gateway['remaining'] > 0 ? __('gNMI Gateway %s may still use it until %s; Revoke Previous Key on the gateway\'s page ends that now', $gateway['name'], $gateway['expires'], 'stream') : '';
}
