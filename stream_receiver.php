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

// A receiver started by hand as root drops to the Cacti account first, as the service does
require_once(__DIR__ . '/includes/privileges.php');
stream_service_drop_privileges(dirname(__DIR__, 2), '');

require('./include/cli_check.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/plugins/stream/setup.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');

stream_require_core_support('A Stream Receiver');

/* receivers, Devices and their data live on the main Cacti server */
stream_use_main_database();

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;

$debug     = false;
$force     = false;
$reload    = true;
$taskname  = '';
$client    = false;

$shortopts = 'VvHh';
$longopts = array(
	'stream-id:',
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
			// Exactly one positive whole number; '5abc', '1e3' or a repeated option are refused
			if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value)) {
				$stream_id = (int) $value;
			} else {
				print "FATAL: Option 'stream-id' must be one positive whole number" . PHP_EOL;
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

$receiver  = db_fetch_row_prepared('SELECT sr.*, sp.provider, sp.method
	FROM stream_receivers AS sr
	INNER JOIN stream_providers AS sp
	ON sp.id = sr.provider_id
	WHERE sr.id = ?
	AND sr.enabled = "on"
	AND sp.enabled = "on"
	AND poller_id = ?',
	array($stream_id, $config['poller_id']));

if (cacti_sizeof($receiver)) {
	// A receiver takes data only from senders that authenticated to its broker
	$problem = stream_receiver_auth_problem($receiver);

	if ($problem !== '') {
		cacti_log("ERROR: Stream Receiver child:$stream_id is not started.  $problem  Set it under Data Streams > Receivers.", false, 'STREAM');

		exit(1);
	}

	/**
	 * Register the master process
	 */
	$taskname = 'child:' . $receiver['id'];

	if (!$force && !register_process_start('stream', $taskname, $config['poller_id'], 315360000)) {
		debug('FATAL: Process already running.  Shutting down');
		exit(0);
	}

	cacti_log("WARNING: Stream Receiver child:$stream_id is starting up", false, 'STREAM');

	if ($receiver['method'] == 'udp') {
		start_udp_receiver($receiver);
	} elseif ($receiver['method'] == 'amqp') {
		if (!stream_amqp_available()) {
			cacti_log("ERROR: Stream Receiver child:$stream_id needs the php-amqplib/php-amqplib library.  See the Stream plugin README.", false, 'STREAM');
		} else {
			start_amqp_receiver($receiver);
		}
	} elseif ($receiver['method'] == 'mqtt') {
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
	global $config, $client, $reload, $taskname, $statsd_states, $statsd_receiver;

	$server    = $receiver['server'];
	$port      = $receiver['port'];
	$topic     = $receiver['topic'];
	$tls       = ($receiver['tls'] ?? '') == 'on';
	$poller_id = $config['poller_id'];

	// What the broker gets depends on the Authentication Method; None connects anonymously whatever is stored
	list($username, $password) = stream_mqtt_credentials($receiver);

	// TLS verifies the broker's name, so the name stays as configured
	if ($server == 'localhost' && !$tls) {
		$server = gethostbyname(gethostname());
	}

	debug("The Topic is /$topic");
	debug('Broker authentication configured: ' . ($username !== null ? 'yes' : 'no'));
	debug("The Server is: $server:$port" . ($tls ? ' over TLS' : ''));

	try {
		// Every receiver needs its own client id, a broker disconnects the older of two equal ids
		$client = new MqttClient($server, (int) $port, 'cacti-' . $poller_id . '-' . $receiver['id']);

		$connectionSettings = new ConnectionSettings;

		if ($tls) {
			$connectionSettings = $connectionSettings->setUseTls(true)->setTlsVerifyPeer(true)->setTlsVerifyPeerName(true);
		}

		// MQTT allows no password without a user name, and an anonymous broker gets no credentials at all
		if ($username !== null) {
			$connectionSettings = $connectionSettings->setUsername($username);

			if ($password !== null) {
				$connectionSettings = $connectionSettings->setPassword($password);
			}
		}

		debug('About to Connect');

		$client->connect($connectionSettings, true);

		if (is_object($client)) {
			debug('About to Subscribe');

			if (($receiver['provider'] ?? '') == 'statsd') {
				$statsd_states   = array();
				$statsd_receiver = $receiver;

				register_shutdown_function('stream_statsd_flush_due', true);

				// statsd values are aggregated here and stored every flush interval
				$client->registerLoopEventHandler(function ($client, $elapsed) {
					stream_statsd_flush_due(false);
				});
			}

			// The loop runs while no messages arrive, so a quiet but connected receiver still shows as running
			$client->registerLoopEventHandler(function ($client, $elapsed) use ($poller_id, $taskname) {
				static $last_beat = 0;

				if (time() - $last_beat >= 60) {
					heartbeat_process('stream', $taskname, $poller_id, getmypid());
					$last_beat = time();
				}
			});

			$handler = function(string $topic, string $message, bool $retained) use (&$receiver, $poller_id, $taskname) {
				global $reload, $statsd_states;

				if ($reload) {
					$fresh = db_fetch_row_prepared('SELECT sr.*, sp.provider
						FROM stream_receivers AS sr
						INNER JOIN stream_providers AS sp
						ON sp.id = sr.provider_id
						WHERE sr.id = ?',
						array($receiver['id']));

					// A receiver deleted meanwhile finds no row; keep running with the one already loaded
					if (cacti_sizeof($fresh)) {
						$receiver = $fresh;
					}

					$reload = false;
				}

				if (is_receiver_enabled($receiver['id'])) {
					/* the topic is <topic>/<host>/... for both Telegraf and collectd */
					$tdata = explode('/', $topic);
					$host  = $tdata[1] ?? '';

					debug(sprintf('%s, Received response on topic [%s]: from host %s', date('Y-m-d H:i:s'), $topic, $host));

					// A message the parser cannot handle, retained ones included, is skipped rather than stopping the receiver
					stream_receiver_guard((int) $receiver['id'], 'topic ' . $topic, function () use ($receiver, $topic, $message, $host) {
						global $statsd_states;

						if ($receiver['provider'] == 'telegraf') {
							return process_telegraf($message, $host, $receiver['id'], $receiver['provider_id']);
						} elseif ($receiver['provider'] == 'collectd') {
							return process_collectd_mqtt($topic, $message, $receiver['id'], $receiver['provider_id']);
						} elseif ($receiver['provider'] == 'statsd') {
							return stream_statsd_collect($statsd_states, $message, $host, '', time(), (int) $receiver['id']);
						}

						return stream_iot_dispatch($receiver, $topic, $message);
					});
				} else {
					debug('WARNING: Inbound Stream but Receiver or Plugin is Disabled');
				}
			};

			// A receiver topic can list several subscriptions, such as ESPHome's state and discovery topics
			foreach (stream_mqtt_topic_filters($topic) as $filter) {
				debug("Subscribing to $filter");

				$client->subscribe($filter, $handler);
			}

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
 * Stores the aggregated statsd values when the flush interval is over, or
 * always when $force is set.  The UDP and MQTT statsd receivers call it from
 * their loops, and on shutdown so the last interval is not lost.
 *
 * @param bool $force Flush even when the interval is not over.
 *
 * @return void
 *
 * @global array $statsd_states   Sender => aggregation state.
 * @global array $statsd_receiver The receiver.
 */
function stream_statsd_flush_due(bool $force) {
	global $statsd_states, $statsd_receiver, $statsd_next;

	if (!is_array($statsd_receiver) || !cacti_sizeof($statsd_receiver)) {
		return;
	}

	$interval = max(1, (int) ($statsd_receiver['flush_interval'] ?? 60));
	$now      = time();

	if ($statsd_next === null) {
		$statsd_next = $now + $interval;
	}

	if (!$force && $now < $statsd_next) {
		return;
	}

	if (!is_array($statsd_states)) {
		$statsd_states = array();
	}

	$stored = stream_statsd_flush_all($statsd_states, (int) $statsd_receiver['id'], (int) $statsd_receiver['provider_id'], $now);

	debug(sprintf('Flushed %d statsd values for %d senders', $stored, cacti_sizeof($statsd_states)));

	$statsd_next = $now + $interval;
}

/**
 * Listens for statsd datagrams on the receiver's address and port (8125 by
 * default), aggregates them per sender and stores them every flush interval.
 * A datagram's sender is its host tag, or the address it came from.
 *
 * @param array $receiver The stream_receivers row.
 *
 * @return void
 */
function start_udp_receiver($receiver) {
	global $config, $reload, $taskname, $statsd_states, $statsd_receiver;

	$bind = $receiver['server'] != '' ? $receiver['server'] : '0.0.0.0';
	$port = $receiver['port'] > 0 ? (int) $receiver['port'] : 8125;
	$url  = 'udp://' . (strpos($bind, ':') !== false ? '[' . $bind . ']' : $bind) . ':' . $port;

	$socket = @stream_socket_server($url, $errno, $errstr, STREAM_SERVER_BIND);

	if ($socket === false) {
		cacti_log(sprintf('ERROR: Stream Receiver %d could not listen on %s: %s', $receiver['id'], $url, $errstr), false, 'STREAM');

		return;
	}

	stream_set_blocking($socket, false);

	$statsd_states   = array();
	$statsd_receiver = $receiver;

	register_shutdown_function('stream_statsd_flush_due', true);

	debug("Listening on $url");

	$last_beat = 0;

	while (true) {
		if (function_exists('pcntl_signal_dispatch')) {
			pcntl_signal_dispatch();
		}

		if ($reload) {
			$fresh = db_fetch_row_prepared('SELECT sr.*, sp.provider, sp.method
				FROM stream_receivers AS sr
				INNER JOIN stream_providers AS sp
				ON sp.id = sr.provider_id
				WHERE sr.id = ?',
				array($receiver['id']));

			if (cacti_sizeof($fresh)) {
				$statsd_receiver = $fresh;
			}

			$reload = false;
		}

		$read   = array($socket);
		$write  = null;
		$except = null;

		if (@stream_select($read, $write, $except, 1, 0) > 0) {
			// Drain what is waiting, a bounded number at a time so flushes stay on time
			for ($i = 0; $i < 10000; $i++) {
				$data = @stream_socket_recvfrom($socket, 65535, 0, $peer);

				if ($data === false || $data === '') {
					break;
				}

				if (is_receiver_enabled($receiver['id'])) {
					$address = stream_statsd_peer_address((string) $peer);

					stream_receiver_guard((int) $receiver['id'], $address, function () use (&$statsd_states, $data, $address, $receiver) {
						return stream_statsd_collect($statsd_states, $data, $address, $address, time(), (int) $receiver['id']);
					});
				}
			}
		}

		stream_statsd_flush_due(false);

		if (time() - $last_beat >= 60) {
			heartbeat_process('stream', $taskname, $config['poller_id'], getmypid());

			$last_beat = time();
		}
	}
}

/**
 * Consumes an AMQP exchange.  The receiver's topic names the exchange, which
 * is declared as a durable topic exchange when it does not exist yet.  A
 * durable queue, cacti.stream.<poller>.<receiver>, bound with #, keeps
 * messages for up to 10 minutes while the receiver restarts.  Messages are
 * acknowledged once they are processed.
 *
 * @param array $receiver The stream_receivers row.
 *
 * @return void
 */
function start_amqp_receiver($receiver) {
	global $config, $reload, $taskname, $statsd_states, $statsd_receiver;

	$server   = $receiver['server'] != '' ? $receiver['server'] : 'localhost';
	$port     = $receiver['port'] > 0 ? (int) $receiver['port'] : 5672;
	$exchange = $receiver['topic'] != '' ? $receiver['topic'] : $receiver['provider'];
	$queue    = 'cacti.stream.' . $config['poller_id'] . '.' . $receiver['id'];

	if ($receiver['provider'] == 'statsd') {
		$statsd_states   = array();
		$statsd_receiver = $receiver;

		register_shutdown_function('stream_statsd_flush_due', true);
	}

	try {
		if (($receiver['tls'] ?? '') == 'on') {
			// The broker's certificate is verified against the system's trusted authorities
			$connection = new PhpAmqpLib\Connection\AMQPSSLConnection($server, $port, $receiver['username'], $receiver['password'], '/', array('verify_peer' => true, 'verify_peer_name' => true));
		} else {
			$connection = new PhpAmqpLib\Connection\AMQPStreamConnection($server, $port, $receiver['username'], $receiver['password']);
		}

		$channel    = $connection->channel();

		try {
			$channel->exchange_declare($exchange, 'topic', true);
		} catch (PhpAmqpLib\Exception\AMQPProtocolChannelException $e) {
			// A passive declare of a missing exchange closes the channel
			$channel = $connection->channel();
			$channel->exchange_declare($exchange, 'topic', false, true, false);
		}

		$channel->queue_declare($queue, false, true, false, false, false, new PhpAmqpLib\Wire\AMQPTable(array('x-message-ttl' => 600000)));
		$channel->queue_bind($queue, $exchange, '#');
		$channel->basic_qos(0, 200, false);

		debug("Consuming exchange $exchange on $server:$port through queue $queue");

		$consumer = 'cacti-' . $config['poller_id'] . '-' . $receiver['id'];

		$channel->basic_consume($queue, $consumer, false, false, false, false, function ($message) use (&$receiver, $channel, $consumer) {
			global $statsd_states;

			// A disabled receiver leaves its messages queued and stops consuming, rather than discarding them
			if (!is_receiver_enabled($receiver['id'])) {
				$message->nack(true);
				$channel->basic_cancel($consumer);

				return;
			}

			// A message the parser cannot handle is acknowledged and skipped, so it is not delivered again and again
			stream_receiver_guard((int) $receiver['id'], 'routing key ' . $message->getRoutingKey(), function () use ($receiver, $message, &$statsd_states) {
				return stream_amqp_dispatch($receiver, (string) $message->getBody(), (string) $message->getRoutingKey(), $statsd_states);
			});

			$message->ack();
		});

		$last_beat = 0;

		while ($channel->is_consuming()) {
			try {
				$channel->wait(null, false, 1.0);
			} catch (PhpAmqpLib\Exception\AMQPTimeoutException $e) {
				// Nothing arrived; fall through to housekeeping
			}

			if (function_exists('pcntl_signal_dispatch')) {
				pcntl_signal_dispatch();
			}

			if ($reload) {
				$fresh = db_fetch_row_prepared('SELECT sr.*, sp.provider, sp.method
					FROM stream_receivers AS sr
					INNER JOIN stream_providers AS sp
					ON sp.id = sr.provider_id
					WHERE sr.id = ?',
					array($receiver['id']));

				if (cacti_sizeof($fresh)) {
					$receiver = $fresh;

					if ($receiver['provider'] == 'statsd') {
						$statsd_receiver = $fresh;
					}
				}

				$reload = false;
			}

			stream_statsd_flush_due(false);

			if (time() - $last_beat >= 60) {
				heartbeat_process('stream', $taskname, $config['poller_id'], getmypid());

				$last_beat = time();
			}
		}

		$channel->close();
		$connection->close();
	} catch (Throwable $e) {
		cacti_log(sprintf('ERROR: Stream Receiver %d could not consume AMQP exchange %s on %s:%d: %s', $receiver['id'], $exchange, $server, $port, $e->getMessage()), false, 'STREAM');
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

