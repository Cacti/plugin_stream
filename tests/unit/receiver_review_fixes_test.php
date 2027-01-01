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


require_once dirname(__DIR__, 2) . '/includes/functions.php';

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/*
 * stream_receivers.php and stream_receiver.php run their dispatcher or loop
 * on include, so they cannot be loaded.  These tests take the functions under
 * test out of the source, turn exit into an exception, and load them into a
 * namespace of their own whose stubs stand in for header() and Cacti's
 * session handling.  form_input_validate() and the raise_message() family
 * are Cacti's own, read from the Cacti checkout the suite runs against, so
 * their regular expression and escaping rules are the ones a page meets on
 * that release.  Everything else is the plugin's real code.
 */

/**
 * Loads the named functions of a plugin script into $namespace, once.
 *
 * @param list<string> $functions
 * @param string       $stubs     PHP source of the namespace's stand-ins
 */
function stream_test_load_script_functions(string $file, array $functions, string $namespace, string $stubs): void {
	if (function_exists($namespace . '\\' . $functions[0])) {
		return;
	}

	$stmts   = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents(dirname(__DIR__, 2) . '/' . $file));
	$wanted  = array_values(array_filter($stmts, static fn (Node $n): bool => $n instanceof Node\Stmt\Function_ && in_array($n->name->toString(), $functions, true)));

	$wanted = (new NodeTraverser(new class extends NodeVisitorAbstract {
		public function leaveNode(Node $node) {
			return $node instanceof Node\Expr\Exit_
				? new Node\Expr\Throw_(new Node\Expr\New_(new Node\Name\FullyQualified('RuntimeException'), array(new Node\Arg(new Node\Scalar\String_('exit')))))
				: null;
		}
	}))->traverse($wanted);

	stream_test_include_source("<?php\nnamespace $namespace;\n$stubs\n" . (new Standard())->prettyPrint($wanted));
}

/**
 * PHP source of Cacti's own definitions of $functions in $file, read from
 * the Cacti checkout two directories above this plugin.
 *
 * @param list<string> $functions
 */
function stream_test_core_source(string $file, array $functions, array $optional = array()): string {
	$stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents($GLOBALS['config']['base_path'] . '/' . $file));
	$found = array_values(array_filter($stmts, static fn (Node $n): bool => $n instanceof Node\Stmt\Function_ && in_array($n->name->toString(), array_merge($functions, $optional), true)));
	$names = array_map(static fn (Node\Stmt\Function_ $f): string => $f->name->toString(), $found);

	if (array_diff($functions, $names) !== array()) {
		throw new RuntimeException("Cacti's $file does not define all of " . implode(', ', $functions));
	}

	return (new Standard())->prettyPrint($found);
}

/** Whether the Cacti checkout defines $function in $file. */
function stream_test_core_defines(string $file, string $function): bool {
	return preg_match('/^function ' . preg_quote($function, '/') . '\(/m', (string) file_get_contents($GLOBALS['config']['base_path'] . '/' . $file)) === 1;
}

/** The messages raised so far, as Cacti stored them for the next page. */
function stream_test_messages(): array {
	$raised = array();

	foreach ($_SESSION['sess_messages'] ?? array() as $id => $message) {
		$raised[] = array('id' => $id, 'text' => $message['message']);
	}

	return $raised;
}

function stream_test_include_source(string $source): mixed {
	$path = tempnam(sys_get_temp_dir(), 'stream-script-');

	try {
		file_put_contents($path, $source);

		return require $path;
	} finally {
		unlink($path);
	}
}

/** Runs $work, returning the PHP warnings and notices it raised. */
function stream_test_warnings(callable $work): array {
	$seen    = array();
	$handler = set_error_handler(static function (int $no, string $message) use (&$seen): bool {
		$seen[] = $message;

		return true;
	});

	try {
		$work();
	} finally {
		restore_error_handler();
	}

	return $seen;
}

const STREAM_TEST_PAGE_STUBS = <<<'PHP'
const MESSAGE_LEVEL_NONE = 0;
const SESS_FIELD_VALUES  = 'sess_field_values';
const SESS_ERROR_FIELDS  = 'sess_error_fields';
const SESS_MESSAGES      = 'sess_messages';
function header($line) { $GLOBALS['__page_headers'][] = $line; }
function cacti_session_start() {}
function cacti_session_close() {}
function is_error_message() { return !empty($_SESSION['sess_error_fields']); }
function sql_save($save, $table) { $GLOBALS['__page_saved'][] = $save; return $save['id'] > 0 ? $save['id'] : 1; }
function __($text, ...$args) { if ($args && end($args) === 'stream') { array_pop($args); } return $args ? vsprintf($text, $args) : $text; }
function array_to_sql_or($array, $column) { return "$column IN (" . implode(',', array_map('intval', $array)) . ')'; }
function sanitize_unserialize_selected_items($items) { return unserialize((string) $items, array('allowed_classes' => false)); }
PHP;

beforeEach(function () {
	stream_test_load_script_functions('stream_receivers.php', array('form_save', 'form_actions'), 'StreamPageTest', STREAM_TEST_PAGE_STUBS
		. stream_test_core_source('lib/functions.php', array('form_input_validate', 'raise_message', 'get_message_level'), array('raise_message_has_markup', 'raise_message_html', 'get_message_title')));

	// A Cacti release that escapes what raise_message() is given defines raise_message_html() for markup
	if (stream_test_core_defines('lib/functions.php', 'raise_message_html') && !function_exists('raise_message_html')) {
		stream_test_include_source("<?php\n" . stream_test_core_source('lib/functions.php', array('raise_message_html')));
	}

	stream_test_reset_db();

	$GLOBALS['__page_headers']   = array();
	$GLOBALS['__page_saved']     = array();
	$GLOBALS['__test_cacti_log'] = array();
	$GLOBALS['no_http_headers']  = true;
	$GLOBALS['messages']         = array(
		1 => array('message' => 'Save Successful.', 'level' => MESSAGE_LEVEL_INFO),
		2 => array('message' => 'Save Failed.', 'level' => MESSAGE_LEVEL_ERROR),
		3 => array('message' => 'Save Failed due to field input errors.', 'level' => MESSAGE_LEVEL_ERROR),
	);
	$_SESSION['sess_messages'] = array();
	$_SESSION['sess_error_fields'] = array();
});

afterEach(function () {
	stream_test_reset_db();

	$_SESSION['sess_error_fields'] = array();
	$_SESSION['sess_messages']     = array();
});

