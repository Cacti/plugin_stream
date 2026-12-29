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

require_once(__DIR__ . '/includes/core.php');
require_once(__DIR__ . '/includes/notifications.php');

/*
 * The version of the code in this file, which must equal the version in INFO.
 * The upgrade only runs when it does, so a request that still runs the code
 * of the previous version from PHP's opcode cache, or from a copy still in
 * progress, cannot record the new version as upgraded.
 */
const STREAM_SETUP_VERSION = '1.9';

/**
 * The plugin's web pages, which make up its realm.  Each of them, besides
 * Cacti's console and plugin pages, runs the upgrade check, so the first
 * page opened after new files are copied in upgrades the plugin.
 *
 * @return array The page file names.
 */
function stream_realm_files(): array {
	return array(
		'stream_dashboard.php',
		'stream_providers.php',
		'stream_receivers.php',
		'stream_devices.php',
		'stream_data_sources.php',
		'stream_rules.php',
		'stream_metrics.php',
		'stream_classes.php',
		'stream_metrics_inbound.php',
		'stream_templates.php',
		'stream_api_keys.php',
		'stream_gnmi_gateways.php',
		'stream_gnmi_devices.php',
		'stream_gnmi_credentials.php',
	);
}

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
 * Management.  A Cacti without Stream Device support is refused, with a
 * message saying what it lacks, before anything is created.
 *
 * @return bool|null False when Cacti lacks Stream Device support.
 */
function plugin_stream_install() {
	global $config;

	$error = stream_core_support_error(stream_core_missing());

	if ($error !== '') {
		cacti_log('ERROR: Stream plugin not installed.  ' . $error, false, 'STREAM');
		raise_message('stream_core_support', $error, MESSAGE_LEVEL_ERROR);

		return false;
	}

	require_once($config['base_path'] . '/plugins/stream/includes/database.php');
	require_once($config['base_path'] . '/plugins/stream/includes/install.php');

	stream_setup_hooks();

	stream_setup_realm();

	stream_setup_table();

	// Listed under Console > Configuration > Admin Notifications; nothing happens on a Cacti without them
	stream_notifications_register();

	// Without packages, a new install copies its data query files into Cacti and imports its Device Templates
	stream_install_resources();

	// The main Dashboard cards as Intropage panels; nothing happens without Intropage
	require_once(__DIR__ . '/includes/intropage.php');
	stream_intropage_sync(true);
}

/**
 * Registers the realm of the plugin's pages.  Registering again with more
 * pages updates the realm, so it also runs on upgrade.
 *
 * @return void
 */
function stream_setup_realm() {
	api_plugin_register_realm('stream', implode(',', stream_realm_files()), __('Data Stream Administration', 'stream'), 1);

	// Cacti read the realms at the start of this request; read them again so the page being opened is in it
	if (function_exists('api_plugin_load_realms')) {
		api_plugin_load_realms();
	}
}

/**
 * Registers the Cacti hooks the plugin implements.  Registration skips hooks
 * that already exist, so it also runs on upgrade to add new hooks.
 *
 * @return void
 */
function stream_setup_hooks() {
	api_plugin_register_hook('stream', 'config_arrays',         'stream_config_arrays',        'setup.php');
	api_plugin_register_hook('stream', 'draw_navigation_text',  'stream_draw_navigation_text', 'setup.php');
	api_plugin_register_hook('stream', 'config_settings',       'stream_config_settings',      'setup.php');
	api_plugin_register_hook('stream', 'poller_bottom',         'stream_poller_bottom',        'setup.php');
	api_plugin_register_hook('stream', 'run_data_query',        'stream_run_data_query',       'includes/data_query.php');
	api_plugin_register_hook('stream', 'config_form',           'stream_config_form',          'setup.php');
	api_plugin_register_hook('stream', 'api_device_save',       'stream_api_device_save',      'setup.php');
	api_plugin_register_hook('stream', 'host_edit_bottom',      'stream_host_edit_bottom',     'setup.php');
}

