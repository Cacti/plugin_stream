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
 * gNMI Gateways (Metric Gateways > Gateways and gNMI Gateway Devices).  A gateway
 * is a service on an edge network (gnmi/ in this plugin) that dials gNMI
 * devices, subscribes to the classes Cacti asks for and posts what they
 * stream to stream.php as Telegraf JSON, stored under the provider
 * openconfig_gnmi (gNMI Gateway) with the OpenConfig gNMI catalogue's names.  Any number of gateways register
 * themselves, each with its own UUID and RSA key: over stream.php with a
 * Data Streams > API Key, or straight into stream_gnmi_gateways with
 * database credentials.  Device passwords are sealed to the gateway's
 * public key, so only that gateway can read them.  A gateway is bound to
 * the API Key it first used, so another key cannot take over its UUID.
 */

require_once(__DIR__ . '/catalogue.php');

/** Seconds between a gateway's configuration and status exchanges. */
const STREAM_GNMI_POLL_INTERVAL = 30;

/** Seconds without contact after which a gateway is shown Offline. */
const STREAM_GNMI_OFFLINE_AFTER = 180;

/** The largest control request (register, config, status) accepted. */
const STREAM_GNMI_MAX_CONTROL_BYTES = 1048576;

/** The largest metrics batch accepted. */
const STREAM_GNMI_MAX_METRICS_BYTES = 16777216;

/** The longest device password; it must fit one RSA-OAEP block of a 2048 bit key. */
const STREAM_GNMI_MAX_PASSWORD = 128;

/**
 * How long a gateway's previous API Key keeps working after its key is
 * rotated, so the gateway's .env can be updated without a gap.
 */
const STREAM_GNMI_KEY_GRACE_HOURS = 24;

/**
 * The prefix of a password encrypted at rest with stream_gnmi_secret_key().
 */
const STREAM_GNMI_ENCRYPTED = 'enc:v1:';

/**
 * The operations of the gateway protocol, which stream.php answers at
 * stream.php/gnmi/<op> or stream.php?gnmi=<op>.
 *
 * @return array The operation names.
 */
function stream_gnmi_ops(): array {
	return array('register', 'config', 'status', 'metrics');
}

/**
 * The gateway operation the current request asks for.
 *
 * @param string $path_info The request's PATH_INFO.
 * @param string $param     The gnmi request variable.
 *
 * @return string The operation, or '' when the request is not for a gateway.
 */
function stream_gnmi_request_op(string $path_info, string $param): string {
	if (preg_match('#^/gnmi/([a-z]+)/?$#', $path_info, $matches)) {
		$param = $matches[1];
	}

	return in_array($param, stream_gnmi_ops(), true) ? $param : '';
}

/**
 * The TLS choices for dialing a device.
 *
 * @return array Mode => label.
 */
function stream_gnmi_tls_modes(): array {
	return array(
		'tls'             => __('TLS, Verify Certificate', 'stream'),
		'tls_skip_verify' => __('TLS, Skip Certificate Verification', 'stream'),
		'insecure'        => __('No TLS (Plain Text)', 'stream'),
	);
}

/**
 * The gNMI encodings a gateway may ask for.
 *
 * @return array Encoding => label.
 */
function stream_gnmi_encodings(): array {
	return array(
		'proto'     => __('Protobuf (Recommended)', 'stream'),
		'json_ietf' => __('JSON IETF', 'stream'),
		'json'      => __('JSON', 'stream'),
	);
}

/**
 * The gNMI subscription modes.
 *
 * @return array Mode => label.
 */
function stream_gnmi_modes(): array {
	return array(
		'sample'         => __('Sample', 'stream'),
		'on_change'      => __('On Change', 'stream'),
		'target_defined' => __('Target Defined', 'stream'),
	);
}

/**
 * The sample intervals offered for a device.
 *
 * @return array Seconds => label.
 */
function stream_gnmi_sample_intervals(): array {
	return array(
		10  => __('%d Seconds', 10, 'stream'),
		15  => __('%d Seconds', 15, 'stream'),
		30  => __('%d Seconds', 30, 'stream'),
		60  => __('%d Minute', 1, 'stream'),
		120 => __('%d Minutes', 2, 'stream'),
		300 => __('%d Minutes', 5, 'stream'),
	);
}

/**
 * The device statuses, as gateways report them, and their labels.
 *
 * @return array Status => label.
 */
function stream_gnmi_statuses(): array {
	return array(
		'pending'    => __('Pending', 'stream'),
		'connecting' => __('Connecting', 'stream'),
		'streaming'  => __('Streaming', 'stream'),
		'error'      => __('Error', 'stream'),
		'disabled'   => __('Disabled', 'stream'),
		'removing'   => __('Removing', 'stream'),
	);
}

/**
 * The Cacti status class a device status is drawn with.
 *
 * @param string $status The status.
 *
 * @return string The CSS class.
 */
function stream_gnmi_status_class(string $status): string {
	switch ($status) {
		case 'streaming':
			return 'deviceUp';
		case 'error':
			return 'deviceDown';
		case 'connecting':
		case 'removing':
			return 'deviceRecovering';
		case 'disabled':
			return 'deviceDisabled';
	}

	return 'deviceUnknown';
}

/**
 * The classes a device can be asked for: the OpenConfig gNMI catalogue,
 * whose classes the Stream plugin graphs.
 *
 * @return array Class => array('path' => subscription path, 'description' => text).
 */
function stream_gnmi_catalogue_classes(): array {
	$classes = array();

	foreach (stream_catalogue_load('openconfig_gnmi')['classes'] ?? array() as $entry) {
		if (isset($entry['class'], $entry['plugin']) && is_string($entry['class']) && is_string($entry['plugin'])) {
			$classes[$entry['class']] = array(
				'path'        => $entry['plugin'],
				'description' => (string) ($entry['description'] ?? $entry['class']),
				'popular'     => !empty($entry['popular']),
			);
		}
	}

	return $classes;
}

/**
 * Tells whether a text is a gateway UUID, which gateways generate as random
 * version 4 UUIDs in lower case.
 *
 * @param string $uuid The text.
 *
 * @return bool True for a UUID.
 */
function stream_gnmi_valid_uuid(string $uuid): bool {
	return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) === 1;
}

/**
 * Tells whether a PEM text is an RSA public key of 2048 to 8192 bits, which
 * device passwords can be sealed to.
 *
 * @param string $pem The PEM text.
 *
 * @return bool True for a usable key.
 */
function stream_gnmi_valid_public_key(string $pem): bool {
	if ($pem === '' || strlen($pem) > 4096 || strpos($pem, '-----BEGIN PUBLIC KEY-----') === false) {
		return false;
	}

	$key = openssl_pkey_get_public($pem);

	if ($key === false) {
		return false;
	}

	$details = openssl_pkey_get_details($key);

	return is_array($details) && ($details['type'] ?? -1) === OPENSSL_KEYTYPE_RSA && $details['bits'] >= 2048 && $details['bits'] <= 8192;
}

/**
 * Seals a device password to a gateway's public key with RSA-OAEP (SHA-1,
 * as PHP's OpenSSL extension and Go's rsa.DecryptOAEP(sha1.New()) agree
 * on), so only that gateway can read it.
 *
 * @param string $secret     The password.
 * @param string $public_key The gateway's PEM public key.
 *
 * @return string 'rsa-oaep:' and the base64 sealed password, '' for no
 *                password, or false when it cannot be sealed.
 */
function stream_gnmi_seal(string $secret, string $public_key) {
	if ($secret === '') {
		return '';
	}

	if (strlen($secret) > STREAM_GNMI_MAX_PASSWORD || !stream_gnmi_valid_public_key($public_key)) {
		return false;
	}

	$sealed = '';

	if (!openssl_public_encrypt($secret, $sealed, $public_key, OPENSSL_PKCS1_OAEP_PADDING)) {
		return false;
	}

	return 'rsa-oaep:' . base64_encode($sealed);
}

/**
 * Finds the Data Streams > API Key a gateway presented.  Only the hash of a
 * key is kept, so the presented key is hashed and looked up.  Answers are
 * cached for a minute, so a deleted or refreshed key stops working within it.
 *
 * @param string $token The bearer token presented.
 *
 * @return array The key's id and name, or an empty array.
 */
function stream_gnmi_api_key(string $token): array {
	if ($token === '' || strlen($token) > 1024 || !preg_match('/^[A-Za-z0-9._~+\/=-]+$/', $token)) {
		return array();
	}

	$hash = 'sha256:' . hash('sha256', $token);

	return stream_cache_get('gnmi_api_key', $hash, 60, function () use ($hash) {
		$row = db_fetch_row_prepared('SELECT id, name
			FROM stream_api_keys
			WHERE hash = ?',
			array($hash));

		return is_array($row) && cacti_sizeof($row) ? $row : array();
	});
}

/**
 * Decides whether a gateway request is authorized: only by a Data Streams >
 * API Key, which is what identifies the gateway.  The gNMI Gateway
 * receiver's own credentials do not authorize gateways.
 *
 * @param array  $receiver The gNMI Gateway HTTP/HTTPS receiver.
 * @param string $token    The bearer token presented.
 *
 * @return int|null The API Key id, or null when not authorized.
 */
function stream_gnmi_authorize(array $receiver, string $token): ?int {
	$key = stream_gnmi_api_key($token);

	return cacti_sizeof($key) ? (int) $key['id'] : null;
}

/**
 * Reads a gateway by its UUID.
 *
 * @param string $uuid The gateway UUID.
 *
 * @return array The gateway, or an empty array.
 */
function stream_gnmi_gateway_by_uuid(string $uuid): array {
	if (!stream_gnmi_valid_uuid($uuid)) {
		return array();
	}

	$row = db_fetch_row_prepared('SELECT *, ' . stream_gnmi_previous_key_sql() . ' AS previous_valid
		FROM stream_gnmi_gateways
		WHERE uuid = ?',
		array($uuid));

	return is_array($row) ? $row : array();
}

/**
 * The SQL telling whether a gateway's previous API Key is still in its grace
 * period after a rotation.
 *
 * @return string The condition.
 */
