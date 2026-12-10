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

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'ajax_senders':
		stream_ajax_senders('stream_metrics_last');

		break;
	case 'purge':
		// Purging deletes data, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			stream_metrics_purge();
		}

		header('Location: stream_metrics.php?header=false');

		break;
	default:
		top_header();

		stream_status_styles();

		stream_metrics();

		bottom_footer();
		break;
}

/**
 * Deletes the latest values of metrics that have not arrived for longer than
 * the Stream setting Keep Latest Metric Values, and reports how many were
 * removed.  Invoked from this file's dispatcher when the request's 'action'
 * is 'purge'.
 *
 * @return void
 */
function stream_metrics_purge() {
	$rows = stream_metrics_last_purge();

	raise_message('purge', __('Purged %s Stream Metric records that have not been received for longer than %s.', $rows, stream_metrics_retention_label(), 'stream'), MESSAGE_LEVEL_INFO);
}

/**
 * Renders the Stream Metrics list page: the search/filter toolbar
 * (device, receiver, class, rows) and the paginated, sortable table of
 * individual latest-value metric rows from stream_metrics_last, joined
 * with their provider/receiver names. Invoked from this file's
 * dispatcher for the default (no 'action') request.
 *
 * @return void Outputs the list page HTML and JavaScript directly.
 *
 * @global array $item_rows Rows-per-page options offered by Cacti core,
 *                           used to populate the 'rows' select list.
 */
