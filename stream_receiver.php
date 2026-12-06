#!/usr/bin/env php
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

if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
} else {
	declare(ticks = 100);
}

ini_set('output_buffering', 'Off');
ini_set('max_runtime', '-1');
ini_set('memory_limit', '-1');

set_time_limit(0);
ini_set('max_execution_time', '-1');
ob_implicit_flush();

chdir(__DIR__ . '/../../');
require('./include/cli_check.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/plugins/stream/setup.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');

/* receivers, Devices and their data live on the main Cacti server */
stream_use_main_database();

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;
use Psr\Log\LogLevel;

$debug     = false;
$force     = false;
$reload    = true;
$taskname  = '';
$client    = false;

$shortopts = 'VvHh';
$longopts = array(
	'stream-id::',
	'debug',
	'force',
	'version',
	'help',
);

$options = getopt($shortopts, $longopts);

global $reload, $debug;

foreach($options as $arg => $value) {
	switch($arg) {
		case 'stream-id':
			if ($value > 0) {
				$stream_id = $value;
			} else {
				print "FATAL: Option 'stream-id' is not numeric" . PHP_EOL;
				exit(1);
			}

			break;
		case 'debug':
			$debug = true;

			break;
		case 'force':
			$force = true;

			break;
		case 'version':
			display_version();

			break;
		case 'help':
			display_help();

			break;
	}
}

if (empty($stream_id)) {
	print 'FATAL: You must provide a --stream-id' . PHP_EOL;
	exit(1);
}

/* install signal handlers for UNIX only */
if (function_exists('pcntl_signal')) {
	pcntl_signal(SIGTERM, 'sig_handler');
	pcntl_signal(SIGINT, 'sig_handler');
	pcntl_signal(SIGHUP, 'sig_handler');
}

$receiver  = db_fetch_row_prepared('SELECT sr.*, sp.provider
	FROM stream_receivers AS sr
	INNER JOIN stream_providers AS sp
	ON sp.id = sr.provider_id
	WHERE sr.id = ?
	AND sr.enabled = "on"
	AND sp.enabled = "on"
	AND poller_id = ?',
	array($stream_id, $config['poller_id']));

if (cacti_sizeof($receiver)) {
	/**
	 * Register the master process
	 */
	$taskname = 'child:' . $receiver['id'];

	if (!$force && !register_process_start('stream', $taskname, $config['poller_id'], 315360000)) {
		debug('FATAL: Process already running.  Shutting down');
		exit(0);
	}

	cacti_log("WARNING: Stream Receiver child:$stream_id is starting up", false, 'STREAM');

	// Telegraf MQTT Receiver
	if ($receiver['provider'] == 'telegraf' || $receiver['provider'] == 'collectd') {
		if (!stream_mqtt_available()) {
			cacti_log("ERROR: Stream Receiver child:$stream_id needs the php-mqtt/client library, which Cacti 1.2.32 and later include.  See the Stream plugin README.", false, 'STREAM');
		} else {
			start_mqtt_receiver($receiver);
		}
	}

	unregister_process('stream', $taskname, $config['poller_id'], getmypid());
} else {
	print "FATAL: Stream ID $stream_id either does not exist or is associated with another poller" . PHP_EOL;
	exit(1);
}

exit(0);

/**
 * Connects to the configured MQTT broker for a Telegraf/Collectd stream
 * receiver, subscribes to its topic, and processes each inbound message
 * via process_telegraf()/process_collectd() (when the receiver/provider
 * are enabled), periodically sending a heartbeat and reloading the
 * receiver's row on SIGHUP. Runs the client's blocking event loop until
 * the process is interrupted. Called from this script's main flow when
 * the resolved receiver's provider is 'telegraf' or 'collectd'.
 *
 * @param array $receiver The stream_receivers row (joined with its
 *                        provider's name) describing the MQTT broker
 *                        connection and topic to subscribe to.
 *
 * @return void
 *
 * @global array  $config   Cacti global configuration array; used for the
 *                          current poller_id.
 * @global object $client   Set to the connected MqttClient instance, so
 *                          sig_handler() can interrupt it on shutdown.
 * @global bool   $reload   Whether the receiver's row should be re-read
 *                          from the database on the next message (set by
 *                          sig_handler() on SIGHUP); cleared after
 *                          reloading.
 * @global string $taskname This receiver's process-registration task
 *                          name, used for heartbeat_process() calls.
 */
