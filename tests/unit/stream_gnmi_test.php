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
 * gNMI Gateways: several gateways register themselves, each bound to its own
 * API Key and RSA key; device passwords are sealed to the gateway's key; a
 * gateway reads only its own devices, reports their status, confirms
 * removals only of devices being Removed, and sends data only for its own
 * devices.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/gnmi.php';
});

// Cacti's Device states, which a unit process does not load
foreach (array('HOST_UNKNOWN' => 0, 'HOST_DOWN' => 1, 'HOST_RECOVERING' => 2, 'HOST_UP' => 3) as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

if (!function_exists('number_format_i18n')) {
	function number_format_i18n($number, $decimals = 0) {
		return number_format((float) $number, (int) $decimals);
	}
}

beforeEach(function () {
	stream_test_reset_db();
	unset($_SERVER['HTTP_AUTHORIZATION']);
});

function stream_gnmi_test_key(int $bits = 2048): array {
	$key = openssl_pkey_new(array('private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA));

	return array($key, openssl_pkey_get_details($key)['key']);
}

function stream_gnmi_test_writes(string $pattern): array {
	return array_values(array_map(function ($call) {
		return $call['params'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) use ($pattern) {
		return $call['fn'] === 'db_execute_prepared' && preg_match($pattern, $call['sql']);
	})));
}

/** The proof a gateway sends that it holds the private key of its public key. */
function stream_gnmi_test_proof($private, string $token, string $uuid = STREAM_GNMI_TEST_UUID): string {
	openssl_sign($uuid . "\nsha256:" . hash('sha256', $token), $signature, $private, OPENSSL_ALGO_SHA256);

	return base64_encode($signature);
}

const STREAM_GNMI_TEST_UUID = '0b0c3d4e-1111-4222-8333-444455556666';


if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id() {
		return $GLOBALS['__test_insert_id'] ?? 0;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $db_conn = false) {
		return !empty($GLOBALS['__test_tables'][$table]);
	}
}

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($host_id, $user = 0) {
		return !in_array((int) $host_id, $GLOBALS['__test_denied_devices'] ?? array(), true);
	}
}

it('finds the gateway operation in PATH_INFO or the gnmi variable', function () {
	expect(stream_gnmi_request_op('/gnmi/register', ''))->toBe('register')
		->and(stream_gnmi_request_op('/gnmi/metrics/', ''))->toBe('metrics')
		->and(stream_gnmi_request_op('', 'status'))->toBe('status')
		->and(stream_gnmi_request_op('/v1/metrics', ''))->toBe('')
		->and(stream_gnmi_request_op('/gnmi/drop', 'config'))->toBe('')
		->and(stream_gnmi_request_op('', 'config; drop'))->toBe('');
});

it('seals passwords so only the gateway key opens them, and refuses weak or foreign keys', function () {
	list($private, $public) = stream_gnmi_test_key();

	$sealed = stream_gnmi_seal('p@ss word', $public);

	expect($sealed)->toStartWith('rsa-oaep:');

	$plain = '';
	openssl_private_decrypt(base64_decode(substr($sealed, 9)), $plain, $private, OPENSSL_PKCS1_OAEP_PADDING);

	expect($plain)->toBe('p@ss word')
		->and(stream_gnmi_seal('', $public))->toBe('')
		->and(stream_gnmi_seal(str_repeat('x', STREAM_GNMI_MAX_PASSWORD + 1), $public))->toBeFalse()
		->and(stream_gnmi_seal('x', 'not a key'))->toBeFalse()
		->and(stream_gnmi_valid_public_key(stream_gnmi_test_key(1024)[1]))->toBeFalse()
		->and(stream_gnmi_valid_uuid(STREAM_GNMI_TEST_UUID))->toBeTrue()
		->and(stream_gnmi_valid_uuid('0B0C3D4E-1111-4222-8333-444455556666'))->toBeFalse();
});

it('authorizes a gateway only by a Data Streams API Key, never by a receiver\'s own credentials', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_api_keys\s+WHERE hash = \?/', function ($sql, $params) {
			return $params[0] === 'sha256:' . hash('sha256', 'cacti_stream_abcd1234_key') ? array('id' => 4, 'name' => 'Edge 1') : array();
		}),
	);

	$receiver = array('method' => 'http', 'auth_method' => 'token', 'token' => stream_secret_hash('receiver-token'));

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer receiver-token';

	expect(stream_gnmi_authorize($receiver, 'cacti_stream_abcd1234_key'))->toBe(4)
		->and(stream_gnmi_authorize($receiver, 'receiver-token'))->toBeNull()
		->and(stream_gnmi_authorize($receiver, "bad\ntoken"))->toBeNull()
		->and(stream_gnmi_authorize(array('method' => 'http', 'auth_method' => 'none'), ''))->toBeNull();

	unset($_SERVER['HTTP_AUTHORIZATION']);
});

/**
 * Routes the gateway reads by API Key and by UUID to two lists of answers.
 * The read by API Key has the database compute online.
 */
function stream_gnmi_test_gateway_routes(array &$by_key, array &$by_uuid): void {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT hash\s+FROM stream_api_keys\s+WHERE id = \?/', function ($sql, $params) {
			return 'sha256:' . hash('sha256', 'token' . $params[0]);
		}),
		array('/last_seen >= NOW\(\) - INTERVAL \d+ SECOND\) AS online\s+FROM stream_gnmi_gateways\s+WHERE api_key_id = \?\s+OR/', function () use (&$by_key) {
			return array_shift($by_key) ?? array();
		}),
		array('/FROM stream_gnmi_gateways\s+WHERE uuid = \?/', function () use (&$by_uuid) {
			return array_shift($by_uuid) ?? array();
		}),
	);
}

