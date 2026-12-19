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

it('exercises the full query install, template import, and receiver health pipeline', function () {
	require_once __DIR__ . '/../../includes/functions.php';
	require_once __DIR__ . '/../../includes/install.php';

	$saved = $GLOBALS['config']['base_path'];
	$base  = sys_get_temp_dir() . '/stream_fullstack_' . getmypid();

	@mkdir($base . '/cli', 0755, true);
	@mkdir($base . '/resource/stream_queries', 0755, true);
	file_put_contents($base . '/cli/import_template.php', '<?php exit(0);');

	$GLOBALS['config']['base_path'] = $base;
	$GLOBALS['__test_db_routes']    = array(array('/FROM data_source_profiles\s+WHERE step = 60/', 3));

	try {
		// 1. Missing queries are detected before install
		expect(stream_missing_query_files())->not->toBeEmpty();

		// 2. Installing queries resolves all missing files
		$copied = stream_install_queries(__DIR__ . '/../../resource/stream_queries', $base . '/resource/stream_queries');
		expect($copied['error'])->toBe('')
			->and($copied['copied'])->toBeGreaterThan(100)
			->and(stream_missing_query_files())->toBe(array());

		// 3. Selective template import succeeds
		$imported = stream_import_templates(PHP_BINARY, 'esphome_node');
		expect($imported['imported'])->toBe(array('cacti_host_template_esphome_node.xml'))
			->and($imported['failed'])->toBe(array());

		// 4. Receiver health alerts pinpoint why a feed is down
		$alerts = stream_receiver_health_alerts(
			array(array('id' => 9, 'name' => 'ESPHome MQTT', 'enabled' => 'on', 'provider_enabled' => 'on', 'method' => 'mqtt', 'auth_method' => 'token', 'token' => '')),
			array(),
			array()
		);
		expect($alerts)->toHaveCount(1)
			->and($alerts[0])->toContain('ESPHome MQTT (Blocked)');
	} finally {
		$GLOBALS['config']['base_path'] = $saved;
		foreach (glob($base . '/resource/stream_queries/*.xml') ?: array() as $f) {
			@unlink($f);
		}
		@rmdir($base . '/resource/stream_queries');
		@rmdir($base . '/resource');
		@unlink($base . '/cli/import_template.php');
		@rmdir($base . '/cli');
		@rmdir($base);
	}
});
