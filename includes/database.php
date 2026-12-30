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

require_once(__DIR__ . '/sql.php');

/*
 * The version of the schema this file creates, which must equal the version
 * in INFO.  plugin_stream_check_upgrade() only upgrades when it does, so a
 * request still running the previous version's schema code from PHP's
 * opcode cache cannot record the new version as upgraded.
 */
const STREAM_DATABASE_VERSION = '1.10';

/**
 * Returns a copy of a table definition with its array primary key
 * normalized to the backtick-joined scalar form that
 * api_plugin_db_table_create() expects. That API concatenates
 * $data['primary'] straight into the CREATE statement, so an array renders
 * as PRIMARY KEY (`Array`) and the table is never created; the array form
 * is retained in the definitions themselves for a future db_update_table()
 * based upgrade refresh, which requires it.
 *
 * @param array $data The table definition (array primary).
 *
 * @return array The definition with a scalar primary key.
 */
function stream_create_definition($data) {
	if (isset($data['primary']) && is_array($data['primary'])) {
		$data['primary'] = implode('`,`', $data['primary']);
	}

	return $data;
}

/**
 * Widens a varchar column of an existing table, which
 * api_plugin_db_table_create() leaves as it was created, to a longer
 * varchar or to text.
 *
 * @param string $table      The table.
 * @param string $column     The column.
 * @param int    $length     The length it needs.
 * @param string $definition The column definition to give it.
 *
 * @return void
 */
function stream_widen_column(string $table, string $column, int $length, string $definition): void {
	// Identifiers cannot be bound, so only plain ones reach the ALTER TABLE
	if (!preg_match('/^[a-z0-9_]+$/i', $table) || !preg_match('/^[a-z0-9_]+$/i', $column)
		|| !preg_match('/^(varchar\(\d+\)( NOT NULL)?( DEFAULT \'[^\'\\\\]*\')?|text( NOT NULL)?)$/i', $definition)) {
		cacti_log(sprintf('ERROR: Refusing to widen %s.%s with an invalid definition', $table, $column), false, 'STREAM');

		return;
	}

	$current = (int) db_fetch_cell_prepared('SELECT CHARACTER_MAXIMUM_LENGTH
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND COLUMN_NAME = ?',
		array($table, $column));

	if ($current > 0 && $current < $length) {
		db_execute("ALTER TABLE `$table` MODIFY `$column` $definition");
	}
}

/**
 * Creates/upgrades this plugin's database tables (stream_providers,
 * stream_receivers, stream_metrics_last, stream_hosts,
 * stream_template_associations, stream_classes_detected, etc.). Called
 * from plugin_stream_install() during installation and
 * plugin_stream_check_upgrade() during upgrades.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used throughout
 *                        table creation.
 */
