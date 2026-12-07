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
 * Senders choose their host, class, instance, field and tag names, so the
 * pages that list them must escape them.  form_selectable_cell() prints its
 * contents as HTML; form_selectable_ecell() escapes them.
 */

dataset('sender_named_columns', array(
	array('stream_metrics.php', '$m', array('dstype', 'class', 'class_index', 'field', 'tags', 'value')),
	array('stream_devices.php', '$h', array('host_tags', 'class_names')),
));

it('escapes the sender named columns of the Metrics and Devices pages', function (string $page, string $row, array $columns) {
	$source = plugin_test_read_source($page);

	foreach ($columns as $column) {
		$raw = '/form_selectable_cell\(\s*(ucfirst\()?' . preg_quote($row . "['" . $column . "']", '/') . '/';

		expect(preg_match($raw, $source))->toBe(0, $page . ' prints ' . $column . ' unescaped');
	}
})->with('sender_named_columns');