function start_mqtt_receiver($receiver) {
	global $config, $client, $reload, $taskname;

	$server    = $receiver['server'];
	$port      = $receiver['port'];
	$username  = $receiver['username'];
	$password  = $receiver['password'];
	$topic     = $receiver['topic'];
	$poller_id = $config['poller_id'];

	if ($server == 'localhost') {
		$server = gethostbyname(gethostname());
	}

	debug("The Topic is /$topic");
	debug('Broker authentication configured: ' . ($username !== '' ? 'yes' : 'no'));
	debug("The Server is: $server:$port");

	try {
		// Every receiver needs its own client id, a broker disconnects the older of two equal ids
		$client = new MqttClient($server, $port, 'cacti-' . $poller_id . '-' . $receiver['id']);

		$connectionSettings = (new ConnectionSettings)->setUsername($username)->setPassword($password);

		debug('About to Connect');

		$client->connect($connectionSettings, true);

		if (is_object($client)) {
			debug('About to Subscribe');

			$client->subscribe($topic . '/#', function(string $topic, string $message, bool $retained) use (&$receiver, $poller_id, $taskname) {
				global $reload;

				static $last_update = false;

				if ($reload) {
					$receiver = db_fetch_row_prepared('SELECT sr.*, sp.provider
						FROM stream_receivers AS sr
						INNER JOIN stream_providers AS sp
						ON sp.id = sr.provider_id
						WHERE sr.id = ?',
						array($receiver['id']));

					$reload = false;
				}

				if (is_receiver_enabled($receiver['id'])) {
					/* the topic is <topic>/<host>/... for both Telegraf and collectd */
					$tdata = explode('/', $topic);
					$host  = $tdata[1] ?? '';

					debug(sprintf('%s, Received response on topic [%s]: from host %s', date('Y-m-d H:i:s'), $topic, $host));

					if ($receiver['provider'] == 'telegraf') {
						process_telegraf($message, $host, $receiver['id'], $receiver['provider_id']);
					} elseif ($receiver['provider'] == 'collectd') {
						process_collectd_mqtt($topic, $message, $receiver['id'], $receiver['provider_id']);
					}
				} else {
					debug('WARNING: Inbound Stream but Receiver or Plugin is Disabled');
				}

				$end = time();

				if ($last_update == false || $end - $last_update > 60) {
					heartbeat_process('stream', $taskname, $poller_id, getmypid());
					$last_update = $end;
				}
			});

			debug('Entering Loop');
			$client->loop(true);

			debug('About to disconnect');
			$client->disconnect();
		}
	} catch (MqttClientException $e) {
		printf('Unable to subscribe to the topic due to %s' . PHP_EOL, $e);
	}
}

/**
 * Writes $string to standard output when this script was invoked with
 * the '--debug' option. Called throughout this script and
 * start_mqtt_receiver() to trace progress.
 *
 * @param string $string The message to print when debugging is enabled.
 *
 * @return void
 *
 * @global bool $debug Whether debug output is enabled, set from this
 *                      script's own CLI argument parsing.
 */
function debug($string) {
	global $debug;

	if ($debug) {
		print trim($string) . PHP_EOL;
	}
}

/**
 * sig_handler - provides a generic means to catch exceptions to the Cacti log.
 *
 * Handles SIGHUP by requesting a receiver-config reload (and re-reading
 * any settings this receiver watches for changes), and SIGTERM/SIGINT by
 * interrupting the MQTT client and unregistering this process before
 * exiting. Registered as the handler for SIGTERM/SIGINT/SIGHUP via
 * pcntl_signal() near the top of this script.
 *
 * @param int $signo The signal that was thrown by the interface.
 *
 * @return void
 *
 * @global string $taskname               This receiver's process-
 *                                        registration task name, used to
 *                                        unregister the process on
 *                                        shutdown.
 * @global object $client                 The connected MqttClient
 *                                        instance to interrupt on
 *                                        shutdown, if any.
 * @global bool   $force                  Whether this script was run
 *                                        with '--force' (skips process
 *                                        registration/unregistration).
 * @global array  $config                 Cacti global configuration
 *                                        array; used for the current
 *                                        poller_id.
 * @global bool   $reload                 Set to true on SIGHUP to signal
 *                                        start_mqtt_receiver() to reload
 *                                        the receiver's row.
 * @global array  $stream_sighup_settings Settings to re-read on SIGHUP.
 */
function sig_handler($signo) {
	global $taskname, $client, $force, $config, $reload, $stream_sighup_settings;

	switch ($signo) {
		case SIGHUP:
			cacti_log('NOTE: Stream Receiver received request to reload is running configuration.', false, 'STREAM');

			$reload = true;

			if (cacti_sizeof($stream_sighup_settings)) {
				foreach($stream_sighup_settings as $setting) {
					$rsetting = read_config_option($setting, true);
				}
			}

			break;
		case SIGTERM:
		case SIGINT:
			cacti_log("WARNING: Stream Receiver $taskname is shutting down by signal!", false, 'STREAM');

			if (is_object($client)) {
				cacti_log('Interrupting Client');
				$client->interrupt();
			}

			if (!$force) {
				unregister_process('stream', $taskname, $config['poller_id'], getmypid());
			}

			exit(1);
			break;
		default:
			/* ignore all other signals */
	}
}

/**
 * display_version - displays version information
 *
 * Called from this script's own CLI argument parsing when '--version'
 * is passed, and from display_help() before printing usage text.
 *
 * @return void
 */
function display_version() {
	$version = get_cacti_cli_version();
	print "Cacti Stream Receiver Daemon, Version $version, " . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * display_help - displays help information
 *
 * Called from this script's own CLI argument parsing when '--help' is
 * passed.
 *
 * @return void
 */
function display_help() {
	display_version();

	print PHP_EOL . 'usage: stream_receiver.php --stream-id=ID [--debug]' . PHP_EOL . PHP_EOL;

	print 'Cacti Daemon that Receives Stream Data for Monitoring.' . PHP_EOL . PHP_EOL;

	print 'Options:' . PHP_EOL;
	print '    --stream-id=ID    The stream-id to connect to.' . PHP_EOL;
	print '    --debug           Provide some debug output during collection.' . PHP_EOL . PHP_EOL;
}