function stream_gnmi_previous_key_sql(): string {
	return '(previous_api_key_id > 0 AND previous_key_expires > NOW())';
}

/**
 * Reads the gateway an API Key belongs to: its current key, or its previous
 * one during the grace period after a rotation.
 *
 * @param int $api_key_id The API Key.
 *
 * @return array The gateway, or an empty array.
 */
function stream_gnmi_gateway_by_key(int $api_key_id): array {
	if ($api_key_id <= 0) {
		return array();
	}

	$row = db_fetch_row_prepared('SELECT *, ' . stream_gnmi_previous_key_sql() . ' AS previous_valid, ' . stream_gnmi_online_sql('stream_gnmi_gateways') . ' AS online
		FROM stream_gnmi_gateways
		WHERE api_key_id = ?
		OR (previous_api_key_id = ? AND previous_key_expires > NOW())
		ORDER BY api_key_id = ? DESC
		LIMIT 1',
		array($api_key_id, $api_key_id, $api_key_id));

	return is_array($row) ? $row : array();
}

/**
 * Tells whether an API Key is a gateway's: its current key, or its previous
 * one during the grace period.
 *
 * @param array $gateway    The gateway, read with previous_valid.
 * @param int   $api_key_id The API Key presented.
 *
 * @return bool True when it is.
 */
function stream_gnmi_key_valid(array $gateway, int $api_key_id): bool {
	$current = (int) ($gateway['api_key_id'] ?? 0);

	if ($api_key_id <= 0) {
		return false;
	}

	return $current === $api_key_id
		|| (!empty($gateway['previous_valid']) && (int) ($gateway['previous_api_key_id'] ?? 0) === $api_key_id);
}

/**
 * A random version 4 UUID, for a gateway added in Cacti before it runs.
 *
 * @return string The UUID.
 */
