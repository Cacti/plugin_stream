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

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/api_keys.php');
require_once($config['base_path'] . '/plugins/stream/includes/gnmi.php');

$key_actions = array(
	1 => __('Refresh', 'stream'),
	2 => __('Delete', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Creating, refreshing and deleting keys change state, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_api_keys.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			api_key_save();
		} else {
			api_key_actions();
		}

		break;
	case 'edit':
		top_header();

		api_key_edit();

		bottom_footer();

		break;
	default:
		top_header();

		api_keys();

		bottom_footer();

		break;
}

/**
 * Remembers a new key for the next page, which shows it once.
 *
 * @param string $name  The key's name.
 * @param string $token The key.
 *
 * @return void
 */
function api_key_remember(string $name, string $token): void {
	$_SESSION['stream_new_api_key'] = array('name' => $name, 'token' => $token);
}

/**
 * Saves a key's name and receivers.  A new key is generated here and shown
 * once on the list.
 *
 * @return void
 */
function api_key_save() {
	$id   = (int) get_filter_request_var('id');
	$name = trim((string) form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3));

	$receivers = get_nfilter_request_var('receivers');
	$receivers = is_array($receivers) ? array_filter($receivers, 'is_numeric') : array();

	if (is_error_message()) {
		header('Location: stream_api_keys.php?header=false&action=edit&id=' . $id);

		return;
	}

	if ($id > 0) {
		$hash = db_fetch_cell_prepared('SELECT hash FROM stream_api_keys WHERE id = ?', array($id));

		if ($hash === false || $hash === null) {
			raise_message(2);
			header('Location: stream_api_keys.php?header=false');

			return;
		}

		db_execute_prepared('UPDATE stream_api_keys SET name = ? WHERE id = ?', array($name, $id));
	} else {
		$key  = stream_api_key_generate();
		$hash = $key['hash'];

		db_execute_prepared('INSERT INTO stream_api_keys
			(name, prefix, hash, created_by, created)
			VALUES (?, ?, ?, ?, NOW())',
			array($name, $key['prefix'], $hash, (int) ($_SESSION['sess_user_id'] ?? 0)));

		$id = (int) db_fetch_insert_id();

		api_key_remember($name, $key['token']);
	}

	// A gNMI Gateway's key takes no receivers, so other senders cannot use it
	if (isset(stream_api_key_gateways()[$id])) {
		raise_message(1);
		header('Location: stream_api_keys.php?header=false');

		return;
	}

	if (!stream_api_key_assign($id, (string) $hash, $receivers)) {
		api_key_receivers_unreadable();
		header('Location: stream_api_keys.php?header=false');

		return;
	}

	raise_message(1);

	header('Location: stream_api_keys.php?header=false');
}

/**
 * Reports that a key's receivers could not be read, so they were left as they were.
 *
 * @return void
 */
function api_key_receivers_unreadable(): void {
	raise_message('stream_api_key_receivers', __('The Receivers of the API Key could not be read, so they were left unchanged.  Try again.', 'stream'), MESSAGE_LEVEL_ERROR);
}

/**
 * Confirms and runs the bulk actions of the key list.
 *
 * @return void
 */
