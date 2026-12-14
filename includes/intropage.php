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

/*
 * Intropage integration: the main Data Streams Dashboard cards are
 * registered as Intropage panels through Intropage's registration API. They
 * register on install and upgrade, re-sync from the main server's Stream
 * poller (hash-checked, so cheap when nothing changed) and unregister on
 * uninstall. Intropage includes this file to call stream_intropage_update(),
 * which renders the card body for the panel from the dashboard's cached data.
 * A panel shows its card only to a user with the Data Stream Administration
 * realm, which guards the Dashboard itself. Everything here is a no-op when
 * Intropage is not installed.
 */

require_once(__DIR__ . '/dashboard.php');

/*
 * The per-user session caches cleared around each panel render. Intropage's
 * poller renders every user's panels in one process and only switches
 * sess_user_id, so realms and settings older cores cache in the session must
 * not carry over from the previous user.
 */
const STREAM_INTROPAGE_SESSION_KEYS = array(
	'sess_user_realms',
	'sess_user_config_array',
	'sess_config_array',
	'sess_auth_names',
	'sess_tree_perms',
	'sess_simple_perms',
	'sess_simple_template_perms',
	'selected_theme',
	'sess_user_language',
	'sess_user_perms_key',
);

/**
 * The Dashboard cards offered as Intropage panels.  They show counts, states
 * and trends, and no list that names Devices.
 *
 * @return array The card keys.
 */
function stream_intropage_cards(): array {
	return array('overview', 'devices', 'freshness', 'receivers', 'series_trend', 'data_sources');
}

/**
 * The Intropage panel definitions, one per offered card.
 *
 * @return array The definitions.
 */
function stream_intropage_panels(): array {
	$cards  = stream_dashboard_cards();
	$panels = array();

	foreach (stream_intropage_cards() as $key) {
		$title = $cards[$key]['title'];

		$panels[] = array(
			'panel_id'     => 'stream_dash_' . $key,
			'plugin'       => 'stream',
			// Intropage limits these in bytes, and shows the name after "Stream - "; a longer translation would be refused, so it is cut on a character boundary
			'name'         => mb_strcut($title, 0, 30, 'UTF-8'),
			'description'  => mb_strcut(__('The %s card of the Data Streams Dashboard.', $title, 'stream'), 0, 200, 'UTF-8'),
			'class'        => 'stream',
			// PANEL_USER: each user's panel is rendered for that user, so the realm is checked per user
			'level'        => 1,
			'width'        => $cards[$key]['span'] > 4 ? 'half-panel' : 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'update_func'  => 'stream_intropage_update',
			'include_file' => 'plugins/stream/includes/intropage.php',
			'enabled'      => true,
		);
	}

	return $panels;
}

/**
 * The sync state of a set of panel definitions: a hash of the definitions
 * and the installed plugin version.
 *
 * @param array $panels The definitions.
 *
 * @return string The hash.
 */
function stream_intropage_hash(array $panels): string {
	$version = (string) db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		array('stream'));

	return hash('sha256', (string) json_encode($panels) . '|' . $version);
}

/**
 * Loads Intropage's registration API from its plugin directory when it is not
 * loaded yet: Intropage's setup.php provides it only when it was included,
 * which a poller run or a disabled Intropage may not have done.
 *
 * @param bool $enabled_only Load it only while Intropage is enabled.
 *
 * @return bool Whether the API is available.
 */
function stream_intropage_load_api(bool $enabled_only): bool {
	global $config;

	$file = $config['base_path'] . '/plugins/intropage/includes/registration.php';

	if (!function_exists('intropage_register_panel') && (!$enabled_only || api_plugin_is_enabled('intropage')) && file_exists($file)) {
		include_once($file);
	}

	return function_exists('intropage_register_panel');
}

/**
 * Registers the panels with Intropage when their definitions changed since
 * the last sync, the registered panel ids differ from the defined ones, or
 * $force is set, and withdraws panels this plugin registered that are no
 * longer defined.  A panel an administrator disabled in Intropage stays
 * disabled.
 *
 * @param bool $force Register again even when nothing changed.
 *
 * @return void
 */
