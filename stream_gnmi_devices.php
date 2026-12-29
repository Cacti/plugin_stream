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
 * Data Streams > Gateway Devices: every gNMI device the gNMI Gateways stream
 * from, filtered by gateway and status, with the form that adds or edits a
 * device and its classes.  Removing a device has its gateway end the
 * device's subscriptions, so it stops streaming, before it disconnects.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/gnmi.php');

$target_actions = array(
	1 => __('Enable', 'stream'),
	2 => __('Disable', 'stream'),
	3 => __('Remove (Stop Streaming, then Delete)', 'stream'),
	4 => __('Forget (Delete Now)', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Saving and the bulk actions change what gateways stream, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_gnmi_devices.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			gnmi_device_save();
		} else {
			gnmi_device_actions();
		}

		break;
	case 'details':
		header('Content-Type: application/json; charset=utf-8');

		print json_encode(stream_gnmi_device_details((int) get_filter_request_var('id'), (string) $config['url_path']));

		break;
	case 'edit':
		top_header();

		gnmi_device_edit();

		bottom_footer();

		break;
	default:
		top_header();

		stream_status_styles();

		gnmi_devices();

		bottom_footer();

		break;
}

/**
 * Where to return after an action: the gateway's page when the device was
 * opened from there, otherwise this list.
 *
 * @return string The URL.
 */
function gnmi_device_return_url(): string {
	$gateway = (int) get_filter_request_var('return');

	if ($gateway > 0) {
		return 'stream_gnmi_gateways.php?header=false&action=edit&id=' . $gateway;
	}

	return 'stream_gnmi_devices.php?header=false';
}

/**
 * Flags a field in error and keeps what was entered in it.
 *
 * @param string $field   The field.
 * @param string $message The error.
 * @param mixed  $value   The value entered.
 *
 * @return void
 */
function gnmi_device_field_error(string $field, string $message, $value): void {
	$_SESSION['sess_error_fields'][$field] = $field;
	$_SESSION['sess_field_values'][$field] = $value;

	raise_message('stream_gnmi_' . $field, $message, MESSAGE_LEVEL_ERROR);
}

/**
 * Saves a device and its classes.  A new or changed password is sealed to
 * the public key of the device's gateway, so it is never kept readable.
 *
 * @return void
 */
