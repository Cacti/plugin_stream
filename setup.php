<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2007-2019 The Cacti Group                                 |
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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

function plugin_stream_install() {
	api_plugin_register_hook('stream', 'config_arrays',         'stream_config_arrays',        'setup.php');
	api_plugin_register_hook('stream', 'draw_navigation_text',  'stream_draw_navigation_text', 'setup.php');
	api_plugin_register_hook('stream', 'config_settings',       'stream_config_settings',      'setup.php');
	api_plugin_register_hook('stream', 'poller_bottom',         'stream_poller_bottom',        'setup.php');

	api_plugin_register_realm('stream', 'stream_providers.php,stream_receivers.php,stream_devices.php,stream_metrics.php,stream_templates.php', __('Data Stream Administration', 'stream'), 1);

	stream_setup_table();
}

function plugin_stream_uninstall() {
	// Do any extra Uninstall stuff here
}

function plugin_stream_check_config() {
	// Here we will check to ensure everything is configured
	plugin_stream_check_upgrade();
	return true;
}

function plugin_stream_upgrade() {
	// Here we will upgrade to the newest version
	plugin_stream_check_upgrade();
	return false;
}

function plugin_stream_check_upgrade() {
	$files = array('plugins.php', 'stream.php', 'index.php');
	if (!in_array(basename(get_current_page()), $files)) {
		return;
	}

	$info    = plugin_stream_version();
	$current = $info['version'];
	$old     = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		array('stream'));

	if ($current != $old) {
		db_execute_prepared('UPDATE plugin_config SET
			version = ?, name = ?, author = ?, webpage = ?
			WHERE directory = ?',
			array(
				$info['version'],
				$info['longname'],
				$info['author'],
				$info['homepage'],
				$info['name']
			)
		);

		stream_setup_table();
	}
}

function plugin_stream_version() {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/stream/INFO', true);
	return $info['info'];
}

function stream_config_arrays() {
	global $menu, $menu_glyphs, $messages, $stream_sighup_settings;

	$menu2 = array ();
	foreach ($menu as $temp => $temp2 ) {
		$menu2[$temp] = $temp2;
		if ($temp == __('Data Collection')) {
			$menu2[__('Data Streams')]['plugins/stream/stream_providers.php'] = __('Providers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_receivers.php'] = __('Receivers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_devices.php']   = __('Devices', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_metrics.php']   = __('Metrics', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_templates.php'] = __('Templates', 'stream');
		}
	}
	$menu = $menu2;

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('System Administration'), array('stream_receivers.php', 'stream_providers.php', 'stream_templates.php', 'stream_devices.php', 'stream_metrics.php'));
	}

	$menu_glyphs[__('Data Streams', 'stream')] = 'fa fa-water';

	/* we will update this for SIGHUP handling in the future. */
	$stream_sighup_settings = array();

	plugin_stream_check_upgrade();
}

