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

require_once dirname(__DIR__, 2) . '/includes/catalogue.php';

$files = array_slice($argv, 1);

if (!count($files)) {
	$files = glob(stream_catalogue_directory() . '/*.json') ?: [];
}

$failed = false;

foreach ($files as $file) {
	$provider = basename($file, '.json');
	$document = json_decode((string) @file_get_contents($file), true);

	if (!is_array($document)) {
		fwrite(STDERR, "$file: not a readable JSON document\n");
		$failed = true;

		continue;
	}

	$errors = stream_catalogue_validate($document, $provider);

	foreach ($errors as $error) {
		fwrite(STDERR, "$file: $error\n");
	}

	if (count($errors)) {
		$failed = true;
	} else {
		$classes = count($document['classes']);
		$fields  = array_sum(array_map(function ($class) {
			return count($class['fields']);
		}, $document['classes']));

		print "$file: OK ($classes classes, $fields fields)\n";
	}
}

exit($failed ? 1 : 0);
