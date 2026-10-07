<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2025 The Cacti Group                                 |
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

$stream_actions = array(
	1 => __('Delete', 'streams'),
	2 => __('Associate', 'streams'),
	3 => __('Disassociate', 'streams')
);

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'save':
		form_save();

		break;
	case 'actions':
		form_actions();

		break;
	case 'edit':
		top_header();

		template_edit();

		bottom_footer();
		break;
	default:
		top_header();

		provider_templates();

		bottom_footer();
		break;
}

/**
 * Validates and saves a single Stream Provider Template mapping (name,
 * enabled flag) from the submitted edit form. Invoked from this file's
 * dispatcher when the request's 'action' is 'save'.
 *
 * @return void Redirects back to the edit form for this template.
 */
function form_save() {
	// make sure ids are numeric
	if (isset_request_var('id') && ! is_numeric(get_filter_request_var('id'))) {
		set_request_var('id', 0);
	}

	if (isset_request_var('provider_id') && ! is_numeric(get_filter_request_var('provider_id'))) {
		set_request_var('provider_id', 0);
	}

	if (isset_request_var('save_component_template')) {
		$save['id']       = form_input_validate(get_nfilter_request_var('id'), 'id', '^[0-9]+$', false, 3);
		$save['name']     = form_input_validate(get_nfilter_request_var('name'), 'name', '', false, 3);
		$save['enabled']  = isset_request_var('enabled') ? 'on':'';

		if (!is_error_message()) {
			$id = sql_save($save, 'stream_providers_templates');

			if ($id) {
				raise_message(1);
			} else {
				raise_message(2);
			}
		}

		header('Location: stream_templates.php?header=false&action=edit&id=' . (empty($id) ? get_nfilter_request_var('id') : $id));
	}
}

