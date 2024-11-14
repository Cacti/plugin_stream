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
} elseif (strpos($agent, 'collectd') !== false && $enabled) {
	if (strpos($raw_post, 'PUTVAL') !== false) {
		cacti_log(sprintf('Detected collectd feed from host %s, but Format is set to Collectd.  Change \'Format "JSON"\' in your collectd.conf file and restart!', $host), false, 'STREAM');
	} else {
		cacti_log('Collectd Not Supported Yet');
	}

	//cacti_log('Received Agent:' . $agent);
	//cacti_log("Post: $raw_post");
	//cacti_log(json_encode($json, JSON_PRETTY_PRINT));
} else {
	print '<html><body><h1>' . __('Cacti Stream Receiver', 'stream') . '</h1>';
	print '<hr>';

	if (!$enabled) {
		print '<h1>' . __esc('Stream Plugin is Not Enabled') . '</h1>';
		print '<p>' . __('Enable the Stream Plugin from Cacti\'s Plugin Management Interface to continue!') . '</p>';
	} else {
		print '<h1>' . __esc('Unknown Agent %s', $agent) . '</h1>';
		print '<p>' . __('This endpoint is designed for Stream Data Sources.  Configure your stream provider to point to this location and use the JSON output format.', 'stream') . '</p>';
		print '<p>' . __('When doing so, the Cacti Stream plugin can detect the data type and then create Data Sources and Graphs that utilize the Stream Data Input method.', 'stream') . '</p>';
	}

	print '<hr>';
	print '<h3>' . COPYRIGHT_YEARS . '</h3>';
	print '</body></html>';
}

