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


it('does not log broker credentials and still authenticates with them', function () {
	$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
	$nodes = $parser->parse(file_get_contents(__DIR__ . '/../../stream_receiver.php'));
	$functions = array_filter($nodes, static function ($node) {
		return $node instanceof PhpParser\Node\Stmt\Function_
			&& in_array($node->name->toString(), array('start_mqtt_receiver', 'debug'), true);
	});
	$source = (new PhpParser\PrettyPrinter\Standard())->prettyPrintFile(array_values($functions));
	$file = tempnam(sys_get_temp_dir(), 'stream-debug-test-');
	try {
		file_put_contents($file, $source);
		require_once $file;
	} finally {
		unlink($file);
	}

	// The receiver subscribes to the topic filters iot.php works out, and reads its Authentication Method with functions.php
	require_once __DIR__ . '/../../includes/iot.php';
	require_once __DIR__ . '/../../includes/functions.php';

	if (!class_exists('MqttClient', false)) {
		class MqttClient {
			public function __construct($server, $port, $id) {}
			public function connect($settings, $clean) { $GLOBALS['receiver_test_credentials'] = array($settings->username, $settings->password); }
			public function subscribe($topic, $callback) {}
			public function registerLoopEventHandler($callback) {}
			public function loop($block) {}
			public function disconnect() {}
		}
		class ConnectionSettings {
			public $username;
			public $password;
			public function setUsername($username) { $this->username = $username; return $this; }
			public function setPassword($password) { $this->password = $password; return $this; }
		}
	}
	$GLOBALS['debug'] = true;
	$GLOBALS['reload'] = false;
	$GLOBALS['taskname'] = 'test';
	$GLOBALS['config']['poller_id'] = 1;
	$receiver = array('id' => 1, 'server' => 'broker.invalid', 'port' => 1883, 'username' => 'synthetic-user', 'password' => 'synthetic-secret-do-not-log', 'topic' => 'test');
	ob_start();
	try {
		start_mqtt_receiver($receiver);
		$output = ob_get_contents();
	} finally {
		ob_end_clean();
		$GLOBALS['debug'] = false;
	}
	expect($output)->not->toContain($receiver['password']);
	expect($output)->not->toContain($receiver['username']);
	expect($output)->toContain('Broker authentication configured: yes');
	expect($GLOBALS['receiver_test_credentials'])->toBe(array($receiver['username'], $receiver['password']));

	// None connects anonymously even with credentials still stored
	ob_start();
	try {
		start_mqtt_receiver($receiver + array('auth_method' => 'none'));
	} finally {
		ob_end_clean();
	}
	expect($GLOBALS['receiver_test_credentials'])->toBe(array(null, null));

	// An API Key without a User Name is the user name, and no password is sent
	$GLOBALS['debug'] = true;
	ob_start();
	try {
		start_mqtt_receiver(array('username' => '', 'token' => 'synthetic-token') + $receiver + array('auth_method' => 'token'));
		$output = ob_get_contents();
	} finally {
		ob_end_clean();
		$GLOBALS['debug'] = false;
	}
	expect($GLOBALS['receiver_test_credentials'])->toBe(array('synthetic-token', null));
	expect($output)->not->toContain('synthetic-token');
});
