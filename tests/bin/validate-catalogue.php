<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Validates the Stream data source catalogue documents against the        |
 | format in catalogue/README.md. Pass document paths to check only those, |
 | otherwise every catalogue/*.json is checked. Non-zero exit on errors.   |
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
