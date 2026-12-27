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
 * Data Streams > Templates: which Graph Templates the Stream poller creates
 * graphs of for each provider's data.  A Graph Template still being built
 * stays Not Associated, so no graphs are made of it until it is ready.
 */

chdir('../../');
require('./include/auth.php');
require_once($config['base_path'] . '/plugins/stream/includes/functions.php');
require_once($config['library_path'] . '/data_query.php');

$stream_template_actions = array(
	1 => __('Associate', 'stream'),
	2 => __('Disassociate', 'stream'),
);

set_default_action();

switch (get_request_var('action')) {
	case 'actions':
		// The bulk actions change state, so they take a POST, which Cacti's CSRF protection covers
		if (!stream_request_is_post()) {
			header('Location: stream_templates.php?header=false');

			break;
		}

		stream_templates_actions();

		break;
	default:
		top_header();

		stream_status_styles();

		stream_templates();

		bottom_footer();

		break;
}

/**
 * Every provider/Graph Template pair the page lists, with what it shows.
 *
 * @return array Rows of id, provider, graph_template_id, graph_template,
 *               source_name, associated, source and graphs, keyed by id.
 */
function stream_template_rows(): array {
	$candidates = stream_graph_candidates();

	if (!cacti_sizeof($candidates)) {
		return array();
	}

	$providers = array_unique(array_merge(
		array_column(db_fetch_assoc('SELECT DISTINCT provider FROM stream_providers') ?: [], 'provider'),
		array_column($candidates, 'provider')
	));

	sort($providers, SORT_STRING);

	$provider_index = array_flip($providers);
	$names          = array_rekey(db_fetch_assoc('SELECT id, name FROM graph_templates'), 'id', 'name');
	$queries        = array_rekey(db_fetch_assoc('SELECT id, name FROM snmp_query'), 'id', 'name');
	$graphs         = array_rekey(db_fetch_assoc('SELECT graph_template_id, COUNT(*) AS graphs FROM graph_local GROUP BY graph_template_id'), 'graph_template_id', 'graphs');
	$states         = array();

	foreach (db_fetch_assoc('SELECT provider, graph_template_id, associated, source FROM stream_template_associations') ?: [] as $row) {
		$states[$row['provider'] . '|' . $row['graph_template_id']] = $row;
	}

	$data_templates = array();

	foreach (stream_graph_template_data_sources() as $row) {
		$data_templates[$row['graph_template_id']][$row['data_template_id']] = $row['data_template_id'];
	}

	$template_names = array_rekey(db_fetch_assoc('SELECT id, name FROM data_template'), 'id', 'name');
	$queries_stream = stream_graph_queries();
	$template_class = array();
	$rows           = array();

	foreach (stream_graph_plain_templates()['data_sources'] as $row) {
		if ((string) $row['class'] !== '') {
			$template_class[(int) $row['data_template_id']] = (string) $row['class'];
		}
	}

	foreach ($candidates as $c) {
		$id    = $c['graph_template_id'] * 1000 + $provider_index[$c['provider']];
		$state = $states[$c['provider'] . '|' . $c['graph_template_id']] ?? array();

		$data_template_ids   = $c['snmp_query_id'] > 0 ? array() : array_values($data_templates[$c['graph_template_id']] ?? array());
		$data_template_names = array();
		$classes             = array();

		foreach ($data_template_ids as $data_template_id) {
			$data_template_names[$data_template_id] = $template_names[$data_template_id] ?? '';

			if (isset($template_class[$data_template_id])) {
				$classes[$template_class[$data_template_id]] = true;
			}
		}

		if ($c['snmp_query_id'] > 0) {
			$source_name = $queries[$c['snmp_query_id']] ?? '';
			$class       = stream_template_query_class($queries_stream[$c['snmp_query_id']] ?? array());
		} else {
			$source_name = implode(', ', $data_template_names);
			$class       = implode(', ', array_keys($classes));
		}

		$rows[$id] = array(
			'id'                => $id,
			'provider'          => $c['provider'],
			'graph_template_id' => $c['graph_template_id'],
			'graph_template'    => $names[$c['graph_template_id']] ?? '',
			'type'              => $c['snmp_query_id'] > 0 ? 'query' : 'template',
			'class'             => $class,
			'snmp_query_id'     => $c['snmp_query_id'],
			'data_templates'    => $data_template_names,
			'source_name'       => $source_name,
			'associated'        => ($state['associated'] ?? '') == 'on',
			'source'            => $state['source'] ?? '',
			'graphs'            => (int) ($graphs[$c['graph_template_id']] ?? 0),
		);
	}

	return $rows;
}

