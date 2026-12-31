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
 * Metric Gateways > Gateways: the gateways that registered themselves,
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
	case 'rotate':
	case 'revoke':
		// Saving, rotating or revoking a key and the bulk actions change what gateways stream, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_gnmi_gateways.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			gnmi_gateway_save();
		} elseif (get_request_var('action') == 'rotate') {
			gnmi_gateway_rotate();
		} elseif (get_request_var('action') == 'revoke') {
			gnmi_gateway_revoke();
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
 * Saves a gateway's name, notes, tags and whether it is enabled.
 *
 * @return void
 */
function gnmi_gateway_save() {
	$id    = (int) get_filter_request_var('id');
	$name  = trim((string) form_input_validate(get_nfilter_request_var('name'), 'name', '^[^\x00-\x1F]{1,100}\z', false, 3));
	$notes = substr(trim((string) get_nfilter_request_var('notes')), 0, 255);
	$text  = (string) get_nfilter_request_var('tags');

	list($tags, $bad) = stream_gnmi_tags_parse($text);

	if (cacti_sizeof($bad)) {
		$_SESSION['sess_error_fields']['tags'] = 'tags';
		$_SESSION['sess_field_values']['tags'] = $text;

		raise_message('stream_gnmi_tags', __('These Tags are not a name=value pair, or name a tag the gateway sets itself: %s', html_escape(implode(', ', $bad)), 'stream'), MESSAGE_LEVEL_ERROR);
	}

	if ($id > 0 && !db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_gnmi_gateways WHERE id = ?', array($id))) {
		raise_message(2);
		header('Location: stream_gnmi_gateways.php?header=false');

		return;
	}

	if (is_error_message()) {
		header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);

		return;
	}

	// A gateway added here gets an API Key of its own, shown once with the lines for its .env
	if ($id == 0) {
		$created = stream_gnmi_gateway_create($name, $notes, stream_gnmi_tags_encode($tags));

		if (!cacti_sizeof($created)) {
			raise_message(2);
			header('Location: stream_gnmi_gateways.php?header=false');

			return;
		}

		$_SESSION['stream_gnmi_enroll'] = array('id' => $created['id'], 'token' => $created['token']);

		raise_message(1);
		header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $created['id']);

		return;
	}

	db_execute_prepared('UPDATE stream_gnmi_gateways
		SET name = ?, notes = ?, tags = ?, enabled = ?
		WHERE id = ?',
		array($name, $notes, stream_gnmi_tags_encode($tags), isset_request_var('enabled') ? 'on' : '', $id));

	stream_cache_delete('gnmi_sources', (string) $id);

	raise_message(1);

	header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);
}

/**
 * Gives a gateway a new API Key, shown once; the previous one keeps working
 * for a grace period.
 *
 * @return void
 */
function gnmi_gateway_rotate() {
	$id     = (int) get_filter_request_var('id');
	$kept   = [];
	$shared = [];
	$token  = stream_gnmi_gateway_rotate_key($id, $kept, $shared);

	if ($token === '') {
		raise_message(2);
	} else {
		gnmi_gateway_keys_kept($kept);

		$_SESSION['stream_gnmi_enroll'] = array('id' => $id, 'token' => $token);

		// The grace period ends the previous key for this gateway only, so no end is promised for a key something else uses
		if (cacti_sizeof($shared)) {
			raise_message('stream_gnmi_rotated', stream_message_text(__('The gateway has a new API Key: update the gateway\'s .env and restart it within %d hours.  Its previous key will not stop working then while something else uses it.', STREAM_GNMI_KEY_GRACE_HOURS, 'stream') . '  ' . gnmi_gateway_key_users($shared)), MESSAGE_LEVEL_WARN);
		} else {
			raise_message('stream_gnmi_rotated', __('The gateway has a new API Key.  Its previous key keeps working for %d hours: update the gateway\'s .env and restart it before then.', STREAM_GNMI_KEY_GRACE_HOURS, 'stream'), MESSAGE_LEVEL_INFO);
		}
	}

	header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);
}

/**
 * Says what uses API Keys, which keeps them working for whoever has them,
 * and what ends that.  What ends it differs: a gateway with the key as its
 * current key needs a new one in its .env first, while Rotate Key on a
 * gateway with it as its previous key would leave Revoke Previous Key to
 * end the key that gateway uses.
 *
 * @param array $keys Keys as stream_gnmi_keys_delete() returns them.
 *
 * @return string The sentences, as plain text.
 */
