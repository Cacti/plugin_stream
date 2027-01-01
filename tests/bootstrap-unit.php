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
 * Test bootstrap.
 *
 * Stream's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version    = trim((string) file_get_contents($version));
$expected_version = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * stream's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls'] = array();

/*
 * Tests can answer queries by their SQL: each route is a regular expression
 * the SQL must match and the result to return, or a callable given the SQL
 * and its parameters.  Routes are checked in order before the defaults below,
 * so tests that set none see the defaults.  read_config_option() reads
 * $GLOBALS['__test_config'].
 */
$GLOBALS['__test_db_routes'] = array();
$GLOBALS['__test_config']    = array();

if (!function_exists('stream_test_db_route')) {
	function stream_test_db_route($sql, $params, &$found) {
		foreach ($GLOBALS['__test_db_routes'] as $i => $route) {
			if (preg_match($route[0], $sql)) {
				// A route with a count answers that many queries, then leaves them to the next route
				if (isset($route[2])) {
					if ($route[2] <= 0) {
						continue;
					}

					$GLOBALS['__test_db_routes'][$i][2]--;
				}

				$found = true;

				return is_callable($route[1]) ? call_user_func($route[1], $sql, $params) : $route[1];
			}
		}

		$found = false;

		return null;
	}
}

if (!function_exists('stream_test_reset_db')) {
	function stream_test_reset_db() {
		$GLOBALS['__test_db_calls']  = array();
		$GLOBALS['__test_db_routes'] = array();
		$GLOBALS['__test_config']    = array();
		$GLOBALS['__test_db_fetch_row_prepared_return'] = array();
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';
		$GLOBALS['__test_db_execute_result'] = true;
		$GLOBALS['__test_columns'] = array();
		$GLOBALS['__test_request'] = array();

		unset($GLOBALS['__test_db_affected_rows'], $GLOBALS['__test_theme'], $GLOBALS['__test_allowed_devices'], $GLOBALS['__test_allowed_devices_call'], $GLOBALS['__test_denied_devices'], $GLOBALS['__test_denied_realms'], $GLOBALS['__test_hidden_devices'], $GLOBALS['__test_core_ignores_setting'], $GLOBALS['__test_filter_request'], $GLOBALS['stream_device_locks'], $GLOBALS['stream_lock_leases']);

		// Answers cached by the plugin must not carry from one test to the next
		if (function_exists('stream_cache_reset')) {
			stream_cache_reset();
		}
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());
		return true;
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params);

		// A callable decides per statement, such as failing those holding one bad row
		$result = $GLOBALS['__test_db_execute_result'] ?? true;

		return is_callable($result) ? $result($sql, $params) : $result;
	}
}

if (!function_exists('db_affected_rows')) {
	function db_affected_rows($db_conn = false) {
		// A list answers successive calls, such as the chunks of a purge
		if (isset($GLOBALS['__test_db_affected_rows']) && is_array($GLOBALS['__test_db_affected_rows'])) {
			return array_shift($GLOBALS['__test_db_affected_rows']) ?? 0;
		}

		return $GLOBALS['__test_db_affected_rows'] ?? 1;
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		$result = stream_test_db_route($sql, array(), $found);

		return $found ? $result : array();
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		$result = stream_test_db_route($sql, $params, $found);

		return $found ? $result : array();
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql) {
		$result = stream_test_db_route($sql, array(), $found);

		return $found ? $result : array();
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array()) {
		$result = stream_test_db_route($sql, $params, $found);

		return $found ? $result : ($GLOBALS['__test_db_fetch_row_prepared_return'] ?? array());
	}
}

$GLOBALS['__test_db_fetch_cell_prepared_return'] = '';

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql) {
		$result = stream_test_db_route($sql, array(), $found);

		return $found ? $result : '';
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_fetch_cell_prepared', 'sql' => $sql, 'params' => $params);

		$result = stream_test_db_route($sql, $params, $found);

		// The per-Device graph lock is free unless a test routes it, as it is when one process runs
		if (!$found && strpos($sql, 'GET_LOCK') !== false && strpos((string) ($params[0] ?? ''), 'cacti_stream_graphs_') === 0) {
			return 1;
		}

		return $found ? $result : $GLOBALS['__test_db_fetch_cell_prepared_return'];
	}
}

if (!function_exists('stream_test_set_db_fetch_cell_prepared_return')) {
	function stream_test_set_db_fetch_cell_prepared_return($value) {
		$GLOBALS['__test_db_fetch_cell_prepared_return'] = $value;
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return $GLOBALS['__test_columns'][$table . '.' . $column] ?? false;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'plugin' => $plugin, 'table' => $table, 'data' => $data);
		return true;
	}
}

$GLOBALS['__test_registered_hooks']  = array();
$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $enabled = 1) {
		$GLOBALS['__test_registered_hooks'][] = array(
			'plugin'   => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
			'enabled'  => $enabled,
		);
		return true;
	}
}

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled = 1) {
		$GLOBALS['__test_registered_realms'][] = array(
			'plugin'      => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);
		return true;
	}
}

$GLOBALS['__test_auth_augment_roles_calls'] = array();

if (!function_exists('auth_augment_roles')) {
	function auth_augment_roles($role, $files) {
		$GLOBALS['__test_auth_augment_roles_calls'][] = array('role' => $role, 'files' => $files);
	}
}

$GLOBALS['__test_current_page'] = '';

if (!function_exists('get_current_page')) {
	function get_current_page() {
		return $GLOBALS['__test_current_page'];
	}
}

