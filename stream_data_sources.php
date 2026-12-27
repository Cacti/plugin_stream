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
 * value, so operators can find the ones that went silent or were orphaned,
 * and remove them with their graphs and data query indexes.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/status.php');

$ds_actions = array(
	1 => __('Remove Graphs and Data Sources', 'stream'),
	2 => __('Remove Graphs, Data Sources and Data Queries', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'ajax_hosts':
		// The Device filter's autocomplete: the Devices with Stream data sources
		stream_ajax_devices(stream_data_source_devices_where(), true);

		break;
	case 'actions':
		// Removing deletes data, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			stream_data_source_actions();
		} else {
			header('Location: stream_data_sources.php?header=false');
		}

		break;
	default:
		top_header();

		stream_data_sources();

		bottom_footer();

		break;
}

/**
 * The data source states, in the order the filter lists them.
 *
 * @return array State => label.
 */
function stream_data_source_states(): array {
	return array(
		'all'             => __('All', 'stream'),
		'receiving'       => __('Receiving', 'stream'),
		'orphaned'        => __('Orphaned', 'stream'),
		'silent'          => __('Silent', 'stream'),
		'stale'           => __('Silent or Orphaned', 'stream'),
		'never'           => __('Never Received', 'stream'),
		'device_down'     => __('Device Down', 'stream'),
		'device_disabled' => __('Device Disabled', 'stream'),
	);
}

/**
 * The states whose data sources can be removed here: those that stopped
 * receiving, and those that never received a value.
 *
 * @return array The states.
 */
function stream_data_source_removable_states(): array {
	return array('orphaned', 'silent', 'never');
}

/**
 * The states the Silent or Orphaned filter, and the Dashboard count that
 * opens it, take in: data sources that stopped receiving.
 *
 * @return array The states.
 */
function stream_data_source_stale_states(): array {
	return array('orphaned', 'silent');
}

/**
 * The Silent For choices of the filter, and the condition each adds.
 *
 * @return array Key => label and SQL condition on s.last_received.
 */
function stream_data_source_ages(): array {
	return array(
		'any'    => array(__('Any', 'stream'), ''),
		'h1'     => array(__('Over 1 Hour', 'stream'), 's.last_received < NOW() - INTERVAL 3600 SECOND'),
		'd1'     => array(__('Over 1 Day', 'stream'), 's.last_received < NOW() - INTERVAL 86400 SECOND'),
		'd7'     => array(__('Over 7 Days', 'stream'), 's.last_received < NOW() - INTERVAL 604800 SECOND'),
		'purged' => array(__('Metrics Purged', 'stream'), 's.last_received < NOW() - INTERVAL ' . stream_metrics_retention() . ' SECOND'),
	);
}

/**
 * Picks, of posted data source ids, the Stream data sources that are still
 * Orphaned, Silent or Never Received, so a page left open cannot remove
 * one that has started receiving.
 *
 * @param array $ids The data sources.
 *
 * @return array The removable ids.
 */
