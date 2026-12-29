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
 * Metric Gateways > Credentials: user names and passwords shared by
 * gNMI Gateway Devices, so a password changes in one place.  Passwords are kept
 * encrypted, and given only to the gateways of the devices that use them.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/gnmi.php');

$credential_actions = array(
	1 => __('Delete', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		if (!stream_request_is_post()) {
			header('Location: stream_gnmi_credentials.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			gnmi_credential_save();
		} else {
			gnmi_credential_actions();
		}

		break;
	case 'edit':
		top_header();

		gnmi_credential_edit();

		bottom_footer();

		break;
	default:
		top_header();

		gnmi_credentials();

		bottom_footer();

		break;
}

/**
 * Saves a credential profile.  A changed password is sealed again for the
 * gateways of the devices using it.
 *
 * @return void
 */
function gnmi_credential_save() {
	$id       = (int) get_filter_request_var('id');
	$name     = trim((string) form_input_validate(get_nfilter_request_var('name'), 'name', '^[^\x00-\x1F]{1,100}\z', false, 3));
	$username = substr(trim((string) get_nfilter_request_var('username')), 0, 100);
	$notes    = substr(trim((string) get_nfilter_request_var('notes')), 0, 255);
	$stored   = $id > 0 ? db_fetch_row_prepared('SELECT * FROM stream_gnmi_credentials WHERE id = ?', array($id)) : array();

	if ($id > 0 && !cacti_sizeof($stored)) {
		raise_message(2);
		header('Location: stream_gnmi_credentials.php?header=false');

		return;
	}

	if (!is_error_message() && db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_gnmi_credentials WHERE name = ? AND id != ?', array($name, $id))) {
		$_SESSION['sess_error_fields']['name'] = 'name';
		raise_message('stream_gnmi_credential_name', __('Another credential profile has this Name.', 'stream'), MESSAGE_LEVEL_ERROR);
	}

	$stored_password = (string) ($stored['password'] ?? '');
	$password        = stream_form_secret('password', $stored_password);

	if ($password !== $stored_password && strlen($password) > STREAM_GNMI_MAX_PASSWORD) {
		$_SESSION['sess_error_fields']['password'] = 'password';
		raise_message('stream_gnmi_credential_password', __('The password may be at most %d characters long.', STREAM_GNMI_MAX_PASSWORD, 'stream'), MESSAGE_LEVEL_ERROR);
	}

	if (is_error_message()) {
		header('Location: stream_gnmi_credentials.php?header=false&action=edit&id=' . $id);

		return;
	}

	if ($password !== $stored_password && $password !== '') {
		$password = stream_gnmi_encrypt($password);
	}

	if ($id > 0) {
		db_execute_prepared('UPDATE stream_gnmi_credentials
			SET name = ?, username = ?, password = ?, notes = ?
			WHERE id = ?',
			array($name, $username, $password, $notes, $id));
	} else {
		db_execute_prepared('INSERT INTO stream_gnmi_credentials
			(name, username, password, notes)
			VALUES (?, ?, ?, ?)',
			array($name, $username, $password, $notes));

		$id = (int) db_fetch_insert_id();
	}

	// The copies sealed to the keys of the gateways whose devices use it
	stream_gnmi_reseal('credential_id', $id);

	raise_message(1);

	header('Location: stream_gnmi_credentials.php?header=false');
}

/**
 * Confirms and runs the bulk actions on credential profiles.  A profile in
 * use is not deleted, as its devices would have no credentials.
 *
 * @return void
 */
function gnmi_credential_actions() {
	global $credential_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false && get_nfilter_request_var('drp_action') == '1') {
			$kept = 0;

			foreach ($selected as $id) {
				if (db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_gnmi_targets WHERE credential_id = ?', array((int) $id))) {
					$kept++;

					continue;
				}

				db_execute_prepared('DELETE FROM stream_gnmi_credentials WHERE id = ?', array((int) $id));
			}

			if ($kept > 0) {
				raise_message('stream_gnmi_credential_used', __('%d credential profiles are used by gNMI Gateway Devices and were kept.  Give those devices other credentials first.', $kept, 'stream'), MESSAGE_LEVEL_WARN);
			}
		}

		header('Location: stream_gnmi_credentials.php?header=false');

		return;
	}

	$list  = '';
	$array = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			$array[] = (int) $matches[1];
			$list   .= '<li>' . html_escape((string) db_fetch_cell_prepared('SELECT name FROM stream_gnmi_credentials WHERE id = ?', array((int) $matches[1]))) . '</li>';
		}
	}

	$action = (int) get_nfilter_request_var('drp_action');

	top_header();

	form_start('stream_gnmi_credentials.php');

	html_start_box($credential_actions[$action] ?? '', '60%', '', '3', 'center', '');

	if (cacti_sizeof($array) && isset($credential_actions[$action])) {
		print "<tr><td class='textArea'><p>" . __('Click \'Continue\' to delete these credential profiles.  Profiles used by gNMI Gateway Devices are kept.', 'stream') . "</p><div class='itemlist'><ul>$list</ul></div></td></tr>";

		$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel', 'stream') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue', 'stream') . "'>";
	} else {
		raise_message(40);
		header('Location: stream_gnmi_credentials.php?header=false');

		return;
	}

	print "<tr><td class='saveRow'>
		<input type='hidden' name='action' value='actions'>
		<input type='hidden' name='selected_items' value='" . (isset($array) ? serialize($array) : '') . "'>
		<input type='hidden' name='drp_action' value='" . $action . "'>
		$save_html
	</td></tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Edits a credential profile.
 *
 * @return void
 */