function gnmi_device_save() {
	$id         = (int) get_filter_request_var('id');
	$gateway_id = (int) get_filter_request_var('gateway_id');
	$return     = (int) get_filter_request_var('return');
	$back       = 'stream_gnmi_devices.php?header=false&action=edit&id=' . $id . '&gateway_id=' . $gateway_id . ($return > 0 ? '&return=' . $return : '');

	$stored  = $id > 0 ? db_fetch_row_prepared('SELECT * FROM stream_gnmi_targets WHERE id = ?', array($id)) : array();
	$gateway = db_fetch_row_prepared('SELECT * FROM stream_gnmi_gateways WHERE id = ?', array($gateway_id));

	if (($id > 0 && !cacti_sizeof($stored)) || !cacti_sizeof($gateway)) {
		raise_message(2);
		header('Location: ' . gnmi_device_return_url());

		return;
	}

	$save = array(
		'name'            => trim((string) get_nfilter_request_var('name')),
		'address'         => trim((string) get_nfilter_request_var('address')),
		'port'            => trim((string) get_nfilter_request_var('port')),
		'username'        => (string) get_nfilter_request_var('username'),
		'tls'             => (string) get_nfilter_request_var('tls'),
		'tls_server_name' => trim((string) get_nfilter_request_var('tls_server_name')),
		'origin'          => trim((string) get_nfilter_request_var('origin')),
		'encoding'        => (string) get_nfilter_request_var('encoding'),
		'mode'            => (string) get_nfilter_request_var('mode'),
		'sample_interval' => (string) get_nfilter_request_var('sample_interval'),
	);

	foreach (stream_gnmi_target_errors($save) as $field => $message) {
		gnmi_device_field_error($field, $message, $save[$field]);
	}

	if (!isset($_SESSION['sess_error_fields']['name']) && db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_gnmi_targets WHERE name = ? AND id != ?', array($save['name'], $id))) {
		gnmi_device_field_error('name', __('Another gNMI device has this Name.  A device streams through one gateway only.', 'stream'), $save['name']);
	}

	$chosen = get_nfilter_request_var('classes');
	$chosen = is_array($chosen) ? array_values(array_intersect($chosen, array_keys(stream_gnmi_catalogue_classes()))) : array();
	$paths  = (string) get_nfilter_request_var('custom_paths');

	list($custom, $bad) = stream_gnmi_custom_paths($paths);

	if (cacti_sizeof($bad)) {
		gnmi_device_field_error('custom_paths', __('These Additional Paths are not a class name and a gNMI path: %s', html_escape(implode(', ', $bad)), 'stream'), $paths);
	} elseif (!cacti_sizeof($chosen) && !cacti_sizeof($custom)) {
		gnmi_device_field_error('classes', __('Choose at least one class to stream.', 'stream'), '');
	}

	$tag_text         = (string) get_nfilter_request_var('tags');
	list($tags, $bad) = stream_gnmi_tags_parse($tag_text);

	if (cacti_sizeof($bad)) {
		gnmi_device_field_error('tags', __('These Tags are not a name=value pair, or name a tag the gateway sets itself: %s', html_escape(implode(', ', $bad)), 'stream'), $tag_text);
	}

	$credential_id = (int) get_nfilter_request_var('credential_id');

	if ($credential_id > 0 && !isset(stream_gnmi_credentials()[$credential_id])) {
		gnmi_device_field_error('credential_id', __('The credential profile no longer exists.', 'stream'), 0);
	}

	// Cacti keeps passwords encrypted; one sealed to a gateway's key by an earlier version can only follow that gateway
	$stored_password = (string) ($stored['password'] ?? '');
	$moved           = $id > 0 && (int) $stored['gateway_id'] !== $gateway_id;
	$password        = stream_form_secret('password', $stored_password);

	if ($password !== $stored_password && $password !== '') {
		if (strlen($password) > STREAM_GNMI_MAX_PASSWORD) {
			gnmi_device_field_error('password', __('The password may be at most %d characters long.', STREAM_GNMI_MAX_PASSWORD, 'stream'), '');
		} else {
			$password = stream_gnmi_encrypt($password);
		}
	} elseif ($moved && $credential_id == 0 && $stored_password !== '' && stream_gnmi_decrypt($stored_password) === null) {
		gnmi_device_field_error('password', __('Enter the password again: it was sealed to the old gateway\'s key by an earlier version, so Cacti cannot give it to another gateway.', 'stream'), '');
	}

	if (is_error_message()) {
		header('Location: ' . $back);

		return;
	}

	$enabled = isset_request_var('enabled') ? 'on' : '';

	// A gateway reading its configuration meanwhile sees the device with all its classes or as it was
	db_execute('START TRANSACTION');

	$params  = array($gateway_id, $save['name'], $save['address'], (int) $save['port'], $save['username'], $password, $save['tls'], $save['tls_server_name'], $save['origin'], $save['encoding'], $save['mode'], (int) $save['sample_interval'], $enabled, stream_gnmi_tags_encode($tags), $credential_id, $enabled == 'on' ? 'pending' : 'disabled');

	// The gateway is locked before the device, the order a gateway's deletion locks them in, and may have been deleted meanwhile
	if (!db_fetch_cell_prepared('SELECT id FROM stream_gnmi_gateways WHERE id = ? FOR UPDATE', array($gateway_id))) {
		db_execute('ROLLBACK');
		raise_message('stream_gnmi_gateway_gone', __('The gNMI Gateway was deleted before the device was saved.', 'stream'), MESSAGE_LEVEL_ERROR);
		header('Location: stream_gnmi_devices.php?header=false');

		return;
	}

	// A gateway may have confirmed the device's removal since it was read; the lock keeps it until the save ends
	if ($id > 0 && !db_fetch_cell_prepared('SELECT id FROM stream_gnmi_targets WHERE id = ? FOR UPDATE', array($id))) {
		db_execute('ROLLBACK');
		raise_message('stream_gnmi_gone', __('The device was deleted, as its gateway confirmed its removal, before it was saved.', 'stream'), MESSAGE_LEVEL_ERROR);
		header('Location: ' . gnmi_device_return_url());

		return;
	}

	if ($id > 0) {
		// Saving a device being Removed puts it back
		$saved = db_execute_prepared('UPDATE stream_gnmi_targets
			SET gateway_id = ?, name = ?, address = ?, port = ?, username = ?, password = ?, tls = ?, tls_server_name = ?,
			origin = ?, encoding = ?, mode = ?, sample_interval = ?, enabled = ?, tags = ?, credential_id = ?, status = ?, status_message = "",
			desired_state = "active", status_changed = NOW()
			WHERE id = ?',
			array_merge($params, array($id)));

		stream_cache_delete('gnmi_sources', (string) $stored['gateway_id']);
	} else {
		$saved = db_execute_prepared('INSERT INTO stream_gnmi_targets
			(gateway_id, name, address, port, username, password, tls, tls_server_name, origin, encoding, mode, sample_interval, enabled, tags, credential_id, status, status_changed)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
			$params);

		$id = (int) db_fetch_insert_id();
	}

	if ($saved && $id > 0 && stream_gnmi_target_classes_save($id, $chosen, $custom)) {
		db_execute('COMMIT');

		// The copy sealed to the gateway's key, for a gateway that is given sealed passwords
		stream_gnmi_reseal('id', $id);

		raise_message(1);
	} else {
		db_execute('ROLLBACK');
		raise_message(2);
	}

	stream_cache_delete('gnmi_sources', (string) $gateway_id);


	header('Location: ' . gnmi_device_return_url());
}

