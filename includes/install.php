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
 * Imports every Device Template the plugin ships, one file at a time, with
 * Cacti's own import_template.php.  Run by stream_import_templates.php in
 * the background after the plugin is installed.
 *
 * @param string $php    The PHP binary.
 * @param string $filter Optional substring filter for template filenames.
 *
 * @return array 'imported' and 'failed', the file names.
 */
function stream_import_templates(string $php, string $filter = ''): array {
	global $config;

	$profile = stream_import_profile_id();
	$result  = array('imported' => array(), 'failed' => array());

	foreach (glob(dirname(__DIR__) . '/templates/cacti_host_template_*.xml') ?: array() as $file) {
		$name = basename($file);

		if ($filter !== '' && stripos($name, $filter) === false) {
			continue;
		}

		$command = escapeshellarg($php) . ' -q ' . escapeshellarg($config['base_path'] . '/cli/import_template.php') .
			' --filename=' . escapeshellarg($file) .
			($profile > 0 ? ' --profile-id=' . $profile : ' --with-profile');

		$output = array();
		$code   = 0;

		exec($command . ' 2>&1', $output, $code);

		if ($code == 0) {
			$result['imported'][] = $name;
		} else {
			$result['failed'][] = $name;

			cacti_log(sprintf('WARNING: Stream could not import %s: %s', $name, implode(' ', array_slice($output, -3))), false, 'STREAM');
		}
	}

	return $result;
}

/**
 * Starts importing the Device Templates in the background, as importing all
 * of them takes longer than a page should.
 *
 * @param string $filter Optional substring filter for template filenames.
 *
 * @return bool False when Cacti's PHP binary is not set.
 */
function stream_import_templates_start(string $filter = ''): bool {
	global $config;

	$php = read_config_option('path_php_binary');

	if ($php == '' || !is_executable($php)) {
		return false;
	}

	// Install and upgrade can run under different OS users. A second worker may
	// mistake a live importer for a dead PID. Only suppress the launch while
	// its registration and its database connection are both still active.
	if (db_column_exists('processes', 'connection_id') && db_fetch_cell_prepared('SELECT 1
		FROM processes AS p
		INNER JOIN information_schema.PROCESSLIST AS c ON c.ID = p.connection_id
		WHERE p.tasktype = ? AND p.taskname = ? AND p.taskid = ?
		AND UNIX_TIMESTAMP(p.started) + p.timeout >= UNIX_TIMESTAMP()',
		array('stream', 'import_templates', 0))) {
		return true;
	}

	// Older schemas and stale registrations still go through the worker's registry check.
	$args = '-q ' . escapeshellarg($config['base_path'] . '/plugins/stream/stream_import_templates.php');

	if ($filter !== '') {
		$args .= ' --template=' . escapeshellarg($filter);
	}

	exec_background($php, $args);

	return true;
}

/**
 * Prepares a new install for use: copies the Stream Data Query files into
 * Cacti's resource directory and imports the Device Templates in the
 * background, telling the administrator what happens.
 *
 * @return void
 */
function stream_install_resources(): void {
	global $config;

	$queries = stream_install_queries($config['base_path'] . '/plugins/stream/resource/stream_queries', $config['base_path'] . '/resource/stream_queries');

	if ($queries['error'] != '') {
		cacti_log('WARNING: Stream could not copy its Stream Data Query files: ' . $queries['error'], false, 'STREAM');

		raise_message('stream_queries', stream_message_text(__('The Stream Data Query files could not be copied to Cacti\'s resource/stream_queries directory (%s).  Copy them from plugins/stream/resource/stream_queries by hand, as the README describes.', $queries['error'], 'stream')), MESSAGE_LEVEL_WARN);
	}

	if (stream_import_templates_start()) {
		raise_message('stream_import', __('The Stream Device Templates are being imported in the background.  They appear under Templates > Device in a few minutes, and the Cacti log tells when the import ends.', 'stream'), MESSAGE_LEVEL_INFO);
	} else {
		raise_message('stream_import', __('The Stream Device Templates were not imported, as the PHP Binary Path under Settings > Paths is not set.  Import them from plugins/stream/templates, as the README describes.', 'stream'), MESSAGE_LEVEL_WARN);
	}
}