/** A save request for an HTTP receiver, with the given fields replaced. */
function stream_test_save_request(array $fields = array()): void {
	$GLOBALS['__test_request'] = $fields + array(
		'save_component_stream' => '1',
		'id'                    => '0',
		'poller_id'             => '1',
		'provider_id'           => '4',
		'name'                  => 'edge',
		'auth_method'           => 'token',
		'token'                 => 'k',
	);

	$GLOBALS['__test_db_routes'] = array(
		array('/FROM stream_providers/', array('provider' => 'telegraf', 'method' => 'http')),
	);
}

describe('saving a Stream Receiver', function () {
	it('refuses a value with a trailing newline in a validated field', function (string $field, string $value) {
		stream_test_save_request(array($field => $value));

		$warnings = stream_test_warnings(static fn () => StreamPageTest\form_save());

		expect($warnings)->toBe(array())
			->and($_SESSION['sess_error_fields'])->toHaveKey($field)
			->and($GLOBALS['__page_saved'])->toBe(array());
	})->with(array(
		// a pattern's final "$" also matches before a trailing newline
		'Authentication Method' => array('auth_method', "none\n"),
		'receiver id'           => array('id', "5\n"),
		'Data Collector'        => array('poller_id', "1\n"),
		'Provider'              => array('provider_id', "4\n"),
		'port'                  => array('port', "1883\n"),
		'flush interval'        => array('flush_interval', "60\n"),
		'API Key'               => array('token', "k\n"),
	));

	it('saves a receiver whose fields have no trailing newline', function () {
		stream_test_save_request(array('port' => '1883', 'flush_interval' => '60'));

		StreamPageTest\form_save();

		expect($_SESSION['sess_error_fields'])->toBe(array())
			->and($GLOBALS['__page_saved'])->toHaveCount(1);
	});

	it('redirects to the edit form with a numeric receiver id only', function (string $sent) {
		// A failing save (no provider fields) redirects with the id that was sent
		stream_test_save_request(array('id' => $sent, 'name' => ''));

		StreamPageTest\form_save();

		expect($GLOBALS['__page_headers'])->toHaveCount(1)
			->and($GLOBALS['__page_headers'][0])->toMatch('~^Location: ?stream_receivers\.php\?header=false&action=edit&id=\d+\z~');
	})->with(array(
		'extra query parameter' => array('5&action=actions'),
		'markup'                => array('<b>5'),
		'header break'          => array("5\r\nX-Test: 1"),
		'not a number'          => array('abc'),
	));

	it('keeps the receiver id when the save succeeds', function () {
		stream_test_save_request(array('id' => '12', 'enabled' => 'on', 'auth_method' => 'token'));

		StreamPageTest\form_save();

		expect($GLOBALS['__page_headers'][0] ?? '')->toMatch('~id=12$~');
	});
});

describe('the receivers page messages', function () {
	it('shows a broker address that holds markup as text, escaped once', function () {
		stream_test_save_request(array('server' => '<b>broker</b>', 'auth_method' => 'userpass', 'username' => 'u', 'password' => 'p'));
		$GLOBALS['__test_db_routes'] = array(
			array('/FROM stream_providers/', array('provider' => 'telegraf', 'method' => 'mqtt')),
		);

		StreamPageTest\form_save();

		$text = implode(' ', array_column(array_filter(stream_test_messages(), static fn (array $m): bool => $m['id'] === 'stream_tls_off'), 'text'));

		expect($text)->toContain('&lt;b&gt;broker&lt;/b&gt;')
			->and($text)->not->toContain('<b>')
			->and($text)->not->toContain('&amp;');
	});
});

describe('the receivers page messages on a Cacti release without raise_message_html()', function () {
	beforeEach(function () {
		// Such a release shows what raise_message() is given as HTML, so stream_message_text() escapes it
		stream_test_load_script_functions('stream_receivers.php', array('form_save'), 'StreamOldCorePageTest', STREAM_TEST_PAGE_STUBS
			. "function stream_message_text(\$text) { return \\html_escape(\$text); }\n"
			. "function raise_message(\$message_id, \$message = '', \$message_level = MESSAGE_LEVEL_NONE) { \$_SESSION['sess_messages'][\$message_id] = array('message' => \$message, 'level' => \$message_level); return true; }\n"
			. stream_test_core_source('lib/functions.php', array('form_input_validate')));
	});

	it('shows a value that holds markup as text', function (array $fields, string $method, string $id) {
		stream_test_save_request($fields);
		$GLOBALS['__test_db_routes'] = array(
			array('/FROM stream_providers/', array('provider' => 'telegraf', 'method' => $method)),
		);

		StreamOldCorePageTest\form_save();

		$text = implode(' ', array_column(array_filter(stream_test_messages(), static fn (array $m): bool => $m['id'] === $id), 'text'));

		expect($text)->toContain('&lt;b&gt;')
			->and($text)->not->toContain('<b>');
	})->with(array(
		'allowed network' => array(array('allowed_networks' => '<b>10.0.0.0/8</b>'), 'http', 'stream_allowed_networks'),
		'broker address'  => array(array('server' => '<b>broker</b>', 'auth_method' => 'userpass', 'username' => 'u', 'password' => 'p'), 'mqtt', 'stream_tls_off'),
	));
});

describe('choosing a receiver Authentication Method', function () {
	it('refuses a method outside the list before it is named in a message', function (string $sent) {
		stream_test_save_request(array('auth_method' => $sent));

		StreamPageTest\form_save();

		$ids = array_column(stream_test_messages(), 'id');

		expect($_SESSION['sess_error_fields'])->toHaveKey('auth_method')
			->and($ids)->not->toContain('stream_auth_method')
			->and($GLOBALS['__page_saved'])->toBe(array());
	})->with(array(
		'unknown'          => array('kerberos'),
		'other case'       => array('TOKEN'),
		'trailing newline' => array("token\n"),
		'empty'            => array(''),
	));

	it('names each method the form accepts by its label', function (string $sent) {
		// AMQP takes only User Name and Password, so the other methods are refused by name
		stream_test_save_request(array('auth_method' => $sent));
		$GLOBALS['__test_db_routes'] = array(
			array('/FROM stream_providers/', array('provider' => 'rabbit', 'method' => 'amqp')),
		);

		StreamPageTest\form_save();

		$text = implode(' ', array_column(array_filter(stream_test_messages(), static fn (array $m): bool => $m['id'] === 'stream_auth_method'), 'text'));

		expect($text)->toBe('A AMQP receiver cannot use the ' . stream_receiver_auth_labels()[$sent] . ' Authentication Method.');
	})->with(array('none', 'token'));
});