function stream_gnmi_new_uuid(): string {
	$bytes    = random_bytes(16);
	$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
	$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

	return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/**
 * Creates the API Key of a gateway, named after it.  It takes no receiver:
 * gateways are authorized by stream_gnmi_authorize().
 *
 * @param string $name The gateway's name.
 *
 * @return array id and token (shown once), or an empty array on failure.
 */
function stream_gnmi_key_create(string $name): array {
	require_once(__DIR__ . '/api_keys.php');

	$key = stream_api_key_generate();

	if (!db_execute_prepared('INSERT INTO stream_api_keys
		(name, prefix, hash, created_by, created)
		VALUES (?, ?, ?, ?, NOW())',
		array(substr(__('gNMI Gateway: %s', $name, 'stream'), 0, 100), $key['prefix'], $key['hash'], (int) ($_SESSION['sess_user_id'] ?? 0)))) {
		return array();
	}

	return array('id' => (int) db_fetch_insert_id(), 'token' => $key['token']);
}

/**
 * Adds a gateway in Cacti, with an API Key of its own, before it runs.  The
 * gateway takes this row when it first registers with the key.
 *
 * @param string      $name  The name.
 * @param string      $notes The notes.
 * @param string|null $tags  The tags, as stored.
 *
 * @return array id and token, or an empty array on failure.
 */
function stream_gnmi_gateway_create(string $name, string $notes, ?string $tags): array {
	$key = stream_gnmi_key_create($name);

	if (!cacti_sizeof($key)) {
		return array();
	}

	if (!db_execute_prepared('INSERT INTO stream_gnmi_gateways
		(uuid, name, notes, tags, api_key_id, enabled, registration)
		VALUES (?, ?, ?, ?, ?, "on", "api")',
		array(stream_gnmi_new_uuid(), $name, $notes, $tags, $key['id']))) {
		stream_gnmi_keys_delete(array($key['id']));

		return array();
	}

	return array('id' => (int) db_fetch_insert_id(), 'token' => $key['token']);
}

/**
 * Gives a gateway a new API Key.  The previous one keeps working for
 * STREAM_GNMI_KEY_GRACE_HOURS, so the gateway's .env can be updated; one
 * still in its grace period from an earlier rotation is deleted now.
 *
 * The grace period ends the previous key for this gateway only.  While
 * another gateway has it as its key, or a receiver takes it, it goes on
 * working for whoever has it, so they are returned for the administrator
 * to be told.
 *
 * @param int   $gateway_id The gateway.
 * @param array $kept       Set to what stream_gnmi_keys_delete() returns: the earlier previous key, when it was not deleted.
 * @param array $shared     Set in the same form to the key that became the previous one, when it will not end with its grace period or its use could not be read.
 *
 * @return string The new key, shown once, or '' on failure.
 */
function stream_gnmi_gateway_rotate_key(int $gateway_id, array &$kept = [], array &$shared = []): string {
	$kept   = [];
	$shared = [];

	$gateway = db_fetch_row_prepared('SELECT id, name, api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = ?', array($gateway_id));

	if (!is_array($gateway) || !cacti_sizeof($gateway)) {
		return '';
	}

	$key = stream_gnmi_key_create((string) $gateway['name']);

	if (!cacti_sizeof($key)) {
		return '';
	}

	// A gateway that could not be saved keeps its keys, and the one made for it is deleted again
	if (!db_execute_prepared('UPDATE stream_gnmi_gateways
		SET previous_api_key_id = ?, previous_key_expires = IF(? > 0, NOW() + INTERVAL ? HOUR, NULL), api_key_id = ?
		WHERE id = ?',
		[(int) $gateway['api_key_id'], (int) $gateway['api_key_id'], STREAM_GNMI_KEY_GRACE_HOURS, $key['id'], $gateway_id])) {
		stream_gnmi_keys_delete([$key['id']]);

		return '';
	}

	if ((int) $gateway['previous_api_key_id'] > 0) {
		$kept = stream_gnmi_keys_delete([(int) $gateway['previous_api_key_id']]);
	}

	if ((int) $gateway['api_key_id'] > 0) {
		$users = stream_gnmi_key_users((int) $gateway['api_key_id'], $gateway_id);

		// A gateway that has the key as its previous key rotated earlier, so its grace period ends first and the key still ends with this one
		if (cacti_sizeof($users) && ($users['why'] != 'used' || cacti_sizeof($users['names']) || cacti_sizeof($users['receivers']))) {
			$shared = [(int) $gateway['api_key_id'] => $users + ['key' => stream_gnmi_key_label((int) $gateway['api_key_id'])]];
		}
	}

	stream_cache_reset();

	return $key['token'];
}

/**
 * Ends the grace period of a gateway's previous API Key now, for a key that
 * must stop working at once.  The gateway's current key is left alone.
 *
 * @param int   $gateway_id The gateway.
 * @param array $kept       Set to what stream_gnmi_keys_delete() returns: the key, when it was not deleted.
 *
 * @return bool Whether there was a previous key to revoke.
 */
function stream_gnmi_gateway_revoke_previous_key(int $gateway_id, array &$kept = []): bool {
	$kept = [];

	$key_id = (int) db_fetch_cell_prepared('SELECT previous_api_key_id FROM stream_gnmi_gateways WHERE id = ?', array($gateway_id));

	if ($key_id <= 0) {
		return false;
	}

	if (!db_execute_prepared('UPDATE stream_gnmi_gateways
		SET previous_api_key_id = 0, previous_key_expires = NULL
		WHERE id = ?
		AND previous_api_key_id = ?',
		array($gateway_id, $key_id))) {
		return false;
	}

	$kept = stream_gnmi_keys_delete([$key_id]);

	stream_cache_reset();

	return true;
}

/**
 * What uses an API Key: gateways, as their current key or as their previous
 * one, and receivers.  A key typed in for a receiver may have been given to
 * a gateway too, and gateways using the database could share one key in
 * version 1.9.
 *
 * @param int $key_id     The key.
 * @param int $gateway_id A gateway that is not counted, 0 for none.
 *
 * @return array Empty when nothing uses it.  Otherwise 'why', which is 'used', or 'unread' when its use could not be read; 'names', the gateways whose current key it is; 'previous', the gateways whose previous key it is; and 'receivers', the receivers that take it.
 */
function stream_gnmi_key_users(int $key_id, int $gateway_id = 0): array {
	require_once(__DIR__ . '/api_keys.php');

	$unread = ['why' => 'unread', 'names' => [], 'previous' => [], 'receivers' => []];

	$gateways = db_fetch_assoc_prepared('SELECT name, api_key_id
		FROM stream_gnmi_gateways
		WHERE id <> ?
		AND (api_key_id = ? OR previous_api_key_id = ?)
		ORDER BY name',
		[$gateway_id, $key_id, $key_id]);

	$receivers = stream_api_key_receivers($key_id);

	if (!is_array($gateways) || $receivers === null) {
		return $unread;
	}

	if (cacti_sizeof($receivers)) {
		$receivers = db_fetch_assoc_prepared('SELECT name
			FROM stream_receivers
			WHERE api_key_id = ?
			ORDER BY name',
			[$key_id]);

		// Receivers whose names could not be read are told of as a key whose use could not be read
		if (!is_array($receivers) || !cacti_sizeof($receivers)) {
			return $unread;
		}
	}

	if (!cacti_sizeof($gateways) && !cacti_sizeof($receivers)) {
		return [];
	}

	$current = array_filter($gateways, static fn (array $gateway): bool => (int) $gateway['api_key_id'] === $key_id);

	return ['why' => 'used', 'names' => array_column($current, 'name'), 'previous' => array_column(array_diff_key($gateways, $current), 'name'), 'receivers' => array_column($receivers, 'name')];
}

/**
 * An API Key as Data Streams > API Keys lists it, by its name and the
 * start of the key, for an administrator who has to find it there.
 *
 * @param int $key_id The key.
 *
 * @return string The name and the start of the key, or the key's id when they cannot be read.
 */
function stream_gnmi_key_label(int $key_id): string {
	$key = db_fetch_row_prepared('SELECT name, prefix FROM stream_api_keys WHERE id = ?', [$key_id]);

	return is_array($key) && cacti_sizeof($key) ? sprintf('%s (cacti_stream_%s_…)', $key['name'], $key['prefix']) : 'id ' . $key_id;
}

/**
 * Deletes gateway API Keys that no receiver and no gateway uses.  The
 * gateway giving a key up is saved or deleted first.
 *
 * A key that is not deleted still works for whoever has it, so each one is
 * logged and returned with the reason, for the administrator to be told:
 * gateways or receivers still use it ('used'), its use could not be read
 * ('unread'), or its deletion did not succeed ('failed').
 *
 * @param array $key_ids The keys.
 *
 * @return array By key not deleted: what stream_gnmi_key_users() returns, with 'why' also 'failed', and 'key', its stream_gnmi_key_label().
 */
function stream_gnmi_keys_delete(array $key_ids): array {
	require_once(__DIR__ . '/api_keys.php');

	$kept = [];

	foreach (array_filter(array_map('intval', $key_ids)) as $key_id) {
		$users = stream_gnmi_key_users($key_id);

		if (cacti_sizeof($users)) {
			$kept[$key_id] = $users;
		} else {
			$deleted = stream_api_key_delete([$key_id]);

			// stream_api_key_delete() does not tell whether its statement ran, so the key is looked for
			$left = db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_api_keys WHERE id = ?', [$key_id]);

			if (!$deleted || $left === false || (int) $left > 0) {
				$kept[$key_id] = ['why' => 'failed', 'names' => [], 'previous' => [], 'receivers' => []];
			}
		}

		if (isset($kept[$key_id])) {
			$kept[$key_id]['key'] = stream_gnmi_key_label($key_id);

			$lines = $kept[$key_id]['why'] == 'used' ? [] : [$kept[$key_id]['why'] == 'unread' ? 'what uses it could not be read' : 'it could not be deleted'];
			$users = [
				'it is also the key of gNMI Gateways (%d): ' => array_merge($kept[$key_id]['names'], $kept[$key_id]['previous']),
				'Stream Receivers (%d) take it: '            => $kept[$key_id]['receivers'],
			];

			// Names are logged ten to a line, each line with their number, and each made safe on its own at the longest a name can be, so that none is cut off
			foreach ($users as $who => $names) {
				foreach (array_chunk($names, 10) as $line) {
					$lines[] = sprintf($who, cacti_sizeof($names)) . implode(', ', array_map(static fn (string $name): string => stream_log_safe($name, 400), $line));
				}
			}

			foreach ($lines as $line) {
				cacti_log(sprintf('WARNING: API Key %d was given up by a gNMI Gateway but not deleted, so it may still work: ', $key_id) . $line, false, 'STREAM');
			}
		}
	}

	return $kept;
}

/**
 * Deletes the previous API Keys of gateways whose grace period ended.  Run
 * by the Stream poller.
 *
 * @return int The keys deleted.
 */
function stream_gnmi_expire_keys(): int {
	if (!db_table_exists('stream_gnmi_gateways') || !db_column_exists('stream_gnmi_gateways', 'previous_api_key_id')) {
		return 0;
	}

	$rows = db_fetch_assoc('SELECT id, previous_api_key_id
		FROM stream_gnmi_gateways
		WHERE previous_api_key_id > 0
		AND (previous_key_expires IS NULL OR previous_key_expires <= NOW())') ?: array();

	foreach ($rows as $row) {
		db_execute_prepared('UPDATE stream_gnmi_gateways
			SET previous_api_key_id = 0, previous_key_expires = NULL
			WHERE id = ?
			AND previous_api_key_id = ?',
			array($row['id'], $row['previous_api_key_id']));

		stream_gnmi_keys_delete(array((int) $row['previous_api_key_id']));
	}

	return cacti_sizeof($rows);
}

/**
 * The key that encrypts device passwords at rest, created on first use and
 * kept in Cacti's settings.  Two requests creating it at once keep the
 * first one saved.
 *
 * @return string The 32 byte key.
 */
function stream_gnmi_secret_key(): string {
	static $key = null;

	if ($key !== null) {
		return $key;
	}

	$stored = base64_decode((string) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', array('stream_gnmi_secret_key')), true);

	if ($stored === false || strlen($stored) !== 32) {
		db_execute_prepared('INSERT IGNORE INTO settings (name, value) VALUES (?, ?)', array('stream_gnmi_secret_key', base64_encode(random_bytes(32))));

		$stored = base64_decode((string) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', array('stream_gnmi_secret_key')), true);
	}

	if ($stored === false || strlen($stored) !== 32) {
		throw new RuntimeException('The gNMI Gateway Device password key cannot be read');
	}

	return $key = $stored;
}

/**
 * Encrypts a device password to keep in Cacti (AES-256-GCM).
 *
 * @param string $secret The password; '' stays ''.
 *
 * @return string The encrypted password.
 */
function stream_gnmi_encrypt(string $secret): string {
	if ($secret === '') {
		return '';
	}

	$iv     = random_bytes(12);
	$tag    = '';
	$cipher = openssl_encrypt($secret, 'aes-256-gcm', stream_gnmi_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, 'stream_gnmi');

	return STREAM_GNMI_ENCRYPTED . base64_encode($iv . $tag . $cipher);
}

/**
 * Decrypts a password stream_gnmi_encrypt() made.
 *
 * @param string $stored The stored password.
 *
 * @return string|null The password, '' for none, or null when it is not one
 *                     Cacti encrypted, such as one sealed to a gateway's key
 *                     by an earlier version, or cannot be decrypted.
 */
function stream_gnmi_decrypt(string $stored): ?string {
	if ($stored === '') {
		return '';
	}

	if (strpos($stored, STREAM_GNMI_ENCRYPTED) !== 0) {
		return null;
	}

	$raw = base64_decode(substr($stored, strlen(STREAM_GNMI_ENCRYPTED)), true);

	if ($raw === false || strlen($raw) < 29) {
		return null;
	}

	$plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', stream_gnmi_secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'stream_gnmi');

	return $plain === false ? null : $plain;
}

/**
 * The credential profiles.
 *
 * @return array Profiles keyed by id.
 */
function stream_gnmi_credentials(): array {
	if (!db_table_exists('stream_gnmi_credentials')) {
		return array();
	}

	$rows = db_fetch_assoc('SELECT * FROM stream_gnmi_credentials ORDER BY name');

	return is_array($rows) ? array_column($rows, null, 'id') : array();
}

/**
 * A device's user name and password: its credential profile's, or its own.
 *
 * @param array $target   The device.
 * @param array $profiles The credential profiles, keyed by id.
 *
 * @return array username, password (null when Cacti cannot read it) and
 *               sealed (a password an earlier version sealed to the
 *               gateway's key, which only the gateway can read).
 */
function stream_gnmi_target_credentials(array $target, array $profiles): array {
	$profile = (int) ($target['credential_id'] ?? 0) > 0 ? ($profiles[(int) $target['credential_id']] ?? null) : null;

	if (is_array($profile)) {
		return array('username' => (string) $profile['username'], 'password' => stream_gnmi_decrypt((string) $profile['password']), 'sealed' => '');
	}

	$stored = (string) ($target['password'] ?? '');
	$plain  = stream_gnmi_decrypt($stored);

	return array('username' => (string) ($target['username'] ?? ''), 'password' => $plain, 'sealed' => $plain === null ? $stored : '');
}

/**
 * Seals the passwords of devices to their gateway's public key, the only
 * form a gateway is given them in.  Cacti keeps every password it can read,
 * so these copies are made again whenever a gateway's key, a device's gateway
 * or a password changes, and nothing needs entering again.
 *
 * @param string $column 'gateway_id', 'id' or 'credential_id'.
 * @param int    $id     Its value.
 *
 * @return int The devices sealed.
 */
function stream_gnmi_reseal(string $column, int $id): int {
	if (!in_array($column, array('gateway_id', 'id', 'credential_id'), true) || $id <= 0) {
		return 0;
	}

	$targets = db_fetch_assoc_prepared("SELECT t.*, g.public_key
		FROM stream_gnmi_targets AS t
		INNER JOIN stream_gnmi_gateways AS g
		ON g.id = t.gateway_id
		WHERE t.$column = ?",
		array($id)) ?: array();

	$profiles = stream_gnmi_credentials();
	$sealed   = 0;

	foreach ($targets as $t) {
		$credentials = stream_gnmi_target_credentials($t, $profiles);
		$copy        = '';

		if ($credentials['password'] === null) {
			$copy = $credentials['sealed'];
		} elseif (stream_gnmi_valid_public_key((string) $t['public_key'])) {
			$copy = stream_gnmi_seal($credentials['password'], (string) $t['public_key']);
			$copy = $copy === false ? '' : $copy;
		}

		db_execute_prepared('UPDATE stream_gnmi_targets SET sealed_password = ? WHERE id = ?', array($copy, $t['id']));

		$sealed++;
	}

	return $sealed;
}

/**
 * Whether this request came over HTTPS.  A proxy's forwarded headers are
 * not trusted, as a client could send them over plain HTTP.
 *
 * @return bool True over HTTPS.
 */
function stream_gnmi_request_secure(): bool {
	return !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
}



/**
 * Tells whether a gateway was in contact recently enough to be Online, as
 * the database computed it with stream_gnmi_online_sql().  last_seen is not
 * compared here, as PHP may run in another time zone than the database.
 *
 * @param array $gateway The gateway, read with online.
 *
 * @return bool True when Online.
 */
function stream_gnmi_gateway_online(array $gateway): bool {
	return !empty($gateway['online']);
}

/**
 * The SQL expression telling whether a gateway is Online, computed by the
 * database so the PHP and database time zones need not agree.
 *
 * @param string $alias The gateway table's alias.
 *
 * @return string The expression.
 */
function stream_gnmi_online_sql(string $alias = 'g'): string {
	return "($alias.last_seen IS NOT NULL AND $alias.last_seen >= NOW() - INTERVAL " . STREAM_GNMI_OFFLINE_AFTER . ' SECOND)';
}

/**
 * Cuts a text a gateway sent to printable characters and a length.
 *
 * @param mixed $value  The value.
 * @param int   $length The longest length kept.
 *
 * @return string The text.
 */
function stream_gnmi_text($value, int $length): string {
	if (!is_scalar($value)) {
		return '';
	}

	return substr(trim((string) preg_replace('/[^\x20-\x7E]/', '', (string) $value)), 0, $length);
}

/**
 * Tells whether a registration presents another public key than the one a
 * gateway registered with.  A gateway added in Cacti has none yet.
 *
 * @param array  $gateway    The gateway.
 * @param string $public_key The PEM public key presented.
 *
 * @return bool True for another key.
 */
function stream_gnmi_public_key_differs(array $gateway, string $public_key): bool {
	return (string) ($gateway['public_key'] ?? '') !== '' && !hash_equals((string) $gateway['public_key'], $public_key);
}

/**
 * Refuses a registration that presents another public key for a gateway's
 * UUID, and logs it, as device passwords are sealed to the key Cacti holds.
 *
 * @param array  $gateway The gateway.
 * @param string $address The address the registration came from.
 *
 * @return array 'status' and 'error'.
 */
function stream_gnmi_public_key_refused(array $gateway, string $address): array {
	if (stream_notify('stream_gnmi_key_changed', (int) $gateway['id'])) {
		cacti_log(sprintf('WARNING: gNMI Gateway %s (%s) was refused from %s, as it registered with another public key than the one Cacti holds for it', stream_log_safe((string) $gateway['name']), $gateway['uuid'], $address), false, 'STREAM');
	}

	return array('status' => 409, 'error' => 'Cacti holds another public key for this gateway; a rebuilt gateway registers with a new UUID and key pair');
}

/**
 * Tells whether a registration comes from the gateway that registered itself
 * through the database under the same UUID: that gateway has no API Key yet,
 * and presents the public key it registered with.  Others can read both, so
 * stream_gnmi_key_proven() is asked too.
 *
 * @param array  $gateway    The gateway of the UUID.
 * @param string $public_key The PEM public key presented.
 *
 * @return bool True when it does.
 */
function stream_gnmi_awaits_key(array $gateway, string $public_key): bool {
	return (int) $gateway['api_key_id'] === 0 && (string) ($gateway['public_key'] ?? '') !== '' && hash_equals((string) $gateway['public_key'], $public_key);
}

/**
 * Tells whether a registration proves that its sender holds the private key
 * of the public key it presents: a signature of its UUID and of its API
 * Key's hash, so it serves no other key.
 *
 * @param string $uuid       The gateway UUID.
 * @param string $public_key The PEM public key presented.
 * @param mixed  $proof      The base64 RSA signature (SHA-256) presented.
 * @param int    $api_key_id The API Key presented.
 *
 * @return bool True when it does.
 */
function stream_gnmi_key_proven(string $uuid, string $public_key, $proof, int $api_key_id): bool {
	$signature = is_string($proof) ? base64_decode($proof, true) : false;
	$hash      = (string) db_fetch_cell_prepared('SELECT hash
		FROM stream_api_keys
		WHERE id = ?',
		array($api_key_id));

	return $signature !== false && $signature !== '' && $hash !== '' && openssl_verify("$uuid\n$hash", $signature, $public_key, OPENSSL_ALGO_SHA256) === 1;
}

/**
 * Refuses an API Key to a gateway that registered itself through the
 * database, as the registration does not prove its key pair.  Gateways of
 * version 1.9 send no proof.
 *
 * @return array 'status' and 'error'.
 */
function stream_gnmi_key_unproven(): array {
	return array('status' => 403, 'error' => 'this gateway registered through the database and did not prove that it holds its private key; update the gateway, or use Rotate Key on its page and put the new key in its .env');
}

/**
 * Joins the registration a gateway made through the database, while
 * stream.php could not be reached, with the gateway its API Key belongs to,
 * which gets its devices.  Runs in the caller's transaction, with the change
 * of the gateway's UUID.  Without proof of the private key, only a gateway
 * without devices is joined, and none are moved.
 *
 * @param array $gateway    The gateway the API Key belongs to.
 * @param array $registered The gateway registered through the database.
 * @param bool  $proven     Whether the registration proved the private key.
 *
 * @return bool False when it could not be done.
 */
function stream_gnmi_gateway_join(array $gateway, array $registered, bool $proven): bool {
	if (!$proven) {
		return db_execute_prepared('DELETE FROM stream_gnmi_gateways
				WHERE id = ?
				AND api_key_id = 0
				AND NOT EXISTS (SELECT 1 FROM stream_gnmi_targets WHERE gateway_id = ?)',
				array($registered['id'], $registered['id']))
			&& db_affected_rows() > 0;
	}

	return db_execute_prepared('DELETE FROM stream_gnmi_gateways
			WHERE id = ?
			AND api_key_id = 0',
			array($registered['id']))
		&& db_affected_rows() > 0
		&& db_execute_prepared('UPDATE stream_gnmi_targets
			SET gateway_id = ?
			WHERE gateway_id = ?',
			array($gateway['id'], $registered['id']));
}

/**
 * Registers a gateway.  Its API Key identifies it: a key created for a
 * gateway on Metric Gateways > Gateways takes that gateway's row, so a
 * rebuilt gateway with a new UUID and key pair simply registers again, and
 * the passwords of its devices are sealed to its new key without being
 * entered again.  The same UUID with another public key is refused, as the
 * gateway keeps both together.  A previous key, in its grace period after a
 * rotation, only keeps the running gateway working and registers none.  A
 * gateway that registered itself through the database takes its API Key
 * here, by presenting the same UUID and public key with a proof of the
 * private key.  A key no gateway has registers a new gateway only when Let
 * Gateways Register Themselves is set, and that gateway waits Disabled for an
 * administrator to Enable it.  A gateway keeps the name an administrator gave
 * it.
 *
 * @param array  $payload    uuid, name, hostname, version, public_key and proof.
 * @param int    $api_key_id The API Key presented.
 * @param string $address    The gateway's address.
 * @param string $via        'api' or 'database'.
 *
 * @return array 'status' (an HTTP status), and 'gateway' or 'error'.
 */
function stream_gnmi_register(array $payload, int $api_key_id, string $address, string $via = 'api'): array {
	$uuid       = (string) ($payload['uuid'] ?? '');
	$public_key = is_string($payload['public_key'] ?? null) ? str_replace("\r", '', $payload['public_key']) : '';
	$hostname   = stream_gnmi_text($payload['hostname'] ?? '', 255);
	$name       = stream_gnmi_text($payload['name'] ?? '', 100);
	$version    = (string) ($payload['version'] ?? '');
	$version    = preg_match('/^[A-Za-z0-9._+-]{0,32}$/', $version) ? $version : '';
	$address    = filter_var($address, FILTER_VALIDATE_IP) ? $address : '';

	if (!stream_gnmi_valid_uuid($uuid)) {
		return array('status' => 400, 'error' => 'invalid uuid');
	}

	if (!stream_gnmi_valid_public_key($public_key)) {
		return array('status' => 400, 'error' => 'public_key must be a PEM RSA public key of 2048 to 8192 bits');
	}

	$name    = $name !== '' ? $name : ($hostname !== '' ? substr($hostname, 0, 100) : $uuid);
	$via     = $via === 'database' ? 'database' : 'api';
	$gateway = stream_gnmi_gateway_by_key($api_key_id);
	$by_uuid = stream_gnmi_gateway_by_uuid($uuid);
	$joined  = false;
	$proven  = false;

	// Gateways using the database could share one API Key in version 1.9; each stays itself
	if (cacti_sizeof($by_uuid) && $api_key_id > 0 && (int) $by_uuid['api_key_id'] === $api_key_id) {
		$gateway = $by_uuid;
	}

	if (cacti_sizeof($gateway)) {
		if ((int) $gateway['api_key_id'] !== $api_key_id) {
			return array('status' => 403, 'error' => 'this API Key was rotated; put the gateway\'s new key in its .env');
		}

		if ($gateway['uuid'] !== $uuid) {
			// Two running gateways sharing a key would take the row from each other
			if (!empty($gateway['registered']) && stream_gnmi_gateway_online($gateway)) {
				return array('status' => 409, 'error' => 'another running gateway uses this API Key; give each gateway its own key');
			}

			if (cacti_sizeof($by_uuid)) {
				if (!stream_gnmi_awaits_key($by_uuid, $public_key)) {
					return array('status' => 409, 'error' => 'this gateway UUID belongs to another gNMI Gateway');
				}

				// Version 1.9 sends no proof; without a device there is no password to give, and the row is not kept
				$proven = stream_gnmi_key_proven($uuid, $public_key, $payload['proof'] ?? null, $api_key_id);
				$joined = true;
			}
		} elseif (stream_gnmi_public_key_differs($gateway, $public_key)) {
			return stream_gnmi_public_key_refused($gateway, $address);
		}

		$rekeyed = !hash_equals((string) $gateway['public_key'], $public_key);

		if ($joined) {
			db_execute('START TRANSACTION');
		}

		$saved = (!$joined || stream_gnmi_gateway_join($gateway, $by_uuid, $proven)) && db_execute_prepared('UPDATE stream_gnmi_gateways
			SET uuid = ?, public_key = ?, hostname = ?, address = ?, version = ?, registration = ?, last_seen = NOW(), registered = NOW()
			WHERE id = ?',
			array($uuid, $public_key, $hostname, $address, $version, $via, $gateway['id']));

		if ($joined) {
			db_execute($saved ? 'COMMIT' : 'ROLLBACK');

			if (!$saved && !$proven) {
				return stream_gnmi_key_unproven();
			}

			if (!$saved) {
				return array('status' => 503, 'error' => 'the gateway could not be saved');
			}

			stream_cache_delete('gnmi_sources', (string) $gateway['id']);
			stream_cache_delete('gnmi_sources', (string) $by_uuid['id']);

			cacti_log(sprintf('NOTE: gNMI Gateway %s, registered through the database, was joined with %s, which its API Key belongs to', stream_log_safe((string) $by_uuid['name']), stream_log_safe((string) $gateway['name'])), false, 'STREAM');
		}

		if ($rekeyed) {
			stream_gnmi_reseal('gateway_id', (int) $gateway['id']);
		}

		if ($gateway['uuid'] !== $uuid && !empty($gateway['registered'])) {
			cacti_log(sprintf('NOTE: gNMI Gateway %s was replaced: %s registered from %s with its API Key and a new key pair, in place of %s', stream_log_safe((string) $gateway['name']), $uuid, $address, $gateway['uuid']), false, 'STREAM');
		}
	} elseif (cacti_sizeof($by_uuid)) {
		if ((int) $by_uuid['api_key_id'] !== 0) {
			return array('status' => 403, 'error' => 'this gateway uses another API Key');
		}

		// A gateway that registered through the database takes the key it presents with its public key
		if (!stream_gnmi_awaits_key($by_uuid, $public_key)) {
			return stream_gnmi_public_key_refused($by_uuid, $address);
		}

		if (!stream_gnmi_key_proven($uuid, $public_key, $payload['proof'] ?? null, $api_key_id)) {
			return stream_gnmi_key_unproven();
		}

		db_execute_prepared('UPDATE stream_gnmi_gateways
			SET api_key_id = ?, hostname = ?, address = ?, version = ?, last_seen = NOW(), registered = NOW()
			WHERE id = ?
			AND api_key_id = 0',
			array($api_key_id, $hostname, $address, $version, $by_uuid['id']));
	} else {
		if (read_config_option('stream_gnmi_self_register') != 'on') {
			return array('status' => 403, 'error' => 'this API Key belongs to no gNMI Gateway; add the gateway on Metric Gateways > Gateways and use the key Cacti shows for it');
		}

		// A registration racing this one inserts first; the row is checked below
		db_execute_prepared('INSERT IGNORE INTO stream_gnmi_gateways
			(uuid, name, hostname, address, version, registration, api_key_id, public_key, enabled, last_seen, registered)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, "", NOW(), NOW())',
			array($uuid, $name, $hostname, $address, $version, $via, $api_key_id, $public_key));

		if (db_affected_rows() > 0) {
			cacti_log(sprintf('NOTE: gNMI Gateway %s (%s) registered from %s and waits Disabled for an administrator to Enable it on Metric Gateways > Gateways', stream_log_safe($name), $uuid, $address), false, 'STREAM');
		}
	}

	$gateway = stream_gnmi_gateway_by_uuid($uuid);

	if (!cacti_sizeof($gateway)) {
		return array('status' => 503, 'error' => 'the gateway could not be saved');
	}

	// A concurrent request may have registered the gateway first, with another key or key pair
	if (!stream_gnmi_key_valid($gateway, $api_key_id)) {
		return array('status' => 403, 'error' => 'this gateway uses another API Key');
	}

	if (!hash_equals((string) $gateway['public_key'], $public_key)) {
		return array('status' => 409, 'error' => 'another gateway registered with this API Key at the same time');
	}

	return array('status' => 200, 'gateway' => $gateway);
}

/**
 * The gateway a request acts for, checked against the API Key presented.  A
 * gateway that registered itself through the database has no key yet: it is
 * told to register, with its public key, and keeps its batches meanwhile.
 *
 * @param string $uuid       The gateway UUID from the X-Gnmi-Gateway header.
 * @param int    $api_key_id The API Key presented.
 * @param string $address    The gateway's address.
 *
 * @return array 'status' and 'gateway' or 'error'.
 */
function stream_gnmi_request_gateway(string $uuid, int $api_key_id, string $address): array {
	$gateway = stream_gnmi_gateway_by_uuid($uuid);

	if (!cacti_sizeof($gateway)) {
		// The gateway registers again when told it is unknown, such as after it was deleted or rebuilt
		return array('status' => 404, 'error' => 'unregistered');
	}

	if ((int) $gateway['api_key_id'] === 0) {
		if (stream_notify('stream_gnmi_key_missing', (int) $gateway['id'])) {
			cacti_log(sprintf('WARNING: gNMI Gateway %s (%s) at %s registered through the database and has no API Key in Cacti until it registers through stream.php.  If this repeats, update the gateway, or use Rotate Key on its page and put the new key in its .env', stream_log_safe((string) $gateway['name']), $gateway['uuid'], $address), false, 'STREAM');
		}

		return array('status' => 404, 'error' => 'unregistered');
	}

	if (!stream_gnmi_key_valid($gateway, $api_key_id)) {
		return array('status' => 403, 'error' => 'this API Key is not this gateway\'s');
	}

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET last_seen = NOW(), address = ?
		WHERE id = ?',
		array(filter_var($address, FILTER_VALIDATE_IP) ? $address : '', $gateway['id']));

	return array('status' => 200, 'gateway' => $gateway);
}

/**
 * The configuration a gateway runs: each of its devices with the classes to
 * subscribe to, and whether to run it ('active'), stop it ('disabled') or
 * stop it and confirm its removal ('remove').  Devices of a disabled gateway
 * are all stopped.
 *
 * A device's password is sent sealed to the gateway's key.  Only an active
 * device comes with its credentials: a gateway needs none to stop one, and is
 * given them again once the device and the gateway are Enabled.
 *
 * @param array $gateway The gateway.
 *
 * @return array|null gateway, poll_interval and targets, or null when they
 *                    could not be read, so the gateway keeps the last
 *                    configuration rather than stopping its devices.
 */
function stream_gnmi_gateway_config(array $gateway): ?array {
	// One snapshot for both reads, so a device saved meanwhile is read wholly before or after its save
	db_execute('START TRANSACTION WITH CONSISTENT SNAPSHOT');

	$targets = db_fetch_assoc_prepared('SELECT *
		FROM stream_gnmi_targets
		WHERE gateway_id = ?
		ORDER BY id',
		array($gateway['id']));

	$classes = db_fetch_assoc_prepared('SELECT tc.target_id, tc.class, tc.path
		FROM stream_gnmi_target_classes AS tc
		INNER JOIN stream_gnmi_targets AS t
		ON t.id = tc.target_id
		WHERE t.gateway_id = ?
		ORDER BY tc.target_id, tc.class',
		array($gateway['id']));

	db_execute('COMMIT');

	if ($targets === false || $classes === false) {
		return null;
	}

	$targets  = $targets ?: array();
	$classes  = $classes ?: array();
	$profiles = stream_gnmi_credentials();

	$by_target = array();

	foreach ($classes as $class) {
		$by_target[$class['target_id']][] = array('class' => $class['class'], 'path' => $class['path']);
	}

	$enabled = ($gateway['enabled'] ?? '') == 'on';
	$config  = array();

	foreach ($targets as $t) {
		if ($t['desired_state'] == 'remove') {
			$state = 'remove';
		} elseif ($enabled && $t['enabled'] == 'on') {
			$state = 'active';
		} else {
			$state = 'disabled';
		}

		$credentials = array('username' => '', 'password' => '', 'sealed' => '');
		$password    = '';

		if ($state == 'active') {
			$credentials = stream_gnmi_target_credentials($t, $profiles);
			$password    = $credentials['password'] === null ? $credentials['sealed'] : (string) ($t['sealed_password'] ?? '');

			// Saved before the gateway had a key
			if ($password === '') {
				$password = (string) stream_gnmi_seal((string) $credentials['password'], (string) ($gateway['public_key'] ?? ''));
			}
		}

		$config[] = array(
			'id'              => (int) $t['id'],
			'name'            => $t['name'],
			'address'         => $t['address'],
			'port'            => (int) $t['port'],
			'username'        => $credentials['username'],
			'password'        => $password,
			'tls'             => $t['tls'],
			'tls_server_name' => $t['tls_server_name'],
			'origin'          => $t['origin'],
			'encoding'        => $t['encoding'],
			'mode'            => $t['mode'],
			'sample_interval' => (int) $t['sample_interval'],
			'state'           => $state,
			'classes'         => $by_target[$t['id']] ?? array(),
		);
	}

	return array(
		'gateway'       => array(
			'id'      => (int) $gateway['id'],
			'name'    => $gateway['name'],
			'enabled' => $enabled,
		),
		'poll_interval' => STREAM_GNMI_POLL_INTERVAL,
		'targets'       => $config,
	);
}

/**
 * Records a gateway's status report: its backlog of batches cached while
 * Cacti could not be reached, each device's status, and the devices it
 * stopped after they were Removed, which are deleted now.
 *
 * @param array $gateway The gateway.
 * @param array $payload backlog, message, targets (id, status, message,
 *                       last_update, updates) and removed (ids).
 *
 * @return array updated and removed counts.
 */
function stream_gnmi_gateway_status(array $gateway, array $payload): array {
	$reported = array('connecting', 'streaming', 'error', 'disabled');
	$updated  = 0;
	$removed  = 0;

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET backlog = ?, status_message = ?, last_seen = NOW()
		WHERE id = ?',
		array(max(0, min(4294967295, (int) ($payload['backlog'] ?? 0))), stream_gnmi_text($payload['message'] ?? '', 255), $gateway['id']));

	$targets = is_array($payload['targets'] ?? null) ? array_slice($payload['targets'], 0, 10000) : array();

	foreach ($targets as $t) {
		if (!is_array($t) || !in_array($t['status'] ?? '', $reported, true) || (int) ($t['id'] ?? 0) <= 0) {
			continue;
		}

		$status = (string) $t['status'];
		$update = max(0, (int) ($t['last_update'] ?? 0));

		// status_changed is assigned before status, as MySQL assigns from left to right
		db_execute_prepared('UPDATE stream_gnmi_targets
			SET status_changed = IF(status != IF(desired_state = "remove", "removing", ?), NOW(), status_changed),
			status = IF(desired_state = "remove", "removing", ?),
			status_message = ?,
			last_update = IF(? > 0, FROM_UNIXTIME(?), last_update),
			updates = ?
			WHERE id = ?
			AND gateway_id = ?',
			array($status, $status, stream_gnmi_text($t['message'] ?? '', 255), $update, $update, max(0, (int) ($t['updates'] ?? 0)), (int) $t['id'], $gateway['id']));

		$updated++;
	}

	$ids = is_array($payload['removed'] ?? null) ? array_slice($payload['removed'], 0, 10000) : array();

	foreach ($ids as $id) {
		if ((int) $id > 0 && stream_gnmi_target_delete((int) $id, (int) $gateway['id'], true)) {
			$removed++;
		}
	}

	return array('updated' => $updated, 'removed' => $removed);
}

/**
 * Deletes a device and its classes.
 *
 * @param int  $target_id   The device.
 * @param int  $gateway_id  Its gateway, or 0 for any.
 * @param bool $only_remove Only when it is being Removed, as a gateway's
 *                          confirmation must not delete a device that was
 *                          put back.
 *
 * @return bool True when it was deleted.
 */
function stream_gnmi_target_delete(int $target_id, int $gateway_id = 0, bool $only_remove = false): bool {
	$sql_where  = 'WHERE t.id = ?';
	$sql_params = array($target_id);

	if ($gateway_id > 0) {
		$sql_where   .= ' AND t.gateway_id = ?';
		$sql_params[] = $gateway_id;
	}

	if ($only_remove) {
		$sql_where .= ' AND t.desired_state = "remove"';
	}

	$gateway = db_fetch_cell_prepared("SELECT t.gateway_id FROM stream_gnmi_targets AS t $sql_where", $sql_params);

	if ($gateway === false || $gateway === null || $gateway === '') {
		return false;
	}

	// One statement checks the state and deletes the device with its classes, so a device put back meanwhile keeps both
	db_execute_prepared("DELETE t, tc
		FROM stream_gnmi_targets AS t
		LEFT JOIN stream_gnmi_target_classes AS tc
		ON tc.target_id = t.id
		$sql_where",
		$sql_params);

	stream_cache_delete('gnmi_sources', (string) (int) $gateway);

	return db_affected_rows() > 0;
}

/**
 * Tag names the gateway sets on every value itself, which an administrator's
 * tags may not replace.
 */
const STREAM_GNMI_RESERVED_TAGS = array('host', 'path', 'source', 'subscription-name');

/**
 * Reads the tags an administrator enters for a gateway or a device, one
 * name=value pair per line, as Device Rules read them: |tag:site| in a rule's
 * Site, for instance.
 *
 * @param string $text The tags as entered.
 *
 * @return array The tags by name, and the lines that are not a valid pair.
 */
function stream_gnmi_tags_parse(string $text): array {
	$tags = array();
	$bad  = array();

	foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
		$line = trim($line);

		if ($line === '') {
			continue;
		}

		$pair  = explode('=', $line, 2);
		$name  = trim($pair[0]);
		$value = trim($pair[1] ?? '');

		if (cacti_sizeof($pair) != 2 || !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $name) || $value === '' || strlen($value) > 255
			|| preg_match('/[\x00-\x1F\x7F|]/', $value) || in_array(strtolower($name), STREAM_GNMI_RESERVED_TAGS, true)) {
			$bad[] = $line;

			continue;
		}

		$tags[$name] = $value;
	}

	return array($tags, $bad);
}

