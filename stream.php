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

// Until a request has its own answer it is 500.  When Cacti cannot start as its database is away it is 503, so a
// sender keeps its data and waits.  What Cacti then prints is meant for its pages, so it is not sent
$stream_started = false;

http_response_code(500);

register_shutdown_function(function () use (&$stream_started) {
	$fatal = (error_get_last()['type'] ?? 0) & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR);

	if (!$stream_started && !$fatal && !empty($GLOBALS['config']['DATABASE_ERROR'])) {
		http_response_code(503);
		header('Retry-After: 60');
	}
});

ob_start(function ($output) use (&$stream_started) {
	return $stream_started ? $output : 'Cacti is not available.';
});

require('./global.php');
require_once('./includes/functions.php');

$stream_started = true;

// Without core Stream Device support nothing can be stored
if (cacti_sizeof(stream_core_missing())) {
	stream_require_core_support('The Stream HTTP/HTTPS receiver');
}

$enabled  = api_plugin_is_enabled('stream');
$host     = get_client_addr();

stream_sender_address($host);
$agent    = $_SERVER['HTTP_USER_AGENT'] ?? '';

// gNMI Gateways register, read their configuration, report status and post metrics at stream.php/gnmi/<op>
require_once(__DIR__ . '/includes/gnmi.php');

$gnmi_op = stream_gnmi_request_op((string) ($_SERVER['PATH_INFO'] ?? ''), (string) get_nfilter_request_var('gnmi'));

if ($gnmi_op !== '') {
	header('Content-Type: application/json');

	if (!$enabled) {
		stream_http_status(404);

		exit(0);
	}

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		stream_http_status(405);

		exit(0);
	}

	// Gateway data, in Telegraf JSON, is stored through the gNMI Gateway HTTP/HTTPS receiver and its Allowed Networks
	$receiver = stream_http_receiver('openconfig_gnmi', (int) $config['poller_id']);

	if (!cacti_sizeof($receiver)) {
		if (stream_notify('stream_no_receiver', 'openconfig_gnmi')) {
			cacti_log("WARNING: A gNMI Gateway at $host connected, but the gNMI Gateway provider has no enabled HTTP/HTTPS Stream Receiver on this Data Collector", false, 'STREAM');
		}

		stream_http_status(404);
		print json_encode(array('error' => 'no enabled gNMI Gateway HTTP/HTTPS receiver'));

		exit(0);
	}

	$api_key_id = stream_gnmi_authorize($receiver, stream_request_bearer_token());

	if ($api_key_id === null) {
		if (stream_notify('stream_unauthorized', $receiver['id'])) {
			cacti_log("WARNING: Rejected a gNMI Gateway at $host without a valid API Key", false, 'STREAM');
		}

		header('WWW-Authenticate: Bearer');
		stream_http_status(401);

		exit(0);
	}

	if (!stream_address_allowed($host, (string) ($receiver['allowed_networks'] ?? ''))) {
		stream_http_status(403);

		exit(0);
	}

	try {
		$body = stream_http_body($gnmi_op == 'metrics' ? STREAM_GNMI_MAX_METRICS_BYTES : STREAM_GNMI_MAX_CONTROL_BYTES);

		stream_memory_reserve(stream_json_memory($body));

		list($status, $response) = stream_gnmi_handle($gnmi_op, $receiver, $api_key_id, (string) ($_SERVER['HTTP_X_GNMI_GATEWAY'] ?? ''), $body, $host);
	} catch (LengthException $e) {
		stream_http_too_large('gNMI Gateway', $receiver, $host);

		list($status, $response) = array(413, array('error' => 'request too large'));
	}

	stream_http_status($status);
	print json_encode($response);

	exit(0);
}

