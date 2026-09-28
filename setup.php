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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Return the CSP nonce attribute for inline <script> tags, safely across
 * Cacti versions. Newer Cacti releases enforce a Content-Security-Policy that
 * requires a per-request nonce on parser-inserted scripts; older releases lack
 * the CactiSecureHeaders class, so this returns an empty string there.
 *
 * @return string The nonce attribute when supported, otherwise empty string.
 */
function plugin_stream_csp_nonce(): string {
	if (class_exists('CactiSecureHeaders')) {
		return CactiSecureHeaders::getNonceAttribute();
	}

	return '';
}

/**
 * Installs the Stream plugin: registers its Cacti hooks (config_arrays,
 * draw_navigation_text, config_settings, poller_bottom), registers its
 * realm covering stream_providers.php/stream_receivers.php/
 * stream_devices.php/stream_metrics.php/stream_templates.php, and
 * creates its database tables. Invoked by Cacti's plugin architecture
 * when an administrator installs this plugin from Console > Plugin
 * Management.
 *
 * @return void
 */
function plugin_stream_install() {
	api_plugin_register_hook('stream', 'config_arrays',         'stream_config_arrays',        'setup.php');
	api_plugin_register_hook('stream', 'draw_navigation_text',  'stream_draw_navigation_text', 'setup.php');
	api_plugin_register_hook('stream', 'config_settings',       'stream_config_settings',      'setup.php');
	api_plugin_register_hook('stream', 'poller_bottom',         'stream_poller_bottom',        'setup.php');

	api_plugin_register_realm('stream', 'stream_providers.php,stream_receivers.php,stream_devices.php,stream_metrics.php,stream_templates.php', __('Data Stream Administration', 'stream'), 1);

	stream_setup_table();
}

/**
 * Uninstalls the Stream plugin; currently a no-op placeholder (this
 * plugin's tables/settings are left in place rather than being dropped
 * on uninstall). Invoked by Cacti's plugin architecture when an
 * administrator uninstalls this plugin from Console > Plugin Management.
 *
 * @return void
 */
function plugin_stream_uninstall() {
	// Do any extra Uninstall stuff here
}

/**
 * Verifies the plugin's configuration by triggering its upgrade check.
 * Invoked by Cacti's plugin architecture on relevant page loads.
 *
 * @return bool Always returns true.
 */
function plugin_stream_check_config() {
	// Here we will check to ensure everything is configured
	plugin_stream_check_upgrade();
	return true;
}

/**
 * Performs any schema/data migrations needed when upgrading to a newer
 * version of this plugin, by delegating to
 * plugin_stream_check_upgrade(). Invoked by Cacti's plugin architecture
 * when an installed plugin's version increases.
 *
 * @return bool Always returns false.
 */
function plugin_stream_upgrade() {
	// Here we will upgrade to the newest version
	plugin_stream_check_upgrade();
	return false;
}

/**
 * Detects whether the installed plugin_config version differs from this
 * plugin's INFO file version and, if so, updates the stored plugin_config
 * record and re-runs the database schema setup (to add any new columns/
 * tables). Only runs on plugins.php/stream.php/index.php. Called from
 * plugin_stream_check_config()/plugin_stream_upgrade() and from
 * stream_config_arrays() on every relevant page load.
 *
 * @return void
 */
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

/**
 * Reads this plugin's INFO file and returns its [info] section. Used by
 * Cacti's plugin architecture via the api_plugin_version hook, and
 * internally by plugin_stream_check_upgrade() to detect/report the
 * plugin's version.
 *
 * @return array The parsed [info] section of the plugin's INFO file (keys
 *               such as name, version, author, homepage, longname).
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the plugin's base path.
 */
function plugin_stream_version() {
	global $config;
	$info = parse_ini_file($config['base_path'] . '/plugins/stream/INFO', true);
	return $info['info'];
}

