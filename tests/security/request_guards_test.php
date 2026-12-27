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
 * Pages and scripts that change state or run outside Cacti's request
 * handling: these cannot be run here, so their guards are checked in the
 * source.
 */

require_once dirname(__DIR__, 2) . '/includes/functions.php';

it('reorders Device Rules only on a POST, which Cacti\'s CSRF protection covers', function () {
	$source = plugin_test_read_source('stream_rules.php');

	expect($source)->toMatch("/case 'move_down':\s*\/\/[^\n]*\n\s*if \(stream_request_is_post\(\)\) \{\s*rule_move\(/");
	expect($source)->not->toContain("stream_rules.php?action=move_");
	expect($source)->toContain('__csrf_magic: csrfMagicToken');
});

it('runs the save and bulk actions of the admin pages only on a POST', function () {
	foreach (array('stream_providers.php', 'stream_receivers.php', 'stream_rules.php', 'stream_api_keys.php') as $page) {
		expect(plugin_test_read_source($page))->toMatch("/case 'save':\s*case 'actions':\s*\/\/[^\n]*\n\s*if \(!stream_request_is_post\(\)\) \{/");
	}

	foreach (array('stream_templates.php', 'stream_metrics_inbound.php') as $page) {
		expect(plugin_test_read_source($page))->toMatch("/case 'actions':\s*\/\/[^\n]*\n\s*if \(!stream_request_is_post\(\)\) \{/");
	}
});

it('keeps no copy of a newly typed API Key in the session', function () {
	$source = plugin_test_read_source('stream_receivers.php');

	expect(strpos($source, "unset(\$_SESSION[defined('SESS_FIELD_VALUES') ? SESS_FIELD_VALUES : 'sess_field_values']['token']);"))
		->not->toBeFalse()
		->toBeGreaterThan(strpos($source, "form_input_validate(\$token, 'token'"));
});

it('purges metrics only on a POST that carries the CSRF token', function () {
	foreach (array('stream_devices.php', 'stream_metrics.php') as $page) {
		$source = plugin_test_read_source($page);

		if ($page == 'stream_devices.php') {
			// Both purges refuse anything but a POST before they delete, and answer the dialog that waits for them
			expect($source)->toMatch("/case 'purge':\s*case 'purge_sender':(?:(?!stream_metrics_purge).)*if \(!stream_request_is_post\(\)\) \{[^}]*exit;\s*\}\s*if \(get_request_var\('action'\) == 'purge'\) \{\s*stream_metrics_purge\(\);\s*\} else \{\s*stream_sender_purge_request\(\);/s");
		} else {
			expect($source)->toMatch("/case 'purge':\s*\/\/[^\n]*\n\s*if \(stream_request_is_post\(\)\) \{\s*stream_metrics_purge\(\);/");
		}

		expect($source)->not->toContain('action=purge');
		expect($source)->toContain('__csrf_magic: csrfMagicToken');
	}
});

it('loads the receiver service only from a real Cacti tree holding the plugin', function () {
	foreach (array('service/stream-receiver', 'service/stream-receiver-freebsd') as $script) {
		$source = plugin_test_read_source($script);

		expect($source)->toContain("is_file(\$base . '/plugins/stream/includes/privileges.php')");
		expect($source)->not->toMatch('/file_exists\(\$cacti_base\) \|\| is_dir/');
		expect($source)->not->toMatch("/' -q ' \. (\\\$cacti_base|__FILE__)/");
	}
});

it('runs export_templates.php only from the command line', function () {
	$source = plugin_test_read_source('contrib/templates/export_templates.php');

	expect(strpos($source, "PHP_SAPI !== 'cli'"))->not->toBeFalse()->toBeLessThan(strpos($source, 'cli_check.php'));
});

it('removes the vendor tree and Composer files earlier versions shipped', function () {
	$manifest = json_decode(plugin_test_read_source('manifest.json'), true);

	expect($manifest['tombstones'])->toContain('vendor/')->toContain('composer.json')->toContain('composer.lock');
});

it('deletes only from tables that exist when a provider is deleted', function () {
	expect(plugin_test_read_source('stream_providers.php'))->not->toContain('stream_templates WHERE');
});

it('names no form field method or action, which would shadow the form\'s own property and stop the page from rendering', function () {
	foreach (glob(dirname(__DIR__, 2) . '/stream_*.php') as $file) {
		expect(plugin_test_read_source(basename($file)))->not->toMatch("/^\t*'(method|action)'\s*=>\s*array\(/m");
	}
});

it('ends every anchored form validation pattern at the end of the value', function () {
	// form_input_validate() wraps a pattern in "/.../" with no modifiers, where a
	// final "$" also matches before a trailing newline; "\z" does not
	$loose = array();

	foreach (array('setup.php', 'stream_providers.php', 'stream_receivers.php', 'stream_rules.php') as $page) {
		if (preg_match_all("/form_input_validate\((?:[^;]*?),\s*'(\^[^']*)'/", plugin_test_read_source($page), $found)) {
			foreach ($found[1] as $pattern) {
				if (str_ends_with($pattern, '$')) {
					$loose[] = "$page: $pattern";
				}
			}
		}
	}

	expect($loose)->toBe(array())
		->and(stream_receiver_token_pattern('http'))->toEndWith('\z')
		->and(stream_receiver_token_pattern('mqtt'))->toEndWith('\z');
});