function gnmi_gateway_key_users(array $keys): string {
	$names = ['gateways' => [], 'previous' => [], 'receivers' => []];
	$said  = [];

	foreach ($keys as $key) {
		if ($key['why'] == 'gateways' || $key['why'] == 'receivers') {
			$names[$key['why']] = array_merge($names[$key['why']], $key['names']);
			$names['previous']  = array_merge($names['previous'], $key['previous']);
		} elseif ($key['why'] == 'unread') {
			$said[] = __('What uses the API Key %s could not be read.  Look for it on Data Streams > API Keys.', $key['key'], 'stream');
		} else {
			$said[] = __('The API Key %s could not be deleted.  Delete it on Data Streams > API Keys.', $key['key'], 'stream');
		}
	}

	if (cacti_sizeof($names['receivers'])) {
		array_unshift($said, __('These Stream Receivers take it: %s.  To end it, choose other keys for them on Data Streams > API Keys and delete the key there.', implode(', ', array_unique($names['receivers'])), 'stream'));
	}

	if (cacti_sizeof($names['previous'])) {
		array_unshift($said, __('It is the previous API Key of: %s.  It ends with their grace period, or at once with Revoke Previous Key on each of those gateways.', implode(', ', array_unique($names['previous'])), 'stream'));
	}

	if (cacti_sizeof($names['gateways'])) {
		array_unshift($said, __('It is the API Key of: %s.  To end it, on each of those gateways use Rotate Key, put the new key in the gateway\'s .env and restart it, then use Revoke Previous Key.', implode(', ', array_unique($names['gateways'])), 'stream'));
	}

	return implode('  ', $said);
}

/**
 * Tells the administrator of API Keys a gateway gave up that were not
 * deleted, and so still work for whoever holds them, with what ends that.
 *
 * @param array $kept What stream_gnmi_keys_delete() returned.
 *
 * @return bool Whether there was a key to tell of.
 */
function gnmi_gateway_keys_kept(array $kept): bool {
	if (!cacti_sizeof($kept)) {
		return false;
	}

	$failed = cacti_sizeof(array_intersect(array_column($kept, 'why'), ['unread', 'failed'])) > 0;

	raise_message('stream_gnmi_key_kept', stream_message_text(__('An API Key given up here was not deleted, so it still works for whoever has it.', 'stream') . '  ' . gnmi_gateway_key_users($kept)), $failed ? MESSAGE_LEVEL_ERROR : MESSAGE_LEVEL_WARN);

	return true;
}

/**
 * Revokes a gateway's previous API Key before its grace period ends.
 *
 * @return void
 */
function gnmi_gateway_revoke() {
	$id   = (int) get_filter_request_var('id');
	$kept = [];

	if (stream_gnmi_gateway_revoke_previous_key($id, $kept)) {
		if (!gnmi_gateway_keys_kept($kept)) {
			raise_message('stream_gnmi_revoked', __('The gateway\'s previous API Key no longer works.', 'stream'), MESSAGE_LEVEL_INFO);
		}
	} else {
		raise_message('stream_gnmi_revoked', __('The gateway has no previous API Key to revoke.', 'stream'), MESSAGE_LEVEL_WARN);
	}

	header('Location: stream_gnmi_gateways.php?header=false&action=edit&id=' . $id);
}

/**
 * The lines of a gateway's .env that connect it to Cacti, with its API Key,
 * shown once after the gateway is added or its key rotated.
 *
 * @param array  $gateway The gateway.
 * @param string $token   The API Key.
 *
 * @return void
 */
