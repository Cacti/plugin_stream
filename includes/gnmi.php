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
 * gNMI Gateways (Data Streams > Interface Gateways and Interface Devices).  A gateway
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
 * Decides whether a gateway request is authorized: by a Data Streams > API
 * Key, which identifies the gateway's key, or else by the API Key or user
 * name and password of the gNMI Gateway HTTP/HTTPS receiver its data is
 * stored through.  A receiver set to accept data without authentication never
 * authorizes a gateway: gateways read device configuration.
 *
 * @param array  $receiver The gNMI Gateway HTTP/HTTPS receiver.
 * @param string $token    The bearer token presented.
 *
 * @return int|null The API Key id, 0 when the receiver's own credentials
 *                  were used, or null when the request is refused.
 */
function stream_gnmi_authorize(array $receiver, string $token): ?int {
	$key = stream_gnmi_api_key($token);

	if (cacti_sizeof($key)) {
		return (int) $key['id'];
	}

	if (in_array(stream_receiver_auth_method($receiver + array('method' => 'http')), array('token', 'userpass'), true)
		&& stream_receiver_auth_problem($receiver) === '' && stream_http_request_authorized($receiver)) {
		return 0;
	}

	return null;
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

	$row = db_fetch_row_prepared('SELECT *
		FROM stream_gnmi_gateways
		WHERE uuid = ?',
		array($uuid));

	return is_array($row) ? $row : array();
}

/**
 * Tells whether a gateway was in contact recently enough to be Online.
 * Pages compute 'online' in SQL with stream_gnmi_online_sql(), which
 * compares in the database's time zone; otherwise last_seen is compared
 * with now.
 *
 * @param array    $gateway The gateway, with online or last_seen.
 * @param int|null $now     The time to judge by, now by default.
 *
 * @return bool True when Online.
 */
function stream_gnmi_gateway_online(array $gateway, ?int $now = null): bool {
	if (array_key_exists('online', $gateway)) {
		return !empty($gateway['online']);
	}

	$seen = strtotime((string) ($gateway['last_seen'] ?? ''));

	return $seen !== false && $seen > 0 && ($now ?? time()) - $seen <= STREAM_GNMI_OFFLINE_AFTER;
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
 * Registers a gateway, or updates the registration of a known one.  A
 * gateway keeps its UUID and key pair together in its local database, so a
 * known UUID presenting another public key is a different client claiming
 * the gateway, and is refused: device passwords are sealed to that key.  A
 * gateway that really lost its key also lost its UUID, and registers anew;
 * deleting a gateway in Cacti lets its UUID register again.  A gateway keeps
 * the name an administrator gave it.
 *
 * @param array  $payload    uuid, name, hostname, version and public_key.
 * @param int    $api_key_id The API Key presented, 0 for none.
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

	$name = $name !== '' ? $name : ($hostname !== '' ? substr($hostname, 0, 100) : $uuid);
	$via  = $via === 'database' ? 'database' : 'api';

	$gateway = stream_gnmi_gateway_by_uuid($uuid);

	if (cacti_sizeof($gateway)) {
		if (!stream_gnmi_key_matches($gateway, $api_key_id)) {
			return array('status' => 403, 'error' => 'this gateway is bound to another API Key');
		}

		if (!hash_equals((string) $gateway['public_key'], $public_key)) {
			if (stream_notify('stream_gnmi_key_changed', (int) $gateway['id'])) {
				cacti_log(sprintf('WARNING: Refused a registration of gNMI Gateway %s (%s) from %s with another public key.  Delete the gateway on Data Streams > Interface Gateways to let it register again.', stream_log_safe((string) $gateway['name']), $uuid, $address), false, 'STREAM');
			}

			return array('status' => 409, 'error' => 'this gateway is registered with another public key; an administrator must delete it in Cacti before it can register again');
		}

		db_execute_prepared('UPDATE stream_gnmi_gateways
			SET hostname = ?, address = ?, version = ?, registration = ?,
			api_key_id = IF(api_key_id = 0, ?, api_key_id), last_seen = NOW(), registered = NOW()
			WHERE id = ?',
			array($hostname, $address, $version, $via, $api_key_id, $gateway['id']));
	} else {
		// A registration of the same UUID racing this one inserts first; the row is checked below
		db_execute_prepared('INSERT IGNORE INTO stream_gnmi_gateways
			(uuid, name, hostname, address, version, registration, api_key_id, public_key, last_seen, registered)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
			array($uuid, $name, $hostname, $address, $version, $via, $api_key_id, $public_key));

		if (db_affected_rows() > 0) {
			cacti_log(sprintf('NOTE: gNMI Gateway %s (%s) registered from %s', stream_log_safe($name), $uuid, $address), false, 'STREAM');
		}
	}

	$gateway = stream_gnmi_gateway_by_uuid($uuid);

	if (!cacti_sizeof($gateway)) {
		return array('status' => 503, 'error' => 'the gateway could not be saved');
	}

	// A concurrent request may have bound or registered the gateway first, with another key
	if (!stream_gnmi_key_matches($gateway, $api_key_id)) {
		return array('status' => 403, 'error' => 'this gateway is bound to another API Key');
	}

	if (!hash_equals((string) $gateway['public_key'], $public_key)) {
		return array('status' => 409, 'error' => 'this gateway is registered with another public key; an administrator must delete it in Cacti before it can register again');
	}

	return array('status' => 200, 'gateway' => $gateway);
}