// Exporters can append /v1/metrics or set the complete metrics endpoint explicitly.
if (($_SERVER['PATH_INFO'] ?? '') === '/v1/metrics' || get_nfilter_request_var('provider') === 'otlp') {
	if (!$enabled) {
		stream_http_status(404);

		exit(0);
	}

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		stream_http_status(405);

		exit(0);
	}

	$receiver = stream_http_accept('otlp', $host);
	require_once(__DIR__ . '/includes/otlp.php');

	$media    = trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]);
	$encoding = strtolower(trim($_SERVER['HTTP_CONTENT_ENCODING'] ?? 'identity'));

	header('Content-Type: application/json');

	if (strcasecmp($media, 'application/json') !== 0) {
		stream_otlp_record($receiver['id'], 415);
		stream_http_status(415);
		print json_encode(array('code' => 3, 'message' => 'Expected OTLP JSON'));

		exit(0);
	}

	$body = file_get_contents('php://input', false, null, 0, STREAM_OTLP_MAX_BYTES + 1);

	if ($body === false) {
		stream_otlp_record($receiver['id'], 400);
		stream_http_status(400);
		print json_encode(array('code' => 3, 'message' => 'Cannot read OTLP request'));

		exit(0);
	}

	$result = stream_otlp_body($body, $encoding);

	if ($result[0] === 200) {
		$result = stream_otlp_http($result[1], $receiver);
	}

	list($status, $response) = $result;

	if ($status === 413) {
		stream_http_too_large('otlp', $receiver, $host);
	}

	stream_otlp_record($receiver['id'], $status, $result[2] ?? array());

	stream_http_status($status);
	print json_encode($response);

	exit(0);
}

// The headers name the receivers the sender can mean.  One of them accepts it before anything of the body is read
$statsd  = ($_GET['provider'] ?? '') === 'statsd';
$senders = stream_http_senders($_SERVER['REQUEST_METHOD'] ?? '', $agent, $statsd);

if (cacti_sizeof($senders)) {
	if (!$enabled) {
		stream_http_status(404);

		exit(0);
	}

	$media = trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]);

	if ($senders === array('statsd') && !$statsd && strcasecmp($media, 'application/json') === 0 && !cacti_sizeof(stream_http_receiver('statsd', (int) $config['poller_id']))) {
		stream_http_unsupported($agent, $host);
	}

	list($provider, $receiver) = stream_http_accept_any($senders, $host);

	if (!in_array(strtolower(trim($_SERVER['HTTP_CONTENT_ENCODING'] ?? '')), array('', 'identity'), true)) {
		stream_http_reject(415, $receiver, $host, 'it is compressed.  Turn off content encoding in the sender.');
	}

	try {
		$raw_post = stream_http_body(STREAM_HTTP_MAX_BYTES);

		if (trim($raw_post) !== '') {
			// A statsd line can begin like JSON, and JSON can hold what looks like a statsd line
			$lines = $statsd || stream_statsd_detect($raw_post);
			$json  = in_array(ltrim($raw_post)[0], array('{', '['), true);

			if ($json && $lines) {
				stream_memory_reserve(stream_json_memory($raw_post));

				$json = is_json($raw_post);
			}

			// The format tells which of the receivers it is for, which may not be the one that accepted it
			if ($provider !== 'collectd' && ($json || $lines)) {
				$format = $json ? 'telegraf' : 'statsd';

				if (!in_array($format, $senders, true)) {
					stream_http_unsupported($agent, $host);
				}

				if ($format !== $provider) {
					list($provider, $receiver) = array($format, stream_http_accept($format, $host));
				}
			}

			stream_http_status(stream_http_store($provider, $raw_post, $json, $lines, $receiver, $host));

			exit(0);
		}
	} catch (LengthException $e) {
		stream_http_too_large($provider, $receiver, $host);

		stream_http_status(413);

		exit(0);
	}
}

// Present the user a simple panel.
//
stream_http_status(200);

$title = __('Cacti Stream Receiver', 'stream');
$theme = get_selected_theme();

print "<html lang='" . CACTI_LOCALE . "'>";
print "<head>";
html_common_header($title, $theme);
print "</head>";
print '<body>';
print '<h1>' . __('Cacti Stream Receiver', 'stream') . '</h1>';
print '<hr>';

if (!$enabled) {
	print '<h1>' . __esc('Stream Plugin is Not Enabled', 'stream') . '</h1>';
	print '<p>' . __('Enable the Stream Plugin from Cacti\'s Plugin Management Interface to continue!', 'stream') . '</p>';
} else {
	print '<h1>' . __esc('Agent not Supported: \'%s\'', $agent, 'stream') . '</h1>';
	print '<p>' . __('This endpoint is designed for HTTP[S] Based Stream Data Sources.  Configure your Stream Provider from the HTTP[S] list below to point to this location and use the JSON output format.', 'stream') . '</p>';
	print '<p>' . __('When doing so, the Cacti Stream plugin will detect the Stream Data Type and then create Cacti Devices, Graphs, and Data Sources from these Streams.', 'stream') . '</p>';
}

