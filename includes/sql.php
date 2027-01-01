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
 * Rows per multi-row statement.  MySQL and MariaDB refuse a prepared
 * statement with more than 65,535 bound values, so the widest write, the 12
 * columns of stream_metrics_last, may not exceed 5,461 rows; a Telegraf batch
 * of 1,000 metrics with ten fields each is 10,000.  1,000 rows also keeps
 * each statement well under max_allowed_packet and its row locks short.
 */
const STREAM_SQL_ROWS = 1000;

/**
 * The bytes a metric's tags, a JSON object, may take in stream_metrics_last,
 * whose tags column is TEXT.  Data query input fields show tags, such as a
 * drive's serial number or a container's image, a container's Compose labels
 * alone pass 255, and some database tables' tags pass 2048.
 */
const STREAM_TAGS_LENGTH = 65535;

/** The bytes of tags kept with each value; the longest tags of a metric with more are left out. */
const STREAM_VALUE_TAGS_LENGTH = 8192;

/** The most bytes of tags one Telegraf batch may store, as every field of a metric is stored with the metric's tags. */
const STREAM_BATCH_TAGS_LENGTH = 67108864;

/**
 * Writes rows with multi-row statements of at most $chunk rows each.  A
 * statement that fails is written again a row at a time, so one row MySQL
 * rejects loses only itself, not the rest of its statement.
 *
 * @param string $prefix The statement up to and including VALUES.
 * @param string $tuple  The placeholder tuple of one row, such as '(?, ?)'.
 * @param array  $rows   The rows, each a list of values for the tuple.
 * @param string $suffix The rest of the statement, such as ON DUPLICATE KEY UPDATE.
 * @param int    $chunk  Rows per statement.
 *
 * @return bool True when every row was written.
 */
function stream_execute_rows(string $prefix, string $tuple, array $rows, string $suffix = '', int $chunk = STREAM_SQL_ROWS): bool {
	$ok = true;

	foreach (array_chunk($rows, max(1, $chunk)) as $part) {
		$params = array();

		foreach ($part as $row) {
			array_push($params, ...array_values($row));
		}

		if (db_execute_prepared($prefix . implode(', ', array_fill(0, cacti_sizeof($part), $tuple)) . $suffix, $params)) {
			continue;
		}

		if (cacti_sizeof($part) == 1) {
			$ok = false;

			continue;
		}

		foreach ($part as $row) {
			if (!db_execute_prepared($prefix . $tuple . $suffix, array_values($row))) {
				$ok = false;
			}
		}
	}

	return $ok;
}