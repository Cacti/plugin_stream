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

/**
 * Data Streams > All Metrics: every metric received, once per provider, class
 * and field rather than once per Device, with whether a Graph Template
 * graphs it.  A metric no template graphs can be ignored, for all Devices,
 * so it is no longer counted as missing a template.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');

$metric_actions = array(
	1 => __('Ignore', 'stream'),
	2 => __('Stop Ignoring', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'actions':
		// Ignoring changes state, so it takes a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_metrics_inbound.php?header=false');

			break;
		}

		stream_metrics_inbound_actions();

		break;
	default:
		top_header();

		stream_status_styles();

		stream_metrics_inbound();

		bottom_footer();

		break;
}

/**
 * The id of a metric: a checkbox needs a number, so it is the first 60 bits
 * of the MD5 of the provider, class and field.  The actions refuse an id that
 * names more than one metric, so a collision never changes another metric.
 *
 * @param string $provider The provider column.
 * @param string $class    The class column.
 * @param string $field    The field column.
 *
 * @return string The SQL expression.
 */
function stream_metrics_inbound_id_sql(string $provider, string $class, string $field): string {
	return "CAST(CONV(SUBSTRING(MD5(CONCAT_WS(CHAR(0), $provider, $class, $field)), 1, 15), 16, 10) AS UNSIGNED)";
}

/**
 * The states Data Streams > All Metrics filters by.
 *
 * @return array State => label.
 */
function stream_metrics_inbound_states(): array {
	return array(
		'all'            => __('All', 'stream'),
		'no_template'    => __('No Graph Template', 'stream'),
		'ignored'        => __('Ignored Data Source', 'stream'),
		'not_associated' => __('Template Not Associated', 'stream'),
		'associated'     => __('Graphed', 'stream'),
		'no_device'      => __('No Device', 'stream'),
		'unchecked'      => __('Not Checked Yet', 'stream'),
	);
}

/**
 * The filter of the list, on the given provider, class and field columns.
 *
 * @param string $provider   The provider column.
 * @param string $class      The class column.
 * @param string $field      The field column.
 * @param bool   $with_class False to leave out the Class filter.
 *
 * @return array The conditions, joined by AND, and their parameters.
 */
function stream_metrics_inbound_where(string $provider, string $class, string $field, bool $with_class = true): array {
	$where  = array();
	$params = array();

	if (get_request_var('filter') != '') {
		$where[]  = "($class LIKE ? OR $field LIKE ?)";
		$params[] = '%' . get_request_var('filter') . '%';
		$params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('provider') != '-1' && get_request_var('provider') != '') {
		$where[]  = "$provider = ?";
		$params[] = get_request_var('provider');
	}

	if ($with_class && get_request_var('class') != '-1' && get_request_var('class') != '') {
		$where[]  = "$class = ?";
		$params[] = get_request_var('class');
	}

	return array(implode(' AND ', $where), $params);
}

/**
 * The query of one row per metric, with its state.  Graphed on any Device
 * wins, then ignored, then the best state of its Devices.  Ignored metrics no
 * sender reports any more are listed too, with no Devices, so they can still
 * be un-ignored.
 *
 * @param bool $with_class False to leave out the Class filter, for the Class list.
 *
 * @return array The query and its parameters.
 */
function stream_metrics_inbound_sql(bool $with_class = true): array {
	list($received_where, $received_params) = stream_metrics_inbound_where('sp.provider', 'smu.class', 'smu.field', $with_class);
	list($ignored_where, $ignored_params)   = stream_metrics_inbound_where('smi.provider', 'smi.class', 'smi.field', $with_class);

	$sql = 'SELECT m.*,
		CASE
			WHEN m.best_state = ' . STREAM_TEMPLATE_ASSOCIATED . ' THEN "associated"
			WHEN m.is_ignored = 1 THEN "ignored"
			WHEN m.best_state IS NULL THEN "no_device"
			WHEN m.best_state = ' . STREAM_TEMPLATE_UNASSOCIATED . ' THEN "not_associated"
			WHEN m.best_state = ' . STREAM_TEMPLATE_NONE . ' THEN "no_template"
			ELSE "unchecked"
		END AS state
		FROM (
			SELECT ' . stream_metrics_inbound_id_sql('sp.provider', 'smu.class', 'smu.field') . ' AS id,
				sp.provider, smu.class, smu.field,
				GROUP_CONCAT(DISTINCT smu.dstype ORDER BY smu.dstype SEPARATOR ", ") AS dstype,
				COUNT(DISTINCT smu.host) AS devices,
				COUNT(*) AS instances,
				MAX(smu.last_observed) AS last_observed,
				MAX(smi.provider IS NOT NULL) AS is_ignored,
				MAX(IF(smu.host_id > 0, smu.template_state, NULL)) AS best_state
			FROM stream_metrics_last AS smu
			INNER JOIN stream_providers AS sp
			ON sp.id = smu.provider_id
			' . stream_metrics_ignored_join() . '
			' . ($received_where != '' ? "WHERE $received_where" : '') . '
			GROUP BY sp.provider, smu.class, smu.field
			UNION ALL
			SELECT ' . stream_metrics_inbound_id_sql('smi.provider', 'smi.class', 'smi.field') . ' AS id,
				smi.provider, smi.class, smi.field, "" AS dstype, 0 AS devices, 0 AS instances,
				NULL AS last_observed, 1 AS is_ignored, NULL AS best_state
			FROM stream_metrics_ignored AS smi
			WHERE NOT EXISTS (
				SELECT 1
				FROM stream_metrics_last AS smu
				INNER JOIN stream_providers AS sp
				ON sp.id = smu.provider_id
				WHERE sp.provider = smi.provider
				AND smu.class = smi.class
				AND smu.field = smi.field
			)
			' . ($ignored_where != '' ? "AND $ignored_where" : '') . '
		) AS m';

	return array($sql, array_merge($received_params, $ignored_params));
}

