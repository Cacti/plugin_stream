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

it('never passes a literal to db_check_reconnect in the receiver service scripts', function () {
	$scripts = array(
		__DIR__ . '/../../service/stream-receiver',
		__DIR__ . '/../../service/stream-receiver-freebsd',
	);

	foreach ($scripts as $script) {
		$source = file_get_contents($script);

		expect($source)->not->toBeFalse()
			->and($source)->toContain('db_check_reconnect($')
			->and($source)->not->toMatch('/db_check_reconnect\s*\(\s*(?:false|true|null|\d+)/i');
	}
});