function gnmi_credential_edit() {
	$id         = (int) get_filter_request_var('id');
	$credential = $id > 0 ? db_fetch_row_prepared('SELECT * FROM stream_gnmi_credentials WHERE id = ?', array($id)) : array();

	if ($id > 0 && !cacti_sizeof($credential)) {
		raise_message(2);
		header('Location: stream_gnmi_credentials.php?header=false');

		return;
	}

	$fields = array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('Credential Profile', 'stream'),
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('A name to choose this profile by on gNMI Gateway Devices.', 'stream'),
			'value' => $credential['name'] ?? '',
			'max_length' => '100',
			'size' => '40',
		),
		'username' => array(
			'method' => 'textbox',
			'friendly_name' => __('User Name', 'stream'),
			'description' => __('The user gateways log in to the devices with.', 'stream'),
			'value' => $credential['username'] ?? '',
			'max_length' => '100',
			'size' => '30',
		),
		'password' => array(
			'method' => 'custom',
			'friendly_name' => __('Password', 'stream'),
			'description' => __('Kept encrypted in Cacti, and given only to the gateways of the devices using this profile.  Leave it blank to keep the stored password, or Clear it.', 'stream'),
			'value' => stream_secret_field_html('password', (string) ($credential['password'] ?? '') !== '', STREAM_GNMI_MAX_PASSWORD, 30),
		),
		'notes' => array(
			'method' => 'textbox',
			'friendly_name' => __('Notes', 'stream'),
			'description' => __('What the profile is for, or who looks after the account.', 'stream'),
			'value' => $credential['notes'] ?? '',
			'max_length' => '255',
			'size' => '80',
		),
		'id' => array(
			'method' => 'hidden',
			'value' => $id,
		),
	);

	form_start('stream_gnmi_credentials.php', 'stream_gnmi_credential');

	html_start_box($id > 0 ? __esc('gNMI Gateway Credentials [edit: %s]', $credential['name'], 'stream') : __('gNMI Gateway Credentials [new]', 'stream'), '100%', true, '3', 'center', '');

	draw_edit_form(array(
		'config' => array('no_form_tag' => true),
		'fields' => $fields,
	));

	html_end_box(true, true);

	form_save_button('stream_gnmi_credentials.php', 'return');
}

/**
 * Lists the credential profiles, with a search, page size, standard
 * pagination and sortable columns.
 *
 * @return void
 */