/**
 * Names the metrics of the given ids, whether still received or only
 * ignored.  An id that names more than one metric is left out, so an action
 * never changes a metric that was not selected.
 *
 * @param array $ids Metric ids.
 *
 * @return array Rows of provider, class and field.
 */
function stream_metrics_inbound_by_id(array $ids): array {
	$ids = array_values(array_filter($ids, 'is_numeric'));

	if (!cacti_sizeof($ids)) {
		return array();
	}

	$in = implode(', ', array_fill(0, cacti_sizeof($ids), '?'));

	$rows = db_fetch_assoc_prepared('SELECT DISTINCT ' . stream_metrics_inbound_id_sql('sp.provider', 'smu.class', 'smu.field') . ' AS id, sp.provider, smu.class, smu.field
		FROM stream_metrics_last AS smu
		INNER JOIN stream_providers AS sp
		ON sp.id = smu.provider_id
		WHERE ' . stream_metrics_inbound_id_sql('sp.provider', 'smu.class', 'smu.field') . " IN ($in)
		UNION
		SELECT " . stream_metrics_inbound_id_sql('provider', 'class', 'field') . " AS id, provider, class, field
		FROM stream_metrics_ignored
		WHERE " . stream_metrics_inbound_id_sql('provider', 'class', 'field') . " IN ($in)
		ORDER BY provider, class, field",
		array_merge($ids, $ids));

	$rows  = is_array($rows) ? $rows : array();
	$names = array_count_values(array_column($rows, 'id'));

	return array_values(array_filter($rows, function ($row) use ($names) {
		return $names[$row['id']] == 1;
	}));
}

/**
 * Confirms and runs Ignore and Stop Ignoring on the selected metrics.
 *
 * @return void
 */