/**
 * Confirms and runs the bulk actions on devices.
 *
 * @return void
 */
function gnmi_device_actions() {
	global $target_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));
	$return = (int) get_filter_request_var('return');

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			switch (get_nfilter_request_var('drp_action')) {
				case '1':
					stream_gnmi_targets_enable($selected, true);

					break;
				case '2':
					stream_gnmi_targets_enable($selected, false);

					break;
				case '3':
					list($marked, $deleted) = stream_gnmi_targets_remove($selected);

					if ($marked > 0) {
						raise_message('stream_gnmi_removing', __('The gateways end the subscriptions of %d devices, so they stop streaming, then disconnect from them.  The devices are deleted once their gateway confirms, within about a minute.', $marked, 'stream'), MESSAGE_LEVEL_INFO);
					}

					break;
				case '4':
					foreach ($selected as $id) {
						stream_gnmi_target_delete((int) $id);
					}

					break;
			}
		}

		header('Location: ' . gnmi_device_return_url());

		exit;
	}

	$list  = '';
	$items = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$list   .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM stream_gnmi_targets WHERE id = ?', array($matches[1]))) . '</li>';
			$items[] = $matches[1];
		}
	}

	$action = get_nfilter_request_var('drp_action');

	$prompts = array(
		1 => __('Click \'Continue\' to Enable the following gNMI devices.  Their gateways subscribe to them again.', 'stream'),
		2 => __('Click \'Continue\' to Disable the following gNMI devices.  Their gateways end their subscriptions, so they stop streaming, and disconnect.', 'stream'),
		3 => __('Click \'Continue\' to Remove the following gNMI devices.  Each gateway first ends the device\'s subscriptions, so the device stops streaming, then disconnects and confirms, and the device is deleted.  A device whose gateway is disabled is deleted at once.  Cacti Devices and their graphs are kept.', 'stream'),
		4 => __('Click \'Continue\' to delete the following gNMI devices now, without waiting for their gateways.  A gateway still running stops streaming from a device once it no longer finds it in its configuration.', 'stream'),
	);

	if (!cacti_sizeof($items) || !isset($prompts[$action])) {
		raise_message(40);
		header('Location: ' . gnmi_device_return_url());

		exit;
	}

	top_header();

	form_start('stream_gnmi_devices.php');

	html_start_box($target_actions[$action], '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompts[$action] . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='return' value='" . $return . "'>
			<input type='hidden' name='selected_items' value='" . html_escape(serialize($items)) . "'>
			<input type='hidden' name='drp_action' value='" . html_escape($action) . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($target_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * The form that adds or edits a device: how its gateway reaches it, its
 * credentials, and the classes to stream.
 *
 * @return void
 */
function gnmi_device_edit() {
	$id     = (int) get_filter_request_var('id');
	$return = (int) get_filter_request_var('return');
	$target = $id > 0 ? db_fetch_row_prepared('SELECT * FROM stream_gnmi_targets WHERE id = ?', array($id)) : array();

	if ($id > 0 && !cacti_sizeof($target)) {
		raise_message(2);
		header('Location: stream_gnmi_devices.php?header=false');

		return;
	}

	$gateways = array_column(db_fetch_assoc('SELECT id, name FROM stream_gnmi_gateways ORDER BY name') ?: array(), 'name', 'id');

	if (!cacti_sizeof($gateways)) {
		html_start_box(__('gNMI Gateway Device [new]', 'stream'), '100%', '', '3', 'center', '');
		print "<tr class='even'><td>" . __('No gNMI Gateway has registered yet.  Deploy a gateway from the plugin\'s gnmi directory; it registers itself and then appears on Data Streams > Gateways.', 'stream') . '</td></tr>';
		html_end_box();

		return;
	}

	$gateway_id = (int) ($target['gateway_id'] ?? get_filter_request_var('gateway_id'));
	$gateway_id = isset($gateways[$gateway_id]) ? $gateway_id : (int) array_key_first($gateways);

	$catalogue = stream_gnmi_catalogue_classes();
	$choices   = array();

	// Each class is one subscription path, which the choice shows
	foreach ($catalogue as $class => $info) {
		$choices[$class] = $class . ' - ' . $info['path'];
	}

	$chosen = array();
	$custom = array();
	$paths  = array();

	foreach ($id > 0 ? (db_fetch_assoc_prepared('SELECT class, path, custom FROM stream_gnmi_target_classes WHERE target_id = ? ORDER BY class', array($id)) ?: array()) : array() as $row) {
		$paths[] = '<tr><td>' . html_escape($row['class']) . '</td><td><code>' . html_escape($row['path']) . '</code></td></tr>';

		if ($row['custom'] || !isset($catalogue[$row['class']])) {
			$custom[] = $row['class'] . ' ' . $row['path'];
		} else {
			$chosen[] = $row['class'];
		}
	}

	if ($id == 0) {
		$chosen = array_keys(array_filter($catalogue, function ($info) {
			return $info['popular'];
		}));
	}

	$fields = array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('gNMI Device', 'stream'),
		),
	);

	if ($id > 0) {
		$fields['paths_info'] = array(
			'method' => 'custom',
			'friendly_name' => __('Subscribed Paths', 'stream'),
			'description' => __('The gNMI paths the gateway subscribes to on this device: one for each class chosen below and each Additional Path.', 'stream'),
			'value' => cacti_sizeof($paths) ? '<table class="cactiTable">' . implode('', $paths) . '</table>' : '<em>' . __('None', 'stream') . '</em>',
		);

		$fields['status_info'] = array(
			'method' => 'custom',
			'friendly_name' => __('Status', 'stream'),
			'value' => "<span class='" . stream_gnmi_status_class($target['status']) . "'>" . html_escape(stream_gnmi_statuses()[$target['status']] ?? $target['status']) . '</span>' . ($target['status_message'] != '' ? ' - ' . html_escape($target['status_message']) : ''),
		);
	}

	$fields += array(
		'gateway_id' => array(
			'method' => 'drop_array',
			'friendly_name' => __('gNMI Gateway', 'stream'),
			'description' => __('The gateway that connects to this device.  Moving a device to another gateway needs its password again, as passwords are sealed to each gateway\'s own key.', 'stream'),
			'array' => $gateways,
			'value' => $gateway_id,
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('The name its data arrives under: the Stream sender, and so the Cacti Device, its metrics are stored on.  Device Rules and Attach to Existing Devices match it as they match any sender.', 'stream'),
			'value' => $target['name'] ?? '',
			'max_length' => '64',
			'size' => '40',
		),
		'address' => array(
			'method' => 'textbox',
			'friendly_name' => __('Address', 'stream'),
			'description' => __('The hostname or IP address the gateway dials.', 'stream'),
			'value' => $target['address'] ?? '',
			'max_length' => '255',
			'size' => '40',
		),
		'port' => array(
			'method' => 'textbox',
			'friendly_name' => __('Port', 'stream'),
			'description' => __('The device\'s gNMI port: often 57400 (Nokia, Cisco IOS XR), 6030 (Arista), 9339 (the IANA port) or 32767 (Juniper).', 'stream'),
			'value' => $target['port'] ?? '57400',
			'max_length' => '5',
			'size' => '6',
		),
		'credential_id' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Credentials', 'stream'),
			'description' => __('A credential profile from Data Streams > Gateway Credentials, shared by many devices so a password changes in one place, or this device\'s own User Name and Password below.', 'stream'),
			'array' => array(0 => __('This Device\'s Own', 'stream')) + array_column(stream_gnmi_credentials(), 'name', 'id'),
			'value' => $target['credential_id'] ?? 0,
		),
		'username' => array(
			'method' => 'textbox',
			'friendly_name' => __('User Name', 'stream'),
			'description' => __('The user the gateway logs in to the device with, when it has no credential profile.', 'stream'),
			'value' => $target['username'] ?? '',
			'max_length' => '100',
			'size' => '30',
		),
		'password' => array(
			'method' => 'custom',
			'friendly_name' => __('Password', 'stream'),
			'description' => __('Kept encrypted in Cacti, and given only to the device\'s gateway: over HTTPS, or sealed to the gateway\'s own key otherwise.  A device moved to another gateway, or a rebuilt gateway, needs no password entered again.  Leave it blank to keep the stored password, or Clear it.', 'stream'),
			'value' => stream_secret_field_html('password', (string) ($target['password'] ?? '') !== '', STREAM_GNMI_MAX_PASSWORD, 30),
		),
		'tls' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Transport Security', 'stream'),
			'description' => __('How the gateway secures the connection.  Verifying the device\'s certificate needs the CA that issued it in the gateway\'s trust store (see the gateway README).', 'stream'),
			'array' => stream_gnmi_tls_modes(),
			'value' => $target['tls'] ?? 'tls',
		),
		'tls_server_name' => array(
			'method' => 'textbox',
			'friendly_name' => __('TLS Server Name', 'stream'),
			'description' => __('The name the device\'s certificate must carry, when it is not the Address.', 'stream'),
			'value' => $target['tls_server_name'] ?? '',
			'max_length' => '255',
			'size' => '40',
		),
		'spacer1' => array(
			'method' => 'spacer',
			'friendly_name' => __('Subscription', 'stream'),
		),
		'encoding' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Encoding', 'stream'),
			'description' => __('Protobuf keeps 64 bit counters exact; choose JSON IETF for devices without it.', 'stream'),
			'array' => stream_gnmi_encodings(),
			'value' => $target['encoding'] ?? 'proto',
		),
		'mode' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Mode', 'stream'),
			'description' => __('Sample streams every value each interval, which Cacti\'s graphs need.  On Change only streams values when they change.', 'stream'),
			'array' => stream_gnmi_modes(),
			'value' => $target['mode'] ?? 'sample',
		),
		'sample_interval' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Sample Interval', 'stream'),
			'description' => __('How often the device streams each value.  Boost stores every sample, so an interval shorter than the data sources\' step adds Boost rows without adding detail.', 'stream'),
			'array' => stream_gnmi_sample_intervals(),
			'value' => $target['sample_interval'] ?? '60',
		),
		'origin' => array(
			'method' => 'textbox',
			'friendly_name' => __('Origin', 'stream'),
			'description' => __('The gNMI origin of the subscription paths, such as openconfig.  Most devices need none.', 'stream'),
			'value' => $target['origin'] ?? '',
			'max_length' => '64',
			'size' => '20',
		),
		'classes' => array(
			'method' => 'drop_multi',
			'friendly_name' => __('Classes (Subscription Paths)', 'stream'),
			'description' => __('The gNMI paths to subscribe to, chosen from the OpenConfig classes the Stream plugin catalogues.  Each class is one subscription path, shown beside its name; its metrics are stored under the class name.', 'stream'),
			'array' => $choices,
			'value' => implode(',', $chosen),
		),
		'custom_paths' => array(
			'method' => 'textarea',
			'friendly_name' => __('Additional Paths', 'stream'),
			'description' => __('More gNMI paths to subscribe to, one per line: a class name for the metrics, then the path, such as queues /qos/interfaces/interface/output/queues/queue/state.  Their metrics show on Device Metrics, and are graphed once a template is associated with the class.', 'stream'),
			'value' => implode("\n", $custom),
			'textarea_rows' => '4',
			'textarea_cols' => '80',
		),
		'tags' => array(
			'method' => 'textarea',
			'friendly_name' => __('Tags', 'stream'),
			'description' => __('Tags added to every value of this device, one name=value per line, such as site=NYC1 or location=Rack 12.  They override the gateway\'s tags of the same name.  Device Rules read them, as |tag:site| in a rule\'s Site, so the Cacti Device\'s Site and Location follow them, also when they change.', 'stream'),
			'value' => stream_gnmi_tags_text($target['tags'] ?? ''),
			'textarea_rows' => '3',
			'textarea_cols' => '80',
		),
		'enabled' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enabled', 'stream'),
			'description' => __('Stream from this device.  A Disabled device\'s gateway ends its subscriptions and disconnects.', 'stream'),
			'value' => $target['enabled'] ?? 'on',
		),
		'id' => array(
			'method' => 'hidden',
			'value' => $id,
		),
		'return' => array(
			'method' => 'hidden',
			'value' => $return,
		),
	);

	form_start('stream_gnmi_devices.php', 'stream_gnmi_device');

	html_start_box($id > 0 ? __esc('gNMI Gateway Device [edit: %s]', $target['name'], 'stream') : __('gNMI Gateway Device [new]', 'stream'), '100%', true, '3', 'center', '');

	draw_edit_form(array(
		'config' => array('no_form_tag' => true),
		'fields' => $fields,
	));

	html_end_box(true, true);

	form_save_button($return > 0 ? 'stream_gnmi_gateways.php?action=edit&id=' . $return : 'stream_gnmi_devices.php', 'return');
}