function gnmi_credentials() {
	global $item_rows, $credential_actions;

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

	validate_store_request_vars($filters, 'sess_stream_gnmi_credentials');
	/* ================= input validation ================= */

	$rows = get_request_var('rows') == '-1' ? (int) read_config_option('num_rows_table') : (int) get_request_var('rows');
	$rows = max(1, $rows);

	html_start_box(__('gNMI Gateway Credentials', 'stream'), '100%', '', '3', 'center', 'stream_gnmi_credentials.php?action=edit&id=0');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_gnmi_credentials' action='stream_gnmi_credentials.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Profiles', 'stream');?></td>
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
				loadPageNoHeader('stream_gnmi_credentials.php?header=false&filter=' + encodeURIComponent($('#filter').val()) + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#rows').change(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_gnmi_credentials.php?header=false&clear=1');
				});
				$('#form_stream_gnmi_credentials').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<tr class='even'>
		<td><?php print __('User names and passwords that gNMI Gateway Devices share, so a password changes in one place.  Choose a profile in a device\'s Credentials.  Passwords are kept encrypted and given only to the gateways of the devices using them.', 'stream');?></td>
	</tr>
	<?php

	html_end_box();

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (c.name LIKE ? OR c.username LIKE ? OR c.notes LIKE ?)';

		for ($i = 0; $i < 3; $i++) {
			$sql_params[] = '%' . get_request_var('filter') . '%';
		}
	}

	$display_text = array(
		'name'     => array('display' => __('Name', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'username' => array('display' => __('User Name', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'notes'    => array('display' => __('Notes', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'devices'  => array('display' => __('Devices', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'created'  => array('display' => __('Created', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
	);

	// Only the columns above reach ORDER BY
	$sort = get_request_var('sort_column');
	$sort = isset($display_text[$sort]) ? $sort : 'name';
	$dir  = get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC';

	$total_rows = (int) db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_gnmi_credentials AS c
		$sql_where",
		$sql_params);

	$page = max(1, (int) get_request_var('page'));

	if (($page - 1) * $rows >= $total_rows && $total_rows > 0) {
		$page = (int) ceil($total_rows / $rows);
		set_request_var('page', $page);
	}

	$credentials = db_fetch_assoc_prepared("SELECT c.*,
		(SELECT COUNT(*)
			FROM stream_gnmi_targets AS t
			WHERE t.credential_id = c.id) AS devices
		FROM stream_gnmi_credentials AS c
		$sql_where
		ORDER BY `$sort` $dir, c.name
		LIMIT " . (($page - 1) * $rows) . ', ' . $rows,
		$sql_params) ?: array();

	$colspan = cacti_sizeof($display_text) + 1;
	$nav     = html_nav_bar('stream_gnmi_credentials.php?filter=' . urlencode((string) get_request_var('filter')), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, $colspan, __('Profiles', 'stream'), 'page', 'main');

	form_start('stream_gnmi_credentials.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, $sort, $dir, false, 'stream_gnmi_credentials.php');

	foreach ($credentials as $c) {
		form_alternate_row('line' . $c['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_gnmi_credentials.php?action=edit&id=' . $c['id']) . "'>" . filter_value((string) $c['name'], (string) get_request_var('filter')) . '</a>', $c['id']);
		form_selectable_cell(html_escape((string) $c['username']), $c['id']);
		form_selectable_cell(html_escape((string) $c['notes']), $c['id']);
		form_selectable_cell(number_format_i18n((int) $c['devices']), $c['id'], '', 'right');
		form_selectable_cell(html_escape((string) $c['created']), $c['id'], '', 'right');
		form_checkbox_cell($c['name'], $c['id']);
		form_end_row();
	}

	if (!cacti_sizeof($credentials)) {
		print "<tr class='tableRow'><td colspan='" . $colspan . "'><em>" . __('No gNMI Gateway Credentials', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($credentials)) {
		print $nav;
	}

	draw_actions_dropdown($credential_actions);

	form_end();
}