it('lets the API Key a gateway was added with register it, also when rebuilt with a new UUID and key pair', function () {
	list(, $public) = stream_gnmi_test_key();
	list(, $other)  = stream_gnmi_test_key();

	$payload = array('uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge-1', 'hostname' => "edge\x01host", 'version' => '1.0.0', 'public_key' => $public);
	$added   = array('id' => 3, 'uuid' => '11111111-2222-4333-8444-555555555555', 'name' => 'Edge One', 'api_key_id' => 4, 'public_key' => null, 'registered' => null, 'last_seen' => null);
	$saved   = array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'Edge One', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => $public);

	// A gateway added in Cacti takes its row with its key, keeping the name given there
	$by_key  = array($added);
	$by_uuid = array(array(), $saved);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	$result = stream_gnmi_register($payload, 4, '192.0.2.10');

	expect($result['status'])->toBe(200)
		->and($result['gateway']['name'])->toBe('Edge One')
		->and(stream_gnmi_test_writes('/SET uuid = \?, public_key = \?/')[0])->toBe(array(STREAM_GNMI_TEST_UUID, $public, 'edgehost', '192.0.2.10', '1.0.0', 'api', 3));

	// Rebuilt with a new key pair while the old one is offline: the devices' passwords are sealed to the new key
	stream_test_reset_db();
	$by_key  = array(array('uuid' => '11111111-2222-4333-8444-555555555555', 'registered' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00', 'public_key' => $other) + $saved);
	$by_uuid = array(array(), $saved);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	$resealed = array();
	$GLOBALS['__test_db_routes'][] = array('/INNER JOIN stream_gnmi_gateways AS g\s+ON g\.id = t\.gateway_id\s+WHERE t\.gateway_id = \?/', function ($sql, $params) use (&$resealed) {
		$resealed[] = $params[0];

		return array();
	});

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(200)
		->and($resealed)->toBe(array(3));

	// Two running gateways sharing one key would take the row from each other
	stream_test_reset_db();
	$by_key  = array(array('uuid' => '11111111-2222-4333-8444-555555555555', 'registered' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00', 'online' => '1') + $saved);
	$by_uuid = array(array());
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(409)
		->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array());

	// A key belonging to no gateway is refused unless gateways may register themselves; then the gateway waits Disabled
	stream_test_reset_db();
	$by_key  = array();
	$by_uuid = array();
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register($payload, 9, '192.0.2.10')['status'])->toBe(403)
		->and(stream_gnmi_test_writes('/INSERT/'))->toBe(array());

	$GLOBALS['__test_config'] = array('stream_gnmi_self_register' => 'on');
	$by_uuid = array(array(), array('id' => 5, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge-1', 'enabled' => '', 'api_key_id' => 9, 'public_key' => $public));

	expect(stream_gnmi_register($payload, 9, '192.0.2.10')['status'])->toBe(200)
		->and(stream_gnmi_test_writes('/INSERT IGNORE INTO stream_gnmi_gateways/')[0])->toBe(array(STREAM_GNMI_TEST_UUID, 'edge-1', 'edgehost', '192.0.2.10', '1.0.0', 'api', 9, $public));

	// A known UUID under another key, or a racing registration that saved another key pair, is refused
	$GLOBALS['__test_config'] = array();
	$by_key  = array();
	$by_uuid = array(array('id' => 3, 'api_key_id' => 4, 'public_key' => $public));

	expect(stream_gnmi_register($payload, 5, '192.0.2.10')['status'])->toBe(403);

	$by_key  = array($saved);
	$by_uuid = array(array(), array('public_key' => 'OTHER') + $saved);

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(409);

	expect(stream_gnmi_register(array('uuid' => 'x') + $payload, 4, '')['status'])->toBe(400)
		->and(stream_gnmi_register(array('public_key' => 'junk') + $payload, 4, '')['status'])->toBe(400);
});

it('refuses another public key for a registered gateway UUID, and logs it without the key', function () {
	list(, $public) = stream_gnmi_test_key();
	list(, $other)  = stream_gnmi_test_key();

	$row     = array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'Edge One', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => $public, 'registered' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00');
	$payload = array('uuid' => STREAM_GNMI_TEST_UUID, 'hostname' => 'edgehost', 'public_key' => $other);

	$GLOBALS['__test_cacti_log'] = array();

	$by_key  = array($row);
	$by_uuid = array($row, $row);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	$result = stream_gnmi_register($payload, 4, '192.0.2.10');
	$log    = implode("\n", $GLOBALS['__test_cacti_log']);

	expect($result['status'])->toBe(409)
		->and($result['error'])->toContain('another public key')
		->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array())
		->and($log)->toContain('Edge One')->toContain('192.0.2.10')->toContain('another public key')->not->toContain('BEGIN PUBLIC KEY');

	// One registered through the database is not bound to an API Key by a request with another public key
	$by_key  = array();
	$by_uuid = array(array('api_key_id' => 0) + $row);

	expect(stream_gnmi_register($payload, 9, '192.0.2.10')['status'])->toBe(409)
		->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array());

	// The same key pair registers again, as after a restart, whatever its line endings
	$by_key  = array($row);
	$by_uuid = array($row, $row);

	expect(stream_gnmi_register(array('public_key' => str_replace("\n", "\r\n", $public)) + $payload, 4, '192.0.2.10')['status'])->toBe(200);
});

it('logs a rebuilt gateway that takes the place of the one its API Key belongs to', function () {
	list(, $public) = stream_gnmi_test_key();
	list(, $other)  = stream_gnmi_test_key();

	$old     = array('id' => 3, 'uuid' => '11111111-2222-4333-8444-555555555555', 'name' => 'Edge One', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => $other, 'registered' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00');
	$saved   = array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public) + $old;
	$payload = array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public);

	$GLOBALS['__test_cacti_log'] = array();

	$by_key  = array($old);
	$by_uuid = array(array(), $saved);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(200)
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('Edge One')->toContain(STREAM_GNMI_TEST_UUID)->toContain($old['uuid'])->toContain('192.0.2.10')->not->toContain('BEGIN PUBLIC KEY');

	// The first registration of a gateway added in Cacti replaces none
	$GLOBALS['__test_cacti_log'] = array();

	$by_key  = array(array('registered' => null, 'last_seen' => null, 'public_key' => null) + $old);
	$by_uuid = array(array(), $saved);

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(200)
		->and($GLOBALS['__test_cacti_log'])->toBe(array());
});

it('takes an API Key for a gateway registered through the database only when it registers with its key pair', function () {
	list($private, $public) = stream_gnmi_test_key();

	$row = array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge', 'enabled' => 'on', 'api_key_id' => 0, 'public_key' => $public, 'registration' => 'database');

	$GLOBALS['__test_cacti_log'] = array();
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_gateways\s+WHERE uuid = \?/', function () use (&$row) {
			return $row;
		}),
	);

	$receiver = array('id' => 1, 'provider_id' => 1);

	foreach (array('config', 'status', 'metrics') as $op) {
		// "unregistered" has the gateway register, and keep its batches meanwhile
		expect(stream_gnmi_handle($op, $receiver, 9, STREAM_GNMI_TEST_UUID, '{}', '192.0.2.1'))->toBe(array(404, array('error' => 'unregistered')));
	}

	expect(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array())
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('edge')->toContain('Rotate Key')->toContain('192.0.2.1');

	// Without a public key there is nothing to know the gateway by
	$payload = array('uuid' => STREAM_GNMI_TEST_UUID, 'hostname' => 'edgehost', 'public_key' => $public);
	$row     = array('public_key' => null) + $row;

	expect(stream_gnmi_register($payload, 9, '192.0.2.10')['status'])->toBe(409)
		->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array());

	// Nor does the public key, which others may read, without proof of the private key, for this API Key and UUID
	list($foreign) = stream_gnmi_test_key();

	foreach (array(null, '', 'junk', array('x'), stream_gnmi_test_proof($foreign, 'token9'), stream_gnmi_test_proof($private, 'token8'), stream_gnmi_test_proof($private, 'token9', '11111111-2222-4333-8444-555555555555')) as $proof) {
		$by_key  = array();
		$by_uuid = array(array('public_key' => $public) + $row);
		stream_gnmi_test_gateway_routes($by_key, $by_uuid);

		$result = stream_gnmi_register(array('proof' => $proof) + $payload, 9, '192.0.2.10');

		expect($result['status'])->toBe(403)
			->and($result['error'])->toContain('Rotate Key')
			->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array());
	}

	$payload['proof'] = stream_gnmi_test_proof($private, 'token9');

	$by_key  = array();
	$by_uuid = array(array('public_key' => $public) + $row, array('public_key' => $public, 'api_key_id' => 9) + $row);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register($payload, 9, '192.0.2.10')['status'])->toBe(200)
		->and(stream_gnmi_test_writes('/SET api_key_id = \?, hostname[\s\S]*AND api_key_id = 0/'))->toBe(array(array(9, 'edgehost', '192.0.2.10', '', 3)));
});

