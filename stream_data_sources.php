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
 * Data Streams > Data Sources: when each Stream data source last received a
 * value, so operators can find the ones that went silent.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/status.php');

// The Device filter's autocomplete: the Devices with Stream data sources
if (get_request_var('action') == 'ajax_hosts') {
	stream_ajax_devices(stream_data_source_devices_where(), true);

	exit;
}

top_header();

stream_data_sources();

bottom_footer();

/**
 * The data input methods of Stream data sources, Stream Data and Stream Data
 * (Indexed), as a list for IN ().
 *
 * @return string The ids, or 0 when neither is installed.
 */
function stream_data_source_inputs(): string {
	$inputs = array_column(db_fetch_assoc("SELECT id FROM data_input WHERE hash IN ('7ed649bfa9cd627d7482b7700e88db53', '8489967af7ec4addacc6a67ca4e36c16')"), 'id');

	return cacti_sizeof($inputs) ? implode(', ', array_map('intval', $inputs)) : '0';
}

/**
 * The condition, on host AS h, of the Devices that have Stream data sources.
 *
 * @return string The SQL condition.
 */
function stream_data_source_devices_where(): string {
	return 'h.id IN (SELECT dl.host_id
		FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		WHERE dtd.data_input_id IN (' . stream_data_source_inputs() . '))';
}

/**
 * The first Device, by description, that has Stream data sources and that
 * the user may see, so the page opens on one Device's data sources.
 *
 * @return int The Device id, or 0 when there is none.
 */
function stream_data_source_first_device(): int {
	$total_rows = -1;
	$devices    = get_allowed_devices(stream_data_source_devices_where(), 'description', '1', $total_rows);

	return cacti_sizeof($devices) ? (int) $devices[0]['id'] : 0;
}

/**
 * The SQL that works out a data source's state: device_disabled, never,
 * device_down, silent or receiving.  A disabled Device's values are
 * discarded, as Cacti collects nothing for it.
 *
 * @param int $default The Stream Device Down Timeout setting, in seconds.
 *
 * @return string The SQL expression.
 */
function stream_data_source_state_sql(int $default): string {
	return 'CASE
		WHEN h.disabled = "on" THEN "device_disabled"
		WHEN s.local_data_id IS NULL THEN "never"
		WHEN h.status = ' . HOST_DOWN . ' THEN "device_down"
		WHEN TIMESTAMPDIFF(SECOND, s.last_received, NOW()) > IF(h.stream_timeout > 0, h.stream_timeout, ' . $default . ') THEN "silent"
		ELSE "receiving"
		END';
}

/**
 * Lists the Stream data sources with their last received time and state.
 *
 * @return void
 */
