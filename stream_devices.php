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
	case 'purge_sender':
		// Purging deletes data, so it takes a POST, which Cacti's CSRF protection covers; the dialog waits for the
		// answer before it reloads the page, so the counts it shows are those after the purge
		header('Content-Type: application/json');

		if (!stream_request_is_post()) {
			print json_encode(array('done' => false));

			exit;
		}

		if (get_request_var('action') == 'purge') {
			stream_metrics_purge();
		} else {
			stream_sender_purge_request();
		}

		print json_encode(array('done' => true));

		exit;
	case 'purge_prompt':
		header('Content-Type: application/json');

		print json_encode(stream_purge_prompt());

		exit;
	case 'ajax_hosts':
		stream_ajax_devices('h.availability_method != ' . AVAIL_STREAM, false);

		break;
	case 'ajax_senders':
		stream_ajax_senders('stream_hosts');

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
	case 'details':
		stream_device_details_json();

		break;
	case 'edit':
		top_header();

		stream_status_styles();

		stream_device_edit();

		bottom_footer();

		break;
	case 'actions':
		// Enabling and Disabling classes changes what is collected, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			stream_device_class_actions();
		} else {
			header('Location: stream_devices.php?header=false');
		}

		break;
	case 'manage':
		stream_device_manage();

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

	raise_message('purge', __('Purged %s Stream Metric records that have not been received for longer than %s.', number_format_i18n((int) $rows), stream_metrics_retention_label(), 'stream'), MESSAGE_LEVEL_INFO);
}

/**
 * The sender a purge request names, when the user may see its Device.
 *
 * @return array provider_id, host and host_id, or empty.
 */
function stream_purge_sender(): array {
	$provider_id = (int) get_filter_request_var('provider_id');
	$host        = (string) get_nfilter_request_var('sender');

	if ($provider_id <= 0 || $host === '') {
		return array();
	}

	$sender = db_fetch_row_prepared('SELECT provider_id, host, host_id
		FROM stream_hosts
		WHERE provider_id = ?
		AND host = ?',
		array($provider_id, $host));

	if (!cacti_sizeof($sender) || ((int) $sender['host_id'] > 0 && function_exists('is_device_allowed') && !is_device_allowed((int) $sender['host_id']))) {
		return array();
	}

	return $sender;
}

/**
 * Deletes the latest values of the metrics a sender stopped sending, after
 * the confirmation stream_purge_prompt() gives.
 *
 * @return void
 */
function stream_sender_purge_request(): void {
	$sender = stream_purge_sender();

	if (!cacti_sizeof($sender)) {
		raise_message('purge', __('That sender cannot be purged.', 'stream'), MESSAGE_LEVEL_ERROR);

		return;
	}

	$rows = stream_sender_purge((int) $sender['provider_id'], (string) $sender['host']);

	raise_message('purge', __('Purged %s Stream Metric records that %s stopped sending.', number_format_i18n($rows), $sender['host'], 'stream'), MESSAGE_LEVEL_INFO);
}

/**
 * What the Purge dialog says before anything is deleted: for the Purge
 * button, every sender's latest values older than Keep Latest Metric
 * Values; for a sender's Purge icon, the latest values of the metrics it
 * stopped sending.
 *
 * @return array title, message, count and the button labels.
 */
