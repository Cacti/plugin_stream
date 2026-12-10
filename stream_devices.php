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

/* set default action */
set_default_action();

switch (get_request_var('action')) {
	case 'purge':
		// Purging deletes data, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			stream_metrics_purge();
		}

		header('Location: stream_devices.php?header=false');

		break;
	case 'ajax_hosts':
		get_allowed_ajax_hosts(false, 'applyFilter', 'availability_method != ' . AVAIL_STREAM);

		break;
	case 'save':
		// csrf-magic only checks POST requests
		if (stream_request_is_post()) {
			stream_link_save();
		}

		header('Location: stream_devices.php');

		break;
	case 'link':
	case 'unlink':
		if (!stream_link_sender_valid(get_nfilter_request_var('sender'))) {
			raise_message('stream_sender', __('The sender is no longer reporting.', 'stream'), MESSAGE_LEVEL_ERROR);

			header('Location: stream_devices.php');

			break;
		}

		top_header();

		stream_link_form(get_request_var('action'));

		bottom_footer();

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
 * Shows the form that links a sender to an existing Device, or confirms
 * detaching it.
 *
 * @param string $action 'link' or 'unlink'.
 *
 * @return void
 */
function stream_link_form(string $action) {
	$sender = get_nfilter_request_var('sender');
	$link   = stream_attach_link_row($sender);

	form_start('stream_devices.php');

	html_start_box($action == 'link' ? __esc('Link Sender %s to a Device', $sender, 'stream') : __esc('Detach Sender %s', $sender, 'stream'), '60%', '', '3', 'center', '');

	if ($action == 'link') {
		print "<tr><td class='textArea'><p>" . __('Store this sender\'s data on an existing Device that is not a Stream Device, such as an SNMP polled router that also streams telemetry.  The Device keeps its Device Template, availability method and Data Collector, and gets the data queries of the sender\'s Device Template with its next data.  Receivers take up to five minutes to notice.  A Stream Device the sender fed so far stops receiving, and can then be deleted.', 'stream') . '</p></td></tr>';

		html_end_box();

		draw_edit_form(array(
			'config' => array('no_form_tag' => true),
			'fields' => array(
				'host_id' => array(
					'method' => 'drop_callback',
					'friendly_name' => __('Device', 'stream'),
					'description' => __('The Device to store the sender\'s data on.', 'stream'),
					'sql' => 'SELECT id, description AS name FROM host WHERE availability_method != ' . AVAIL_STREAM . ' AND deleted = "" ORDER BY name',
					'action' => 'ajax_hosts',
					'id' => (int) ($link['host_id'] ?? 0),
					'value' => db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array((int) ($link['host_id'] ?? 0))),
				),
			),
		));
	} else {
		print "<tr><td class='textArea'><p>" . __('Stop storing this sender\'s data on its Device.  The sender is not attached to a Device again; with Device Automation on, its next data makes a Stream Device of its own.  The Device keeps the graphs and data sources the sender fed, which stop receiving.  Receivers take up to five minutes to notice.', 'stream') . '</p></td></tr>';

		html_end_box();
	}

	form_hidden_box('sender', $sender, '');
	form_hidden_box('link_action', $action, '');

	form_save_button('stream_devices.php', 'save', 'sender');
}

/**
 * Tells whether a sender is one that reports.
 *
 * @param string $sender The sender's name.
 *
 * @return bool True when stream_hosts lists it.
 */
function stream_link_sender_valid(string $sender): bool {
	return $sender != '' && db_fetch_cell_prepared('SELECT COUNT(*) FROM stream_hosts WHERE host = ?', array($sender)) > 0;
}

/**
 * Links a sender to the chosen Device, or detaches it.
 *
 * @return void
 */
