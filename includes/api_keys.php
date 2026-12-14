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
 * @return array Receiver names keyed by id.
 */
function stream_api_key_receiver_choices(): array {
	return array_rekey(db_fetch_assoc('SELECT sr.id, sr.name
		FROM stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		WHERE sp.method = "http"
		ORDER BY sr.name'), 'id', 'name');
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
 * @return void
 */
function stream_api_key_assign(int $key_id, string $hash, array $receiver_ids): void {
	// 0 marks the receivers whose key was typed in by hand, which no API Key manages
	if ($key_id <= 0) {
		return;
	}

	$receiver_ids = array_values(array_intersect(array_map('intval', $receiver_ids), array_keys(stream_api_key_receiver_choices())));
	$previous     = array_map('intval', array_column(db_fetch_assoc_prepared('SELECT id FROM stream_receivers WHERE api_key_id = ?', array($key_id)) ?: array(), 'id'));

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
}

/**
 * Replaces a key with a new one, in the key and in its receivers.  Senders
 * using the old key are refused from then on.
 *
 * @param int $key_id The key.
 *
 * @return string The new key, to be shown once, or '' when there is no such key.
 */
function stream_api_key_refresh(int $key_id): string {
	if ($key_id <= 0 || !db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_api_keys WHERE id = ?', array($key_id))) {
		return '';
	}

	$key = stream_api_key_generate();

	db_execute_prepared('UPDATE stream_api_keys
		SET prefix = ?, hash = ?, refreshed = NOW()
		WHERE id = ?',
		array($key['prefix'], $key['hash'], $key_id));

	$receivers = array_column(db_fetch_assoc_prepared('SELECT id FROM stream_receivers WHERE api_key_id = ?', array($key_id)) ?: array(), 'id');

	stream_api_key_assign($key_id, $key['hash'], $receivers);

	return $key['token'];
}

/**
 * Deletes keys.  Their receivers are left without a key, and disabled.
 *
 * @param array $key_ids The keys.
 *
 * @return void
 */
function stream_api_key_delete(array $key_ids): void {
	foreach (array_filter(array_map('intval', $key_ids), function ($id) {
		return $id > 0;
	}) as $key_id) {
		stream_api_key_assign($key_id, '', array());

		db_execute_prepared('DELETE FROM stream_api_keys WHERE id = ?', array($key_id));
	}
}