describe('enabling Stream Receivers in bulk', function () {
	it('escapes the names of the receivers it refuses to enable once', function () {
		$GLOBALS['__test_request'] = array('selected_items' => serialize(array(3)), 'drp_action' => '3');
		$GLOBALS['__test_db_routes'] = array(
			array('/FROM stream_receivers AS sr/', array(
				array('id' => '3', 'name' => '<b>edge</b>', 'method' => 'http', 'auth_method' => 'token', 'token' => ''),
			)),
		);

		expect(fn () => StreamPageTest\form_actions())->toThrow(RuntimeException::class, 'exit');

		$text = implode(' ', array_column(stream_test_messages(), 'text'));

		// Cacti escapes the message itself, so the name shows as typed, escaped once
		expect($text)->toContain('&lt;b&gt;edge&lt;/b&gt;')
			->and($text)->not->toContain('<b>')
			->and($text)->not->toContain('&amp;')
			->and($GLOBALS['__page_headers'])->toBe(array('Location: stream_receivers.php?header=false'));
	});

	it('still enables a receiver that has its API Key', function () {
		$GLOBALS['__test_request'] = array('selected_items' => serialize(array(4)), 'drp_action' => '3');
		$GLOBALS['__test_db_routes'] = array(
			array('/FROM stream_receivers AS sr/', array(
				array('id' => '4', 'name' => 'ok', 'method' => 'http', 'auth_method' => 'token', 'token' => 'sha256:abc'),
			)),
		);

		expect(fn () => StreamPageTest\form_actions())->toThrow(RuntimeException::class);

		$updates = array_values(array_filter($GLOBALS['__test_db_calls'], static fn (array $c): bool => $c['fn'] === 'db_execute_prepared'));

		expect(stream_test_messages())->toBe(array())
			->and($updates)->toHaveCount(1)
			->and($updates[0]['params'])->toBe(array('4'));
	});
});

/**
 * Builds the MQTT message handler closure of start_mqtt_receiver() in a
 * namespace whose stand-ins record what the handler does with a message.
 */
function stream_test_mqtt_handler(array &$receiver): Closure {
	if (!function_exists('StreamHandlerTest\\make_handler')) {
		$stmts   = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents(dirname(__DIR__, 2) . '/stream_receiver.php'));
		$closure = null;

		foreach ($stmts as $stmt) {
			if ($stmt instanceof Node\Stmt\Function_ && $stmt->name->toString() === 'start_mqtt_receiver') {
				$finder = new class extends NodeVisitorAbstract {
					public ?Node\Expr\Closure $found = null;

					public function enterNode(Node $node) {
						if ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\Variable && $node->var->name === 'handler' && $node->expr instanceof Node\Expr\Closure) {
							$this->found = $node->expr;
						}

						return null;
					}
				};

				(new NodeTraverser($finder))->traverse(array($stmt));
				$closure = $finder->found;
			}
		}

		expect($closure)->not->toBeNull();

		stream_test_include_source("<?php\nnamespace StreamHandlerTest;\n"
			. "function debug(\$s) {}\n"
			. "function is_receiver_enabled(\$id) { \$GLOBALS['__handler_seen'][] = \$id; return true; }\n"
			. "function stream_receiver_guard(\$id, \$source, \$work) { return \$work(); }\n"
			. "function process_telegraf(&\$raw, \$host, \$receiver_id = 1, \$provider_id = 1) { \$GLOBALS['__handler_processed'][] = array(\$receiver_id, \$provider_id); }\n"
			. "function make_handler(array &\$receiver, \$poller_id, \$taskname) { return " . (new Standard())->prettyPrintExpr($closure) . "; }\n");
	}

	return StreamHandlerTest\make_handler($receiver, 1, 'task');
}

describe('reloading a Stream Receiver on SIGHUP', function () {
	beforeEach(function () {
		$GLOBALS['__handler_seen']      = array();
		$GLOBALS['__handler_processed'] = array();
		$GLOBALS['statsd_states']       = array();
	});

	it('keeps the running receiver when the reload finds no row', function () {
		$receiver = array('id' => 7, 'provider' => 'telegraf', 'provider_id' => 2, 'name' => 'edge');
		$handler  = stream_test_mqtt_handler($receiver);

		$GLOBALS['reload']           = true;
		$GLOBALS['__test_db_routes'] = array(array('/FROM stream_receivers AS sr/', array()));

		$warnings = stream_test_warnings(static fn () => $handler('telegraf/host1/cpu', 'cpu value=1', false));

		expect($warnings)->toBe(array())
			->and($receiver['id'])->toBe(7)
			->and($GLOBALS['__handler_seen'])->toBe(array(7))
			->and($GLOBALS['__handler_processed'])->toBe(array(array(7, 2)))
			->and($GLOBALS['reload'])->toBeFalse();
	});

	it('takes the receiver as it is stored after a reload that finds it', function () {
		$receiver = array('id' => 7, 'provider' => 'telegraf', 'provider_id' => 2, 'name' => 'edge');
		$handler  = stream_test_mqtt_handler($receiver);

		$GLOBALS['reload']           = true;
		$GLOBALS['__test_db_routes'] = array(array('/FROM stream_receivers AS sr/', array('id' => 7, 'provider' => 'telegraf', 'provider_id' => 9, 'name' => 'renamed')));

		$handler('telegraf/host1/cpu', 'cpu value=1', false);

		expect($receiver['name'])->toBe('renamed')
			->and($GLOBALS['__handler_processed'])->toBe(array(array(7, 9)))
			->and($GLOBALS['reload'])->toBeFalse();
	});
});

