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

declare(strict_types=1);

pcntl_async_signals(true);

chdir('../../../');
require_once('./include/cli_check.php');
require_once('./plugins/stream/includes/functions.php');

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;
use Psr\Log\LogLevel;

// Connection details come from the environment, so no credentials live in this file
$server    = getenv('STREAM_MQTT_SERVER') ?: 'localhost';
$port      = (int) (getenv('STREAM_MQTT_PORT') ?: 1883);
$id        = 'streams';
$username  = getenv('STREAM_MQTT_USERNAME') ?: null;
$password  = getenv('STREAM_MQTT_PASSWORD') ?: null;
$subtopic  = getenv('STREAM_MQTT_TOPIC') ?: 'telegraf';
$debug     = true;

try {
	$client = new MqttClient($server, $port, 'cacti');

	pcntl_signal(SIGINT, function (int $signal, $info) use ($client) {
		$client->interrupt();
	});

	$connectionSettings = (new ConnectionSettings)->setUsername($username)->setPassword($password);

	debug("About to Connect");
	$client->connect($connectionSettings, true);

	if (is_object($client)) {
		debug("About to Subscribe");

		$client->subscribe($subtopic . '/#', function(string $topic, string $message, bool $retained) use ($client) {
			if (api_plugin_is_enabled('stream')) {
				$json = array();

				/* get the host from the topic */
				$tdata = explode('/', $topic);

				$host  = $tdata[1];
				$json = json_decode($message, true);

				printf("Received response on topic [%s]: from host %s\n", $topic, $host);

				$metrics = process_telegraf($json, $host);
			}
		});

		debug("Entering Loop");
		$client->loop(true);

		debug("About to disconnect");
		$client->disconnect();
	}
} catch (MqttClientException $e) {
	printf("Unable to subscribe to the topic due to %s\n", $e);
}

/**
 * Prints a trimmed debug message to standard output. Example
 * illustrating how a standalone Stream MQTT receiver script might log
 * progress; called throughout this example script.
 *
 * @param string $string The message to print.
 *
 * @return void
 */
function debug($string) {
	print trim($string) . PHP_EOL;
}