/**
 * Uninstalls the Stream plugin.  Cacti drops the plugin's tables and the
 * host.stream_timeout column itself; this removes the plugin's settings,
 * each user's Dashboard settings, and its two data input methods unless
 * data sources still use them.
 * Devices, graphs, data sources and the templates they use are kept, as
 * they hold the data received so far.  Invoked by Cacti's plugin
 * architecture when an administrator uninstalls this plugin from Console >
 * Plugin Management.
 *
 * @return void
 */
function plugin_stream_uninstall() {
	db_execute("DELETE FROM settings
		WHERE name LIKE 'stream\\_%'");

	// Each user's Dashboard layout, filters and refresh interval
	db_execute("DELETE FROM settings_user
		WHERE name LIKE 'stream\\_dashboard\\_%'");

	// The Dashboard's Intropage panels
	require_once(__DIR__ . '/includes/intropage.php');
	stream_intropage_unregister();

	// The plugin's Admin Notifications and the debounce state of their ids
	stream_notifications_unregister();

	// Stream Data and Stream Data (Indexed)
	foreach (array('7ed649bfa9cd627d7482b7700e88db53', '8489967af7ec4addacc6a67ca4e36c16') as $hash) {
		$id = (int) db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array($hash));

		if ($id > 0 && !db_fetch_cell_prepared('SELECT COUNT(*)
			FROM data_template_data
			WHERE data_input_id = ?',
			array($id))) {
			db_execute_prepared('DELETE FROM data_input_fields
				WHERE data_input_id = ?',
				array($id));

			db_execute_prepared('DELETE FROM data_input
				WHERE id = ?',
				array($id));
		}
	}
}

/**
 * Verifies that Cacti supports Stream Devices, which Cacti checks before it
 * installs or enables the plugin, then runs the upgrade check.
 *
 * @return bool False when Cacti lacks Stream Device support.
 */
function plugin_stream_check_config() {
	$error = stream_core_support_error(stream_core_missing());

	if ($error !== '') {
		cacti_log('ERROR: Stream plugin cannot be enabled.  ' . $error, false, 'STREAM');

		if (function_exists('raise_message')) {
			raise_message('stream_core_support', $error, MESSAGE_LEVEL_ERROR);
		}

		return false;
	}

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
 * plugin's INFO file version, or an earlier upgrade did not finish, and if
 * so updates the stored plugin_config record and re-runs the database
 * schema setup (to add any new columns/tables/indexes). The
 * stream_schema_version setting is written only once the upgrade finishes,
 * so an upgrade cut off part way, such as by a request timeout while an
 * index is built, runs again on the next request. One process upgrades at
 * a time. It only runs when the code PHP runs is the version INFO names: a
 * request still running the previous version's code from the opcode cache,
 * or from a copy in progress, leaves the upgrade to a later request instead
 * of recording the new version over the old schema. Runs on plugins.php,
 * index.php, stream.php and every page of the plugin. Called from
 * plugin_stream_check_config()/plugin_stream_upgrade() and from
 * stream_config_arrays() on every relevant page load.
 *
 * @return void
 */
function plugin_stream_check_upgrade() {
	global $config;

	$files = array_merge(array('plugins.php', 'stream.php', 'index.php'), stream_realm_files());
	if (!in_array(basename(get_current_page()), $files)) {
		return;
	}

	require_once($config['base_path'] . '/plugins/stream/includes/database.php');

	$info    = plugin_stream_version();
	$current = $info['version'];
	$old     = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		array('stream'));

	// stream_upgrade_code is only written by code that waits for its own version, so a stamp by older cached code is upgraded again
	if ($current == $old && read_config_option('stream_schema_version', true) == $current && read_config_option('stream_upgrade_code', true) == $current) {
		// A page added without a version change, such as by a development build, would otherwise be refused with a 401
		$realm = md5(implode(',', stream_realm_files()));

		if (read_config_option('stream_realm_files') !== $realm) {
			stream_setup_realm();
			set_config_option('stream_realm_files', $realm);
		}

		return;
	}

	$running = stream_running_versions();

	if ($running['setup'] !== $current || $running['database'] !== $current) {
		if (stream_notify('stream_upgrade_stale_code')) {
			cacti_log(sprintf('NOTE: Stream plugin files are version %s, but PHP still runs the code of version %s (setup.php) and %s (includes/database.php).  The upgrade waits until PHP loads the new code; with opcache.validate_timestamps off, reload PHP-FPM or the web server.', $current, $running['setup'], $running['database']), false, 'STREAM');
		}

		return;
	}

	// Another request is upgrading; this one carries on without waiting
	if (!stream_lock('upgrade', 'cacti_stream_upgrade', 0, 3600)) {
		return;
	}

	// A closed browser tab or a sender that gives up must not stop it part way
	ignore_user_abort(true);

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
	}

	stream_setup_table();

	// Leave the upgrade pending if any class still needs its initial state.
	if (read_config_option('stream_classes_seeded', true) != 'on') {
		stream_unlock('cacti_stream_upgrade');

		return;
	}

	stream_setup_hooks();

	stream_setup_realm();
	set_config_option('stream_realm_files', md5(implode(',', stream_realm_files())));

	// The Dashboard's Intropage panels, registered again with this version's definitions
	require_once(__DIR__ . '/includes/intropage.php');
	stream_intropage_sync(true);

	// The Admin Notifications of this version, replacing the per sender ones earlier versions discovered
	stream_notifications_register();

	// Hooks added by an upgrade start disabled
	if (api_plugin_is_enabled('stream')) {
		api_plugin_enable_hooks('stream');
	}

	// Remove files tombstoned in manifest.json plus the dev-only tests/ tree.
	stream_prune_files();

	// New and changed Stream Data Query files and Device Templates, imported in the background
	require_once(__DIR__ . '/includes/install.php');
	stream_upgrade_resources();

	set_config_option('stream_schema_version', $current);
	set_config_option('stream_upgrade_code', $current);

	stream_unlock('cacti_stream_upgrade');
}