/**
 * The class a Stream Data Query reads: its <class>, else the class its
 * <class_match> names exactly, else that pattern.
 *
 * @param array $stream The query's <stream> block.
 *
 * @return string The class, or '' when the query names none.
 */
function stream_template_query_class(array $stream): string {
	if ((string) ($stream['class'] ?? '') !== '') {
		return (string) $stream['class'];
	}

	$match = (string) ($stream['class_match'] ?? '');

	if (preg_match('/^\^([^\\\\^$*+?()\[\]{}|\s]+)\$$/', $match, $literal) && strpos($literal[1], '.') === false) {
		return $literal[1];
	}

	return $match;
}

/**
 * Associates or disassociates the selected pairs, after a confirmation.
 *
 * @return void
 */
function stream_templates_actions() {
	global $stream_template_actions;

	get_filter_request_var('drp_action');

	$action = (int) get_nfilter_request_var('drp_action');

	if (!isset($stream_template_actions[$action])) {
		header('Location: stream_templates.php?header=false');

		exit;
	}

	$rows = stream_template_rows();

	if (isset_request_var('selected_items')) {
		$selected = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

		if ($selected != false) {
			$pairs = array();

			foreach ($selected as $id) {
				if (isset($rows[$id])) {
					$pairs[] = $rows[$id];
				}
			}

			stream_graph_set_associations($pairs, $action == 1);

			raise_message('stream_templates', $action == 1 ?
				__('%d Graph Templates associated.  The Stream poller creates their graphs where their data has arrived.', cacti_sizeof($pairs), 'stream') :
				__('%d Graph Templates disassociated.  No new graphs are created of them; existing graphs are kept.', cacti_sizeof($pairs), 'stream'), MESSAGE_LEVEL_INFO);
		}

		header('Location: stream_templates.php?header=false');

		exit;
	}

	$list     = '';
	$selected = array();

	foreach ($_POST as $var => $val) {
		if (preg_match('/^chk_([0-9]+)$/', $var, $matches) && isset($rows[$matches[1]])) {
			$row        = $rows[$matches[1]];
			$selected[] = (int) $matches[1];
			$list      .= '<li>' . html_escape($row['provider'] . ': ' . $row['graph_template']) . '</li>';
		}
	}

	if (!cacti_sizeof($selected)) {
		raise_message(40);
		header('Location: stream_templates.php?header=false');

		exit;
	}

	top_header();

	form_start('stream_templates.php');

	html_start_box($stream_template_actions[$action], '60%', '', '3', 'center', '');

	print "<tr>
		<td class='textArea'>
			<p>" . ($action == 1 ?
				__('Click \'Continue\' to Associate the following Graph Templates with their providers.  The Stream poller then creates their graphs on every Device whose data has arrived for them.', 'stream') :
				__('Click \'Continue\' to Disassociate the following Graph Templates from their providers.  No new graphs are created of them; graphs that exist are kept.', 'stream')) . "</p>
			<div class='itemlist'><ul>$list</ul></div>
		</td>
	</tr>
	<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . serialize($selected) . "'>
			<input type='hidden' name='drp_action' value='" . $action . "'>
			<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;
			<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . html_escape($stream_template_actions[$action]) . "'>
		</td>
	</tr>";

	html_end_box();

	form_end();

	bottom_footer();
}

/**
 * Lists the provider/Graph Template pairs with their association.
 *
 * @return void
 */