function stream_intropage_sync(bool $force = false): void {
	if (!stream_intropage_load_api(true)) {
		return;
	}

	$panels     = stream_intropage_panels();
	$hash       = stream_intropage_hash($panels);
	$registered = intropage_get_panel_registrations('stream');
	$defined    = array_column($panels, 'panel_id');
	$present    = array_column($registered, 'panel_id');

	sort($defined);
	sort($present);

	if (!$force && read_config_option('stream_intropage_sync', true) === $hash && $present === $defined) {
		return;
	}

	$synced  = true;
	$enabled = array_column($registered, 'enabled', 'panel_id');

	foreach ($panels as $panel) {
		$panel_id = $panel['panel_id'];

		// Registering a disabled panel again would delete its data and its places on dashboards, so it is updated in place
		if (isset($enabled[$panel_id]) && !$enabled[$panel_id]) {
			unset($panel['panel_id'], $panel['enabled']);

			$result = intropage_update_panel_registration($panel_id, $panel);
		} else {
			$result = intropage_register_panel($panel);
		}

		if ($result !== true) {
			$synced = false;

			cacti_log('WARNING: Unable to register the Intropage panel ' . $panel_id . ': ' . implode(' ', (array) $result), false, 'STREAM');
		}
	}

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $defined, true)) {
			intropage_unregister_panel($row['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('stream_intropage_sync', $hash);
	}
}

/**
 * Withdraws every panel this plugin registered with Intropage and forgets the
 * sync state.
 *
 * @return void
 */
function stream_intropage_unregister(): void {
	// A disabled Intropage still keeps the registrations, so they are withdrawn anyway
	if (stream_intropage_load_api(false) && function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('stream');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		array('stream_intropage_sync'));
}

/**
 * The card a panel renders, or '' for an unknown panel.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return string The card key.
 */
function stream_intropage_card_key(string $panel_id): string {
	$prefix = 'stream_dash_';

	if (strncmp($panel_id, $prefix, strlen($prefix)) !== 0) {
		return '';
	}

	$key = substr($panel_id, strlen($prefix));

	return in_array($key, stream_intropage_cards(), true) ? $key : '';
}

/**
 * Whether a user has the Data Stream Administration realm, which guards the
 * Dashboard.
 *
 * @param int $user_id The user.
 *
 * @return bool True when the user has it.
 */
function stream_intropage_realm_allowed(int $user_id): bool {
	if ($user_id <= 0) {
		return false;
	}

	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND FIND_IN_SET(?, file)',
		array('stream', 'stream_dashboard.php'));

	// Plugin realms are stored in the user tables offset by 100
	return $realm > 0 && (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * Maps a card severity to an Intropage alarm color.
 *
 * @param string $severity up, warn, down or none.
 *
 * @return string red, yellow, green or grey.
 */
function stream_intropage_alarm(string $severity): string {
	switch ($severity) {
		case 'down':
			return 'red';
		case 'warn':
			return 'yellow';
		case 'up':
			return 'green';
	}

	return 'grey';
}

/**
 * The stylesheets of the panels: Intropage loads only Cacti's Card API
 * stylesheets, and the plugin's rules are scoped to its own classes, so they
 * are safe on the Intropage page.
 *
 * @return string The link tags.
 */
function stream_intropage_css(): string {
	global $config;

	$html = '';

	foreach (array('stream.css', 'stream_dashboard.css') as $file) {
		$path  = __DIR__ . '/../css/' . $file;
		$html .= "<link rel='stylesheet' href='" . html_escape($config['url_path'] . 'plugins/stream/css/' . $file . '?v=' . (file_exists($path) ? filemtime($path) : 0)) . "'>";
	}

	return $html;
}

/**
 * Renders a panel: the card's hint and body, without the card chrome, a link
 * to the Dashboard and the alarm.
 *
 * @param string $key The card ('' when unknown).
 *
 * @return array data and alarm.
 */
function stream_intropage_render(string $key): array {
	global $config;

	if ($key === '') {
		return array('data' => stream_intropage_css() . stream_dashboard_empty(__('This Data Streams panel is no longer available.', 'stream')), 'alarm' => 'grey');
	}

	if (!stream_dashboard_ready()) {
		return array('data' => stream_intropage_css() . stream_dashboard_empty(__('The Dashboard is waiting for the Data Streams upgrade to finish.', 'stream')), 'alarm' => 'grey');
	}

	$ctx  = stream_dashboard_context(0, 86400);
	$link = '<a class="streamDashMore" href="' . html_escape($config['url_path'] . 'plugins/stream/stream_dashboard.php') . '">' . __esc('Data Streams Dashboard', 'stream') . ' <i class="fa fa-angle-right" aria-hidden="true"></i></a>';
	$html = stream_intropage_css() . '<div class="streamIntropagePanel"><p class="streamDashHint">' . html_escape(stream_dashboard_hint($key, $ctx)) . '</p>' . stream_dashboard_body($key, $ctx) . $link . '</div>';

	return array('data' => $html, 'alarm' => stream_intropage_alarm(stream_dashboard_severity($key, $ctx)));
}

/**
 * Intropage's update function for every Data Streams panel.  The panel shows
 * the card for all providers over the last day; a user without the Data
 * Stream Administration realm gets a short notice instead.
 *
 * @param array $panel   The Intropage panel (panel_id, id, ...).
 * @param int   $user_id The user the panel is rendered for.
 *
 * @return void
 */
function stream_intropage_update(array $panel, int $user_id): void {
	$saved = $_SESSION ?? array();

	foreach (STREAM_INTROPAGE_SESSION_KEYS as $key) {
		unset($_SESSION[$key]);
	}

	try {
		if (!stream_intropage_realm_allowed($user_id)) {
			$result = array('data' => stream_intropage_css() . stream_dashboard_empty(__('You need the Data Stream Administration permission to view this panel.', 'stream')), 'alarm' => 'grey');
		} else {
			$result = stream_intropage_render(stream_intropage_card_key((string) ($panel['panel_id'] ?? '')));
		}
	} finally {
		$_SESSION = $saved;
	}

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	save_panel_result($panel, $user_id);
}
