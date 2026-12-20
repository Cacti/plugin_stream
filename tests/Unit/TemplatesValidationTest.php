<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

it('ships only host templates and stream queries that pass validation', function () {
	$script = __DIR__ . '/../bin/validate-templates.php';
	$output = array();
	$code   = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $code);

	expect($code)->toBe(0, implode("\n", $output))
		->and(implode("\n", $output))->toContain('Templates OK');
});

it('filters imported device templates when a template filter is given', function () {
	require_once __DIR__ . '/../../includes/install.php';

	$base        = sys_get_temp_dir() . '/stream_filter_' . getmypid();
	$saved       = $GLOBALS['config']['base_path'];
	$savedConfig = $GLOBALS['__test_config'] ?? null;
	$savedCalls  = $GLOBALS['__test_db_calls'] ?? null;
	$savedRoutes = $GLOBALS['__test_db_routes'] ?? null;
	$savedColumns = $GLOBALS['__test_columns'] ?? null;

	@mkdir($base . '/cli', 0755, true);
	file_put_contents($base . '/cli/import_template.php', '<?php exit(0);');

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_config']       = array('path_php_binary' => PHP_BINARY);
	$GLOBALS['__test_db_calls']     = array();
	$GLOBALS['__test_db_routes']    = array(array('/FROM data_source_profiles\s+WHERE step = 60/', 3));

	try {
		$result = stream_import_templates(PHP_BINARY, 'sparkplug_b_device');

		expect($result['imported'])->toBe(array('cacti_host_template_sparkplug_b_device.xml'))
			->and($result['failed'])->toBe(array());

		// Install started an importer and the upgrade hook runs before it ends.
		$GLOBALS['__test_columns']['processes.connection_id'] = true;
		$GLOBALS['__test_db_routes'][] = array('/FROM processes/', 1);
		expect(stream_import_templates_start('sparkplug_b_device'))->toBeTrue();
		expect(array_column($GLOBALS['__test_db_calls'], 'fn'))->not->toContain('exec_background');

		// The connection disappeared, even though the registration may remain.
		array_pop($GLOBALS['__test_db_routes']);
		$GLOBALS['__test_db_routes'][] = array('/FROM processes/', 0);
		expect(stream_import_templates_start('sparkplug_b_device'))->toBeTrue();

		$background = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
			return $call['fn'] === 'exec_background';
		}));

		expect($background)->toHaveCount(1)
			->and($background[0]['args'])->toContain('--template=')
			->and($background[0]['args'])->toContain('sparkplug_b_device');
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		$GLOBALS['__test_config']       = $savedConfig;
		$GLOBALS['__test_db_calls']     = $savedCalls;
		$GLOBALS['__test_db_routes']    = $savedRoutes;
		$GLOBALS['__test_columns']      = $savedColumns;
		@unlink($base . '/cli/import_template.php');
		@rmdir($base . '/cli');
		@rmdir($base);
	}
});
