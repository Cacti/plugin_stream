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
require_once($config['base_path'] . '/plugins/stream/includes/status.php');

$rule_actions = array(
	1 => __('Delete', 'stream'),
	2 => __('Disable', 'stream'),
	3 => __('Enable', 'stream'),
	4 => __('Duplicate', 'stream'),
	5 => __('Apply to Existing Stream Devices', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Saving and the bulk actions change state, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_rules.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			rule_save();
		} else {
			rule_actions();
		}

		break;
	case 'move_up':
	case 'move_down':
		// Reordering changes state, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			rule_move(get_request_var('action') == 'move_up' ? -1 : 1);
		}

		header('Location: stream_rules.php?header=false');

		break;
	case 'edit':
		top_header();

		rule_edit();

		bottom_footer();

		break;
	default:
		top_header();

		rules();

		bottom_footer();

		break;
}

/**
 * The fields of the rule edit form.
 *
 * @return array The form fields.
 */
function rule_fields(): array {
	$timeouts = array(0 => __('Stream Setting', 'stream')) + stream_timeout_options();
	$subst    = __('Substitutions: |host|, |host:N| (the Nth capture of the hostname pattern), |address|, |provider| and |tag:name|.  Leave empty for Cacti\'s default.', 'stream');

	return array(
		'spacer0' => array(
			'method' => 'spacer',
			'friendly_name' => __('Rule', 'stream'),
		),
		'name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Name', 'stream'),
			'description' => __('A name for this rule.', 'stream'),
			'value' => '|arg1:name|',
			'max_length' => '100',
			'size' => '50',
		),
		'enabled' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Enabled', 'stream'),
			'description' => __('Rules are checked in sequence, and the first enabled rule that matches a new sender decides its Device.', 'stream'),
			'value' => '|arg1:enabled|',
			'default' => 'on',
		),
		'spacer1' => array(
			'method' => 'spacer',
			'friendly_name' => __('Match', 'stream'),
		),
		'provider' => array(
			'method' => 'drop_sql',
			'friendly_name' => __('Provider', 'stream'),
			'description' => __('Only match senders of this provider.', 'stream'),
			'value' => '|arg1:provider|',
			'none_value' => __('Any', 'stream'),
			'sql' => 'SELECT DISTINCT provider AS id, provider AS name FROM stream_providers ORDER BY provider',
			'default' => '0',
		),
		'host_match_type' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Hostname Match', 'stream'),
			'description' => __('How the hostname pattern is read.  A wildcard uses * and ?, each of which can be used as |host:N|.  A regular expression is case insensitive and is not anchored unless it uses ^ and $.', 'stream'),
			'value' => '|arg1:host_match_type|',
			'array' => array(
				STREAM_RULE_HOST_ANY      => __('Any Hostname', 'stream'),
				STREAM_RULE_HOST_WILDCARD => __('Wildcard', 'stream'),
				STREAM_RULE_HOST_REGEX    => __('Regular Expression', 'stream'),
			),
			'default' => STREAM_RULE_HOST_ANY,
		),
		'host_match' => array(
			'method' => 'textbox',
			'friendly_name' => __('Hostname Pattern', 'stream'),
			'description' => __('The pattern the reported hostname must match, for example web-* or ^(nyc|lon)-r(\d+)-.', 'stream'),
			'value' => '|arg1:host_match|',
			'max_length' => '255',
			'size' => '50',
		),
		'address_match' => array(
			'method' => 'textbox',
			'friendly_name' => __('Address Networks', 'stream'),
			'description' => __('Addresses and CIDR networks, separated by commas or spaces, that the sender must be in.  For HTTPS this is the address the data came from; MQTT and AMQP only reveal their broker, so their hostname is resolved instead.', 'stream'),
			'value' => '|arg1:address_match|',
			'max_length' => '1024',
			'size' => '80',
		),
		'tag_name' => array(
			'method' => 'textbox',
			'friendly_name' => __('Tag Name', 'stream'),
			'description' => __('A tag the sender must have, such as datacenter.', 'stream'),
			'value' => '|arg1:tag_name|',
			'max_length' => '64',
			'size' => '30',
		),
		'tag_match' => array(
			'method' => 'textbox',
			'friendly_name' => __('Tag Value Pattern', 'stream'),
			'description' => __('A case insensitive regular expression the tag value must match.  Leave empty to only require the tag.', 'stream'),
			'value' => '|arg1:tag_match|',
			'max_length' => '255',
			'size' => '50',
		),
		'spacer2' => array(
			'method' => 'spacer',
			'friendly_name' => __('Device', 'stream'),
		),
		'ignore_sender' => array(
			'method' => 'checkbox',
			'friendly_name' => __('Ignore Sender', 'stream'),
			'description' => __('Do not create Devices for matching senders.  Their data is still received and shown under Data Streams.', 'stream'),
			'value' => '|arg1:ignore_sender|',
			'default' => '',
		),
		'attach_match' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Attach To Existing Device', 'stream'),
			'description' => __('Store the sender\'s data on an existing Device that is not a Stream Device, such as an SNMP polled router that also streams telemetry, found by this column.  The Device keeps its Device Template, availability method and Data Collector, and gets the data queries of the sender\'s Device Template.  When several Devices match, none is chosen and the sender needs attention on Data Streams > Devices.  When none matches, a new Device is created as below.', 'stream'),
			'value' => '|arg1:attach_match|',
			'array' => array('' => __('No, Use the Attach to Existing Devices Setting', 'stream')) + stream_attach_columns(),
			'default' => '',
		),
		'attach_value' => array(
			'method' => 'textbox',
			'friendly_name' => __('Existing Device Name', 'stream'),
			'description' => __('The name to look for.  A hostname or SNMP System Name also matches as the first part of a fully qualified name.', 'stream') . ' ' . $subst,
			'value' => '|arg1:attach_value|',
			'default' => '|host|',
			'max_length' => '255',
			'size' => '50',
		),
		'spacer3' => array(
			'method' => 'spacer',
			'friendly_name' => __('New Device', 'stream'),
		),
		'host_template_id' => array(
			'method' => 'drop_sql',
			'friendly_name' => __('Device Template', 'stream'),
			'description' => __('The Device Template, and with it the Device Class, of new Devices.', 'stream'),
			'value' => '|arg1:host_template_id|',
			'none_value' => __('Provider Default', 'stream'),
			'sql' => 'SELECT id, name FROM host_template ORDER BY name',
			'default' => '0',
		),
		'description' => array(
			'method' => 'textbox',
			'friendly_name' => __('Description', 'stream'),
			'description' => __('The Device description.', 'stream') . ' ' . $subst,
			'value' => '|arg1:description|',
			'max_length' => '255',
			'size' => '50',
		),
		'site' => array(
			'method' => 'textbox',
			'friendly_name' => __('Site', 'stream'),
			'description' => __('The Site name.  A new name creates the Site.', 'stream') . ' ' . $subst,
			'value' => '|arg1:site|',
			'max_length' => '255',
			'size' => '50',
		),
		'location' => array(
			'method' => 'textbox',
			'friendly_name' => __('Location', 'stream'),
			'description' => __('The Device location.', 'stream') . ' ' . $subst,
			'value' => '|arg1:location|',
			'max_length' => '255',
			'size' => '50',
		),
		'external_id' => array(
			'method' => 'textbox',
			'friendly_name' => __('External ID', 'stream'),
			'description' => __('The Device External ID.', 'stream') . ' ' . $subst,
			'value' => '|arg1:external_id|',
			'max_length' => '255',
			'size' => '50',
		),
		'stream_timeout' => array(
			'method' => 'drop_array',
			'friendly_name' => __('Stream Device Down Timeout', 'stream'),
			'description' => __('How long the Device may go without data before it is down.', 'stream'),
			'value' => '|arg1:stream_timeout|',
			'array' => $timeouts,
			'default' => '0',
		),
		'id' => array(
			'method' => 'hidden_zero',
			'value' => '|arg1:id|',
		),
		'save_component_rule' => array(
			'method' => 'hidden',
			'value' => '1',
		),
	);
}