function stream_metrics() {
	global $item_rows;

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
		'receiver' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'host' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'class' => array(
			'filter' => FILTER_CALLBACK,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'provider' => array(
			'filter' => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'field' => array(
			'filter' => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'template' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|no_device|no_template|ignored|not_associated|associated|unchecked)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'host',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		)
	);

	// The first visit shows one sender instead of every metric, which is slow on large systems
	if (!isset_request_var('host') && !isset($_SESSION['sess_streamm_host']) && !isset_request_var('clear')) {
		$first = stream_metrics_first_sender();

		if ($first != '') {
			set_request_var('host', $first);
		}
	}

	validate_store_request_vars($filters, 'sess_streamm');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box(__('Stream Device Metrics', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_metrics.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search', 'stream');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' name='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Device', 'stream');?>
					</td>
					<td>
						<?php
						stream_device_filter('host', 'ajax_senders', (string) get_request_var('host'), (string) get_request_var('host'), function () {
							return array_column(db_fetch_assoc('SELECT DISTINCT host FROM stream_metrics_last ORDER BY host'), 'host', 'host');
						});
						?>
					</td>
					<td>
						<?php print __('Receiver', 'stream');?>
					</td>
					<td>
						<select id='receiver' name='receiver'>
							<option value='-1'<?php print (get_request_var('receiver') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							$receivers = array_rekey(
								db_fetch_assoc('SELECT DISTINCT sr.id, sr.name
									FROM stream_receivers AS sr
									INNER JOIN stream_metrics_last AS smu
									ON sr.id = smu.receiver_id
									ORDER BY sr.name'),
								'id', 'name'
							);

							if (cacti_sizeof($receivers)) {
								foreach ($receivers as $key => $value) {
									print "<option value='" . $key . "'"; if (get_request_var('receiver') == $key) { print ' selected'; } print '>' . html_escape($value) . '</option>';
								}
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
							$classes = db_fetch_assoc('SELECT DISTINCT class FROM stream_metrics_last ORDER BY class');

							if (cacti_sizeof($classes)) {
								foreach ($classes as $c) {
									print "<option value='" . html_escape($c['class']) . "'"; if (get_request_var('class') == $c['class']) { print ' selected'; } print '>' . html_escape($c['class']) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Field', 'stream');?>
					</td>
					<td>
						<select id='field' name='field'>
							<option value='-1'<?php print (get_request_var('field') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							// The fields of the chosen class, as All Metrics links to one exact metric
							if (get_request_var('class') != '-1' && get_request_var('class') != '') {
								$fields = db_fetch_assoc_prepared('SELECT DISTINCT field FROM stream_metrics_last WHERE class = ? ORDER BY field', array(get_request_var('class')));

								foreach (is_array($fields) ? $fields : array() as $f) {
									print "<option value='" . html_escape($f['field']) . "'" . (get_request_var('field') == $f['field'] ? ' selected' : '') . '>' . html_escape($f['field']) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Provider', 'stream');?>
					</td>
					<td>
						<select id='provider' name='provider'>
							<option value='-1'<?php print (get_request_var('provider') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							$providers = db_fetch_assoc('SELECT DISTINCT sp.provider
								FROM stream_providers AS sp
								INNER JOIN stream_metrics_last AS smu
								ON smu.provider_id = sp.id
								ORDER BY sp.provider');

							foreach (is_array($providers) ? $providers : array() as $p) {
								print "<option value='" . html_escape($p['provider']) . "'" . (get_request_var('provider') == $p['provider'] ? ' selected' : '') . '>' . html_escape($p['provider']) . '</option>';
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Template', 'stream');?>
					</td>
					<td>
						<select id='template' name='template'>
							<?php
							$template_counts = stream_metrics_template_counts();

							foreach (stream_metrics_template_states() as $key => $label) {
								print "<option value='" . $key . "'" . (get_request_var('template') == $key ? ' selected' : '') . '>' . html_escape($label) . ($key != 'all' ? ' (' . number_format_i18n($template_counts[$key] ?? 0) . ')' : '') . '</option>';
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
							<input type='button' class='ui-button ui-corner-all ui-widget' id='purge' value='<?php print __esc('Purge', 'stream');?>' title='<?php print __esc('Purge Filters', 'stream');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>

			function applyFilter() {
				strURL  = 'stream_metrics.php?header=false';
				strURL += '&host='+encodeURIComponent($('#host').val());
				strURL += '&receiver='+$('#receiver').val();
				strURL += '&class='+encodeURIComponent($('#class').val());
				strURL += '&field='+encodeURIComponent($('#field').val());
				strURL += '&provider='+encodeURIComponent($('#provider').val());
				strURL += '&template='+$('#template').val();
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&rows='+$('#rows').val();

				loadIt(strURL);
			}

			function purgeMetrics() {
				$.post('stream_metrics.php', {
					action: 'purge',
					__csrf_magic: csrfMagicToken
				}).always(function() {
					loadIt('stream_metrics.php?header=false');
				});
			}

			function clearFilter() {
				strURL = 'stream_metrics.php?clear=1&header=false';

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
				$('#refresh').click(function() {
					applyFilter();
				});

				// A field belongs to its class, so choosing another class shows all of its fields
				$('#class').change(function() {
					$('#field').val('-1');
					applyFilter();
				});

				$('#host, #receiver, #rows, #field, #provider, #template').change(function() {
					applyFilter();
				});

				$('#purge').click(function() {
					purgeMetrics();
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
		$sql_where    = 'WHERE (smu.host LIKE ? OR smu.class LIKE ? OR smu.field LIKE ? OR smu.tags LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('receiver') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' smu.receiver_id = ?';
		$sql_params[] = get_request_var('receiver');
	}

	if (get_request_var('host') != '-1' && get_request_var('host') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' smu.host = ?';
		$sql_params[] = get_request_var('host');
	}

	if (get_request_var('class') != '-1' && get_request_var('class') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' smu.class = ?';
		$sql_params[] = get_request_var('class');
	}

	if (get_request_var('field') != '-1' && get_request_var('field') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' smu.field = ?';
		$sql_params[] = get_request_var('field');
	}

	if (get_request_var('provider') != '-1' && get_request_var('provider') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sp.provider = ?';
		$sql_params[] = get_request_var('provider');
	}

	if (get_request_var('template') != 'all') {
		$sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . stream_metrics_template_sql() . ' = ?';
		$sql_params[] = get_request_var('template');
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_metrics_last AS smu
		LEFT JOIN stream_providers AS sp
		ON sp.id = smu.provider_id
		LEFT JOIN stream_receivers AS sr
		ON sr.id = smu.receiver_id
		" . stream_metrics_ignored_join() . "
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();

	/* adjust the value to be cast as double */
	$sql_order = str_replace('`smu`.`value`', 'CAST(`smu`.`value` AS DOUBLE)', $sql_order);
	$sql_order = str_replace(' `value`', ' CAST(`value` AS DOUBLE)', $sql_order);

	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$metrics = db_fetch_assoc_prepared("SELECT smu.*, sp.name AS provider_name, sr.name AS receiver_name, " . stream_metrics_template_sql() . " AS template
		FROM stream_metrics_last smu
		LEFT JOIN stream_providers AS sp
		ON sp.id = smu.provider_id
		LEFT JOIN stream_receivers AS sr
		ON sr.id = smu.receiver_id
		" . stream_metrics_ignored_join() . "
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$display_text = array(
		'host' => array(
			'display' => __('Device Hostname', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The hostname of this Device.', 'stream')
		),
		'receiver_name' => array(
			'display' => __('Receiver Name', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The name of this Stream Receiver.', 'stream')
		),
		'host_id' => array(
			'display' => __('Device ID', 'stream'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('The Cacti Device ID of this Device.', 'stream')
		),
		'interval_time' => array(
			'display' => __('Interval', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The stream interval provided by the stream provider.', 'stream')
		),
		'dstype' => array(
			'display' => __('Data Source Type', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The storage type for the Data Source provided by the stream provider.', 'stream')
		),
		'class' => array(
			'display' => __('Class', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Data Class for the Metric.', 'stream')
		),
		'class_index' => array(
			'display' => __('Index', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Class Index of this Metric.', 'stream')
		),
		'field' => array(
			'display' => __('Field Name', 'stream'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('The Field Name for this Metric.', 'stream')
		),
		'tags' => array(
			'display' => __('Tags', 'stream'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('The Tags being provided by this Metric.', 'stream')
		),
		'value' => array(
			'display' => __('Value', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The Value that was stored for the Metric.', 'stream')
		),
		'template_state' => array(
			'display' => __('Template', 'stream'),
			'align'   => 'center',
			'sort'    => 'ASC',
			'tip'     => __('Whether a Graph Template stores this metric, and whether it is associated with the provider on Data Streams > Templates, or whether it is ignored on Data Streams > All Metrics.  The Stream poller checks new metrics once a polling cycle.', 'stream')
		),
		'last_observed' => array(
			'display' => __('Last Observed', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time this Stream Provider inserted records into Cacti.', 'stream')
		)
	);

	$colspan = cacti_sizeof($display_text);

	$nav = html_nav_bar('stream_metrics.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Streams', 'stream'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$id = 0;
	if (cacti_sizeof($metrics)) {
		foreach ($metrics as $m) {
			form_alternate_row('line' . $id, false);

			form_selectable_cell(filter_value($m['host'], get_request_var('filter')), $id);
			form_selectable_cell(filter_value($m['receiver_name'], get_request_var('filter'), 'stream_receivers.php?action=edit&id=' . $m['receiver_id']), $id);
			form_selectable_cell($m['host_id'], $id);
			form_selectable_cell($m['interval_time'], $id);

			// Classes, instances, fields, tags and values are named by the sender, so they are escaped
			form_selectable_ecell(ucfirst($m['dstype']), $id);
			form_selectable_ecell($m['class'], $id);
			form_selectable_ecell($m['class_index'], $id);
			form_selectable_ecell($m['field'], $id);
			// Tags arrive as JSON without spaces, so they may break anywhere rather than push the table wider than the page
			form_selectable_ecell($m['tags'], $id, '', 'white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-all');

			if (is_numeric($m['value'])) {
				form_selectable_cell(number_format_i18n($m['value']), $id, '', 'right');
			} else {
				form_selectable_ecell($m['value'], $id, '', 'right');
			}

			$template_classes = array('no_device' => 'deviceUnknown', 'no_template' => 'deviceDown', 'ignored' => 'deviceDisabled', 'not_associated' => 'deviceRecovering', 'associated' => 'deviceUp', 'unchecked' => 'deviceUnknown');

			form_selectable_cell(stream_status_pill(stream_metrics_template_states()[$m['template']] ?? '', $template_classes[$m['template']] ?? ''), $id, '', 'center');
			form_selectable_cell($m['last_observed'], $id, '', 'right');

			form_end_row();

			$id++;
		}
	} else {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Stream Metrics Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($metrics)) {
		print $nav;
	}
}

/**
 * The template states Data Streams > Device Metrics filters by.
 *
 * @return array State => label.
 */
function stream_metrics_template_states(): array {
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
 * The SQL expression of a metric's template state.  An ignored metric that
 * a Graph Template graphs anyway is still shown as Graphed.
 *
 * @return string The expression, on stream_metrics_last AS smu joined by
 *                stream_metrics_ignored_join().
 */
function stream_metrics_template_sql(): string {
	return 'CASE
		WHEN smi.provider IS NOT NULL AND (smu.host_id = 0 OR smu.template_state <> ' . STREAM_TEMPLATE_ASSOCIATED . ') THEN "ignored"
		WHEN smu.host_id = 0 THEN "no_device"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_NONE . ' THEN "no_template"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_UNASSOCIATED . ' THEN "not_associated"
		WHEN smu.template_state = ' . STREAM_TEMPLATE_ASSOCIATED . ' THEN "associated"
		ELSE "unchecked"
		END';
}

/**
 * How many metrics are in each template state.
 *
 * @return array State => count.
 */
function stream_metrics_template_counts(): array {
	return array_rekey(db_fetch_assoc('SELECT ' . stream_metrics_template_sql() . ' AS state, COUNT(*) AS total
		FROM stream_metrics_last AS smu
		LEFT JOIN stream_providers AS sp
		ON sp.id = smu.provider_id
		' . stream_metrics_ignored_join() . '
		GROUP BY 1'), 'state', 'total');
}

/**
 * The first sender, by hostname, whose Device the user may see, so the page
 * opens on one sender's metrics.  Senders not attached to a Device yet are
 * only chosen when no attached one is allowed.
 *
 * @return string The sender's hostname, or '' when there is none.
 */
function stream_metrics_first_sender(): string {
	$senders = db_fetch_assoc('SELECT host, host_id
		FROM stream_hosts
		ORDER BY host_id = 0, host
		LIMIT 200');

	foreach (is_array($senders) ? $senders : array() as $sender) {
		if ($sender['host_id'] == 0 || is_device_allowed((int) $sender['host_id'])) {
			return (string) $sender['host'];
		}
	}

	return '';
}