it('takes only a verified signature as proof, not an error in verifying it', function () {
	$key    = openssl_pkey_new(array('curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC));
	$public = openssl_pkey_get_details($key)['key'];

	$GLOBALS['__test_db_routes'] = array(array('/SELECT hash\s+FROM stream_api_keys/', 'sha256:' . hash('sha256', 'token4')));

	expect(openssl_verify('text', 'junk', $public, OPENSSL_ALGO_SHA256))->toBe(-1)
		->and(stream_gnmi_key_proven(STREAM_GNMI_TEST_UUID, $public, base64_encode('junk'), 4))->toBeFalse();
});

it('joins the registration a gateway made through the database with the gateway its API Key belongs to', function () {
	list($private, $public) = stream_gnmi_test_key();
	list(, $other)  = stream_gnmi_test_key();

	$added    = array('id' => 3, 'uuid' => '11111111-2222-4333-8444-555555555555', 'name' => 'Edge One', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => null, 'registered' => null, 'online' => '0');
	$database = array('id' => 8, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge-1', 'enabled' => '', 'api_key_id' => 0, 'public_key' => $public, 'registered' => '2026-01-01 00:00:00', 'online' => '1');
	$saved    = array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public) + $added;
	$payload  = array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public, 'proof' => stream_gnmi_test_proof($private, 'token4'));

	$by_key  = array($added);
	$by_uuid = array($database, $saved);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(200)
		->and(stream_gnmi_test_writes('/DELETE FROM stream_gnmi_gateways\s+WHERE id = \?\s+AND api_key_id = 0/'))->toBe(array(array(8)))
		->and(stream_gnmi_test_writes('/UPDATE stream_gnmi_targets\s+SET gateway_id = \?\s+WHERE gateway_id = \?/'))->toBe(array(array(3, 8)));

	// All of it, or nothing
	$steps = array_values(array_filter(array_map('trim', array_map('strval', array_column($GLOBALS['__test_db_calls'], 'sql'))), function ($sql) {
		return preg_match('/^(START|COMMIT|ROLLBACK|DELETE|UPDATE)/', $sql);
	}));

	expect(array_map(function ($sql) {
		return implode(' ', array_slice(preg_split('/\s+/', $sql) ?: array(), 0, 2));
	}, $steps))->toBe(array('START TRANSACTION', 'DELETE FROM', 'UPDATE stream_gnmi_targets', 'UPDATE stream_gnmi_gateways', 'COMMIT'));

	stream_test_reset_db();
	$by_key  = array($added);
	$by_uuid = array($database, $saved);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);
	$GLOBALS['__test_db_affected_rows'] = 0;

	expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(503)
		->and(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain('ROLLBACK')->not->toContain('COMMIT')
		->and(stream_gnmi_test_writes('/SET uuid = \?/'))->toBe(array());

	unset($GLOBALS['__test_db_affected_rows']);

	// Without proof of the private key, which version 1.9 does not send, only a gateway without devices is joined.  The
	// statement that removes its row decides, so a device added since the registration began keeps its gateway
	foreach (array(0 => 403, 1 => 200) as $deleted => $status) {
		stream_test_reset_db();
		$by_key  = array($added);
		$by_uuid = array($database, $saved);
		stream_gnmi_test_gateway_routes($by_key, $by_uuid);
		$GLOBALS['__test_db_affected_rows'] = $deleted;

		expect(stream_gnmi_register(array('proof' => '') + $payload, 4, '192.0.2.10')['status'])->toBe($status)
			->and(stream_gnmi_test_writes('/DELETE FROM stream_gnmi_gateways\s+WHERE id = \?\s+AND api_key_id = 0\s+AND NOT EXISTS \(SELECT 1 FROM stream_gnmi_targets WHERE gateway_id = \?\)/'))->toBe(array(array(8, 8)))
			->and(stream_gnmi_test_writes('/UPDATE stream_gnmi_targets/'))->toBe(array())
			->and(stream_gnmi_test_writes('/SET uuid = \?/'))->toHaveCount($deleted)
			->and(array_column($GLOBALS['__test_db_calls'], 'sql'))->toContain($deleted ? 'COMMIT' : 'ROLLBACK');
	}

	unset($GLOBALS['__test_db_affected_rows']);

	// Not with another public key, nor one that has an API Key of its own, nor while the key's gateway is Online
	foreach (array(
		array($added, array('public_key' => $other) + $database),
		array($added, array('public_key' => null) + $database),
		array($added, array('api_key_id' => 6) + $database),
		array(array('registered' => '2026-01-01 00:00:00', 'online' => '1', 'public_key' => $other) + $added, $database),
	) as $case) {
		stream_test_reset_db();
		$by_key  = array($case[0]);
		$by_uuid = array($case[1], $case[1]);
		stream_gnmi_test_gateway_routes($by_key, $by_uuid);

		expect(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(409)
			->and(stream_gnmi_test_writes('/UPDATE|INSERT|DELETE/'))->toBe(array());
	}
});

it('registers each of several gateways that version 1.9 gave one API Key as itself', function () {
	list(, $public) = stream_gnmi_test_key();

	$first  = array('id' => 3, 'uuid' => '11111111-2222-4333-8444-555555555555', 'name' => 'one', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => 'OTHER', 'registered' => '2026-01-01 00:00:00', 'online' => '1');
	$second = array('id' => 5, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'two', 'public_key' => $public) + $first;

	$by_key  = array($first);
	$by_uuid = array($second, $second);
	stream_gnmi_test_gateway_routes($by_key, $by_uuid);

	expect(stream_gnmi_register(array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public), 4, '192.0.2.10')['gateway']['id'] ?? 0)->toBe(5)
		->and(stream_gnmi_test_writes('/SET uuid = \?, public_key = \?/')[0][6] ?? 0)->toBe(5);
});

it('answers a gateway for its current API Key, and its previous one during the grace period after a rotation', function () {
	$row = array('id' => 3, 'api_key_id' => 4, 'previous_api_key_id' => 2, 'previous_valid' => '1', 'enabled' => 'on', 'name' => 'edge');

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_gateways\s+WHERE uuid = \?/', function ($sql, $params) use (&$row) {
			return $params[0] === STREAM_GNMI_TEST_UUID ? $row : array();
		}),
	);

	expect(stream_gnmi_request_gateway('0b0c3d4e-1111-4222-8333-000000000000', 4, '192.0.2.1'))->toBe(array('status' => 404, 'error' => 'unregistered'))
		->and(stream_gnmi_request_gateway(STREAM_GNMI_TEST_UUID, 9, '192.0.2.1')['status'])->toBe(403)
		->and(stream_gnmi_request_gateway(STREAM_GNMI_TEST_UUID, 4, '192.0.2.1')['status'])->toBe(200)
		->and(stream_gnmi_request_gateway(STREAM_GNMI_TEST_UUID, 2, '192.0.2.1')['status'])->toBe(200);

	$row['previous_valid'] = '0';

	expect(stream_gnmi_request_gateway(STREAM_GNMI_TEST_UUID, 2, '192.0.2.1')['status'])->toBe(403);
});

it('rotates a gateway\'s API Key, keeping the previous one for the grace period, and expires it later', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id, name, api_key_id, previous_api_key_id FROM stream_gnmi_gateways/', array('id' => 3, 'name' => 'edge', 'api_key_id' => 4, 'previous_api_key_id' => 2)),
		array('/WHERE previous_api_key_id > 0\s+AND \(previous_key_expires IS NULL/', array(array('id' => 3, 'previous_api_key_id' => 4))),
	);
	$GLOBALS['__test_tables']    = array('stream_gnmi_gateways' => true);
	$GLOBALS['__test_columns']   = array('stream_gnmi_gateways.previous_api_key_id' => true);
	$GLOBALS['__test_insert_id'] = 11;

	$token = stream_gnmi_gateway_rotate_key(3);

	expect($token)->toStartWith('cacti_stream_')
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = \?, previous_key_expires/')[0])->toEqual(array(4, 4, STREAM_GNMI_KEY_GRACE_HOURS, 11, 3))
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe(array(array(2)));

	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(
		array('/WHERE previous_api_key_id > 0\s+AND \(previous_key_expires IS NULL/', array(array('id' => 3, 'previous_api_key_id' => 4))),
	);
	$GLOBALS['__test_tables']  = array('stream_gnmi_gateways' => true);
	$GLOBALS['__test_columns'] = array('stream_gnmi_gateways.previous_api_key_id' => true);

	expect(stream_gnmi_expire_keys())->toBe(1)
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = 0/'))->toBe(array(array(3, 4)))
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe(array(array(4)));

	unset($GLOBALS['__test_tables'], $GLOBALS['__test_columns'], $GLOBALS['__test_insert_id']);
});

it('gives a gateway no new API Key when the gateway cannot be saved with it', function () {
	$GLOBALS['__test_db_routes'] = [
		['/SELECT id, name, api_key_id, previous_api_key_id FROM stream_gnmi_gateways/', ['id' => 3, 'name' => 'edge', 'api_key_id' => 4, 'previous_api_key_id' => 2]],
	];
	$GLOBALS['__test_insert_id']         = 11;
	$GLOBALS['__test_db_execute_result'] = static fn (string $sql): bool => !str_contains($sql, 'SET previous_api_key_id = ?, previous_key_expires');

	$kept = [];

	// The key made for it is deleted again; the gateway's keys are as they were, so none is given up
	expect(stream_gnmi_gateway_rotate_key(3, $kept))->toBe('')
		->and($kept)->toBe([])
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe([[11]]);

	$GLOBALS['__test_db_execute_result'] = true;

	unset($GLOBALS['__test_insert_id']);
});

it('revokes a gateway\'s previous API Key at once when asked, leaving its current one', function () {
	$row = array('id' => 3, 'previous_api_key_id' => 4);

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT previous_api_key_id FROM stream_gnmi_gateways WHERE id = \?/', function ($sql, $params) use (&$row) {
			return $params[0] == 3 ? (string) $row['previous_api_key_id'] : '';
		}),
	);

	expect(stream_gnmi_gateway_revoke_previous_key(3))->toBeTrue()
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = 0, previous_key_expires = NULL/'))->toBe(array(array(3, 4)))
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe(array(array(4)));

	stream_test_reset_db();

	// Nothing to revoke: no previous key, or no such gateway
	expect(stream_gnmi_gateway_revoke_previous_key(3))->toBeFalse()
		->and(stream_gnmi_gateway_revoke_previous_key(9))->toBeFalse()
		->and(stream_gnmi_test_writes('/UPDATE|DELETE/'))->toBe(array());
});

