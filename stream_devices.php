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

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'purge':
		stream_metrics_purge();

		header('Location: stream_devices.php');

		break;
	default:
		top_header();

		stream_metrics();

		bottom_footer();
		break;
}

/**
 * Deletes stream_metrics_last rows that haven't been observed within the
 * last hour, and reports how many were removed. Invoked from this
 * file's dispatcher when the request's 'action' is 'purge', triggered by
 * the Devices list's Purge button.
 *
 * @return void
 */
function stream_metrics_purge() {
	db_execute('DELETE FROM stream_metrics_last WHERE last_observed < NOW() - INTERVAL 1 HOUR');

	$rows = db_affected_rows();

	raise_message('purge', __('Purged %s aged out Unmanaged Stream Metric records.  Aged out means that they have not streamed data in longer than one day.', $rows, 'stream'), MESSAGE_LEVEL_INFO);
}

/**
 * Renders the Stream Devices list page: the search/filter toolbar
 * (device, receiver, class, rows) and the paginated table of reporting
 * devices from stream_hosts, with a link into each device's metrics.
 * Invoked from this file's dispatcher for the default (no 'action')
 * request.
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
		'filter' => array(
			'filter' => FILTER_DEFAULT,
			'pageset' => true,
			'default' => ''
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'receiver_name',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		)
	);

	validate_store_request_vars($filters, 'sess_streamd');
	/* ================= input validation ================= */

	if (get_request_var('rows') == '-1') {
		$rows = read_config_option('num_rows_table');
	} else {
		$rows = get_request_var('rows');
	}

	html_start_box(__('Stream Devices', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream' action='stream_devices.php'>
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
						<select id='host' name='host'>
							<option value='-1'<?php print (get_request_var('host') == '-1' ? ' selected>':'>') . __('All', 'stream');?></option>
							<?php
							$hosts = db_fetch_assoc('SELECT DISTINCT host FROM stream_hosts ORDER BY host');

							if (cacti_sizeof($hosts)) {
								foreach ($hosts as $h) {
									print "<option value='" . $h['host'] . "'"; if (get_request_var('host') == $h['host']) { print ' selected'; } print '>' . html_escape($h['host']) . '</option>';
								}
							}
							?>
						</select>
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
									INNER JOIN stream_hosts AS sh
									ON sr.id = sh.receiver_id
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
									print "<option value='" . $c['class'] . "'"; if (get_request_var('class') == $c['class']) { print ' selected'; } print '>' . html_escape($c['class']) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Devices', 'stream');?>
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
				strURL  = 'stream_devices.php?header=false';
				strURL += '&host='+$('#host').val();
				strURL += '&receiver='+$('#receiver').val();
				strURL += '&class='+$('#class').val();
				strURL += '&filter='+$('#filter').val();
				strURL += '&rows='+$('#rows').val();

				loadIt(strURL);
			}

			function purgeDevices() {
				strURL = 'stream_devices.php?action=purge&header=false';

				loadIt(strURL);
			}

			function clearFilter() {
				strURL = 'stream_devices.php?clear=1&header=false';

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

				$('#host, #receiver, #rows, #class').change(function() {
					applyFilter();
				});

				$('#purge').click(function() {
					purgeDevices();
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
		$sql_where    = 'WHERE (host LIKE ? OR class_names LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('receiver') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.receiver_id = ?';
		$sql_params[] = get_request_var('receiver');
	}

	if (get_request_var('host') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.host = ?';
		$sql_params[] = get_request_var('host');
	}

	if (get_request_var('class') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.class_names LIKE ?';
		$sql_params[] = '%' . get_request_var('class') . '%';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_hosts AS sh
		LEFT JOIN stream_receivers AS sr
		ON sr.id = sh.receiver_id
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();

	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	$hosts = db_fetch_assoc_prepared("SELECT sh.*, sr.name AS receiver_name, p.name AS poller_name
		FROM stream_hosts sh
		LEFT JOIN stream_receivers AS sr
		ON sr.id = sh.receiver_id
		LEFT JOIN poller AS p
		ON p.id = sh.poller_id
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$display_text = array(
		'receiver_name' => array(
			'display' => __('Receiver Name', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The name of this Stream Receiver.', 'stream')
		),
		'poller_name' => array(
			'display' => __('Data Collector', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Data Collector that last received data from this sender.', 'stream')
		),
		'host' => array(
			'display' => __('Device (hostname)', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The hostname of this Device.', 'stream')
		),
		'host_id' => array(
			'display' => __('ID', 'stream'),
			'align'   => 'left',
			'sort'    => 'DESC',
			'tip'     => __('The Cacti Device ID of this Device.', 'stream')
		),
		'host_tags' => array(
			'display' => __('Device Tags', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The user defined Device Tags detected.', 'stream')
		),
		'records' => array(
			'display' => __('Records', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of records stored per interval.', 'stream')
		),
		'classes' => array(
			'display' => __('Classes', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of current classes stored per interval.', 'stream')
		),
		'metrics' => array(
			'display' => __('Metrics', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The number of current metrics stored per interval.', 'stream')
		),
		'class_names' => array(
			'display' => __('Class Names', 'stream'),
			'align'   => 'right',
			'sort'    => 'ASC',
			'tip'     => __('The Class Names being fed to the Receiver.', 'stream')
		),
		'last_observed' => array(
			'display' => __('Last Observed', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time this Stream Provider inserted records into Cacti.', 'stream')
		)
	);

	$colspan = cacti_sizeof($display_text);

	$nav = html_nav_bar('stream_devices.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, $colspan, __('Streams', 'stream'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$id = 0;
	if (cacti_sizeof($hosts)) {
		foreach ($hosts as $h) {
			form_alternate_row('line' . $id, false);

			$h['class_names'] = implode(', ', array_values((array) json_decode((string) $h['class_names'], true)));
			$h['host_tags']   = implode(', ', array_values((array) json_decode((string) $h['host_tags'], true)));

			if ($h['host_id'] == 0) {
				$class = 'deviceRecovering';
				$tip = __('Device is not already in Cacti', 'stream');
			} else {
				$class = 'deviceUp';
				$tip = __('Device is already in Cacti', 'stream');
			}

			form_selectable_cell(filter_value($h['receiver_name'], get_request_var('filter'), 'stream_receivers.php?action=edit&id=' . $h['receiver_id']), $id);
			form_selectable_cell(html_escape($h['poller_name'] ?? ''), $id);
			form_selectable_cell(filter_value($h['host'], get_request_var('filter')), $id, '', $class);
			form_selectable_cell($h['host_id'], $id);
			form_selectable_cell($h['host_tags'], $id);
			form_selectable_cell($h['records'], $id, '', 'right');
			form_selectable_cell($h['classes'], $id, '', 'right');
			form_selectable_cell($h['metrics'], $id, '', 'right');
			form_selectable_cell($h['class_names'], $id, '', 'white-space:pre-wrap;text-align:right');
			form_selectable_cell($h['last_observed'], $id, '', 'right');

			form_end_row();

			$id++;
		}
	} else {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Stream Devices Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($hosts)) {
		print $nav;
	}
}