function gnmi_gateway_enrollment(array $gateway, string $token) {
	global $config;

	$scheme = stream_gnmi_request_secure() ? 'https' : 'http';
	$lines  = array(
		'GATEWAY_NAME=' . preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $gateway['name']),
		'CACTI_URL=' . $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'cacti.example.com') . $config['url_path'] . 'plugins/stream/stream.php',
		'CACTI_API_KEY=' . $token,
		'CONTROL_MODE=api',
	);

	html_start_box(__('Connect the Gateway', 'stream'), '100%', '', '3', 'center', '');

	print "<tr class='tableRow'><td>";
	print '<p>' . __('Put these lines in the .env of the gateway\'s Docker Compose directory, then start it with docker compose up -d.  The API Key is shown only now; rotate the key to get a new one.', 'stream') . '</p>';
	print "<pre class='monoSpace' style='user-select:all;white-space:pre-wrap'>" . html_escape(implode("\n", $lines)) . '</pre>';

	if ($scheme == 'http') {
		print '<p><em>' . __('Cacti was reached over plain HTTP, which does not protect the gateway\'s API Key.  Device passwords are always sealed to the gateway\'s own key.  Use HTTPS where you can.', 'stream') . '</em></p>';
	}

	print '</td></tr>';

	html_end_box();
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
					$kept = [];

					stream_gnmi_gateways_delete($selected, $kept);
					gnmi_gateway_keys_kept($kept);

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
	$gateway = db_fetch_row_prepared('SELECT g.*, IFNULL(ak.name, "") AS key_name, ' . stream_gnmi_online_sql('g') . ' AS online, ' . stream_gnmi_previous_key_sql() . ' AS previous_valid
		FROM stream_gnmi_gateways AS g
		LEFT JOIN stream_api_keys AS ak
		ON ak.id = g.api_key_id
		WHERE g.id = ?',
		array($id));

	if ($id == 0) {
		$gateway = array('id' => 0, 'name' => '', 'notes' => '', 'tags' => '', 'enabled' => 'on');
	} elseif (!cacti_sizeof($gateway)) {
		raise_message(2);
		header('Location: stream_gnmi_gateways.php?header=false');

		return;
	}

	$enroll = $_SESSION['stream_gnmi_enroll'] ?? array();

	if (($enroll['id'] ?? 0) == $id && $id > 0) {
		unset($_SESSION['stream_gnmi_enroll']);

		gnmi_gateway_enrollment($gateway, (string) $enroll['token']);
	}

	$fields = array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('gNMI Gateway', 'stream'),
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('A name for this gateway.  Saving a new gateway creates its API Key and shows the lines to put in its .env.', 'stream'),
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
		'tags' => array(
			'method' => 'textarea',
			'friendly_name' => __('Tags', 'stream'),
			'description' => __('Tags added to every value of this gateway\'s devices, one name=value per line, such as site=NYC1 or datacenter=DC2.  A device\'s own tags of the same name override them.  Device Rules read them, as |tag:site| in a rule\'s Site, so the Cacti Devices\' Site and Location follow them, also when they change.', 'stream'),
			'value' => stream_gnmi_tags_text($gateway['tags'] ?? ''),
			'textarea_rows' => '3',
			'textarea_cols' => '80',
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

	if ($id == 0) {
		unset($fields['enabled']);

		form_start('stream_gnmi_gateways.php', 'stream_gnmi_gateway');

		html_start_box(__('gNMI Gateway [new]', 'stream'), '100%', true, '3', 'center', '');

		draw_edit_form(array(
			'config' => array('no_form_tag' => true),
			'fields' => $fields,
		));

		html_end_box(true, true);

		form_save_button('stream_gnmi_gateways.php', 'return');

		return;
	}

	$key = $gateway['key_name'] != '' ? html_escape($gateway['key_name']) : '<em>' . __('None Yet', 'stream') . '</em>';

	if (!empty($gateway['previous_valid'])) {
		$key .= ' <em>(' . __('the previous key works until %s', html_escape((string) $gateway['previous_key_expires']), 'stream') . ')</em>';
	}

	form_start('stream_gnmi_gateways.php', 'stream_gnmi_gateway');

	html_start_box(__esc('gNMI Gateway [edit: %s]', $gateway['name'], 'stream'), '100%', true, '3', 'center', '');

	$details = array(
		__('Status', 'stream')          => gnmi_gateway_status_html($gateway) . ($gateway['status_message'] != '' ? ' - ' . html_escape($gateway['status_message']) : ''),
		__('Gateway UUID', 'stream')    => html_escape($gateway['uuid']),
		__('Hostname', 'stream')        => html_escape($gateway['hostname']),
		__('Address', 'stream')         => html_escape($gateway['address']),
		__('Version', 'stream')         => html_escape($gateway['version']),
		__('Registered Via', 'stream')  => empty($gateway['registered']) ? '<em>' . __('Not Yet: waiting for the gateway to start', 'stream') . '</em>' : ($gateway['registration'] == 'database' ? __('Database Connection', 'stream') : __('stream.php with an API Key', 'stream')),
		__('API Key', 'stream')         => $key,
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

	// Its own form, as forms cannot nest
	form_start('stream_gnmi_gateways.php', 'stream_gnmi_rotate');

	html_start_box(__('API Key', 'stream'), '100%', '', '3', 'center', '');

	print "<tr class='tableRow'><td>" . __('Rotating gives the gateway a new API Key, shown once.  The current key keeps working for %d hours, so the gateway\'s .env can be updated without a gap.', STREAM_GNMI_KEY_GRACE_HOURS, 'stream')
		. " <input type='hidden' name='action' value='rotate'><input type='hidden' name='id' value='" . (int) $id . "'>"
		. "<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Rotate Key', 'stream') . "'></td></tr>";

	html_end_box();

	form_end();

	if (!empty($gateway['previous_valid'])) {
		form_start('stream_gnmi_gateways.php', 'stream_gnmi_revoke');

		html_start_box(__('Previous API Key', 'stream'), '100%', '', '3', 'center', '');

		print "<tr class='tableRow'><td>" . __('The previous key works until %s.  Revoke it now if the gateway already has its new key, or if the previous key may be known to others; a gateway still using it is refused until its .env is updated.', html_escape((string) $gateway['previous_key_expires']), 'stream')
			. " <input type='hidden' name='action' value='revoke'><input type='hidden' name='id' value='" . (int) $id . "'>"
			. "<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Revoke Previous Key', 'stream') . "'></td></tr>";

		html_end_box();

		form_end();
	}

	gnmi_gateway_devices($gateway);
}

/**
 * Lists a gateway's devices with their status, and adds devices to it.
 * Their actions are those of Metric Gateways > Devices, which returns here.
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
		' . stream_gnmi_host_id_sql('t') . ' AS host_id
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

	html_start_box(__esc('gNMI Gateway Devices of %s', $gateway['name'], 'stream'), '100%', '', '3', 'center', 'stream_gnmi_devices.php?action=edit&gateway_id=' . $gateway['id'] . '&return=' . $gateway['id']);

	html_header_checkbox(array(
		array('display' => __('Name', 'stream'), 'align' => 'left'),
		array('display' => __('Address', 'stream'), 'align' => 'left'),
		array('display' => __('Classes', 'stream'), 'align' => 'left'),
		array('display' => __('Status', 'stream'), 'align' => 'left'),
		array('display' => __('Message', 'stream'), 'align' => 'left'),
		array('display' => __('Cacti Device', 'stream'), 'align' => 'left'),
		array('display' => __('Updates', 'stream'), 'align' => 'right'),
		array('display' => __('Last Update', 'stream'), 'align' => 'right'),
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
		form_selectable_cell(stream_gnmi_host_cell((int) $t['host_id'], $config['url_path']), $t['id']);
		form_selectable_cell(number_format_i18n((float) $t['updates']), $t['id'], '', 'right');
		form_selectable_cell($t['last_update'] != '' ? html_escape($t['last_update']) : __('Never', 'stream'), $t['id'], '', 'right');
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
 * Lists the gateways, with a search, page size, standard pagination and
 * sortable columns.
 *
 * @return void
 */
function gnmi_gateways() {
	global $item_rows, $gateway_actions;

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

	validate_store_request_vars($filters, 'sess_stream_gnmi_gateways');
	/* ================= input validation ================= */

	$rows = get_request_var('rows') == '-1' ? (int) read_config_option('num_rows_table') : (int) get_request_var('rows');
	$rows = max(1, $rows);

	html_start_box(__('gNMI Gateways', 'stream'), '100%', '', '3', 'center', 'stream_gnmi_gateways.php?action=edit&id=0');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_gnmi_gateways' action='stream_gnmi_gateways.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Gateways', 'stream');?></td>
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
				loadPageNoHeader('stream_gnmi_gateways.php?header=false&filter=' + encodeURIComponent($('#filter').val()) + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#rows').change(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_gnmi_gateways.php?header=false&clear=1');
				});
				$('#form_stream_gnmi_gateways').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<tr class='even'>
		<td><?php print __('gNMI Gateways run on edge networks, connect to gNMI devices and stream their telemetry to Cacti.  Add a gateway with the + above: Cacti creates its API Key and shows the lines for its .env.  Deploy it with the Docker Compose files in the plugin\'s gnmi directory; it registers through stream.php with that key.  Open a gateway to add the devices it streams from and the classes to stream.', 'stream');?></td>
	</tr>
	<?php

	html_end_box();

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (g.name LIKE ? OR g.hostname LIKE ? OR g.address LIKE ? OR g.uuid LIKE ? OR g.notes LIKE ?)';

		for ($i = 0; $i < 5; $i++) {
			$sql_params[] = '%' . get_request_var('filter') . '%';
		}
	}

	$display_text = array(
		'name'         => array('display' => __('Name', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'online'       => array('display' => __('Status', 'stream'), 'align' => 'left', 'sort' => 'DESC'),
		'hostname'     => array('display' => __('Hostname', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'address'      => array('display' => __('Address', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'registration' => array('display' => __('Registered Via', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'key_name'     => array('display' => __('API Key', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'version'      => array('display' => __('Version', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'devices'      => array('display' => __('Devices', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'streaming'    => array('display' => __('Streaming', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'errors'       => array('display' => __('Errors', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'backlog'      => array('display' => __('Backlog', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'metrics'      => array('display' => __('Metrics', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'last_seen'    => array('display' => __('Last Seen', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
	);

	// Only the columns above reach ORDER BY
	$sort = get_request_var('sort_column');
	$sort = isset($display_text[$sort]) ? $sort : 'name';
	$dir  = get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC';

	$total_rows = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_gnmi_gateways AS g
		$sql_where",
		$sql_params);

	$page = max(1, (int) get_request_var('page'));

	if (($page - 1) * $rows >= $total_rows && $total_rows > 0) {
		$page = (int) ceil($total_rows / $rows);
		set_request_var('page', $page);
	}

	$gateways = db_fetch_assoc_prepared("SELECT g.*, IFNULL(ak.name, '') AS key_name, " . stream_gnmi_online_sql('g') . " AS online,
		COUNT(t.id) AS devices,
		IFNULL(SUM(t.status = 'streaming'), 0) AS streaming,
		IFNULL(SUM(t.status = 'error'), 0) AS errors
		FROM stream_gnmi_gateways AS g
		LEFT JOIN stream_api_keys AS ak
		ON ak.id = g.api_key_id
		LEFT JOIN stream_gnmi_targets AS t
		ON t.gateway_id = g.id
		$sql_where
		GROUP BY g.id
		ORDER BY `$sort` $dir, g.name
		LIMIT " . (($page - 1) * $rows) . ', ' . $rows,
		$sql_params) ?: array();

	$colspan = cacti_sizeof($display_text) + 1;
	$nav     = html_nav_bar('stream_gnmi_gateways.php?filter=' . urlencode((string) get_request_var('filter')), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, $colspan, __('Gateways', 'stream'), 'page', 'main');

	form_start('stream_gnmi_gateways.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, $sort, $dir, false, 'stream_gnmi_gateways.php');

	foreach ($gateways as $g) {
		form_alternate_row('line' . $g['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_gateways.php?action=edit&id=' . $g['id']) . "'>" . filter_value((string) $g['name'], (string) get_request_var('filter')) . '</a>', $g['id']);
		form_selectable_cell(gnmi_gateway_status_html($g), $g['id']);
		form_selectable_cell(filter_value((string) $g['hostname'], (string) get_request_var('filter')), $g['id']);
		form_selectable_cell(filter_value((string) $g['address'], (string) get_request_var('filter')), $g['id']);
		form_selectable_cell($g['registration'] == 'database' ? __('Database', 'stream') : __('API', 'stream'), $g['id']);
		form_selectable_cell($g['key_name'] != '' ? html_escape($g['key_name']) : '<em>' . __('None', 'stream') . '</em>', $g['id']);
		form_selectable_cell(html_escape($g['version']), $g['id']);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_devices.php?reset=true&gateway=' . $g['id']) . "'>" . number_format_i18n((float) $g['devices']) . '</a>', $g['id'], '', 'right');
		form_selectable_cell(number_format_i18n((float) $g['streaming']), $g['id'], '', 'right');
		form_selectable_cell((int) $g['errors'] > 0 ? "<a class='linkEditMain deviceDown' href='" . html_escape('stream_gnmi_devices.php?reset=true&status=error&gateway=' . $g['id']) . "'>" . number_format_i18n((float) $g['errors']) . '</a>' : '0', $g['id'], '', 'right');
		form_selectable_cell(number_format_i18n((float) $g['backlog']), $g['id'], '', 'right');
		form_selectable_cell(number_format_i18n((float) $g['metrics']), $g['id'], '', 'right');
		form_selectable_cell($g['last_seen'] != '' ? html_escape($g['last_seen']) : __('Never', 'stream'), $g['id'], '', 'right');
		form_checkbox_cell($g['name'], $g['id']);
		form_end_row();
	}

	if (!cacti_sizeof($gateways)) {
		print "<tr class='tableRow'><td colspan='" . $colspan . "'><em>" . __('No gNMI Gateways', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($gateways)) {
		print $nav;
	}

	draw_actions_dropdown($gateway_actions);

	form_end();
}