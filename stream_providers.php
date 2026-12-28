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
require_once('./plugins/stream/includes/functions.php');

$stream_actions = array(
	1 => __('Delete', 'streams'),
	2 => __('Disable', 'streams'),
	3 => __('Enable', 'streams')
);

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'save':
	case 'actions':
		// Saving and the bulk actions change state, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_providers.php?header=false');

			break;
		}

		if (get_request_var('action') == 'save') {
			form_save();
		} else {
			form_actions();
		}

		break;
	case 'edit':
		top_header();

		provider_edit();

		bottom_footer();
		break;
	default:
		top_header();

		providers();

		bottom_footer();
		break;
}

/**
 * Validates and saves a single Stream Provider (name, provider type,
 * receive method, enabled flag) from the submitted edit form. Invoked
 * from this file's dispatcher when the request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this provider.
 */
function form_save() {
	// make sure ids are numeric
	if (isset_request_var('id') && ! is_numeric(get_filter_request_var('id'))) {
		set_request_var('id', 0);
	}

	if (isset_request_var('provider_id') && ! is_numeric(get_filter_request_var('provider_id'))) {
		set_request_var('provider_id', 0);
	}

	if (isset_request_var('save_component_provider')) {

		$save['id']       = form_input_validate(get_nfilter_request_var('id'), 'id', '^[0-9]+\z', false, 3);
		$save['name']     = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['enabled']  = isset_request_var('enabled') ? 'on':'';

		// A built-in provider keeps its hash, provider and method whatever is posted
		$builtin = stream_builtin_provider($save['id']);

		if (cacti_sizeof($builtin)) {
			$save['hash']     = $builtin['hash'];
			$save['provider'] = $builtin['provider'];
			$save['method']   = $builtin['method'];
		} else {
			$save['hash']     = get_nfilter_request_var('hash');
			$save['provider'] = form_input_validate(get_nfilter_request_var('provider'), 'provider', '^(telegraf|collectd|otlp|statsd|tasmota|shelly|zigbee2mqtt|esphome|sparkplug)\z', false, 3);
			$save['method']   = form_input_validate(get_nfilter_request_var('receive_method'), 'receive_method', '^(http|mqtt|udp|amqp)\z', false, 3);
		}

		// A provider can only be reached through the transports its receivers parse
		if (!is_error_message() && !cacti_sizeof($builtin) && !in_array($save['method'], stream_provider_methods($save['provider']), true)) {
			raise_message('stream_method', __('The %s Provider cannot receive data over %s.', $save['provider'], strtoupper($save['method']), 'stream'), MESSAGE_LEVEL_ERROR);
			$_SESSION['sess_error_fields']['receive_method'] = 'receive_method';
		}

		if (!is_error_message()) {
			$previous = $save['id'] > 0 ? db_fetch_row_prepared('SELECT provider, method
				FROM stream_providers
				WHERE id = ?',
				array($save['id'])) : array();

			$id = sql_save($save, 'stream_providers');

			if ($id) {
				// Receivers keep only hashes over HTTP/HTTPS, and a broker needs the secrets themselves
				if (cacti_sizeof($previous) && ($previous['method'] == 'http') !== ($save['method'] == 'http')) {
					$disabled = stream_provider_secrets_convert((int) $id, $save['method']);

					if ($disabled > 0) {
						raise_message('stream_provider_secrets', __('%d Stream Receivers of this Provider were disabled: only hashes of their HTTP/HTTPS credentials are kept, and a broker needs the credentials themselves.  Enter them again under Data Streams > Receivers.', $disabled, 'stream'), MESSAGE_LEVEL_WARN);
					}
				}

				// HTTP/HTTPS requests see a disabled or changed provider now, not when their cached receiver expires
				stream_receiver_cache_forget(array(), cacti_sizeof($previous) ? array($previous['provider']) : array());

				raise_message(1);
			} else {
				raise_message(2);
			}
		}

		header('Location: stream_providers.php?header=false&action=edit&id=' . (empty($id) ? get_nfilter_request_var('id') : $id));
	}
}

/**
 * Handles the bulk-actions form for the Stream Providers list (delete/
 * disable/enable). On first display, renders the confirmation dialog
 * listing the selected providers; once confirmed, applies the chosen
 * action to each selected row (deleting a provider also removes its
 * associated stream_templates rows). Invoked from this file's dispatcher
 * when the request's 'action' is 'actions'.
 *
 * @return void Either redirects back to this page after applying the
 *              action, or prints the confirmation dialog and returns
 *              nothing.
 *
 * @global array $stream_actions Map of bulk-action ids to their display
 *                               labels, used for the confirmation dialog
 *                               title.
 */
