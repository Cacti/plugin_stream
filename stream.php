<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2024 The Cacti Group                                 |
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

include('./global.php');
include_once('./functions.php');

$raw_post = file_get_contents('php://input');
$json     = json_decode($raw_post, true);
$host     = get_client_addr();
$agent    = $_SERVER['HTTP_USER_AGENT'];

#cacti_log(json_encode($raw_post), false, 'STREAM');
#error_log($raw_post);
#cacti_log(json_encode($_SERVER));

$enabled = api_plugin_is_enabled('stream');

if (strpos($agent, 'Telegraf') !== false && $enabled) {
	process_telegraf($json, $host, 1, 1);
	exit(0);
}

if (strpos($agent, 'collectd') !== false && $enabled) {
	if (debounce_run_notification('stream_collectd_' . $host, 14410)) {
		$log_message[] = 'WARNING: The collectd stream protocol detected but not supported.';
		$email_message = __('WARNING: The collectd stream protocol detected but not supported.', 'stream');

		if (strpos($raw_post, 'PUTVAL') !== false) {
			$log_message[] = sprintf('WARNING: Detected collectd feed from host %s, but Format is set to Collectd.  Change \'Format "JSON"\' in your collectd.conf file and restart!', $host);
			$email_message .= __('  Detected collectd feed from host %s, but Format is set to Collectd.  Change \'Format "JSON"\' in your collectd.conf file and restart!', $host);
		}

		foreach($log_message as $message) {
			cacti_log($message, false, 'STREAM');
		}

		admin_email(__('Unsupported Stream Feed'), $email_message);
	}

	exit(0);
	//cacti_log('Received Agent:' . $agent);
	//cacti_log("Post: $raw_post");
	//cacti_log(json_encode($json, JSON_PRETTY_PRINT));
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
	print '<h1>' . __esc('Unknown Agent %s', $agent, 'stream') . '</h1>';
	print '<p>' . __('This endpoint is designed for HTTP[S] Based Stream Data Sources.  Configure your Stream Provider from the HTTP[S] list below to point to this location and use the JSON output format.', 'stream') . '</p>';
	print '<p>' . __('When doing so, the Cacti Stream plugin will detect the Stream Data Type and then create Cacti Devices, Graphs, and Data Sources from these Streams.', 'stream') . '</p>';
}

print '<p>' . __('The following Stream Protocols are currently Supported:', 'stream') . '</p>';
print '<ul>';
print '<li>' . __('Telegraf MQTT', 'stream') . '</li>';
print '<li>' . __('Telegraf HTTP', 'stream') . '</li>';
print '</ul>';

print '<p>' . __('The following Stream Protocols are currently under Development:', 'stream') . '</p>';
print '<ul>';
print '<li>' . __('Collectd MQTT', 'stream') . '</li>';
print '<li>' . __('Collectd HTTP', 'stream') . '</li>';
print '<li>' . __('Statsd MQTT', 'stream') . '</li>';
print '<li>' . __('Statsd HTTP', 'stream') . '</li>';
print '</ul>';



print '<hr>';
print '<h3>' . COPYRIGHT_YEARS . '</h3>';
print '</body></html>';