it('keeps an API Key that another gateway still uses when a gateway gives it up, and says so', function () {
	// Gateways using the database could share one API Key in version 1.9: here gateway 8, Edge Two, still has key 4
	$routes = [
		['/SELECT api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = \? FOR UPDATE/', ['api_key_id' => 4, 'previous_api_key_id' => 6]],
		['/WHERE previous_api_key_id > 0\s+AND \(previous_key_expires IS NULL/', [['id' => 3, 'previous_api_key_id' => 4], ['id' => 5, 'previous_api_key_id' => 9]]],
		['/SELECT previous_api_key_id FROM stream_gnmi_gateways WHERE id = \?/', '4'],
		['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', function ($sql, $params) {
			return $params === [0, 4, 4] ? [['name' => 'Edge Two', 'api_key_id' => 4]] : [];
		}],
		['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', ['name' => 'gNMI Gateway: Edge One', 'prefix' => 'ab12cd']],
	];

	$shared = [4 => ['why' => 'used', 'names' => ['Edge Two'], 'previous' => [], 'receivers' => [], 'key' => 'gNMI Gateway: Edge One (cacti_stream_ab12cd_…)']];

	$GLOBALS['__test_db_routes'] = $routes;
	$GLOBALS['__test_cacti_log'] = [];

	$kept = [];

	// Deleting gateway 7 deletes its previous key, which is its own, and leaves the key it shares
	expect(stream_gnmi_gateways_delete([7], $kept))->toBe(1)
		->and(stream_gnmi_test_writes('/DELETE FROM stream_gnmi_gateways/'))->toBe([[7]])
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe([[6]])
		->and($kept)->toBe($shared)
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('API Key 4')->toContain('not deleted')->toContain('Edge Two');

	stream_test_reset_db();

	// Both gateways deleted at once: the key kept for the second goes with it, and nothing is left to tell of
	$GLOBALS['__test_db_routes'] = [
		['/SELECT api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = \? FOR UPDATE/', ['api_key_id' => 4, 'previous_api_key_id' => 0]],
		['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', function () {
			return stream_gnmi_test_writes('/DELETE FROM stream_gnmi_gateways/') === [[7]] ? [['name' => 'Edge Two', 'api_key_id' => 4]] : [];
		}],
	];

	expect(stream_gnmi_gateways_delete([7, 8], $kept))->toBe(2)
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe([[4]])
		->and($kept)->toBe([]);

	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = $routes;

	$kept = [];

	// Revoking it as a previous key takes it from the gateway only
	expect(stream_gnmi_gateway_revoke_previous_key(3, $kept))->toBeTrue()
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = 0, previous_key_expires = NULL/'))->toBe([[3, 4]])
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe([])
		->and($kept)->toBe($shared);

	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = $routes;
	$GLOBALS['__test_tables']    = ['stream_gnmi_gateways' => true];
	$GLOBALS['__test_columns']   = ['stream_gnmi_gateways.previous_api_key_id' => true];
	$GLOBALS['__test_cacti_log'] = [];

	// The grace period of two previous keys ended: both gateways give theirs up, and only the one no gateway has is deleted
	expect(stream_gnmi_expire_keys())->toBe(2)
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = 0/'))->toBe([[3, 4], [5, 9]])
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe([[9]])
		->and(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('API Key 4')->not->toContain('API Key 9');

	unset($GLOBALS['__test_tables'], $GLOBALS['__test_columns']);
});

it('reports every API Key a gateway gave up that was not deleted, with the reason', function (array $routes, $execute, array $expected, array $logged) {
	$GLOBALS['__test_db_routes']         = $routes;
	$GLOBALS['__test_db_execute_result'] = $execute;
	$GLOBALS['__test_cacti_log']         = [];

	expect(stream_gnmi_keys_delete([4]))->toBe($expected);

	if ($logged === []) {
		expect($GLOBALS['__test_cacti_log'])->toBe([]);
	}

	foreach ($logged as $line) {
		expect(implode("\n", $GLOBALS['__test_cacti_log']))->toContain('API Key 4')->toContain('not deleted')->toContain($line);
	}

	if ($expected !== [] && $expected[4]['why'] !== 'failed') {
		expect(stream_gnmi_test_writes('/DELETE FROM stream_api_keys/'))->toBe([]);
	}

	$GLOBALS['__test_db_execute_result'] = true;
})->with([
	'another gateway has it as its key, and one as its previous key' => [
		[
			['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', [['name' => 'Edge Three', 'api_key_id' => 9], ['name' => 'Edge Two', 'api_key_id' => 4]]],
			['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', ['name' => 'gNMI Gateway: Edge One', 'prefix' => 'ab12cd']],
		],
		true, [4 => ['why' => 'used', 'names' => ['Edge Two'], 'previous' => ['Edge Three'], 'receivers' => [], 'key' => 'gNMI Gateway: Edge One (cacti_stream_ab12cd_…)']], ['gNMI Gateways (2): Edge Two, Edge Three'],
	],
	// The receivers are told of too: they keep the key working once the gateways have given it up
	'a gateway has it, and receivers take it' => [
		[
			['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', [['name' => 'Edge Two', 'api_key_id' => 4]]],
			['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
			['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf HTTP']]],
		],
		true, [4 => ['why' => 'used', 'names' => ['Edge Two'], 'previous' => [], 'receivers' => ['Telegraf HTTP'], 'key' => 'id 4']], ['gNMI Gateways (1): Edge Two', 'Stream Receivers (1) take it: Telegraf HTTP'],
	],
	'the gateways cannot be read' => [
		[['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', false]],
		true, [4 => ['why' => 'unread', 'names' => [], 'previous' => [], 'receivers' => [], 'key' => 'id 4']], ['what uses it could not be read'],
	],
	'the receivers cannot be read' => [
		[['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', false]],
		true, [4 => ['why' => 'unread', 'names' => [], 'previous' => [], 'receivers' => [], 'key' => 'id 4']], ['what uses it could not be read'],
	],
	'receivers take the key' => [
		[
			['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
			['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf HTTP']]],
		],
		true, [4 => ['why' => 'used', 'names' => [], 'previous' => [], 'receivers' => ['Telegraf HTTP'], 'key' => 'id 4']], ['Stream Receivers (1) take it: Telegraf HTTP'],
	],
	'receivers take the key, and their names cannot be read' => [
		[
			['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
			['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', false],
		],
		true, [4 => ['why' => 'unread', 'names' => [], 'previous' => [], 'receivers' => [], 'key' => 'id 4']], ['what uses it could not be read'],
	],
	'the key cannot be deleted, and is still there' => [
		[
			['/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', '1'],
			['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', ['name' => 'gNMI Gateway: Edge One', 'prefix' => 'ab12cd']],
		],
		static fn (string $sql): bool => !str_contains($sql, 'DELETE FROM stream_api_keys'),
		[4 => ['why' => 'failed', 'names' => [], 'previous' => [], 'receivers' => [], 'key' => 'gNMI Gateway: Edge One (cacti_stream_ab12cd_…)']], ['it could not be deleted'],
	],
	'whether the key is gone cannot be read' => [
		[['/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', false]],
		true, [4 => ['why' => 'failed', 'names' => [], 'previous' => [], 'receivers' => [], 'key' => 'id 4']], ['it could not be deleted'],
	],
	'control: the key is deleted' => [
		[], true, [], [],
	],
]);

it('logs every gateway and receiver that keeps an API Key working, however many there are', function (string $query, string $said) {
	$names = array_map(static fn (int $i): string => sprintf('Edge %02d %s', $i, str_repeat('x', 80)), range(1, 25));

	// A name is made safe to log on its own, so a long list does not cut later names off
	$names[24] = "Edge 25\nWARNING: forged";

	// A name may be 100 characters of several bytes each
	$names[23] = str_repeat('é', 100);

	$GLOBALS['__test_db_routes'] = [
		['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', $query === 'receivers' ? [['id' => 2]] : []],
		[$query === 'receivers' ? '/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/' : '/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', array_map(static fn (string $name): array => ['name' => $name, 'api_key_id' => 4], $names)],
	];
	$GLOBALS['__test_cacti_log'] = [];

	stream_gnmi_keys_delete([4]);

	$log = implode("\n", $GLOBALS['__test_cacti_log']);

	foreach (array_slice($names, 0, 24) as $name) {
		expect($log)->toContain($name);
	}

	expect($log)->toContain('Edge 25 WARNING: forged')
		->and(cacti_sizeof($GLOBALS['__test_cacti_log']))->toBeGreaterThan(1);

	foreach ($GLOBALS['__test_cacti_log'] as $line) {
		expect($line)->toStartWith('WARNING: API Key 4 was given up by a gNMI Gateway but not deleted')
			->and($line)->toContain($said)
			->and($line)->not->toContain("\n");
	}
})->with([
	'gateways'  => ['gateways', 'gNMI Gateways (25): '],
	'receivers' => ['receivers', 'Stream Receivers (25) take it: '],
]);