/**
 * Validates and saves a rule from the edit form.
 *
 * @return void
 */
function rule_save() {
	if (!isset_request_var('save_component_rule')) {
		header('Location: stream_rules.php?header=false');

		return;
	}

	$save['id']               = form_input_validate(get_nfilter_request_var('id'), 'id', '^[0-9]+$', false, 3);
	$save['name']             = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
	$save['enabled']          = isset_request_var('enabled') ? 'on' : '';
	$save['provider']         = form_input_validate(get_nfilter_request_var('provider'), 'provider', '^([a-z0-9_]+)?$', true, 3);
	$save['host_match_type']  = form_input_validate(get_nfilter_request_var('host_match_type'), 'host_match_type', '^[0-2]$', false, 3);
	$save['host_match']       = form_input_validate(get_nfilter_request_var('host_match'), 'host_match', '', true, 3);
	$save['address_match']    = form_input_validate(get_nfilter_request_var('address_match'), 'address_match', '', true, 3);
	$save['tag_name']         = form_input_validate(get_nfilter_request_var('tag_name'), 'tag_name', '', true, 3);
	$save['tag_match']        = form_input_validate(get_nfilter_request_var('tag_match'), 'tag_match', '', true, 3);
	$save['ignore_sender']    = isset_request_var('ignore_sender') ? 'on' : '';
	$save['host_template_id'] = form_input_validate(get_nfilter_request_var('host_template_id'), 'host_template_id', '^[0-9]+$', false, 3);
	$save['description']      = form_input_validate(get_nfilter_request_var('description'), 'description', '', true, 3);
	$save['site']             = form_input_validate(get_nfilter_request_var('site'), 'site', '', true, 3);
	$save['location']         = form_input_validate(get_nfilter_request_var('location'), 'location', '', true, 3);
	$save['external_id']      = form_input_validate(get_nfilter_request_var('external_id'), 'external_id', '', true, 3);
	$save['stream_timeout']   = form_input_validate(get_nfilter_request_var('stream_timeout'), 'stream_timeout', '^[0-9]+$', false, 3);
	$save['attach_match']     = form_input_validate(get_nfilter_request_var('attach_match'), 'attach_match', '^(any|hostname|description|sysname)?$', true, 3);
	$save['attach_value']     = form_input_validate(get_nfilter_request_var('attach_value'), 'attach_value', '', true, 3);

	if ($save['attach_value'] == '') {
		$save['attach_value'] = '|host|';
	}

	if ($save['provider'] == '0') {
		$save['provider'] = '';
	}

	if (!stream_rule_pattern_valid((string) $save['host_match'], (int) $save['host_match_type'])) {
		raise_message('stream_rule_host', __('The Hostname Pattern is not a valid pattern.', 'stream'), MESSAGE_LEVEL_ERROR);
		$_SESSION['sess_error_fields']['host_match'] = 'host_match';
	}

	if (!stream_rule_pattern_valid((string) $save['tag_match'], STREAM_RULE_HOST_REGEX)) {
		raise_message('stream_rule_tag', __('The Tag Value Pattern is not a valid regular expression.', 'stream'), MESSAGE_LEVEL_ERROR);
		$_SESSION['sess_error_fields']['tag_match'] = 'tag_match';
	}

	if (!stream_rule_networks_valid((string) $save['address_match'])) {
		raise_message('stream_rule_address', __('The Address Networks must be IP addresses or CIDR networks.', 'stream'), MESSAGE_LEVEL_ERROR);
		$_SESSION['sess_error_fields']['address_match'] = 'address_match';
	}

	if (empty($save['id'])) {
		$save['sequence'] = (int) db_fetch_cell('SELECT MAX(sequence) FROM stream_device_rules') + 1;
	}

	$id = 0;

	if (!is_error_message()) {
		$id = sql_save($save, 'stream_device_rules');

		raise_message($id ? 1 : 2);
	}

	header('Location: stream_rules.php?header=false&action=edit&id=' . (empty($id) ? get_filter_request_var('id') : $id));
}