function stream_link_save() {
	$sender = get_nfilter_request_var('sender');

	if (!stream_link_sender_valid($sender)) {
		return;
	}

	if (get_nfilter_request_var('link_action') == 'unlink') {
		stream_attach_unlink($sender);

		raise_message('stream_unlinked', __('Sender %s detached.', $sender, 'stream'), MESSAGE_LEVEL_INFO);

		return;
	}

	$host_id = (int) get_filter_request_var('host_id');

	if ($host_id <= 0 || !stream_device_is_polled($host_id) || db_fetch_cell_prepared('SELECT deleted FROM host WHERE id = ?', array($host_id)) == 'on') {
		raise_message('stream_link', __('Choose a Device that is not a Stream Device.', 'stream'), MESSAGE_LEVEL_ERROR);

		return;
	}

	stream_attach_link($sender, $host_id, 'manual');

	raise_message('stream_linked', __('Sender %s linked.  Its Device gets the sender\'s data queries with its next data.', $sender, 'stream'), MESSAGE_LEVEL_INFO);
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
		'collector' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|attention|moving|disabled|attached)$/')),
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
									print "<option value='" . html_escape($h['host']) . "'"; if (get_request_var('host') == $h['host']) { print ' selected'; } print '>' . html_escape($h['host']) . '</option>';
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
									print "<option value='" . html_escape($c['class']) . "'"; if (get_request_var('class') == $c['class']) { print ' selected'; } print '>' . html_escape($c['class']) . '</option>';
								}
							}
							?>
						</select>
					</td>
					<td>
						<?php print __('Collector State', 'stream');?>
					</td>
					<td>
						<select id='collector' name='collector'>
							<?php
							$collector_filters = array(
								'all'       => __('All', 'stream'),
								'attention' => __('Needs Attention', 'stream'),
								'moving'    => __('Moving', 'stream'),
								'disabled'  => __('Disabled, Still Receiving', 'stream'),
								'attached'  => __('Attached to Polled Devices', 'stream'),
							);

							foreach ($collector_filters as $key => $value) {
								print "<option value='" . $key . "'" . (get_request_var('collector') == $key ? ' selected':'') . '>' . html_escape($value) . '</option>';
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
				strURL += '&host='+encodeURIComponent($('#host').val());
				strURL += '&receiver='+$('#receiver').val();
				strURL += '&class='+encodeURIComponent($('#class').val());
				strURL += '&collector='+$('#collector').val();
				strURL += '&filter='+encodeURIComponent($('#filter').val());
				strURL += '&rows='+$('#rows').val();

				loadIt(strURL);
			}

			function purgeDevices() {
				$.post('stream_devices.php', {
					action: 'purge',
					__csrf_magic: csrfMagicToken
				}).always(function() {
					loadIt('stream_devices.php?header=false');
				});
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

				$('#host, #receiver, #rows, #class, #collector').change(function() {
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

	stream_automation_notice();

	html_end_box();

	/* form the 'where' clause for our main sql query */
	$sql_where  = '';
	$sql_params = array();
	if (get_request_var('filter') != '') {
		$sql_where    = 'WHERE (sh.host LIKE ? OR sh.class_names LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('receiver') > 0) {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.receiver_id = ?';
		$sql_params[] = get_request_var('receiver');
	}

	// Host and class are names, not ids: -1 means All
	if (get_request_var('host') != '-1' && get_request_var('host') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.host = ?';
		$sql_params[] = get_request_var('host');
	}

	if (get_request_var('class') != '-1' && get_request_var('class') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.class_names LIKE ?';
		$sql_params[] = '%' . get_request_var('class') . '%';
	}

	if (get_request_var('collector') == 'attention') {
		$escalated = array();

		foreach (stream_collector_states() as $state => $info) {
			if ($info[1]) {
				$escalated[] = db_qstr($state);
			}
		}

		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' (scs.state IN (' . implode(', ', $escalated) . ') OR l.source = "ambiguous")';
	} elseif (get_request_var('collector') == 'moving') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' scs.state IN ("moving", "overlap", "sync_pending")';
	} elseif (get_request_var('collector') == 'disabled') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' sh.host_id IN (
			SELECT shc.host_id
			FROM stream_host_collectors AS shc
			INNER JOIN host AS hd
			ON hd.id = shc.host_id
			WHERE hd.disabled = "on"
			AND shc.last_discarded > UNIX_TIMESTAMP() - ' . (int) stream_collector_default_timeout() . ')';
	} elseif (get_request_var('collector') == 'attached') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' l.host_id > 0';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_hosts AS sh
		LEFT JOIN stream_receivers AS sr
		ON sr.id = sh.receiver_id
		LEFT JOIN stream_collector_state AS scs
		ON scs.host_id = sh.host_id
		LEFT JOIN stream_host_links AS l
		ON l.host = sh.host
		$sql_where",
		$sql_params);

	$sql_order = get_order_string();

	$sql_limit = ' LIMIT ' . ($rows*(get_request_var('page')-1)) . ',' . $rows;

	// A sender with no Device yet gets one on the Data Collector that receives it
	$hosts = db_fetch_assoc_prepared("SELECT sh.*, sr.name AS receiver_name, p.name AS poller_name,
		IF(h.id IS NULL, p.name, dp.name) AS device_poller_name, IFNULL(scs.state, '') AS collector_state, IFNULL(scs.detail, '') AS collector_detail,
		IFNULL(h.disabled, '') AS device_disabled, d.discarded, UNIX_TIMESTAMP() - d.last_discarded AS discarded_age,
		IFNULL(h.availability_method, 0) AS availability_method, IFNULL(h.stream_timeout, 0) AS device_timeout,
		" . (stream_availability_supported() ? 'IFNULL(h.stream_availability, 0)' : '0') . " AS stream_availability,
		IFNULL(h.poller_id, 0) AS device_poller_id, TIMESTAMPDIFF(SECOND, sh.last_received, NOW()) AS received_age,
		IFNULL(l.source, '') AS link_source, IFNULL(l.detail, '') AS link_detail, IFNULL(nt.no_template, 0) AS no_template, IFNULL(nt.ignored, 0) AS ignored
		FROM stream_hosts sh
		LEFT JOIN stream_receivers AS sr
		ON sr.id = sh.receiver_id
		LEFT JOIN poller AS p
		ON p.id = sh.poller_id
		LEFT JOIN host AS h
		ON h.id = sh.host_id
		LEFT JOIN poller AS dp
		ON dp.id = h.poller_id
		LEFT JOIN stream_collector_state AS scs
		ON scs.host_id = sh.host_id
		LEFT JOIN (
			SELECT host_id, SUM(discarded) AS discarded, MAX(last_discarded) AS last_discarded
			FROM stream_host_collectors
			WHERE discarded > 0
			GROUP BY host_id
		) AS d
		ON d.host_id = sh.host_id
		LEFT JOIN stream_host_links AS l
		ON l.host = sh.host
		LEFT JOIN (
			SELECT smu.provider_id, smu.host,
				SUM(smi.provider IS NULL AND smu.template_state = " . STREAM_TEMPLATE_NONE . ") AS no_template,
				SUM(smi.provider IS NOT NULL AND smu.template_state <> " . STREAM_TEMPLATE_ASSOCIATED . ") AS ignored
			FROM stream_metrics_last AS smu
			LEFT JOIN stream_providers AS sp
			ON sp.id = smu.provider_id
			" . stream_metrics_ignored_join() . "
			WHERE smu.host_id > 0
			GROUP BY smu.provider_id, smu.host
		) AS nt
		ON nt.provider_id = sh.provider_id
		AND nt.host = sh.host
		$sql_where
		$sql_order
		$sql_limit",
		$sql_params);

	$collector_states = stream_collector_states();
	$default_timeout  = stream_collector_default_timeout();

	$display_text = array(
		'host' => array(
			'display' => __('Device (hostname)', 'stream'),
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
		'poller_name' => array(
			'display' => __('Received By', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Data Collector that last received data from this sender.', 'stream')
		),
		'device_poller_name' => array(
			'display' => __('Data Collector', 'stream'),
			'align'   => 'left',
			'sort'    => 'ASC',
			'tip'     => __('The Data Collector of the Cacti Device.  A Stream Device moves itself to the Data Collector that receives its data.', 'stream')
		),
		'collector_state' => array(
			'display' => __('Collector State', 'stream'),
			'align'   => 'center',
			'sort'    => 'ASC',
			'tip'     => __('Whether the Device is moving to another Data Collector, or needs attention because the Data Collectors receiving it disagree.  Hover for details.', 'stream')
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
			'tip'     => __('The number of current metrics stored per interval, then how many no Graph Template uses and how many are ignored, which Data Streams > Device Metrics lists.', 'stream')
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
		),
		'nosort' => array(
			'display' => __('Link', 'stream'),
			'align'   => 'right',
			'tip'     => __('Link the sender to an existing Device, such as an SNMP polled router that also streams telemetry, or detach it.', 'stream')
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

			form_selectable_cell(filter_value($h['host'], get_request_var('filter')), $id, '', $class);
			form_selectable_cell(filter_value($h['receiver_name'], get_request_var('filter'), 'stream_receivers.php?action=edit&id=' . $h['receiver_id']), $id);
			form_selectable_cell(html_escape($h['poller_name'] ?? ''), $id);

			if ($h['host_id'] == 0 && $h['link_source'] == 'ambiguous') {
				form_selectable_cell('', $id);
				form_selectable_cell(stream_status_pill(__('Several Devices Match', 'stream'), 'deviceDown', __('Devices %s match this sender, so its data is not stored.  Link it to one of them.', $h['link_detail'], 'stream')), $id, '', 'center');
			} elseif ($h['host_id'] == 0) {
				form_selectable_cell(html_escape($h['device_poller_name'] ?? ''), $id, '', '', __esc('A new Device for this sender is created on the Data Collector that receives it.', 'stream'));
				form_selectable_cell($h['link_source'] == 'detached' ? stream_status_pill(__('Detached', 'stream'), 'deviceDisabled') : '', $id, '', 'center');
			} elseif ($h['availability_method'] != AVAIL_STREAM) {
				// A polled Device keeps the Data Collector an administrator chose, and the poller decides whether it is up, with its Stream data when its Stream Availability says so
				$timeout = $h['device_timeout'] > 0 ? (int) $h['device_timeout'] : $default_timeout;

				if ($h['received_age'] !== null && (int) $h['received_age'] > $timeout) {
					$label       = __('Telemetry Silent', 'stream');
					$state_class = 'deviceRecovering';

					if ($h['stream_availability'] == STREAM_AVAIL_AND) {
						$title = __('Nothing received for %s.  Its Stream Availability is And, so the poller marks the Device down.', stream_collector_duration((int) $h['received_age']), 'stream');
					} elseif ($h['stream_availability'] == STREAM_AVAIL_OR) {
						$title = __('Nothing received for %s.  Its Stream Availability is Or, so the Device is up only while its own check passes.', stream_collector_duration((int) $h['received_age']), 'stream');
					} else {
						$title = __('Nothing received for %s.  Its Stream Availability is None, so the poller alone decides whether the Device is up.', stream_collector_duration((int) $h['received_age']), 'stream');
					}
				} elseif ($h['device_poller_id'] != $h['poller_id']) {
					$label       = __('Attached, Received Elsewhere', 'stream');
					$state_class = 'deviceRecovering';
					$title       = __('The Device is polled by %s, and its sender reports to %s.  Its data is stored all the same, but if %s cannot reach the main server, the data is lost until it can.  Point the sender at the Device\'s own Data Collector to avoid that.', $h['device_poller_name'], $h['poller_name'], $h['poller_name'], 'stream');
				} else {
					$label       = __('Attached', 'stream');
					$state_class = '';
					$title       = __('The sender\'s data is stored on this polled Device.', 'stream');
				}

				form_selectable_cell(html_escape($h['device_poller_name'] ?? ''), $id);
				form_selectable_cell(stream_status_pill($label, $state_class != '' ? $state_class : 'deviceUp', $title), $id, '', 'center');
			} else {
				$state = $h['collector_state'] != '' ? $h['collector_state'] : 'ok';
				$label = $collector_states[$state][0] ?? $state;
				$state_class = stream_collector_escalated($state) ? 'deviceDown' : ($state != 'ok' ? 'deviceRecovering' : '');
				$title = $h['collector_detail'];

				// A disabled Device's values are discarded; show whether its sender still reports
				if ($h['device_disabled'] == 'on') {
					$state_class = 'deviceDisabled';

					if ($h['discarded_age'] !== null && (int) $h['discarded_age'] <= $default_timeout) {
						$label = __('Disabled, Still Receiving', 'stream');
						$title = __('%s values discarded, the last %s ago', number_format_i18n($h['discarded']), stream_collector_duration((int) $h['discarded_age']), 'stream');
					} else {
						$label = __('Disabled', 'stream');
						$title = $h['discarded'] !== null ? __('%s values discarded, the last %s ago', number_format_i18n($h['discarded']), stream_collector_duration((int) $h['discarded_age']), 'stream') : '';
					}
				}

				form_selectable_cell(html_escape($h['device_poller_name'] ?? ''), $id);
				form_selectable_cell(stream_status_pill($label, $state_class != '' ? $state_class : 'deviceUp', $title), $id, '', 'center');
			}
			form_selectable_cell($h['host_id'], $id);
			// Tags and class names are named by the sender, so they are escaped
			form_selectable_ecell($h['host_tags'], $id);
			form_selectable_cell($h['records'], $id, '', 'right');
			form_selectable_cell($h['classes'], $id, '', 'right');
			if ($h['no_template'] > 0 || $h['ignored'] > 0) {
				$base  = 'stream_metrics.php?header=false&host=' . urlencode($h['host']) . '&receiver=-1&class=-1&filter=&template=';
				$parts = array();

				if ($h['no_template'] > 0) {
					$parts[] = "<a class='linkEditMain' href='" . html_escape($base . 'no_template') . "' title='" . __esc('Metrics no Graph Template uses', 'stream') . "'>" . __('%d No Template', $h['no_template'], 'stream') . '</a>';
				}

				if ($h['ignored'] > 0) {
					$parts[] = "<a class='linkEditMain' href='" . html_escape($base . 'ignored') . "' title='" . __esc('Metrics ignored on Data Streams > All Metrics', 'stream') . "'>" . __('%d Ignored', $h['ignored'], 'stream') . '</a>';
				}

				form_selectable_cell($h['metrics'] . ' (' . implode(', ', $parts) . ')', $id, '', 'right');
			} else {
				form_selectable_cell($h['metrics'], $id, '', 'right');
			}
			form_selectable_ecell($h['class_names'], $id, '', 'white-space:pre-wrap;text-align:right');
			form_selectable_cell($h['last_observed'], $id, '', 'right');

			$url = 'stream_devices.php?sender=' . urlencode($h['host']);

			if ($h['link_source'] != '' && $h['link_source'] != 'ambiguous' && $h['link_source'] != 'detached' && $h['host_id'] > 0) {
				$links = "<a class='pic' href='" . html_escape($url . '&action=unlink') . "' title='" . __esc('Detach from its Device', 'stream') . "'><i class='fa fa-unlink'></i></a>";
			} else {
				$links = "<a class='pic' href='" . html_escape($url . '&action=link') . "' title='" . __esc('Link to an existing Device', 'stream') . "'><i class='fa fa-link'></i></a>";
			}

			form_selectable_cell($links, $id, '', 'right');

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

