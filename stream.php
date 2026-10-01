<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2025 The Cacti Group                                 |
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

$raw_post = file_get_contents('php://input');
$enabled  = api_plugin_is_enabled('stream');
$host     = get_client_addr();
$agent    = $_SERVER['HTTP_USER_AGENT'];

static $telegraph_receiver_id = null;
static $collectd_receiver_id  = null;

//cacti_log("We got some data:" . $raw_post);
//cacti_log("The agent is $agent from host $host");

if (is_json($raw_post)) {
	if (strpos($agent, 'Telegraf') !== false && $enabled) {
		if ($telegraph_receiver_id == null) {
			$telegraph_receiver_id = db_fetch_cell_prepared('SELECT sr.*
				FROM stream_receivers AS sr
				INNER JOIN stream_providers AS sp
				ON sp.id = sr.provider_id
				WHERE method = "http"
				AND poller_id = ?',
				array($config['poller_id']));
		}

		process_telegraf($raw_post, $host, $telegraph_receiver_id, 1);

		exit(0);
	} elseif (strpos($agent, 'collectd') !== false && $enabled) {
		if ($collectd_receiver_id == null) {
			$collectd_receiver_id = db_fetch_cell_prepared('SELECT sr.*
				FROM stream_receivers AS sr
				INNER JOIN stream_providers AS sp
				ON sp.id = sr.provider_id
				WHERE method = "http"
				AND poller_id = ?',
				array($config['poller_id']));
		}

		process_collectd($raw_post, $host, $collectd_receiver_id, 3);

		exit(0);
	} else {
		if (debounce_run_notification('stream_unknown_' . $host, 14410)) {
			$log_message[] = "WARNING: The stream protocol detected but not supported.  Stream protocol is $agent and the host is $host";
			$email_message = __("WARNING: The stream protocol detected but not supported.  Stream protocol is $agent and the host is $host", 'stream');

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