describe('linking a sender on the Stream Devices page', function () {
	beforeEach(function () {
		stream_test_load_script_functions('stream_devices.php', array('stream_link_save', 'stream_link_sender_valid', 'stream_link_sender_allowed'), 'StreamDevicesPageTest', STREAM_TEST_PAGE_STUBS
			. "function stream_attach_unlink(\$sender) {}\n"
			. "function stream_attach_link(\$sender, \$host_id, \$how) {}\n"
			. "function stream_device_is_polled(\$host_id) { return true; }\n"
			. stream_test_core_source('lib/functions.php', array('form_input_validate', 'raise_message', 'get_message_level'), array('raise_message_has_markup', 'raise_message_html', 'get_message_title')));

		// A sender name comes from the data senders report, so it may hold markup
		$GLOBALS['__test_db_routes'] = array(
			array('/SELECT COUNT\(\*\) FROM stream_hosts/', '1'),
			array('/FROM host WHERE/', ''),
		);
	});

	afterEach(function () {
		$GLOBALS['__test_filter_request'] = array();
	});

	it('shows a sender name that holds markup as text, escaped once', function (string $action, string $id) {
		$GLOBALS['__test_request']        = array('sender' => '<b>edge</b>', 'link_action' => $action);
		$GLOBALS['__test_filter_request'] = array('host_id' => '5');

		StreamDevicesPageTest\stream_link_save();

		$text = implode(' ', array_column(array_filter(stream_test_messages(), static fn (array $m): bool => $m['id'] === $id), 'text'));

		expect($text)->toContain('&lt;b&gt;edge&lt;/b&gt;')
			->and($text)->not->toContain('<b>')
			->and($text)->not->toContain('&amp;');
	})->with(array(
		'detach' => array('unlink', 'stream_unlinked'),
		'link'   => array('link', 'stream_linked'),
	));
});

describe('changing a sender or a Device the user may not see', function () {
	beforeEach(function () {
		$stubs = STREAM_TEST_PAGE_STUBS
			. "function stream_attach_unlink(\$sender) { \$GLOBALS['__page_links'][] = 'unlink'; }\n"
			. "function stream_attach_link(\$sender, \$host_id, \$how) { \$GLOBALS['__page_links'][] = 'link'; }\n"
			. "function stream_attach_link_row(\$sender) { return array('host_id' => 102); }\n"
			. "function stream_device_is_polled(\$host_id) { return true; }\n"
			. "function form_start(\$action) { \$GLOBALS['__page_links'][] = 'form'; }\n"
			. "function html_start_box(\$title) {}\n"
			. "function html_end_box() {}\n"
			. "function draw_edit_form(\$config) {}\n"
			. "function form_hidden_box(...\$args) {}\n"
			. "function form_save_button(...\$args) {}\n"
			. "function __esc(\$text, ...\$args) { return \$text; }\n"
			. "function __n(\$one, \$many, \$n, ...\$args) { return \$n == 1 ? \$one : \$many; }\n"
			. "function number_format_i18n(\$n) { return (string) \$n; }\n"
			. "function top_header() {}\n"
			. "function bottom_footer() {}\n"
			. "function stream_device_parts(\$id) { return array('description' => 'r1', 'stream' => false, 'senders' => array('r1'), 'parts' => array('stream' => array(), 'polled' => array())); }\n"
			. "function stream_device_remove_stream(\$id) { \$GLOBALS['__page_links'][] = 'remove'; return \$GLOBALS['__page_removed']; }\n"
			. "function stream_device_class_rows(\$id) { return array('cpu' => array()); }\n"
			. "function stream_classes_set(\$id, \$classes, \$on) { \$GLOBALS['__page_links'][] = 'set ' . \$id; return array('classes' => 1, 'graphs' => 0, 'data_sources' => 0, 'queries' => 0); }\n"
			. "function stream_classes_by_host(\$classes) { return array(101 => \$classes, 102 => \$classes); }\n"
			. "function stream_apply_rules(\$ids, &\$skipped = 0) { \$skipped = \$GLOBALS['__page_skipped']; return 1; }\n"
			. stream_test_core_source('lib/functions.php', array('form_input_validate', 'raise_message', 'get_message_level'), array('raise_message_has_markup', 'raise_message_html', 'get_message_title'));

		$wanted = array('stream_link_save', 'stream_link_sender_valid', 'stream_link_sender_allowed', 'stream_link_form', 'stream_device_manage', 'stream_device_class_actions');

		stream_test_load_script_functions('stream_devices.php', $wanted, 'StreamDevicesAccessTest', $stubs);
		stream_test_load_script_functions('stream_classes.php', array('stream_classes_actions'), 'StreamClassesAccessTest', $stubs);
		stream_test_load_script_functions('stream_rules.php', array('rule_actions'), 'StreamRulesAccessTest', $stubs);

		$this->session = $_SESSION;

		$_SESSION['sess_user_id']         = 3;
		$GLOBALS['__page_links']          = array();
		$GLOBALS['__test_denied_devices'] = array(102);
	});

	afterEach(function () {
		$_SESSION                       = $this->session;
		$_SERVER['REQUEST_METHOD']      = 'GET';
		$GLOBALS['__test_filter_request'] = array();

		unset($GLOBALS['__test_denied_devices']);
	});

	it('links or detaches only when both the sender\'s Device and the target may be seen', function (string $action, int $current, int $target, array $done) {
		$GLOBALS['__test_request']        = array('sender' => 'edge', 'link_action' => $action);
		$GLOBALS['__test_filter_request'] = array('host_id' => (string) $target);
		$GLOBALS['__test_db_routes']      = array(
			array('/SELECT COUNT\(\*\) FROM stream_hosts/', '1'),
			array('/SELECT id\s+FROM host\s+WHERE deleted = ""/', $current > 0 ? array(array('id' => $current)) : array()),
		);

		// 104 is disabled and hidden by the display setting; 105 is that and denied
		stream_test_device_access(array(102, 105), array(104, 105), false);

		StreamDevicesAccessTest\stream_link_save();

		expect($GLOBALS['__page_links'])->toBe($done);

		if ($done === array()) {
			expect(array_column(stream_test_messages(), 'text'))->toBe(array('You do not have access to this Device.'));
		}
	})->with(array(
		'link to a denied Device'               => array('link', 0, 102, array()),
		'link from a denied Device'             => array('link', 102, 101, array()),
		'detach from a denied Device'           => array('unlink', 102, 0, array()),
		'control: link between allowed Devices' => array('link', 103, 101, array('link')),
		'control: detach from an allowed one'   => array('unlink', 101, 0, array('unlink')),
		'link to a hidden disabled Device'      => array('link', 0, 104, array('link')),
		'detach from a hidden disabled Device'  => array('unlink', 104, 0, array('unlink')),
		'link to a denied disabled Device'      => array('link', 0, 105, array()),
		'detach from a denied disabled Device'  => array('unlink', 105, 0, array()),
	));

	it('shows the Link or Detach form only when the sender\'s Device may be seen', function (int $current, array $drawn) {
		$GLOBALS['__test_request']   = array('sender' => 'edge');
		$GLOBALS['__test_db_routes'] = array(array('/SELECT id\s+FROM host\s+WHERE deleted = ""/', array(array('id' => $current))));

		foreach (array('link', 'unlink') as $action) {
			ob_start();

			try {
				StreamDevicesAccessTest\stream_link_form($action);
			} finally {
				$html = ob_get_clean();
			}

			expect(str_contains($html, 'You do not have access to this Device.'))->toBe($drawn === array());
		}

		expect($GLOBALS['__page_links'])->toBe($drawn);
	})->with(array(
		'denied'           => array(102, array()),
		'control: allowed' => array(101, array('form', 'form')),
	));

	it('says a part was not removed when its Device stays busy', function (?array $removed, string $message) {
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$GLOBALS['__test_request']        = array('part' => 'stream', 'confirm' => 'on');
		$GLOBALS['__test_filter_request'] = array('host_id' => '12');
		$GLOBALS['__page_removed']        = $removed;

		expect(fn () => StreamDevicesAccessTest\stream_device_manage())->toThrow(RuntimeException::class, 'exit')
			->and(array_column(stream_test_messages(), 'text'))->toBe(array($message));
	})->with(array(
		'busy'          => array(null, 'Could not delete the Device. Refresh the list and try again.'),
		'control: free' => array(array('graphs' => 0, 'data_sources' => 0, 'queries' => 0), 'Removed 0 Graphs, 0 Data Sources and 0 Data Queries.'),
	));

	it('manages a disabled Device the display setting hides, and no Device policy denies', function (array $denied, array $disabled, array $done) {
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$GLOBALS['__test_filter_request'] = array('host_id' => '101');
		$GLOBALS['__page_removed']        = array('graphs' => 0, 'data_sources' => 0, 'queries' => 0);

		stream_test_device_access($denied, $disabled, false);

		foreach (array(
			'stream_device_manage'        => array('part' => 'stream', 'confirm' => 'on'),
			'stream_device_class_actions' => array('drp_action' => '1', 'selected_classes' => '["cpu"]'),
		) as $handler => $request) {
			$GLOBALS['__test_request'] = $request;

			expect(fn () => ('StreamDevicesAccessTest\\' . $handler)())->toThrow(RuntimeException::class, 'exit');
		}

		expect($GLOBALS['__page_links'])->toBe($done);
	})->with(array(
		'allowed but hidden'  => array(array(), array(101), array('remove', 'set 101')),
		'denied'              => array(array(101), array(), array()),
		'denied and disabled' => array(array(101), array(101), array()),
	));

	it('changes classes on every Device the user may see, disabled ones too', function () {
		$GLOBALS['class_actions']    = array(1 => 'Enable');
		$GLOBALS['__test_request']   = array('drp_action' => '1', 'selected_classes' => '["cpu"]');
		$GLOBALS['__test_db_routes'] = array(array('/FROM stream_class_summary/', array(array('class' => 'cpu'))));

		stream_test_device_access(array(102), array(101), false);

		expect(fn () => StreamClassesAccessTest\stream_classes_actions())->toThrow(RuntimeException::class, 'exit')
			->and($GLOBALS['__page_links'])->toBe(array('set 101'));
	});

	it('says how many Devices applying Device Rules left out for lack of access', function (int $skipped, array $messages) {
		$GLOBALS['rule_actions']   = array();
		$GLOBALS['__test_request'] = array('drp_action' => '5', 'selected_items' => serialize(array('21')));
		$GLOBALS['__page_skipped'] = $skipped;

		expect(fn () => StreamRulesAccessTest\rule_actions())->toThrow(RuntimeException::class, 'exit')
			->and(array_column(stream_test_messages(), 'id'))->toBe($messages);
	})->with(array(
		'some left out'    => array(2, array('stream_rules_applied', 'stream_rules_skipped')),
		'control: all done' => array(0, array('stream_rules_applied')),
	));
});