function stream_metrics_inbound_actions() {
	global $metric_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			$metrics = stream_metrics_inbound_by_id($selected);

			foreach ($metrics as $m) {
				if (get_nfilter_request_var('drp_action') == '1') {
					db_execute_prepared('INSERT IGNORE INTO stream_metrics_ignored
						(provider, class, field, ignored_by)
						VALUES (?, ?, ?, ?)',
						array($m['provider'], $m['class'], $m['field'], (int) ($_SESSION['sess_user_id'] ?? 0)));
				} elseif (get_nfilter_request_var('drp_action') == '2') {
					db_execute_prepared('DELETE FROM stream_metrics_ignored
						WHERE provider = ?
						AND class = ?
						AND field = ?',
						array($m['provider'], $m['class'], $m['field']));
				}
			}
		}

		header('Location: stream_metrics_inbound.php?header=false');

		exit;
	}

	$items = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$items[] = $matches[1];
		}
	}

	$action = get_nfilter_request_var('drp_action');

	$prompts = array(
		1 => __n('Click \'Continue\' to ignore the following Metric on every Device.  It is shown as an Ignored Data Source instead of No Graph Template.', 'Click \'Continue\' to ignore the following Metrics on every Device.  They are shown as an Ignored Data Source instead of No Graph Template.', cacti_sizeof($items), 'stream'),
		2 => __n('Click \'Continue\' to stop ignoring the following Metric.', 'Click \'Continue\' to stop ignoring the following Metrics.', cacti_sizeof($items), 'stream'),
	);

	$metrics = stream_metrics_inbound_by_id($items);

	if (!cacti_sizeof($metrics) || !isset($prompts[$action])) {
		raise_message(40);
		header('Location: stream_metrics_inbound.php?header=false');

		exit;
	}

	$list = '';

	foreach ($metrics as $m) {
		$list .= '<li>' . html_escape($m['provider'] . ': ' . $m['class'] . ' / ' . $m['field']) . '</li>';
	}

	top_header();

	form_start('stream_metrics_inbound.php');

	html_start_box($metric_actions[$action], '60%', '', '3', 'center', '');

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
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($metric_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Renders Data Streams > All Metrics: the filter, then one row per metric
 * received with its Devices, instances and state, and the Ignore actions.
 *
 * @return void
 *
 * @global array $item_rows      Rows-per-page options offered by Cacti core.
 * @global array $metric_actions The bulk actions.
 */
function stream_metrics_inbound() {
	global $item_rows, $metric_actions;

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
		'provider' => array(
			'filter' => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'class' => array(
			'filter' => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'state' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|no_device|no_template|ignored|not_associated|associated|unchecked)$/')),
			'pageset' => true,
			'default' => 'no_template'
		),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'class',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		)
	);

	validate_store_request_vars($filters, 'sess_streammi');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	// The state is worked out per metric, so it is filtered after grouping
	list($metrics_sql, $sql_params) = stream_metrics_inbound_sql();

	$state_counts = array_rekey(db_fetch_assoc_prepared("SELECT state, COUNT(*) AS total
		FROM ($metrics_sql) AS s
		GROUP BY state",
		$sql_params), 'state', 'total');

	if (get_request_var('state') != 'all') {
		$total_rows = $state_counts[get_request_var('state')] ?? 0;
		$sql_having = 'HAVING state = ?';
		$params     = array_merge($sql_params, array(get_request_var('state')));
	} else {
		$total_rows = array_sum($state_counts);
		$sql_having = '';
		$params     = $sql_params;
	}

	$display_text = array(
		'provider' => array(
			'display' => __('Provider', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The provider that sends this metric, whichever Receiver it arrives on.', 'stream')
		),
		'class' => array(
			'display' => __('Class', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Data Class of the metric, such as a Telegraf measurement.', 'stream')
		),
		'field' => array(
			'display' => __('Field Name', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Field Name of the metric.', 'stream')
		),
		'state' => array(
			'display' => __('Status', 'stream'),
			'align'   => 'center',
			'sort'    => 'ASC',
			'tip'     => __('Graphed when a Graph Template associated with the provider graphs the metric on any Device.  Otherwise Ignored Data Source when it is ignored, or else whether a Graph Template uses it at all.', 'stream')
		),
		'dstype' => array(
			'display' => __('Data Source Type', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The storage type the provider gives the metric.', 'stream')
		),
		'devices' => array(
			'display' => __('Devices', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('How many senders report this metric.  Click it to see them on Data Streams > Device Metrics.', 'stream')
		),
		'instances' => array(
			'display' => __('Instances', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('How many values of this metric are kept, one per sender and index, such as each CPU or disk.', 'stream')
		),
		'last_observed' => array(
			'display' => __('Last Observed', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time any sender reported this metric.', 'stream')
		)
	);

	$sort_column = get_request_var('sort_column');

	if (!isset($display_text[$sort_column])) {
		$sort_column = 'class';
	}

	$sort_direction = strtoupper(get_request_var('sort_direction')) == 'DESC' ? 'DESC' : 'ASC';
	$sql_order      = "ORDER BY `$sort_column` $sort_direction, provider, class, field";
	$sql_limit      = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

	$metrics = db_fetch_assoc_prepared("$metrics_sql
		$sql_having
		$sql_order
		$sql_limit",
		$params);

	html_start_box(__('All Stream Metrics', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_metrics_inbound.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'stream');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' name='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Provider', 'stream');?>
					</td>
					<td>
						<select id='provider' name='provider'>
							<option value='-1'<?php print (get_request_var('provider') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							$providers = db_fetch_assoc('SELECT sp.provider
								FROM stream_providers AS sp
								INNER JOIN stream_metrics_last AS smu
								ON smu.provider_id = sp.id
								UNION
								SELECT provider
								FROM stream_metrics_ignored
								ORDER BY provider');

							foreach (is_array($providers) ? $providers : array() as $p) {
								print "<option value='" . html_escape($p['provider']) . "'" . (get_request_var('provider') == $p['provider'] ? ' selected' : '') . '>' . html_escape($p['provider']) . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Class', 'stream');?>
					</td>
					<td>
						<select id='class' name='class'>
							<option value='-1'<?php print (get_request_var('class') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							// The classes of the metrics the other filters, Status among them, leave
							list($class_sql, $class_params) = stream_metrics_inbound_sql(false);

							if (get_request_var('state') != 'all') {
								$class_sql      = "SELECT * FROM ($class_sql) AS c WHERE state = ?";
								$class_params[] = get_request_var('state');
							}

							$classes = array_rekey(db_fetch_assoc_prepared("SELECT class, COUNT(*) AS total
								FROM ($class_sql) AS s
								GROUP BY class
								ORDER BY class",
								$class_params), 'class', 'total');

							if (get_request_var('class') != '-1' && !isset($classes[get_request_var('class')])) {
								$classes[get_request_var('class')] = 0;
								ksort($classes);
							}

							foreach ($classes as $class_name => $count) {
								print "<option value='" . html_escape($class_name) . "'" . (get_request_var('class') == $class_name ? ' selected' : '') . '>' . html_escape($class_name) . ' (' . number_format_i18n($count) . ')</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Status', 'stream');?>
					</td>
					<td>
						<select id='state' name='state' title='<?php print __esc('Each metric received, once for all the Devices that send it.  Ignore a metric you do not want graphed, so it is shown as an Ignored Data Source instead of No Graph Template here, on Device Metrics and on Devices.', 'stream');?>'>
							<?php
							foreach (stream_metrics_inbound_states() as $key => $label) {
								$count = $key == 'all' ? array_sum($state_counts) : ($state_counts[$key] ?? 0);

								print "<option value='" . $key . "'" . (get_request_var('state') == $key ? ' selected' : '') . '>' . html_escape($label) . ' (' . number_format_i18n($count) . ')</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Metrics', 'stream');?>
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

			function applyFilter() {
				strURL  = 'stream_metrics_inbound.php?header=false';
				strURL += '&provider='+encodeURIComponent($('#provider').val());
				strURL += '&class='+encodeURIComponent($('#class').val());
				strURL += '&state='+$('#state').val();
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&rows='+$('#rows').val();

				loadIt(strURL);
			}

			function clearFilter() {
				loadIt('stream_metrics_inbound.php?clear=1&header=false');
			}

			function loadIt(url) {
				if (typeof loadUrl == 'function') {
					loadUrl({ url: url });
				} else {
					loadPageNoHeader(url);
				}
			}

			$(function() {
				$('#refresh').click(function() {
					applyFilter();
				});

				$('#provider, #class, #state, #rows').change(function() {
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

	$colspan = cacti_sizeof($display_text) + 1;

	$nav = html_nav_bar('stream_metrics_inbound.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Metrics', 'stream'), 'page', 'main');

	form_start('stream_metrics_inbound.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, $sort_column, $sort_direction, false);

	$states        = stream_metrics_inbound_states();
	$state_classes = array('no_device' => 'deviceUnknown', 'no_template' => 'deviceDown', 'ignored' => 'deviceDisabled', 'not_associated' => 'deviceRecovering', 'associated' => 'deviceUp', 'unchecked' => 'deviceUnknown');

	if (cacti_sizeof($metrics)) {
		foreach ($metrics as $m) {
			$id = $m['id'];

			form_alternate_row('line' . $id, true);

			// Providers, classes and fields are named by the sender, so they are escaped
			form_selectable_cell(filter_value($m['provider'], get_request_var('filter')), $id);
			form_selectable_cell(filter_value($m['class'], get_request_var('filter')), $id);
			form_selectable_cell(filter_value($m['field'], get_request_var('filter')), $id);
			form_selectable_cell(stream_status_pill($states[$m['state']] ?? '', $state_classes[$m['state']] ?? ''), $id, '', 'center');
			form_selectable_ecell(ucwords($m['dstype']), $id);

			// The exact metric of this row, on whichever Devices send it
			$url = 'stream_metrics.php?header=false&reset=true&host=-1&receiver=-1&template=all&filter=&provider=' . urlencode($m['provider']) . '&class=' . urlencode($m['class']) . '&field=' . urlencode($m['field']);

			form_selectable_cell("<a class='linkEditMain' href='" . html_escape($url) . "'>" . number_format_i18n($m['devices']) . '</a>', $id, '', 'right');
			form_selectable_cell(number_format_i18n($m['instances']), $id, '', 'right');
			form_selectable_cell($m['last_observed'], $id, '', 'right');
			form_checkbox_cell($m['class'] . ' ' . $m['field'], $id);

			form_end_row();
		}
	} else {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Stream Metrics Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($metrics)) {
		print $nav;
	}

	draw_actions_dropdown($metric_actions);

	form_end();
}
