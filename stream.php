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

require('./global.php');
require_once('./includes/functions.php');

// Without core Stream Device support nothing can be stored
if (cacti_sizeof(stream_core_missing())) {
	http_response_code(503);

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
		http_response_code(404);

		exit(0);
	}

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		exit(0);
	}

	// Gateway data, in Telegraf JSON, is stored through the gNMI Gateway HTTP/HTTPS receiver and its Allowed Networks
	$receiver = stream_http_receiver('openconfig_gnmi', (int) $config['poller_id']);

	if (!cacti_sizeof($receiver)) {
		if (stream_notify('stream_no_receiver', 'openconfig_gnmi')) {
			cacti_log("WARNING: A gNMI Gateway at $host connected, but the gNMI Gateway provider has no enabled HTTP/HTTPS Stream Receiver on this Data Collector", false, 'STREAM');
		}

		http_response_code(404);
		print json_encode(array('error' => 'no enabled gNMI Gateway HTTP/HTTPS receiver'));

		exit(0);
	}

	$api_key_id = stream_gnmi_authorize($receiver, stream_request_bearer_token());

	if ($api_key_id === null) {
		if (stream_notify('stream_unauthorized', $receiver['id'])) {
			cacti_log("WARNING: Rejected a gNMI Gateway at $host without a valid API Key", false, 'STREAM');
		}

		header('WWW-Authenticate: Bearer');
		http_response_code(401);

		exit(0);
	}

	if (!stream_address_allowed($host, (string) ($receiver['allowed_networks'] ?? ''))) {
		http_response_code(403);

		exit(0);
	}

	$limit = $gnmi_op == 'metrics' ? STREAM_GNMI_MAX_METRICS_BYTES : STREAM_GNMI_MAX_CONTROL_BYTES;
	$body  = file_get_contents('php://input', false, null, 0, $limit + 1);

	if ($body === false || strlen($body) > $limit) {
		http_response_code(413);
		print json_encode(array('error' => 'request too large'));

		exit(0);
	}

	list($status, $response) = stream_gnmi_handle($gnmi_op, $receiver, $api_key_id, (string) ($_SERVER['HTTP_X_GNMI_GATEWAY'] ?? ''), $body, $host);

	http_response_code($status);
	print json_encode($response);

	exit(0);
}

// Exporters can append /v1/metrics or set the complete metrics endpoint explicitly.
if (($_SERVER['PATH_INFO'] ?? '') === '/v1/metrics' || get_nfilter_request_var('provider') === 'otlp') {
	if (!$enabled) {
		http_response_code(404);

		exit(0);
	}

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
		header('Allow: POST');
		http_response_code(405);

		exit(0);
	}

	$receiver = stream_http_accept('otlp', $host);
	require_once(__DIR__ . '/includes/otlp.php');

	$media    = trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]);
	$encoding = strtolower(trim($_SERVER['HTTP_CONTENT_ENCODING'] ?? 'identity'));

	header('Content-Type: application/json');

	if (strcasecmp($media, 'application/json') !== 0) {
		stream_otlp_record($receiver['id'], 415);
		http_response_code(415);
		print json_encode(array('code' => 3, 'message' => 'Expected OTLP JSON'));

		exit(0);
	}

	$body = file_get_contents('php://input', false, null, 0, STREAM_OTLP_MAX_BYTES + 1);

	if ($body === false) {
		stream_otlp_record($receiver['id'], 400);
		http_response_code(400);
		print json_encode(array('code' => 3, 'message' => 'Cannot read OTLP request'));

		exit(0);
	}

	$result = stream_otlp_body($body, $encoding);

	if ($result[0] === 200) {
		$result = stream_otlp_http($result[1], $receiver);
	}

	list($status, $response) = $result;
	stream_otlp_record($receiver['id'], $status, $result[2] ?? array());

	http_response_code($status);
	print json_encode($response);

	exit(0);
}

$raw_post = file_get_contents('php://input');

// collectd's write_http sends its Command (PUTVAL) format unless Format "JSON" is set
if ($enabled && stripos($agent, 'collectd') !== false && !is_json($raw_post)) {
	$receiver = stream_http_accept('collectd', $host);

	process_collectd($raw_post, $host, $receiver['id'], $receiver['provider_id']);

	http_response_code(400);

	exit(0);
}

// statsd lines, from any agent; ?provider=statsd also selects it
if ($enabled && !is_json($raw_post) && (($_GET['provider'] ?? '') === 'statsd' || stream_statsd_detect($raw_post))) {
	$receiver = stream_http_accept('statsd', $host);

	stream_statsd_http($raw_post, $host, $receiver);

	http_response_code(204);

	exit(0);
}

if (is_json($raw_post)) {
	if (stripos($agent, 'Telegraf') !== false && $enabled) {
		$provider = 'telegraf';
	} elseif (stripos($agent, 'collectd') !== false && $enabled) {
		$provider = 'collectd';
	} else {
		$provider = '';
	}

	if ($provider !== '') {
		$receiver = stream_http_accept($provider, $host);

		if ($provider == 'telegraf') {
			process_telegraf($raw_post, $host, $receiver['id'], $receiver['provider_id']);
		} else {
			process_collectd($raw_post, $host, $receiver['id'], $receiver['provider_id']);
		}

		exit(0);
	} else {
		// One key for the endpoint, so unauthenticated senders cannot add a settings row per address
		if (stream_notify('stream_unknown')) {
			$safe_agent = stream_log_safe($agent, 200);

			$log_message[] = "WARNING: The stream protocol detected but not supported.  Stream protocol is $safe_agent and the host is $host";
			$email_message = html_escape(__('WARNING: The stream protocol detected but not supported.  Stream protocol is %s and the host is %s', $safe_agent, $host, 'stream'));

			foreach($log_message as $message) {
				cacti_log($message, false, 'STREAM');
			}

			admin_email(__('Unsupported Stream Feed'), $email_message);
		}

		exit(0);
	}
}

// Present the user a simple panel.
//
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

		http_response_code(404);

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

		http_response_code(401);

		exit(0);
	}

	if (!stream_address_allowed($host, (string) ($receiver['allowed_networks'] ?? ''))) {
		if (stream_notify('stream_refused_network', $receiver['id'])) {
			cacti_log("WARNING: Rejected a $provider stream from $host, which is outside the Allowed Networks of Stream Receiver {$receiver['id']}", false, 'STREAM');
		}

		http_response_code(403);

		exit(0);
	}

	return $receiver;
}
