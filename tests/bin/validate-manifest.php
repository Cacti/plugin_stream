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

$root         = dirname(__DIR__, 2);
$manifestPath = $root . '/manifest.json';

if (!is_readable($manifestPath)) {
	fwrite(STDERR, "manifest.json not found at plugin root\n");
	exit(1);
}

$manifest = json_decode((string) file_get_contents($manifestPath), true);

if (!is_array($manifest) || !isset($manifest['expected']) || !is_array($manifest['expected'])) {
	fwrite(STDERR, "manifest.json is missing a valid 'expected' array\n");
	exit(1);
}

$whitelist    = isset($manifest['whitelist']) && is_array($manifest['whitelist']) ? $manifest['whitelist'] : [];
$whitelistTop = [];

foreach ($whitelist as $entry) {
	$entry = trim((string) $entry, '/');

	if ($entry !== '') {
		$whitelistTop[explode('/', $entry)[0]] = true;
	}
}

$actual = [];

foreach (scandir($root) as $entry) {
	if ($entry === '.' || $entry === '..' || $entry === 'tests' || $entry === 'phpunit.xml') {
		continue;
	}

	if (strncmp($entry, '.git', 4) === 0 || strncmp($entry, '.md', 3) === 0 || isset($whitelistTop[$entry])) {
		continue;
	}

	$actual[] = is_dir($root . '/' . $entry) ? $entry . '/' : $entry;
}

$expected = $manifest['expected'];
sort($actual);
sort($expected);

$missing = array_values(array_diff($expected, $actual));
$extra   = array_values(array_diff($actual, $expected));

if ($missing === [] && $extra === []) {
	echo "manifest.json 'expected' matches the plugin tree.\n";
	exit(0);
}

if ($missing !== []) {
	fwrite(STDERR, "manifest.json lists 'expected' entries that are missing on disk:\n  " . implode("\n  ", $missing) . "\n");
}

if ($extra !== []) {
	fwrite(STDERR, "Plugin tree has top-level entries not in manifest.json 'expected'\n(add them to 'expected', or record them under 'tombstones'/'whitelist'):\n  " . implode("\n  ", $extra) . "\n");
}

exit(1);