/**
 * Decodes the tags stored on a gateway or a device.
 *
 * @param mixed $json The stored tags.
 *
 * @return array The tags by name.
 */
function stream_gnmi_tags_decode($json): array {
	$tags = json_decode((string) $json, true);

	return is_array($tags) ? array_map('strval', $tags) : array();
}

/**
 * Formats stored tags for the form, one name=value pair per line.
 *
 * @param mixed $json The stored tags.
 *
 * @return string The tags.
 */
function stream_gnmi_tags_text($json): string {
	$lines = array();

	foreach (stream_gnmi_tags_decode($json) as $name => $value) {
		$lines[] = $name . '=' . $value;
	}

	return implode("\n", $lines);
}

/**
 * Encodes tags to store, or NULL for none.
 *
 * @param array $tags The tags by name.
 *
 * @return string|null The stored tags.
 */
function stream_gnmi_tags_encode(array $tags): ?string {
	return cacti_sizeof($tags) ? (string) json_encode($tags, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
}

/**
 * The SQL of a gNMI device's Cacti Device id, from the stream_hosts row of
 * the gNMI Gateway provider under its name, so another provider's sender of
 * the same name is not taken for it.
 *
 * @param string $alias The alias of stream_gnmi_targets.
 *
 * @return string The subquery.
 */
function stream_gnmi_host_id_sql(string $alias = 't'): string {
	return "(SELECT MAX(sh.host_id)
			FROM stream_hosts AS sh
			INNER JOIN stream_providers AS sp
			ON sp.id = sh.provider_id
			WHERE sh.host = $alias.name
			AND sp.provider = 'openconfig_gnmi')";
}

