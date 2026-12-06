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
 * Unit coverage for the optional bearer token of HTTP/HTTPS receivers.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	$this->server = $_SERVER;

	unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
});

afterEach(function () {
	$_SERVER = $this->server;
});

it('accepts every request when the receiver has no token', function () {
	expect(stream_http_request_authorized(array('token' => '')))->toBeTrue();
});

it('accepts a request with the same bearer token', function () {
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer s3cr3t-Token_1';

	expect(stream_http_request_authorized(array('token' => 's3cr3t-Token_1')))->toBeTrue();
});

it('reads the token from the header Apache passes on after a rewrite', function () {
	$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'bearer s3cr3t';

	expect(stream_request_bearer_token())->toBe('s3cr3t');
});

it('rejects a missing, different or non bearer token', function () {
	$receiver = array('token' => 's3cr3t');

	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong';
	expect(stream_http_request_authorized($receiver))->toBeFalse();

	$_SERVER['HTTP_AUTHORIZATION'] = 'Basic s3cr3t';
	expect(stream_http_request_authorized($receiver))->toBeFalse();
});