describe('removing what Cacti\'s own Devices page manages', function () {
	beforeEach(function () {
		$stubs = STREAM_TEST_PAGE_STUBS
			. "function __esc(\$text, ...\$args) { return \$text; }\n"
			. "function number_format_i18n(\$n) { return (string) \$n; }\n"
			. "function top_header() {}\n"
			. "function bottom_footer() {}\n"
			. "function form_start(\$action, \$id = '') {}\n"
			. "function form_end() {}\n"
			. "function form_hidden_box(...\$args) {}\n"
			. "function html_start_box(\$title) { \$GLOBALS['__page_boxes'][] = \$title; }\n"
			. "function html_end_box(...\$args) {}\n"
			. "function html_header_checkbox(...\$args) {}\n"
			. "function draw_actions_dropdown(...\$args) {}\n"
			. "function stream_device_ds_url(\$id, \$state) { return 'stream_data_sources.php'; }\n"
			. "function stream_device_class_rows(\$id) { return array(); }\n"
			. "function stream_device_parts(\$id) { return \$GLOBALS['__page_parts']; }\n"
			. "function stream_device_delete(\$id) { \$GLOBALS['__page_links'][] = 'delete'; return true; }\n"
			. "function stream_device_remove_polled(\$id) { \$GLOBALS['__page_links'][] = 'polled'; return array('graphs' => 1, 'data_sources' => 1, 'queries' => 1); }\n"
			. "function stream_device_remove_stream(\$id) { \$GLOBALS['__page_links'][] = 'stream'; return array('graphs' => 1, 'data_sources' => 1, 'queries' => 1); }\n"
			. stream_test_core_source('lib/functions.php', ['raise_message', 'get_message_level'], ['raise_message_has_markup', 'raise_message_html', 'get_message_title']);

		stream_test_load_script_functions('stream_devices.php', ['stream_device_manage', 'stream_device_edit'], 'StreamDevicesRemovalTest', $stubs);

		$this->session = $_SESSION;

		$_SESSION['sess_user_id']         = 3;
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$GLOBALS['__page_links']          = [];
		$GLOBALS['__page_boxes']          = [];
		$GLOBALS['__test_filter_request'] = ['host_id' => '12'];
		$GLOBALS['__test_denied_realms']  = [];

		// A polled router that sender r1 also feeds
		$GLOBALS['__page_parts'] = [
			'id'          => 12,
			'description' => 'r1',
			'hostname'    => 'r1.example.com',
			'poller_id'   => 1,
			'stream'      => false,
			'senders'     => ['r1'],
			'mixed'       => [],
			'parts'       => [
				'stream' => ['data_sources' => [21], 'graphs' => [41], 'queries' => [4]],
				'polled' => ['data_sources' => [31], 'graphs' => [42], 'queries' => [9]],
			],
		];
	});

	afterEach(function () {
		$_SESSION                         = $this->session;
		$_SERVER['REQUEST_METHOD']        = 'GET';
		$GLOBALS['__test_filter_request'] = [];

		unset($GLOBALS['__test_denied_realms'], $GLOBALS['__page_parts']);
	});

	it('deletes a Device or removes its polled part only for a user who manages Devices in Cacti', function (array $denied, string $part, array $done) {
		$GLOBALS['__test_denied_realms'] = $denied;
		$GLOBALS['__test_request']       = ['part' => $part, 'confirm' => 'on'];

		expect(fn () => StreamDevicesRemovalTest\stream_device_manage())->toThrow(RuntimeException::class, 'exit')
			->and($GLOBALS['__page_links'])->toBe($done);

		if ($done === []) {
			expect(array_column(stream_test_messages(), 'text'))->toBe(['That part of the Device cannot be removed.']);
		}
	})->with([
		'whole Device, without the permission'       => [[3], 'device', []],
		'polled part, without the permission'        => [[3], 'polled', []],
		'Stream part, without the permission'        => [[3], 'stream', ['stream']],
		'control: whole Device, with the permission' => [[], 'device', ['delete']],
		'control: polled part, with the permission'  => [[], 'polled', ['polled']],
	]);

	it('does not ask a user who does not manage Devices in Cacti to confirm such a removal', function (string $part) {
		$_SERVER['REQUEST_METHOD']       = 'GET';
		$GLOBALS['__test_denied_realms'] = [3];
		$GLOBALS['__test_request']       = ['part' => $part];

		expect(fn () => StreamDevicesRemovalTest\stream_device_manage())->toThrow(RuntimeException::class, 'exit')
			->and($GLOBALS['__page_boxes'])->toBe([])
			->and(array_column(stream_test_messages(), 'text'))->toBe(['That part of the Device cannot be removed.']);
	})->with(['device', 'polled']);

	it('asks for the realm this Cacti gives its own Devices and Data Sources pages', function () {
		require_once __DIR__ . '/../../includes/classes.php';

		$arrays = (string) file_get_contents($GLOBALS['config']['base_path'] . '/include/global_arrays.php');

		preg_match('/^\s*\'host\.php\'\s*=>\s*(\d+),/m', $arrays, $devices);
		preg_match('/^\s*\'data_sources\.php\'\s*=>\s*(\d+),/m', $arrays, $data_sources);

		expect($devices[1] ?? null)->toBe($data_sources[1] ?? '');

		$GLOBALS['__test_denied_realms'] = [(int) $devices[1]];

		expect(stream_device_management_allowed())->toBeFalse();

		// Graphs, or the plugin's own realm, are not what is asked for
		$GLOBALS['__test_denied_realms'] = array_values(array_diff(range(1, 200), [(int) $devices[1]]));

		expect(stream_device_management_allowed())->toBeTrue();
	});

	it('offers on the Manage page only the removals the user may make', function (array $denied, bool $stream, array $offered) {
		$GLOBALS['__test_denied_realms']   = $denied;
		$GLOBALS['__page_parts']['stream'] = $stream;

		ob_start();

		try {
			StreamDevicesRemovalTest\stream_device_edit();
		} finally {
			$html = (string) ob_get_clean();
		}

		preg_match_all('/part=(\w+)/', $html, $matches);

		expect($matches[1])->toBe($offered)
			->and(in_array('Remove', $GLOBALS['__page_boxes'], true))->toBe($offered !== []);
	})->with([
		'polled Device, without the permission'          => [[3], false, ['stream']],
		'Stream Device, without the permission'          => [[3], true, []],
		'control: polled Device, with the permission'    => [[], false, ['stream', 'polled', 'device']],
		'control: Stream Device, with the permission'    => [[], true, ['device']],
	]);
});