/**
 * Lists the gNMI devices of every gateway, filtered by gateway, status and
 * a search.
 *
 * @return void
 */
function gnmi_devices() {
	global $config, $item_rows, $target_actions;

	/* ================= input validation and session storage ================= */
	$filters = array(
		'rows' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'page' => array(
			'filter' => FILTER_VALIDATE_INT,
			'default' => '1'
		),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		),
		'gateway' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'status' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|pending|connecting|streaming|error|disabled|removing|offline)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'name',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		),
	);

	validate_store_request_vars($filters, 'sess_stream_gnmi_devices');
	/* ================= input validation ================= */

	$rows     = get_request_var('rows') == '-1' ? (int) read_config_option('num_rows_table') : (int) get_request_var('rows');
	$rows     = max(1, $rows);
	$gateways = array_column(db_fetch_assoc('SELECT id, name FROM stream_gnmi_gateways ORDER BY name') ?: array(), 'name', 'id');
	$statuses = array('all' => __('All', 'stream')) + stream_gnmi_statuses() + array('offline' => __('Gateway Offline', 'stream'));
	$add_url  = 'stream_gnmi_devices.php?action=edit' . (get_request_var('gateway') > 0 ? '&gateway_id=' . get_request_var('gateway') : '');

	html_start_box(__('gNMI Gateway Devices', 'stream'), '100%', '', '3', 'center', cacti_sizeof($gateways) ? $add_url : '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_gnmi_devices' action='stream_gnmi_devices.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Gateway', 'stream');?></td>
					<td>
						<select id='gateway'>
							<option value='-1'<?php print get_request_var('gateway') <= 0 ? ' selected' : '';?>><?php print __('All', 'stream');?></option>
							<?php foreach ($gateways as $gid => $gname) { ?>
							<option value='<?php print (int) $gid;?>'<?php print get_request_var('gateway') == $gid ? ' selected' : '';?>><?php print html_escape($gname);?></option>
							<?php } ?>
						</select>
					</td>
					<td><?php print __('Status', 'stream');?></td>
					<td>
						<select id='status'>
							<?php foreach ($statuses as $key => $label) { ?>
							<option value='<?php print $key;?>'<?php print get_request_var('status') == $key ? ' selected' : '';?>><?php print html_escape($label);?></option>
							<?php } ?>
						</select>
					</td>
					<td><?php print __('Devices', 'stream');?></td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print get_request_var('rows') == '-1' ? ' selected' : '';?>><?php print __('Default', 'stream');?></option>
							<?php foreach ($item_rows as $key => $value) { ?>
							<option value='<?php print $key;?>'<?php print get_request_var('rows') == $key ? ' selected' : '';?>><?php print html_escape($value);?></option>
							<?php } ?>
						</select>
					</td>
					<td>
						<span>
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go', 'stream');?>' title='<?php print __esc('Set/Refresh Filters', 'stream');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear', 'stream');?>' title='<?php print __esc('Clear Filters', 'stream');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
			function applyFilter() {
				loadPageNoHeader('stream_gnmi_devices.php?header=false&filter=' + encodeURIComponent($('#filter').val()) +
					'&gateway=' + $('#gateway').val() + '&status=' + $('#status').val() + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#gateway, #status, #rows').change(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_gnmi_devices.php?header=false&clear=1');
				});
				$('#form_stream_gnmi_devices').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<tr class='even'>
		<td><?php print __('Every device the gNMI Gateways stream from.  Remove has the device\'s gateway end its subscriptions, so the device stops streaming, then disconnect; the device is deleted once the gateway confirms.  The Cacti Device its data is stored on is kept.', 'stream');?></td>
	</tr>
	<?php

	html_end_box();

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where   .= ' WHERE (t.name LIKE ? OR t.address LIKE ? OR g.name LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('gateway') > 0) {
		$sql_where   .= ($sql_where != '' ? ' AND' : ' WHERE') . ' t.gateway_id = ?';
		$sql_params[] = get_request_var('gateway');
	}

	if (get_request_var('status') == 'offline') {
		$sql_where .= ($sql_where != '' ? ' AND' : ' WHERE') . ' NOT ' . stream_gnmi_online_sql('g');
	} elseif (get_request_var('status') != 'all') {
		$sql_where   .= ($sql_where != '' ? ' AND' : ' WHERE') . ' t.status = ?';
		$sql_params[] = get_request_var('status');
	}

	$display_text = array(
		'name'         => array('display' => __('Name', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'gateway_name' => array('display' => __('Gateway', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'address'      => array('display' => __('Address', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'classes'      => array('display' => __('Classes/Paths', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The gNMI paths subscribed to.  Click the row for them.', 'stream')),
		'status'       => array('display' => __('Status', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'nosort2'      => array('display' => __('Message', 'stream'), 'align' => 'left'),
		'host_id'      => array('display' => __('Cacti Device', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'updates'      => array('display' => __('Updates', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'last_update'  => array('display' => __('Last Update', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
	);

	$sort = get_request_var('sort_column');
	$sort = isset($display_text[$sort]) && strpos($sort, 'nosort') !== 0 ? $sort : 'name';
	$dir  = get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC';

	$total_rows = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_gnmi_targets AS t
		LEFT JOIN stream_gnmi_gateways AS g
		ON g.id = t.gateway_id
		$sql_where",
		$sql_params);

	$page = max(1, (int) get_request_var('page'));

	$targets = db_fetch_assoc_prepared("SELECT t.*, g.name AS gateway_name, g.enabled AS gateway_enabled, " . stream_gnmi_online_sql('g') . " AS gateway_online,
		(SELECT COUNT(*)
			FROM stream_gnmi_target_classes AS tc
			WHERE tc.target_id = t.id) AS classes,
		" . stream_gnmi_host_id_sql('t') . " AS host_id
		FROM stream_gnmi_targets AS t
		LEFT JOIN stream_gnmi_gateways AS g
		ON g.id = t.gateway_id
		$sql_where
		ORDER BY $sort $dir, t.name
		LIMIT " . (($page - 1) * $rows) . ', ' . $rows,
		$sql_params) ?: array();

	$colspan = cacti_sizeof($display_text) + 1;
	$nav     = html_nav_bar('stream_gnmi_devices.php?filter=' . urlencode((string) get_request_var('filter')), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, $colspan, __('Devices', 'stream'), 'page', 'main');

	form_start('stream_gnmi_devices.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, $sort, $dir, false, 'stream_gnmi_devices.php');

	$statuses = stream_gnmi_statuses();

	foreach ($targets as $t) {
		$status = (string) $t['status'];
		$label  = html_escape($statuses[$status] ?? $status);

		if (!stream_gnmi_gateway_online(array('online' => $t['gateway_online']))) {
			$label .= ' <em>(' . __('Gateway Offline', 'stream') . ')</em>';
		}

		form_alternate_row('line' . $t['id'], true);
		// A click on the row, other than its links and checkbox, opens the details flyout
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_devices.php?action=edit&id=' . $t['id']) . "'>" . filter_value((string) $t['name'], (string) get_request_var('filter')) . '</a>'
			. "<span class='streamDeviceOpen' hidden data-device='" . html_escape((string) json_encode(array('id' => (int) $t['id']))) . "'></span>", $t['id']);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_gateways.php?action=edit&id=' . $t['gateway_id']) . "'>" . html_escape((string) $t['gateway_name']) . '</a>', $t['id']);
		form_selectable_cell(html_escape($t['address'] . ':' . $t['port']), $t['id']);
		form_selectable_cell(number_format_i18n((int) $t['classes']) . ' ' . ((int) $t['classes'] == 1 ? __('Class/Path', 'stream') : __('Classes/Paths', 'stream')), $t['id'], '', 'right');
		form_selectable_cell("<span class='" . stream_gnmi_status_class($status) . "'>" . $label . '</span>', $t['id']);
		form_selectable_cell(html_escape((string) $t['status_message']), $t['id']);
		form_selectable_cell(stream_gnmi_host_cell((int) $t['host_id'], $config['url_path']), $t['id']);
		form_selectable_cell(number_format_i18n((float) $t['updates']), $t['id'], '', 'right');
		form_selectable_cell($t['last_update'] != '' ? html_escape($t['last_update']) : __('Never', 'stream'), $t['id'], '', 'right');
		form_checkbox_cell($t['name'], $t['id']);
		form_end_row();
	}

	if (!cacti_sizeof($targets)) {
		print "<tr class='tableRow'><td colspan='" . $colspan . "'><em>" . __('No gNMI Gateway Devices', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($targets)) {
		print $nav;
	}

	draw_actions_dropdown($target_actions);

	form_end();

	gnmi_device_flyout();
}

/**
 * The details flyout of gNMI Gateway Devices, the one the Devices page uses,
 * filled from stream_gnmi_devices.php?action=details.  Rows keep their
 * checkbox for the actions, so only the checkbox cell selects a row and a
 * click elsewhere on it opens the flyout.
 *
 * @return void
 */
function gnmi_device_flyout(): void {
	global $config;

	$js = $config['base_path'] . '/plugins/stream/js/stream_devices.js';

	?>
	<aside id='stream_device_details' class='streamFlyout streamFlyoutWide' hidden role='dialog' aria-modal='false' aria-labelledby='stream_details_title' tabindex='-1' data-url='stream_gnmi_devices.php' data-loading='<?php print __esc('Loading the gNMI Gateway Device details…', 'stream');?>' data-error='<?php print __esc('The gNMI Gateway Device details could not be loaded.', 'stream');?>'>
		<header class='streamFlyoutHead'><i class='fa fa-network-wired' aria-hidden='true'></i><div class='streamFlyoutTitle'><h3 id='stream_details_title'><?php print __esc('gNMI Gateway Device details', 'stream');?></h3><span id='stream_details_subtitle'></span></div><button type='button' id='stream_details_close' aria-label='<?php print __esc('Close the gNMI Gateway Device details', 'stream');?>'>×</button></header>
		<div id='stream_details_body' aria-live='polite'></div>
	</aside>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce();?> src='<?php print html_escape($config['url_path'] . 'plugins/stream/js/stream_devices.js?v=' . (file_exists($js) ? filemtime($js) : 0));?>'></script>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce();?>>
	initStreamDeviceDetails();

	$(function() {
		// After Cacti binds its row selection, keep it to the checkbox cell
		setTimeout(function() {
			$('.streamDeviceOpen').closest('tr.selectable').off('click').on('click', function(event) {
				if ($(event.target).closest('td.checkbox').length) {
					selectUpdateRow(event, $(this));
				}
			});
		}, 0);
	});
	</script>
	<?php
}