function stream_draw_navigation_text($nav) {
	$nav['stream_providers.php:'] = array(
		'title' => __('Stream Providers', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_providers.php',
		'level' => '0'
	);

	$nav['stream_providers.php:view'] = array(
		'title' => __('(view)', 'stream'),
		'mapping' => 'index.php:,stream_providers.php:',
		'url' => 'stream_providers.php',
		'level' => '1'
	);

	$nav['stream_providers.php:save'] = array(
		'title' => __('(save)', 'stream'),
		'mapping' => 'stream_providers.php:',
		'url' => 'stream_providers.php',
		'level' => '1'
	);

	$nav['stream_receivers.php:'] = array(
		'title' => __('Stream Receivers', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_receivers.php',
		'level' => '0'
	);

	$nav['stream_receivers.php:view'] = array(
		'title' => __('(view)', 'stream'),
		'mapping' => 'index.php:,stream_receivers.php:',
		'url' => 'stream_receivers.php',
		'level' => '1'
	);

	$nav['stream_receivers.php:save'] = array(
		'title' => __('(save)', 'stream'),
		'mapping' => 'stream_receivers.php:',
		'url' => 'stream_receivers.php',
		'level' => '1'
	);

	return $nav;
}

function stream_config_settings() {
	global $settings, $tabs;

	$temp = array(
		'stream_header' => array(
			'friendly_name' => __('Stream Settings', 'stream'),
			'method' => 'spacer',
		)
	);

	$tabs['misc'] = __('Stream', 'stream');

	if (isset($settings['stream'])) {
		$settings['stream'] = array_merge($settings['stream'], $temp);
	} else {
		$settings['stream'] = $temp;
	}
}

function stream_poller_bottom() {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	$command_string = trim(read_config_option('path_php_binary'));

	if (trim($command_string) == '') {
		$command_string = 'php';
	}

	$extra_args = ' -q ' . $config['base_path'] . '/plugins/stream/poller_steam.php';

	exec_background($command_string, $extra_args);
}

/**
 * This function will perform replacement actions on Graph Items per the Cacti
 * standard.  This will include things like:
 *
 * - |stream_index| - Which covers class_index
 * - |stream_class| - Which covers class
 * - |stream_field| - Which covers field (metric)
 * - Maybe |stream_provider|
 * - Maybe |stream_receiver|
 * - etc.
 *
 * @param  string  The existing string to be modified
 * @param  array   The graph object that is being used for graphing
 * @param  int     The local data id from the Graph object if there
 *                 is one.  There are cases when it will be 0 like
 *                 for a COMMENT tag.
 */
function stream_substitute_query_data($txt_graph_items, $graph, $local_data_id) {
	return $txt_graph_items;
}

function stream_setup_table() {
	global $config;

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'hash', 'type' => 'varchar(32)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'disabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'system', 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'feeds', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_unmanaged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'data_sources', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = 'id';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Contains the installed Stream Provider plugins';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_providers', $data);

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, system)
		VALUES (1, ?, ?, 1)',
		array('10156244133bc569b234836a89cdc263', 'Telegraf HTTP/HTTPS'));

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, system)
		VALUES (2, ?, ?, 1)',
		array('8fb06e40fe5883dfebcd1eee5ce1c223', 'Telegraf MQTT'));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'disabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'server', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'port', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'username', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'password', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'topic', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'devices_unmanaged', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'templates', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graphs', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'data_sources', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => true, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = 'id';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Contains the installed Stream Provider plugins';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_receivers', $data);

	// Built-in Receiver for Telegraph HTTPS
	db_execute_prepared('INSERT INTO stream_receivers
		(poller_id, provider_id, name, disabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 1, 'Telegraph HTTP/HTTPS', '', '', '', '', '', ''));

	// Built-in Receiver for Telegraph MQTT on Localhost
	db_execute_prepared('INSERT INTO stream_receivers
		(poller_id, provider_id, name, disabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 2, 'Telegraph MQTT (Localhost)', '', 'localhost', '1883', 'guest', 'guest', 'telegraf'));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'graph_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'data_query_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'data_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'rrd_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'data_type', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'data_source_profile_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'direction', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = 'id';
	$data['keys'][] = array('name' => 'class_field', 'columns' => 'class`,`field');
	$data['keys'][] = array('name' => 'graph_template_id', 'columns' => 'graph_template_id');
	$data['keys'][] = array('name' => 'data_template_id', 'columns' => 'data_template_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'A Table that maps Stream Metrics to Cacti Graph Templates';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_templates', $data);

	$data = array();
	$data['columns'][] = array('name' => 'sequence', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'client_address', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'rrd_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'varchar(255)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'value', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'date_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = 'sequence';
	$data['keys'][] = array('name' => 'local_data_id', 'columns' => 'local_data_id');
	$data['keys'][] = array('name' => 'host_date_observed', 'columns' => array('host', 'date_observed'));
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Transient Table that Holds Stream Metrics for Processing by the Stream Poller';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics', $data);

	$data = array();
	$data['columns'][] = array('name' => 'client_address', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'varchar(255)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'value', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = 'provider_id`,`host`,`field`,`class';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds metrics coming in from a stream or topic without a Data Template association';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics_unmanaged', $data);

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = 'provider_id`,`host_id`,`host';
	$data['keys'][] = array('name' => 'provider_id', 'columns' => 'provider_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds Cacti host to Stream Provider relationship';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_hosts', $data);

//	$data = array();
//	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'local_data_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
//	$data['columns'][] = array('name' => 'rrd_name', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
//	$data['primary'] = 'local_data_id`,`rrd_name';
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
//	$data['primary'] = 'provider_id`,`source_address';
//	$data['type'] = 'InnoDB';
//	$data['comment'] = 'Holds relationship of an incoming steam to a provider id';
//	$data['row_format'] = 'Dynamic';
//	api_plugin_db_table_create ('stream', 'stream_sources', $data);

//	$data = array();
//	$data['columns'][] = array('name' => 'tagname', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
//	$data['columns'][] = array('name' => 'host_field', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
//	$data['primary'] = 'tagname`,`host_field';
//	$data['type'] = 'InnoDB';
//	$data['comment'] = 'Allows Tags to populate Device columns';
//	$data['row_format'] = 'Dynamic';
//	api_plugin_db_table_create ('stream', 'stream_tags_to_device', $data);

	$exists = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM data_input
		WHERE hash =?',
		array('7ed649bfa9cd627d7482b7700e88db53'));

	if (!$exists) {
		db_execute_prepared("INSERT INTO data_input
			(hash, name, input_string, type_id, data_sources, templates)
			VALUES (?, ?, ?, ?, 0, 0)",
			array('7ed649bfa9cd627d7482b7700e88db53', 'Get Stream Data', '', 7));
	} else {
		db_execute_prepared('UPDATE data_input
			SET name = ?
			WHERE hash = ?',
			array('Get Stream Data', '7ed649bfa9cd627d7482b7700e88db53'));
	}
}