function stream_purge_prompt(): array {
	$prompt = array(
		'title'   => __('Purge Stream Metric Records', 'stream'),
		'purge'   => __('Purge', 'stream'),
		'cancel'  => __('Cancel', 'stream'),
		'close'   => __('Close', 'stream'),
		'working' => __('Purging.  This can take a little while for a sender with many records; the page reloads when it is done.', 'stream'),
	);

	$kept = __('Graphs, Data Sources and RRD files are not changed, and a metric that arrives again is listed again.  Orphaned Data Sources stay until you remove them on Data Streams > Data Sources.', 'stream');

	if (get_nfilter_request_var('sender') == '') {
		$count = stream_metrics_last_purge_count();

		$prompt['count']   = $count;
		$prompt['message'] = $count > 0
			? __('Purge deletes the latest values of every sender\'s metrics that have not arrived for longer than Keep Latest Metric Values (%s): %s records.  They are removed from Data Streams > Device Metrics and from the Records counts.  The Stream poller does this every minute as well; Purge does it now.', stream_metrics_retention_label(), number_format_i18n($count), 'stream') . '  ' . $kept
			: __('No Stream Metric records are older than Keep Latest Metric Values (%s), so there is nothing to purge.  The Stream poller purges them every minute.  To delete the records of metrics one sender stopped sending, use the Purge icon in its row.', stream_metrics_retention_label(), 'stream');

		return $prompt;
	}

	$sender = stream_purge_sender();

	if (!cacti_sizeof($sender)) {
		$prompt['count']   = 0;
		$prompt['message'] = __('That sender cannot be purged.', 'stream');

		return $prompt;
	}

	$provider_id = (int) $sender['provider_id'];
	$host        = (string) $sender['host'];
	$count       = stream_sender_stale_count($provider_id, $host);
	$seconds     = stream_sender_stale_timeout($provider_id, $host);
	$timeout     = stream_timeout_options()[$seconds] ?? __('%s Seconds', number_format_i18n($seconds), 'stream');

	$prompt['title']   = __('Purge %s', $host, 'stream');
	$prompt['count']   = $count;
	$prompt['message'] = $count > 0
		? __('Purge deletes, now, the %s latest values of %s whose metrics have not arrived for longer than %s, its Device\'s Stream Device Down Timeout, such as those of classes it stopped sending.  Otherwise Keep Latest Metric Values (%s) purges them later.  They are removed from Data Streams > Device Metrics, and its Records count drops at once.', number_format_i18n($count), $host, $timeout, stream_metrics_retention_label(), 'stream') . '  ' . $kept
		: __('Every metric of %s arrived within %s, so there is nothing to purge.', $host, $timeout, 'stream');

	return $prompt;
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

	if (!stream_link_sender_allowed($sender)) {
		html_start_box(__('Stream Devices', 'stream'), '100%', '', '3', 'center', '');
		print "<tr><td><em>" . __('You do not have access to this Device.', 'stream') . '</em></td></tr>';
		html_end_box();

		return;
	}

	$link = stream_attach_link_row($sender);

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
 * Tells whether the user may see the Devices a sender is stored on or linked
 * to, which linking or detaching it changes.
 *
 * @param string $sender The sender's name.
 *
 * @return bool True when none of them is hidden from the user.
 */
function stream_link_sender_allowed(string $sender): bool {
	$devices = db_fetch_assoc_prepared('SELECT id
		FROM host
		WHERE deleted = ""
		AND (id IN (SELECT host_id FROM stream_hosts WHERE host = ?)
		OR id IN (SELECT host_id FROM stream_host_links WHERE host = ?))',
		array($sender, substr($sender, 0, 64))) ?: array();

	return cacti_sizeof(stream_allowed_hosts(array_column($devices, 'id'))) == cacti_sizeof($devices);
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

	if (!stream_link_sender_allowed($sender)) {
		raise_message('stream_link', __('You do not have access to this Device.', 'stream'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (get_nfilter_request_var('link_action') == 'unlink') {
		stream_attach_unlink($sender);

		raise_message('stream_unlinked', stream_message_text(__('Sender %s detached.', $sender, 'stream')), MESSAGE_LEVEL_INFO);

		return;
	}

	$host_id = (int) get_filter_request_var('host_id');

	if ($host_id <= 0 || !stream_device_is_polled($host_id) || db_fetch_cell_prepared('SELECT deleted FROM host WHERE id = ?', array($host_id)) == 'on') {
		raise_message('stream_link', __('Choose a Device that is not a Stream Device.', 'stream'), MESSAGE_LEVEL_ERROR);

		return;
	}

	if (!stream_device_allowed($host_id)) {
		raise_message('stream_link', __('You do not have access to this Device.', 'stream'), MESSAGE_LEVEL_ERROR);

		return;
	}

	stream_attach_link($sender, $host_id, 'manual');

	raise_message('stream_linked', stream_message_text(__('Sender %s linked.  Its Device gets the sender\'s data queries with its next data.', $sender, 'stream')), MESSAGE_LEVEL_INFO);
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
			'options' => array('options' => array('regexp' => '/^(all|attention|down|moving|disabled|attached|gone)$/')),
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
						<?php
						stream_device_filter('host', 'ajax_senders', (string) get_request_var('host'), (string) get_request_var('host'), function () {
							return array_column(db_fetch_assoc('SELECT DISTINCT host FROM stream_hosts ORDER BY host') ?: [], 'host', 'host');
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
							// The class summary lists them without reading every latest value
							$classes = db_fetch_assoc('SELECT DISTINCT class FROM stream_class_summary ORDER BY class');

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
								'down'      => __('Device Down', 'stream'),
								'moving'    => __('Moving', 'stream'),
								'disabled'  => __('Disabled, Still Receiving', 'stream'),
								'attached'  => __('Attached to Polled Devices', 'stream'),
								'gone'      => __('Sender Gone, Data Sources Left', 'stream'),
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
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go', 'stream');?>' title='<?php print __esc('Set/Refresh Filters', 'stream');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear', 'stream');?>' title='<?php print __esc('Clear Filters', 'stream');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='purge' value='<?php print __esc('Purge', 'stream');?>' title='<?php print __esc('Purge the records of metrics that stopped arriving longer ago than Keep Latest Metric Values', 'stream');?>'>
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

			// Says what Purge deletes, and how much, before anything is deleted
			function purgeDevices(sender, provider) {
				$.getJSON('stream_devices.php', {
					action: 'purge_prompt',
					sender: sender || '',
					provider_id: provider || 0
				}).done(function(prompt) {
					// Cancel first, then Purge at the right
					var buttons = [{
						text: prompt.count > 0 ? prompt.cancel : prompt.close,
						click: function() {
							$(this).dialog('close');
						}
					}];

					if (prompt.count > 0) {
						buttons.push({
							text: prompt.purge,
							click: function() {
								var dialog = $(this);

								// The dialog stays, busy, until the purge is done, then the page reloads with the new counts
								dialog.parent().find('.ui-dialog-buttonpane button').button('disable');
								dialog.find('p').text(prompt.working);

								$.ajax({
									url: 'stream_devices.php',
									type: 'POST',
									dataType: 'json',
									timeout: 0,
									data: {
										action: sender ? 'purge_sender' : 'purge',
										sender: sender || '',
										provider_id: provider || 0,
										__csrf_magic: csrfMagicToken
									}
								}).always(function() {
									dialog.dialog('close');
									loadIt('stream_devices.php?header=false');
								});
							}
						});
					}

					$('<div></div>').append($('<p></p>').text(prompt.message)).dialog({
						title: prompt.title,
						modal: false,
						resizable: false,
						width: Math.min(560, $(window).width() - 40),
						buttons: buttons,
						close: function() {
							$(this).dialog('destroy').remove();
						}
					});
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
				$('#host, #receiver, #rows, #class, #collector').change(function() {
					applyFilter();
				});

				$('#purge').click(function() {
					purgeDevices();
				});

				$('#main').off('click.streamPurge').on('click.streamPurge', '.streamPurgeSender', function(event) {
					event.preventDefault();
					event.stopPropagation();
					purgeDevices($(this).attr('data-sender'), $(this).attr('data-provider'));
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

	$gone       = get_request_var('collector') == 'gone';
	$gone_total = stream_devices_gone_count();

	// Devices whose senders stopped long enough ago to be pruned are not senders any more, but still have data sources to clean up
	if ($gone_total > 0 && !$gone) {
		print "<tr class='even'><td><div class='streamGoneNotice'><i class='fa fa-exclamation-triangle'></i> " .
			__('%s Devices still have Stream Data Sources, but no sender has reported for them in a week.', number_format_i18n($gone_total), 'stream') .
			" <a class='linkEditMain' href='" . html_escape('stream_devices.php?header=false&reset=true&collector=gone') . "'>" . __('Show them', 'stream') . '</a></div></td></tr>';
	}

	html_end_box();

	$default   = (int) read_config_option('stream_down_timeout');
	$default   = $default > 0 ? $default : 300;
	$ds_counts = stream_devices_state_counts_sql($default);

	if ($gone) {
		stream_devices_gone($ds_counts, (int) $rows);

		return;
	}

	/* form the 'where' clause for our main sql query */
	$sql_where  = '';
	$sql_params = array();
	if (get_request_var('filter') != '') {
		$sql_where    = 'WHERE (sh.host LIKE ? OR sh.class_names LIKE ? OR h.description LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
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

	// The stored class list can be cut short, so the class is looked for in the latest values
	if (get_request_var('class') != '-1' && get_request_var('class') != '') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' EXISTS (SELECT 1
			FROM stream_metrics_last AS smc
			WHERE smc.provider_id = sh.provider_id
			AND smc.host = sh.host
			AND smc.class = ?)';
		$sql_params[] = get_request_var('class');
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
	} elseif (get_request_var('collector') == 'down') {
		$sql_where .= ($sql_where != '' ? ' AND ':'WHERE ') . ' h.status = ' . HOST_DOWN . ' AND h.disabled != "on"';
	}

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*)
		FROM stream_hosts AS sh
		LEFT JOIN stream_receivers AS sr
		ON sr.id = sh.receiver_id
		LEFT JOIN host AS h
		ON h.id = sh.host_id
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
		IFNULL(l.source, '') AS link_source, IFNULL(l.detail, '') AS link_detail, IFNULL(nt.no_template, 0) AS no_template, IFNULL(nt.ignored, 0) AS ignored,
		IFNULL(h.description, '') AS description, IFNULL(h.status, 0) AS device_status, IFNULL(dsc.ds_active, 0) AS ds_active, IFNULL(dsc.ds_silent, 0) AS ds_silent, IFNULL(dsc.ds_orphaned, 0) AS ds_orphaned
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
		LEFT JOIN ($ds_counts) AS dsc
		ON dsc.host_id = sh.host_id
		AND sh.host_id > 0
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
			'tip'     => __('The hostname of this Device.  Click it for the sender\'s Device Metrics, or anywhere else on the row for its details.', 'stream')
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
			'tip'     => __('The latest values kept for the sender, one per metric and instance.  Those of metrics that stopped arriving are kept, and shown on Device Metrics, until Keep Latest Metric Values (%s) purges them.', stream_metrics_retention_label(), 'stream')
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
		'ds_active' => array(
			'display' => __('Active', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The Device\'s Stream data sources that are receiving values.', 'stream')
		),
		'ds_silent' => array(
			'display' => __('Silent', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The Device\'s Stream data sources that receive no values because its sender stopped reporting, or that are down with their Device.', 'stream')
		),
		'ds_orphaned' => array(
			'display' => __('Orphaned', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The Device\'s Stream data sources that receive no values while its sender still reports, as when the sender stopped sending their class or instance.  Remove them on Data Streams > Data Sources.', 'stream')
		),
		'last_observed' => array(
			'display' => __('Last Observed', 'stream'),
			'align'   => 'right',
			'sort'    => 'DESC',
			'tip'     => __('The last time this Stream Provider inserted records into Cacti.', 'stream')
		),
		'nosort' => array(
			'display' => __('Actions', 'stream'),
			'align'   => 'right',
			'tip'     => __('Manage the Device\'s classes and parts, or link the sender to an existing Device, such as an SNMP polled router that also streams telemetry, or detach it.', 'stream')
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

			$h['host_tags'] = implode(', ', array_values((array) json_decode((string) $h['host_tags'], true)));

			if ($h['host_id'] == 0) {
				$class = 'deviceRecovering';
				$tip   = __('Device is not already in Cacti', 'stream');
			} else {
				$class = 'deviceUp';
				$tip   = __('Device is already in Cacti', 'stream');
			}

			form_selectable_cell(stream_device_host_cell($h), $id, '', $class, $tip);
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
			form_selectable_cell(number_format_i18n((int) $h['records']), $id, '', 'right');
			form_selectable_cell(number_format_i18n((int) $h['classes']), $id, '', 'right');
			if ($h['no_template'] > 0 || $h['ignored'] > 0) {
				$base  = 'stream_metrics.php?header=false&reset=true&host=' . urlencode($h['host']) . '&receiver=-1&class=-1&filter=&template=';
				$parts = array();

				if ($h['no_template'] > 0) {
					$parts[] = "<a class='linkEditMain' href='" . html_escape($base . 'no_template') . "' title='" . __esc('Metrics no Graph Template uses', 'stream') . "'>" . __('%s No Template', number_format_i18n((int) $h['no_template']), 'stream') . '</a>';
				}

				if ($h['ignored'] > 0) {
					$parts[] = "<a class='linkEditMain' href='" . html_escape($base . 'ignored') . "' title='" . __esc('Metrics ignored on Data Streams > All Metrics', 'stream') . "'>" . __('%s Ignored', number_format_i18n((int) $h['ignored']), 'stream') . '</a>';
				}

				form_selectable_cell(number_format_i18n((int) $h['metrics']) . ' (' . implode(', ', $parts) . ')', $id, '', 'right');
			} else {
				form_selectable_cell(number_format_i18n((int) $h['metrics']), $id, '', 'right');
			}
			form_selectable_cell(stream_device_state_link($h, 'receiving', (int) $h['ds_active']), $id, '', 'right');
			form_selectable_cell(stream_device_state_link($h, 'silent', (int) $h['ds_silent']), $id, '', 'right');
			form_selectable_cell(stream_device_state_link($h, 'orphaned', (int) $h['ds_orphaned']), $id, '', 'right');
			form_selectable_cell($h['last_observed'], $id, '', 'right');

			$url = 'stream_devices.php?sender=' . urlencode($h['host']);

			if ($h['link_source'] != '' && $h['link_source'] != 'ambiguous' && $h['link_source'] != 'detached' && $h['host_id'] > 0) {
				$links = "<a class='pic' href='" . html_escape($url . '&action=unlink') . "' title='" . __esc('Detach from its Device', 'stream') . "'><i class='fa fa-unlink'></i></a>";
			} else {
				$links = "<a class='pic' href='" . html_escape($url . '&action=link') . "' title='" . __esc('Link to an existing Device', 'stream') . "'><i class='fa fa-link'></i></a>";
			}

			if ($h['host_id'] > 0) {
				$links = "<a class='pic' href='" . html_escape('stream_devices.php?action=edit&host_id=' . (int) $h['host_id']) . "' title='" . __esc('Manage the Device\'s classes and parts', 'stream') . "'><i class='fa fa-cog'></i></a> " . $links;
			}

			// Asks first, in a dialog, how many of the sender's latest values it deletes
			$links .= " <a class='pic streamPurgeSender' href='#' role='button' data-sender='" . html_escape((string) $h['host']) . "' data-provider='" . (int) $h['provider_id'] . "' title='" . __esc('Purge the records of metrics this sender stopped sending', 'stream') . "'><i class='fa fa-eraser'></i></a>";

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

	stream_device_flyout();
}

/**
 * The hostname cell of a Devices row: a link to the sender's Device Metrics,
 * the Device's description, and the keys the details flyout loads it by.
 *
 * @param array $h The row: host, provider_id, host_id and description.
 *
 * @return string The cell HTML.
 */
function stream_device_host_cell(array $h): string {
	$open = array('sender' => (string) $h['host'], 'provider_id' => (int) $h['provider_id'], 'host_id' => (int) $h['host_id']);
	$url  = 'stream_metrics.php?header=false&reset=true&host=' . urlencode((string) $h['host']) . '&receiver=-1&class=-1&field=-1&provider=-1&template=all&filter=';
	$desc = (string) ($h['description'] ?? '');

	return "<a class='linkEditMain streamDeviceLink' href='" . html_escape($url) . "' title='" . __esc('View the sender\'s Device Metrics', 'stream') . "'>" . filter_value((string) $h['host'], get_request_var('filter')) . '</a>'
		. ($desc != '' && $desc != $h['host'] ? " <span class='streamDeviceDesc'>(" . html_escape($desc) . ')</span>' : '')
		. "<span class='streamDeviceOpen' hidden data-device='" . html_escape((string) json_encode($open)) . "'></span>";
}

/**
 * A count of a Device's data sources in a state, linked to Data Streams >
 * Data Sources showing them.  A Stream Device whose sender stopped is down,
 * so its silent data sources are listed there as Device Down.
 *
 * @param array  $h     The row: host_id and device_status.
 * @param string $state 'receiving', 'silent' or 'orphaned'.
 * @param int    $count The count.
 *
 * @return string The cell HTML.
 */
function stream_device_state_link(array $h, string $state, int $count): string {
	if ($count <= 0 || (int) $h['host_id'] <= 0) {
		return number_format_i18n(max(0, $count));
	}

	$filter = $state == 'silent' && (int) ($h['device_status'] ?? 0) == HOST_DOWN ? 'device_down' : $state;
	$url    = 'stream_data_sources.php?header=false&reset=true&host_id=' . (int) $h['host_id'] . '&state=' . $filter . '&age=any&filter=';

	return "<a class='linkEditMain" . ($state != 'receiving' ? ' streamStaleCount' : '') . "' href='" . html_escape($url) . "'>" . number_format_i18n($count) . '</a>';
}

/**
 * The SQL of each Device's Stream data sources by state: ds_active,
 * ds_silent (silent, or down with a Stream Device whose sender stopped) and
 * ds_orphaned.
 *
 * @param int $default The Stream Device Down Timeout setting, in seconds.
 *
 * @return string The SQL, grouped by host_id.
 */
function stream_devices_state_counts_sql(int $default): string {
	return "SELECT st.host_id,
			SUM(st.state = 'receiving') AS ds_active,
			SUM(st.state IN ('silent', 'device_down')) AS ds_silent,
			SUM(st.state = 'orphaned') AS ds_orphaned,
			COUNT(*) AS ds_total
		FROM (
			SELECT dl.host_id, " . stream_data_source_state_sql($default) . " AS state
			FROM data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			INNER JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN stream_data_source_status AS s
			ON s.local_data_id = dl.id
			WHERE dtd.data_input_id IN (" . stream_data_source_inputs() . ')
		) AS st
		GROUP BY st.host_id';
}

/**
 * The FROM and WHERE of the Devices that have Stream data sources but no
 * sender that reports, as senders silent for a week are pruned.
 *
 * @return string The SQL.
 */
function stream_devices_gone_sql(): string {
	return 'FROM host AS h
		INNER JOIN data_local AS dl
		ON dl.host_id = h.id
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		LEFT JOIN stream_data_source_status AS s
		ON s.local_data_id = dl.id
		LEFT JOIN poller AS p
		ON p.id = h.poller_id
		WHERE dtd.data_input_id IN (' . stream_data_source_inputs() . ')
		AND h.deleted = ""
		AND NOT EXISTS (SELECT 1
			FROM stream_hosts AS sx
			WHERE sx.host_id = h.id)';
}

/**
 * The number of Devices with Stream data sources but no sender.
 *
 * @return int The number.
 */
function stream_devices_gone_count(): int {
	return (int) db_fetch_cell('SELECT COUNT(DISTINCT h.id) ' . stream_devices_gone_sql());
}

/**
 * Lists the Devices that have Stream data sources but no sender that
 * reports, so their data sources can be found and removed.
 *
 * @param string $ds_counts The SQL of stream_devices_state_counts_sql().
 * @param int    $rows      Rows per page.
 *
 * @return void
 */
function stream_devices_gone(string $ds_counts, int $rows): void {
	global $config;

	$sql_where  = '';
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where    = ' AND (h.hostname LIKE ? OR h.description LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	$total_rows = (int) db_fetch_cell_prepared('SELECT COUNT(DISTINCT h.id) ' . stream_devices_gone_sql() . $sql_where, $sql_params);

	$display_text = array(
		'host'               => array('display' => __('Device (hostname)', 'stream'), 'align' => 'left', 'sort' => 'ASC', 'tip' => __('Click the hostname for the Device\'s Stream data sources, or anywhere else on the row for its details.', 'stream')),
		'description'        => array('display' => __('Description', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'availability'       => array('display' => __('Type', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'device_poller_name' => array('display' => __('Data Collector', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'host_id'            => array('display' => __('ID', 'stream'), 'align' => 'left', 'sort' => 'DESC'),
		'ds_total'           => array('display' => __('Data Sources', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'ds_active'          => array('display' => __('Active', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'ds_silent'          => array('display' => __('Silent', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'ds_orphaned'        => array('display' => __('Orphaned', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'last_observed'      => array('display' => __('Last Received', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'nosort'             => array('display' => __('Actions', 'stream'), 'align' => 'right'),
	);

	$sort = get_request_var('sort_column');
	$sort = isset($display_text[$sort]) && $sort != 'nosort' ? $sort : 'host';
	$dir  = get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC';
	$page = max(1, (int) get_request_var('page'));

	$devices = db_fetch_assoc_prepared('SELECT g.*, IFNULL(dsc.ds_active, 0) AS ds_active, IFNULL(dsc.ds_silent, 0) AS ds_silent, IFNULL(dsc.ds_orphaned, 0) AS ds_orphaned
		FROM (
			SELECT h.id AS host_id, h.hostname AS host, h.description, h.status AS device_status, p.name AS device_poller_name,
				IF(h.availability_method = ' . AVAIL_STREAM . ', 0, 1) AS availability, COUNT(*) AS ds_total, MAX(s.last_received) AS last_observed
			' . stream_devices_gone_sql() . $sql_where . '
			GROUP BY h.id, h.hostname, h.description, h.status, p.name, h.availability_method
		) AS g
		LEFT JOIN (' . $ds_counts . ') AS dsc
		ON dsc.host_id = g.host_id
		ORDER BY ' . $sort . ' ' . $dir . ', g.host
		LIMIT ' . ($rows * ($page - 1)) . ', ' . $rows,
		$sql_params) ?: array();

	$colspan = cacti_sizeof($display_text);
	$nav     = html_nav_bar('stream_devices.php?collector=gone&filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, $colspan, __('Devices', 'stream'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$id = 0;

	foreach ($devices as $d) {
		form_alternate_row('line' . $id, false);

		$open = array('sender' => '', 'provider_id' => 0, 'host_id' => (int) $d['host_id']);
		$url  = 'stream_data_sources.php?header=false&reset=true&host_id=' . (int) $d['host_id'] . '&state=all&age=any&filter=';

		form_selectable_cell("<a class='linkEditMain' href='" . html_escape($url) . "' title='" . __esc('View the Device\'s Stream Data Sources', 'stream') . "'>" . filter_value((string) $d['host'], get_request_var('filter')) . '</a>'
			. "<span class='streamDeviceOpen' hidden data-device='" . html_escape((string) json_encode($open)) . "'></span>", $id, '', 'deviceRecovering', __('No sender has reported for this Device in a week', 'stream'));
		form_selectable_cell(filter_value((string) $d['description'], get_request_var('filter')), $id);
		form_selectable_cell($d['availability'] ? __('Polled Device with Stream Data', 'stream') : __('Stream Device', 'stream'), $id);
		form_selectable_cell(html_escape((string) $d['device_poller_name']), $id);
		form_selectable_cell((int) $d['host_id'], $id);
		form_selectable_cell(number_format_i18n((int) $d['ds_total']), $id, '', 'right');
		form_selectable_cell(stream_device_state_link($d, 'receiving', (int) $d['ds_active']), $id, '', 'right');
		form_selectable_cell(stream_device_state_link($d, 'silent', (int) $d['ds_silent']), $id, '', 'right');
		form_selectable_cell(stream_device_state_link($d, 'orphaned', (int) $d['ds_orphaned']), $id, '', 'right');
		form_selectable_cell($d['last_observed'] !== null ? html_escape((string) $d['last_observed']) : __('Never', 'stream'), $id, '', 'right');
		form_selectable_cell("<a class='pic' href='" . html_escape('stream_devices.php?action=edit&host_id=' . (int) $d['host_id']) . "' title='" . __esc('Manage the Device\'s classes and parts', 'stream') . "'><i class='fa fa-cog'></i></a>", $id, '', 'right');
		form_end_row();

		$id++;
	}

	if (!cacti_sizeof($devices)) {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Devices with Stream Data Sources lack a sender', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($devices)) {
		print $nav;
	}

	stream_device_flyout();
}

/**
 * The details flyout of the Devices page, modelled on Syslog's message
 * details: a panel at the right edge that a click on a row fills from
 * stream_devices.php?action=details.
 *
 * @return void
 */
function stream_device_flyout(): void {
	global $config;

	$js = $config['base_path'] . '/plugins/stream/js/stream_devices.js';

	?>
	<aside id='stream_device_details' class='streamFlyout' hidden role='dialog' aria-modal='false' aria-labelledby='stream_details_title' tabindex='-1' data-loading='<?php print __esc('Loading the Device details…', 'stream');?>' data-error='<?php print __esc('The Device details could not be loaded.', 'stream');?>'>
		<header class='streamFlyoutHead'><i class='fa fa-server' aria-hidden='true'></i><div class='streamFlyoutTitle'><h3 id='stream_details_title'><?php print __esc('Device details', 'stream');?></h3><span id='stream_details_subtitle'></span></div><button type='button' id='stream_details_close' aria-label='<?php print __esc('Close the Device details', 'stream');?>'>×</button></header>
		<div id='stream_details_body' aria-live='polite'></div>
	</aside>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce();?> src='<?php print html_escape($config['url_path'] . 'plugins/stream/js/stream_devices.js?v=' . (file_exists($js) ? filemtime($js) : 0));?>'></script>
	<script type='text/javascript' <?php print plugin_stream_csp_nonce();?>>initStreamDeviceDetails();</script>
	<?php
}

/**
 * The URL of Data Streams > Data Sources for a Device's data sources in a state.
 *
 * @param int    $host_id The Device.
 * @param string $state   The state, or 'all'.
 *
 * @return string The URL.
 */
function stream_device_ds_url(int $host_id, string $state): string {
	return 'stream_data_sources.php?header=false&reset=true&host_id=' . $host_id . '&state=' . $state . '&age=any&filter=';
}

/**
 * Answers the details flyout: what a sender and its Device report and hold,
 * as JSON sections the flyout renders as text.  Sender names, classes and
 * tags come from senders, so the flyout never inserts them as HTML.
 *
 * @return void
 */
function stream_device_details_json(): void {
	global $config;

	$sender      = (string) get_nfilter_request_var('sender');
	$provider_id = (int) get_filter_request_var('provider_id');
	$host_id     = (int) get_filter_request_var('host_id');
	$sh          = array();

	header('Content-Type: application/json; charset=utf-8');

	if ($sender != '') {
		$sh = db_fetch_row_prepared('SELECT sh.*, sr.name AS receiver_name, sp.provider, p.name AS poller_name,
			TIMESTAMPDIFF(SECOND, sh.last_received, NOW()) AS received_age
			FROM stream_hosts AS sh
			LEFT JOIN stream_receivers AS sr
			ON sr.id = sh.receiver_id
			LEFT JOIN stream_providers AS sp
			ON sp.id = sh.provider_id
			LEFT JOIN poller AS p
			ON p.id = sh.poller_id
			WHERE sh.host = ?
			AND sh.provider_id = ?',
			array($sender, $provider_id)) ?: array();

		if (cacti_sizeof($sh)) {
			$host_id = (int) $sh['host_id'];
		}
	}

	if ($host_id > 0 && function_exists('is_device_allowed') && !is_device_allowed($host_id)) {
		print json_encode(array('error' => __('You do not have access to this Device.', 'stream')));

		return;
	}

	$device = $host_id > 0 ? db_fetch_row_prepared('SELECT h.id, h.description, h.hostname, h.availability_method, h.status, h.disabled,
		ht.name AS template, p.name AS poller_name
		FROM host AS h
		LEFT JOIN host_template AS ht
		ON ht.id = h.host_template_id
		LEFT JOIN poller AS p
		ON p.id = h.poller_id
		WHERE h.id = ?
		AND h.deleted = ""',
		array($host_id)) : array();

	$device = is_array($device) ? $device : array();

	if (!cacti_sizeof($sh) && !cacti_sizeof($device)) {
		print json_encode(array('error' => __('The sender or Device no longer exists.', 'stream')));

		return;
	}

	$statuses = array(HOST_UNKNOWN => __('Unknown', 'stream'), HOST_DOWN => __('Down', 'stream'), HOST_RECOVERING => __('Recovering', 'stream'), HOST_UP => __('Up', 'stream'));
	$general  = array();

	if (cacti_sizeof($sh)) {
		$general[] = array(__('Sender', 'stream'), (string) $sh['host']);
		$general[] = array(__('Provider', 'stream'), (string) $sh['provider']);
		$general[] = array(__('Receiver', 'stream'), (string) $sh['receiver_name']);
		$general[] = array(__('Received By', 'stream'), (string) $sh['poller_name']);

		if ($sh['address'] != '') {
			$general[] = array(__('Address', 'stream'), (string) $sh['address']);
		}

		$general[] = array(__('Last Received', 'stream'), $sh['received_age'] !== null ? __('%s (%s ago)', $sh['last_received'], stream_collector_duration(max(0, (int) $sh['received_age'])), 'stream') : '');
	}

	if (cacti_sizeof($device)) {
		$general[] = array(__('Device', 'stream'), (string) $device['description']);
		$general[] = array(__('Hostname', 'stream'), (string) $device['hostname']);
		$general[] = array(__('Device ID', 'stream'), (string) $device['id']);
		$general[] = array(__('Device Template', 'stream'), (string) $device['template']);
		$general[] = array(__('Type', 'stream'), (int) $device['availability_method'] == AVAIL_STREAM ? __('Stream Device', 'stream') : __('Polled Device with Stream Data', 'stream'));
		$general[] = array(__('Data Collector', 'stream'), (string) $device['poller_name']);
		$general[] = array(__('Status', 'stream'), $device['disabled'] == 'on' ? __('Disabled', 'stream') : ($statuses[(int) $device['status']] ?? ''));
	} else {
		$general[] = array(__('Device', 'stream'), __('None yet', 'stream'));
	}

	$sections = array(array('title' => __('General', 'stream'), 'kind' => 'dl', 'items' => $general));

	if (cacti_sizeof($device)) {
		$default = (int) read_config_option('stream_down_timeout');
		$default = $default > 0 ? $default : 300;
		$counts  = array_rekey(db_fetch_assoc_prepared('SELECT ' . stream_data_source_state_sql($default) . ' AS state, COUNT(*) AS total
			FROM data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			INNER JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN stream_data_source_status AS s
			ON s.local_data_id = dl.id
			WHERE dl.host_id = ?
			AND dtd.data_input_id IN (' . stream_data_source_inputs() . ')
			GROUP BY 1',
			array($host_id)) ?: array(), 'state', 'total');

		$labels = array(
			'receiving'       => array(__('Receiving', 'stream'), 'up'),
			'orphaned'        => array(__('Orphaned', 'stream'), 'warn'),
			'silent'          => array(__('Silent', 'stream'), 'down'),
			'never'           => array(__('Never Received', 'stream'), 'warn'),
			'device_down'     => array(__('Device Down', 'stream'), 'down'),
			'device_disabled' => array(__('Device Disabled', 'stream'), 'none'),
		);
		$states = array();

		foreach ($labels as $state => $info) {
			if (!empty($counts[$state])) {
				$states[] = array('label' => $info[0], 'count' => number_format_i18n((int) $counts[$state]), 'severity' => $info[1], 'href' => stream_device_ds_url($host_id, $state));
			}
		}

		$parts = stream_device_parts($host_id);
		$note  = cacti_sizeof($parts) ? __('Stream: %s Graphs, %s Data Sources, %s Data Queries.', number_format_i18n(cacti_sizeof($parts['parts']['stream']['graphs'])), number_format_i18n(cacti_sizeof($parts['parts']['stream']['data_sources'])), number_format_i18n(cacti_sizeof($parts['parts']['stream']['queries'])), 'stream') : '';

		if (cacti_sizeof($parts) && !$parts['stream']) {
			$note .= ' ' . __('Polled: %s Graphs, %s Data Sources, %s Data Queries.', number_format_i18n(cacti_sizeof($parts['parts']['polled']['graphs'])), number_format_i18n(cacti_sizeof($parts['parts']['polled']['data_sources'])), number_format_i18n(cacti_sizeof($parts['parts']['polled']['queries'])), 'stream');
		}

		$sections[] = array('title' => __('Data Sources', 'stream'), 'kind' => 'states', 'items' => $states, 'empty' => __('The Device has no Stream Data Sources.', 'stream'), 'note' => trim($note));
	}

	$rows = array();
	$base = cacti_sizeof($sh) ? 'stream_metrics.php?header=false&reset=true&host=' . urlencode((string) $sh['host']) . '&receiver=-1&field=-1&provider=-1&template=all&filter=&class=' : '';

	if (cacti_sizeof($device)) {
		foreach (stream_device_class_rows($host_id) as $class => $info) {
			$state  = $info['enabled'] == 1 ? array(__('Enabled', 'stream'), 'up') : ($info['enabled'] == 0 ? array(__('Disabled', 'stream'), 'none') : array(__('Not Seen Yet', 'stream'), 'warn'));
			$rows[] = array(
				array('text' => (string) $class, 'href' => $base != '' && $info['metrics'] > 0 ? $base . urlencode((string) $class) : ''),
				array('text' => $state[0], 'badge' => $state[1]),
				number_format_i18n($info['metrics']),
				number_format_i18n($info['data_sources']),
				number_format_i18n($info['graphs']),
			);
		}
	} else {
		foreach (db_fetch_assoc_prepared('SELECT class, COUNT(*) AS metrics
			FROM stream_metrics_last
			WHERE host = ?
			AND provider_id = ?
			GROUP BY class
			ORDER BY class',
			array($sh['host'], $sh['provider_id'])) ?: array() as $row) {
			$rows[] = array(array('text' => (string) $row['class'], 'href' => $base . urlencode((string) $row['class'])), array('text' => __('No Device', 'stream'), 'badge' => 'none'), number_format_i18n((int) $row['metrics']), '0', '0');
		}
	}

	$sections[] = array(
		'title'   => __('Classes', 'stream'),
		'kind'    => 'table',
		'headers' => array(__('Class', 'stream'), __('State', 'stream'), __('Metrics', 'stream'), __('Data Sources', 'stream'), __('Graphs', 'stream')),
		'rows'    => $rows,
		'empty'   => __('No classes reported.', 'stream'),
	);

	$actions = array();

	if (cacti_sizeof($sh)) {
		$actions[] = array('label' => __('Device Metrics', 'stream'), 'href' => 'stream_metrics.php?header=false&reset=true&host=' . urlencode((string) $sh['host']) . '&receiver=-1&class=-1&field=-1&provider=-1&template=all&filter=');
	}

	if (cacti_sizeof($device)) {
		$actions[] = array('label' => __('Data Sources', 'stream'), 'href' => stream_device_ds_url($host_id, 'all'));

		if (!empty($counts['orphaned'])) {
			$actions[] = array('label' => __('Orphaned Data Sources', 'stream'), 'href' => stream_device_ds_url($host_id, 'orphaned'));
		}

		$actions[] = array('label' => __('Manage Classes and Parts', 'stream'), 'href' => 'stream_devices.php?header=false&action=edit&host_id=' . $host_id);
		$actions[] = array('label' => __('Edit Device', 'stream'), 'href' => $config['url_path'] . 'host.php?header=false&action=edit&id=' . $host_id);
	}

	$sections[] = array('title' => __('Actions', 'stream'), 'kind' => 'actions', 'items' => $actions);

	print json_encode(array(
		'title'    => cacti_sizeof($device) ? (string) $device['description'] : (string) $sh['host'],
		'subtitle' => implode(' · ', array_filter(array(cacti_sizeof($sh) ? (string) $sh['host'] : (string) ($device['hostname'] ?? ''), (string) ($sh['provider'] ?? ''), (string) ($sh['last_observed'] ?? '')))),
		'sections' => $sections,
	));
}

/**
 * Data Streams > Devices > Manage: a Device's classes, which it collects,
 * and the removal of its Stream part, its polled part or the whole Device.
 *
 * @return void
 */
function stream_device_edit(): void {
	global $config;

	$host_id = (int) get_filter_request_var('host_id');
	$parts   = stream_device_parts($host_id);

	if (!cacti_sizeof($parts) || !stream_device_allowed($host_id)) {
		html_start_box(__('Stream Device', 'stream'), '100%', '', '3', 'center', '');
		print "<tr><td><em>" . __('The Device no longer exists.', 'stream') . '</em></td></tr>';
		html_end_box();

		return;
	}

	$stream = $parts['parts']['stream'];
	$polled = $parts['parts']['polled'];
	$counts = function (array $part): string {
		return __('%s Graphs, %s Data Sources, %s Data Queries', number_format_i18n(cacti_sizeof($part['graphs'])), number_format_i18n(cacti_sizeof($part['data_sources'])), number_format_i18n(cacti_sizeof($part['queries'])), 'stream');
	};

	html_start_box(__esc('Stream Device [edit: %s]', $parts['description'], 'stream'), '100%', '', '3', 'center', '');

	$summary = array(
		__('Device', 'stream')      => "<a class='linkEditMain' href='" . html_escape($config['url_path'] . 'host.php?action=edit&id=' . $host_id) . "'>" . html_escape($parts['description']) . '</a> (' . html_escape($parts['hostname']) . ')',
		__('Type', 'stream')        => $parts['stream'] ? __('Stream Device', 'stream') : __('Polled Device with Stream Data', 'stream'),
		__('Senders', 'stream')     => cacti_sizeof($parts['senders']) ? html_escape(implode(', ', $parts['senders'])) : __('None reporting', 'stream'),
		__('Stream Part', 'stream') => $counts($stream) . " - <a class='linkEditMain' href='" . html_escape(stream_device_ds_url($host_id, 'all')) . "'>" . __('Data Sources', 'stream') . '</a>',
	);

	if (!$parts['stream']) {
		$summary[__('Polled Part', 'stream')] = $counts($polled);
	}

	foreach ($summary as $label => $value) {
		print "<tr class='even'><td style='width:15%;white-space:nowrap'><strong>" . html_escape($label) . "</strong></td><td>$value</td></tr>";
	}

	html_end_box();

	$classes = stream_device_class_rows($host_id);

	form_start('stream_devices.php', 'chk');

	html_start_box(__('Classes', 'stream'), '100%', '', '3', 'center', '');

	print "<tr class='even'><td colspan='8'>" . __('A class is a kind of metric a sender reports, such as cpu or mysql_perf_schema.  Enabled classes get their graphs and data sources with the next Stream poller cycle.  Disabling a class removes its graphs, data sources and the Stream Data Queries that only list it; its metrics still arrive and show on Data Streams > Device Metrics, but nothing is collected from them.  New classes take the state the Device Rule matching the Device\'s sender gives them, else the New Classes setting.', 'stream') . '</td></tr>';

	html_header_checkbox(array(
		array('display' => __('Class', 'stream'), 'align' => 'left'),
		array('display' => __('State', 'stream'), 'align' => 'left'),
		array('display' => __('Decided By', 'stream'), 'align' => 'left'),
		array('display' => __('Metrics', 'stream'), 'align' => 'right'),
		array('display' => __('Last Observed', 'stream'), 'align' => 'right'),
		array('display' => __('Data Sources', 'stream'), 'align' => 'right'),
		array('display' => __('Graphs', 'stream'), 'align' => 'right'),
	), false);

	$sources = array('discovered' => __('New Classes Setting', 'stream'), 'rule' => __('Device Rule', 'stream'), 'gnmi' => __('gNMI Gateway Device Subscription', 'stream'), 'global' => __('Data Streams > Classes', 'stream'), 'upgrade' => __('Upgrade', 'stream'), 'manual' => __('Administrator', 'stream'));

	foreach ($classes as $class => $info) {
		$id = bin2hex((string) $class);

		form_alternate_row('line' . $id, true);
		form_selectable_ecell((string) $class, $id);

		if ($info['enabled'] == 1) {
			form_selectable_cell(stream_status_pill(__('Enabled', 'stream'), 'deviceUp'), $id);
		} elseif ($info['enabled'] == 0) {
			form_selectable_cell(stream_status_pill(__('Disabled', 'stream'), 'deviceDisabled'), $id);
		} else {
			form_selectable_cell(stream_status_pill(__('Not Seen Yet', 'stream'), 'deviceRecovering', __('The Stream poller records the class with its next cycle.', 'stream')), $id);
		}

		form_selectable_cell(html_escape($sources[$info['source']] ?? ''), $id);
		form_selectable_cell(number_format_i18n($info['metrics']), $id, '', 'right');
		form_selectable_cell(html_escape((string) $info['last_observed']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['data_sources']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['graphs']), $id, '', 'right');
		form_checkbox_cell((string) $class, $id);
		form_end_row();
	}

	if (!cacti_sizeof($classes)) {
		print "<tr class='tableRow'><td colspan='8'><em>" . __('The Device\'s senders have reported no classes.', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	form_hidden_box('host_id', $host_id, '');

	draw_actions_dropdown(array(1 => __('Enable', 'stream'), 2 => __('Disable', 'stream')));

	form_end();

	$base    = 'stream_devices.php?action=manage&host_id=' . $host_id . '&part=';
	$buttons = array();

	// stream_device_manage() refuses the polled part and the Device to a user who does not manage Devices in Cacti
	$manages = stream_device_management_allowed();

	if (!$parts['stream'] && (cacti_sizeof($stream['data_sources']) || cacti_sizeof($stream['queries']) || cacti_sizeof($parts['senders']))) {
		$buttons[] = array(__('Remove Stream Part', 'stream'), $base . 'stream', __('Remove the Device\'s Stream graphs, data sources and data queries, and detach its senders.  The polled part keeps being polled.', 'stream'));
	}

	if ($manages && !$parts['stream'] && cacti_sizeof($parts['senders'])) {
		$buttons[] = array(__('Remove Polled Part', 'stream'), $base . 'polled', __('Remove the graphs, data sources and data queries Cacti\'s poller collects.  The Device becomes a Stream Device that its senders keep feeding.', 'stream'));
	}

	if ($manages) {
		$buttons[] = array(__('Delete Device', 'stream'), $base . 'device', __('Delete the Device with all its graphs and data sources.  With Device Automation on, a sender that still reports gets a Device again.', 'stream'));
	}

	if (!cacti_sizeof($buttons)) {
		return;
	}

	html_start_box(__('Remove', 'stream'), '100%', '', '3', 'center', '');

	foreach ($buttons as $button) {
		print "<tr class='even'><td style='width:15%;white-space:nowrap'><a class='ui-button ui-corner-all ui-widget linkEditMain' href='" . html_escape($button[1]) . "'>" . html_escape($button[0]) . '</a></td><td>' . html_escape($button[2]) . '</td></tr>';
	}

	html_end_box();
}

/**
 * Confirms and Enables or Disables the classes selected on the Manage page.
 *
 * @return void
 */
function stream_device_class_actions(): void {
	$host_id = (int) get_filter_request_var('host_id');

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	$action = (int) get_nfilter_request_var('drp_action');
	$return = 'stream_devices.php?header=false&action=edit&host_id=' . $host_id;

	if (($action != 1 && $action != 2) || !stream_device_allowed($host_id)) {
		header('Location: ' . $return);

		exit;
	}

	$known = stream_device_class_rows($host_id);

	if (isset_request_var('selected_classes')) {
		$posted  = json_decode((string) get_nfilter_request_var('selected_classes'), true);
		$classes = array_values(array_filter(is_array($posted) ? $posted : array(), function ($class) use ($known) {
			return is_string($class) && isset($known[$class]);
		}));

		$result = stream_classes_set($host_id, $classes, $action == 1);

		if (cacti_sizeof($classes) && !$result['classes']) {
			raise_message('stream_classes', __('Could not update all selected classes. Check the Stream log and try again.', 'stream'), MESSAGE_LEVEL_ERROR);
		} elseif ($action == 1) {
			raise_message('stream_classes', __('Enabled %s classes.  Their graphs and data sources are created with the next Stream poller cycle.', number_format_i18n($result['classes']), 'stream'), MESSAGE_LEVEL_INFO);
		} else {
			raise_message('stream_classes', __('Disabled %s classes, and removed %s Graphs, %s Data Sources and %s Data Queries.', number_format_i18n($result['classes']), number_format_i18n($result['graphs']), number_format_i18n($result['data_sources']), number_format_i18n($result['queries']), 'stream'), MESSAGE_LEVEL_INFO);
		}

		header('Location: ' . $return);

		exit;
	}

	$classes = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9a-f]+)$/', $var, $matches) && strlen($matches[1]) % 2 == 0) {
			$class = (string) hex2bin($matches[1]);

			if (isset($known[$class])) {
				$classes[] = $class;
			}
		}
	}

	if (!cacti_sizeof($classes)) {
		raise_message(40);

		header('Location: ' . $return);

		exit;
	}

	$list   = '';
	$graphs = 0;
	$ds     = 0;

	foreach ($classes as $class) {
		$list   .= '<li>' . html_escape($class) . '</li>';
		$graphs += $known[$class]['graphs'];
		$ds     += $known[$class]['data_sources'];
	}

	$title = $action == 1 ? __('Enable Classes', 'stream') : __('Disable Classes', 'stream');

	if ($action == 1) {
		$prompt = __('Click \'Continue\' to Enable the following classes.  Their graphs and data sources are created with the next Stream poller cycle.', 'stream');
	} else {
		$prompt = __('Click \'Continue\' to Disable the following classes.  Their %s Graphs and %s Data Sources are removed, with the Stream Data Queries that only list them and their index cache.  Their metrics still arrive and show on Data Streams > Device Metrics, but nothing is collected from them.', number_format_i18n($graphs), number_format_i18n($ds), 'stream');
	}

	top_header();

	form_start('stream_devices.php');

	html_start_box($title, '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompt . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='host_id' value='" . $host_id . "'>
			<input type='hidden' name='selected_classes' value='" . html_escape((string) json_encode($classes)) . "'>
			<input type='hidden' name='drp_action' value='" . $action . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($title) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Confirms and removes a Device's Stream part, its polled part or the whole
 * Device.  The confirmation is a GET; the removal takes a POST, which
 * Cacti's CSRF protection covers.  The polled part and the Device are only
 * removed for a user who manages Devices in Cacti.
 *
 * @return void
 */
function stream_device_manage(): void {
	$host_id = (int) get_filter_request_var('host_id');
	$part    = (string) get_nfilter_request_var('part');
	$parts   = stream_device_parts($host_id);
	$return  = 'stream_devices.php?header=false&action=edit&host_id=' . $host_id;

	// The Stream part is the plugin's; the polled part and the Device are Cacti's, as on its own Devices page
	$manages = stream_device_management_allowed();

	$allowed = cacti_sizeof($parts) && stream_device_allowed($host_id) && (
		($part == 'device' && $manages)
		|| ($part == 'stream' && !$parts['stream'])
		|| ($part == 'polled' && $manages && !$parts['stream'] && cacti_sizeof($parts['senders']))
	);

	if (!$allowed) {
		raise_message('stream_manage', __('That part of the Device cannot be removed.', 'stream'), MESSAGE_LEVEL_ERROR);

		header('Location: ' . (cacti_sizeof($parts) ? $return : 'stream_devices.php?header=false'));

		exit;
	}

	if (stream_request_is_post() && get_nfilter_request_var('confirm') == 'on') {
		if ($part == 'device') {
			if (stream_device_delete($host_id)) {
				raise_message('stream_manage', __('Device %s deleted.', $parts['description'], 'stream'), MESSAGE_LEVEL_INFO);
			} else {
				raise_message('stream_manage', __('Could not delete the Device. Refresh the list and try again.', 'stream'), MESSAGE_LEVEL_ERROR);
			}

			header('Location: stream_devices.php?header=false');

			exit;
		}

		$removed = $part == 'stream' ? stream_device_remove_stream($host_id) : stream_device_remove_polled($host_id);

		if ($removed === null) {
			raise_message('stream_manage', __('Could not delete the Device. Refresh the list and try again.', 'stream'), MESSAGE_LEVEL_ERROR);
		} else {
			raise_message('stream_manage', __('Removed %s Graphs, %s Data Sources and %s Data Queries.', number_format_i18n($removed['graphs']), number_format_i18n($removed['data_sources']), number_format_i18n($removed['queries']), 'stream'), MESSAGE_LEVEL_INFO);
		}

		header('Location: ' . $return);

		exit;
	}

	$stream = $parts['parts']['stream'];
	$polled = $parts['parts']['polled'];

	if ($part == 'stream') {
		$title  = __('Remove Stream Part', 'stream');
		$prompt = __('Click \'Continue\' to remove the Stream part of %s: %s Graphs, %s Data Sources and %s Data Queries with their index cache, and its Stream Graph Templates.  Its senders (%s) are detached and never attached to it again; with Device Automation on, a sender that still reports gets a Stream Device of its own.  The polled part, %s Graphs and %s Data Sources, keeps being polled.', $parts['description'], number_format_i18n(cacti_sizeof($stream['graphs'])), number_format_i18n(cacti_sizeof($stream['data_sources'])), number_format_i18n(cacti_sizeof($stream['queries'])), implode(', ', $parts['senders']), number_format_i18n(cacti_sizeof($polled['graphs'])), number_format_i18n(cacti_sizeof($polled['data_sources'])), 'stream');
	} elseif ($part == 'polled') {
		$title  = __('Remove Polled Part', 'stream');
		$prompt = __('Click \'Continue\' to remove the polled part of %s: %s Graphs, %s Data Sources and %s Data Queries that Cacti\'s poller collects, and its other Graph Templates.  The Device becomes a Stream Device, up while its senders (%s) report, and keeps its %s Stream Graphs and %s Stream Data Sources.', $parts['description'], number_format_i18n(cacti_sizeof($polled['graphs'])), number_format_i18n(cacti_sizeof($polled['data_sources'])), number_format_i18n(cacti_sizeof($polled['queries'])), implode(', ', $parts['senders']), number_format_i18n(cacti_sizeof($stream['graphs'])), number_format_i18n(cacti_sizeof($stream['data_sources'])), 'stream');
	} else {
		$title  = __('Delete Device', 'stream');
		$prompt = __('Click \'Continue\' to delete %s with all its %s Graphs and %s Data Sources.  With Device Automation on, a sender that still reports gets a Device again.', $parts['description'], number_format_i18n(cacti_sizeof(array_unique(array_merge($stream['graphs'], $polled['graphs'])))), number_format_i18n(cacti_sizeof($stream['data_sources']) + cacti_sizeof($polled['data_sources'])), 'stream');
	}

	if ($part != 'device' && cacti_sizeof($parts['mixed'])) {
		$prompt .= '  ' . __('%s of the Graphs show both Stream and polled data; they are removed with either part, as they would not work without it.', number_format_i18n(cacti_sizeof($parts['mixed'])), 'stream');
	}

	top_header();

	form_start('stream_devices.php');

	html_start_box($title, '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . html_escape($prompt) . "</p>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='manage'>
			<input type='hidden' name='host_id' value='" . $host_id . "'>
			<input type='hidden' name='part' value='" . html_escape($part) . "'>
			<input type='hidden' name='confirm' value='on'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($title) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