/**
 * The Cacti Device cell of a gNMI device in a list: a link to the Device,
 * or a note when there is none yet or the user may not see it.
 *
 * @param int    $host_id  The Device, or 0.
 * @param string $url_path Cacti's URL path.
 *
 * @return string The cell's HTML.
 */
function stream_gnmi_host_cell(int $host_id, string $url_path): string {
	if ($host_id <= 0) {
		return '<em>' . __('None Yet', 'stream') . '</em>';
	}

	if (!is_device_allowed($host_id)) {
		return '<em>' . __('Hidden', 'stream') . '</em>';
	}

	return "<a class='linkEditMain' href='" . html_escape($url_path . 'host.php?action=edit&id=' . $host_id) . "'>" . html_escape((string) db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($host_id))) . '</a>';
}

/**
 * Lists tags as name=value pairs for display.
 *
 * @param array $tags The tags by name.
 *
 * @return string The tags, or None.
 */
function stream_gnmi_tags_summary(array $tags): string {
	$pairs = array();

	foreach ($tags as $name => $value) {
		$pairs[] = $name . '=' . $value;
	}

	return cacti_sizeof($pairs) ? implode(', ', $pairs) : __('None', 'stream');
}

/**
 * The device names a gateway may send data for, each with the tags added to
 * its values: the gateway's, overridden by the device's own.  A gateway only
 * streams from its own devices, so a metric naming any other source is
 * dropped.  Cached for 30 seconds.
 *
 * @param int $gateway_id The gateway.
 *
 * @return array|null Name => tags, or null when they could not be read.
 */