describe('installing the plugin', function () {
	beforeEach(function () {
		// The copy reports the resource path, which comes from Cacti's base path, in its error
		stream_test_load_script_functions('includes/install.php', array('stream_install_resources', 'stream_install_query_files'), 'StreamInstallTest', STREAM_TEST_PAGE_STUBS
			. "function stream_install_queries(\$source, \$target) { return array('copied' => 0, 'error' => '<b>' . \$target . '</b> is not writable'); }\n"
			. "function stream_import_templates_start() { return true; }\n"
			. stream_test_core_source('lib/functions.php', array('raise_message', 'get_message_level'), array('raise_message_has_markup', 'raise_message_html', 'get_message_title')));
	});

	it('shows a resource path that holds markup as text, escaped once', function () {
		StreamInstallTest\stream_install_resources();

		$text = implode(' ', array_column(array_filter(stream_test_messages(), static fn (array $m): bool => $m['id'] === 'stream_queries'), 'text'));

		expect($text)->toContain('&lt;b&gt;')
			->and($text)->toContain('is not writable')
			->and($text)->not->toContain('<b>')
			->and($text)->not->toContain('&amp;');
	});

	it('can call stream_message_text() with only the files plugin_stream_install() loads', function () {
		// setup.php loads includes/core.php; plugin_stream_install() adds database.php and install.php
		$root = dirname(__DIR__, 2);
		$code = '';

		foreach (array('core.php', 'database.php', 'install.php') as $file) {
			$code .= 'require ' . var_export($root . '/includes/' . $file, true) . ';';
		}

		exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code . 'echo function_exists("stream_message_text") ? "defined" : "missing";'), $output, $status);

		expect($status)->toBe(0)
			->and(implode('', $output))->toBe('defined');
	});
});

// The id of the API Key a rotation creates, as tests/unit/stream_gnmi_test.php gives it
if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id() {
		return $GLOBALS['__test_insert_id'] ?? 0;
	}
}

/** The query that reads which other gateways have an API Key: the whole condition, so that leaving a gateway out cannot be lost unnoticed. */
const STREAM_TEST_KEY_GATEWAYS = '/SELECT name, api_key_id\s+FROM stream_gnmi_gateways\s+WHERE id <> \?\s+AND \(api_key_id = \? OR previous_api_key_id = \?\)/';