function stream_setup_table() {
	global $config;

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'hash', 'type' => 'varchar(32)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'provider', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'method', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'system', 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'feeds', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_unmanaged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'data_sources', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = ['id'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Contains the installed Stream Provider plugins';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_providers', stream_create_definition($data));

	// zigbee2mqtt is longer than the 10 characters provider names used to have
	stream_widen_column('stream_providers', 'provider', 20, "varchar(20) NOT NULL DEFAULT ''");

	/**
	 * Built-in providers.  Upsert them so an upgrade corrects their definition
	 * without resetting whether the administrator enabled them. An older
	 * install may have left a reserved id free for a custom provider.
	 * Only refresh a matching hash or a row already marked as built-in.
	 */
	$providers = array(
		array(1, '10156244133bc569b234836a89cdc263', 'Telegraf HTTP/HTTPS', 'telegraf', 'http'),
		array(2, '8fb06e40fe5883dfebcd1eee5ce1c223', 'Telegraf MQTT',       'telegraf', 'mqtt'),
		array(3, '3d6058265c64c2fd826acc4275e185c8', 'Collectd HTTP/HTTPS', 'collectd', 'http'),
		array(4, 'da5df90d17b5f9a0d89c731b9b11b09c', 'Collectd MQTT',       'collectd', 'mqtt'),
	);

	foreach ($providers as $provider) {
		db_execute_prepared('INSERT INTO stream_providers
			(id, hash, name, provider, method, `system`)
			VALUES (?, ?, ?, ?, ?, 1)
			ON DUPLICATE KEY UPDATE
				hash = IF(`system` = 1, VALUES(hash), hash),
				name = IF(hash = VALUES(hash), VALUES(name), name),
				provider = IF(hash = VALUES(hash), VALUES(provider), provider),
				method = IF(hash = VALUES(hash), VALUES(method), method),
				`system` = IF(hash = VALUES(hash), VALUES(`system`), `system`)',
			$provider);
	}

	/*
	 * Providers added later are found by their hash, since an administrator
	 * may already have used the next ids.
	 */
	$providers = array(
		array(md5('plugin_stream:provider:statsd_udp'),  'StatsD UDP',        'statsd', 'udp'),
		array(md5('plugin_stream:provider:statsd_http'), 'StatsD HTTP/HTTPS', 'statsd', 'http'),
		array(md5('plugin_stream:provider:statsd_mqtt'), 'StatsD MQTT',       'statsd', 'mqtt'),
		array(md5('plugin_stream:provider:telegraf_amqp'), 'Telegraf AMQP',   'telegraf', 'amqp'),
		array(md5('plugin_stream:provider:collectd_amqp'), 'Collectd AMQP',   'collectd', 'amqp'),
		array(md5('plugin_stream:provider:statsd_amqp'),   'StatsD AMQP',     'statsd',   'amqp'),
		array(md5('plugin_stream:provider:tasmota_mqtt'),     'Tasmota MQTT',     'tasmota',     'mqtt'),
		array(md5('plugin_stream:provider:shelly_mqtt'),      'Shelly MQTT',      'shelly',      'mqtt'),
		array(md5('plugin_stream:provider:zigbee2mqtt_mqtt'), 'Zigbee2MQTT MQTT', 'zigbee2mqtt', 'mqtt'),
		array(md5('plugin_stream:provider:esphome_mqtt'),     'ESPHome MQTT',     'esphome',     'mqtt'),
		array(md5('plugin_stream:provider:sparkplug_mqtt'),   'Sparkplug B MQTT', 'sparkplug',   'mqtt'),
		array(md5('plugin_stream:provider:otlp_http'),   'OpenTelemetry HTTP/HTTPS', 'otlp', 'http'),
		// gNMI Gateways post Telegraf JSON under a provider of their own, named for the catalogue that describes their classes
		array(md5('plugin_stream:provider:openconfig_gnmi_http'), 'gNMI Gateway HTTP/HTTPS', 'openconfig_gnmi', 'http'),
	);

	foreach ($providers as $provider) {
		$id = db_fetch_cell_prepared('SELECT id FROM stream_providers WHERE hash = ?', array($provider[0]));

		if ($id) {
			db_execute_prepared('UPDATE stream_providers
				SET name = ?, provider = ?, method = ?, `system` = 1
				WHERE id = ?',
				array($provider[1], $provider[2], $provider[3], $id));
		} else {
			db_execute_prepared('INSERT INTO stream_providers
				(hash, name, provider, method, `system`)
				VALUES (?, ?, ?, ?, 1)',
				$provider);
		}
	}

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'server', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'port', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'auth_method', 'type' => 'varchar(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'username', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'password', 'type' => 'varchar(128)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'topic', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'token', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'store_rates', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'allowed_hosts', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'otlp_last_batch', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'allowed_networks', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_unmanaged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'templates', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graphs', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'data_sources', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = ['id'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Contains the installed Stream Provider plugins';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_receivers', stream_create_definition($data));

	// Optional bearer token that HTTP/HTTPS providers must present
	if (!db_column_exists('stream_receivers', 'token')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'token', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '', 'after' => 'topic'));
	}

	// The API Key also holds MQTT broker tokens, and JWTs are often longer than 128 characters
	stream_widen_column('stream_receivers', 'token', 1024, "varchar(1024) NOT NULL DEFAULT ''");

	// Whether a collectd receiver gets rates (collectd StoreRates true) instead of raw counters
	if (!db_column_exists('stream_receivers', 'store_rates')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'store_rates', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'token'));

		// collectd's MQTT plugin sends rates by default
		db_execute("UPDATE stream_receivers
			SET store_rates = 'on'
			WHERE provider_id = 4");
	}

	// How often a statsd receiver ends an aggregation interval, in seconds
	if (!db_column_exists('stream_receivers', 'flush_interval')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'flush_interval', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '60', 'after' => 'store_rates'));
	}

	// Whether an MQTT or AMQP receiver connects to its broker over TLS, verifying the broker's certificate
	if (!db_column_exists('stream_receivers', 'tls')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'tls', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'flush_interval'));
	}

	/*
	 * How senders authenticate: none, token (an API Key) or userpass.  Empty
	 * keeps the transport's default, which is what receivers saved before
	 * 1.2 used (see stream_receiver_auth_method()).
	 */
	if (!db_column_exists('stream_receivers', 'auth_method')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'auth_method', 'type' => 'varchar(16)', 'NULL' => false, 'default' => '', 'after' => 'port'));
	}

	// The Device names and sender networks a receiver's key or broker login is trusted for; empty allows all
	if (!db_column_exists('stream_receivers', 'allowed_hosts')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'allowed_hosts', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '', 'after' => 'tls'));
	}

	if (!db_column_exists('stream_receivers', 'otlp_last_batch')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'otlp_last_batch', 'type' => 'varchar(255)', 'NULL' => false, 'default' => ''));
	}

	if (!db_column_exists('stream_receivers', 'allowed_networks')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'allowed_networks', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '', 'after' => 'allowed_hosts'));
	}

	// The Data Streams > API Keys key whose hash the receiver's token holds; 0 for a key entered on the receiver
	if (!db_column_exists('stream_receivers', 'api_key_id')) {
		api_plugin_db_add_column('stream', 'stream_receivers', array('name' => 'api_key_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0', 'after' => 'token'));
	}

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'prefix', 'type' => 'varchar(16)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'hash', 'type' => 'varchar(128)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'created_by', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'refreshed', 'type' => 'timestamp', 'NULL' => true, 'default' => null);
	$data['primary'] = ['id'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'API Keys of HTTP/HTTPS Stream Receivers; only their hashes are kept';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_api_keys', stream_create_definition($data));

	// An HTTP/HTTPS password is kept as its 71 character hash
	stream_widen_column('stream_receivers', 'password', 128, "varchar(128) NOT NULL DEFAULT ''");

	// HTTP/HTTPS API Keys and passwords are only checked, so only their hashes are kept (stream_secret_hash())
	db_execute("UPDATE stream_receivers AS sr
		INNER JOIN stream_providers AS sp
		ON sp.id = sr.provider_id
		SET sr.token = IF(sr.token != '' AND sr.token NOT REGEXP '^sha256:[0-9a-f]{64}$', CONCAT('sha256:', SHA2(sr.token, 256)), sr.token),
		sr.password = IF(sr.password != '' AND sr.password NOT REGEXP '^sha256:[0-9a-f]{64}$', CONCAT('sha256:', SHA2(sr.password, 256)), sr.password)
		WHERE sp.method = 'http'");

	/**
	 * Earlier versions inserted the built-in receivers again on every upgrade
	 * and misspelled their names.  Correct the names and topic, then keep only
	 * the oldest copy of each built-in receiver.
	 */
	db_execute("UPDATE stream_receivers
		SET name = REPLACE(name, 'Telegraph', 'Telegraf')
		WHERE provider_id IN (1, 2)
		AND name LIKE 'Telegraph %'");

	db_execute("UPDATE stream_receivers
		SET topic = 'collectd'
		WHERE provider_id = 4
		AND topic = 'telegraf'");

	db_execute("DELETE sr
		FROM stream_receivers AS sr
		INNER JOIN stream_receivers AS keep
		ON keep.provider_id = sr.provider_id
		AND keep.name = sr.name
		AND keep.poller_id = sr.poller_id
		AND keep.id < sr.id
		WHERE sr.provider_id IN (1, 2, 3, 4)
		AND sr.poller_id = 1
		AND sr.name IN ('Telegraf HTTP/HTTPS', 'Telegraf MQTT (Localhost)', 'Collectd HTTP/HTTPS (Localhost)', 'Collectd MQTT (Localhost)')");

	/**
	 * Built-in receivers, inserted only when missing.  They start disabled and
	 * without credentials: an HTTP/HTTPS receiver needs a Bearer Token and an
	 * MQTT or AMQP receiver broker credentials before it accepts data (see
	 * stream_receiver_auth_problem()).
	 */
	$receivers = array(
		array(1, 1, 1, 'Telegraf HTTP/HTTPS',             '', '',          0,    '', '', '',         ''),
		array(2, 1, 2, 'Telegraf MQTT (Localhost)',       '', 'localhost', 1883, '', '', 'telegraf', ''),
		array(3, 1, 3, 'Collectd HTTP/HTTPS (Localhost)', '', '',          0,    '', '', '',         ''),
		array(4, 1, 4, 'Collectd MQTT (Localhost)',       '', 'localhost', 1883, '', '', 'collectd', 'on'),
	);

	foreach ($receivers as $receiver) {
		db_execute_prepared('INSERT IGNORE INTO stream_receivers
			(id, poller_id, provider_id, name, enabled, server, port, username, password, topic, store_rates)
			VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
			$receiver);
	}

	// Receivers of providers added later, inserted disabled and without credentials when their provider has none
	$receivers = array(
		// UDP cannot authenticate its senders, so it listens on this server only until an administrator changes it
		array('statsd_udp',  'StatsD UDP',              '', '127.0.0.1', 8125, '', '', ''),
		array('statsd_http', 'StatsD HTTP/HTTPS',       '', '',          0,    '', '', ''),
		array('statsd_mqtt', 'StatsD MQTT (Localhost)', '', 'localhost', 1883, '', '', 'statsd'),
		// For AMQP the topic is the exchange
		array('telegraf_amqp', 'Telegraf AMQP (Localhost)', '', 'localhost', 5672, '', '', 'telegraf'),
		array('collectd_amqp', 'Collectd AMQP (Localhost)', '', 'localhost', 5672, '', '', 'collectd'),
		array('statsd_amqp',   'StatsD AMQP (Localhost)',   '', 'localhost', 5672, '', '', 'statsd'),
		// A topic can list several subscriptions
		array('tasmota_mqtt',     'Tasmota MQTT (Localhost)',     '', 'localhost', 1883, '', '', 'tele'),
		array('shelly_mqtt',      'Shelly MQTT (Localhost)',      '', 'localhost', 1883, '', '', 'shellies, +/status/+, +/events/rpc'),
		array('zigbee2mqtt_mqtt', 'Zigbee2MQTT MQTT (Localhost)', '', 'localhost', 1883, '', '', 'zigbee2mqtt'),
		array('esphome_mqtt',     'ESPHome MQTT (Localhost)',     '', 'localhost', 1883, '', '', 'homeassistant, esphome'),
		array('sparkplug_mqtt',   'Sparkplug B MQTT (Localhost)', '', 'localhost', 1883, '', '', 'spBv1.0'),
		array('otlp_http', 'OpenTelemetry HTTP/HTTPS', '', '', 0, '', '', ''),
		array('openconfig_gnmi_http', 'gNMI Gateway HTTP/HTTPS', '', '', 0, '', '', ''),
	);

	foreach ($receivers as $receiver) {
		$provider_id = db_fetch_cell_prepared('SELECT id FROM stream_providers WHERE hash = ?', array(md5('plugin_stream:provider:' . $receiver[0])));

		if ($provider_id && !db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_receivers WHERE provider_id = ?', array($provider_id))) {
			db_execute_prepared('INSERT INTO stream_receivers
				(poller_id, provider_id, name, enabled, server, port, username, password, topic)
				VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)',
				array_merge(array($provider_id), array_slice($receiver, 1)));
		}
	}

	// The first, never finished provider to template mapping; nothing wrote it but its page, which wrote providers instead
	db_execute('DROP TABLE IF EXISTS stream_providers_templates');

	$data = array();
	$data['columns'][] = array('name' => 'provider', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'graph_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'associated', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'source', 'type' => 'varchar(10)', 'NULL' => false, 'default' => 'manual');
	$data['columns'][] = array('name' => 'changed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['provider', 'graph_template_id'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Graph Templates whose graphs the Stream poller creates from the data of a provider';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_template_associations', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'sequence', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'client_address', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'interval_time', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dstype', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(191)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'rrd_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'varchar(255)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'value', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'date_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['sequence'];
	$data['keys'][] = array('name' => 'local_data_id', 'columns' => 'local_data_id');
	$data['keys'][] = array('name' => 'host_date_observed', 'columns' => array('host', 'date_observed'));
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Transient Table that Holds Stream Metrics for Processing by the Stream Poller';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics', stream_create_definition($data));

	// Telemetry measurements are YANG encoding paths of up to about 120 characters, and NX-OS DME instances long dn paths
	stream_widen_column('stream_metrics', 'class', 191, "varchar(191) NOT NULL DEFAULT ''");
	stream_widen_column('stream_metrics', 'class_index', 191, "varchar(191) NOT NULL DEFAULT ''");

	// Telemetry leaves such as Cisco class_stats/general_stats/pre_policy_matched_packets run past 40 characters
	stream_widen_column('stream_metrics', 'field', 191, "varchar(191) DEFAULT ''");

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'interval_time', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dstype', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(191)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	// MySQL refuses a literal DEFAULT on a TEXT column
	$data['columns'][] = array('name' => 'tags', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'value', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'graphed', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'template_state', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['provider_id', 'receiver_id', 'host', 'class', 'class_index', 'field'];
	$data['keys'][] = array('name' => 'graphed_host_id', 'columns' => array('graphed', 'host_id'));
	$data['keys'][] = array('name' => 'host_id', 'columns' => 'host_id');
	$data['keys'][] = array('name' => 'last_observed', 'columns' => 'last_observed');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds metrics coming in from a stream or topic without a Data Template association';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics_last', stream_create_definition($data));

	// Telemetry measurements are YANG encoding paths of up to about 120 characters, and NX-OS DME instances long dn paths
	stream_widen_column('stream_metrics_last', 'class', 191, "varchar(191) NOT NULL DEFAULT ''");
	stream_widen_column('stream_metrics_last', 'class_index', 191, "varchar(191) NOT NULL DEFAULT ''");

	// field is part of the primary key, so fields cut to a common prefix would overwrite each other's row
	stream_widen_column('stream_metrics_last', 'field', 191, "varchar(191) NOT NULL DEFAULT ''");

	// Data query input fields show tags, a container's Compose labels alone pass 255 characters, and some tables' tags pass 2048
	stream_widen_column('stream_metrics_last', 'tags', STREAM_TAGS_LENGTH, 'text');

	// Metrics not yet looked at for graphs; a Device's graphs are created once its data arrives
	if (!db_column_exists('stream_metrics_last', 'graphed')) {
		api_plugin_db_add_column('stream', 'stream_metrics_last', array('name' => 'graphed', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0', 'after' => 'last_observed'));
	}

	// Whether a Graph Template uses the metric, and whether it is associated with the provider (includes/graphs.php)
	if (!db_column_exists('stream_metrics_last', 'template_state')) {
		api_plugin_db_add_column('stream', 'stream_metrics_last', array('name' => 'template_state', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0', 'after' => 'graphed'));
	}

	// Metrics looked at before template_state existed are looked at again, or they stay Not Checked Yet
	db_execute('UPDATE stream_metrics_last
		SET graphed = 0
		WHERE host_id > 0
		AND graphed = 1
		AND template_state = 0');

	// Graph creation, purging, the statistics and each sender's summary read the table by these, not by its primary key
	foreach (array('graphed_host_id' => 'graphed, host_id', 'host_id' => 'host_id', 'last_observed' => 'last_observed', 'provider_host' => 'provider_id, host') as $index => $columns) {
		if (!db_index_exists('stream_metrics_last', $index)) {
			db_execute("ALTER TABLE stream_metrics_last ADD INDEX $index ($columns)");
		}
	}

	$data = array();
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graph_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'snmp_query_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'snmp_index', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'local_graph_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['host_id', 'graph_template_id', 'snmp_query_id', 'snmp_index'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Graphs created from received Stream data, which are not created again once deleted';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_graphs', stream_create_definition($data));

	// No charset, so it joins stream_metrics_last and stream_providers without a collation mismatch
	$data = array();
	$data['columns'][] = array('name' => 'provider', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'ignored_by', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'ignored', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['provider', 'class', 'field'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Metrics an administrator chose not to graph, for every Device of the provider';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics_ignored', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host_tags', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class_names', 'type' => 'varchar(2048)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['columns'][] = array('name' => 'last_received', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'address', 'type' => 'varchar(45)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '1');
	$data['primary'] = ['provider_id', 'host'];
	$data['keys'][] = array('name' => 'provider_id', 'columns' => 'provider_id');
	$data['keys'][] = array('name' => 'host_id', 'columns' => 'host_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds Cacti host to Stream Provider relationship';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_hosts', stream_create_definition($data));

	// When this Data Collector last received data from the sender, which decides whether its Device is up
	if (!db_column_exists('stream_hosts', 'last_received')) {
		api_plugin_db_add_column('stream', 'stream_hosts', array('name' => 'last_received', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP', 'after' => 'last_observed'));
		db_execute('ALTER TABLE stream_hosts ADD INDEX host_id (host_id)');
	}

	// The address an HTTPS sender last posted from, for Stream Device Rules that match networks
	if (!db_column_exists('stream_hosts', 'address')) {
		api_plugin_db_add_column('stream', 'stream_hosts', array('name' => 'address', 'type' => 'varchar(45)', 'NULL' => false, 'default' => '', 'after' => 'last_received'));
	}

	// The Data Collector that last received data from the sender
	if (!db_column_exists('stream_hosts', 'poller_id')) {
		api_plugin_db_add_column('stream', 'stream_hosts', array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '1', 'after' => 'receiver_id'));
	}

	// The sender's tags, merged over its latest batch, which Device Rules match on instead of searching every latest value
	if (!db_column_exists('stream_hosts', 'tags')) {
		api_plugin_db_add_column('stream', 'stream_hosts', array('name' => 'tags', 'type' => 'text', 'NULL' => true, 'after' => 'host_tags'));
	}

	// Seconds without data before a Stream Device is down; 0 uses the Stream setting
	if (!db_column_exists('host', 'stream_timeout')) {
		api_plugin_db_add_column('stream', 'host', array('name' => 'stream_timeout', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0', 'after' => 'availability_method'));
	}

	// Cacti's own Stream Availability columns, on a Cacti whose poller combines them but whose upgrade ran before they existed
	require_once(__DIR__ . '/status.php');

	stream_availability_columns();

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'fields', 'type' => 'varchar(2048)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['provider_id', 'class'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Holds the sum of all classes and fields that have been detected since installation or when they were cleared';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_classes_detected', stream_create_definition($data));

	// Telemetry measurements are YANG encoding paths of up to about 120 characters
	stream_widen_column('stream_classes_detected', 'class', 191, "varchar(191) NOT NULL DEFAULT ''");

	$data = array();
	$data['columns'][] = array('name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_received', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'last_sample', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['local_data_id'];
	$data['keys'][] = array('name' => 'last_received', 'columns' => 'last_received');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'When each Stream data source last received a value, for silent data source detection';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_data_source_status', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'address', 'type' => 'varchar(45)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'run_start', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_received', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_sample', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'batches', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'stale_batches', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_stale', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'discarded', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_discarded', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['host_id', 'poller_id'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'The Data Collectors that receive each Stream Device, in Unix times, which decide where the Device belongs';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_host_collectors', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'state', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'target_poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'detail', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'since', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'sync_poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'sync_since', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['host_id'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Stream Devices that are moving to another Data Collector or need attention';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_collector_state', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'time', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'event', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'from_poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'to_poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'detail', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['primary'] = ['id'];
	$data['keys'][] = array('name' => 'host_id_time', 'columns' => array('host_id', 'time'));
	$data['keys'][] = array('name' => 'time', 'columns' => 'time');
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'History of Stream Device Data Collector moves and escalations';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_collector_events', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'state', 'type' => 'mediumtext', 'NULL' => true);
	$data['columns'][] = array('name' => 'last_updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['receiver_id', 'host'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'statsd aggregation state of HTTPS senders until the Stream poller flushes it';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_statsd_state', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'sequence', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => 'on');
	$data['columns'][] = array('name' => 'provider', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_match_type', 'unsigned' => true, 'type' => 'tinyint(3)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host_match', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'address_match', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tag_name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tag_match', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'ignore_sender', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'site', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'location', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'external_id', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'description', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'stream_timeout', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'attach_match', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'attach_value', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '|host|');
	$data['primary'] = ['id'];
	$data['keys'][] = array('name' => 'sequence', 'columns' => 'sequence');
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Stream Device Rules: how new senders become Cacti Devices';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_device_rules', stream_create_definition($data));

	// Rules can attach a sender to an existing Device, such as an SNMP polled router that also streams telemetry
	if (!db_column_exists('stream_device_rules', 'attach_match')) {
		api_plugin_db_add_column('stream', 'stream_device_rules', array('name' => 'attach_match', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '', 'after' => 'stream_timeout'));
		api_plugin_db_add_column('stream', 'stream_device_rules', array('name' => 'attach_value', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '|host|', 'after' => 'attach_match'));
	}

	$data = array();
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'source', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'rule_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host_template_ids', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'detail', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['host'];
	$data['keys'][] = array('name' => 'host_id', 'columns' => 'host_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Senders whose data goes to an existing Device instead of a Stream Device of their own';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_host_links', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'time', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'feeds', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_unmanaged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['time', 'provider_id'];
	$data['keys'][] = array('name' => 'provider_time', 'columns' => array('provider_id', 'time'));
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Per provider statistics of each Stream poller cycle, for the Dashboard trends';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_statistics_history', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'time', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'runtime', 'type' => 'double', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'statsd', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'reindexed', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graph_devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graphs', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'purged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_up', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_down', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'silent', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'moved', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'escalated', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['time', 'poller_id'];
	$data['keys'][] = array('name' => 'poller_time', 'columns' => array('poller_id', 'time'));
	$data['type'] = 'InnoDB';
	$data['comment'] = 'What each Stream poller cycle did on each Data Collector, for the Dashboard trends';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_poller_history', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'value', 'type' => 'mediumtext', 'NULL' => true);
	$data['columns'][] = array('name' => 'updated', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['name'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Dashboard aggregates of whole tables, which the Stream poller computes so pages do not';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_dashboard_cache', stream_create_definition($data));

	// No charset, so the class joins stream_metrics_last without a collation mismatch
	$data = array();
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'source', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'discovered', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'changed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['host_id', 'class'];
	$data['keys'][] = array('name' => 'enabled', 'columns' => array('host_id', 'enabled'));
	$data['type'] = 'InnoDB';
	$data['comment'] = 'The classes each Device reports, and whether Cacti collects them';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_device_classes', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'rule_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['rule_id', 'class'];
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Whether a Device Rule Enables or Disables a class first seen on the Devices of the senders it matches';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_rule_classes', stream_create_definition($data));

	// Each sender's metrics per class, rebuilt by the Stream poller, for Data Streams > Classes and the Classes tab of Device Rules
	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(191)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'fields', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graphed', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['columns'][] = array('name' => 'updated', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['provider_id', 'host', 'class'];
	$data['keys'][] = array('name' => 'class', 'columns' => 'class');
	$data['keys'][] = array('name' => 'host_id', 'columns' => 'host_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'The metrics of each sender per class, rebuilt every five minutes';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_class_summary', stream_create_definition($data));

	stream_setup_gnmi_tables();

	// The classes installs graph today stay Enabled
	require_once(__DIR__ . '/classes.php');

	stream_classes_seed();

	stream_migrate_tag_mapping();

	stream_default_device_rule();

	// On unless an administrator turned it off; plugin settings have no default until saved
	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_poller_output'")) {
		set_config_option('stream_poller_output', 'on');
	}

	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_auto_move'")) {
		set_config_option('stream_auto_move', 'on');
	}

	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_move_limit'")) {
		set_config_option('stream_move_limit', '3');
	}

	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_attach'")) {
		set_config_option('stream_attach', 'off');
	}

	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_host_automation'")) {
		set_config_option('stream_host_automation', 'on');
	}

	if (!db_fetch_cell("SELECT COUNT(*) FROM settings WHERE name = 'stream_graph_automation'")) {
		set_config_option('stream_graph_automation', 'on');
	}


//	$data = array();
//	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'rrd_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['primary'] = ['local_data_id', 'rrd_name'];
//	$data['keys'][] = array('name' => 'idx_unique', 'columns' => 'provider_id`,`field`,`class`,`class_index');
//	$data['type'] = 'InnoDB';
//	$data['comment'] = 'Holds the relationship between a stream source and its local data id';
//	$data['row_format'] = 'Dynamic';
//	api_plugin_db_table_create ('stream', 'stream_data_sources', $data);

//	$data = array();
//	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'client_address', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'method', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'https');
//	$data['columns'][] = array('name' => 'data_sources', 'type' => 'int', 'unsigned' => true, 'NULL' => false, 'default' => '0');
//	$data['primary'] = ['provider_id', 'source_address'];
//	$data['type'] = 'InnoDB';
//	$data['comment'] = 'Holds relationship of an incoming steam to a provider id';
//	$data['row_format'] = 'Dynamic';
//	api_plugin_db_table_create ('stream', 'stream_sources', $data);

//	$data = array();
//	$data['columns'][] = array('name' => 'tagname', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'host_field', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
//	$data['primary'] = ['tagname', 'host_field'];
//	$data['type'] = 'InnoDB';
//	$data['comment'] = 'Allows Tags to populate Device columns';
//	$data['row_format'] = 'Dynamic';
//	api_plugin_db_table_create ('stream', 'stream_tags_to_device', $data);

	// Stream Data
	$exists = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_input
		WHERE hash = ?',
		array('7ed649bfa9cd627d7482b7700e88db53'));

	if (!$exists) {
		db_execute_prepared("INSERT INTO data_input
				(hash, name, input_string, type_id)
				VALUES (?, ?, ?, ?)",
			array('7ed649bfa9cd627d7482b7700e88db53', 'Stream Data', '', 7));
	} else {
		db_execute_prepared('UPDATE data_input
			SET name = ?
			WHERE hash = ?',
			array('Stream Data', '7ed649bfa9cd627d7482b7700e88db53'));
	}

	// Stream Data (Indexed)
	$exists = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_input
		WHERE hash =?',
		array('8489967af7ec4addacc6a67ca4e36c16'));

	if (!$exists) {
		db_execute_prepared("INSERT INTO data_input
				(hash, name, input_string, type_id)
				VALUES (?, ?, ?, ?)",
			array('8489967af7ec4addacc6a67ca4e36c16', 'Stream Data (Indexed)', '', 8));
	} else {
		db_execute_prepared('UPDATE data_input
			SET name = ?
			WHERE hash = ?',
			array('Stream Data (Indexed)', '8489967af7ec4addacc6a67ca4e36c16'));
	}

	// Stream Data Input/Output Fields
	$data_input_id = db_fetch_cell_prepared('SELECT id
		FROM data_input
		WHERE hash = ?',
		array('7ed649bfa9cd627d7482b7700e88db53'));

	$hashes['c18bed538761eb9dbdd79031830ef3a7'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'The value returned be the stream service',
		'data_name'     => 'value',
		'input_output'  => 'out',
		'type_code'     => '',
		'update_rra'    => 'on'
	);

	$hashes['01a0c1355832025db582d4d096bbd4e0'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'The Stream Provider',
		'data_name'     => 'provider',
		'input_output'  => 'in',
		'type_code'     => '',
		'update_rra'    => ''
	);

	$hashes['1d85beeb34e5329ca28ce150666e72ad'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'The Data Class',
		'data_name'     => 'class',
		'input_output'  => 'in',
		'type_code'     => '',
		'update_rra'    => ''
	);

	$hashes['3f68a0a7f0fcf03da414b4fb036ee4c5'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'The Data Class Field',
		'data_name'     => 'field',
		'input_output'  => 'in',
		'type_code'     => '',
		'update_rra'    => ''
	);

	// Stream Data (Indexed) Input/Output Fields
	$data_input_id = db_fetch_cell_prepared('SELECT id
		FROM data_input
		WHERE hash = ?',
		array('8489967af7ec4addacc6a67ca4e36c16'));

	$hashes['61e7ba6365438e97220f02756a227a4a'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'Index Type',
		'data_name'     => 'index_type',
		'input_output'  => 'in',
		'type_code'     => 'index_type',
		'update_rra'    => ''
	);

	$hashes['58300df7bedfb0360a3b1d716ba744b3'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'Index Value',
		'data_name'     => 'index_value',
		'input_output'  => 'in',
		'type_code'     => 'index_value',
		'update_rra'    => ''
	);

	$hashes['3db8579028a6890a60a3d0622d319b6f'] = array(
		'data_input_id' => $data_input_id,
		'name'          => 'Output Type ID',
		'data_name'     => 'output_type',
		'input_output'  => 'in',
		'type_code'     => 'output_type',
		'update_rra'    => ''
	);

	foreach($hashes as $hash => $data) {
		$exists = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM data_input_fields
			WHERE hash = ?',
			array($hash));

		if (!$exists) {
			db_execute_prepared("INSERT INTO data_input_fields
				(hash, data_input_id, name, data_name, input_output, update_rra, type_code)
				VALUES (?, ?, ?, ?, ?, ?, ?)",
				array(
					$hash,
					$data['data_input_id'],
					$data['name'],
					$data['data_name'],
					$data['input_output'],
					$data['update_rra'],
					$data['type_code']
				)
			);
		} else {
			db_execute_prepared("UPDATE data_input_fields
				SET data_input_id = ?, name = ?, data_name = ?,
				input_output = ?, update_rra = ?, type_code = ?
				WHERE hash = ?",
				array(
					$data['data_input_id'],
					$data['name'],
					$data['data_name'],
					$data['input_output'],
					$data['update_rra'],
					$data['type_code'],
					$hash
				)
			);
		}
	}
}

/**
 * Turns the Device Tag Detection settings of earlier versions into a
 * catch-all Stream Device Rule, once, so upgraded installs keep setting
 * Site, Location and External ID from the same tags.
 *
 * @return void
 */
function stream_migrate_tag_mapping() {
	if (read_config_option('stream_rules_migrated') == 'on') {
		return;
	}

	if (read_config_option('stream_tag_mapping_enabled') == 'on') {
		$tags = array();

		foreach (array('site' => 'stream_tag_site', 'location' => 'stream_tag_location', 'external_id' => 'stream_tag_external_id') as $field => $setting) {
			$name = trim(read_config_option($setting));

			$tags[$field] = $name != '' ? '|tag:' . $name . '|' : '';
		}

		db_execute_prepared('INSERT INTO stream_device_rules
			(sequence, name, enabled, site, location, external_id)
			VALUES (?, ?, ?, ?, ?, ?)',
			array(100, 'Device Tags (from earlier settings)', 'on', $tags['site'], $tags['location'], $tags['external_id']));
	}

	db_execute("DELETE FROM settings WHERE name IN ('stream_tag_mapping_enabled', 'stream_tag_site', 'stream_tag_location', 'stream_tag_external_id', 'stream_device_automation')");

	set_config_option('stream_rules_migrated', 'on');
}

/**
 * Adds a starting Stream Device Rule, once, when there are no rules: new
 * Devices take their Site and Location from the sender's site and location
 * tags, and a sender whose name matches an existing Device's hostname,
 * description or SNMP System Name attaches to it.
 *
 * @return void
 */
function stream_default_device_rule() {
	if (read_config_option('stream_default_rule_added') == 'on') {
		return;
	}

	if (!db_fetch_cell('SELECT COUNT(*) FROM stream_device_rules')) {
		db_execute_prepared('INSERT INTO stream_device_rules
			(sequence, name, enabled, site, location, attach_match, attach_value)
			VALUES (?, ?, ?, ?, ?, ?, ?)',
			array(1, 'Default Device Rule', 'on', '|tag:site|', '|tag:location|', 'any', '|host|'));
	}

	set_config_option('stream_default_rule_added', 'on');
}

/**
 * Creates the tables of the gNMI Gateways: each gateway that registered
 * itself, the gNMI devices (targets) each one streams from, and the classes
 * (subscription paths) Cacti wants from each device.  Gateways read and
 * write these tables through stream.php, or directly when they are given
 * database credentials, so their column names are part of the gateway
 * protocol (see gnmi/README.md).
 *
 * @return void
 */
function stream_setup_gnmi_tables(): void {
	// Read first, as creating the table below brings an existing one in line on newer Cacti
	$enabled = db_fetch_cell_prepared('SELECT COLUMN_DEFAULT
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND COLUMN_NAME = ?',
		array('stream_gnmi_gateways', 'enabled'));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'uuid', 'type' => 'char(36)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'hostname', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'address', 'type' => 'varchar(45)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'version', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'registration', 'type' => 'varchar(10)', 'NULL' => false, 'default' => 'api');
	$data['columns'][] = array('name' => 'api_key_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'previous_api_key_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'previous_key_expires', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'public_key', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'notes', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'backlog', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'status_message', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'batches', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_batch', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'last_seen', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'registered', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['id'];
	$data['unique_keys'][] = array('name' => 'uuid', 'columns' => 'uuid');
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'gNMI Gateways that registered themselves through stream.php or the database';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_gnmi_gateways', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'gateway_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'address', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'port', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '57400');
	$data['columns'][] = array('name' => 'username', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'password', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'tls', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'tls');
	$data['columns'][] = array('name' => 'tls_server_name', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'origin', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'encoding', 'type' => 'varchar(10)', 'NULL' => false, 'default' => 'proto');
	$data['columns'][] = array('name' => 'mode', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'sample');
	$data['columns'][] = array('name' => 'sample_interval', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '60');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => 'on');
	$data['columns'][] = array('name' => 'tags', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'credential_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'sealed_password', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'desired_state', 'type' => 'varchar(10)', 'NULL' => false, 'default' => 'active');
	$data['columns'][] = array('name' => 'status', 'type' => 'varchar(20)', 'NULL' => false, 'default' => 'pending');
	$data['columns'][] = array('name' => 'status_message', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'status_changed', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'last_update', 'type' => 'timestamp', 'NULL' => true);
	$data['columns'][] = array('name' => 'updates', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['id'];
	$data['unique_keys'][] = array('name' => 'name', 'columns' => 'name');
	$data['keys'][] = array('name' => 'gateway_id', 'columns' => 'gateway_id');
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'gNMI devices each gNMI Gateway subscribes to; password is sealed to the gateway key';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_gnmi_targets', stream_create_definition($data));

	$data = array();
	$data['columns'][] = array('name' => 'target_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'path', 'type' => 'varchar(512)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'custom', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['primary'] = ['target_id', 'class'];
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'The classes (gNMI subscription paths) streamed from each gNMI device';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_gnmi_target_classes', stream_create_definition($data));

	// Credential profiles shared by devices; passwords are encrypted with the key stream_gnmi_secret_key() keeps
	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'username', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'password', 'type' => 'text', 'NULL' => true);
	$data['columns'][] = array('name' => 'notes', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'created', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = ['id'];
	$data['unique_keys'][] = array('name' => 'name', 'columns' => 'name');
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Credentials shared by gNMI Gateway Devices; passwords are encrypted';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_gnmi_credentials', stream_create_definition($data));

	// Columns added after the tables were first created
	$added = array(
		'stream_gnmi_gateways' => array(
			array('name' => 'tags', 'type' => 'text', 'NULL' => true, 'after' => 'notes'),
			array('name' => 'previous_api_key_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0', 'after' => 'api_key_id'),
			array('name' => 'previous_key_expires', 'type' => 'timestamp', 'NULL' => true, 'after' => 'previous_api_key_id'),
		),
		'stream_gnmi_targets' => array(
			array('name' => 'tags', 'type' => 'text', 'NULL' => true, 'after' => 'enabled'),
			array('name' => 'credential_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0', 'after' => 'tags'),
			array('name' => 'sealed_password', 'type' => 'text', 'NULL' => true, 'after' => 'credential_id'),
		),
	);

	foreach ($added as $table => $columns) {
		foreach ($columns as $column) {
			if (!db_column_exists($table, $column['name'])) {
				api_plugin_db_add_column('stream', $table, $column);
			}
		}
	}

	// A gateway that registers itself through the database waits for an administrator to Enable it, and those version
	// 1.9 let in Enabled do too, unless an administrator gave them a device; MariaDB quotes the default
	if (trim((string) $enabled, "'") === 'on') {
		db_execute("ALTER TABLE stream_gnmi_gateways ALTER COLUMN enabled SET DEFAULT ''");

		db_execute("UPDATE stream_gnmi_gateways
			SET enabled = ''
			WHERE registration = 'database'
			AND api_key_id = 0
			AND id NOT IN (SELECT gateway_id FROM stream_gnmi_targets)");
	}

	stream_nullable_timestamps(array(
		'stream_gnmi_gateways' => array('last_batch', 'last_seen', 'registered', 'previous_key_expires'),
		'stream_gnmi_targets'  => array('status_changed', 'last_update'),
	));
}

/**
 * Makes timestamp columns NULL by default.  Cacti 1.2's table definitions
 * accept no NULL in a column type, and without explicit_defaults_for_timestamp
 * MySQL and MariaDB create a timestamp column NOT NULL whatever its default,
 * the first one of a table updating itself on every change.
 *
 * @param array $columns Column names keyed by table.
 *
 * @return void
 */
function stream_nullable_timestamps(array $columns): void {
	foreach ($columns as $table => $names) {
		foreach ($names as $column) {
			// Identifiers cannot be bound, so only plain ones reach the ALTER TABLE
			if (!preg_match('/^[a-z0-9_]+$/', $table) || !preg_match('/^[a-z0-9_]+$/', $column)) {
				continue;
			}

			$nullable = db_fetch_cell_prepared('SELECT IS_NULLABLE
				FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA = DATABASE()
				AND TABLE_NAME = ?
				AND COLUMN_NAME = ?',
				array($table, $column));

			if ($nullable === 'NO') {
				db_execute("ALTER TABLE `$table` MODIFY `$column` timestamp NULL DEFAULT NULL");
			}
		}
	}
}