/**
 * The versions of the upgrade code PHP runs: setup.php's, and that of
 * includes/database.php, which holds the schema.  A file PHP still runs
 * from before these versions existed has none, shown as 'unknown'.
 *
 * @return array setup and database.
 */
function stream_running_versions(): array {
	return array(
		'setup'    => STREAM_SETUP_VERSION,
		'database' => defined('STREAM_DATABASE_VERSION') ? (string) STREAM_DATABASE_VERSION : 'unknown',
	);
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
			$menu2[__('Data Streams')]['plugins/stream/stream_dashboard.php'] = __('Dashboard', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_providers.php'] = __('Providers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_receivers.php'] = __('Receivers', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_devices.php']   = __('Devices', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_data_sources.php'] = __('Data Sources', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_templates.php'] = __('Templates', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_rules.php']     = __('Device Rules', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_metrics.php']   = __('Device Metrics', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_classes.php']   = __('Classes', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_metrics_inbound.php'] = __('All Metrics', 'stream');
			$menu2[__('Data Streams')]['plugins/stream/stream_api_keys.php']  = __('API Keys', 'stream');

			// The gNMI Gateways, in a menu of their own directly below Data Streams
			$menu2[__('Metric Gateways', 'stream')]['plugins/stream/stream_gnmi_gateways.php']    = __('Gateways', 'stream');
			$menu2[__('Metric Gateways', 'stream')]['plugins/stream/stream_gnmi_devices.php']     = __('Devices', 'stream');
			$menu2[__('Metric Gateways', 'stream')]['plugins/stream/stream_gnmi_credentials.php'] = __('Credentials', 'stream');
		}
	}
	$menu = $menu2;

	if (function_exists('auth_augment_roles')) {
		auth_augment_roles(__('System Administration'), stream_realm_files());
	}

	$menu_glyphs[__('Data Streams', 'stream')] = 'fa fa-water';
	$menu_glyphs[__('Metric Gateways', 'stream')] = 'fa fa-network-wired';

	/* we will update this for SIGHUP handling in the future. */
	$stream_sighup_settings = array(
		'stream_host_automation',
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
	$nav['stream_dashboard.php:'] = array(
		'title' => __('Data Streams Dashboard', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_dashboard.php',
		'level' => '0'
	);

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

	$nav['stream_data_sources.php:'] = array(
		'title' => __('Stream Data Sources', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_data_sources.php',
		'level' => '0'
	);

	$nav['stream_rules.php:'] = array(
		'title' => __('Stream Device Rules', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_rules.php',
		'level' => '0'
	);

	$nav['stream_rules.php:edit'] = array(
		'title' => __('(edit)', 'stream'),
		'mapping' => 'index.php:,stream_rules.php:',
		'url' => 'stream_rules.php',
		'level' => '1'
	);

	$nav['stream_rules.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_rules.php:',
		'url' => 'stream_rules.php',
		'level' => '1'
	);

	$nav['stream_metrics.php:'] = array(
		'title' => __('Stream Device Metrics', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_metrics.php',
		'level' => '0'
	);

	$nav['stream_classes.php:'] = array(
		'title' => __('Stream Classes', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_classes.php',
		'level' => '0'
	);

	$nav['stream_classes.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_classes.php:',
		'url' => 'stream_classes.php',
		'level' => '1'
	);

	$nav['stream_metrics_inbound.php:'] = array(
		'title' => __('All Stream Metrics', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_metrics_inbound.php',
		'level' => '0'
	);

	$nav['stream_metrics_inbound.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_metrics_inbound.php:',
		'url' => 'stream_metrics_inbound.php',
		'level' => '1'
	);

	$nav['stream_api_keys.php:'] = array(
		'title' => __('Stream API Keys', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_api_keys.php',
		'level' => '0'
	);

	$nav['stream_api_keys.php:edit'] = array(
		'title' => __('(edit)', 'stream'),
		'mapping' => 'index.php:,stream_api_keys.php:',
		'url' => 'stream_api_keys.php',
		'level' => '1'
	);

	$nav['stream_api_keys.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_api_keys.php:',
		'url' => 'stream_api_keys.php',
		'level' => '1'
	);

	$nav['stream_gnmi_gateways.php:'] = array(
		'title' => __('gNMI Gateways', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_gnmi_gateways.php',
		'level' => '0'
	);

	$nav['stream_gnmi_gateways.php:edit'] = array(
		'title' => __('(edit)', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_gateways.php:',
		'url' => 'stream_gnmi_gateways.php',
		'level' => '1'
	);

	$nav['stream_gnmi_gateways.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_gateways.php:',
		'url' => 'stream_gnmi_gateways.php',
		'level' => '1'
	);

	$nav['stream_gnmi_credentials.php:'] = array(
		'title' => __('gNMI Gateway Credentials', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_gnmi_credentials.php',
		'level' => '0'
	);

	$nav['stream_gnmi_credentials.php:edit'] = array(
		'title' => __('(edit)', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_credentials.php:',
		'url' => 'stream_gnmi_credentials.php',
		'level' => '1'
	);

	$nav['stream_gnmi_credentials.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_credentials.php:',
		'url' => 'stream_gnmi_credentials.php',
		'level' => '1'
	);

	$nav['stream_gnmi_devices.php:'] = array(
		'title' => __('gNMI Gateway Devices', 'stream'),
		'mapping' => 'index.php:',
		'url' => 'stream_gnmi_devices.php',
		'level' => '0'
	);

	$nav['stream_gnmi_devices.php:edit'] = array(
		'title' => __('(edit)', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_devices.php:',
		'url' => 'stream_gnmi_devices.php',
		'level' => '1'
	);

	$nav['stream_gnmi_devices.php:actions'] = array(
		'title' => __('Actions', 'stream'),
		'mapping' => 'index.php:,stream_gnmi_devices.php:',
		'url' => 'stream_gnmi_devices.php',
		'level' => '1'
	);

	$nav['stream_receivers.php:'] = array(		'title' => __('Stream Receivers', 'stream'),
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
	global $config, $settings, $tabs;

	include_once($config['base_path'] . '/plugins/stream/includes/status.php');

	$temp = array(
		'stream_header' => array(
			'method' => 'spacer',
			'friendly_name' => __('Stream Settings', 'stream'),
		),
		'stream_host_automation' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enable Device Automation', 'stream'),
			'description' => __('If you wish Stream Devices to be added to Cacti, check this checkbox.  Data Streams > Device Rules decide the Device Template, Site, Location and other values of new Devices, or ignore senders.', 'stream'),
			'default' => 'on'
		),
		'stream_max_new_devices' => array(
			'method' => 'textbox',
			'friendly_name' => __('Maximum New Devices per Hour', 'stream'),
			'description' => __('The most Stream Devices Device Automation creates in an hour, so a sender inventing Device names cannot flood Cacti with Devices and Graphs.  Senders over the limit wait until the hour has passed.  0 means no limit.', 'stream'),
			'default' => '0',
			'max_length' => '6',
			'size' => '6'
		),
		'stream_graph_automation' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Create Graphs from Stream Data', 'stream'),
			'description' => __('Create a Device\'s graphs once the data they show arrives, whatever its Device Template lists: a Stream Data graph when a field of each of its data sources has been received, and the graphs of a Stream Data Query for each instance that reports.  A graph that is deleted is not created again.  The Stream poller creates them on the main server, a few hundred Devices per polling cycle.', 'stream'),
			'default' => 'on'
		),
		'stream_gnmi_self_register' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Let gNMI Gateways Register Themselves', 'stream'),
			'description' => __('Let a gNMI Gateway register with any Data Streams API Key, not only one Cacti created for it on Metric Gateways > Gateways.  It waits Disabled until an administrator Enables it.', 'stream'),
			'default' => ''
		),
		'stream_gnmi_seal_passwords' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Seal gNMI Gateway Device Passwords', 'stream'),
			'description' => __('Give gNMI Gateways their devices\' passwords sealed to each gateway\'s own key even over HTTPS.  Cacti keeps every password encrypted and seals it again whenever a gateway\'s key changes, so none has to be entered again.  Gateways asking over plain HTTP, or reading the Cacti database, always get sealed passwords.', 'stream'),
			'default' => ''
		),
		'stream_class_default' => array(
			'method' => 'drop_array',
			'friendly_name' => __('New Classes', 'stream'),
			'description' => __('Whether a class a Device reports for the first time, such as cpu or mysql_perf_schema, is collected when no Device Rule decides it.  The metrics of a Disabled class still arrive and show on Data Streams > Device Metrics, but no graphs or data sources are created for them.  Enable or Disable classes for each Device on Data Streams > Devices, and for the Devices a rule matches on the rule\'s Classes tab.', 'stream'),
			'default' => 'disabled',
			'array' => array(
				'disabled' => __('Disabled until Enabled', 'stream'),
				'enabled'  => __('Enabled', 'stream'),
			)
		),
		'stream_metrics_retention' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Keep Latest Metric Values', 'stream'),
			'description' => __('The latest value of every metric is kept for the Devices, Device Metrics, All Metrics and data query pages.  Values that stop arriving are removed after this long.  An instance of a Stream Data Query that stops reporting loses its index then, and its graphs become orphans, as an SNMP index that disappears does.', 'stream'),
			'default' => '86400',
			'array' => stream_metrics_retention_options()
		),
		'stream_poller_output' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Pass Stream Values to Threshold Plugins', 'stream'),
			'description' => __('Hand every value written to a Stream data source to the plugins that read polled values, such as thold, as Cacti\'s poller does.  Uncheck to save the work on busy systems without such plugins.', 'stream'),
			'default' => 'on'
		),
		'stream_down_timeout' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Stream Device Down Timeout', 'stream'),
			'description' => __('A Stream Device is down when no data has arrived from it for this long.  Each Device can override it.  As for polled Devices, the Ping Failure and Recovery Counts under Settings > Poller then apply, one check per polling cycle.  A polled Device with senders attached and a Stream Availability of And or Or uses it to decide whether its Stream data is silent.', 'stream'),
			'default' => '300',
			'array' => stream_timeout_options()
		),
		'stream_attach_header' => array(
			'method' => 'spacer',
			'friendly_name' => __('Existing Devices', 'stream'),
		),
		'stream_attach' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Attach to Existing Devices', 'stream'),
			'description' => __('A new sender whose name matches a Device that is not a Stream Device, such as an SNMP polled router that also streams telemetry, stores its data on that Device instead of a Stream Device of its own.  The Device keeps its Device Template, availability method and Data Collector, and gets the data queries of the sender\'s Device Template.  A hostname or SNMP System Name also matches as the first part of a fully qualified name.  When several Devices match, none is chosen.  Device Rules can attach senders by other names.  Attaching is part of Device Automation and only happens while it is enabled.', 'stream'),
			'default' => 'off',
			'array' => array(
				'off'      => __('Never, Only Stream Devices', 'stream'),
				'hostname' => __('By Hostname or Address', 'stream'),
				'extended' => __('By Hostname, Address, Description or SNMP System Name', 'stream'),
			)
		),
		'stream_attach_duplicates' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Create Duplicate Interface Graphs', 'stream'),
			'description' => __('When a sender attaches to a Device that already has SNMP interface graphs, automation leaves out the sender\'s interface graphs, which would repeat them.  Their data queries are still added, so the graphs can be created on the Create Graphs page.  Check to have automation create them too.', 'stream'),
			'default' => ''
		),
		'stream_collector_header' => array(
			'method' => 'spacer',
			'friendly_name' => __('Data Collectors', 'stream'),
		),
		'stream_auto_move' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Move Stream Devices Automatically', 'stream'),
			'description' => __('A Stream Device belongs to the Data Collector whose Stream receiver gets its data, and cannot be moved by hand.  When its sender starts reporting to another Data Collector, move the Device there.  Uncheck to have such Devices flagged on Data Streams > Devices instead.', 'stream'),
			'default' => 'on'
		),
		'stream_move_limit' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Moves per Day', 'stream'),
			'description' => __('A Device that moves this many times in a day stops moving and needs attention, as its sender keeps changing Data Collectors.', 'stream'),
			'default' => '3',
			'array' => array(1 => '1', 2 => '2', 3 => '3', 5 => '5', 10 => '10')
		),
		'stream_escalation_email' => array(
			'method' => 'textbox',
			'friendly_name' => __('Escalation Email', 'stream'),
			'description' => __('Comma separated email addresses told when a Stream Device needs attention, such as a sender reporting to two Data Collectors at once.  Leave empty to only log it.', 'stream'),
			'default' => '',
			'max_length' => '255',
			'size' => '60'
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
 * Hook implementation for Cacti's 'config_form' hook.  Adds the Stream
 * Device Down Timeout to the Device form, after the Availability Method.
 *
 * @return void
 */
function stream_config_form() {
	global $config, $fields_host_edit;

	include_once($config['base_path'] . '/plugins/stream/includes/status.php');

	$default = read_config_option('stream_down_timeout');
	$options = stream_timeout_options();
	$label   = isset($options[$default]) ? $options[$default] : $options[300];

	$field = array(
		'method' => 'drop_array',
		'friendly_name' => __('Stream Device Down Timeout', 'stream'),
		'description' => __('A Stream Device is down when no data has arrived from it for this long.  On a polled Device that senders also feed, their data sources are silent after this long, which thold shows as unavailable, and its Stream Availability decides whether that also makes the Device down.', 'stream'),
		'value' => '|arg1:stream_timeout|',
		'default' => '0',
		'array' => array(0 => __('Stream Setting (%s)', $label, 'stream')) + $options,
	);

	$fields = array();

	$availability = stream_availability_supported() ? array(
		'method' => 'drop_array',
		'friendly_name' => __('Stream Availability', 'stream'),
		'description' => __('How the Stream data of a polled Device that senders are attached to combines with its Downed Device Detection.  And: the Device is down when its own check fails or no Stream data has arrived for the Stream Device Down Timeout.  Or: the Device is up while either its own check passes or its Stream data arrives.  None: only its own check counts.  Attaching a sender sets And.', 'stream'),
		'value' => '|arg1:stream_availability|',
		'default' => STREAM_AVAIL_NONE,
		'array' => stream_availability_options(),
	) : array();

	foreach ($fields_host_edit as $name => $value) {
		$fields[$name] = $value;

		if ($name == 'availability_method') {
			if (cacti_sizeof($availability)) {
				$fields['stream_availability'] = $availability;
			}

			$fields['stream_timeout'] = $field;
		}
	}

	if (!isset($fields['stream_timeout'])) {
		$fields['stream_timeout'] = $field;
	}

	$fields_host_edit = $fields;
}

/**
 * Hook implementation for Cacti's 'api_device_save' filter.  Saves the
 * Stream Device Down Timeout and Stream Availability from the Device form.
 *
 * @param array $save The Device being saved.
 *
 * @return array The Device with its timeout.
 */
function stream_api_device_save($save) {
	global $config;

	include_once($config['base_path'] . '/plugins/stream/includes/status.php');

	// A Stream Device created by a receiver gets its Device Template without Cacti's graph automation
	if (empty($save['id']) && function_exists('stream_device_template_pending') && stream_device_template_pending() > 0) {
		$save['host_template_id'] = stream_device_template_pending();
	}

	// Only the Device form sets it; other callers, such as stream.php, must not take it from a request
	if (basename(get_current_page()) == 'host.php' && isset_request_var('stream_timeout')) {
		$save['stream_timeout'] = form_input_validate(get_nfilter_request_var('stream_timeout'), 'stream_timeout', '^[0-9]+\z', true, 3);
	}

	if (basename(get_current_page()) == 'host.php' && isset_request_var('stream_availability') && stream_availability_supported()) {
		$save['stream_availability'] = form_input_validate(get_nfilter_request_var('stream_availability'), 'stream_availability', '^[0-2]\z', false, 3);
	}

	return $save;
}

/**
 * Hook implementation for Cacti's 'host_edit_bottom' hook.  Shows the Stream
 * Device Down Timeout for Stream Devices, and for polled Devices that Stream
 * senders are attached to.
 *
 * @return void
 */
function stream_host_edit_bottom() {
	$attached = isset_request_var('id') && db_fetch_cell_prepared('SELECT COUNT(*)
		FROM stream_host_links
		WHERE host_id = ?',
		array(get_filter_request_var('id'))) > 0;

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	$(function() {
		function streamTimeoutRow() {
			var stream = $('#availability_method').val() == '<?php print AVAIL_STREAM; ?>';

			// A Stream Device's status comes from its Stream data alone, so Stream Availability does not apply
			$('#row_stream_availability').toggle(!stream);
			$('#row_stream_timeout').toggle(<?php print $attached ? 'true' : 'false'; ?> || stream || ($('#stream_availability').val() || '0') != '0');
		}

		$('#availability_method, #stream_availability').on('change', streamTimeoutRow);
		streamTimeoutRow();
	});
	</script>
	<?php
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

	$extra_args = ' -q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/stream/poller_stream.php');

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
 * Removes files and directories that a previous version of this plugin
 * shipped but that have since moved or been deleted, using the tombstone
 * and whitelist lists in manifest.json. Whitelisted (user-data) paths and
 * any VCS metadata (.git*) are never touched; the dev-only tests/ tree is
 * removed. Any path that resolves outside the plugin directory (a tampered
 * manifest.json) is refused, and any file/directory that cannot be removed
 * (e.g. read-only) is reported to the Cacti log. Any top-level entry that is
 * neither expected nor a tombstone nor whitelisted is logged to the Cacti
 * log and left in place. Called on a plugin version change.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to resolve
 *                       the plugin directory.
 */
function stream_prune_files(): void {
	global $config;

	$plugin_dir    = $config['base_path'] . '/plugins/stream';
	$manifest_path = $plugin_dir . '/manifest.json';

	if (!is_readable($manifest_path)) {
		return;
	}

	$manifest = json_decode((string) file_get_contents($manifest_path), true);

	if (!is_array($manifest)) {
		cacti_log('WARNING: stream manifest.json could not be parsed; skipping file prune', false, 'STREAM');

		return;
	}

	$tombstones = isset($manifest['tombstones']) && is_array($manifest['tombstones']) ? $manifest['tombstones'] : [];
	$expected   = isset($manifest['expected'])   && is_array($manifest['expected'])   ? $manifest['expected']   : [];
	$whitelist  = isset($manifest['whitelist'])  && is_array($manifest['whitelist'])  ? $manifest['whitelist']  : [];

	$protected = function (string $rel) use ($whitelist): bool {
		if (strncmp($rel, '.git', 4) === 0 || strncmp($rel, '.md', 3) === 0) {
			return true;
		}

		foreach ($whitelist as $entry) {
			$entry = trim((string) $entry, '/');

			if ($entry !== '' && ($rel === $entry
				|| strncmp($rel, $entry . '/', strlen($entry) + 1) === 0
				|| strncmp($entry, $rel . '/', strlen($rel) + 1) === 0)) {
				return true;
			}
		}

		return false;
	};

	// Security: resolve the plugin directory so a tampered manifest.json
	// cannot steer the prune outside of it.
	$plugin_real = realpath($plugin_dir);

	// Remove tombstoned (moved/deleted) paths plus the dev-only tests/
	// tree and the phpunit.xml test configuration.
	$remove   = $tombstones;
	$remove[] = 'tests/';
	$remove[] = 'phpunit.xml';

	foreach ($remove as $rel) {
		$rel = trim((string) $rel, '/');

		if ($rel === '' || $protected($rel)) {
			continue;
		}

		// A tombstone must never contain '.'/'..' segments; a tampered manifest
		// could use them to escape the plugin directory or target its root.
		$segments = explode('/', $rel);

		if (in_array('.', $segments, true) || in_array('..', $segments, true)) {
			cacti_log(sprintf('WARNING: stream prune refused to remove %s: path contains a traversal segment (tampered manifest.json?)', $rel), false, 'STREAM');

			continue;
		}

		$path = $plugin_dir . '/' . $rel;

		if (!is_link($path) && !file_exists($path)) {
			continue;
		}

		// Refuse any path that, after resolving symlinks and ../ segments,
		// escapes the plugin directory (protects user data from a tampered
		// manifest.json).
		$anchor = is_link($path) ? dirname($path) : $path;
		$real   = realpath($anchor);

		if ($real === false || ($real !== $plugin_real && strncmp($real, $plugin_real . DIRECTORY_SEPARATOR, strlen((string) $plugin_real) + 1) !== 0)) {
			cacti_log(sprintf('WARNING: stream prune refused to remove %s: path resolves outside the plugin directory (tampered manifest.json?)', $rel), false, 'STREAM');

			continue;
		}

		if (is_dir($path) && !is_link($path)) {
			$removed = stream_rmtree($path);
		} else {
			$removed = @unlink($path);
		}

		if (!$removed) {
			cacti_log(sprintf('WARNING: stream upgrade could not remove %s (check file/directory permissions)', $rel), false, 'STREAM');
		}
	}

	// Surface any top-level entry the manifest does not account for.
	$known = [];

	foreach (array_merge($expected, $tombstones) as $entry) {
		$top = explode('/', trim((string) $entry, '/'))[0];

		if ($top !== '') {
			$known[$top] = true;
		}
	}

	$entries = scandir($plugin_dir);

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml' || $protected($entry) || isset($known[$entry])) {
			continue;
		}

		cacti_log(sprintf('WARNING: stream upgrade found a file/directory not described in manifest.json: %s (left in place)', $entry), false, 'STREAM');
	}
}

/**
 * Recursively deletes a directory and its contents. Symlinks are removed
 * without being followed. Helper for stream_prune_files().
 *
 * @param string $dir Absolute path to the directory to remove.
 *
 * @return bool True if the directory and everything under it was removed;
 *              false if any entry could not be deleted.
 */
function stream_rmtree(string $dir): bool {
	$entries = scandir($dir);
	$ok      = true;

	foreach (($entries !== false ? $entries : []) as $entry) {
		if ($entry === '.' || $entry === '..') {
			continue;
		}

		$path = $dir . '/' . $entry;

		if (is_dir($path) && !is_link($path)) {
			if (!stream_rmtree($path)) {
				$ok = false;
			}
		} elseif (!@unlink($path)) {
			$ok = false;
		}
	}

	if (!@rmdir($dir)) {
		$ok = false;
	}

	return $ok;
}