function stream_gnmi_gateway_sources(int $gateway_id): ?array {
	$sources = stream_cache_get('gnmi_sources', (string) $gateway_id, 30, function () use ($gateway_id) {
		$rows = db_fetch_assoc_prepared('SELECT t.name, t.tags, g.tags AS gateway_tags
			FROM stream_gnmi_targets AS t
			INNER JOIN stream_gnmi_gateways AS g
			ON g.id = t.gateway_id
			WHERE t.gateway_id = ?',
			array($gateway_id));

		if ($rows === false) {
			return false;
		}

		$sources = array();

		foreach ($rows ?: array() as $row) {
			$sources[(string) $row['name']] = stream_gnmi_tags_decode($row['tags'] ?? '') + stream_gnmi_tags_decode($row['gateway_tags'] ?? '');
		}

		return $sources;
	});

	// A failed read is not kept, so the next batch reads again
	if (!is_array($sources)) {
		stream_cache_delete('gnmi_sources', (string) $gateway_id);

		return null;
	}

	return $sources;
}

/**
 * Keeps the metrics of a batch whose source is one of the gateway's devices,
 * adding the tags set on the device and its gateway.  A tag the metric
 * carries itself, such as an interface name, is kept.  Only a metric with
 * the path or subscription tag a gateway sets is stored on its source, so
 * one without is dropped rather than stored on the device its host or
 * agent_host tag names.
 *
 * @param array $metrics The decoded Telegraf metrics.
 * @param array $sources The gateway's device names => their tags.
 *
 * @return array The metrics kept and the number dropped.
 */
function stream_gnmi_filter_metrics(array $metrics, array $sources): array {
	$kept    = array();
	$dropped = 0;

	foreach ($metrics as $metric) {
		$source = is_array($metric) && is_array($metric['tags'] ?? null) ? (string) ($metric['tags']['source'] ?? '') : '';

		$routed = is_array($metric) && (isset($metric['tags']['path']) || isset($metric['tags']['subscription']));

		if ($source !== '' && $routed && isset($sources[$source])) {
			if (is_array($sources[$source]) && cacti_sizeof($sources[$source])) {
				$metric['tags'] += $sources[$source];
			}

			$kept[] = $metric;
		} else {
			$dropped++;
		}
	}

	return array($kept, $dropped);
}

/**
 * Stores a gateway's batch of metrics, in Telegraf JSON, through the gNMI
 * Gateway HTTP/HTTPS receiver, and counts it on the gateway.
 *
 * @param array  $gateway  The gateway.
 * @param string $body     The batch.
 * @param string $host     The gateway's address.
 * @param array  $receiver The gNMI Gateway HTTP/HTTPS receiver.
 *
 * @return array 'status' and the accepted and dropped counts.
 */
function stream_gnmi_metrics(array $gateway, string $body, string $host, array $receiver): array {
	if (($gateway['enabled'] ?? '') != 'on') {
		return array('status' => 403, 'error' => 'this gateway is disabled');
	}

	$json = json_decode($body, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

	if (!is_array($json) || !is_array($json['metrics'] ?? null)) {
		return array('status' => 400, 'error' => 'expected Telegraf JSON with a metrics list');
	}

	$sources = stream_gnmi_gateway_sources((int) $gateway['id']);

	// The gateway keeps a batch Cacti cannot check or store, and sends it again
	if ($sources === null) {
		return array('status' => 503, 'error' => 'the gateway\'s devices could not be read');
	}

	// Each metric is copied with the tags of its device added
	$tags = array_map('cacti_sizeof', array_filter($sources, 'is_array'));

	stream_memory_reserve(cacti_sizeof($json['metrics']) * (900 + 80 * max(array(0, ...array_values($tags)))));

	list($metrics, $dropped) = stream_gnmi_filter_metrics($json['metrics'], $sources);

	unset($json);

	$accepted = 0;

	if (cacti_sizeof($metrics)) {
		$batch  = array('metrics' => $metrics);
		$stored = process_telegraf($batch, $host, (int) $receiver['id'], (int) $receiver['provider_id']);

		if ($stored === false) {
			return array('status' => 503, 'error' => 'the metrics could not be stored');
		}

		$accepted = (int) $stored;
	}

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET batches = batches + 1, metrics = metrics + ?, last_batch = NOW(), last_seen = NOW()
		WHERE id = ?',
		array($accepted, $gateway['id']));

	if ($dropped > 0 && stream_notify('stream_gnmi_foreign', (int) $gateway['id'])) {
		cacti_log(sprintf('WARNING: gNMI Gateway %s sent %d metrics for devices it does not stream from; they were dropped', stream_log_safe((string) $gateway['name']), $dropped), false, 'STREAM');
	}

	return array('status' => 200, 'accepted' => $accepted, 'dropped' => $dropped);
}