if (!function_exists('test_set_current_page')) {
	function test_set_current_page($page) {
		$GLOBALS['__test_current_page'] = $page;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return $GLOBALS['__test_config'][$name] ?? '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['__test_config'][$name] = $value;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

// The theme, and the Devices get_allowed_devices() returns, a test sets in
// $GLOBALS['__test_theme'] and $GLOBALS['__test_allowed_devices']
if (!function_exists('get_selected_theme')) {
	function get_selected_theme() {
		return $GLOBALS['__test_theme'] ?? 'modern';
	}
}

if (!function_exists('get_allowed_devices')) {
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0) {
		$GLOBALS['__test_allowed_devices_call'] = array('where' => $sql_where, 'order' => $sql_order, 'limit' => $sql_limit);

		return $GLOBALS['__test_allowed_devices'] ?? array();
	}
}

if (!function_exists('strip_domain')) {
	function strip_domain($hostname) {
		return $hostname;
	}
}

if (!function_exists('db_qstr')) {
	function db_qstr($string) {
		return "'" . addslashes((string) $string) . "'";
	}
}

if (!function_exists('__')) {
	function __($text, ...$args) {
		return $text;
	}
}

if (!function_exists('__esc')) {
	function __esc($text, ...$args) {
		return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('array_rekey')) {
	function array_rekey($array, $key, $key_value) {
		$output = array();

		foreach (is_array($array) ? $array : array() as $item) {
			if (is_array($key_value)) {
				$output[$item[$key]] = array_intersect_key($item, array_flip($key_value));
			} else {
				$output[$item[$key]] = $item[$key_value];
			}
		}

		return $output;
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['__test_enabled_hooks'][] = $plugin;
	}
}

if (!function_exists('api_plugin_is_enabled')) {
	function api_plugin_is_enabled($plugin, $force = false) {
		return true;
	}
}

if (!function_exists('debounce_run_notification')) {
	function debounce_run_notification($id, $frequency = 7200) {
		return true;
	}
}

// A test lists the realms the user lacks in $GLOBALS['__test_denied_realms']
if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return !in_array((int) $realm, $GLOBALS['__test_denied_realms'] ?? [], true);
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return '';
	}
}

// $GLOBALS['__test_request'] holds the request variables a test sends
if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]);
	}
}

if (!function_exists('get_md5_include_css')) {
	function get_md5_include_css($path) {
		return "<link href='" . $path . "' type='text/css' rel='stylesheet'>";
	}
}

if (!function_exists('get_filter_request_var')) {
	// Filtered request variables a test sends, kept apart from $GLOBALS['__test_request']
	function get_filter_request_var($name) {
		return $GLOBALS['__test_filter_request'][$name] ?? '';
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!function_exists('exec_background')) {
	function exec_background($command, $args = '') {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'exec_background', 'command' => $command, 'args' => $args);
		return true;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 1);
}

if (!defined('MESSAGE_LEVEL_WARN')) {
	define('MESSAGE_LEVEL_WARN', 2);
}

if (!defined('HOST_DOWN')) {
	define('HOST_DOWN', 1);
}

if (!defined('HOST_UP')) {
	define('HOST_UP', 3);
}

/*
 * Core's Stream Device support, which the plugin requires and never defines
 * itself (see includes/core.php).
 */
if (!defined('AVAIL_STREAM')) {
	define('AVAIL_STREAM', 7);
}

if (!defined('DATA_INPUT_TYPE_STREAM')) {
	define('DATA_INPUT_TYPE_STREAM', 7);
}

if (!defined('DATA_INPUT_TYPE_STREAM_QUERY')) {
	define('DATA_INPUT_TYPE_STREAM_QUERY', 8);
}

if (!function_exists('api_device_is_stream')) {
	function api_device_is_stream($device_id) {
		return false;
	}
}

/*
 * Device access.  A test lists the Devices policy denies, and the disabled
 * Devices the user's Hide Disabled Devices setting hides.  Cacti 1.2 takes
 * false as a third argument to ignore that setting; develop has no such
 * argument, so there the plugin asks the policy itself.
 */
if (!function_exists('is_device_allowed')) {
	function is_device_allowed($host_id, $user = 0, $hide_disabled = true) {
		if (in_array((int) $host_id, $GLOBALS['__test_denied_devices'] ?? array(), true)) {
			return false;
		}

		if (in_array((int) $host_id, $GLOBALS['__test_hidden_devices'] ?? array(), true)) {
			return !$hide_disabled && ($GLOBALS['__test_core_ignores_setting'] ?? false);
		}

		return true;
	}

	function auth_valid_user($user_id) {
		return true;
	}

	function get_simple_device_perms($user_id) {
		return false;
	}

	function get_policies($user_id) {
		return array();
	}

	function get_policy_where($graph_auth_method, $policies, $sql_where) {
		return $sql_where . ' AND POLICY';
	}
}

/*
 * The routes of a user's Device access: $denied by policy, $hidden disabled
 * Devices the display setting hides, and whether core can ignore the setting.
 */
if (!function_exists('stream_test_device_access')) {
	function stream_test_device_access(array $denied, array $disabled, bool $core_ignores_setting): void {
		$GLOBALS['__test_denied_devices']       = $denied;
		$GLOBALS['__test_hidden_devices']       = $disabled;
		$GLOBALS['__test_core_ignores_setting'] = $core_ignores_setting;

		array_unshift($GLOBALS['__test_db_routes'],
			array('/SELECT disabled FROM host WHERE id/', function ($sql, $params) {
				return in_array((int) $params[0], $GLOBALS['__test_hidden_devices'], true) ? 'on' : '';
			}),
			array('/SELECT COUNT\(DISTINCT h\.id\).*AND POLICY/s', function ($sql) {
				preg_match('/h\.id = (\d+)/', $sql, $m);

				return in_array((int) $m[1], $GLOBALS['__test_denied_devices'], true) ? 0 : 1;
			}));
	}
}

if (!function_exists('plugin_test_read_source')) {
	function plugin_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}
