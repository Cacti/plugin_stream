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
 * Data Streams > API Keys: a key's hash goes to the HTTP/HTTPS receivers
 * chosen for it, a receiver no longer chosen is left without a key and
 * disabled, and 0, which marks a key typed in on the receiver, is never
 * treated as a managed key.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/api_keys.php';
});

beforeEach(function () {
	stream_test_reset_db();
});

function stream_key_writes(string $pattern): array {
	return array_values(array_map(function ($call) {
		return $call['params'];
	}, array_filter($GLOBALS['__test_db_calls'], function ($call) use ($pattern) {
		return $call['fn'] === 'db_execute_prepared' && preg_match($pattern, $call['sql']);
	})));
}

it('gives a key to the HTTP/HTTPS receivers chosen for it and takes it from the others', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/WHERE sp\.method = "http"/', array(array('id' => 1, 'name' => 'HTTPS'), array('id' => 2, 'name' => 'HTTPS 2'))),
		array('/SELECT id FROM stream_receivers WHERE api_key_id = \?/', array(array('id' => 2))),
	);

	// 9 is not an HTTP/HTTPS receiver, so it cannot take the key
	stream_api_key_assign(7, 'sha256:abc', array(1, 9));

	expect(stream_key_writes('/SET token = "", api_key_id = 0, enabled = ""/'))->toBe(array(array(2, 7)))
		->and(stream_key_writes('/SET token = \?, auth_method = "token", api_key_id = \?/'))->toBe(array(array('sha256:abc', 7, 1)));
});

it('replaces a key on all its receivers, and does nothing for a key that is gone', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', 1),
		array('/WHERE sp\.method = "http"/', array(array('id' => 1, 'name' => 'HTTPS'))),
		array('/SELECT id FROM stream_receivers WHERE api_key_id = \?/', array(array('id' => 1))),
	);

	$token = stream_api_key_refresh(7);

	expect($token)->toStartWith('cacti_stream_')
		->and(stream_key_writes('/UPDATE stream_api_keys\s+SET prefix = \?, hash = \?, refreshed = NOW\(\)/'))->toHaveCount(1)
		->and(stream_key_writes('/SET token = \?, auth_method = "token"/')[0][0])->toBe('sha256:' . hash('sha256', $token));

	$GLOBALS['__test_db_routes'] = array(array('/SELECT COUNT\(\*\) FROM stream_api_keys/', 0));

	expect(stream_api_key_refresh(8))->toBe('');
});

it('deletes keys, leaving their receivers without one, and never treats 0 as a key', function () {
	$GLOBALS['__test_db_routes'] = array(
		array('/WHERE sp\.method = "http"/', array(array('id' => 1, 'name' => 'HTTPS'))),
		array('/SELECT id FROM stream_receivers WHERE api_key_id = \?/', function ($sql, $params) {
			return $params[0] == 7 ? array(array('id' => 1)) : array(array('id' => 3));
		}),
	);

	stream_api_key_delete(array(7, 0, -1));

	expect(stream_key_writes('/DELETE FROM stream_api_keys WHERE id = \?/'))->toBe(array(array(7)))
		->and(stream_key_writes('/SET token = "", api_key_id = 0, enabled = ""/'))->toBe(array(array(1, 7)));

	// Receivers whose key was typed in by hand have api_key_id 0, and are left alone
	$GLOBALS['__test_db_calls'] = array();

	stream_api_key_assign(0, '', array());

	expect(stream_api_key_refresh(0))->toBe('')
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
});

it('keeps a key, and its receivers, when the receivers of the key cannot be read', function () {
	$GLOBALS['__test_db_routes'] = [
		['/WHERE sp\.method = "http"/', [['id' => 1, 'name' => 'HTTPS']]],
		['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', false],
	];

	expect(stream_api_key_delete([7]))->toBeFalse()
		->and(stream_key_writes('/DELETE FROM stream_api_keys/'))->toBeEmpty()
		->and(stream_key_writes('/UPDATE stream_receivers/'))->toBeEmpty();
});

it('changes no key nor receiver when the receivers cannot be read', function (array $routes) {
	$GLOBALS['__test_db_routes'] = array_merge([['/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', 1]], $routes);

	expect(stream_api_key_refresh(7))->toBe('')
		->and(stream_api_key_assign(7, 'sha256:abc', [1]))->toBeFalse()
		->and(stream_key_writes('/UPDATE stream_api_keys/'))->toBeEmpty()
		->and(stream_key_writes('/UPDATE stream_receivers/'))->toBeEmpty();
})->with([
	'receivers of the key' => [[
		['/WHERE sp\.method = "http"/', [['id' => 1, 'name' => 'HTTPS']]],
		['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', false],
	]],
	'HTTP/HTTPS receivers' => [[
		['/WHERE sp\.method = "http"/', false],
		['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 1]]],
	]],
]);