function stream_templates() {
	global $item_rows, $stream_template_actions, $config;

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
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^[a-z0-9_]*$/')),
			'pageset' => true,
			'default' => ''
		),
		'association' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|associated|not)$/')),
			'pageset' => true,
			'default' => 'all'
		),
		'type' => array(
			'filter' => FILTER_VALIDATE_REGEXP,
			'options' => array('options' => array('regexp' => '/^(all|query|template)$/')),
			'pageset' => true,
			'default' => 'all'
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
	);

	validate_store_request_vars($filters, 'sess_stream_tpl');

	$per_page = get_request_var('rows') == '-1' ? read_config_option('num_rows_table') : get_request_var('rows');
	$all      = stream_template_rows();
	$counts   = array('associated' => 0, 'not' => 0);

	foreach ($all as $row) {
		$counts[$row['associated'] ? 'associated' : 'not']++;
	}

	$providers = array_unique(array_column($all, 'provider'));

	sort($providers, SORT_STRING);

	$filter = get_request_var('filter');
	$rows   = array_filter($all, function ($row) use ($filter) {
		if (get_request_var('provider') != '' && $row['provider'] != get_request_var('provider')) {
			return false;
		}

		if (get_request_var('association') == 'associated' && !$row['associated']) {
			return false;
		}

		if (get_request_var('association') == 'not' && $row['associated']) {
			return false;
		}

		if (get_request_var('type') != 'all' && $row['type'] != get_request_var('type')) {
			return false;
		}

		return $filter == '' || stripos($row['graph_template'] . ' ' . $row['source_name'] . ' ' . $row['provider'] . ' ' . $row['class'], $filter) !== false;
	});

	$columns = array(
		'provider'       => array('display' => __('Provider', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'graph_template' => array('display' => __('Graph Template', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'type'           => array('display' => __('Type', 'stream'), 'align' => 'left', 'sort' => 'ASC', 'tip' => __('Data Query: one graph per index of a Stream Data Query, such as each disk or table.  Data Template: one graph per Device, of Stream Data Templates.', 'stream')),
		'class'          => array('display' => __('Class', 'stream'), 'align' => 'left', 'sort' => 'ASC', 'tip' => __('The class of metrics the graph shows.  A pattern when a Data Query matches several classes.', 'stream')),
		'source_name'    => array('display' => __('Data Template or Data Query', 'stream'), 'align' => 'left', 'sort' => 'ASC'),
		'associated'     => array('display' => __('Association', 'stream'), 'align' => 'center', 'sort' => 'DESC', 'tip' => __('Associated Graph Templates get graphs on every Device whose data has arrived for them.  A Graph Template still being built should stay Not Associated.', 'stream')),
		'source'         => array('display' => __('Set By', 'stream'), 'align' => 'left', 'sort' => 'ASC', 'tip' => __('Shipped: a Graph Template of the plugin\'s own Device Templates, associated when imported.  Manual: set on this page.', 'stream')),
		'graphs'         => array('display' => __('Graphs', 'stream'), 'align' => 'right', 'sort' => 'DESC', 'tip' => __('Graphs of this Graph Template in Cacti.', 'stream')),
	);

	$sort      = isset($columns[get_request_var('sort_column')]) ? get_request_var('sort_column') : 'graph_template';
	$direction = get_request_var('sort_direction') == 'DESC' ? -1 : 1;

	uasort($rows, function ($a, $b) use ($sort, $direction) {
		$order = is_string($a[$sort]) ? strnatcasecmp($a[$sort], $b[$sort]) : ($a[$sort] <=> $b[$sort]);

		return $order != 0 ? $order * $direction : strnatcasecmp($a['provider'] . $a['graph_template'], $b['provider'] . $b['graph_template']);
	});

	$total = cacti_sizeof($rows);
	$rows  = array_slice($rows, $per_page * (get_request_var('page') - 1), $per_page, true);

	html_start_box(__('Stream Templates', 'stream'), '100%', '', '3', 'center', '');

	?>
	<tr class='even'>
		<td>
			<form id='form_stream_tpl' action='stream_templates.php'>
			<table class='filterTable'>
				<tr>
					<td><?php print __('Search', 'stream');?></td>
					<td><input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'></td>
					<td><?php print __('Provider', 'stream');?></td>
					<td>
						<select id='provider'>
							<option value=''<?php print get_request_var('provider') == '' ? ' selected' : '';?>><?php print __('All', 'stream');?></option>
							<?php foreach ($providers as $p) { ?>
							<option value='<?php print html_escape($p);?>'<?php print get_request_var('provider') == $p ? ' selected' : '';?>><?php print html_escape($p);?></option>
							<?php } ?>
						</select>
					</td>
					<td><?php print __('Association', 'stream');?></td>
					<td>
						<select id='association'>
							<option value='all'<?php print get_request_var('association') == 'all' ? ' selected' : '';?>><?php print __('All', 'stream');?></option>
							<option value='associated'<?php print get_request_var('association') == 'associated' ? ' selected' : '';?>><?php print __('Associated', 'stream') . ' (' . number_format_i18n($counts['associated']) . ')';?></option>
							<option value='not'<?php print get_request_var('association') == 'not' ? ' selected' : '';?>><?php print __('Not Associated', 'stream') . ' (' . number_format_i18n($counts['not']) . ')';?></option>
						</select>
					</td>
					<td><?php print __('Type', 'stream');?></td>
					<td>
						<select id='type'>
							<option value='all'<?php print get_request_var('type') == 'all' ? ' selected' : '';?>><?php print __('All', 'stream');?></option>
							<option value='query'<?php print get_request_var('type') == 'query' ? ' selected' : '';?>><?php print __('Data Query', 'stream');?></option>
							<option value='template'<?php print get_request_var('type') == 'template' ? ' selected' : '';?>><?php print __('Data Template', 'stream');?></option>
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
				loadPageNoHeader('stream_templates.php?header=false&filter=' + encodeURIComponent($('#filter').val()) +
					'&provider=' + $('#provider').val() + '&association=' + $('#association').val() + '&type=' + $('#type').val() + '&rows=' + $('#rows').val());
			}

			$(function() {
				$('#provider, #association, #type, #rows').change(applyFilter);
				$('#refresh').click(applyFilter);
				$('#clear').click(function() {
					loadPageNoHeader('stream_templates.php?header=false&clear=1');
				});
				$('#form_stream_tpl').submit(function(event) {
					event.preventDefault();
					applyFilter();
				});
			});
			</script>
		</td>
	</tr>
	<tr class='even'>
		<td>
			<?php print __('The Stream poller creates a Device\'s graphs once their data arrives, but only of the Graph Templates associated with the provider here.  Keep a Graph Template you are still building Not Associated, then Associate it when it is ready.  Graph Templates of the plugin\'s own Device Templates are associated when they are imported.  Data Streams > All Metrics lists the data that no Graph Template uses.', 'stream');?>
		</td>
	</tr>
	<?php

	html_end_box();

	$nav = html_nav_bar('stream_templates.php', MAX_DISPLAY_PAGES, get_request_var('page'), $per_page, $total, cacti_sizeof($columns) + 1, __('Templates', 'stream'), 'page', 'main');

	form_start('stream_templates.php', 'chk');

	print $nav;

	html_start_box('', '100%', '', '3', 'center', '');

	html_header_sort_checkbox($columns, get_request_var('sort_column'), get_request_var('sort_direction'), false);

	$sources = array('shipped' => __('Shipped', 'stream'), 'manual' => __('Manual', 'stream'));
	$types   = array('query' => __('Data Query', 'stream'), 'template' => __('Data Template', 'stream'));

	foreach ($rows as $row) {
		form_alternate_row('line' . $row['id'], true);
		form_selectable_cell(filter_value($row['provider'], $filter), $row['id']);
		form_selectable_cell(filter_value($row['graph_template'], $filter, $config['url_path'] . 'graph_templates.php?action=template_edit&id=' . $row['graph_template_id']), $row['id']);
		form_selectable_cell($types[$row['type']], $row['id']);

		// A single class links to Data Streams > Classes; a pattern or a list does not name one
		if ($row['class'] === '') {
			form_selectable_cell('-', $row['id']);
		} elseif (!preg_match('/[\\\\^$*+?()\[\]{}|,\s]/', $row['class'])) {
			form_selectable_cell(filter_value($row['class'], $filter, 'stream_classes.php?reset=true&filter=' . urlencode($row['class'])), $row['id']);
		} else {
			form_selectable_cell(filter_value($row['class'], $filter), $row['id']);
		}

		if ($row['snmp_query_id'] > 0) {
			form_selectable_cell(filter_value($row['source_name'], $filter, $config['url_path'] . 'data_queries.php?action=edit&id=' . $row['snmp_query_id']), $row['id']);
		} else {
			// Each Data Template the graph reads links to its own edit page, as a Data Query does
			form_selectable_cell(implode(', ', array_map(function ($data_template_id, $name) use ($filter, $config) {
				return filter_value($name, $filter, $config['url_path'] . 'data_templates.php?action=template_edit&id=' . $data_template_id);
			}, array_keys($row['data_templates']), $row['data_templates'])), $row['id']);
		}

		form_selectable_cell(stream_status_pill($row['associated'] ? __('Associated', 'stream') : __('Not Associated', 'stream'), $row['associated'] ? 'deviceUp' : 'deviceRecovering'), $row['id'], '', 'center');
		form_selectable_cell($sources[$row['source']] ?? '-', $row['id']);
		form_selectable_cell(number_format_i18n($row['graphs']), $row['id'], '', 'right');
		form_checkbox_cell($row['graph_template'], $row['id']);
		form_end_row();
	}

	if (!cacti_sizeof($rows)) {
		print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($columns) + 1) . "'><em>" . __('No Graph Templates of Stream Data Templates or Stream Data Queries', 'stream') . '</em></td></tr>';
	}

	html_end_box(false);

	if (cacti_sizeof($rows)) {
		print $nav;
	}

	draw_actions_dropdown($stream_template_actions);

	form_end();
}