function form_actions() {
	global $stream_actions;

	/* ================= input validation ================= */
	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-zA-Z0-9_]+)$/')));
	/* ==================================================== */

	/* if we are to save this form, instead of display it */
	if (isset_request_var('selected_items')) {
		$selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected_items != false) {
			// Captured first, so a provider deleted below still has its cached receivers forgotten
			$names = array_column((array) db_fetch_assoc('SELECT DISTINCT provider FROM stream_providers WHERE ' . array_to_sql_or($selected_items, 'id')), 'provider');

			if (get_nfilter_request_var('drp_action') == '1') { /* delete */
				db_execute('DELETE FROM stream_providers WHERE ' . array_to_sql_or($selected_items, 'id'));
			} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
				db_execute('UPDATE stream_providers SET enabled = "" WHERE ' . array_to_sql_or($selected_items, 'id'));
			} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
				db_execute('UPDATE stream_providers SET enabled = "on" WHERE ' . array_to_sql_or($selected_items, 'id'));
			}

			// HTTP/HTTPS requests see a disabled or deleted provider now, not when their cached receiver expires
			stream_receiver_cache_forget(array(), $names);
		}

		header('Location: stream_providers.php?header=false');
		exit;
	}

	/* setup some variables */
	$provider_list  = '';
	$provider_array = array();

	/* loop through each of the graphs selected on the previous page and get more info about them */
	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			/* ================= input validation ================= */
			input_validate_input_number($matches[1]);
			/* ==================================================== */

			$name = db_fetch_cell_prepared('SELECT name
				FROM stream_providers
				WHERE id = ?',
				array($matches[1]));

			$provider_list .= '<li>' . html_escape($name) . '</li>';
			$provider_array[] = $matches[1];
		}
	}

	top_header();

	form_start('stream_providers.php');

	html_start_box($stream_actions[get_nfilter_request_var('drp_action')], '60%', '', '3', 'center', '');

	if (isset($provider_array) && cacti_sizeof($provider_array)) {
		if (get_nfilter_request_var('drp_action') == '1') { /* delete */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Delete the following Stream Provider.', 'Click \'Continue\' to Delete all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Delete Stream Provider', 'Delete Stream Providers', cacti_sizeof($provider_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Disable the following Stream Provider.', 'Click \'Continue\' to Disable all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Disable Stream Provider', 'Disable Stream Providers', cacti_sizeof($provider_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Enable the following Stream Provider.', 'Click \'Continue\' to Enable all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Enable Stream Provider', 'Enable Stream Providers', cacti_sizeof($provider_array)) . "'>";
		}
	} else {
		raise_message(40);
		header('Location: stream_providers.php?header=false');
		exit;
	}

	print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($provider_array) ? serialize($provider_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_nfilter_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Renders the add/edit form for a single Stream Provider, pre-populating
 * its fields (including read-only observed-activity stats) when editing
 * an existing provider, and assigning it a fresh unique hash when one
 * doesn't already exist. Invoked from this file's dispatcher when the
 * request's 'action' is 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 */
function provider_edit() {
	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$fields_provider_edit = array(
		'name' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Provider Name', 'stream'),
			'description'   => __('The Name for this Provider.', 'stream'),
			'value'         => '|arg1:name|',
			'max_length'    => '100',
			'size'          => '60',
			'default'       => __('New Stream Provider', 'stream')
		),
		'provider' => array(
			'method'        => 'drop_array',
			'friendly_name' => __('Provider', 'stream'),
			'description'   => __('The Provider plugin to use to process incoming data.', 'stream'),
			'value'         => '|arg1:provider|',
			'array'         => array(
				'telegraf'    => __('Telegraf', 'stream'),
				'collectd'    => __('Collectd', 'stream'),
				'otlp'        => __('OpenTelemetry', 'stream'),
				'openconfig_gnmi' => __('gNMI Gateway', 'stream'),
				'statsd'      => __('StatsD', 'stream'),
				'tasmota'     => __('Tasmota', 'stream'),
				'shelly'      => __('Shelly', 'stream'),
				'zigbee2mqtt' => __('Zigbee2MQTT', 'stream'),
				'esphome'     => __('ESPHome', 'stream'),
				'sparkplug'   => __('Sparkplug B', 'stream'),
			),
			'default'       => 'telegraf'
		),
		// Not named 'method': a field of that name shadows form.method and breaks csrf-magic and the page render
		'receive_method' => array(
			'method'        => 'drop_array',
			'friendly_name' => __('Method', 'stream'),
			'description'   => __('The method used to receive data by this receiver.', 'stream'),
			'value'         => '|arg1:method|',
			'array'         => array(
				'http' => __('HTTP/HTTPS', 'stream'),
				'mqtt' => __('MQTT', 'stream'),
				'udp'  => __('UDP', 'stream'),
				'amqp' => __('AMQP', 'stream'),
			),
			'default'       => 'http'
		),
		'enabled' => array(
			'method'        => 'checkbox',
			'friendly_name' => __('Enabled', 'stream'),
			'description'   => __('If you temporarily want to Disable all Streams feeding from this provider, un-check this checkbox.', 'stream'),
			'value'         => '|arg1:enabled|',
			'default'       => ''
		),
		'classes' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Classes Observed', 'stream'),
			'description'   => __('The number of Observed Classes from this Stream Provider.', 'stream'),
			'value'         => '|arg1:classes|',
		),
		'feeds' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Feeds Observed', 'stream'),
			'description'   => __('The number of feeds currently coming into this Stream Provider.', 'stream'),
			'value'         => '|arg1:feeds|',
		),
		'data_sources' => array(
			'method'        => 'other',
			'friendly_name' => __('Number of Data Sources Created', 'stream'),
			'description'   => __('The number of Data Sources mapped to this Stream Provider.', 'stream'),
			'value'         => '|arg1:data_sources|',
		),
		'last_observed' => array(
			'method'        => 'other',
			'friendly_name' => __('Last Observed Active', 'stream'),
			'description'   => __('The last time that data was received by this Stream provider.', 'stream'),
			'value'         => '|arg1:last_observed|',
		),
		'id' => array(
			'method' => 'hidden_zero',
			'value'  => '|arg1:id|'
		),
		'hash' => array(
			'method' => 'hidden',
			'value'  => '|arg1:hash|'
		),
		'save_component_provider' => array(
			'method' => 'hidden',
			'value'  => '1'
		)
	);

	if (!isempty_request_var('id')) {
		$provider = db_fetch_row_prepared('SELECT *
			FROM stream_providers
			WHERE id = ?',
			array(get_request_var('id')));

		$header_label = __('Stream Provider [edit: %s]', html_escape($provider['name']), 'stream');
	} else {
		$header_label = __('Stream Provider [new]', 'stream');
	}

	if ($provider['last_observed'] == '0000-00-00 00:00:00' || $provider['last_observed'] == null) {
		$provider['last_observed'] = __('Never', 'stream');
	}

	if (!isset($provider['hash']) || empty($provider['hash'])) {
		$provider['hash'] = generate_hash();
	}

	// Built-in providers show their Provider and Method but cannot change them
	$builtin = !isempty_request_var('id') && cacti_sizeof(stream_builtin_provider(get_request_var('id')));

	if ($builtin) {
		foreach (array('provider' => 'provider', 'receive_method' => 'method') as $field => $column) {
			$labels = $fields_provider_edit[$field]['array'];

			$fields_provider_edit[$field]['method'] = 'other';
			$fields_provider_edit[$field]['value']  = html_escape($labels[$provider[$column]] ?? $provider[$column]);

			unset($fields_provider_edit[$field]['array'], $fields_provider_edit[$field]['default']);
		}
	}

	form_start('stream_providers.php', 'providers');

	html_start_box($header_label, '100%', true, '3', 'center', '');

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_provider_edit, (isset($provider) ? $provider : array()))
		)
	);

	html_end_box(true, true);

	form_save_button('stream_providers.php', 'return');

	if ($builtin) {
		return;
	}

	$methods = array();

	foreach (array_keys($fields_provider_edit['provider']['array']) as $name) {
		$methods[$name] = stream_provider_methods($name);
	}

	?>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
	var providerMethods = <?php print json_encode($methods); ?>;

	// Offer only the transports the selected Provider can be reached through
	function setProviderMethods() {
		var allowed = providerMethods[$('#provider').val()] || [];

		$('#receive_method option').each(function() {
			$(this).prop('disabled', allowed.indexOf($(this).val()) < 0);
		});

		if (allowed.length && allowed.indexOf($('#receive_method').val()) < 0) {
			$('#receive_method').val(allowed[0]);
		}

		if ($('#receive_method').selectmenu('instance')) {
			$('#receive_method').selectmenu('refresh');
		}
	}

	$(function() {
		setProviderMethods();
		$('#provider').change(setProviderMethods);
	});
	</script>
	<?php
}