function stream_data_sources() {
	global $item_rows, $config;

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
		'host_id' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'state' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|receiving|silent|never|device_down|device_disabled)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'last_received',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'ASC',
			'options' => array('options' => 'sanitize_search_string')
		),
	);

	// The first visit shows one Device's data sources instead of all of them, which is slow on large systems
	if (!isset_request_var('host_id') && !isset($_SESSION['sess_stream_ds_host_id']) && !isset_request_var('clear')) {
		$first = stream_data_source_first_device();

		if ($first > 0) {
			set_request_var('host_id', $first);
		}
	}

	validate_store_request_vars($filters, 'sess_stream_ds');

	$rows    = get_request_var('rows') == '-1' ? read_config_option('num_rows_table') : get_request_var('rows');
	$default = (int) read_config_option('stream_down_timeout');
	$default = $default > 0 ? $default : 300;
	$state   = stream_data_source_state_sql($default);

	$inputs = stream_data_source_inputs();

	$states = array(
		'all'         => __('All', 'stream'),
		'receiving'   => __('Receiving', 'stream'),
		'silent'      => __('Silent', 'stream'),
		'never'       => __('Never Received', 'stream'),
		'device_down' => __('Device Down', 'stream'),
		'device_disabled' => __('Device Disabled', 'stream'),
	);

	$from = "FROM data_local AS dl
		INNER JOIN data_template_data AS dtd
		ON dtd.local_data_id = dl.id
		INNER JOIN host AS h
		ON h.id = dl.host_id
		LEFT JOIN data_template AS dt
		ON dt.id = dl.data_template_id
		LEFT JOIN stream_data_source_status AS s
		ON s.local_data_id = dl.id";

	$sql_where  = "WHERE dtd.data_input_id IN ($inputs)";
	$sql_params = array();

	if (get_request_var('filter') != '') {
		$sql_where   .= ' AND (dtd.name_cache LIKE ? OR h.description LIKE ?)';
		$sql_params[] = '%' . get_request_var('filter') . '%';
		$sql_params[] = '%' . get_request_var('filter') . '%';
	}

	if (get_request_var('host_id') > 0) {
		$sql_where   .= ' AND dl.host_id = ?';
		$sql_params[] = get_request_var('host_id');
	}

	$counts = array_rekey(db_fetch_assoc_prepared("SELECT $state AS state, COUNT(*) AS total $from $sql_where GROUP BY 1", $sql_params), 'state', 'total');

	if (get_request_var('state') != 'all') {
		$sql_where   .= " AND $state = ?";
		$sql_params[] = get_request_var('state');
	}

	html_start_box(__('Stream Data Sources', 'stream'), '100%', '', '3', 'center', '');

	$device_options = function () use ($from, $inputs) {
		return array_column(db_fetch_assoc("SELECT DISTINCT h.id, h.description
			$from
			WHERE dtd.data_input_id IN ($inputs)
			ORDER BY h.description"), 'description', 'id');
	};

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_ds' action='stream_data_sources.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Device', 'stream');?></td>
					<td>
						<?php
						$host_id = (string) get_request_var('host_id');

						stream_device_filter('host_id', 'ajax_hosts', $host_id, $host_id > 0 ? (string) db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', array($host_id)) : '', $device_options);
						?>
					</td>
					<td><?php print __('State', 'stream');?></td>
					<td>
						<select id='state'>
							<?php foreach ($states as $key => $label) { ?>
							<option value='<?php print $key;?>'<?php print get_request_var('state') == $key ? ' selected' : '';?>><?php print html_escape($label) . ($key != 'all' ? ' (' . number_format_i18n($counts[$key] ?? 0) . ')' : '');?></option>
							<?php } ?>
						</select>
					</td>
					<td><?php print __('Rows', 'stream');?></td>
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
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
			function applyFilter() {
				loadPageNoHeader('stream_data_sources.php?header=false&filter=' + encodeURIComponent($('#filter').val()) +
					'&host_id=' + $('#host_id').val() + '&state=' + $('#state').val() + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#host_id, #state, #rows').change(applyFilter);
				$('#refresh').click(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_data_sources.php?header=false&clear=1');
				});
				$('#form_stream_ds').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<tr class='even'>
		<td>
			<?php
			print __('Receiving: %s, Silent: %s, Never Received: %s, Device Down: %s, Device Disabled: %s.  A data source is silent when it has received no value for longer than its Device\'s Stream Device Down Timeout (%s by default).  Values of disabled Devices are discarded; Data Streams > Devices shows whether their senders still report.', number_format_i18n($counts['receiving'] ?? 0), number_format_i18n($counts['silent'] ?? 0), number_format_i18n($counts['never'] ?? 0), number_format_i18n($counts['device_down'] ?? 0), number_format_i18n($counts['device_disabled'] ?? 0), stream_timeout_options()[$default] ?? $default . 's', 'stream');
			?>
		</td>
	</tr>
	<?php

	html_end_box();

	$total_rows = db_fetch_cell_prepared("SELECT COUNT(*) $from $sql_where", $sql_params);

	$columns = array(
		'name_cache'     => array('display' => __('Data Source', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'description'    => array('display' => __('Device', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'template'       => array('display' => __('Data Template', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'last_received'  => array('display' => __('Last Received', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('When this Data Collector last received a value for the data source.', 'stream')),
		'last_sample'    => array('display' => __('Last Sample', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The time the sender gave its newest value.', 'stream')),
		'age'            => array('display' => __('Silent For', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'timeout'        => array('display' => __('Timeout', 'stream'), 'align' => 'right', 'sort' => 'ASC'),
		'state'          => array('display' => __('State', 'stream'), 'align' => 'right', 'sort' => 'ASC'),
	);

	$sort = get_request_var('sort_column');

	if (!isset($columns[$sort])) {
		$sort = 'last_received';
	}

	$direction = get_request_var('sort_direction') == 'DESC' ? 'DESC' : 'ASC';
	$offset    = $rows * (get_request_var('page') - 1);

	$data_sources = db_fetch_assoc_prepared("SELECT dl.id, dl.host_id, dtd.name_cache, h.description, dt.name AS template,
		s.last_received, s.last_sample, TIMESTAMPDIFF(SECOND, s.last_received, NOW()) AS age,
		IF(h.stream_timeout > 0, h.stream_timeout, $default) AS timeout, $state AS state
		$from
		$sql_where
		ORDER BY $sort $direction, dtd.name_cache
		LIMIT " . (int) $offset . ', ' . (int) $rows,
		$sql_params);

	$nav = html_nav_bar('stream_data_sources.php', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, cacti_sizeof($columns), __('Data Sources', 'stream'), 'page', 'main');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort($columns, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$classes = array('receiving' => 'deviceUp', 'silent' => 'deviceRecovering', 'never' => 'deviceUnknown', 'device_down' => 'deviceDown', 'device_disabled' => 'deviceDisabled');

	foreach ($data_sources as $ds) {
		form_alternate_row('line' . $ds['id'], true);
		form_selectable_cell(filter_value($ds['name_cache'], get_request_var('filter'), $config['url_path'] . 'data_sources.php?action=ds_edit&id=' . $ds['id']), $ds['id']);
		form_selectable_cell(filter_value($ds['description'], get_request_var('filter'), $config['url_path'] . 'host.php?action=edit&id=' . $ds['host_id']), $ds['id']);
		form_selectable_cell(html_escape($ds['template']), $ds['id']);
		form_selectable_cell($ds['last_received'] !== null ? $ds['last_received'] : __('Never', 'stream'), $ds['id'], '', 'right');
		form_selectable_cell($ds['last_sample'] !== null ? $ds['last_sample'] : '-', $ds['id'], '', 'right');
		form_selectable_cell($ds['age'] !== null ? stream_duration((int) $ds['age']) : '-', $ds['id'], '', 'right');
		form_selectable_cell(stream_duration((int) $ds['timeout']), $ds['id'], '', 'right');
		form_selectable_cell($states[$ds['state']] ?? $ds['state'], $ds['id'], '', 'right ' . ($classes[$ds['state']] ?? ''));
		form_end_row();
	}

	if (!cacti_sizeof($data_sources)) {
		print "<tr class='tableRow'><td colspan='" . cacti_sizeof($columns) . "'><em>" . __('No Stream Data Sources', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($data_sources)) {
		print $nav;
	}
}

/**
 * A number of seconds as a short duration, such as 1h 5m.
 *
 * @param int $seconds The seconds.
 *
 * @return string The duration.
 */
function stream_duration(int $seconds): string {
	if ($seconds < 60) {
		return $seconds . 's';
	}

	$parts = array();

	foreach (array('d' => 86400, 'h' => 3600, 'm' => 60) as $unit => $size) {
		if ($seconds >= $size) {
			$parts[]  = intdiv($seconds, $size) . $unit;
			$seconds %= $size;
		}
	}

	return implode(' ', array_slice($parts, 0, 2));
}
