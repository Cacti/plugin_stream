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
 * Data Streams > Classes: every class received, how many senders, Devices
 * and metrics it has, how much of it is graphed, and on how many Devices it
 * is Enabled or Disabled, with drilldowns to its metrics and Devices, and
 * Enabling or Disabling it on every Device.  The counts come from the class
 * summary the Stream poller rebuilds every five minutes.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['base_path'] . '/plugins/stream/includes/status.php');

$class_actions = array(
	1 => __('Enable on Every Device', 'stream'),
	2 => __('Disable on Every Device', 'stream'),
	3 => __('Enable for New Devices', 'stream'),
	4 => __('Disable for New Devices', 'stream'),
	5 => __('Use the New Classes Setting', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'ajax_senders':
		stream_ajax_senders('stream_hosts');

		break;
	case 'actions':
		// Enabling and Disabling classes changes what is collected, so it takes a POST, which Cacti's CSRF protection covers
		if (stream_request_is_post()) {
			stream_classes_actions();
		} else {
			header('Location: stream_classes.php?header=false');
		}

		break;
	default:
		top_header();

		stream_status_styles();

		stream_classes_list();

		bottom_footer();

		break;
}

/**
 * The State filter's choices.
 *
 * @return array State => label.
 */
function stream_classes_states(): array {
	return array(
		'all'         => __('All', 'stream'),
		'enabled'     => __('Enabled on Every Device', 'stream'),
		'disabled'    => __('Disabled on Every Device', 'stream'),
		'mixed'       => __('Enabled on Some Devices', 'stream'),
		'graphed'     => __('With Data Sources', 'stream'),
		'no_template' => __('Not Graphed', 'stream'),
		'no_device'   => __('No Device', 'stream'),
	);
}

/**
 * Tells whether a class passes the State filter.
 *
 * @param array  $info  The class, from stream_class_overview().
 * @param string $state The filter.
 *
 * @return bool True when it passes.
 */
function stream_classes_state_matches(array $info, string $state): bool {
	switch ($state) {
		case 'enabled':
			return $info['enabled'] > 0 && $info['disabled'] == 0;
		case 'disabled':
			return $info['disabled'] > 0 && $info['enabled'] == 0;
		case 'mixed':
			return $info['enabled'] > 0 && $info['disabled'] > 0;
		case 'graphed':
			return $info['data_sources'] > 0;
		case 'no_template':
			return $info['graphed'] == 0;
		case 'no_device':
			return $info['devices'] == 0;
	}

	return true;
}

/**
 * Lists the classes received.
 *
 * @return void
 */
function stream_classes_list() {
	global $item_rows, $class_actions;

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
		'provider' => array(
			'filter' => FILTER_VALIDATE_INT,
			'pageset' => true,
			'default' => '-1'
		),
		'host' => array(
			'filter' => FILTER_CALLBACK,
			'pageset' => true,
			'default' => '-1',
			'options' => array('options' => 'sanitize_search_string')
		),
		'state' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|enabled|disabled|mixed|graphed|no_template|no_device)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'sort_column' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'metrics',
			'options' => array('options' => 'sanitize_search_string')
		),
		'sort_direction' => array(
			'filter' => FILTER_CALLBACK,
			'default' => 'DESC',
			'options' => array('options' => 'sanitize_search_string')
		),
	);

	validate_store_request_vars($filters, 'sess_stream_classes');
	/* ================= input validation ================= */

	$rows     = get_request_var('rows') == '-1' ? (int) read_config_option('num_rows_table') : (int) get_request_var('rows');
	$rows     = max(1, $rows);
	$host     = (string) get_request_var('host');
	$provider = (int) get_request_var('provider');
	$classes  = stream_class_overview($provider > 0 ? (string) $provider : '', $host != '-1' ? $host : '');
	$states   = stream_classes_states();
	$counts   = array();

	foreach ($states as $state => $label) {
		$counts[$state] = cacti_sizeof(array_filter($classes, function ($info) use ($state) {
			return stream_classes_state_matches($info, $state);
		}));
	}

	html_start_box(__('Stream Classes', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_classes' action='stream_classes.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Provider', 'stream');?></td>
					<td>
						<select id='provider'>
							<option value='-1'<?php print $provider <= 0 ? ' selected' : '';?>><?php print __('All', 'stream');?></option>
							<?php
							foreach (db_fetch_assoc('SELECT DISTINCT sp.id, sp.provider
								FROM stream_providers AS sp
								INNER JOIN stream_class_summary AS scs
								ON scs.provider_id = sp.id
								ORDER BY sp.provider') ?: array() as $p) {
								print "<option value='" . (int) $p['id'] . "'" . ($provider == $p['id'] ? ' selected' : '') . '>' . html_escape($p['provider']) . '</option>';
							}
							?>
						</select>
					</td>
					<td><?php print __('Device', 'stream');?></td>
					<td>
						<?php
						stream_device_filter('host', 'ajax_senders', $host, $host, function () {
							return array_column(db_fetch_assoc('SELECT DISTINCT host FROM stream_hosts ORDER BY host') ?: [], 'host', 'host');
						});
						?>
					</td>
					<td><?php print __('State', 'stream');?></td>
					<td>
						<select id='state'>
							<?php foreach ($states as $key => $label) { ?>
							<option value='<?php print $key;?>'<?php print get_request_var('state') == $key ? ' selected' : '';?>><?php print html_escape($label) . ' (' . number_format_i18n($counts[$key]) . ')';?></option>
							<?php } ?>
						</select>
					</td>
					<td><?php print __('Classes', 'stream');?></td>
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
							<input type='submit' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go', 'stream');?>' title='<?php print __esc('Set/Refresh Filters', 'stream');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear', 'stream');?>' title='<?php print __esc('Clear Filters', 'stream');?>'>
						</span>
					</td>
				</tr>
			</table>
			</form>
			<script type='text/javascript' <?php print plugin_stream_csp_nonce(); ?>>
			function applyFilter() {
				loadPageNoHeader('stream_classes.php?header=false&filter=' + encodeURIComponent($('#filter').val()) +
					'&provider=' + $('#provider').val() + '&host=' + encodeURIComponent($('#host').val()) +
					'&state=' + $('#state').val() + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#provider, #host, #state, #rows').change(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_classes.php?header=false&clear=1');
				});
				$('#form_stream_classes').submit(function(event) {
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
			$time = (int) read_config_option('stream_class_summary_time', true);

			print __('Each class a sender reports, such as cpu or mysql_perf_schema.  A class is Enabled or Disabled on each Device: a Disabled class\'s metrics still arrive and show on Device Metrics, but nothing is collected from them.  Enable or Disable a class on every Device, or set what Devices that report it for the first time get when no Device Rule decides it.  Counts are as of %s; the Stream poller rebuilds them every five minutes.', $time > 0 ? date('H:i', $time) : __('now', 'stream'), 'stream');
			?>
		</td>
	</tr>
	<?php

	html_end_box();

	if (get_request_var('filter') != '') {
		$classes = array_filter($classes, function ($info) {
			return stripos($info['class'], (string) get_request_var('filter')) !== false || stripos($info['provider'], (string) get_request_var('filter')) !== false;
		});
	}

	$classes = array_filter($classes, function ($info) {
		return stream_classes_state_matches($info, (string) get_request_var('state'));
	});

	$display_text = array(
		'class'         => array('display' => __('Class', 'stream'), 'align' => 'left', 'sort' => 'ASC', 'tip' => __('Click a class for its metrics on Device Metrics.', 'stream')),
		'provider'      => array('display' => __('Provider', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'senders'       => array('display' => __('Senders', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The senders that report the class.  Click for them on Data Streams > Devices.', 'stream')),
		'devices'       => array('display' => __('Devices', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'metrics'       => array('display' => __('Metrics', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The latest values stored, one per sender, instance and field.', 'stream')),
		'fields'        => array('display' => __('Fields', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'graphed'       => array('display' => __('Graphed', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The metrics an associated Graph Template uses.', 'stream')),
		'data_sources'  => array('display' => __('Data Sources', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
		'enabled'       => array('display' => __('Enabled', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The Devices that collect the class.', 'stream')),
		'disabled'      => array('display' => __('Disabled', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('The Devices whose metrics of the class arrive but are not collected.', 'stream')),
		'global'        => array('display' => __('New Devices', 'stream'), 'align' => 'left', 'sort' => 'DESC', 'tip' => __('What a Device that reports the class for the first time gets when no Device Rule decides it.', 'stream')),
		'last_observed' => array('display' => __('Last Observed', 'stream'), 'align' => 'right', 'sort' => 'DESC'),
	);

	$sort = get_request_var('sort_column');
	$sort = isset($display_text[$sort]) ? $sort : 'metrics';
	$desc = get_request_var('sort_direction') == 'DESC';

	uasort($classes, function ($a, $b) use ($sort, $desc) {
		$order = is_string($a[$sort]) ? strnatcasecmp($a[$sort], $b[$sort]) : ($a[$sort] <=> $b[$sort]);
		$order = $order ?: strnatcasecmp($a['class'], $b['class']);

		return $desc ? -$order : $order;
	});

	$total_rows = cacti_sizeof($classes);
	$page       = max(1, (int) get_request_var('page'));

	if (($page - 1) * $rows >= $total_rows) {
		$page = max(1, (int) ceil($total_rows / $rows));
		set_request_var('page', $page);
	}

	$colspan = cacti_sizeof($display_text) + 1;
	$nav     = html_nav_bar('stream_classes.php?filter=' . urlencode((string) get_request_var('filter')), MAX_DISPLAY_PAGES, $page, $rows, $total_rows, $colspan, __('Classes', 'stream'), 'page', 'main');
	$default = stream_class_default_enabled() ? __('Enabled (setting)', 'stream') : __('Disabled (setting)', 'stream');

	form_start('stream_classes.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	foreach (array_slice($classes, ($page - 1) * $rows, $rows, true) as $info) {
		// A class name can hold any character a sender chose, so the row id is its hex
		$id      = bin2hex($info['class']);
		$metrics = 'stream_metrics.php?header=false&reset=true&host=-1&receiver=-1&field=-1&template=all&filter=&provider=' . urlencode($info['provider']) . '&class=' . urlencode($info['class']);
		$devices = 'stream_devices.php?header=false&reset=true&host=-1&receiver=-1&collector=all&filter=&class=' . urlencode($info['class']);

		form_alternate_row('line' . $id, true);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape($metrics) . "'>" . filter_value($info['class'], (string) get_request_var('filter')) . '</a>', $id);
		form_selectable_cell(html_escape($info['provider']), $id);
		form_selectable_cell("<a class='linkEditMain' href='" . html_escape($devices) . "'>" . number_format_i18n($info['senders']) . '</a>', $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['devices']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['metrics']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['fields']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['graphed']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['data_sources']), $id, '', 'right');
		form_selectable_cell(number_format_i18n($info['enabled']), $id, '', 'right');
		form_selectable_cell($info['disabled'] > 0 ? stream_status_pill(number_format_i18n($info['disabled']), 'deviceDisabled') : '0', $id, '', 'right');

		if ($info['global'] == 1) {
			form_selectable_cell(stream_status_pill(__('Enabled', 'stream'), 'deviceUp'), $id);
		} elseif ($info['global'] == 0) {
			form_selectable_cell(stream_status_pill(__('Disabled', 'stream'), 'deviceDisabled'), $id);
		} else {
			form_selectable_cell(html_escape($default), $id);
		}

		form_selectable_cell(html_escape($info['last_observed']), $id, '', 'right');
		form_checkbox_cell($info['class'], $id);
		form_end_row();
	}

	if (!$total_rows) {
		print "<tr class='tableRow'><td colspan='$colspan'><em>" . __('No Classes Found', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if ($total_rows) {
		print $nav;
	}

	draw_actions_dropdown($class_actions);

	form_end();
}

/**
 * Confirms and runs the bulk actions: Enabling or Disabling classes on every
 * Device that reports them, or setting what Devices that report them for
 * the first time get.
 *
 * @return void
 */
function stream_classes_actions() {
	global $class_actions;

	get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([0-9]+)$/')));

	$action = (int) get_nfilter_request_var('drp_action');
	$return = 'stream_classes.php?header=false';

	if (!isset($class_actions[$action])) {
		header('Location: ' . $return);

		exit;
	}

	$known = array_flip(array_column(db_fetch_assoc('SELECT DISTINCT class FROM stream_class_summary
		UNION
		SELECT DISTINCT class FROM stream_device_classes') ?: array(), 'class'));

	if (isset_request_var('selected_classes')) {
		$posted  = json_decode((string) get_nfilter_request_var('selected_classes'), true);
		$classes = array_values(array_filter(is_array($posted) ? $posted : array(), function ($class) use ($known) {
			return is_string($class) && isset($known[$class]);
		}));

		if (cacti_sizeof($classes)) {
			if ($action == 1 || $action == 2) {
				$removed = array('graphs' => 0, 'data_sources' => 0, 'hosts' => 0);
				$by_host = stream_classes_by_host($classes);
				$changed = array();
				$failed  = false;

				foreach (stream_allowed_hosts(array_keys($by_host)) as $host_id) {
					if (function_exists('is_device_allowed') && !is_device_allowed($host_id)) {
						continue;
					}

					$result = stream_classes_set($host_id, $by_host[$host_id], $action == 1);

					if (!$result['classes']) {
						$failed = true;

						continue;
					}

					$changed += array_flip($by_host[$host_id]);

					$removed['graphs']       += $result['graphs'];
					$removed['data_sources'] += $result['data_sources'];
					$removed['hosts']++;
				}

				if ($failed) {
					raise_message('stream_classes', __('Could not update all selected classes. Check the Stream log and try again.', 'stream'), MESSAGE_LEVEL_ERROR);
				} elseif ($action == 1) {
					raise_message('stream_classes', __('Enabled %s classes on %s Devices.  Their graphs and data sources are created with the next Stream poller cycle.', number_format_i18n(cacti_sizeof($changed)), number_format_i18n($removed['hosts']), 'stream'), MESSAGE_LEVEL_INFO);
				} else {
					raise_message('stream_classes', __('Disabled %s classes on %s Devices, and removed %s Graphs and %s Data Sources.', number_format_i18n(cacti_sizeof($changed)), number_format_i18n($removed['hosts']), number_format_i18n($removed['graphs']), number_format_i18n($removed['data_sources']), 'stream'), MESSAGE_LEVEL_INFO);
				}
			} else {
				if (stream_class_global_set($classes, $action == 5 ? null : $action == 3)) {
					raise_message('stream_classes', __('Updated what new Devices get for %s classes.', number_format_i18n(cacti_sizeof($classes)), 'stream'), MESSAGE_LEVEL_INFO);
				} else {
					raise_message('stream_classes', __('Could not update all selected classes. Check the Stream log and try again.', 'stream'), MESSAGE_LEVEL_ERROR);
				}
			}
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

	$list = '';

	foreach ($classes as $class) {
		$list .= '<li>' . html_escape($class) . '</li>';
	}

	$by_host = stream_classes_by_host($classes);
	$hosts   = stream_allowed_hosts(array_keys($by_host));

	if ($action == 2) {
		$ds = array();

		foreach (cacti_sizeof($hosts) ? stream_data_source_classes($hosts) : array() as $row) {
			if (in_array($row['class'], $by_host[$row['host_id']] ?? array(), true)) {
				$ds[] = (int) $row['local_data_id'];
			}
		}

		$prompt = __('Click \'Continue\' to Disable the following classes on the %s Devices that report them.  Their %s Graphs and %s Data Sources are removed, with the Stream Data Queries that only list them.  Their metrics still arrive and show on Data Streams > Device Metrics, but nothing is collected from them.  Devices that report them for the first time still get what is set for new Devices.', number_format_i18n(cacti_sizeof($hosts)), number_format_i18n(cacti_sizeof(stream_graphs_of_data_sources($ds))), number_format_i18n(cacti_sizeof($ds)), 'stream');
	} elseif ($action == 1) {
		$prompt = __('Click \'Continue\' to Enable the following classes on the %s Devices that report them.  Their graphs and data sources are created with the next Stream poller cycle.', number_format_i18n(cacti_sizeof($hosts)), 'stream');
	} elseif ($action == 5) {
		$prompt = __('Click \'Continue\' to have Devices that report the following classes for the first time follow the New Classes setting, when no Device Rule decides them.  Devices keep the classes they have.', 'stream');
	} else {
		$prompt = __('Click \'Continue\' to %s the following classes on Devices that report them for the first time, when no Device Rule decides them.  Devices keep the classes they have.', $action == 3 ? __('Enable', 'stream') : __('Disable', 'stream'), 'stream');
	}

	top_header();

	form_start('stream_classes.php');

	html_start_box($class_actions[$action], '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . $prompt . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_classes' value='" . html_escape((string) json_encode($classes)) . "'>
			<input type='hidden' name='drp_action' value='" . $action . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($class_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}