print '<p>' . __('The following Stream Protocols are currently Supported:', 'stream') . '</p>';
print '<ul>';
print '<li>' . __('Telegraf MQTT', 'stream') . '</li>';
print '<li>' . __('Telegraf HTTP', 'stream') . '</li>';
print '<li>' . __('Collectd HTTP', 'stream') . '</li>';
print '<li>' . __('OpenTelemetry HTTP/JSON', 'stream') . '</li>';
print '<li>' . __('gNMI Gateway HTTP (Telegraf JSON)', 'stream') . '</li>';
print '</ul>';

print '<p>' . __('The following Stream Protocols are currently under Development:', 'stream') . '</p>';
print '<ul>';
print '<li>' . __('Collectd MQTT', 'stream') . '</li>';
print '<li>' . __('Statsd MQTT', 'stream') . '</li>';
print '<li>' . __('Statsd HTTP', 'stream') . '</li>';
print '</ul>';

print '<hr>';
print '<h3>' . COPYRIGHT_YEARS . '</h3>';
print '</body></html>';

/**
 * Sets the answer to a request, which is 500 until then.
 *
 * @param int $status The HTTP status.
 *
 * @return void
 */
function stream_http_status(int $status): void {
	http_response_code($status);

	if ($status === 503) {
		header('Retry-After: 60');
	}
}

/**
 * Logs that a receiver refused a request for its size.
 *
 * @param string $provider What the sender is.
 * @param array  $receiver The receiver.
 * @param string $host     The client address.
 *
 * @return void
 */
function stream_http_too_large(string $provider, array $receiver, string $host): void {
	if (stream_notify('stream_too_large', $receiver['id'])) {
		cacti_log(sprintf('WARNING: Rejected a %s stream from %s that is too large for Stream Receiver %d.  Send smaller batches, or raise PHP\'s memory_limit if it is small.', $provider, $host, $receiver['id']), false, 'STREAM');
	}
}

/**
 * Finds the enabled HTTP/HTTPS receiver of a provider on this Data Collector
 * and checks the request against its Authentication Method.  Ends the
 * request with 404 when there is no receiver and 401 when the API Key or
 * credentials are wrong or missing.
 *
 * @param string $provider The provider name.
 * @param string $host     The client address.
 *
 * @return array The receiver.
 */
function stream_http_accept(string $provider, string $host): array {
	global $config;

	$receiver = stream_http_receiver($provider, (int) $config['poller_id']);

	if (!cacti_sizeof($receiver)) {
		if (stream_notify('stream_no_receiver', $provider)) {
			cacti_log("WARNING: A $provider stream from $host arrived, but $provider has no enabled HTTP/HTTPS Stream Receiver on this Data Collector", false, 'STREAM');
		}

		stream_http_status(404);

		exit(0);
	}

	$problem = stream_receiver_auth_problem($receiver);

	if ($problem !== '' || !stream_http_request_authorized($receiver)) {
		if (stream_notify('stream_unauthorized', $receiver['id'])) {
			if ($problem !== '') {
				cacti_log("WARNING: Rejected a $provider stream from $host: Stream Receiver {$receiver['id']} accepts nothing.  $problem  Set it under Data Streams > Receivers and configure the sender to present it.", false, 'STREAM');
			} else {
				cacti_log("WARNING: Rejected a $provider stream from $host without valid credentials for Stream Receiver {$receiver['id']}", false, 'STREAM');
			}
		}

		if (stream_receiver_auth_method($receiver) == 'userpass') {
			header('WWW-Authenticate: Basic realm="Cacti Data Streams"');
		} else {
			header('WWW-Authenticate: Bearer');
		}

		stream_http_status(401);

		exit(0);
	}

	if (!stream_address_allowed($host, (string) ($receiver['allowed_networks'] ?? ''))) {
		if (stream_notify('stream_refused_network', $receiver['id'])) {
			cacti_log("WARNING: Rejected a $provider stream from $host, which is outside the Allowed Networks of Stream Receiver {$receiver['id']}", false, 'STREAM');
		}

		stream_http_status(403);

		exit(0);
	}

	return $receiver;
}

/**
 * Accepts a sender whose data can be for more than one receiver, before its
 * body tells which.  Ends the request as stream_http_accept() does when none
 * of them takes it.
 *
 * @param array  $senders The provider names, from stream_http_senders().
 * @param string $host    The client address.
 *
 * @return array The name of the provider whose receiver accepts the sender, and the receiver.
 */
