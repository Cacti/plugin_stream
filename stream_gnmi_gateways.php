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
 * Data Streams > Interface Gateways: the gateways that registered themselves,
 * through stream.php with an API Key or straight into the database, and
 * stream gNMI telemetry to Cacti.  A gateway's page lists its devices and
 * their status, and adds devices to it.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/gnmi.php');

$gateway_actions = array(
	1 => __('Enable', 'stream'),
	2 => __('Disable', 'stream'),
	3 => __('Delete', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Saving and the bulk actions change what gateways stream, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_gnmi_gateways.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			gnmi_gateway_save();
		} else {
			gnmi_gateway_actions();
		}

		break;
	case 'edit':
		top_header();

		gnmi_gateway_edit();

		bottom_footer();

		break;
	default:
		top_header();

		gnmi_gateways();

		bottom_footer();

		break;
}

/**
 * The status of a gateway, as label and CSS class.
 *
 * @param array $gateway The gateway.
 *
 * @return string The status HTML.
 */
function gnmi_gateway_status_html(array $gateway): string {
	if ($gateway['enabled'] != 'on') {
		return "<span class='deviceDisabled'>" . __('Disabled', 'stream') . '</span>';
	}

	if (!stream_gnmi_gateway_online($gateway)) {
		return "<span class='deviceDown'>" . __('Offline', 'stream') . '</span>';
	}

	if ((int) $gateway['backlog'] > 0) {
		return "<span class='deviceRecovering'>" . __('Online, Sending Backlog', 'stream') . '</span>';
	}

	return "<span class='deviceUp'>" . __('Online', 'stream') . '</span>';
}

/**
 * Saves a gateway's name, notes and whether it is enabled.
 *
 * @return void
 */
function gnmi_gateway_save() {
	$id    = (int) get_filter_request_var('id');
	$name  = trim((string) form_input_validate(get_nfilter_request_var('name'), 'name', '^[^\x00-\x1F]{1,100}\z', false, 3));
	$notes = substr(trim((string) get_nfilter_request_var('notes')), 0, 255);

	if (!db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_gnmi_gateways WHERE id = ?', array($id))) {
		raise_message(2);
		header('Location: stream_gnmi_gateways.php?header=false');

		return;
	}

	if (is_error_message()) {
		header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);

		return;
	}

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET name = ?, notes = ?, enabled = ?
		WHERE id = ?',
		array($name, $notes, isset_request_var('enabled') ? 'on' : '', $id));

	raise_message(1);

	header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);
}

/**
 * Confirms and runs the bulk actions on gateways.
 *
 * @return void
 */