function api_key_actions() {
	global $key_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			if (get_nfilter_request_var('drp_action') == '1') {
				// Only one new key can be shown at a time, so Refresh takes the first key selected
				$id       = (int) reset($selected);
				$gateways = stream_api_key_gateways();

				if (isset($gateways[$id])) {
					api_key_gateway_refused($gateways[$id]);

					header('Location: stream_api_keys.php?header=false');

					exit;
				}

				$token = stream_api_key_refresh($id);

				if ($token != '') {
					api_key_remember((string) db_fetch_cell_prepared('SELECT name FROM stream_api_keys WHERE id = ?', [$id]), $token);
				} else {
					api_key_receivers_unreadable();
				}
			} elseif (get_nfilter_request_var('drp_action') == '2') {
				$deletable = array();
				$refused   = array();

				foreach ($selected as $key_id) {
					$reason = api_key_in_use((int) $key_id);

					if ($reason === '') {
						$deletable[] = (int) $key_id;
					} else {
						$refused[] = $reason;
					}
				}

				if (cacti_sizeof($deletable) && !stream_api_key_delete($deletable)) {
					api_key_receivers_unreadable();
				}

				if (cacti_sizeof($refused)) {
					raise_message('stream_api_key_in_use', __('Keys still in use were kept: %s', html_escape(implode('; ', $refused)), 'stream'), MESSAGE_LEVEL_WARN);
				}
			}
		}

		header('Location: stream_api_keys.php?header=false');

		exit;
	}

	$list            = '';
	$items           = array();
	$gateways        = stream_api_key_gateways();
	$deletable_count = 0;

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$name   = html_escape(db_fetch_cell_prepared('SELECT name FROM stream_api_keys WHERE id = ?', array($matches[1])));
			$reason = get_nfilter_request_var('drp_action') == '2' ? api_key_in_use((int) $matches[1]) : '';

			$list   .= '<li>' . $name . ($reason !== '' ? ' <em>(' . __('kept: %s', html_escape($reason), 'stream') . ')</em>' : '') . '</li>';
			$items[] = $matches[1];

			if ($reason === '') {
				$deletable_count = ($deletable_count ?? 0) + 1;
			}
		}
	}

	$action = get_nfilter_request_var('drp_action');

	// A gateway's key is replaced by rotating it, which keeps the old one working while the gateway is updated
	if ($action == '1' && cacti_sizeof($items) == 1 && isset($gateways[(int) $items[0]])) {
		api_key_gateway_refused($gateways[(int) $items[0]]);
		header('Location: stream_api_keys.php?header=false');

		exit;
	}

	$prompts = array(
		1 => __('Click \'Continue\' to replace the following API Key with a new one.  Senders using the current key are refused from then on, so give them the new key, which is shown once.', 'stream'),
		2 => __n('Click \'Continue\' to delete the following API Key.', 'Click \'Continue\' to delete the following API Keys.  Keys still in use are kept.', cacti_sizeof($items), 'stream'),
	);

	// Keys still in use are listed as kept; with nothing left to delete there is nothing to confirm
	if ($action == '2' && cacti_sizeof($items) && empty($deletable_count)) {
		raise_message('stream_api_key_in_use', __('Every key selected is still in use, so none can be deleted.', 'stream'), MESSAGE_LEVEL_ERROR);
		header('Location: stream_api_keys.php?header=false');

		exit;
	}

	if (!cacti_sizeof($items) || !isset($prompts[$action]) || ($action == '1' && cacti_sizeof($items) > 1)) {
		raise_message($action == '1' && cacti_sizeof($items) > 1 ? 'stream_api_key_one' : 40, __('Refresh one API Key at a time, as its new key is shown only once.', 'stream'), MESSAGE_LEVEL_ERROR);
		header('Location: stream_api_keys.php?header=false');

		exit;
	}

	top_header();

	form_start('stream_api_keys.php');

	html_start_box($key_actions[$action], '60%', '', '3', 'center', '');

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
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($key_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Explains that a gNMI Gateway's key is rotated on the gateway's page.
 *
 * @param array $gateway The gateway the key belongs to.
 *
 * @return void
 */
function api_key_gateway_refused(array $gateway): void {
	raise_message('stream_api_key_gateway', __('This is the API Key of gNMI Gateway %s.  Use Rotate Key on Metric Gateways > Gateways instead: it shows the new key with the gateway\'s .env lines, and keeps this key working for %d hours while the gateway is updated.', html_escape($gateway['name']), STREAM_GNMI_KEY_GRACE_HOURS, 'stream'), MESSAGE_LEVEL_ERROR);
}

/**
 * Shows a new key once, with how a sender presents it.
 *
 * @return void
 */
function api_key_new_notice() {
	global $config;

	if (empty($_SESSION['stream_new_api_key']) || !is_array($_SESSION['stream_new_api_key'])) {
		return;
	}

	$new = $_SESSION['stream_new_api_key'];

	unset($_SESSION['stream_new_api_key']);

	$url = (read_config_option('base_url') != '' ? rtrim(read_config_option('base_url'), '/') . '/' : 'https://<cacti>' . $config['url_path']) . 'plugins/stream/stream.php';

	html_start_box(__esc('New API Key: %s', $new['name'], 'stream'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td>";
	print '<p><strong>' . __('Copy this key now.  It is shown only once; only its hash is kept.', 'stream') . '</strong></p>';
	print "<p><input type='text' readonly class='ui-state-default ui-corner-all' id='stream_new_api_key' size='80' value='" . html_escape($new['token']) . "'> ";
	print "<input type='button' class='ui-button ui-corner-all ui-widget' id='stream_copy_api_key' value='" . __esc('Copy', 'stream') . "'></p>";
	print '<p>' . __('Senders present it as a bearer token, for example in Telegraf:', 'stream') . '</p>';
	print "<pre>[[outputs.http]]\n  url = \"" . html_escape($url) . "\"\n  data_format = \"json\"\n  [outputs.http.headers]\n    Authorization = \"Bearer " . html_escape($new['token']) . "\"</pre>";
	print '</td></tr>';

	html_end_box();

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	$(function() {
		$('#stream_copy_api_key').on('click', function() {
			var key = $('#stream_new_api_key');

			key.trigger('select');

			if (navigator.clipboard) {
				navigator.clipboard.writeText(key.val());
			} else {
				document.execCommand('copy');
			}
		});
	});
	</script>
	<?php
}

/**
 * The edit form of a key: its name and the HTTP/HTTPS receivers that take it.
 *
 * @return void
 */
function api_key_edit() {
	$id  = (int) get_filter_request_var('id');
	$key = $id > 0 ? db_fetch_row_prepared('SELECT * FROM stream_api_keys WHERE id = ?', array($id)) : array();

	if ($id > 0 && !cacti_sizeof($key)) {
		raise_message(2);
		header('Location: stream_api_keys.php?header=false');

		return;
	}

	$receivers = $id > 0 ? stream_api_key_receivers($id) : [];
	$choices   = stream_api_key_receiver_choices();

	// Saving a form drawn without the real receivers would take the key from all of them
	if ($receivers === null || $choices === null) {
		api_key_receivers_unreadable();
		header('Location: stream_api_keys.php?header=false');

		return;
	}

	$gateway = stream_api_key_gateways()[$id] ?? null;

	$fields = array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('API Key', 'stream'),
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('A name for this key, such as the senders that use it.', 'stream'),
			'value' => $key['name'] ?? '',
			'max_length' => '100',
			'size' => '50',
		),
		'receivers' => array(
			'method' => 'drop_multi',
			'friendly_name' => __('Receivers', 'stream'),
			'description' => __('The HTTP/HTTPS Receivers that take this key.  A Receiver takes one key, so choosing it here replaces the key it had.  A Receiver no longer chosen is left without a key and disabled.  MQTT and AMQP brokers issue their own keys, which are entered on the Receiver.', 'stream'),
			'array' => $choices,
			'value' => implode(',', $receivers),
		),
		'id' => array(
			'method' => 'hidden',
			'value' => $id,
		),
	);

	// A gNMI Gateway's key takes no receivers; it is rotated on the gateway's page
	if ($gateway !== null) {
		$fields['receivers'] = array(
			'method' => 'custom',
			'friendly_name' => __('Used By', 'stream'),
			'description' => __('This key belongs to a gNMI Gateway, so no Receiver takes it.  Rotate it with Rotate Key on the gateway\'s page.', 'stream'),
			'value' => api_key_gateway_link($gateway),
		);
	}

	form_start('stream_api_keys.php', 'stream_api_key');

	html_start_box($id > 0 ? __esc('API Key [edit: %s]', $key['name'], 'stream') : __('API Key [new]', 'stream'), '100%', true, '3', 'center', '');

	if ($id == 0) {
		print "<tr class='even'><td colspan='2'>" . __('The key is generated when you save, and shown once.', 'stream') . '</td></tr>';
	}

	draw_edit_form(array(
		'config' => array('no_form_tag' => true),
		'fields' => $fields,
	));

	html_end_box(true, true);

	form_save_button('stream_api_keys.php', 'return');
}

/**
 * Lists the keys.
 *
 * @return void
 */
function api_keys() {
	global $key_actions;

	api_key_new_notice();

	stream_status_styles();

	$keys = db_fetch_assoc('SELECT ak.*, IFNULL(ua.username, "") AS creator,
		(SELECT GROUP_CONCAT(sr.name ORDER BY sr.name SEPARATOR ", ")
			FROM stream_receivers AS sr
			WHERE sr.api_key_id = ak.id) AS receivers
		FROM stream_api_keys AS ak
		LEFT JOIN user_auth AS ua
		ON ua.id = ak.created_by
		ORDER BY ak.name') ?: [];

	html_start_box(__('Stream API Keys', 'stream'), '100%', '', '3', 'center', 'stream_api_keys.php?action=edit');

	print "<tr class='even'><td>" . __('API Keys authenticate senders to HTTP/HTTPS Receivers.  Cacti generates each key, shows it once, and keeps only its hash.  Refresh replaces a key, for example when it may have leaked.  The keys of gNMI Gateways are listed here too, Used By their gateway; they are created and rotated on Metric Gateways > Gateways, not here.', 'stream') . '</td></tr>';

	html_end_box();

	form_start('stream_api_keys.php', 'chk');

	html_start_box('', '100%', '', '3', 'center', '');

	$gateways = stream_api_key_gateways();

	html_header_checkbox(array(
		array('display' => __('Name', 'stream'), 'align' => 'left'),
		array('display' => __('Key', 'stream'), 'align' => 'left'),
		array('display' => __('Status', 'stream'), 'align' => 'left', 'tip' => __('Active: in use.  Expires in D:H:M: a gNMI Gateway\'s previous key after a rotation, working until its grace period ends.  Expired: no longer works, and is deleted with the next Stream poller cycle.  Unused: no Receiver or gateway takes it.', 'stream')),
		array('display' => __('Used By', 'stream'), 'align' => 'left'),
		array('display' => __('Created By', 'stream'), 'align' => 'left'),
		array('display' => __('Created', 'stream'), 'align' => 'right'),
		array('display' => __('Last Refreshed', 'stream'), 'align' => 'right'),
		array('display' => __('Expires', 'stream'), 'align' => 'right'),
	), false);

	foreach ($keys as $k) {
		form_alternate_row('line' . $k['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_api_keys.php?action=edit&id=' . $k['id']) . "'>" . html_escape($k['name']) . '</a>', $k['id']);
		form_selectable_cell(html_escape('cacti_stream_' . $k['prefix'] . '_…'), $k['id']);
		form_selectable_cell(api_key_status_pill($gateways[(int) $k['id']] ?? null, (string) $k['receivers']), $k['id']);
		if (isset($gateways[(int) $k['id']])) {
			form_selectable_cell(api_key_gateway_link($gateways[(int) $k['id']]), $k['id']);
		} else {
			form_selectable_cell($k['receivers'] != '' ? html_escape($k['receivers']) : '<em>' . __('None', 'stream') . '</em>', $k['id']);
		}
		form_selectable_cell(html_escape($k['creator']), $k['id']);
		form_selectable_cell(html_escape($k['created']), $k['id'], '', 'right');
		form_selectable_cell($k['refreshed'] != '' ? html_escape($k['refreshed']) : __('Never', 'stream'), $k['id'], '', 'right');
		form_selectable_cell(!empty($gateways[(int) $k['id']]['previous']) ? html_escape($gateways[(int) $k['id']]['expires']) : __('Never', 'stream'), $k['id'], '', 'right');
		form_checkbox_cell($k['name'], $k['id']);
		form_end_row();
	}

	if (!cacti_sizeof($keys)) {
		print "<tr class='tableRow'><td colspan='9'><em>" . __('No Stream API Keys', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	draw_actions_dropdown($key_actions);

	form_end();
}

/**
 * A link to the gNMI Gateway a key belongs to.
 *
 * @param array $gateway id, name and previous.
 *
 * @return string The link.
 */
function api_key_gateway_link(array $gateway): string {
	$link = "<a class='linkEditMain' href='" . html_escape('stream_gnmi_gateways.php?action=edit&id=' . $gateway['id']) . "'>" . __esc('gNMI Gateway %s', $gateway['name'], 'stream') . '</a>';

	return $gateway['previous'] ? $link . ' <em>(' . __('previous key, until its grace period ends', 'stream') . ')</em>' : $link;
}

/**
 * The status pill of a key: Active, Expires in D:H:M during a gNMI
 * Gateway's grace period, Expired, or Unused.
 *
 * @param array|null $gateway   The gateway it belongs to, from stream_api_key_gateways().
 * @param string     $receivers The Receivers that take it.
 *
 * @return string The pill.
 */
function api_key_status_pill(?array $gateway, string $receivers): string {
	if ($gateway !== null && $gateway['previous']) {
		if ($gateway['remaining'] > 0) {
			return stream_status_pill(__('Expires in %s', stream_api_key_ttl($gateway['remaining']), 'stream'), 'deviceRecovering', __('Works until %s, while the gateway is updated to its new key.', $gateway['expires'], 'stream'));
		}

		return stream_status_pill(__('Expired', 'stream'), 'deviceDown', __('No longer works; the Stream poller deletes it with its next cycle.', 'stream'));
	}

	if ($gateway !== null || $receivers !== '') {
		return stream_status_pill(__('Active', 'stream'), 'deviceUp');
	}

	return stream_status_pill(__('Unused', 'stream'), 'deviceDisabled', __('No Receiver or gNMI Gateway takes this key.', 'stream'));
}

/**
 * Why a key cannot be deleted, read now.
 *
 * @param int $key_id The key.
 *
 * @return string The reason, or '' when it may be deleted.
 */
function api_key_in_use(int $key_id): string {
	$receivers = (string) db_fetch_cell_prepared('SELECT GROUP_CONCAT(name ORDER BY name SEPARATOR ", ") FROM stream_receivers WHERE api_key_id = ?', array($key_id));

	return stream_api_key_in_use($key_id, $receivers, stream_api_key_gateways());
}
