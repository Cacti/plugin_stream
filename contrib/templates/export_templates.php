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
 * Exports each Stream Device Template from the Cacti database it runs in
 * into its own template file with all its dependencies, using Cacti's own
 * export code, so every file is exactly what Import/Export > Export
 * Templates would produce, named cacti_host_template_<name>.xml as Cacti
 * names it.  Graph template classes, which Cacti 1.2.x cannot store, are
 * copied in from the import file so Cacti 1.3 and later keep them.
 *
 * Run from a Cacti 1.2.32 directory after importing the build output of
 * build_templates.py:
 *
 *   php export_templates.php IMPORT_XML OUTPUT_DIR
 */

// contrib/ is inside the web root; this script only runs from the command line
if (PHP_SAPI !== 'cli') {
	http_response_code(403);

	exit(1);
}

if ($argc == 3 && $argv[1] == '--verify') {
	chdir(getcwd());
	include('./include/cli_check.php');

	exit(stream_verify_device_templates($argv[2]) ? 0 : 1);
}

if ($argc != 3 || !is_dir($argv[2])) {
	fwrite(STDERR, "usage: export_templates.php IMPORT_XML OUTPUT_DIR | --verify EXPORTED_XML\n");
	exit(1);
}

chdir(getcwd());
include('./include/cli_check.php');
include_once($config['library_path'] . '/export.php');

$import = file_get_contents($argv[1]);

if ($import === false) {
	fwrite(STDERR, "Unable to read {$argv[1]}\n");
	exit(1);
}

// The graph template classes of the import file
preg_match_all('/<(hash_00[0-9]{4}[0-9a-f]{32})>\s*<name>[^<]*<\/name>\s*<class>([^<]*)<\/class>/', $import, $classes, PREG_SET_ORDER);

// The device templates in the order the import file defines them
preg_match_all('/<hash_02[0-9]{4}([0-9a-f]{32})>/', $import, $matches);

foreach ($matches[1] as $hash) {
	$template = db_fetch_row_prepared('SELECT id, name FROM host_template WHERE hash = ?', array($hash));

	if (!cacti_sizeof($template)) {
		fwrite(STDERR, "Device Template $hash is not in the database\n");
		exit(1);
	}

	$xml = get_item_xml('host_template', $template['id'], true);

	foreach ($classes as $class) {
		$xml = preg_replace('/(\n\t<' . $class[1] . '>\n\t\t<name>[^<]*<\/name>\n)(?!\t\t<class>)/', '$1' . "\t\t<class>" . $class[2] . "</class>\n", $xml, 1);
	}

	$file = $argv[2] . '/cacti_host_template_' . strtolower(clean_up_file_name($template['name'])) . '.xml';

	if (file_put_contents($file, $xml) === false) {
		fwrite(STDERR, "Unable to write $file\n");
		exit(1);
	}

	printf("%s: %d objects\n", basename($file), preg_match_all('/\n\t<hash_[0-9a-f]{38}>/', $xml));
}

/**
 * Checks that every Device Template in an exported file is associated in the
 * database with exactly the Graph Templates and Data Queries the file lists.
 *
 * @param string $file The exported template XML.
 *
 * @return bool True when all associations match.
 */
function stream_verify_device_templates(string $file): bool {
	$xml = file_get_contents($file);

	preg_match_all('/<hash_02[0-9]{4}([0-9a-f]{32})>\s*<name>([^<]*)<\/name>.*?<graph_templates>([^<]*)<\/graph_templates>\s*<data_queries>([^<]*)<\/data_queries>/s', $xml, $templates, PREG_SET_ORDER);

	$ok = cacti_sizeof($templates) > 0;

	foreach ($templates as $template) {
		$expected = array(
			'graph' => array_filter(array_map(function ($h) { return substr($h, 11); }, explode('|', $template[3]))),
			'query' => array_filter(array_map(function ($h) { return substr($h, 11); }, explode('|', $template[4]))),
		);

		$actual = array(
			'graph' => array_column(db_fetch_assoc_prepared('SELECT gt.hash
				FROM host_template AS ht
				INNER JOIN host_template_graph AS htg
				ON htg.host_template_id = ht.id
				INNER JOIN graph_templates AS gt
				ON gt.id = htg.graph_template_id
				WHERE ht.hash = ?',
				array($template[1])) ?: array(), 'hash'),
			'query' => array_column(db_fetch_assoc_prepared('SELECT sq.hash
				FROM host_template AS ht
				INNER JOIN host_template_snmp_query AS htq
				ON htq.host_template_id = ht.id
				INNER JOIN snmp_query AS sq
				ON sq.id = htq.snmp_query_id
				WHERE ht.hash = ?',
				array($template[1])) ?: array(), 'hash'),
		);

		foreach ($expected as $type => $hashes) {
			sort($hashes);
			sort($actual[$type]);

			if (array_values($hashes) !== $actual[$type]) {
				fwrite(STDERR, "Device Template {$template[2]} has different $type associations in the database\n");
				$ok = false;
			}
		}
	}

	return $ok;
}