function stream_data_source_removable(array $ids): array {
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

	if (!cacti_sizeof($ids)) {
		return array();
	}

	$default = (int) read_config_option('stream_down_timeout');
	$default = $default > 0 ? $default : 300;
	$state   = stream_data_source_state_sql($default);
	$keep    = array();

	foreach (array_chunk($ids, STREAM_SQL_ROWS) as $chunk) {
		$rows = db_fetch_assoc("SELECT dl.id, dl.host_id
			FROM data_local AS dl
			INNER JOIN data_template_data AS dtd
			ON dtd.local_data_id = dl.id
			INNER JOIN host AS h
			ON h.id = dl.host_id
			LEFT JOIN stream_data_source_status AS s
			ON s.local_data_id = dl.id
			WHERE dl.id IN (" . implode(', ', $chunk) . ')
			AND dtd.data_input_id IN (' . stream_data_source_inputs() . ")
			AND $state IN ('" . implode("', '", stream_data_source_removable_states()) . "')") ?: array();

		// Only the Devices the user may see, as Manage on Data Streams > Devices allows
		foreach ($rows as $row) {
			if (!function_exists('is_device_allowed') || is_device_allowed((int) $row['host_id'])) {
				$keep[] = (int) $row['id'];
			}
		}
	}

	return $keep;
}

/**
 * Confirms and runs the removal of the selected Orphaned, Silent and Never
 * Received data sources.
 *
 * @return void
 */
function stream_data_source_actions() {
	global $ds_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	$action = (int) get_nfilter_request_var('drp_action');

	if (!isset($ds_actions[$action])) {
		header('Location: stream_data_sources.php?header=false');

		exit;
	}

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			$ids     = stream_data_source_removable($selected);
			$removed = stream_remove_data_sources($ids, $action == 2, true);

			cacti_log(sprintf('NOTE: Stream removed %d Orphaned, Silent or Never Received data sources, %d graphs, %d data query indexes and %d data queries', $removed['data_sources'], $removed['graphs'], $removed['indexes'], $removed['queries']), false, 'STREAM');

			raise_message('stream_ds_removed', __('Removed %s Data Sources, %s Graphs, %s Data Query indexes and %s Data Queries.', number_format_i18n($removed['data_sources']), number_format_i18n($removed['graphs']), number_format_i18n($removed['indexes']), number_format_i18n($removed['queries']), 'stream'), MESSAGE_LEVEL_INFO);
		}

		header('Location: stream_data_sources.php?header=false');

		exit;
	}

	$items = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
			input_validate_input_number($matches[1]);

			$items[] = (int) $matches[1];
		}
	}

	$items = stream_data_source_removable($items);

	if (!cacti_sizeof($items)) {
		raise_message('stream_ds_none', __('Select Orphaned, Silent or Never Received Data Sources to remove.', 'stream'), MESSAGE_LEVEL_ERROR);

		header('Location: stream_data_sources.php?header=false');

		exit;
	}

	$names  = db_fetch_assoc('SELECT dtd.name_cache
		FROM data_template_data AS dtd
		WHERE dtd.local_data_id IN (' . implode(', ', array_slice($items, 0, 200)) . ')
		ORDER BY dtd.name_cache') ?: array();
	$graphs = cacti_sizeof(stream_graphs_of_data_sources($items));
	$list   = '';

	foreach ($names as $name) {
		$list .= '<li>' . html_escape($name['name_cache']) . '</li>';
	}

	if (cacti_sizeof($items) > 200) {
		$list .= '<li>' . __esc('and %s more', number_format_i18n(cacti_sizeof($items) - 200), 'stream') . '</li>';
	}

	if ($action == 2) {
		$prompt = __('Click \'Continue\' to remove the following %s Data Sources and the %s Graphs that use them.  The Data Query indexes they leave unused are removed from their Devices, and a Stream Data Query left with no Data Sources is removed from its Device with its index cache.  The latest values of their instances that stopped arriving are deleted too.  If the metrics come back to an Enabled class, Stream creates their graphs again.', number_format_i18n(cacti_sizeof($items)), number_format_i18n($graphs), 'stream');
	} else {
		$prompt = __('Click \'Continue\' to remove the following %s Data Sources and the %s Graphs that use them, and the Data Query indexes they leave unused.  Their Stream Data Queries stay on their Devices.  The latest values of their instances that stopped arriving are deleted too.  If the metrics come back to an Enabled class, Stream creates their graphs again.', number_format_i18n(cacti_sizeof($items)), number_format_i18n($graphs), 'stream');
	}

	top_header();

	form_start('stream_data_sources.php');

	html_start_box($ds_actions[$action], '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompt . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . html_escape(serialize($items)) . "'>
			<input type='hidden' name='drp_action' value='" . $action . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($ds_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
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
			'options' => array('options' => array('regexp' => '/^(all|receiving|orphaned|silent|stale|never|device_down|device_disabled)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'age' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(any|h1|d1|d7|purged)$/')),
			'pageset' => true,
			'default' => 'any'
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

	$states = stream_data_source_states();
	$ages   = stream_data_source_ages();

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

	if (($ages[get_request_var('age')][1] ?? '') != '') {
		$sql_where .= ' AND ' . $ages[get_request_var('age')][1];
	}

	$counts = array_rekey(db_fetch_assoc_prepared("SELECT $state AS state, COUNT(*) AS total $from $sql_where GROUP BY 1", $sql_params), 'state', 'total');

	// Silent or Orphaned: the data sources that stopped receiving
	$counts['stale'] = 0;

	foreach (stream_data_source_stale_states() as $removable_state) {
		$counts['stale'] += (int) ($counts[$removable_state] ?? 0);
	}

	if (get_request_var('state') == 'stale') {
		$sql_where .= " AND $state IN ('" . implode("', '", stream_data_source_stale_states()) . "')";
	} elseif (get_request_var('state') != 'all') {
		$sql_where   .= " AND $state = ?";
		$sql_params[] = get_request_var('state');
	}

	html_start_box(__('Stream Data Sources', 'stream'), '100%', '', '3', 'center', '');

	$device_options = function () use ($from, $inputs) {
		return array_column(db_fetch_assoc("SELECT DISTINCT h.id, h.description
			$from
			WHERE dtd.data_input_id IN ($inputs)
			ORDER BY h.description") ?: [], 'description', 'id');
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
					<td><?php print __('Silent For', 'stream');?></td>
					<td>
						<select id='age'>
							<?php foreach ($ages as $key => $info) { ?>
							<option value='<?php print $key;?>'<?php print get_request_var('age') == $key ? ' selected' : '';?>><?php print html_escape($info[0]);?></option>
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
					'&host_id=' + $('#host_id').val() + '&state=' + $('#state').val() + '&age=' + $('#age').val() + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#host_id, #state, #age, #rows').change(applyFilter);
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
			print __('Receiving: %s, Orphaned: %s, Silent: %s, Never Received: %s, Device Down: %s, Device Disabled: %s.  A data source is silent when it has received no value for longer than its Device\'s Stream Device Down Timeout (%s by default), and orphaned when its Device\'s sender still reports, as when the sender stopped sending its class or instance.  Never Received means no value has ever been written to it: normal for a minute or two after it is created, else it cannot match what the sender reports, such as when its creation did not finish and it has no RRD file, or its data query now indexes the instance differently.  Select Orphaned, Silent and Never Received data sources to remove them with their graphs and data query indexes.  Values of disabled Devices are discarded; Data Streams > Devices shows whether their senders still report.', number_format_i18n($counts['receiving'] ?? 0), number_format_i18n($counts['orphaned'] ?? 0), number_format_i18n($counts['silent'] ?? 0), number_format_i18n($counts['never'] ?? 0), number_format_i18n($counts['device_down'] ?? 0), number_format_i18n($counts['device_disabled'] ?? 0), stream_timeout_options()[$default] ?? $default . 's', 'stream');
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
		$sql_params) ?: [];

	$nav = html_nav_bar('stream_data_sources.php', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, cacti_sizeof($columns) + 1, __('Data Sources', 'stream'), 'page', 'main');

	form_start('stream_data_sources.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($columns, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$classes   = array('receiving' => 'deviceUp', 'orphaned' => 'deviceRecovering', 'silent' => 'deviceRecovering', 'never' => 'deviceUnknown', 'device_down' => 'deviceDown', 'device_disabled' => 'deviceDisabled');
	$removable = array_flip(stream_data_source_removable_states());

	foreach ($data_sources as $ds) {
		// Only Orphaned, Silent and Never Received data sources can be selected for removal
		$selectable = isset($removable[$ds['state']]);

		form_alternate_row('line' . $ds['id'], true, !$selectable);
		form_selectable_cell(filter_value($ds['name_cache'], get_request_var('filter'), $config['url_path'] . 'data_sources.php?action=ds_edit&id=' . $ds['id']), $ds['id']);
		form_selectable_cell(filter_value($ds['description'], get_request_var('filter'), $config['url_path'] . 'host.php?action=edit&id=' . $ds['host_id']), $ds['id']);
		form_selectable_cell(html_escape($ds['template']), $ds['id']);
		form_selectable_cell($ds['last_received'] !== null ? $ds['last_received'] : __('Never', 'stream'), $ds['id'], '', 'right');
		form_selectable_cell($ds['last_sample'] !== null ? $ds['last_sample'] : '-', $ds['id'], '', 'right');
		form_selectable_cell($ds['age'] !== null ? stream_duration((int) $ds['age']) : '-', $ds['id'], '', 'right');
		form_selectable_cell(stream_duration((int) $ds['timeout']), $ds['id'], '', 'right');
		form_selectable_cell($states[$ds['state']] ?? $ds['state'], $ds['id'], '', 'right ' . ($classes[$ds['state']] ?? ''));
		form_checkbox_cell($ds['name_cache'], $ds['id'], !$selectable);
		form_end_row();
	}

	if (!cacti_sizeof($data_sources)) {
		print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($columns) + 1) . "'><em>" . __('No Stream Data Sources', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($data_sources)) {
		print $nav;
	}

	draw_actions_dropdown($GLOBALS['ds_actions']);

	form_end();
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