function gnmi_gateway_actions() {
	global $gateway_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			switch (get_nfilter_request_var('drp_action')) {
				case '1':
					stream_gnmi_gateways_enable($selected, true);

					break;
				case '2':
					stream_gnmi_gateways_enable($selected, false);

					break;
				case '3':
					stream_gnmi_gateways_delete($selected);

					break;
			}
		}

		header('Location: stream_gnmi_gateways.php?header=false');

		exit;
	}

	$list  = '';
	$items = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$list   .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM stream_gnmi_gateways WHERE id = ?', array($matches[1]))) . '</li>';
			$items[] = $matches[1];
		}
	}

	$action = get_nfilter_request_var('drp_action');

	$prompts = array(
		1 => __('Click \'Continue\' to Enable the following gNMI Gateways.  They start streaming from their Enabled devices again.', 'stream'),
		2 => __('Click \'Continue\' to Disable the following gNMI Gateways.  They end every subscription, so their devices stop streaming, disconnect, and their data is refused until they are Enabled.', 'stream'),
		3 => __('Click \'Continue\' to delete the following gNMI Gateways and their devices.  A gateway still running registers again and, finding none of its devices, ends their subscriptions and disconnects.  Disable a gateway to keep it from streaming instead.', 'stream'),
	);

	if (!cacti_sizeof($items) || !isset($prompts[$action])) {
		raise_message(40);
		header('Location: stream_gnmi_gateways.php?header=false');

		exit;
	}

	top_header();

	form_start('stream_gnmi_gateways.php');

	html_start_box($gateway_actions[$action], '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompts[$action] . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . html_escape(serialize($items)) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape($action) . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($gateway_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * A gateway's page: its registration, its settings, and its devices with
 * their status.
 *
 * @return void
 */
function gnmi_gateway_edit() {
	$id      = (int) get_filter_request_var('id');
	$gateway = db_fetch_row_prepared('SELECT g.*, IFNULL(ak.name, "") AS key_name, ' . stream_gnmi_online_sql('g') . ' AS online
		FROM stream_gnmi_gateways AS g
		LEFT JOIN stream_api_keys AS ak
		ON ak.id = g.api_key_id
		WHERE g.id = ?',
		array($id));

	if (!cacti_sizeof($gateway)) {
		raise_message(2);
		header('Location: stream_gnmi_gateways.php?header=false');

		return;
	}

	$fields = array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('gNMI Gateway', 'stream'),
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('A name for this gateway.  The gateway suggests one when it first registers; the name entered here is kept.', 'stream'),
			'value' => $gateway['name'],
			'max_length' => '100',
			'size' => '40',
		),
		'notes' => array(
			'method' => 'textbox',
			'friendly_name' => __('Notes', 'stream'),
			'description' => __('Where the gateway runs, or who looks after it.', 'stream'),
			'value' => $gateway['notes'],
			'max_length' => '255',
			'size' => '80',
		),
		'enabled' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enabled', 'stream'),
			'description' => __('A Disabled gateway ends every subscription, so its devices stop streaming, and its data is refused.', 'stream'),
			'value' => $gateway['enabled'],
		),
		'id' => array(
			'method' => 'hidden',
			'value' => $id,
		),
	);

	form_start('stream_gnmi_gateways.php', 'stream_gnmi_gateway');

	html_start_box(__esc('gNMI Gateway [edit: %s]', $gateway['name'], 'stream'), '100%', true, '3', 'center', '');

	$details = array(
		__('Status', 'stream')          => gnmi_gateway_status_html($gateway) . ($gateway['status_message'] != '' ? ' - ' . html_escape($gateway['status_message']) : ''),
		__('Gateway UUID', 'stream')    => html_escape($gateway['uuid']),
		__('Hostname', 'stream')        => html_escape($gateway['hostname']),
		__('Address', 'stream')         => html_escape($gateway['address']),
		__('Version', 'stream')         => html_escape($gateway['version']),
		__('Registered Via', 'stream')  => $gateway['registration'] == 'database' ? __('Database Connection', 'stream') : __('stream.php with an API Key', 'stream'),
		__('API Key', 'stream')         => $gateway['key_name'] != '' ? html_escape($gateway['key_name']) : '<em>' . __('Not Bound Yet', 'stream') . '</em>',
		__('Backlog', 'stream')         => __('%s batches cached at the gateway', number_format_i18n((float) $gateway['backlog']), 'stream'),
		__('Metrics Received', 'stream') => number_format_i18n((float) $gateway['metrics']) . ' ' . __('in %s batches', number_format_i18n((float) $gateway['batches']), 'stream'),
		__('Last Batch', 'stream')      => $gateway['last_batch'] != '' ? html_escape($gateway['last_batch']) : __('Never', 'stream'),
		__('Last Seen', 'stream')       => $gateway['last_seen'] != '' ? html_escape($gateway['last_seen']) : __('Never', 'stream'),
	);

	$info = array(
		'spacer_info' => array(
			'method' => 'spacer',
			'friendly_name' => __('Registration', 'stream'),
		),
	);

	foreach (array_values($details) as $i => $value) {
		$info['info' . $i] = array(
			'method' => 'custom',
			'friendly_name' => array_keys($details)[$i],
			'value' => $value,
		);
	}

	draw_edit_form(array(
		'config' => array('no_form_tag' => true),
		'fields' => $info + $fields,
	));

	html_end_box(true, true);

	form_save_button('stream_gnmi_gateways.php', 'return');

	gnmi_gateway_devices($gateway);
}

/**
 * Lists a gateway's devices with their status, and adds devices to it.
 * Their actions are those of Data Streams > Interface Devices, which returns here.
 *
 * @param array $gateway The gateway.
 *
 * @return void
 */
