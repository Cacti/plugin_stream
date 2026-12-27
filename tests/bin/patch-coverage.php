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
 * Report line coverage for the lines a branch changes.
 *
 * Whole-file coverage is not a useful gate here: most of the plugin only runs
 * inside a live Cacti, so the repository figure would sit near zero no matter
 * how well a change is tested.  What a reviewer wants to know is whether the
 * lines this branch adds are exercised, which is what this measures.
 *
 * Usage: php tests/bin/patch-coverage.php <clover.xml> <base-ref> [min-percent]
 *
 * Exits 1 if coverage is below the threshold, 2 on bad input.
 */

if ($argc < 3) {
	fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> [min-percent]\n");

	exit(2);
}

$clover_path = $argv[1];
$base_ref    = $argv[2];
$minimum     = isset($argv[3]) ? (float) $argv[3] : 100.0;

if (!is_readable($clover_path)) {
	fwrite(STDERR, "cannot read coverage report: $clover_path\n");

	exit(2);
}

/**
 * Line numbers each measured file changed, keyed by repository-relative path.
 *
 * Only added and modified lines count. Deletions have nothing left to cover,
 * and context lines were not part of this change.
 *
 * Paths stay repository-relative so the report can be produced in a container
 * and evaluated on the host, where the absolute paths differ.
 *
 * @param string $base_ref Git ref to diff against.
 *
 * @return array<string, array<int, bool>>
 */
function changed_lines($base_ref) {
	$command = 'git diff --no-ext-diff --unified=0 --no-color --diff-filter=AM ' . escapeshellarg($base_ref) . '...HEAD -- "*.php"';
	$output  = [];
	$status  = 0;

	$last_line = exec($command, $output, $status);

	if ($last_line === false || $status !== 0) {
		fwrite(STDERR, "git diff failed\n");

		exit(2);
	}

	$diff = implode("\n", $output);

	$changed = [];
	$file    = null;

	foreach (explode("\n", $diff) as $line) {
		if (strncmp($line, '+++ b/', 6) === 0) {
			$file           = substr($line, 6);

			if (strncmp($file, 'tests/', 6) === 0) {
				$file = null;

				continue;
			}

			$changed[$file] = [];
		} elseif (strncmp($line, '@@', 2) === 0 && $file !== null) {
			if (preg_match('/\+(\d+)(?:,(\d+))?/', $line, $match)) {
				$start = (int) $match[1];
				$count = isset($match[2]) ? (int) $match[2] : 1;

				for ($i = 0; $i < $count; $i++) {
					$changed[$file][$start + $i] = true;
				}
			}
		}
	}

	return $changed;
}

$changed = changed_lines($base_ref);
$clover  = simplexml_load_file($clover_path);

if ($clover === false) {
	fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

	exit(2);
}

$covered  = 0;
$total    = 0;
$missing  = [];
$measured = [];

foreach ($clover->xpath('//file') as $file) {
	$path     = (string) $file['name'];
	$relative = null;

	foreach (array_keys($changed) as $candidate) {
		if ($path === $candidate || substr($path, -strlen('/' . $candidate)) === '/' . $candidate) {
			$relative = $candidate;

			break;
		}
	}

	if ($relative === null) {
		continue;
	}

	$measured[$relative] = true;

	foreach ($file->line as $line) {
		$number = (int) $line['num'];

		// Only statement lines are measurable; method markers double-count.
		if ((string) $line['type'] !== 'stmt' || !isset($changed[$relative][$number])) {
			continue;
		}

		$total++;

		if ((int) $line['count'] > 0) {
			$covered++;
		} else {
			$missing[] = $relative . ':' . $number;
		}
	}
}

/*
 * Production PHP entry points that cannot safely be loaded into the isolated
 * unit process (CLI/daemon/web entry points that chdir + include auth.php,
 * do pcntl signal handling, or execute at the top level) belong here, each
 * with a one-line justification. Keep the exception explicit: any newly
 * changed production PHP file must either appear in Clover or be added here.
 *
 * Empty by default; add entries per repository as the need arises.
 */
$unmeasured_allowlist = [
	'includes/database.php',  // install/upgrade schema bootstrap; require_once's the live Cacti library, only runs during a real install/upgrade
	'global.php',             // plugin bootstrap loaded by Cacti core on page load; not isolable in the unit process
	'poller_stream.php',      // CLI poller entry point (require cli_check.php); not loadable in the isolated unit process
	'stream.php',             // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_devices.php',     // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_metrics.php',     // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_metrics_inbound.php', // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_classes.php',     // web UI entry point (chdir + require auth.php); its data comes from includes/classes.php, which the unit tests cover
	'stream_providers.php',   // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_receivers.php',   // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_templates.php',   // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_data_sources.php', // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_rules.php',       // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_api_keys.php',    // web UI entry point (chdir + require auth.php); not loadable in the isolated unit process
	'stream_dashboard.php',   // web UI entry point (chdir + require auth.php); its cards are rendered by StreamDashboardTest through includes/dashboard.php
	'stream_import_templates.php', // CLI entry point (require cli_check.php); not loadable in the isolated unit process
	'index.php',              // directory placeholder that only redirects; no logic
	'locales/index.php',      // directory placeholder that only redirects; no logic
	'locales/LC_MESSAGES/index.php', // directory placeholder that only redirects; no logic
	'service/index.php',      // directory placeholder that only redirects; no logic
	'css/index.php',          // directory placeholder that only redirects; no logic
	'js/index.php',           // directory placeholder that only redirects; no logic
	'docs/index.php',         // directory placeholder that only redirects; no logic
	'docs/images/index.php',  // directory placeholder that only redirects; no logic
	'contrib/templates/export_templates.php', // template build tool, run by build_templates.sh inside a scratch Cacti
	'stream_receiver.php',    // receiver daemon entry point; not loadable in the isolated unit process
	'examples/receiver.php',  // example script; not part of the runtime plugin
];
$unmeasured            = array_values(array_diff(array_keys($changed), array_keys($measured)));
$unexpected_unmeasured = array_values(array_diff($unmeasured, $unmeasured_allowlist));

if ($unmeasured !== []) {
	print "Changed production PHP files absent from Clover:\n  " . implode("\n  ", $unmeasured) . "\n";
}

if ($unexpected_unmeasured !== []) {
	print "FAIL: changed production PHP files are not measured or allowlisted:\n  "
		. implode("\n  ", $unexpected_unmeasured) . "\n";

	exit(1);
}

if ($total === 0) {
	print "Patch coverage: no measured lines changed.\n";

	exit(0);
}

$percent = ($covered / $total) * 100;

printf("Patch coverage: %.2f%% (%d/%d lines)\n", $percent, $covered, $total);

if ($missing !== []) {
	print "Uncovered changed lines:\n  " . implode("\n  ", $missing) . "\n";
}

if ($percent + 0.005 < $minimum) {
	printf("FAIL: below the %.2f%% minimum.\n", $minimum);

	exit(1);
}

exit(0);
