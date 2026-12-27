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
 * Copies the plugin's Stream Data Query files into Cacti's
 * resource/stream_queries directory, where its Device Templates look for
 * them, until they ship with Cacti.  Files already there with the same
 * contents are left alone.
 *
 * @param string $source The plugin's resource/stream_queries directory.
 * @param string $target Cacti's resource/stream_queries directory.
 *
 * @return array 'copied' (files written) and 'error' (empty, or why the
 *               files could not be copied).
 */
function stream_install_queries(string $source, string $target): array {
	$files = glob($source . '/*.xml') ?: array();

	if (!cacti_sizeof($files)) {
		return array('copied' => 0, 'error' => '');
	}

	if (!is_dir($target) && (!is_writable(dirname($target)) || !@mkdir($target, 0755))) {
		return array('copied' => 0, 'error' => sprintf('%s cannot be created', $target));
	}

	if (!is_writable($target)) {
		return array('copied' => 0, 'error' => sprintf('%s is not writable', $target));
	}

	$copied = 0;

	foreach ($files as $file) {
		$dest = $target . '/' . basename($file);

		if (is_file($dest) && md5_file($dest) === md5_file($file)) {
			continue;
		}

		// A directory or read-only file in the way is reported, as copy() over it would only warn
		if (is_dir($dest) || (is_file($dest) && !is_writable($dest)) || !@copy($file, $dest)) {
			return array('copied' => $copied, 'error' => sprintf('%s cannot be written', $dest));
		}

		$copied++;
	}

	return array('copied' => $copied, 'error' => '');
}

/**
 * The Data Source Profile to import the Device Templates with: the one with
 * a one minute step, which they are built for, else 0 for the system
 * default.
 *
 * @return int The profile id, or 0.
 */
