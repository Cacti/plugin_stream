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
 * Unit coverage for stream_config_arrays(), stream_draw_navigation_text(),
 * and stream_config_settings() in setup.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
});

beforeEach(function () {
	$GLOBALS['__test_db_calls']                     = array();
	$GLOBALS['__test_current_page']                 = 'graphs.php';
	$GLOBALS['__test_auth_augment_roles_calls']      = array();
	$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
});

it('splices the Data Streams submenu in right after Data Collection', function () {
	global $menu, $menu_glyphs;

	$menu = array(
		__('Console')          => array(),
		__('Data Collection')  => array(),
		__('Utilities')        => array(),
	);

	stream_config_arrays();

	$keys = array_keys($menu);

	expect(array_search(__('Data Streams'), $keys))
		->toBe(array_search(__('Data Collection'), $keys) + 1);

	expect($menu[__('Data Streams')])->toHaveKey('plugins/stream/stream_providers.php');
	expect(array_key_first($menu[__('Data Streams')]))->toBe('plugins/stream/stream_dashboard.php');

	// The gNMI Gateway pages have a menu of their own, directly below Data Streams
	$sections = array_keys($menu);

	expect($sections[array_search(__('Data Streams'), $sections, true) + 1])->toBe(__('Metric Gateways', 'stream'))
		->and($menu[__('Metric Gateways', 'stream')])->toBe(array(
			'plugins/stream/stream_gnmi_gateways.php'    => 'Gateways',
			'plugins/stream/stream_gnmi_devices.php'     => 'Devices',
			'plugins/stream/stream_gnmi_credentials.php' => 'Credentials',
		))
		->and($menu[__('Data Streams')])->not->toHaveKey('plugins/stream/stream_gnmi_gateways.php');
	expect($menu_glyphs[__('Data Streams', 'stream')])->toBe('fa fa-water');
});

it('augments roles with every stream admin page', function () {
	global $menu;

	$menu = array(__('Data Collection') => array());

	stream_config_arrays();

	expect($GLOBALS['__test_auth_augment_roles_calls'])->toHaveCount(1);
	expect($GLOBALS['__test_auth_augment_roles_calls'][0]['files'])->toEqualCanonicalizing(array(
		'stream_dashboard.php',
		'stream_receivers.php',
		'stream_providers.php',
		'stream_templates.php',
		'stream_devices.php',
		'stream_data_sources.php',
		'stream_rules.php',
		'stream_metrics.php',
		'stream_classes.php',
		'stream_metrics_inbound.php',
		'stream_api_keys.php',
		'stream_gnmi_gateways.php',
		'stream_gnmi_devices.php',
		'stream_gnmi_credentials.php',
	));
});

it('adds the stream breadcrumb entries without disturbing existing ones', function () {
	$nav = stream_draw_navigation_text(array('other.php:' => array('title' => 'Other')));

	expect($nav)->toHaveKey('other.php:');
	expect($nav)->toHaveKey('stream_providers.php:');
	expect($nav)->toHaveKey('stream_receivers.php:');
	expect($nav)->toHaveKey('stream_gnmi_gateways.php:edit');
	expect($nav)->toHaveKey('stream_gnmi_devices.php:actions');
});

it('adds the Stream settings tab and options when no settings exist yet', function () {
	global $tabs, $settings;

	$tabs     = array();
	$settings = array();

	stream_config_settings();

	expect($tabs['stream'])->toBe('Stream');
	expect($settings['stream'])->toHaveKey('stream_host_automation');
});

it('merges into an existing stream settings array without clobbering it', function () {
	global $tabs, $settings;

	$tabs     = array();
	$settings = array('stream' => array('other_setting' => array('friendly_name' => 'Other')));

	stream_config_settings();

	expect($settings['stream'])->toHaveKey('other_setting');
	expect($settings['stream'])->toHaveKey('stream_host_automation');
});