it('tells who else has a gateway\'s API Key when it is rotated, as the key then outlives its grace period', function (array $routes, array $expected) {
	$GLOBALS['__test_db_routes'] = array_merge($routes, [
		['/SELECT id, name, api_key_id, previous_api_key_id FROM stream_gnmi_gateways/', ['id' => 3, 'name' => 'edge', 'api_key_id' => 4, 'previous_api_key_id' => 0]],
		['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', ['name' => 'gNMI Gateway: edge', 'prefix' => 'ab12cd']],
	]);
	$GLOBALS['__test_insert_id'] = 11;
	$GLOBALS['__test_cacti_log'] = [];

	$kept   = [];
	$shared = [];

	// Key 4 becomes the gateway's previous key: nothing is given up yet, so nothing is deleted or logged
	expect(stream_gnmi_gateway_rotate_key(3, $kept, $shared))->toStartWith('cacti_stream_')
		->and(stream_gnmi_test_writes('/SET previous_api_key_id = \?, previous_key_expires/')[0])->toEqual([4, 4, STREAM_GNMI_KEY_GRACE_HOURS, 11, 3])
		->and($kept)->toBe([])
		->and($shared)->toBe($expected === [] ? [] : [4 => $expected + ['key' => 'gNMI Gateway: edge (cacti_stream_ab12cd_…)']])
		->and(stream_gnmi_test_writes('/DELETE FROM stream_api_keys/'))->toBe([])
		->and($GLOBALS['__test_cacti_log'])->toBe([]);

	unset($GLOBALS['__test_insert_id']);
})->with([
	'another gateway has it as its key' => [
		[['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', static fn ($sql, $params): array => $params === [3, 4, 4] ? [['name' => 'Edge Two', 'api_key_id' => 4]] : []]],
		['why' => 'used', 'names' => ['Edge Two'], 'previous' => [], 'receivers' => []],
	],
	'one gateway has it as its key and one as its previous key' => [
		[['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', [['name' => 'Edge Three', 'api_key_id' => 9], ['name' => 'Edge Two', 'api_key_id' => 4]]]],
		['why' => 'used', 'names' => ['Edge Two'], 'previous' => ['Edge Three'], 'receivers' => []],
	],
	'a receiver takes it' => [
		[
			['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
			['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf HTTP']]],
		],
		['why' => 'used', 'names' => [], 'previous' => [], 'receivers' => ['Telegraf HTTP']],
	],
	'another gateway has it as its previous key, and a receiver takes it' => [
		[
			['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', [['name' => 'Edge Two', 'api_key_id' => 9]]],
			['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
			['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf HTTP']]],
		],
		['why' => 'used', 'names' => [], 'previous' => ['Edge Two'], 'receivers' => ['Telegraf HTTP']],
	],
	'what else uses it cannot be read' => [
		[['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', false]],
		['why' => 'unread', 'names' => [], 'previous' => [], 'receivers' => []],
	],
	// Such a gateway rotated earlier, so its grace period ends first and the key ends with this gateway's
	'control: another gateway has it as its previous key only' => [
		[['/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/', [['name' => 'Edge Two', 'api_key_id' => 9]]]],
		[],
	],
	'control: only this gateway has it' => [
		[], [],
	],
]);

it('refuses a registration made with a gateway\'s previous API Key, which only keeps the running gateway working', function () {
	list(, $public) = stream_gnmi_test_key();

	$row = array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge', 'enabled' => 'on', 'api_key_id' => 4, 'previous_api_key_id' => 2, 'previous_valid' => '1',
		'public_key' => $public, 'registered' => '2026-01-01 00:00:00', 'last_seen' => '2026-01-01 00:00:00');

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_gateways\s+WHERE api_key_id = \?\s+OR/', $row),
		array('/FROM stream_gnmi_gateways\s+WHERE uuid = \?/', function ($sql, $params) use ($row) {
			return $params[0] === $row['uuid'] ? $row : array();
		}),
	);

	$payload = array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public);

	expect(stream_gnmi_register($payload, 2, '192.0.2.10')['status'])->toBe(403)
		->and(stream_gnmi_register(array('uuid' => '11111111-2222-4333-8444-555555555555') + $payload, 2, '192.0.2.10')['status'])->toBe(403)
		->and(stream_gnmi_test_writes('/UPDATE|INSERT/'))->toBe(array())
		->and(stream_gnmi_register($payload, 4, '192.0.2.10')['status'])->toBe(200)
		->and(stream_gnmi_request_gateway(STREAM_GNMI_TEST_UUID, 2, '192.0.2.10')['status'])->toBe(200);
});

it('revokes a previous API Key only on a POST, from a form of its own', function () {
	$page = (string) file_get_contents(__DIR__ . '/../../stream_gnmi_gateways.php');

	expect($page)->toMatch('/case \'rotate\':\s+case \'revoke\':[^}]+stream_request_is_post\(\)/')
		->and($page)->toContain("form_start('stream_gnmi_gateways.php', 'stream_gnmi_revoke')")
		->and($page)->toContain("name='action' value='revoke'");
});

it('keeps device passwords encrypted, and gives them only sealed to the gateway\'s key', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value FROM settings WHERE name = \?/', base64_encode(str_repeat('k', 32))),
	);

	$stored = stream_gnmi_encrypt('NokiaSrl1!');

	expect($stored)->toStartWith(STREAM_GNMI_ENCRYPTED)
		->and(stream_gnmi_encrypt('NokiaSrl1!'))->not->toBe($stored)
		->and(stream_gnmi_decrypt($stored))->toBe('NokiaSrl1!')
		->and(stream_gnmi_decrypt(''))->toBe('')
		->and(stream_gnmi_decrypt('rsa-oaep:abc'))->toBeNull()
		->and(stream_gnmi_decrypt(substr($stored, 0, -2) . 'AA'))->toBeNull();

	$profiles = array(5 => array('id' => 5, 'name' => 'netops', 'username' => 'netops', 'password' => stream_gnmi_encrypt('shared')));

	expect(stream_gnmi_target_credentials(array('credential_id' => 5, 'username' => 'x', 'password' => ''), $profiles))->toBe(array('username' => 'netops', 'password' => 'shared', 'sealed' => ''))
		->and(stream_gnmi_target_credentials(array('credential_id' => 0, 'username' => 'admin', 'password' => 'rsa-oaep:old'), $profiles))->toBe(array('username' => 'admin', 'password' => null, 'sealed' => 'rsa-oaep:old'));

	$GLOBALS['__test_db_routes'][] = array('/SELECT \*\s+FROM stream_gnmi_targets\s+WHERE gateway_id = \?/', array(
		array('id' => 1, 'name' => 'r1', 'address' => '192.0.2.7', 'port' => 57400, 'username' => 'admin', 'password' => $stored, 'sealed_password' => 'rsa-oaep:copy',
			'credential_id' => 0, 'tls' => 'tls', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => 60, 'enabled' => 'on', 'desired_state' => 'active'),
	));

	list($private, $public) = stream_gnmi_test_key();

	$gateway = array('id' => 7, 'name' => 'edge', 'enabled' => 'on', 'registration' => 'api', 'public_key' => $public);
	$given   = function () use ($gateway) {
		$config = stream_gnmi_gateway_config($gateway);

		expect((string) json_encode($config))->not->toContain('NokiaSrl1!');

		return $config['targets'][0]['password'];
	};

	// The same over HTTPS as over plain HTTP
	$_SERVER['HTTPS'] = 'on';

	expect($given())->toBe('rsa-oaep:copy');

	unset($_SERVER['HTTPS']);

	expect($given())->toBe('rsa-oaep:copy');

	// A device without a sealed copy has one made
	$GLOBALS['__test_db_routes'][1][1][0]['sealed_password'] = null;

	openssl_private_decrypt((string) base64_decode(substr($given(), strlen('rsa-oaep:'))), $opened, $private, OPENSSL_PKCS1_OAEP_PADDING);

	expect($opened)->toBe('NokiaSrl1!');
});

it('gives a device\'s credentials only while the device is to stream, and again once it is Enabled', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT value FROM settings WHERE name = \?/', base64_encode(str_repeat('k', 32))),
	);

	$device = array('id' => 1, 'name' => 'r1', 'address' => '192.0.2.7', 'port' => 57400, 'username' => 'admin', 'password' => stream_gnmi_encrypt('first'), 'sealed_password' => 'rsa-oaep:copy',
		'credential_id' => 0, 'tls' => 'tls', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => 60, 'enabled' => 'on', 'desired_state' => 'active');

	$GLOBALS['__test_db_routes'][] = array('/SELECT \*\s+FROM stream_gnmi_targets\s+WHERE gateway_id = \?/', function () use (&$device) {
		return array($device);
	});

	$given = function (string $enabled) {
		$target = stream_gnmi_gateway_config(array('id' => 7, 'name' => 'edge', 'enabled' => $enabled, 'registration' => 'api'))['targets'][0];

		return array($target['state'], $target['username'], $target['password']);
	};

	expect($given('on'))->toBe(array('active', 'admin', 'rsa-oaep:copy'))
		// A disabled gateway
		->and($given(''))->toBe(array('disabled', '', ''));

	// A disabled device, and one being Removed, also one sealed by an earlier version
	$device['enabled'] = '';

	expect($given('on'))->toBe(array('disabled', '', ''));

	$device['password'] = 'rsa-oaep:old';

	expect($given('on'))->toBe(array('disabled', '', ''));

	$device['desired_state'] = 'remove';
	$device['enabled']       = 'on';

	expect($given('on'))->toBe(array('remove', '', ''));

	// Put back, with a password changed while it was stopped
	$device['desired_state']   = 'active';
	$device['password']        = stream_gnmi_encrypt('second');
	$device['sealed_password'] = 'rsa-oaep:copy2';

	expect($given('on'))->toBe(array('active', 'admin', 'rsa-oaep:copy2'));
});