/**
 * Moves a rule up or down in the sequence.
 *
 * @param int $direction -1 for up, 1 for down.
 *
 * @return void
 */
function rule_move(int $direction) {
	$id    = get_filter_request_var('id');
	$rules = array_rekey(db_fetch_assoc('SELECT id FROM stream_device_rules ORDER BY sequence, id'), 'id', 'id');
	$order = array_values($rules);
	$pos   = array_search($id, $order);

	if ($pos === false || !isset($order[$pos + $direction])) {
		return;
	}

	$order[$pos]              = $order[$pos + $direction];
	$order[$pos + $direction] = $id;

	foreach ($order as $sequence => $rule_id) {
		db_execute_prepared('UPDATE stream_device_rules SET sequence = ? WHERE id = ?', array($sequence + 1, $rule_id));
	}
}

/**
 * Confirms and runs the bulk actions of the rule list.
 *
 * @return void
 */
function rule_actions() {
	global $rule_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			$action = get_nfilter_request_var('drp_action');

			if ($action == '1') {
				db_execute('DELETE FROM stream_device_rules WHERE ' . array_to_sql_or($selected, 'id'));
			} elseif ($action == '2') {
				db_execute('UPDATE stream_device_rules SET enabled = "" WHERE ' . array_to_sql_or($selected, 'id'));
			} elseif ($action == '3') {
				db_execute('UPDATE stream_device_rules SET enabled = "on" WHERE ' . array_to_sql_or($selected, 'id'));
			} elseif ($action == '4') {
				foreach ($selected as $id) {
					$rule = db_fetch_row_prepared('SELECT * FROM stream_device_rules WHERE id = ?', array($id));

					if (cacti_sizeof($rule)) {
						$rule['id']       = 0;
						$rule['name']     = __('%s (copy)', $rule['name'], 'stream');
						$rule['enabled']  = '';
						$rule['sequence'] = (int) db_fetch_cell('SELECT MAX(sequence) FROM stream_device_rules') + 1;

						sql_save($rule, 'stream_device_rules');
					}
				}
			} elseif ($action == '5') {
				$changed = stream_apply_rules($selected);

				raise_message('stream_rules_applied', sprintf(__n('%d Stream Device was updated.', '%d Stream Devices were updated.', $changed, 'stream'), $changed), MESSAGE_LEVEL_INFO);
			}
		}

		header('Location: stream_rules.php?header=false');

		exit;
	}

	$list  = '';
	$items = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$list   .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM stream_device_rules WHERE id = ?', array($matches[1]))) . '</li>';
			$items[] = $matches[1];
		}
	}

	if (!cacti_sizeof($items)) {
		raise_message(40);
		header('Location: stream_rules.php?header=false');

		exit;
	}

	$action = get_nfilter_request_var('drp_action');

	$prompts = array(
		1 => __n('Click \'Continue\' to delete the following Stream Device Rule.', 'Click \'Continue\' to delete the following Stream Device Rules.', cacti_sizeof($items), 'stream'),
		2 => __n('Click \'Continue\' to disable the following Stream Device Rule.', 'Click \'Continue\' to disable the following Stream Device Rules.', cacti_sizeof($items), 'stream'),
		3 => __n('Click \'Continue\' to enable the following Stream Device Rule.', 'Click \'Continue\' to enable the following Stream Device Rules.', cacti_sizeof($items), 'stream'),
		4 => __n('Click \'Continue\' to duplicate the following Stream Device Rule.  The copy is disabled.', 'Click \'Continue\' to duplicate the following Stream Device Rules.  The copies are disabled.', cacti_sizeof($items), 'stream'),
		5 => __('Click \'Continue\' to apply the following rules to the existing Stream Devices whose first matching rule they are.  The values the rules set overwrite the Devices\' current values, including ones edited by hand.  Ignore rules do not change existing Devices.', 'stream'),
	);

	if (!isset($prompts[$action])) {
		header('Location: stream_rules.php?header=false');

		exit;
	}

	top_header();

	form_start('stream_rules.php');

	html_start_box($rule_actions[$action], '60%', '', '3', 'center', '');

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
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($rule_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Shows the rule edit form and, for a saved rule, the senders it matches.
 *
 * @return void
 */
function rule_edit() {
	$id = get_filter_request_var('id');

	if (!empty($id)) {
		$rule   = db_fetch_row_prepared('SELECT * FROM stream_device_rules WHERE id = ?', array($id));
		$header = __esc('Stream Device Rule [edit: %s]', $rule['name'], 'stream');
	} else {
		$rule   = array();
		$header = __('Stream Device Rule [new]', 'stream');
	}

	form_start('stream_rules.php', 'stream_rule');

	$fields = rule_fields();

	html_start_box($header, '100%', true, '3', 'center', '');

	draw_edit_form(array(
		'config' => array('no_form_tag' => true),
		'fields' => inject_form_variables($fields, $rule),
	));

	html_end_box(true, true);

	form_save_button('stream_rules.php', 'return');

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	$(function() {
		function ruleFields() {
			$('#row_host_match').toggle($('#host_match_type').val() != '0');
			$('#row_tag_match').toggle($('#tag_name').val() != '');

			var ignore = $('#ignore_sender').is(':checked');

			$.each(['attach_match', 'host_template_id', 'description', 'site', 'location', 'external_id', 'stream_timeout', 'spacer3'], function(index, field) {
				$('#row_' + field).toggle(!ignore);
			});

			$('#row_attach_value').toggle(!ignore && $('#attach_match').val() != '');
		}

		$('#host_match_type, #ignore_sender, #attach_match').on('change', ruleFields);
		$('#tag_name').on('keyup change', ruleFields);
		ruleFields();
	});
	</script>
	<?php

	if (cacti_sizeof($rule)) {
		rule_preview($rule);
	}
}

/**
 * Lists the senders already reporting that a rule matches, and what their
 * new Devices would get.
 *
 * @param array $rule The rule.
 *
 * @return void
 */
function rule_preview(array $rule) {
	global $config, $item_rows;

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
		)
	);

	validate_store_request_vars($filters, 'sess_stream_rule_senders');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = (int) read_config_option('num_rows_table');
	} else {
		$rows = (int) get_request_var('rows');
	}

	$rows = max(1, $rows);
	$page = max(1, (int) get_request_var('page'));
	$url  = 'stream_rules.php?action=edit&id=' . (int) $rule['id'];

	html_start_box(__('Senders This Rule Matches', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_rule_senders' action='stream_rules.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'stream');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' name='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Senders', 'stream');?>
					</td>
					<td>
						<select id='rows' name='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>':'>') . __('Default', 'stream');?></option>
							<?php
							if (cacti_sizeof($item_rows)) {
								foreach ($item_rows as $key => $value) {
									print "<option value='" . $key . "'" . (get_request_var('rows') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<span>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go', 'stream');?>' title='<?php print __esc('Set/Refresh Filters', 'stream');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear', 'stream');?>' title='<?php print __esc('Clear Filters', 'stream');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
			$(function() {
				var senderUrl = '<?php print $url;?>&header=false';

				function loadSenders(url) {
					if (typeof loadUrl == 'function') {
						loadUrl({ url: url });
					} else {
						loadPageNoHeader(url);
					}
				}

				function applyFilter() {
					loadSenders(senderUrl + '&filter=' + encodeURIComponent($('#filter').val()) + '&rows=' + $('#rows').val());
				}

				$('#refresh').on('click', applyFilter);
				$('#rows').on('change', applyFilter);

				$('#clear').on('click', function() {
					loadSenders(senderUrl + '&clear=1');
				});

				$('#form_rule_senders').on('submit', function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<?php

	stream_automation_notice();

	html_end_box();

	// Check the rule in its place even when it is disabled
	$rules = db_fetch_assoc_prepared('SELECT * FROM stream_device_rules WHERE enabled = "on" OR id = ? ORDER BY sequence, id', array($rule['id'])) ?: array();

	foreach ($rules as &$r) {
		$r['enabled'] = 'on';
	}
	unset($r);

	// Matching only needs tags, or a resolved address, when a rule matches on one, so the shown page fetches its own otherwise
	$match_tags    = false;
	$match_address = false;

	foreach ($rules as $r) {
		$match_tags    = $match_tags || $r['tag_name'] != '';
		$match_address = $match_address || $r['address_match'] != '';
	}

	$tags_sql = 'SELECT sml.tags
		FROM stream_metrics_last AS sml
		WHERE sml.host = sh.host
		AND sml.provider_id = sh.provider_id
		AND sml.tags != ""
		ORDER BY sml.last_observed DESC
		LIMIT 1';

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where    = 'WHERE (sh.host LIKE ? OR sh.address LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$senders = db_fetch_assoc_prepared('SELECT sh.provider_id, sh.host, sh.host_id, sh.address,
		' . ($match_tags ? "($tags_sql)" : "''") . " AS tags
		FROM stream_hosts AS sh
		$sql_where
		ORDER BY sh.host, sh.provider_id",
		$sql_params) ?: array();

	$matched = array();
	$earlier = 0;

	foreach ($senders as $s) {
		// MQTT and AMQP senders have no stored address, and resolving each by DNS is slow, so only a rule matching on addresses waits for it
		$sender = stream_rule_sender($s, (string) $s['address'], $match_address);

		if (stream_rule_matches($rule, $sender) === null) {
			continue;
		}

		$match = stream_rule_find($rules, $sender);

		if ((int) $match['rule']['id'] != (int) $rule['id']) {
			$earlier++;

			continue;
		}

		$matched[] = $s;
	}

	$total_rows = cacti_sizeof($matched);

	// A stored page can be past the end when the filter or the rule changed
	if (($page - 1) * $rows >= $total_rows) {
		$page = max(1, (int) ceil($total_rows / $rows));
		set_request_var('page', $page);
	}

	$templates = array_rekey(db_fetch_assoc('SELECT id, name FROM host_template'), 'id', 'name');

	$nav = html_nav_bar($url . '&filter=' . urlencode(get_request_var('filter')), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, 9, __('Senders', 'stream'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header(array(
		__('Sender', 'stream'),
		__('Provider', 'stream'),
		__('Address', 'stream'),
		__('Device', 'stream'),
		__('Device Template', 'stream'),
		__('Description', 'stream'),
		__('Site', 'stream'),
		__('Location', 'stream'),
		__('External ID', 'stream'),
	));

	$shown = 0;

	foreach (array_slice($matched, ($page - 1) * $rows, $rows) as $s) {
		if (!$match_tags) {
			$s['tags'] = db_fetch_cell_prepared('SELECT tags
				FROM stream_metrics_last
				WHERE host = ?
				AND provider_id = ?
				AND tags != ""
				ORDER BY last_observed DESC
				LIMIT 1',
				array($s['host'], $s['provider_id']));
		}

		$sender = stream_rule_sender($s, (string) $s['address']);
		$match  = stream_rule_find($rules, $sender);
		$device = stream_rule_device($match, $sender);

		$attach = $device['ignore'] ? array() : stream_attach_resolve($sender['host'], $device, stream_attach_mode(), '', 'stream_attach_candidates', (string) $sender['address'], 'stream_attach_hostnames');

		if ($device['ignore']) {
			$template = __('Ignored', 'stream');
		} elseif (cacti_sizeof($attach) && $attach['host_id'] > 0) {
			$template = __('Attach to %s', db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($attach['host_id'])), 'stream');
		} elseif (cacti_sizeof($attach) && $attach['ambiguous']) {
			$template = __('Several Devices Match: %s', implode(', ', $attach['ids']), 'stream');
		} elseif ($device['host_template_id'] > 0) {
			$template = $templates[$device['host_template_id']] ?? '';
		} else {
			$template = __('Provider Default', 'stream');
		}

		form_alternate_row();
		form_selectable_cell(html_escape($sender['host']), $shown);
		form_selectable_cell(html_escape($sender['provider']), $shown);
		form_selectable_cell(html_escape($sender['address']), $shown);
		form_selectable_cell($s['host_id'] > 0 ? "<a class='linkEditMain' href='" . html_escape($config['url_path'] . 'host.php?action=edit&id=' . $s['host_id']) . "'>" . $s['host_id'] . '</a>' : __('New', 'stream'), $shown);
		form_selectable_cell(html_escape($template), $shown);
		form_selectable_cell(html_escape($device['ignore'] ? '' : ($device['description'] != '' ? $device['description'] : $sender['host'])), $shown);
		form_selectable_cell(html_escape($device['ignore'] ? '' : $device['site']), $shown);
		form_selectable_cell(html_escape($device['ignore'] ? '' : $device['location']), $shown);
		form_selectable_cell(html_escape($device['ignore'] ? '' : $device['external_id']), $shown);
		form_end_row();

		$shown++;
	}

	if (!$shown) {
		print "<tr class='tableRow'><td colspan='9'><em>" . __('No reporting senders match this rule.', 'stream') . '</em></td></tr>';
	}

	if ($earlier) {
		print "<tr class='tableRow'><td colspan='9'><em>" . __('%d more senders match, but an earlier rule matches them first.', $earlier, 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if ($total_rows) {
		print $nav;
	}
}

/**
 * Lists the rules in sequence order.
 *
 * @return void
 */
function rules() {
	global $rule_actions;

	$rules     = db_fetch_assoc('SELECT * FROM stream_device_rules ORDER BY sequence, id') ?: array();
	$templates = array_rekey(db_fetch_assoc('SELECT id, name FROM host_template'), 'id', 'name');
	$types     = array(STREAM_RULE_HOST_WILDCARD => __('Wildcard', 'stream'), STREAM_RULE_HOST_REGEX => __('Regex', 'stream'));

	$attach_columns = stream_attach_columns();

	html_start_box(__('Stream Device Rules', 'stream'), '100%', '', '3', 'center', 'stream_rules.php?action=edit');

	print "<tr class='even'><td>" . __('Rules decide how new senders become Cacti Devices when Device Automation is enabled under Settings > Stream.  They are checked in sequence and the first enabled rule that matches wins.  Senders that match no rule get their provider\'s defaults.', 'stream') . '</td></tr>';

	stream_automation_notice();

	html_end_box();

	form_start('stream_rules.php', 'chk');

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_checkbox(array(
		__('Rule Name', 'stream'),
		__('Enabled', 'stream'),
		__('Provider', 'stream'),
		__('Hostname', 'stream'),
		__('Networks', 'stream'),
		__('Tag', 'stream'),
		__('Device Template', 'stream'),
		__('Site', 'stream'),
		__('Location', 'stream'),
		array('display' => __('Order', 'stream'), 'align' => 'right'),
	), false);

	$count = cacti_sizeof($rules);

	foreach ($rules as $i => $r) {
		if ($r['ignore_sender'] == 'on') {
			$template = '<em>' . __('Ignore Sender', 'stream') . '</em>';
		} elseif ($r['host_template_id'] > 0) {
			$template = html_escape($templates[$r['host_template_id']] ?? '');
		} else {
			$template = __('Provider Default', 'stream');
		}

		if ($r['ignore_sender'] != 'on' && isset($attach_columns[$r['attach_match']])) {
			$template = '<em>' . __esc('Attach by %s', $attach_columns[$r['attach_match']], 'stream') . '</em>, ' . $template;
		}

		$host = $r['host_match_type'] > 0 && $r['host_match'] != '' ? html_escape($r['host_match']) . ' (' . $types[$r['host_match_type']] . ')' : __('Any', 'stream');
		$tag  = $r['tag_name'] != '' ? html_escape($r['tag_name'] . ($r['tag_match'] != '' ? ' ~ ' . $r['tag_match'] : '')) : '';

		$order = '';

		// The arrows post the move; a link would change the order on a GET
		if ($i < $count - 1) {
			$order .= "<a class='pic fa fa-caret-down moveArrow streamRuleMove' href='#' data-action='move_down' data-id='" . (int) $r['id'] . "' title='" . __esc('Move Down', 'stream') . "'></a>";
		} else {
			$order .= "<span class='moveArrowNone'></span>";
		}

		if ($i > 0) {
			$order .= "<a class='pic fa fa-caret-up moveArrow streamRuleMove' href='#' data-action='move_up' data-id='" . (int) $r['id'] . "' title='" . __esc('Move Up', 'stream') . "'></a>";
		} else {
			$order .= "<span class='moveArrowNone'></span>";
		}

		form_alternate_row('line' . $r['id'], true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape('stream_rules.php?action=edit&id=' . $r['id']) . "'>" . html_escape($r['name']) . '</a>', $r['id']);
		form_selectable_cell($r['enabled'] == 'on' ? __('Yes', 'stream') : __('No', 'stream'), $r['id']);
		form_selectable_cell($r['provider'] != '' ? html_escape($r['provider']) : __('Any', 'stream'), $r['id']);
		form_selectable_cell($host, $r['id']);
		form_selectable_cell(html_escape($r['address_match']), $r['id']);
		form_selectable_cell($tag, $r['id']);
		form_selectable_cell($template, $r['id']);
		form_selectable_cell(html_escape($r['site']), $r['id']);
		form_selectable_cell(html_escape($r['location']), $r['id']);
		form_selectable_cell($order, $r['id'], '', 'right');
		form_checkbox_cell($r['name'], $r['id']);
		form_end_row();
	}

	if (!$count) {
		print "<tr class='tableRow'><td colspan='11'><em>" . __('No Stream Device Rules', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	draw_actions_dropdown($rule_actions);

	form_end();

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	$(function() {
		$('.streamRuleMove').off('click').on('click', function(event) {
			event.preventDefault();
			event.stopPropagation();

			$.post('stream_rules.php', {
				action: $(this).data('action'),
				id: $(this).data('id'),
				__csrf_magic: csrfMagicToken
			}).always(function() {
				if (typeof loadUrl == 'function') {
					loadUrl({ url: 'stream_rules.php?header=false' });
				} else {
					loadPageNoHeader('stream_rules.php?header=false');
				}
			});
		});
	});
	</script>
	<?php
}
