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

require_once(__DIR__ . '/task_lock.php');
require_once(__DIR__ . '/notifications.php');

/**
 * Tells whether the current request is a POST.  Cacti's CSRF protection
 * (csrf-magic) only checks POST requests, so every page action that changes
 * state must refuse anything else.
 *
 * @return bool True for a POST request.
 */
function stream_request_is_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

/**
 * The text to give raise_message() for a plain-text message.  Cacti releases
 * that have raise_message_html() escape what raise_message() is given;
 * earlier ones, which the plugin's compat floor still accepts, show it as
 * HTML, so for them the text is escaped here.
 *
 * @param string $text The plain-text message.
 *
 * @return string The text to raise.
 */
function stream_message_text(string $text): string {
	return function_exists('raise_message_html') ? $text : html_escape($text);
}

/**
 * Lists what the Stream plugin needs from Cacti but the running Cacti
 * lacks.  Stream Devices and their data sources need core support:
 * the AVAIL_STREAM availability method, the Stream data input types and
 * api_device_is_stream().  The plugin never defines these itself, so an
 * unsupported Cacti is refused rather than half working.
 *
 * @param callable|null $defined Tells whether a constant is defined, for tests.
 * @param callable|null $exists  Tells whether a function exists, for tests.
 *
 * @return array The missing constants and functions, empty when supported.
 */
function stream_core_missing(?callable $defined = null, ?callable $exists = null): array {
	global $config;

	$defined = $defined ?? 'defined';
	$exists  = $exists ?? 'function_exists';
	$missing = array();

	foreach (array('AVAIL_STREAM', 'DATA_INPUT_TYPE_STREAM', 'DATA_INPUT_TYPE_STREAM_QUERY') as $constant) {
		if (!$defined($constant)) {
			$missing[] = $constant;
		}
	}

	if (!function_exists('api_device_is_stream') && isset($config['base_path']) && is_readable($config['base_path'] . '/lib/api_device.php')) {
		include_once($config['base_path'] . '/lib/api_device.php');
	}

	if (!$exists('api_device_is_stream')) {
		$missing[] = 'api_device_is_stream()';
	}

	return $missing;
}

/**
 * The message shown when Cacti lacks Stream Device support.
 *
 * @param array $missing The result of stream_core_missing().
 *
 * @return string The message, or '' when Cacti supports Stream Devices.
 */
function stream_core_support_error(array $missing): string {
	if (!cacti_sizeof($missing)) {
		return '';
	}

	return __('The Stream plugin needs a Cacti release with Stream Device support (Cacti 1.2.32 or later with the Stream changes, or 1.3).  This Cacti lacks: %s.', implode(', ', $missing), 'stream');
}

/**
 * Stops a Stream entry point, such as a receiver or the Stream poller, when
 * Cacti lacks Stream Device support, logging why once an hour.
 *
 * @param string $what The entry point, for the log.
 *
 * @return void
 */
function stream_require_core_support(string $what): void {
	$error = stream_core_support_error(stream_core_missing());

	if ($error === '') {
		return;
	}

	if (stream_notify('stream_core_support')) {
		cacti_log('ERROR: ' . $what . ' stopped.  ' . $error, false, 'STREAM');
	}

	exit(1);
}