it('gives a gateway only its devices, stopped when it or they are disabled', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets\s+WHERE gateway_id = \?/', array(
			array('id' => 1, 'name' => 'r1', 'address' => '10.0.0.1', 'port' => 57400, 'username' => 'u', 'password' => 'rsa-oaep:x', 'tls' => 'tls', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => 60, 'enabled' => 'on', 'desired_state' => 'active'),
			array('id' => 2, 'name' => 'r2', 'address' => '10.0.0.2', 'port' => 6030, 'username' => '', 'password' => null, 'tls' => 'insecure', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'json_ietf', 'mode' => 'on_change', 'sample_interval' => 10, 'enabled' => '', 'desired_state' => 'active'),
			array('id' => 3, 'name' => 'r3', 'address' => '10.0.0.3', 'port' => 57400, 'username' => '', 'password' => '', 'tls' => 'tls', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => 60, 'enabled' => 'on', 'desired_state' => 'remove'),
		)),
		array('/FROM stream_gnmi_target_classes AS tc/', array(
			array('target_id' => 1, 'class' => 'cpu', 'path' => '/system/cpus/cpu/state'),
			array('target_id' => 1, 'class' => 'memory', 'path' => '/system/memory/state'),
		)),
	);

	$config = stream_gnmi_gateway_config(array('id' => 7, 'name' => 'edge', 'enabled' => 'on'));

	expect($config['gateway'])->toBe(array('id' => 7, 'name' => 'edge', 'enabled' => true))
		->and(array_column($config['targets'], 'state', 'id'))->toBe(array(1 => 'active', 2 => 'disabled', 3 => 'remove'))
		->and(array_column($config['targets'][0]['classes'], 'class'))->toBe(array('cpu', 'memory'))
		->and($config['targets'][1]['password'])->toBe('')
		->and($GLOBALS['__test_db_calls'])->toBeArray();

	$disabled = stream_gnmi_gateway_config(array('id' => 7, 'name' => 'edge', 'enabled' => ''));

	expect(array_column($disabled['targets'], 'state', 'id'))->toBe(array(1 => 'disabled', 2 => 'disabled', 3 => 'remove'));
});

it('records device status and deletes only devices being Removed when a gateway confirms', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT t\.gateway_id FROM stream_gnmi_targets AS t WHERE t\.id = \? AND t\.gateway_id = \? AND t\.desired_state = "remove"/', function ($sql, $params) {
			return $params[0] == 3 ? '7' : false;
		}),
	);

	$GLOBALS['__test_db_affected_rows'] = 1;

	$result = stream_gnmi_gateway_status(array('id' => 7, 'name' => 'edge'), array(
		'backlog' => 12,
		'message' => "Delivering metrics: refused\n",
		'targets' => array(
			array('id' => 1, 'status' => 'streaming', 'message' => '', 'last_update' => 1700000000, 'updates' => 42),
			array('id' => 2, 'status' => 'removing'),
			array('id' => 0, 'status' => 'error'),
			'junk',
		),
		'removed' => array(3, 4, 'x'),
	));

	expect($result)->toBe(array('updated' => 1, 'removed' => 1))
		->and(stream_gnmi_test_writes('/SET backlog = \?/')[0])->toBe(array(12, 'Delivering metrics: refused', 7))
		->and(stream_gnmi_test_writes('/SET status_changed = IF/')[0])->toBe(array('streaming', 'streaming', '', 1700000000, 1700000000, 42, 1, 7))
		->and(stream_gnmi_test_writes('/DELETE t, tc\s+FROM stream_gnmi_targets AS t\s+LEFT JOIN stream_gnmi_target_classes AS tc[\s\S]*t\.desired_state = "remove"/'))->toBe(array(array(3, 7)));
});

it('stores only metrics of the gateway\'s own devices, and none from a disabled gateway', function () {
	list($kept, $dropped) = stream_gnmi_filter_metrics(array(
		array('name' => 'cpu', 'tags' => array('source' => 'r1', 'path' => '/system'), 'fields' => array('x' => 1)),
		array('name' => 'cpu', 'tags' => array('source' => 'someone-else', 'path' => '/system'), 'fields' => array('x' => 1)),
		// Without the path a gateway sets, Telegraf would store it on the device agent_host names
		array('name' => 'cpu', 'tags' => array('source' => 'r1', 'agent_host' => 'victim'), 'fields' => array('x' => 1)),
		array('name' => 'cpu', 'fields' => array('x' => 1)),
		'junk',
	), array('r1' => array()));

	expect(cacti_sizeof($kept))->toBe(1)
		->and($kept[0]['tags']['path'])->toBe('/system')
		->and($dropped)->toBe(4);

	$receiver = array('id' => 1, 'provider_id' => 1);

	expect(stream_gnmi_metrics(array('id' => 7, 'enabled' => '', 'name' => 'edge'), '{"metrics":[]}', '192.0.2.1', $receiver)['status'])->toBe(403)
		->and(stream_gnmi_metrics(array('id' => 7, 'enabled' => 'on', 'name' => 'edge'), '{"nope":1}', '192.0.2.1', $receiver)['status'])->toBe(400);

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t/', array(array('name' => 'r1', 'tags' => null, 'gateway_tags' => null))),
	);

	$result = stream_gnmi_metrics(array('id' => 7, 'enabled' => 'on', 'name' => 'edge'), '{"metrics":[{"name":"cpu","tags":{"source":"intruder","path":"/x"},"fields":{"x":1}}]}', '192.0.2.1', $receiver);

	expect($result)->toBe(array('status' => 200, 'accepted' => 0, 'dropped' => 1))
		->and(stream_gnmi_test_writes('/SET batches = batches \+ 1/')[0])->toBe(array(0, 7))
		->and(implode("\n", $GLOBALS['__test_cacti_log'] ?? array()))->toContain('does not stream from');

	$result = stream_gnmi_metrics(array('id' => 7, 'enabled' => 'on', 'name' => 'edge'), '{"metrics":[{"name":"cpu","tags":{"source":"r1","path":"/x"},"fields":{"x":1,"y":2}}]}', '192.0.2.1', $receiver);

	expect($result)->toBe(array('status' => 200, 'accepted' => 2, 'dropped' => 0));
});

it('routes gateway requests by operation', function () {
	list(, $public) = stream_gnmi_test_key();

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_gateways\s+WHERE api_key_id = \?\s+OR/', function ($sql, $params) use ($public) {
			return $params[0] == 4 ? array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => $public) : array();
		}),
		array('/FROM stream_gnmi_gateways\s+WHERE uuid = \?/', array('id' => 3, 'uuid' => STREAM_GNMI_TEST_UUID, 'name' => 'edge', 'enabled' => 'on', 'api_key_id' => 4, 'public_key' => $public)),
	);

	$receiver = array('id' => 1, 'provider_id' => 1);
	$register = json_encode(array('uuid' => STREAM_GNMI_TEST_UUID, 'public_key' => $public));

	expect(stream_gnmi_handle('register', $receiver, 4, '', $register, '192.0.2.1'))->toBe(array(200, array('gateway_id' => 3, 'name' => 'edge', 'enabled' => true, 'poll_interval' => STREAM_GNMI_POLL_INTERVAL)))
		->and(stream_gnmi_handle('register', $receiver, 4, '', 'not json', '192.0.2.1')[0])->toBe(400)
		->and(stream_gnmi_handle('register', $receiver, 5, '', $register, '192.0.2.1')[0])->toBe(403)
		->and(stream_gnmi_handle('config', $receiver, 4, STREAM_GNMI_TEST_UUID, '{}', '192.0.2.1')[1]['gateway']['id'])->toBe(3)
		->and(stream_gnmi_handle('status', $receiver, 4, STREAM_GNMI_TEST_UUID, '[', '192.0.2.1')[0])->toBe(400)
		->and(stream_gnmi_handle('status', $receiver, 4, STREAM_GNMI_TEST_UUID, '{"backlog":0}', '192.0.2.1'))->toBe(array(200, array('updated' => 0, 'removed' => 0)))
		->and(stream_gnmi_handle('metrics', $receiver, 4, STREAM_GNMI_TEST_UUID, '{}', '192.0.2.1'))->toBe(array(400, array('error' => 'expected Telegraf JSON with a metrics list')))
		->and(stream_gnmi_handle('nothing', $receiver, 4, STREAM_GNMI_TEST_UUID, '{}', '192.0.2.1')[0])->toBe(404);

	$GLOBALS['__test_db_routes'] = array();

	expect(stream_gnmi_handle('config', $receiver, 4, STREAM_GNMI_TEST_UUID, '{}', '192.0.2.1'))->toBe(array(404, array('error' => 'unregistered')));
});