function stream_http_accept_any(array $senders, string $host): array {
	global $config;

	$refused = '';

	foreach ($senders as $provider) {
		$receiver = stream_http_receiver($provider, (int) $config['poller_id']);

		if (!cacti_sizeof($receiver)) {
			continue;
		}

		if (stream_receiver_auth_problem($receiver) === '' && stream_http_request_authorized($receiver)
			&& stream_address_allowed($host, (string) ($receiver['allowed_networks'] ?? ''))) {
			return array($provider, $receiver);
		}

		$refused = $refused !== '' ? $refused : $provider;
	}

	$provider = $refused !== '' ? $refused : $senders[0];

	return array($provider, stream_http_accept($provider, $host));
}

/**
 * Ends a request whose data a receiver cannot take.
 *
 * @param int    $status   The HTTP status.
 * @param array  $receiver The receiver.
 * @param string $host     The client address.
 * @param string $reason   What is wrong and what to do, for the log.
 *
 * @return never
 */
function stream_http_reject(int $status, array $receiver, string $host, string $reason): void {
	if (stream_notify('stream_format', $receiver['id'])) {
		cacti_log(sprintf('WARNING: Stream Receiver %d stored nothing of a request from %s: %s', $receiver['id'], $host, $reason), false, 'STREAM');
	}

	stream_http_status($status);

	exit(0);
}

/**
 * Ends a request that is JSON from an agent this plugin does not know.
 *
 * @param string $agent The User-Agent header.
 * @param string $host  The client address.
 *
 * @return never
 */
function stream_http_unsupported(string $agent, string $host): void {
	// One key for the endpoint, so unauthenticated senders cannot add a settings row per address
	if (stream_notify('stream_unknown')) {
		$safe_agent = stream_log_safe($agent, 200);

		cacti_log("WARNING: The stream protocol detected but not supported.  Stream protocol is $safe_agent and the host is $host", false, 'STREAM');

		admin_email(__('Unsupported Stream Feed'), html_escape(__('WARNING: The stream protocol detected but not supported.  Stream protocol is %s and the host is %s', $safe_agent, $host, 'stream')));
	}

	stream_http_status(415);

	exit(0);
}

/**
 * Stores the body of an accepted request, or ends the request when it is
 * not in a format of its provider.
 *
 * @param string $provider telegraf, collectd or statsd.
 * @param string $body     The body.
 * @param bool   $json     Whether it is JSON.
 * @param bool   $lines    Whether it can be statsd lines.
 * @param array  $receiver The receiver.
 * @param string $host     The client address.
 *
 * @return int The HTTP status.
 */
function stream_http_store(string $provider, string $body, bool $json, bool $lines, array $receiver, string $host): int {
	if (!$json && $lines && $provider === 'statsd') {
		if (stream_statsd_http($body, $host, $receiver) === 0) {
			stream_http_reject(415, $receiver, $host, 'it holds no statsd line.');
		}

		return 204;
	}

	if (!$json) {
		if ($provider === 'collectd') {
			// Its write_http sends the Command (PUTVAL) format unless Format "JSON" is set
			if (strpos($body, 'PUTVAL') !== false) {
				process_collectd($body, $host, $receiver['id'], $receiver['provider_id']);

				return 400;
			}

			stream_http_reject(400, $receiver, $host, 'it is not JSON.  Set \'Format "JSON"\' in the write_http plugin of collectd.conf.');
		}

		stream_http_reject(415, $receiver, $host, $provider === 'telegraf' ? 'it is not JSON.  Set data_format = "json" in Telegraf\'s output.' : 'it holds no statsd line.');
	}

	stream_memory_reserve(stream_json_memory($body));

	$data = json_decode($body, true, 10, JSON_BIGINT_AS_STRING | JSON_INVALID_UTF8_SUBSTITUTE);

	if (!stream_http_metrics($provider, $data)) {
		stream_http_reject(400, $receiver, $host, "it is not the JSON format of $provider.");
	}

	if ($provider === 'telegraf') {
		process_telegraf($data, $host, $receiver['id'], $receiver['provider_id']);
	} else {
		process_collectd($data, $host, $receiver['id'], $receiver['provider_id']);
	}

	return 200;
}