/**
 * Hook implementation for Cacti's 'config_arrays' filter. Inserts a new
 * "Data Streams" menu section (Providers/Receivers/Devices/Templates/
 * Metrics pages) immediately after the "Data Collection" section, augments
 * the System Administration role with this plugin's pages where
 * supported, assigns a menu glyph, populates the list of settings this
 * plugin watches for SIGHUP-driven reload in its receiver daemons, and
 * triggers this plugin's upgrade check. Called by Cacti core via
 * api_plugin_hook('config_arrays', ...) while building the navigation
 * menu.
 *
 * @return void
 *
 * @global array $menu                    Cacti's main navigation menu
 *                                         array, rebuilt here to insert
 *                                         this plugin's "Data Streams"
 *                                         section after "Data Collection".
 * @global array $menu_glyphs             Cacti's menu-section icon map,
 *                                         extended here with the "Data
 *                                         Streams" glyph.
 * @global array $messages                Reserved/declared for parity
 *                                         with other config_arrays hook
 *                                         implementations; not used
 *                                         directly here.
 * @global array $stream_sighup_settings  Populated here with the setting
 *                                         names that receiver daemons
 *                                         re-read on SIGHUP (see
 *                                         stream_receiver.php's
 *                                         sig_handler()).
 */
function stream_config_arrays() {
	global $menu, $menu_glyphs, $messages, $stream_sighup_settings;

	$menu2 = array ();
	foreach ($menu as $temp => $temp2 ) {
		$menu2[$temp] = $temp2;
		if ($temp == __('Data Collection')) {
			$menu2[__('Data Streams')]['plugins/stream/stream_providers.php'] = __('Providers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_receivers.php'] = __('Receivers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_devices.php']   = __('Devices', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_templates.php'] = __('Templates', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_metrics.php']   = __('Metrics', 'stream');
		}
	}
	$menu = $menu2;

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('System Administration'), array('stream_receivers.php', 'stream_providers.php', 'stream_templates.php', 'stream_devices.php', 'stream_metrics.php'));
	}

	$menu_glyphs[__('Data Streams', 'stream')] = 'fa fa-water';

	/* we will update this for SIGHUP handling in the future. */
	$stream_sighup_settings = array(
		'stream_host_automation',
		'stream_tag_mapping_enabled',
		'stream_tag_site',
		'stream_tag_location',
		'stream_tag_external_id',
	);

	plugin_stream_check_upgrade();
}

/**
 * Hook implementation for Cacti's 'draw_navigation_text' filter. Adds
 * breadcrumb entries for stream_providers.php's and
 * stream_receivers.php's default/view/save actions. Called by Cacti core
 * via api_plugin_hook('draw_navigation_text', ...) while rendering the
 * page breadcrumb trail.
 *
 * @param array $nav The existing breadcrumb map contributed by Cacti
 *                    core and other plugins.
 *
 * @return array The $nav array with this plugin's breadcrumb entries
 *               added.
 */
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

/**
 * Hook implementation for Cacti's 'config_settings' filter. Registers the
 * "Stream" Settings tab's fields (device automation enable, and the tag-
 * based device metadata mapping options: site/location/external-id tag
 * names). Called by Cacti core via api_plugin_hook('config_settings',
 * ...) while building the Settings page.
 *
 * @return void
 *
 * @global array $settings Cacti's registered Settings page fields,
 *                         extended here with this plugin's settings
 *                         under the 'stream' tab.
 * @global array $tabs     Cacti's registered Settings page tabs, extended
 *                         here with the 'stream' tab label.
 */