it('validates devices and their Additional Paths', function () {
	$valid = array('name' => 'core-rtr1.example', 'address' => '10.0.0.1', 'port' => '57400', 'username' => 'admin', 'tls' => 'tls', 'tls_server_name' => '', 'origin' => '', 'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => '60');

	expect(stream_gnmi_target_errors($valid))->toBe(array())
		->and(stream_gnmi_target_errors(array('address' => 'rtr1.example.com') + $valid))->toBe(array())
		->and(array_keys(stream_gnmi_target_errors(array(
			'name' => '-bad name', 'address' => 'bad host!', 'port' => '70000', 'username' => 'two words',
			'tls' => 'maybe', 'tls_server_name' => 'a b', 'origin' => 'x/y', 'encoding' => 'xml', 'mode' => 'poll', 'sample_interval' => '7',
		))))->toBe(array('name', 'address', 'port', 'username', 'tls_server_name', 'origin', 'tls', 'encoding', 'mode', 'sample_interval'));

	list($classes, $errors) = stream_gnmi_custom_paths("# comment\nqueues /qos/interfaces/interface[name=Ethernet1/1]/output/queues\n\nlldp = openconfig-lldp:/lldp/interfaces/interface/neighbors\nbad path\nx //double\n");

	expect($classes)->toBe(array(
		'queues' => '/qos/interfaces/interface[name=Ethernet1/1]/output/queues',
		'lldp'   => 'openconfig-lldp:/lldp/interfaces/interface/neighbors',
	))->and($errors)->toBe(array('bad path', 'x //double'));
});

it('saves catalogue classes with their paths and Additional Paths as custom', function () {
	$catalogue = stream_gnmi_catalogue_classes();

	expect($catalogue['ifcounters']['path'])->toBe('openconfig-interfaces:/interfaces/interface/state/counters');

	stream_gnmi_target_classes_save(5, array('ifcounters', 'unknown'), array('ifcounters' => '/override', 'queues' => '/qos/queues'));

	expect(stream_gnmi_test_writes('/DELETE FROM stream_gnmi_target_classes/'))->toBe(array(array(5)))
		->and(stream_gnmi_test_writes('/INSERT INTO stream_gnmi_target_classes/'))->toBe(array(
			array(5, 'ifcounters', 'openconfig-interfaces:/interfaces/interface/state/counters', 0),
			array(5, 'queues', '/qos/queues', 1),
		));
});

it('has a device\'s gateway stop it before it is deleted, unless the gateway is disabled or gone', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t\s+LEFT JOIN stream_gnmi_gateways/', function ($sql, $params) {
			return array(
				1 => array('id' => 7, 'enabled' => 'on'),
				2 => array('id' => 8, 'enabled' => ''),
				3 => array('id' => null, 'enabled' => null),
			)[$params[0]] ?? array();
		}),
		array('/SELECT t\.gateway_id FROM stream_gnmi_targets AS t WHERE t\.id = \?$/', '8'),
	);

	$GLOBALS['__test_db_affected_rows'] = 1;

	expect(stream_gnmi_targets_remove(array(1, 2, 3, 4)))->toBe(array(1, 2))
		->and(stream_gnmi_test_writes('/SET desired_state = "remove", status = "removing"/'))->toBe(array(array(1)))
		->and(stream_gnmi_test_writes('/DELETE t, tc[\s\S]*WHERE t\.id = \?$/'))->toBe(array(array(2), array(3)));

	stream_test_reset_db();

	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = \? FOR UPDATE/', function ($sql, $params) {
			return $params[0] == 7 ? array('api_key_id' => 4, 'previous_api_key_id' => 0) : array();
		}),
	);

	stream_gnmi_targets_enable(array(1, '2'), false);
	stream_gnmi_gateways_enable(array(7), true);

	// A gateway another request deleted first is left alone; the existing one goes with its devices and classes in one transaction
	expect(stream_gnmi_gateways_delete(array(7, 0, 8)))->toBe(1);

	$sql = array_column($GLOBALS['__test_db_calls'], 'sql');

	expect(stream_gnmi_test_writes('/SET enabled = \?, status = IF/'))->toBe(array(array('', 'disabled', 1), array('', 'disabled', 2)))
		->and(stream_gnmi_test_writes('/UPDATE stream_gnmi_gateways\s+SET enabled = \?/'))->toBe(array(array('on', 7)))
		->and(stream_gnmi_test_writes('/DELETE FROM stream_gnmi_gateways/'))->toBe(array(array(7)))
		->and(stream_gnmi_test_writes('/DELETE t, tc[\s\S]*WHERE t\.gateway_id = \?/'))->toBe(array(array(7)))
		->and(array_values(preg_grep('/^(START TRANSACTION|COMMIT|ROLLBACK)$/', $sql)))->toBe(array('START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'ROLLBACK'));
});

it('tells Online gateways and draws statuses', function () {
	expect(stream_gnmi_gateway_online(array('online' => '1')))->toBeTrue()
		->and(stream_gnmi_gateway_online(array('online' => '0')))->toBeFalse()
		->and(stream_gnmi_status_class('streaming'))->toBe('deviceUp')
		->and(stream_gnmi_status_class('error'))->toBe('deviceDown')
		->and(stream_gnmi_status_class('removing'))->toBe('deviceRecovering')
		->and(stream_gnmi_status_class('disabled'))->toBe('deviceDisabled')
		->and(stream_gnmi_status_class('pending'))->toBe('deviceUnknown')
		->and(array_keys(stream_gnmi_statuses()))->toContain('streaming', 'removing')
		->and(stream_gnmi_text(array('x'), 5))->toBe('')
		->and(cacti_sizeof(stream_gnmi_tls_modes() + stream_gnmi_encodings() + stream_gnmi_modes() + stream_gnmi_sample_intervals()))->toBe(15);
});

it('looks up gNMI telemetry in the OpenConfig catalogue before Telegraf\'s, so its cpu is not Telegraf\'s cpu', function () {
	$telemetry = array('source' => 'r1', 'path' => 'openconfig-system:/system/cpus/cpu/state', 'index' => 'ALL');

	expect(stream_telegraf_catalogue_class('cpu', $telemetry))->toBe(array('openconfig_gnmi', 'cpu'))
		->and(stream_telegraf_index_tags('cpu', $telemetry, 'openconfig_gnmi'))->toBe(array('index'))
		->and(stream_telegraf_catalogue_class('cpu', array('host' => 'server1', 'cpu' => 'cpu-total')))->toBe(array('telegraf', 'cpu'));
});

it('takes Online only from the database, whose time zone may not be PHP\'s', function () {
	expect(stream_gnmi_gateway_online(array('online' => '1', 'last_seen' => '2000-01-01 00:00:00')))->toBeTrue()
		->and(stream_gnmi_gateway_online(array('online' => '0', 'last_seen' => date('Y-m-d H:i:s'))))->toBeFalse()
		->and(stream_gnmi_gateway_online(array('last_seen' => date('Y-m-d H:i:s'))))->toBeFalse()
		->and(stream_gnmi_online_sql('x'))->toBe('(x.last_seen IS NOT NULL AND x.last_seen >= NOW() - INTERVAL ' . STREAM_GNMI_OFFLINE_AFTER . ' SECOND)');
});
it('stores gateway data under the gNMI Gateway provider, whose receiver needs no key of its own', function () {
	$gnmi     = array('provider' => 'openconfig_gnmi', 'method' => 'http', 'auth_method' => 'token', 'token' => '');
	$telegraf = array('provider' => 'telegraf', 'method' => 'http', 'auth_method' => 'token', 'token' => '');

	expect(stream_provider_methods('openconfig_gnmi'))->toBe(array('http'))
		->and(stream_receiver_auth_problem($gnmi))->toBe('')
		->and(stream_receiver_auth_problem($telegraf))->not->toBe('')
		// Its missing key is no way in: only API Keys admit gateways then
		->and(stream_gnmi_authorize($gnmi, ''))->toBeNull();
});