/**
 * Answers a gateway request.  stream.php authorizes it and reads its body
 * first.
 *
 * @param string $op         register, config, status or metrics.
 * @param array  $receiver   The gNMI Gateway HTTP/HTTPS receiver.
 * @param int    $api_key_id The API Key presented, 0 for none.
 * @param string $uuid       The X-Gnmi-Gateway header.
 * @param string $body       The request body.
 * @param string $address    The gateway's address.
 *
 * @return array The HTTP status and the JSON response.
 */
function stream_gnmi_handle(string $op, array $receiver, int $api_key_id, string $uuid, string $body, string $address): array {
	if ($op == 'register') {
		$payload = json_decode($body, true, 4);

		if (!is_array($payload)) {
			return array(400, array('error' => 'expected a JSON object'));
		}

		$result = stream_gnmi_register($payload, $api_key_id, $address, 'api');

		if ($result['status'] != 200) {
			return array($result['status'], array('error' => $result['error']));
		}

		return array(200, array(
			'gateway_id'    => (int) $result['gateway']['id'],
			'name'          => $result['gateway']['name'],
			'enabled'       => $result['gateway']['enabled'] == 'on',
			'poll_interval' => STREAM_GNMI_POLL_INTERVAL,
		));
	}

	$result = stream_gnmi_request_gateway($uuid, $api_key_id, $address);

	if ($result['status'] != 200) {
		return array($result['status'], array('error' => $result['error']));
	}

	$gateway = $result['gateway'];

	switch ($op) {
		case 'config':
			$config = stream_gnmi_gateway_config($gateway);

			return $config === null ? array(503, array('error' => 'the configuration could not be read')) : array(200, $config);
		case 'status':
			$payload = json_decode($body, true, 5);

			if (!is_array($payload)) {
				return array(400, array('error' => 'expected a JSON object'));
			}

			return array(200, stream_gnmi_gateway_status($gateway, $payload));
		case 'metrics':
			$result = stream_gnmi_metrics($gateway, $body, $address, $receiver);
			$status = $result['status'];

			unset($result['status']);

			return array($status, $result);
	}

	return array(404, array('error' => 'unknown operation'));
}

/**
 * Validates a device as entered on its edit page.
 *
 * @param array $target name, address, port, username, tls, encoding, mode,
 *                      origin, tls_server_name and sample_interval.
 *
 * @return array Field => error message, empty when it is valid.
 */
function stream_gnmi_target_errors(array $target): array {
	$errors = array();

	// The name becomes the Stream sender name, so the Device of its data
	if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/', (string) ($target['name'] ?? ''))) {
		$errors['name'] = __('The Name must be 1 to 64 letters, digits, dots, dashes, colons or underscores, starting with a letter or digit.', 'stream');
	}

	$address = (string) ($target['address'] ?? '');

	if (!filter_var($address, FILTER_VALIDATE_IP) && !preg_match('/^(?=.{1,253}$)[A-Za-z0-9]([A-Za-z0-9-]{0,62})(\.[A-Za-z0-9]([A-Za-z0-9-]{0,62}))*\.?$/', $address)) {
		$errors['address'] = __('The Address must be a hostname or an IP address.', 'stream');
	}

	$port = $target['port'] ?? '';

	if (!is_numeric($port) || (int) $port < 1 || (int) $port > 65535 || (string) (int) $port !== (string) $port) {
		$errors['port'] = __('The Port must be from 1 to 65535.', 'stream');
	}

	if (!preg_match('/^[\x21-\x7E]{0,100}$/', (string) ($target['username'] ?? ''))) {
		$errors['username'] = __('The User Name may hold up to 100 printable characters without spaces.', 'stream');
	}

	if (!preg_match('/^[A-Za-z0-9._-]{0,255}$/', (string) ($target['tls_server_name'] ?? ''))) {
		$errors['tls_server_name'] = __('The TLS Server Name must be a hostname.', 'stream');
	}

	if (!preg_match('/^[A-Za-z0-9._-]{0,64}$/', (string) ($target['origin'] ?? ''))) {
		$errors['origin'] = __('The Origin may hold up to 64 letters, digits, dots, dashes or underscores.', 'stream');
	}

	foreach (array('tls' => stream_gnmi_tls_modes(), 'encoding' => stream_gnmi_encodings(), 'mode' => stream_gnmi_modes(), 'sample_interval' => stream_gnmi_sample_intervals()) as $field => $choices) {
		if (!array_key_exists((string) ($target[$field] ?? ''), $choices)) {
			$errors[$field] = __('Choose a value from the list.', 'stream');
		}
	}

	return $errors;
}

/**
 * Reads the Additional Paths of a device: one class per line, its name, a
 * space or equals sign, and its gNMI path, such as
 * 'arista_queues /interfaces/interface/state/queues'.  A path may start with
 * a module or origin and a colon, which is sent as the path tag.
 *
 * @param string $text The text entered.
 *
 * @return array The classes (class => path) and the lines in error.
 */
function stream_gnmi_custom_paths(string $text): array {
	$classes = array();
	$errors  = array();

	foreach (preg_split('/\R/', $text) ?: array() as $line) {
		$line = trim($line);

		if ($line === '' || $line[0] === '#') {
			continue;
		}

		if (preg_match('/^([A-Za-z][A-Za-z0-9_]{0,63})\s*(?:=|\s)\s*((?:[A-Za-z0-9._-]+:)?\/[A-Za-z0-9_\/:\[\]=*.@ -]{0,500})$/', $line, $matches) && strpos($matches[2], '//') === false) {
			$classes[$matches[1]] = rtrim($matches[2]);
		} else {
			$errors[] = $line;
		}
	}

	return array($classes, $errors);
}

/**
 * Saves a device's classes: the catalogue classes chosen and the
 * Additional Paths.
 *
 * @param int   $target_id The device.
 * @param array $chosen    Catalogue class names.
 * @param array $custom    Additional classes, class => path.
 *
 * @return bool Whether every write succeeded; run it in a transaction to
 *              roll back a partial save.
 */
function stream_gnmi_target_classes_save(int $target_id, array $chosen, array $custom): bool {
	$catalogue = stream_gnmi_catalogue_classes();
	$rows      = array();

	foreach ($chosen as $class) {
		if (isset($catalogue[$class])) {
			$rows[$class] = array($target_id, $class, $catalogue[$class]['path'], 0);
		}
	}

	foreach ($custom as $class => $path) {
		if (!isset($rows[$class])) {
			$rows[$class] = array($target_id, (string) $class, (string) $path, 1);
		}
	}

	if (!db_execute_prepared('DELETE FROM stream_gnmi_target_classes
		WHERE target_id = ?',
		array($target_id))) {
		return false;
	}

	foreach ($rows as $row) {
		if (!db_execute_prepared('INSERT INTO stream_gnmi_target_classes
			(target_id, class, path, custom)
			VALUES (?, ?, ?, ?)',
			$row)) {
			return false;
		}
	}

	return true;
}

/**
 * Enables or Disables devices.  Their gateway stops or starts their
 * subscriptions at its next configuration exchange.
 *
 * @param array $ids     The devices.
 * @param bool  $enabled Enable or Disable.
 *
 * @return void
 */
function stream_gnmi_targets_enable(array $ids, bool $enabled): void {
	foreach (array_filter(array_map('intval', $ids)) as $id) {
		db_execute_prepared('UPDATE stream_gnmi_targets
			SET enabled = ?, status = IF(desired_state = "remove", status, ?), status_changed = NOW()
			WHERE id = ?',
			array($enabled ? 'on' : '', $enabled ? 'pending' : 'disabled', $id));
	}
}

/**
 * Removes devices.  Their gateway first ends each subscription, so the
 * device stops streaming, then disconnects and confirms, and the device is
 * deleted on its confirmation.  A device whose gateway is disabled or gone
 * would wait forever, so it is deleted at once.
 *
 * @param array $ids The devices.
 *
 * @return array The numbers marked for removal and deleted at once.
 */
function stream_gnmi_targets_remove(array $ids): array {
	$marked  = 0;
	$deleted = 0;

	foreach (array_filter(array_map('intval', $ids)) as $id) {
		$gateway = db_fetch_row_prepared('SELECT g.id, g.enabled
			FROM stream_gnmi_targets AS t
			LEFT JOIN stream_gnmi_gateways AS g
			ON g.id = t.gateway_id
			WHERE t.id = ?',
			array($id));

		if (!is_array($gateway) || !cacti_sizeof($gateway)) {
			continue;
		}

		if (empty($gateway['id']) || $gateway['enabled'] != 'on') {
			$deleted += stream_gnmi_target_delete($id) ? 1 : 0;

			continue;
		}

		db_execute_prepared('UPDATE stream_gnmi_targets
			SET desired_state = "remove", status = "removing", status_changed = NOW()
			WHERE id = ?',
			array($id));

		$marked++;
	}

	return array($marked, $deleted);
}

/**
 * Deletes gateways and their devices.  A deleted gateway that is still
 * running registers again and, finding none of its devices in its new
 * configuration, ends their subscriptions and disconnects from them.
 *
 * Each gateway goes in one transaction that locks it first, as a device
 * save does, so a save running meanwhile either finishes first or finds
 * the gateway gone, and no device or class row is left behind.
 *
 * @param array $ids  The gateways.
 * @param array $kept Set to what stream_gnmi_keys_delete() returns: the gateways' keys that were not deleted.
 *
 * @return int The gateways deleted.
 */