function stream_config_settings() {
	global $settings, $tabs;

	$temp = array(
		'stream_header' => array(
			'method' => 'spacer',
			'friendly_name' => __('Stream Settings', 'stream'),
		),
		'stream_host_automation' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enable Device Automation', 'stream'),
			'description' => __('If you wish Stream Devices to be added to Cacti, check this checkbox.', 'stream'),
			'default' => ''
		),
		'stream_device_automation' => array(
			'method' => 'spacer',
			'friendly_name' => __('Stream Device Automation Tag Mapping', 'stream'),
		),
		'stream_tag_mapping_enabled' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enable Device Tag Detection', 'stream'),
			'description' => __('If you wish the Stream service to set key Cacti Device metadata, check this box and set the tag names below.', 'stream'),
			'default' => ''
		),
		'stream_tag_site' => array(
			'method' => 'textbox',
			'friendly_name' => __('Site Tag Name', 'stream'),
			'description' => __('If you wish to automatically set the Cacti Site, this tag name will be used to automation the Site creation and mapping process.', 'stream'),
			'default' => 'site',
			'size' => '20',
			'max_length' => '20'
		),
		'stream_tag_location' => array(
			'method' => 'textbox',
			'friendly_name' => __('Location Tag Name', 'stream'),
			'description' => __('If you wish to automatically set the Cacti Location, this tag name will be used to automation the Location creation and mapping process.', 'stream'),
			'default' => 'location',
			'size' => '20',
			'max_length' => '20'
		),
		'stream_tag_external_id' => array(
			'method' => 'textbox',
			'friendly_name' => __('External ID Tag Name', 'stream'),
			'description' => __('If you wish to automatically set the Cacti External ID, this tag name will be used to automation the External ID creation and mapping process.', 'stream'),
			'default' => 'external_id',
			'size' => '20',
			'max_length' => '20'
		),
	);

	$tabs['stream'] = __('Stream', 'stream');

	if (isset($settings['stream'])) {
		$settings['stream'] = array_merge($settings['stream'], $temp);
	} else {
		$settings['stream'] = $temp;
	}
}

/**
 * Hook implementation for Cacti's 'poller_bottom' filter. Launches
 * poller_stream.php as a background process to perform this plugin's
 * per-cycle statistics/maintenance work. Called by Cacti's poller via
 * api_plugin_hook('poller_bottom', ...) at the end of each polling cycle.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to locate
 *                        the PHP binary and this plugin's poller script.
 */