it('details an gNMI Gateway Device: its gateway, subscribed paths with their metrics, and its Cacti Device', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t\s+LEFT JOIN stream_gnmi_gateways AS g/', function ($sql, $params) {
			return $params[0] == 1 ? array('id' => 1, 'gateway_id' => 7, 'gateway_name' => 'vmhost7', 'gateway_online' => '0', 'gateway_enabled' => 'on',
				'name' => 'srl1', 'address' => '192.0.2.7', 'port' => 57400, 'username' => 'admin', 'password' => 'rsa-oaep:x', 'tls' => 'tls_skip_verify',
				'encoding' => 'proto', 'mode' => 'sample', 'sample_interval' => 60, 'origin' => '', 'enabled' => 'on', 'status' => 'streaming',
				'status_message' => '', 'updates' => 12, 'last_update' => '2026-12-28 18:50:05') : array();
		}),
		array('/FROM stream_metrics_last AS ml/', array(array('class' => 'cpu', 'metrics' => 49))),
		array('/FROM stream_gnmi_target_classes\s+WHERE target_id = \?/', array(
			array('class' => 'cpu', 'path' => 'openconfig-system:/system/cpus/cpu/state', 'custom' => 0),
			array('class' => 'queues', 'path' => '/qos/queues', 'custom' => 1),
		)),
		array('/FROM stream_hosts AS sh/', array('id' => 132, 'description' => 'srl1', 'hostname' => 'srl1', 'status' => 3, 'disabled' => '')),
	);

	$details = stream_gnmi_device_details(1, '/cacti/');
	$titles  = array_column($details['sections'], 'title');
	$paths   = $details['sections'][1];
	$general = array_column($details['sections'][0]['items'], 1, 0);

	expect($details['title'])->toBe('srl1')
		->and($titles)->toBe(array('General', 'Subscribed Paths', 'Cacti Device', 'Actions'))
		->and($general['Gateway'])->toBe('vmhost7 (Offline)')
		->and($general['Password'])->toBe('Sealed to the gateway by an earlier version; enter it again to keep it in Cacti')
		->and($paths['rows'][0][0]['href'])->toContain('class=cpu')
		->and($paths['rows'][0][3])->toBe('49')
		->and($paths['rows'][1][0]['href'])->toBe('')
		->and($paths['rows'][1][2])->toBe('Additional Path')
		->and(array_column($details['sections'][3]['items'], 'href'))->toContain('/cacti/host.php?header=false&action=edit&id=132');

	expect(stream_gnmi_device_details(2))->toHaveKey('error');
});

it('adds the tags of a device and its gateway to its values, keeping the tags a value carries itself', function () {
	list($tags, $bad) = stream_gnmi_tags_parse("site=NYC1\n\n location = Rack 12 \nsource=spoof\nbroken\nbad name=x\nempty=\npipe=a|b");

	expect($tags)->toBe(array('site' => 'NYC1', 'location' => 'Rack 12'))
		->and($bad)->toBe(array('source=spoof', 'broken', 'bad name=x', 'empty=', 'pipe=a|b'))
		->and(stream_gnmi_tags_text(stream_gnmi_tags_encode($tags)))->toBe("site=NYC1\nlocation=Rack 12")
		->and(stream_gnmi_tags_encode(array()))->toBeNull();

	stream_cache_reset();

	// The device's site wins over its gateway's; the gateway's region fills in
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t/', array(
			array('name' => 'r1', 'tags' => '{"site":"NYC1","location":"Rack 12"}', 'gateway_tags' => '{"site":"Edge","region":"east"}'),
			array('name' => 'r2', 'tags' => null, 'gateway_tags' => '{"site":"Edge","region":"east"}'),
		)),
	);

	$sources = stream_gnmi_gateway_sources(7);

	expect($sources)->toBe(array(
		'r1' => array('site' => 'NYC1', 'location' => 'Rack 12', 'region' => 'east'),
		'r2' => array('site' => 'Edge', 'region' => 'east'),
	));

	list($kept) = stream_gnmi_filter_metrics(array(
		array('name' => 'cpu', 'tags' => array('source' => 'r1', 'path' => '/system', 'location' => 'slot 1'), 'fields' => array('x' => 1)),
	), $sources);

	expect($kept[0]['tags'])->toBe(array('source' => 'r1', 'path' => '/system', 'location' => 'slot 1', 'site' => 'NYC1', 'region' => 'east'));
});

it('hides a gNMI device\'s Cacti Device from users its Device permissions deny', function () {
	$GLOBALS['__test_denied_devices'] = array(9);
	$GLOBALS['__test_db_routes']      = array(array('/SELECT description FROM host/', 'srl1'));

	expect(stream_gnmi_host_cell(0, '/cacti/'))->toContain('None Yet')
		->and(stream_gnmi_host_cell(9, '/cacti/'))->toContain('Hidden')->not->toContain('host.php')
		->and(stream_gnmi_host_cell(132, '/cacti/'))->toContain('host.php?action=edit&amp;id=132')->toContain('srl1')
		->and(stream_gnmi_host_id_sql('t'))->toContain("sp.provider = 'openconfig_gnmi'");

	unset($GLOBALS['__test_denied_devices']);
});

it('answers 503 rather than an empty configuration or a dropped batch when the database cannot be read', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets\s+WHERE gateway_id = \?/', false),
	);

	expect(stream_gnmi_gateway_config(array('id' => 7, 'enabled' => 'on')))->toBeNull();

	// A failed read of the gateway's devices is answered 503 and not cached, so the next batch reads again
	stream_cache_reset();
	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t\s+INNER JOIN stream_gnmi_gateways/', false),
	);

	$receiver = array('id' => 1, 'provider_id' => 1);
	$batch    = '{"metrics":[{"name":"cpu","tags":{"source":"r1","path":"/system"},"fields":{"x":1}}]}';

	expect(stream_gnmi_metrics(array('id' => 7, 'enabled' => 'on', 'name' => 'edge'), $batch, '192.0.2.1', $receiver)['status'])->toBe(503);

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_gnmi_targets AS t\s+INNER JOIN stream_gnmi_gateways/', array(array('name' => 'r1', 'tags' => null, 'gateway_tags' => null))),
	);

	expect(stream_gnmi_gateway_sources(7))->toBe(array('r1' => array()));
});

it('tells which API Keys belong to gNMI Gateways, so the API Keys page leaves them to the gateway\'s Rotate Key', function () {
	require_once __DIR__ . '/../../includes/api_keys.php';

	$GLOBALS['__test_tables']    = array('stream_gnmi_gateways' => true);
	$GLOBALS['__test_columns']   = array('stream_gnmi_gateways.previous_api_key_id' => true);
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT id, name, api_key_id, previous_api_key_id, previous_key_expires/', array(
			array('id' => 1, 'name' => 'vmhost7', 'api_key_id' => 3, 'previous_api_key_id' => 2, 'previous_key_expires' => '2026-12-30 11:33:53', 'remaining' => 9900),
			array('id' => 2, 'name' => 'edge-2', 'api_key_id' => 5, 'previous_api_key_id' => 0, 'previous_key_expires' => null, 'remaining' => 0),
		)),
	);

	$gateways = stream_api_key_gateways();

	expect($gateways)->toBe(array(
		2 => array('id' => 1, 'name' => 'vmhost7', 'previous' => true, 'expires' => '2026-12-30 11:33:53', 'remaining' => 9900),
		3 => array('id' => 1, 'name' => 'vmhost7', 'previous' => false),
		5 => array('id' => 2, 'name' => 'edge-2', 'previous' => false),
	));

	// A key in use is not deleted: a Receiver's, a gateway's current one, or a previous one still in its grace period
	$expired = array(2 => array('remaining' => 0) + $gateways[2]);

	expect(stream_api_key_in_use(9, 'Telegraf HTTPS', $gateways))->toContain('Receivers')
		->and(stream_api_key_in_use(3, '', $gateways))->toContain('uses it')
		->and(stream_api_key_in_use(2, '', $gateways))->toContain('may still use it')->toContain('Revoke Previous Key')
		->and(stream_api_key_in_use(2, '', $expired))->toBe('')
		->and(stream_api_key_in_use(9, '', $gateways))->toBe('');

	// The time left, largest unit first, leaving out the larger units that are zero
	expect(stream_api_key_ttl(95100))->toBe('1D:2H:25M')
		->and(stream_api_key_ttl(9900))->toBe('2H:45M')
		->and(stream_api_key_ttl(2700))->toBe('45M')
		->and(stream_api_key_ttl(59))->toBe('<1M')
		->and(stream_api_key_ttl(86400))->toBe('1D:0H:0M');

	unset($GLOBALS['__test_tables'], $GLOBALS['__test_columns']);

	expect(stream_api_key_gateways())->toBe(array());
});