/**
 * Renders the main Stream Providers list page: draws the search filter
 * toolbar, queries stream_providers with the current filter/sort/
 * pagination settings, and prints the paginated results table. Invoked
 * from this file's dispatcher for the default (no 'action') request.
 *
 * @return void Outputs the list page HTML directly.
 *
 * @global array $stream_actions Map of bulk-action ids to their display
 *                               labels, used to populate the actions
 *                               dropdown.
 * @global array $item_rows      Rows-per-page options offered by Cacti
 *                               core, used to populate the 'rows' select
 *                               list.
 */
function providers() {
	global $stream_actions, $item_rows;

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
		'inuse' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(true|false)$/')),
			'pageset' => true,
			'default' => 'true'
		)
	);

	// Opening the page checks In Use again; paging, sorting and filtering keep the choice
	if (!stream_list_request_has(array('inuse', 'page', 'sort_column', 'filter', 'rows', 'clear'))) {
		set_request_var('inuse', 'true');
	}

	validate_store_request_vars($filters, 'sess_streamp');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box(__('Stream Providers', 'stream'), '100%', '', '3', 'center', 'stream_providers.php?action=edit');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_providers.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'stream');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' name='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Providers', 'stream');?>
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
							<input type='checkbox' id='inuse' <?php print (get_request_var('inuse') == 'true' ? 'checked':'');?>>
							<label for='inuse' title='<?php print __esc('Only show Providers with an enabled Receiver, or that senders reported to in the last week.', 'stream');?>'><?php print __('In Use', 'stream');?></label>
						</span>
					</td>
					<td>
						<span>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = 'stream_providers.php?header=false';
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&rows='+$('#rows').val();
				strURL += '&inuse='+$('#inuse').is(':checked');

				loadIt(strURL);
			}

			function clearFilter() {
				strURL = 'stream_providers.php?clear=1&header=false';

				loadIt(strURL);
			}

			function loadIt(url) {
				if (typeof loadUrl == 'function') {
					loadUrl({ url: url });
				} else {
					loadPageNoHeader(url);
				}
			}

			$(function() {
				$('#rows').change(function() {
					applyFilter();
				});

				$('#refresh').click(function() {
					applyFilter();
				});

				$('#inuse').click(function() {
					applyFilter();
				});

				$('#clear').click(function() {
					clearFilter();
				});

				$('#form_stream').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});

			</script>
		</td>
	</tr>
	<?php

	html_end_box();

	/* form the 'where' clause for our main sql query */
	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where    = 'WHERE name LIKE ?';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	// In use: an enabled Receiver, or senders that reported in the last week (the Stream poller prunes older ones)
	if (get_request_var('inuse') == 'true') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . '(EXISTS (SELECT 1 FROM stream_receivers AS sr WHERE sr.provider_id = sp.id AND sr.enabled = "on")
			OR EXISTS (SELECT 1 FROM stream_hosts AS sh WHERE sh.provider_id = sp.id))';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_providers AS sp
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$providers = db_fetch_assoc_prepared("SELECT *
		FROM stream_providers AS sp
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$display_text = array(
		'name' => array(
			'display' => __('Provider Name', 'stream'),
			'align' => 'left',
			'sort' => 'ASC',
			'tip' => __('The name of this Stream Provider.', 'stream')
		),
		'id' => array('display' => __('ID', 'stream'),
			'align' => 'right',
			'sort'  => 'ASC',
			'tip'   => __('The Provider id', 'stream')
		),
		'nosort' => array(
			'display' => __('Deletable', 'stream'),
			'align' => 'right',
			'tip'  => __('Providers that are in use cannot be Deleted.  Providers in use can not be removed.  Delete Stream Graphs before removing the Provider.', 'stream')
		),
		'enabled' => array('display' => __('Enabled', 'stream'),
			'align' => 'right',
			'sort'  => 'DESC',
			'tip'   => __('Is this Stream Provider Enabled?', 'stream')
		),
		'system' => array('display' => __('Built-in', 'stream'),
			'align' => 'right',
			'sort'  => 'DESC',
			'tip'   => __('Built-in Providers can not be Deleted.', 'stream')
		),
		'feeds' => array('display' => __('Feeds', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of feeds that are leverating this Stream Provider.', 'stream')
		),
		'devices' => array('display' => __('Devices', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Devices that were inserted in the last minute for this Stream Provider.', 'stream')
		),
		'classes' => array('display' => __('Classes', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of feeds that are leverating this Stream Provider.', 'stream')
		),
		'records' => array('display' => __('Records', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of records that were inserted in the last minute for this Stream Provider.', 'stream')
		),
		'data_sources' => array('display' => __('Data Sources', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The number of Graphs Templates using this Provider.', 'stream')
		),
		'last_observed' => array('display' => __('Last Observed', 'stream'),
			'align' => 'right',
			'sort' => 'DESC',
			'tip' => __('The last time this Stream Provider inserted records into Cacti.', 'stream')
		)
	);

	$colspan = (cacti_sizeof($display_text) + 1);

	$nav = html_nav_bar('stream_providers.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Streams', 'stream'), 'page', 'main');

	form_start('stream_providers.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($providers)) {
		foreach ($providers as $p) {
			$builtin = is_builtin_provider($p['hash']);

			if ($p['data_sources'] == 0 && $p['feeds'] == 0 && !$builtin && $p['system'] != '1') {
				$disabled = false;
			} else {
				$disabled = true;
			}

			if ($p['last_observed'] == '0000-00-00 00:00:00' || $p['last_observed'] == null) {
				$p['last_observed'] = __('Never', 'stream');
			}

			form_alternate_row('line' . $p['id'], false, $disabled);
			form_selectable_cell(filter_value($p['name'], get_request_var('filter'), 'stream_providers.php?action=edit&id=' . $p['id']), $p['id']);
			form_selectable_cell($p['id'], $p['id'], '', 'right');
			form_selectable_cell($disabled ? __('No', 'stream'):__('Yes', 'stream'), $p['id'], '', 'right');
			form_selectable_cell($p['enabled'] == 'on' ? __('Yes', 'stream'):__('No', 'stream'), $p['id'], '', 'right');
			form_selectable_cell($p['system'] == '1' ? __('Yes', 'stream'):__('No', 'stream'), $p['id'], '', 'right');
			form_selectable_cell(number_format_i18n($p['feeds'], '-1'), $p['id'], '', 'right');
			form_selectable_cell(number_format_i18n($p['devices'], '-1'), $p['id'], '', 'right');
			form_selectable_cell(number_format_i18n($p['classes'], '-1'), $p['id'], '', 'right');
			form_selectable_cell(number_format_i18n($p['records'], '-1'), $p['id'], '', 'right');
			form_selectable_cell(number_format_i18n($p['data_sources'], '-1'), $p['id'], '', 'right');
			form_selectable_cell($p['last_observed'], $p['id'], '', 'right');
			form_checkbox_cell($p['name'], $p['id'], $disabled);
			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Stream Providers Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($providers)) {
		print $nav;
	}

	/* draw the dropdown containing a list of available actions for this form */
	draw_actions_dropdown($stream_actions);

	form_end();
}

/**
 * Determines whether a provider's hash matches one of this plugin's
 * built-in providers (Telegraf, Collectd), as opposed to a user-defined
 * one. Called from providers() to decide whether to guard a provider
 * against deletion.
 *
 * @param string $hash The provider's stored hash to check.
 *
 * @return bool True when $hash matches one of the built-in provider
 *              hashes.
 */
function is_builtin_provider($hash) {
	$system_hashes = array(
		'10156244133bc569b234836a89cdc263',
		'8fb06e40fe5883dfebcd1eee5ce1c223'
	);

	if (array_search($hash, $system_hashes) !== false) {
		return true;
	} else {
		return false;
	}
}

/**
 * Looks up a stored Stream Provider and returns it when it is built-in, so
 * that its provider and method can be shown read-only and kept on save.
 * Built-in providers are the ones seeded with system = 1, plus the original
 * hashes is_builtin_provider() knows.
 *
 * @param int|string $id The stream_providers id.
 *
 * @return array The provider's id, hash, provider and method when it is
 *               built-in, otherwise an empty array.
 */
function stream_builtin_provider($id) {
	if (empty($id)) {
		return array();
	}

	$provider = db_fetch_row_prepared('SELECT id, hash, provider, method, `system`
		FROM stream_providers
		WHERE id = ?',
		array($id));

	if (cacti_sizeof($provider) && ($provider['system'] == '1' || is_builtin_provider($provider['hash']))) {
		return $provider;
	}

	return array();
}