function stream_poller_bottom() {
	global $config;

	include_once($config['base_path'] . '/lib/poller.php');

	$command_string = trim(read_config_option('path_php_binary'));

	if (trim($command_string) == '') {
		$command_string = 'php';
	}

	$extra_args = ' -q ' . $config['base_path'] . '/plugins/stream/poller_stream.php';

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
 * Currently a no-op placeholder that returns its input unchanged (none of
 * the |stream_*| substitution tokens are implemented yet). Intended to be
 * called by Cacti core's graph-item text substitution logic while
 * rendering a graph that uses Stream-sourced data sources.
 *
 * @param string $txt_graph_items The existing string to be modified
 * @param array  $graph            The graph object that is being used for graphing
 * @param int    $local_data_id    The local data id from the Graph object if there
 *                                is one.  There are cases when it will be 0 like
 *                                for a COMMENT tag.
 *
 * @return string The unmodified $txt_graph_items string.
 */
function stream_substitute_query_data($txt_graph_items, $graph, $local_data_id) {
	return $txt_graph_items;
}

/**
 * Creates/upgrades this plugin's database tables (stream_providers,
 * stream_receivers, stream_metrics_last, stream_hosts,
 * stream_providers_templates, stream_classes_detected, etc.). Called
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
	$data['columns'][] = array('name' => 'provider', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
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
	$data['primary'] = 'id';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Contains the installed Stream Provider plugins';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_providers', $data);

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, provider, method, system)
		VALUES (1, ?, ?, ?, ?, 1)',
		array('10156244133bc569b234836a89cdc263', 'Telegraf HTTP/HTTPS', 'telegraf', 'http'));

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, provider, method, system)
		VALUES (2, ?, ?, ?, ?, 1)',
		array('8fb06e40fe5883dfebcd1eee5ce1c223', 'Telegraf MQTT', 'telegraph', 'mqtt'));

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, provider, method, system)
		VALUES (3, ?, ?, ?, ?, 1)',
		array('8fb06e40fe5883dfebcd1eee5ce1c223', 'Collectd HTTP/HTTPS', 'collectd', 'http'));

	db_execute_prepared('REPLACE INTO stream_providers
		(id, hash, name, provider, method, system)
		VALUES (4, ?, ?, ?, ?, 1)',
		array('8fb06e40fe5883dfebcd1eee5ce1c223', 'Collectd MQTT', 'collectd', 'http'));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'poller_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'name', 'type' => 'varchar(32)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'enabled', 'type' => 'char(2)', 'NULL' => false, 'default' => '');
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
		(poller_id, provider_id, name, enabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 1, 'Telegraph HTTP/HTTPS', 'on', '', '', '', '', ''));

	// Built-in Receiver for Telegraph MQTT on Localhost
	db_execute_prepared('INSERT INTO stream_receivers
		(poller_id, provider_id, name, enabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 2, 'Telegraph MQTT (Localhost)', 'on', 'localhost', '1883', 'guest', 'guest', 'telegraf'));

	// Built-in Receiver for Colectd HTTP/HTTPS on Localhost
	db_execute_prepared('INSERT INTO stream_receivers
		(poller_id, provider_id, name, enabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 3, 'Collectd HTTP/HTTPS (Localhost)', 'on', '', '', '', '', ''));

	// Built-in Receiver for Collectd MQTT on Localhost
	db_execute_prepared('INSERT INTO stream_receivers
		(poller_id, provider_id, name, enabled, server, port, username, password, topic)
		VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
		array(1, 4, 'Collectd MQTT (Localhost)', 'on', 'localhost', '1883', 'guest', 'guest', 'telegraf'));

	$data = array();
	$data['columns'][] = array('name' => 'id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'provider_hash', 'type' => 'varchar(32)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(20)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'fields', 'type' => 'varchar(128)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'data_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'graph_template_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['primary'] = 'id';
	$data['unique_key'] = 'provider_id`,`class`,`data_template_id`,`graph_template_id';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Handles Mapped Data Templates to A stream provider';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_providers_templates', $data);

	$data = array();
	$data['columns'][] = array('name' => 'sequence', 'unsigned' => true, 'type' => 'bigint(20)', 'NULL' => false, 'auto_increment' => true);
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'client_address', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'interval_time', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dstype', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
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
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'interval_time', 'unsigned' => true, 'type' => 'tinyint', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'dstype', 'type' => 'varchar(10)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'field', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'class_index', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'tags', 'type' => 'varchar(255)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'value', 'type' => 'varchar(40)', 'NULL' => true, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = 'provider_id`,`receiver_id`,`host`,`class`,`class_index`,`field';
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds metrics coming in from a stream or topic without a Data Template association';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_metrics_last', $data);

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'receiver_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'host_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'host_tags', 'type' => 'varchar(255)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'records', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'classes', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'metrics', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class_names', 'type' => 'varchar(2048)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => '0000-00-00 00:00:00');
	$data['primary'] = 'provider_id`,`host';
	$data['keys'][] = array('name' => 'provider_id', 'columns' => 'provider_id');
	$data['type'] = 'InnoDB';
	$data['comment'] = 'Holds Cacti host to Stream Provider relationship';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_hosts', $data);

	$data = array();
	$data['columns'][] = array('name' => 'provider_id', 'unsigned' => true, 'type' => 'int(10)', 'NULL' => false, 'default' => '0');
	$data['columns'][] = array('name' => 'class', 'type' => 'varchar(40)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'fields', 'type' => 'varchar(2048)', 'NULL' => false, 'default' => '');
	$data['columns'][] = array('name' => 'last_observed', 'type' => 'timestamp', 'NULL' => false, 'default' => 'CURRENT_TIMESTAMP');
	$data['primary'] = 'provider_id`,`class';
	$data['type'] = 'InnoDB';
	$data['charset'] = 'utf8mb4';
	$data['comment'] = 'Holds the sum of all classes and fields that have been detected since installation or when they were cleared';
	$data['row_format'] = 'Dynamic';
	api_plugin_db_table_create ('stream', 'stream_classes_detected', $data);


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
					$data_input_id,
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
					$data_input_id,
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