/**
 * Tells whether a request's API Key may act for a gateway.  A gateway is
 * bound to the first API Key it used; one registered through the database,
 * or with a receiver's own credentials, is bound when it first presents one.
 *
 * @param array $gateway    The gateway.
 * @param int   $api_key_id The API Key presented, 0 for none.
 *
 * @return bool True when it may.
 */
function stream_gnmi_key_matches(array $gateway, int $api_key_id): bool {
	$bound = (int) ($gateway['api_key_id'] ?? 0);

	return $bound === 0 || $bound === $api_key_id;
}


/**
 * The gateway a request acts for, checked against the API Key presented.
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
		// The gateway registers again when told it is unknown, such as after it was deleted
		return array('status' => 404, 'error' => 'unregistered');
	}

	if (!stream_gnmi_key_matches($gateway, $api_key_id)) {
		return array('status' => 403, 'error' => 'this gateway is bound to another API Key');
	}

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET last_seen = NOW(), address = ?, api_key_id = IF(api_key_id = 0, ?, api_key_id)
		WHERE id = ?',
		array(filter_var($address, FILTER_VALIDATE_IP) ? $address : '', $api_key_id, $gateway['id']));

	// Of two requests binding an unbound gateway with different keys, only the one whose key was kept goes on
	$gateway = stream_gnmi_gateway_by_uuid($uuid);

	if (!cacti_sizeof($gateway)) {
		return array('status' => 404, 'error' => 'unregistered');
	}

	if (!stream_gnmi_key_matches($gateway, $api_key_id)) {
		return array('status' => 403, 'error' => 'this gateway is bound to another API Key');
	}

	return array('status' => 200, 'gateway' => $gateway);
}

/**
 * The configuration a gateway runs: each of its devices with the classes to
 * subscribe to, and whether to run it ('active'), stop it ('disabled') or
 * stop it and confirm its removal ('remove').  Devices of a disabled gateway
 * are all stopped.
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

	$targets = $targets ?: array();
	$classes = $classes ?: array();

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

		$config[] = array(
			'id'              => (int) $t['id'],
			'name'            => $t['name'],
			'address'         => $t['address'],
			'port'            => (int) $t['port'],
			'username'        => $t['username'],
			'password'        => (string) $t['password'],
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

	list($metrics, $dropped) = stream_gnmi_filter_metrics($json['metrics'], $sources);

	$accepted = 0;

	if (cacti_sizeof($metrics)) {
		$batch  = (string) json_encode(array('metrics' => $metrics));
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
 * @param array $ids The gateways.
 *
 * @return int The gateways deleted.
 */
function stream_gnmi_gateways_delete(array $ids): int {
	$deleted = 0;

	foreach (array_filter(array_map('intval', $ids)) as $id) {
		db_execute('START TRANSACTION');

		$ok = db_fetch_cell_prepared('SELECT id FROM stream_gnmi_gateways WHERE id = ? FOR UPDATE', array($id))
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
 * The details flyout of an Interface Device, as the JSON sections the
 * shared Stream flyout renders as text: the device and its gateway, the
 * paths it is subscribed to, and the Cacti Device its data is stored on.
 *
 * @param int    $id       The Interface Device.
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
		return array('error' => __('The Interface Device no longer exists.', 'stream'));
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
		array(__('User Name', 'stream'), (string) $t['username']),
		array(__('Password', 'stream'), (string) $t['password'] !== '' ? __('Set, sealed to the gateway', 'stream') : __('Not Set', 'stream')),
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
		array('label' => __('Edit Interface Device', 'stream'), 'href' => 'stream_gnmi_devices.php?header=false&action=edit&id=' . $id),
		array('label' => __('Interface Gateway', 'stream'), 'href' => 'stream_gnmi_gateways.php?header=false&action=edit&id=' . (int) $t['gateway_id']),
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