function stream_import_profile_id(): int {
	return (int) db_fetch_cell('SELECT id
		FROM data_source_profiles
		WHERE step = 60
		ORDER BY `default` DESC, id
		LIMIT 1');
}

/**
 * Imports Device Templates the plugin ships, one file at a time, with
 * Cacti's own import_template.php, and records each file imported so an
 * upgrade knows which ones are new or changed.  Run by
 * stream_import_templates.php in the background after the plugin is
 * installed or upgraded.
 *
 * @param string     $php   The PHP binary.
 * @param array|null $files The template files, or null for all of them.
 *
 * @return array 'imported' and 'failed', the file names.
 */
function stream_import_templates(string $php, ?array $files = null): array {
	global $config;

	$profile = stream_import_profile_id();
	$result  = array('imported' => array(), 'failed' => array());

	foreach ($files ?? stream_template_files() as $file) {
		$command = escapeshellarg($php) . ' -q ' . escapeshellarg($config['base_path'] . '/cli/import_template.php') .
			' --filename=' . escapeshellarg($file) .
			($profile > 0 ? ' --profile-id=' . $profile : ' --with-profile');

		// An upgrade can replace the XML while the child is importing it.
		$md5    = md5_file($file);
		$output = array();
		$code   = 0;

		exec($command . ' 2>&1', $output, $code);

		if ($code == 0) {
			$result['imported'][] = basename($file);

			stream_push_template_gprints($file);

			set_config_option(stream_template_setting($file), $md5);
		} else {
			$result['failed'][] = basename($file);

			cacti_log(sprintf('WARNING: Stream could not import %s: %s', basename($file), implode(' ', array_slice($output, -3))), false, 'STREAM');
		}
	}

	return $result;
}

/**
 * Gives the graphs of a template file's Graph Templates the GPRINT presets
 * of their template items.  Cacti's import updates the Graph Templates but
 * not the graphs made from them, so legend formats a new version changes
 * would reach only graphs created after it.  A templated graph item takes
 * its preset from its template item, as saving the Graph Template would
 * push it, unless a Graph Item Input binds the item's gprint_id: each graph
 * then keeps its own, as Cacti keeps the values of bound columns.
 *
 * @param string $file The template file.
 *
 * @return void
 */
function stream_push_template_gprints(string $file): void {
	preg_match_all('/^\t<hash_00[0-9]{4}([0-9a-f]{32})>/m', (string) file_get_contents($file), $matches);

	$hashes = array_values(array_unique($matches[1]));

	if (!cacti_sizeof($hashes)) {
		return;
	}

	db_execute_prepared('UPDATE graph_templates_item AS gi
		INNER JOIN graph_templates_item AS ti
		ON ti.id = gi.local_graph_template_item_id
		INNER JOIN graph_templates AS gt
		ON gt.id = ti.graph_template_id
		SET gi.gprint_id = ti.gprint_id
		WHERE gi.local_graph_id > 0
		AND ti.local_graph_id = 0
		AND gi.gprint_id != ti.gprint_id
		AND NOT EXISTS (
			SELECT 1
			FROM graph_template_input_defs AS gtid
			INNER JOIN graph_template_input AS gtin
			ON gtin.id = gtid.graph_template_input_id
			WHERE gtid.graph_template_item_id = ti.id
			AND gtin.column_name = \'gprint_id\'
		)
		AND gt.hash IN (' . implode(', ', array_fill(0, cacti_sizeof($hashes), '?')) . ')',
		$hashes);
}

/**
 * The Device Template files the plugin ships.
 *
 * @param string $dir The templates directory, the plugin's by default.
 *
 * @return array The paths.
 */
function stream_template_files(string $dir = ''): array {
	return glob(($dir != '' ? $dir : dirname(__DIR__) . '/templates') . '/cacti_host_template_*.xml') ?: array();
}

/**
 * The setting that holds the checksum of a template file last imported.
 *
 * @param string $file The template file.
 *
 * @return string The setting name.
 */
function stream_template_setting(string $file): string {
	return 'stream_template_md5_' . preg_replace('/^cacti_host_template_|\.xml$/', '', basename($file));
}

/**
 * Tells whether Cacti lacks any Device, Graph or Data Template, Data Query
 * or CDEF of a template file, by the hashes the file gives them.
 *
 * @param string $file The template file.
 *
 * @return bool True when one is missing.
 */
function stream_template_missing(string $file): bool {
	$tables = array('00' => 'graph_templates', '01' => 'data_template', '02' => 'host_template', '04' => 'snmp_query', '05' => 'cdef');

	// The objects the file defines are its top level elements; <items> lists of graph items also use hash_00
	preg_match_all('/^\t<hash_(0[0-5])[0-9]{4}([0-9a-f]{32})>/m', (string) file_get_contents($file), $matches, PREG_SET_ORDER);

	$wanted = array();

	foreach ($matches as $match) {
		if (isset($tables[$match[1]])) {
			$wanted[$match[1]][$match[2]] = true;
		}
	}

	foreach ($wanted as $code => $hashes) {
		$hashes = array_keys($hashes);
		$found  = db_fetch_assoc_prepared('SELECT hash
			FROM ' . $tables[$code] . '
			WHERE hash IN (' . implode(', ', array_fill(0, cacti_sizeof($hashes), '?')) . ')',
			$hashes);

		if (cacti_sizeof(array_diff($hashes, array_column(is_array($found) ? $found : array(), 'hash')))) {
			return true;
		}
	}

	return false;
}

/**
 * The template files an upgrade has to import: those new or changed since
 * they were last imported.  A file never recorded, as on installs from
 * before files were recorded, is imported only when Cacti lacks one of its
 * templates, so templates an administrator changed are not replaced
 * without need; the others are recorded as imported.
 *
 * @param string $dir The templates directory, the plugin's by default.
 *
 * @return array The paths.
 */
function stream_templates_pending(string $dir = ''): array {
	$pending = array();

	foreach (stream_template_files($dir) as $file) {
		$md5      = md5_file($file);
		$recorded = read_config_option(stream_template_setting($file), true);

		if ($recorded == $md5) {
			continue;
		}

		if ($recorded == '' && !stream_template_missing($file)) {
			set_config_option(stream_template_setting($file), $md5);

			continue;
		}

		$pending[] = $file;
	}

	return $pending;
}

/**
 * Starts importing the Device Templates in the background, as importing all
 * of them takes longer than a page should.
 *
 * @param bool $pending True to import only the new or changed templates.
 *
 * @return bool False when Cacti's PHP binary is not set.
 */
function stream_import_templates_start(bool $pending = false): bool {
	global $config;

	$php = read_config_option('path_php_binary');

	if ($php == '' || !is_executable($php)) {
		return false;
	}

	// The importer clears this marker when it finishes.
	set_config_option('stream_template_import', time());

	exec_background($php, '-q ' . escapeshellarg($config['base_path'] . '/plugins/stream/stream_import_templates.php') . ($pending ? ' --pending' : ''));

	return true;
}

/**
 * Copies the Stream Data Query files into Cacti's resource directory,
 * telling the administrator when they cannot be copied.
 *
 * @return void
 */
function stream_install_query_files(): void {
	global $config;

	$queries = stream_install_queries($config['base_path'] . '/plugins/stream/resource/stream_queries', $config['base_path'] . '/resource/stream_queries');

	if ($queries['error'] != '') {
		cacti_log('WARNING: Stream could not copy its Stream Data Query files: ' . $queries['error'], false, 'STREAM');

		raise_message('stream_queries', stream_message_text(__('The Stream Data Query files could not be copied to Cacti\'s resource/stream_queries directory (%s).  Copy them from plugins/stream/resource/stream_queries by hand, as the README describes.', $queries['error'], 'stream')), MESSAGE_LEVEL_WARN);
	} elseif ($queries['copied'] > 0) {
		cacti_log(sprintf('NOTE: Stream copied %d Stream Data Query files to resource/stream_queries', $queries['copied']), false, 'STREAM');
	}
}

/**
 * Prepares a new install for use: copies the Stream Data Query files into
 * Cacti's resource directory and imports the Device Templates in the
 * background, telling the administrator what happens.
 *
 * @return void
 */
function stream_install_resources(): void {
	stream_install_query_files();

	if (stream_import_templates_start()) {
		raise_message('stream_import', __('The Stream Device Templates are being imported in the background.  They appear under Templates > Device in a few minutes, and the Cacti log tells when the import ends.', 'stream'), MESSAGE_LEVEL_INFO);
	} else {
		raise_message('stream_import', __('The Stream Device Templates were not imported, as the PHP Binary Path under Settings > Paths is not set.  Import them from plugins/stream/templates, as the README describes.', 'stream'), MESSAGE_LEVEL_WARN);
	}
}

/**
 * Brings an upgraded install's resources up to date: copies new and changed
 * Stream Data Query files into Cacti and imports, in the background, the
 * Device Templates that are new or changed.  The Stream poller then
 * associates their Graph Templates and creates the graphs.
 *
 * @return void
 */
function stream_upgrade_resources(): void {
	stream_install_query_files();

	$pending = stream_templates_pending();

	if (!cacti_sizeof($pending)) {
		return;
	}

	// The active worker may already have selected its files before this upgrade.
	if ((int) read_config_option('stream_template_import', true) > time() - 3600) {
		set_config_option('stream_template_recheck', 'on');

		return;
	}

	$names = implode(', ', array_map('basename', $pending));

	if (stream_import_templates_start(true)) {
		cacti_log(sprintf('NOTE: Stream is importing %d new or changed Device Templates in the background: %s', cacti_sizeof($pending), $names), false, 'STREAM');
	} else {
		cacti_log(sprintf('WARNING: Stream could not import its new or changed Device Templates (%s), as the PHP Binary Path is not set', $names), false, 'STREAM');

		raise_message('stream_import', __('The new or changed Stream Device Templates were not imported, as the PHP Binary Path under Settings > Paths is not set.  Import them from plugins/stream/templates, as the README describes.', 'stream'), MESSAGE_LEVEL_WARN);
	}
}

/**
 * Recheck the hashes once on the main poller after an overlapping import.
 * The upgrade lock protects the handoff from another upgrade or poller.
 */
function stream_recheck_templates(): void {
	if (read_config_option('stream_template_recheck', true) != 'on' || !stream_lock('upgrade', 'cacti_stream_upgrade', 0, 3600)) {
		return;
	}

	try {
		if (read_config_option('stream_template_recheck', true) != 'on' || (int) read_config_option('stream_template_import', true) > time() - 3600) {
			return;
		}

		set_config_option('stream_template_recheck', '');
		stream_upgrade_resources();
	} finally {
		stream_unlock('cacti_stream_upgrade');
	}
}