function gnmi_gateway_devices(array $gateway) {
	global $config;

	$targets = db_fetch_assoc_prepared('SELECT t.*,
		(SELECT GROUP_CONCAT(tc.class ORDER BY tc.class SEPARATOR ", ")
			FROM stream_gnmi_target_classes AS tc
			WHERE tc.target_id = t.id) AS classes,
		(SELECT MAX(sh.host_id)
			FROM stream_hosts AS sh
			WHERE sh.host = t.name) AS host_id
		FROM stream_gnmi_targets AS t
		WHERE t.gateway_id = ?
		ORDER BY t.name',
		array($gateway['id'])) ?: array();

	$actions = array(
		1 => __('Enable', 'stream'),
		2 => __('Disable', 'stream'),
		3 => __('Remove (Stop Streaming, then Delete)', 'stream'),
		4 => __('Forget (Delete Now)', 'stream'),
	);

	form_start('stream_gnmi_devices.php', 'chk');

	html_start_box(__esc('gNMI Devices of %s', $gateway['name'], 'stream'), '100%', '', '3', 'center', 'stream_gnmi_devices.php?action=edit&gateway_id=' . $gateway['id'] . '&return=' . $gateway['id']);

	html_header_checkbox(array(
		__('Name', 'stream'),
		__('Address', 'stream'),
		__('Classes', 'stream'),
		__('Status', 'stream'),
		__('Message', 'stream'),
		__('Cacti Device', 'stream'),
		__('Updates', 'stream'),
		__('Last Update', 'stream'),
	), false);

	$statuses = stream_gnmi_statuses();

	foreach ($targets as $t) {
		$status = (string) $t['status'];

		form_alternate_row('line' . $t['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_devices.php?action=edit&id=' . $t['id'] . '&return=' . $gateway['id']) . "'>" . html_escape($t['name']) . '</a>', $t['id']);
		form_selectable_cell(html_escape($t['address'] . ':' . $t['port']), $t['id']);
		form_selectable_cell(html_escape((string) $t['classes']), $t['id']);
		form_selectable_cell("<span class='" . stream_gnmi_status_class($status) . "'>" . html_escape($statuses[$status] ?? $status) . '</span>', $t['id']);
		form_selectable_cell(html_escape((string) $t['status_message']), $t['id']);
		form_selectable_cell(!empty($t['host_id']) ? "<a class='linkEditMain' href='" . html_escape($config['url_path'] . 'host.php?action=edit&id=' . $t['host_id']) . "'>" . html_escape((string) db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($t['host_id']))) . '</a>' : '<em>' . __('None Yet', 'stream') . '</em>', $t['id']);
		form_selectable_cell(number_format_i18n((float) $t['updates']), $t['id']);
		form_selectable_cell($t['last_update'] != '' ? html_escape($t['last_update']) : __('Never', 'stream'), $t['id']);
		form_checkbox_cell($t['name'], $t['id']);
		form_end_row();
	}

	if (!cacti_sizeof($targets)) {
		print "<tr class='tableRow'><td colspan='9'><em>" . __('No gNMI Devices.  Add the devices this gateway should stream from with the + above.', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	print "<input type='hidden' name='return' value='" . (int) $gateway['id'] . "'>";

	draw_actions_dropdown($actions);

	form_end();
}

/**
 * Lists the gateways.
 *
 * @return void
 */
function gnmi_gateways() {
	global $gateway_actions;

	$gateways = db_fetch_assoc('SELECT g.*, IFNULL(ak.name, "") AS key_name, ' . stream_gnmi_online_sql('g') . ' AS online,
		COUNT(t.id) AS devices,
		SUM(t.status = "streaming") AS streaming,
		SUM(t.status = "error") AS errors
		FROM stream_gnmi_gateways AS g
		LEFT JOIN stream_api_keys AS ak
		ON ak.id = g.api_key_id
		LEFT JOIN stream_gnmi_targets AS t
		ON t.gateway_id = g.id
		GROUP BY g.id
		ORDER BY g.name') ?: array();

	html_start_box(__('Interface Gateways', 'stream'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td>" . __('gNMI Gateways run on edge networks, connect to gNMI devices and stream their telemetry to Cacti.  Each gateway registers itself, through stream.php with an API Key from Data Streams > API Keys or straight into the Cacti database, and appears here.  Open a gateway to add the devices it streams from and the classes to stream.  Deploy a gateway with the Docker Compose files in the plugin\'s gnmi directory.', 'stream') . '</td></tr>';

	html_end_box();

	form_start('stream_gnmi_gateways.php', 'chk');

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_checkbox(array(
		__('Name', 'stream'),
		__('Status', 'stream'),
		__('Hostname', 'stream'),
		__('Address', 'stream'),
		__('Registered Via', 'stream'),
		__('API Key', 'stream'),
		__('Version', 'stream'),
		__('Devices', 'stream'),
		__('Streaming', 'stream'),
		__('Errors', 'stream'),
		__('Backlog', 'stream'),
		__('Metrics', 'stream'),
		__('Last Seen', 'stream'),
	), false);

	foreach ($gateways as $g) {
		form_alternate_row('line' . $g['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_gateways.php?action=edit&id=' . $g['id']) . "'>" . html_escape($g['name']) . '</a>', $g['id']);
		form_selectable_cell(gnmi_gateway_status_html($g), $g['id']);
		form_selectable_cell(html_escape($g['hostname']), $g['id']);
		form_selectable_cell(html_escape($g['address']), $g['id']);
		form_selectable_cell($g['registration'] == 'database' ? __('Database', 'stream') : __('API', 'stream'), $g['id']);
		form_selectable_cell($g['key_name'] != '' ? html_escape($g['key_name']) : '<em>' . __('None', 'stream') . '</em>', $g['id']);
		form_selectable_cell(html_escape($g['version']), $g['id']);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_devices.php?reset=true&gateway=' . $g['id']) . "'>" . number_format_i18n((float) $g['devices']) . '</a>', $g['id']);
		form_selectable_cell(number_format_i18n((float) $g['streaming']), $g['id']);
		form_selectable_cell((int) $g['errors'] > 0 ? "<a class='linkEditMain deviceDown' href='" . html_escape('stream_gnmi_devices.php?reset=true&status=error&gateway=' . $g['id']) . "'>" . number_format_i18n((float) $g['errors']) . '</a>' : '0', $g['id']);
		form_selectable_cell(number_format_i18n((float) $g['backlog']), $g['id']);
		form_selectable_cell(number_format_i18n((float) $g['metrics']), $g['id']);
		form_selectable_cell($g['last_seen'] != '' ? html_escape($g['last_seen']) : __('Never', 'stream'), $g['id']);
		form_checkbox_cell($g['name'], $g['id']);
		form_end_row();
	}

	if (!cacti_sizeof($gateways)) {
		print "<tr class='tableRow'><td colspan='14'><em>" . __('No gNMI Gateway has registered yet', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	draw_actions_dropdown($gateway_actions);

	form_end();
}
