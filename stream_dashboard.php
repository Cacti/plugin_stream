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
 * Data Streams > Dashboard: cards of what the senders, Receivers, Stream
 * Devices, series, data sources and the Stream poller are doing.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/dashboard.php');

$filters = array(
	'provider' => array(
		'filter'  => FILTER_VALIDATE_INT,
		'default' => (string) (int) read_user_setting('stream_dashboard_provider', 0)
	),
	'span' => array(
		'filter'  => FILTER_VALIDATE_INT,
		'default' => (string) (int) read_user_setting('stream_dashboard_span', 86400)
	),
);

validate_store_request_vars($filters, 'sess_stream_dashboard');

$provider = (int) get_request_var('provider');
$span     = (int) get_request_var('span');

if ($provider < 0 || ($provider > 0 && !isset(stream_dashboard_providers()[$provider]))) {
	$provider = 0;
}

if (!isset(stream_dashboard_spans()[$span])) {
	$span = 86400;
}

// Its tables are created by the plugin's upgrade, which a request still running the old code leaves to a later one
if (!stream_dashboard_ready()) {
	$message = __('The Dashboard is waiting for the Data Streams upgrade to finish.  Reload this page in a few seconds.', 'stream');

	if (get_request_var('action') != '') {
		stream_dashboard_json(array('error' => $message));

		exit;
	}

	top_header();

	html_start_box(__('Data Streams Dashboard', 'stream'), '100%', '', '3', 'center', '');
	print '<tr><td><em>' . html_escape($message) . '</em></td></tr>';
	html_end_box();

	bottom_footer();

	exit;
}

switch (get_request_var('action')) {
	case 'card':
		stream_dashboard_json(stream_dashboard_ajax_card($provider, $span));

		break;
	case 'layout':
		stream_dashboard_json(stream_dashboard_ajax_layout());

		break;
	case 'refresh':
		stream_dashboard_json(stream_dashboard_ajax_refresh());

		break;
	default:
		set_user_setting('stream_dashboard_provider', $provider);
		set_user_setting('stream_dashboard_span', $span);

		top_header();

		stream_dashboard_page($provider, $span, stream_dashboard_refresh_setting());

		bottom_footer();
}

/**
 * Sends a JSON document.
 *
 * @param array $data The document.
 *
 * @return void
 */
function stream_dashboard_json(array $data): void {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');

	print json_encode($data);
}

/**
 * The current user's auto-refresh interval.
 *
 * @return int Seconds, 0 for none.
 */
function stream_dashboard_refresh_setting(): int {
	$refresh = (int) read_user_setting('stream_dashboard_refresh', 0);

	return isset(stream_dashboard_refresh_intervals()[$refresh]) ? $refresh : 0;
}

/**
 * AJAX: one card, for refresh, Add Card and refresh all.
 *
 * @param int $provider The provider, or 0 for all.
 * @param int $span     The timespan.
 *
 * @return array card and html, or error.
 */
function stream_dashboard_ajax_card(int $provider, int $span): array {
	if (!stream_request_is_post()) {
		return array('error' => __('Invalid request.', 'stream'));
	}

	$key = (string) get_nfilter_request_var('card');

	if (!isset(stream_dashboard_cards()[$key])) {
		return array('error' => __('Unknown card.', 'stream'));
	}

	$expanded = get_nfilter_request_var('expanded') === '1';

	return array('card' => $key, 'html' => stream_dashboard_render_card($key, stream_dashboard_context($provider, $span), $expanded));
}

/**
 * AJAX: stores the current user's layout.
 *
 * @return array ok, or error.
 */
function stream_dashboard_ajax_layout(): array {
	if (!stream_request_is_post()) {
		return array('error' => __('Invalid request.', 'stream'));
	}

	$layout = stream_dashboard_layout_posted(json_decode((string) get_nfilter_request_var('layout'), true), array_keys(stream_dashboard_cards()));
	$value  = (string) json_encode($layout);

	if (strlen($value) > 2000) {
		return array('error' => __('The layout is too large to save.', 'stream'));
	}

	set_user_setting('stream_dashboard_layout', $value);

	return array('ok' => true);
}

/**
 * AJAX: stores the current user's auto-refresh interval.
 *
 * @return array ok, or error.
 */
function stream_dashboard_ajax_refresh(): array {
	if (!stream_request_is_post()) {
		return array('error' => __('Invalid request.', 'stream'));
	}

	$refresh = (string) get_nfilter_request_var('refresh');

	if (!preg_match('/^[0-9]+$/', $refresh) || !isset(stream_dashboard_refresh_intervals()[(int) $refresh])) {
		return array('error' => __('Invalid refresh interval.', 'stream'));
	}

	set_user_setting('stream_dashboard_refresh', (int) $refresh);

	return array('ok' => true);
}