/**
 * Handles the bulk-actions form for the Stream Templates list (delete/
 * disable/enable). On first display, renders the confirmation dialog
 * listing the selected providers; once confirmed, applies the chosen
 * action to the underlying stream_providers rows (deleting a provider
 * also removes its associated stream_templates rows). Invoked from this
 * file's dispatcher when the request's 'action' is 'actions'.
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
			if (get_nfilter_request_var('drp_action') == '1') { /* delete */
				db_execute('DELETE FROM stream_providers WHERE ' . array_to_sql_or($selected_items, 'id'));
				db_execute('DELETE FROM stream_templates WHERE ' . array_to_sql_or($selected_items, 'provider_id'));
			} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
				db_execute('UPDATE stream_providers SET enabled = "" WHERE ' . array_to_sql_or($selected_items, 'id'));
			} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
				db_execute('UPDATE stream_providers SET enabled = "on" WHERE ' . array_to_sql_or($selected_items, 'id'));
			}
		}

		header('Location: stream_templates.php?header=false');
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

	form_start('stream_templates.php');

	html_start_box($stream_actions[get_nfilter_request_var('drp_action')], '60%', '', '3', 'center', '');

	if (isset($provider_array) && cacti_sizeof($provider_array)) {
		if (get_nfilter_request_var('drp_action') == '1') { /* delete */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Delete the following Stream Provider.', 'Click \'Continue\' to Delete all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget' value='" . __esc('Cancel') . "' onClick='cactiReturnTo()'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Delete Stream Provider', 'Delete Stream Providers', cacti_sizeof($provider_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '2') { /* disable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Disable the following Stream Provider.', 'Click \'Continue\' to Disable all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget' value='" . __esc('Cancel') . "' onClick='cactiReturnTo()'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Disable Stream Provider', 'Disable Stream Providers', cacti_sizeof($provider_array)) . "'>";
		} elseif (get_nfilter_request_var('drp_action') == '3') { /* enable */
			print "<tr>
				<td class='textArea'>
					<p>" . __n('Click \'Continue\' to Enable the following Stream Provider.', 'Click \'Continue\' to Enable all following Stream Providers.', cacti_sizeof($provider_array)) . "</p>
					<div class='itemlist'><ul>$provider_list</ul></div>
				</td>
			</tr>";

			$save_html = "<input type='button' class='ui-button ui-corner-all ui-widget' value='" . __esc('Cancel') . "' onClick='cactiReturnTo()'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __n('Enable Stream Provider', 'Enable Stream Providers', cacti_sizeof($provider_array)) . "'>";
		}
	} else {
		raise_message(40);
		header('Location: stream_templates.php?header=false');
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
 * Renders the add/edit form for a single Stream Provider Template
 * mapping, pre-populating its fields (including read-only observed-
 * activity stats) when editing an existing mapping. Invoked from this
 * file's dispatcher when the request's 'action' is 'edit'.
 *
 * @return void Outputs the edit form HTML directly.
 */
function template_edit() {
	/* ================= input validation ================= */
	get_filter_request_var('id');
	/* ==================================================== */

	$fields_template_edit = array(
		'name' => array(
			'method'        => 'textbox',
			'friendly_name' => __('Provider Name', 'stream'),
			'description'   => __('The Name for this Provider.', 'stream'),
			'value'         => '|arg1:name|',
			'max_length'    => '100',
			'size'          => '60',
			'default'       => __('New Stream Provider', 'stream')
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
		'save_component_template' => array(
			'method' => 'hidden',
			'value'  => '1'
		)
	);

	if (!isempty_request_var('id')) {
		$template = db_fetch_row_prepared('SELECT *
			FROM stream_providers_templates
			WHERE id = ?',
			array(get_request_var('id')));

		$header_label = __('Stream Template [edit: %s]', html_escape($provider['name']), 'stream');
	} else {
		$header_label = __('Stream Template [new]', 'stream');
	}

	form_start('stream_templates.php', 'providers');

	html_start_box($header_label, '100%', true, '3', 'center', '');

	draw_edit_form(
		array(
			'config' => array('no_form_tag' => true),
			'fields' => inject_form_variables($fields_template_edit, (isset($template) ? $template : array()))
		)
	);

	html_end_box(true, true);

	form_save_button('stream_templates.php', 'return');
}

/**
 * Renders the main Stream Provider Templates list page: draws the search
 * filter toolbar, queries stream_providers_templates with the current
 * filter/sort/pagination settings, and prints the paginated results
 * table showing each mapped graph/data template's compatibility with
 * detected metric classes. Invoked from this file's dispatcher for the
 * default (no 'action') request.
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
function provider_templates() {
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
			'default' => 'graph_template',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		),
		'inuse' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '(true|false)')),
			'pageset' => true,
			'default' => read_config_option('default_has') == 'on' ? 'true':'false'
		)
	);

	validate_store_request_vars($filters, 'sess_streamt');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box(__('Stream Provider Templates', 'stream'), '100%', '', '3', 'center', 'stream_templates.php?action=edit');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_templates.php'>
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
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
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
							<label for='inuse'><?php print __('In Use', 'stream');?></label>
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
				strURL  = 'stream_templates.php?header=false';
				strURL += '&filter='+$('#filter').val();
				strURL += '&rows='+$('#rows').val();
				strURL += '&inuse='+$('#inuse').is(':checked');

				loadIt(strURL);
			}

			function clearFilter() {
				strURL = 'stream_templates.php?clear=1&header=false';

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
	$data_input_id = db_fetch_cell_prepared('SELECT id
		FROM data_input
		WHERE hash = ?',
		array('7ed649bfa9cd627d7482b7700e88db53'));

	/* create a temp table as mysql does not support full outer joins */
	$temp_table = create_steam_template_temp_table($data_input_id);

	/**
	 * The temp table includes the following fields:
	 *
	 * id - Auto increment id
	 * provider_id - The provider id
	 * provider_hash - The provider hash
	 * class - The Data Class
	 * fields - The Data Template Fields
	 * data_template_id - The Data Template ID
	 * graph_template_id - The Graph Template ID
	 */

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where = 'WHERE (p.name LIKE ? OR graph_template LIKE ? OR data_template LIKE ? OR tt.fields LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('inuse') == 'true') {
		$sql_where .= ' AND data_sources > 0';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(DISTINCT tt.provider_id, tt.graph_template_id, tt.data_template_id)
		FROM $temp_table AS tt
		INNER JOIN data_template AS dt
		ON dt.id = tt.data_template_id
		INNER JOIN graph_templates AS gt
		ON gt.id = tt.graph_template_id
		INNER JOIN stream_providers AS p
		ON tt.provider_id = p.id
		LEFT JOIN stream_providers_templates AS st
		ON tt.data_template_id = dt.id
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();
	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$templates = db_fetch_assoc_prepared("SELECT tt.provider_id AS id, p.name AS provider_name,
		tt.data_template_id, tt.graph_template_id,
		dt.name AS data_template, gt.name AS graph_template, tt.class, tt.fields
		FROM $temp_table AS tt
		INNER JOIN data_template AS dt
		ON dt.id = tt.data_template_id
		INNER JOIN graph_templates AS gt
		ON gt.id = tt.graph_template_id
		INNER JOIN stream_providers AS p
		ON tt.provider_id = p.id
		LEFT JOIN stream_providers_templates AS st
		ON tt.data_template_id = dt.id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	db_execute("DROP TEMPORARY TABLE $temp_table");

	$display_text = array(
		'p.name' => array(
			'display' => __('Provider Name', 'stream'),
			'align' => 'left',
			'sort' => 'ASC',
			'tip' => __('The name of this Stream Provider.', 'stream')
		),
		'st.class' => array(
			'display' => __('Template Association', 'stream'),
			'align' => 'left',
			'tip'  => __('If this Graph and Data Template are Associated with this Stream Provider, this Template will appear as Associated.', 'stream')
		),
		'nosort' => array(
			'display' => __('Detected Class', 'stream'),
			'align' => 'left',
			'tip'  => __('Based upon inbound Data Streams, what class fits this Graph Template.', 'stream')
		),
		'graph_template' => array('display' => __('Graph Template', 'stream'),
			'align' => 'left',
			'sort'  => 'DESC',
			'tip'   => __('The name of the Graph Template that is mapped to this Stream Provider.', 'stream')
		),
		'data_template' => array('display' => __('Data Template', 'stream'),
			'align' => 'left',
			'sort' => 'DESC',
			'tip' => __('The name of the Data Template that is mapped to this Stream Provider.', 'stream')
		),
		'fields' => array('display' => __('Data Source Names', 'stream'),
			'align' => 'left',
			'sort'  => 'DESC',
			'tip'   => __('The Data Sources/Fields that are includes from this Stream Class', 'stream')
		),
	);

	$colspan = (cacti_sizeof($display_text) + 1);

	$nav = html_nav_bar('stream_templates.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Streams', 'stream'), 'page', 'main');

	form_start('stream_templates.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	if (cacti_sizeof($templates)) {
		foreach ($templates as $t) {
			$detected_class = detect_supported_class($t['id'], $t['fields']);
			$unmapped = false;

			if ($detected_class == '') {
				$detected_class = 'no data';
			}

			if (empty($t['provider_name'])) {
				$t['provider_name'] = __('Unmapped', 'stream');
				$unmapped = true;
			}

			if (empty($t['class']) || $t['class'] == 'unmapped') {
				$t['class'] = __('Not Associated', 'stream');
				$unmapped = true;
			}

			$disabled = false;

			form_alternate_row('line' . $t['id'], false, $disabled);

			if ($unmapped) {
				form_selectable_cell(filter_value($t['provider_name'], get_request_var('filter')), $t['id']);
				form_selectable_cell(filter_value(ucfirst($t['class']), get_request_var('filter')), $t['id'], '', 'deviceRecovering');
			} else {
				form_selectable_cell(filter_value($t['provider_name'], get_request_var('filter')), $t['id']);
				form_selectable_cell(filter_value(ucfirst($t['class']), get_request_var('filter')), $t['id']);
			}

			if ($detected_class == 'no data') {
				$detected_class = __('No Data', 'stream');
				form_selectable_cell('<span class="deviceDown">' . $detected_class . '</span>', $t['id']);
			} else {
				form_selectable_cell('<span class="deviceUp">'   . ucwords($detected_class) . '</span>', $t['id']);
			}

			form_selectable_cell(filter_value($t['graph_template'], get_request_var('filter'), 'graph_templates.php?action=edit&id=' . $t['graph_template_id']), $t['id']);
			form_selectable_cell(filter_value($t['data_template'], get_request_var('filter'), 'data_templates.php?action=edit&id=' . $t['data_template_id']), $t['id']);
			form_selectable_cell(filter_value($t['fields'], get_request_var('filter')), $t['id']);

			form_checkbox_cell($t['graph_template'], $t['id'], $disabled);

			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Stream Provider Templates Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($templates)) {
		print $nav;
	}

	/* draw the dropdown containing a list of available actions for this form */
	draw_actions_dropdown($stream_actions);

	form_end();
}

/**
 * Builds a temporary table seeding candidate graph/data template
 * mappings for every Stream Provider: copies each provider's existing
 * stream_providers_templates rows, then adds an 'unmapped' placeholder
 * row per provider summarizing every graph/data template pair driven by
 * the given Data Input Method, for use as a staging area before the
 * administrator confirms real mappings. Called from provider_templates()
 * while rendering the templates list.
 *
 * @param int $data_input_id The data_input.id (Stream's Data Input
 *                           Method) whose templates should be considered
 *                           as candidates.
 *
 * @return string The name of the created temporary table
 *                ('stream_providers_templates_temp').
 */
function create_steam_template_temp_table($data_input_id) {
	$temp_table = 'stream_providers_templates_temp';

	db_execute("CREATE TEMPORARY TABLE IF NOT EXISTS $temp_table LIKE stream_providers_templates");

	$providers = db_fetch_assoc('SELECT id, hash, name FROM stream_providers');

	foreach($providers as $p) {
		db_execute_prepared("INSERT INTO $temp_table SELECT * FROM stream_providers_templates WHERE provider_id = ?", array($p['id']));

		db_execute_prepared("INSERT INTO $temp_table (provider_id, provider_hash, class, fields, data_template_id, graph_template_id)
			SELECT '{$p['id']}', '{$p['hash']}', 'unmapped', GROUP_CONCAT(DISTINCT data_source_name), dt.id, gt.id
			FROM data_template_data AS dtd
			INNER JOIN data_template AS dt
			ON dt.id = dtd.data_template_id
			INNER JOIN data_template_rrd AS dtr
			ON dtr.data_template_id = dt.id
			INNER JOIN graph_templates_item AS gti
			ON gti.task_item_id = dtr.id
			INNER JOIN graph_templates AS gt
			ON gt.id = gti.graph_template_id
			LEFT JOIN stream_providers_templates AS st
			ON st.provider_id != {$p['id']} OR st.provider_id IS NULL
			WHERE dtd.data_input_id = $data_input_id
			AND gti.local_graph_id = 0
			AND dtr.local_data_id = 0
			GROUP BY gt.id, dt.id");
	}

	return $temp_table;
}

/**
 * Looks up the metric class already detected for a provider whose
 * observed fields include every field named in a candidate template's
 * data source name list, used to suggest which detected class a
 * template mapping likely corresponds to. Called from
 * provider_templates() while rendering each row's compatibility
 * indicator.
 *
 * @param int    $provider_id The stream_providers.id to check.
 * @param string $fields      A comma-separated list of data source field
 *                            names the candidate template expects.
 *
 * @return string The detected class name (formatted as
 *                '<Class> (Compatible)'), or '' when no matching class
 *                was detected.
 */
function detect_supported_class($provider_id, $fields) {
	$fields = explode(',', $fields);

	$sql_where    = 'WHERE provider_id = ?';
	$sql_params[] = $provider_id;

	foreach($fields as $f) {
		$sql_where   .= ' AND fields LIKE ?';
		$sql_params[] = '%' . $f . '%';
	}

	$class = db_fetch_cell_prepared("SELECT class
		FROM stream_classes_detected
		$sql_where
		LIMIT 1",
		$sql_params);

	if (!empty($class)) {
		$class = __('%s (Compatible)', ucwords($class));
	}

	return $class;
}