describe('giving up an API Key that another gNMI Gateway still uses', function () {
	beforeEach(function () {
		require_once __DIR__ . '/../../includes/gnmi.php';

		stream_test_load_script_functions('stream_gnmi_gateways.php', ['gnmi_gateway_actions', 'gnmi_gateway_rotate', 'gnmi_gateway_revoke', 'gnmi_gateway_keys_kept', 'gnmi_gateway_key_users'], 'StreamGnmiGatewaysTest', STREAM_TEST_PAGE_STUBS
			. stream_test_core_source('lib/functions.php', ['raise_message', 'get_message_level'], ['raise_message_has_markup', 'raise_message_html', 'get_message_title']));

		$this->session = $_SESSION;

		$_SESSION['sess_user_id'] = 1;

		// Gateways 7 and 8 have API Key 4, and gateways 10 and 11 key 12, as gateways using the database could in version 1.9; only 9 has key 6
		$GLOBALS['__test_db_routes'] = [
			['/SELECT api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = \? FOR UPDATE/', function ($sql, $params) {
				return [7 => ['api_key_id' => 4, 'previous_api_key_id' => 0], 9 => ['api_key_id' => 6, 'previous_api_key_id' => 0], 10 => ['api_key_id' => 12, 'previous_api_key_id' => 0]][$params[0]] ?? [];
			}],
			['/SELECT previous_api_key_id FROM stream_gnmi_gateways WHERE id = \?/', function ($sql, $params) {
				return [7 => '4', 9 => '6'][$params[0]] ?? '';
			}],
			[STREAM_TEST_KEY_GATEWAYS, function ($sql, $params) {
				return [4 => [['name' => 'Edge <Two>', 'api_key_id' => 4]], 12 => [['name' => 'Edge Three', 'api_key_id' => 12]]][$params[1]] ?? [];
			}],
			['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', ['name' => 'gNMI Gateway: Edge <One>', 'prefix' => 'ab12cd']],
		];
	});

	afterEach(function () {
		$_SESSION = $this->session;

		$GLOBALS['__test_db_execute_result'] = true;

		unset($GLOBALS['__test_request'], $GLOBALS['__test_filter_request'], $GLOBALS['__test_insert_id']);
	});

	it('tells the administrator who deletes gateways that their keys still work, and for which gateways', function (array $ids, string $said) {
		$GLOBALS['__test_request'] = ['drp_action' => '3', 'selected_items' => serialize($ids)];

		expect(fn () => StreamGnmiGatewaysTest\gnmi_gateway_actions())->toThrow(RuntimeException::class, 'exit');

		$text = implode(' ', array_column(stream_test_messages(), 'text'));

		$deleted = array_values(array_filter($GLOBALS['__test_db_calls'], static fn (array $c): bool => $c['fn'] === 'db_execute_prepared' && str_contains($c['sql'], 'DELETE FROM stream_gnmi_gateways')));

		expect(array_column($deleted, 'params'))->toBe(array_map(static fn (int $id): array => [$id], $ids));

		if ($said !== '') {
			expect($text)->toContain('An API Key given up here was not deleted, so it still works for whoever has it.  ' . $said)
				->and($_SESSION['sess_messages']['stream_gnmi_key_kept']['level'])->toBe(MESSAGE_LEVEL_WARN);
		} else {
			expect($text)->toBe('');
		}
	})->with([
		'a gateway whose key another gateway has too' => [[7], 'It is the API Key of: Edge &lt;Two&gt;.  For each of those gateways, use Rotate Key'],
		'two gateways, each with a key another has'   => [[7, 10], 'It is the API Key of: Edge Three, Edge &lt;Two&gt;.  For each of those gateways, use Rotate Key'],
		'control: a gateway with a key of its own'    => [[9], ''],
	]);

	it('says that a revoked previous key no longer works only when the key was deleted', function (array $routes, $execute, string $said, string $unsaid, int $level) {
		$GLOBALS['__test_db_routes']         = array_merge($routes, $GLOBALS['__test_db_routes']);
		$GLOBALS['__test_db_execute_result'] = $execute;
		$GLOBALS['__test_filter_request']    = ['id' => '9'];

		StreamGnmiGatewaysTest\gnmi_gateway_revoke();

		$text = implode(' ', array_column(stream_test_messages(), 'text'));

		expect($text)->toContain($said)
			->and($text)->not->toContain($unsaid);

		// A key that could not be deleted, or whose use could not be read, is an error: one that others use is a warning
		if ($said !== 'no longer works') {
			expect($text)->toContain('was not deleted, so it still works for whoever has it')
				->and($_SESSION['sess_messages']['stream_gnmi_key_kept']['level'])->toBe($level);
		}
	})->with([
		// What takes the key from a gateway differs: one that has it as its key needs a new key in its .env first
		'another gateway has the key as its key' => [
			[[STREAM_TEST_KEY_GATEWAYS, [['name' => 'Edge <Two>', 'api_key_id' => 6]]]],
			true, 'It is the API Key of: Edge &lt;Two&gt;.  For each of those gateways, use Rotate Key, put the new key in the gateway', 'no longer works', MESSAGE_LEVEL_WARN,
		],
		// Rotate Key there would drop this key and leave Revoke Previous Key to end the one the gateway uses
		'another gateway has the key as its previous key' => [
			[[STREAM_TEST_KEY_GATEWAYS, [['name' => 'Edge <Two>', 'api_key_id' => 8]]]],
			true, 'It is the previous API Key of: Edge &lt;Two&gt;.  For each of those gateways, wait for its grace period to end or use Revoke Previous Key.', 'Rotate Key', MESSAGE_LEVEL_WARN,
		],
		'receivers take the key' => [
			[
				['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
				['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf <HTTP>']]],
			],
			true, 'These Stream Receivers take it: Telegraf &lt;HTTP&gt;.  Choose other keys for them on Data Streams &gt; API Keys, and delete the key there once nothing uses it.', 'no longer works', MESSAGE_LEVEL_WARN,
		],
		// Everything that has the key is told of, each with what takes the key from it, and no sentence says the key ends before all have given it up
		'one gateway has the key as its key, one as its previous key, and receivers take it' => [
			[
				[STREAM_TEST_KEY_GATEWAYS, [['name' => 'Edge <Three>', 'api_key_id' => 8], ['name' => 'Edge <Two>', 'api_key_id' => 6]]],
				['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
				['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf <HTTP>']]],
			],
			true, 'then use Revoke Previous Key.  It is the previous API Key of: Edge &lt;Three&gt;.  For each of those gateways, wait for its grace period to end or use Revoke Previous Key.  These Stream Receivers take it: Telegraf &lt;HTTP&gt;.', 'It ends', MESSAGE_LEVEL_WARN,
		],
		// The key is named as Data Streams > API Keys lists it, where the administrator is sent
		'receivers take the key, and their names cannot be read' => [
			[
				['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
				['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', false],
			],
			true, 'What uses the API Key gNMI Gateway: Edge &lt;One&gt; (cacti_stream_ab12cd_…) could not be read', 'no longer works', MESSAGE_LEVEL_ERROR,
		],
		'the gateways cannot be read' => [
			[[STREAM_TEST_KEY_GATEWAYS, false]],
			true, 'What uses the API Key gNMI Gateway: Edge &lt;One&gt; (cacti_stream_ab12cd_…) could not be read', 'no longer works', MESSAGE_LEVEL_ERROR,
		],
		'the key cannot be deleted' => [
			[['/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', '1']],
			static fn (string $sql): bool => !str_contains($sql, 'DELETE FROM stream_api_keys'),
			'The API Key gNMI Gateway: Edge &lt;One&gt; (cacti_stream_ab12cd_…) could not be deleted', 'no longer works', MESSAGE_LEVEL_ERROR,
		],
		'the key cannot be deleted, nor read to name it' => [
			[
				['/SELECT COUNT\(\*\) FROM stream_api_keys WHERE id = \?/', '1'],
				['/SELECT name, prefix FROM stream_api_keys WHERE id = \?/', false],
			],
			static fn (string $sql): bool => !str_contains($sql, 'DELETE FROM stream_api_keys'),
			'The API Key id 6 could not be deleted', 'no longer works', MESSAGE_LEVEL_ERROR,
		],
		'control: the key is deleted' => [
			[], true, 'no longer works', 'still works', MESSAGE_LEVEL_INFO,
		],
	]);

	it('tells the administrator who rotates a key of every key that does not end with it', function (int $id, array $keys, array $routes, array $said, array $unsaid, int $level) {
		$GLOBALS['__test_db_routes']      = array_merge($routes, $GLOBALS['__test_db_routes']);
		$GLOBALS['__test_db_routes'][]    = ['/SELECT id, name, api_key_id, previous_api_key_id FROM stream_gnmi_gateways WHERE id = \?/', ['id' => $id, 'name' => 'Edge One'] + $keys];
		$GLOBALS['__test_filter_request'] = ['id' => (string) $id];
		$GLOBALS['__test_insert_id']      = 11;

		StreamGnmiGatewaysTest\gnmi_gateway_rotate();

		$text = implode(' ', array_column(stream_test_messages(), 'text'));

		expect($text)->toContain('The gateway has a new API Key')
			->and($_SESSION['sess_messages']['stream_gnmi_rotated']['level'])->toBe($level)
			->and($_SESSION['stream_gnmi_enroll']['token'])->toStartWith('cacti_stream_');

		foreach ($said as $part) {
			expect($text)->toContain(str_replace('%d', (string) STREAM_GNMI_KEY_GRACE_HOURS, $part));
		}

		foreach ($unsaid as $part) {
			expect($text)->not->toContain($part);
		}
	})->with([
		'an earlier previous key another gateway has too' => [
			7, ['api_key_id' => 5, 'previous_api_key_id' => 4], [],
			['Its previous key keeps working for %d hours', 'An API Key given up here was not deleted, so it still works for whoever has it.  It is the API Key of: Edge &lt;Two&gt;'],
			['will not stop working'], MESSAGE_LEVEL_INFO,
		],
		// Its grace period ends for this gateway only: the other gateway keeps the key working
		'the key it had, which another gateway has too' => [
			7, ['api_key_id' => 4, 'previous_api_key_id' => 0], [],
			['restart it within %d hours', 'Its previous key will not stop working then while something else uses it.  It is the API Key of: Edge &lt;Two&gt;.  For each of those gateways, use Rotate Key'],
			['keeps working for', 'given up here'], MESSAGE_LEVEL_WARN,
		],
		// Both are told of, each in its own message
		'the key it had and an earlier previous key, which other gateways have too' => [
			7, ['api_key_id' => 4, 'previous_api_key_id' => 12], [],
			['Its previous key will not stop working then while something else uses it.  It is the API Key of: Edge &lt;Two&gt;.', 'An API Key given up here was not deleted, so it still works for whoever has it.  It is the API Key of: Edge Three.'],
			['keeps working for'], MESSAGE_LEVEL_WARN,
		],
		'the key it had, which a receiver takes too' => [
			9, ['api_key_id' => 6, 'previous_api_key_id' => 0],
			[
				['/SELECT id FROM stream_receivers WHERE api_key_id = \?/', [['id' => 2]]],
				['/SELECT name\s+FROM stream_receivers\s+WHERE api_key_id = \?/', [['name' => 'Telegraf <HTTP>']]],
			],
			['Its previous key will not stop working then while something else uses it.  These Stream Receivers take it: Telegraf &lt;HTTP&gt;'],
			['keeps working for'], MESSAGE_LEVEL_WARN,
		],
		'the key it had, when what else uses it cannot be read' => [
			9, ['api_key_id' => 6, 'previous_api_key_id' => 0],
			[[STREAM_TEST_KEY_GATEWAYS, false]],
			['Its previous key will not stop working then while something else uses it.  What uses the API Key gNMI Gateway: Edge &lt;One&gt; (cacti_stream_ab12cd_…) could not be read'],
			['keeps working for'], MESSAGE_LEVEL_WARN,
		],
		// That gateway rotated earlier, so its grace period ends first and the key ends with this gateway's: the 24 hours hold
		'control: the key it had, which another gateway has as its previous key only' => [
			9, ['api_key_id' => 6, 'previous_api_key_id' => 0],
			[[STREAM_TEST_KEY_GATEWAYS, static fn ($sql, $params): array => $params === [9, 6, 6] ? [['name' => 'Edge <Two>', 'api_key_id' => 8]] : []]],
			['Its previous key keeps working for %d hours'],
			['will not stop working', 'Edge'], MESSAGE_LEVEL_INFO,
		],
		'control: keys of its own' => [
			9, ['api_key_id' => 5, 'previous_api_key_id' => 6], [],
			['Its previous key keeps working for %d hours'],
			['still works', 'will not stop working'], MESSAGE_LEVEL_INFO,
		],
	]);
});