function stream_gnmi_gateways_delete(array $ids, array &$kept = []): int {
	$deleted = 0;
	$kept    = [];

	foreach (array_filter(array_map('intval', $ids)) as $id) {
		db_execute('START TRANSACTION');

		$keys = db_fetch_row_prepared('SELECT api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = ? FOR UPDATE', array($id));

		$ok = is_array($keys) && cacti_sizeof($keys)
			&& db_execute_prepared('DELETE t, tc
				FROM stream_gnmi_targets AS t
				LEFT JOIN stream_gnmi_target_classes AS tc
				ON tc.target_id = t.id
				WHERE t.gateway_id = ?',
				array($id))
			&& db_execute_prepared('DELETE FROM stream_gnmi_gateways
				WHERE id = ?',
				array($id));

		db_execute($ok ? 'COMMIT' : 'ROLLBACK');

		stream_cache_delete('gnmi_sources', (string) $id);

		// The gateway's own API Keys go with it; one not deleted here may go with a gateway deleted later
		if ($ok) {
			$own  = [(int) $keys['api_key_id'], (int) $keys['previous_api_key_id']];
			$kept = stream_gnmi_keys_delete($own) + array_diff_key($kept, array_flip($own));
		}

		$deleted += $ok ? 1 : 0;
	}

	return $deleted;
}

/**
 * Enables or Disables gateways.  A disabled gateway stops every device and
 * its data is refused.
 *
 * @param array $ids     The gateways.
 * @param bool  $enabled Enable or Disable.
 *
 * @return void
 */
function stream_gnmi_gateways_enable(array $ids, bool $enabled): void {
	foreach (array_filter(array_map('intval', $ids)) as $id) {
		db_execute_prepared('UPDATE stream_gnmi_gateways
			SET enabled = ?
			WHERE id = ?',
			array($enabled ? 'on' : '', $id));
	}
}

/**
 * The details flyout of an gNMI Gateway Device, as the JSON sections the
 * shared Stream flyout renders as text: the device and its gateway, the
 * paths it is subscribed to, and the Cacti Device its data is stored on.
 *
 * @param int    $id       The gNMI Gateway Device.
 * @param string $url_path Cacti's URL path, for links outside the plugin.
 *
 * @return array title, subtitle and sections, or error.
 */
function stream_gnmi_device_details(int $id, string $url_path = '/'): array {
	$t = db_fetch_row_prepared('SELECT t.*, g.name AS gateway_name, g.enabled AS gateway_enabled, g.tags AS gateway_tags, ' . stream_gnmi_online_sql('g') . ' AS gateway_online
		FROM stream_gnmi_targets AS t
		LEFT JOIN stream_gnmi_gateways AS g
		ON g.id = t.gateway_id
		WHERE t.id = ?',
		array($id));

	if (!is_array($t) || !cacti_sizeof($t)) {
		return array('error' => __('The gNMI Gateway Device no longer exists.', 'stream'));
	}

	$profiles    = stream_gnmi_credentials();
	$profile     = $profiles[(int) ($t['credential_id'] ?? 0)] ?? null;
	$credentials = stream_gnmi_target_credentials($t, $profiles);

	if ($credentials['password'] === null && $credentials['sealed'] !== '') {
		$password_state = __('Sealed to the gateway by an earlier version; enter it again to keep it in Cacti', 'stream');
	} elseif ($credentials['password'] === null) {
		$password_state = __('Cannot be read', 'stream');
	} else {
		$password_state = $credentials['password'] !== '' ? __('Set, kept encrypted', 'stream') : __('Not Set', 'stream');
	}

	$statuses  = stream_gnmi_statuses();
	$tls       = stream_gnmi_tls_modes();
	$encodings = stream_gnmi_encodings();
	$modes     = stream_gnmi_modes();
	$intervals = stream_gnmi_sample_intervals();
	$gateway   = (string) $t['gateway_name'];

	if ($gateway !== '' && empty($t['gateway_online'])) {
		$gateway .= ' (' . __('Offline', 'stream') . ')';
	}

	$general = array(
		array(__('Name', 'stream'), (string) $t['name']),
		array(__('Gateway', 'stream'), $gateway),
		array(__('Address', 'stream'), $t['address'] . ':' . $t['port']),
		array(__('Credentials', 'stream'), $profile !== null ? __('Profile %s', (string) $profile['name'], 'stream') : __('This Device\'s Own', 'stream')),
		array(__('User Name', 'stream'), $credentials['username']),
		array(__('Password', 'stream'), $password_state),
		array(__('Transport Security', 'stream'), $tls[$t['tls']] ?? (string) $t['tls']),
		array(__('Encoding', 'stream'), $encodings[$t['encoding']] ?? (string) $t['encoding']),
		array(__('Mode', 'stream'), $modes[$t['mode']] ?? (string) $t['mode']),
		array(__('Sample Interval', 'stream'), $intervals[$t['sample_interval']] ?? $t['sample_interval'] . 's'),
		array(__('Origin', 'stream'), (string) $t['origin']),
		array(__('Tags', 'stream'), stream_gnmi_tags_summary(stream_gnmi_tags_decode($t['tags'] ?? '') + stream_gnmi_tags_decode($t['gateway_tags'] ?? ''))),
		array(__('Enabled', 'stream'), $t['enabled'] == 'on' ? __('Yes', 'stream') : __('No', 'stream')),
		array(__('Status', 'stream'), ($statuses[$t['status']] ?? (string) $t['status']) . ($t['status_message'] != '' ? ' - ' . $t['status_message'] : '')),
		array(__('Updates', 'stream'), number_format_i18n((float) $t['updates'])),
		array(__('Last Update', 'stream'), (string) $t['last_update']),
	);

	$sections = array(array('title' => __('General', 'stream'), 'kind' => 'dl', 'items' => $general));

	// The metrics received of each class, from the sender's latest values
	$metrics = array_column(db_fetch_assoc_prepared('SELECT ml.class, COUNT(*) AS metrics
		FROM stream_metrics_last AS ml
		INNER JOIN stream_providers AS sp
		ON sp.id = ml.provider_id
		WHERE ml.host = ?
		AND sp.provider = "openconfig_gnmi"
		GROUP BY ml.class',
		array($t['name'])) ?: array(), 'metrics', 'class');

	$base = 'stream_metrics.php?header=false&reset=true&host=' . urlencode((string) $t['name']) . '&receiver=-1&field=-1&provider=-1&template=all&filter=&class=';
	$rows = array();

	foreach (db_fetch_assoc_prepared('SELECT class, path, custom
		FROM stream_gnmi_target_classes
		WHERE target_id = ?
		ORDER BY class',
		array($id)) ?: array() as $c) {
		$count  = (int) ($metrics[$c['class']] ?? 0);
		$rows[] = array(
			array('text' => (string) $c['class'], 'href' => $count > 0 ? $base . urlencode((string) $c['class']) : ''),
			(string) $c['path'],
			$c['custom'] ? __('Additional Path', 'stream') : __('Catalogue', 'stream'),
			number_format_i18n($count),
		);
	}

	$sections[] = array(
		'title'   => __('Subscribed Paths', 'stream'),
		'kind'    => 'table',
		'headers' => array(__('Class', 'stream'), __('Path', 'stream'), __('From', 'stream'), __('Metrics', 'stream')),
		'nowrap'  => array(0, 2, 3),
		'rows'    => $rows,
		'empty'   => __('No paths are subscribed to.  Edit the device to choose its classes.', 'stream'),
	);

	$host = db_fetch_row_prepared('SELECT h.id, h.description, h.hostname, h.status, h.disabled
		FROM stream_hosts AS sh
		INNER JOIN stream_providers AS sp
		ON sp.id = sh.provider_id
		INNER JOIN host AS h
		ON h.id = sh.host_id
		WHERE sh.host = ?
		AND sp.provider = "openconfig_gnmi"
		LIMIT 1',
		array($t['name']));

	$host   = is_array($host) ? $host : array();
	$hidden = cacti_sizeof($host) && !is_device_allowed((int) $host['id']);

	if ($hidden) {
		$host       = array();
		$sections[] = array('title' => __('Cacti Device', 'stream'), 'kind' => 'dl', 'items' => array(array(__('Device', 'stream'), __('Hidden by your Device permissions', 'stream'))));
	} elseif (cacti_sizeof($host)) {
		$sections[] = array('title' => __('Cacti Device', 'stream'), 'kind' => 'dl', 'items' => array(
			array(__('Device', 'stream'), (string) $host['description']),
			array(__('Device ID', 'stream'), (string) $host['id']),
			array(__('Status', 'stream'), $host['disabled'] == 'on' ? __('Disabled', 'stream') : (array(HOST_UNKNOWN => __('Unknown', 'stream'), HOST_DOWN => __('Down', 'stream'), HOST_RECOVERING => __('Recovering', 'stream'), HOST_UP => __('Up', 'stream'))[(int) $host['status']] ?? '')),
		));
	} else {
		$sections[] = array('title' => __('Cacti Device', 'stream'), 'kind' => 'dl', 'items' => array(array(__('Device', 'stream'), __('None yet: Device Automation creates it when data arrives', 'stream'))));
	}

	$actions = array(
		array('label' => __('Edit gNMI Gateway Device', 'stream'), 'href' => 'stream_gnmi_devices.php?header=false&action=edit&id=' . $id),
		array('label' => __('gNMI Gateway', 'stream'), 'href' => 'stream_gnmi_gateways.php?header=false&action=edit&id=' . (int) $t['gateway_id']),
	);

	if (cacti_sizeof($metrics)) {
		$actions[] = array('label' => __('Device Metrics', 'stream'), 'href' => 'stream_metrics.php?header=false&reset=true&host=' . urlencode((string) $t['name']) . '&receiver=-1&class=-1&field=-1&provider=-1&template=all&filter=');
	}

	if (cacti_sizeof($host)) {
		$actions[] = array('label' => __('Data Sources', 'stream'), 'href' => 'stream_data_sources.php?header=false&reset=true&host_id=' . (int) $host['id'] . '&state=all&age=any&filter=');
		$actions[] = array('label' => __('Edit Device', 'stream'), 'href' => $url_path . 'host.php?header=false&action=edit&id=' . (int) $host['id']);
	}

	$sections[] = array('title' => __('Actions', 'stream'), 'kind' => 'actions', 'items' => $actions);

	return array(
		'title'    => (string) $t['name'],
		'subtitle' => implode(' · ', array_filter(array($t['address'] . ':' . $t['port'], (string) $t['gateway_name'], $statuses[$t['status']] ?? ''))),
		'sections' => $sections,
	);
}