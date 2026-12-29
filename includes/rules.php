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

require_once(__DIR__ . '/cache.php');

/*
 * Stream Device Rules decide how a new sender becomes a Cacti Device: which
 * Device Template, Site, Location, External ID, Description and Down Timeout
 * it gets, that it is ignored, or that it attaches to an existing Device
 * found by hostname, description or SNMP system name.  Rules are checked in
 * sequence and the first one that matches wins.  A sender that matches no
 * rule is created with its provider's defaults.
 *
 * A sender is an array of host (the name it reports), address (its IP
 * address when known), provider_id, provider (the provider name, such as
 * telegraf, shared by its HTTPS and MQTT providers) and tags (name => value).
 */

require_once(__DIR__ . '/attach.php');

define('STREAM_RULE_HOST_ANY', 0);
define('STREAM_RULE_HOST_WILDCARD', 1);
define('STREAM_RULE_HOST_REGEX', 2);

/**
 * Turns a rule pattern into a case-insensitive PCRE.
 *
 * @param string $pattern The pattern as the user typed it.
 * @param int    $type    STREAM_RULE_HOST_WILDCARD or STREAM_RULE_HOST_REGEX.
 *
 * @return string The PCRE.  Each wildcard * or ? is a capture group.
 */
function stream_rule_regex(string $pattern, int $type): string {
	if ($type == STREAM_RULE_HOST_WILDCARD) {
		$regex = '';

		foreach (preg_split('/([*?])/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
			if ($part == '*') {
				$regex .= '(.*)';
			} elseif ($part == '?') {
				$regex .= '(.)';
			} else {
				$regex .= preg_quote($part, '#');
			}
		}

		return '#^' . $regex . '$#i';
	}

	return '#' . str_replace('#', '\#', $pattern) . '#i';
}

/**
 * Runs preg_match() without letting a bad pattern raise a warning.
 *
 * @param string $regex    The PCRE.
 * @param string $subject  The text.
 * @param array  $captures Set to the captures.
 *
 * @return int|false 1 on a match, 0 without, false for a bad pattern.
 */
function stream_rule_preg(string $regex, string $subject, &$captures = null) {
	set_error_handler(function () {
		return true;
	});

	$result = preg_match($regex, $subject, $captures);

	restore_error_handler();

	return $result;
}

/**
 * Checks that a rule pattern compiles.
 *
 * @param string $pattern The pattern.
 * @param int    $type    The pattern type.
 *
 * @return bool True when the pattern is usable.
 */
function stream_rule_pattern_valid(string $pattern, int $type): bool {
	if ($pattern == '') {
		return true;
	}

	return stream_rule_preg(stream_rule_regex($pattern, $type), '') !== false;
}

/**
 * Checks whether an address is in a list of networks.
 *
 * @param string $address  An IPv4 or IPv6 address.
 * @param string $networks Addresses and CIDR networks, separated by commas
 *                         or spaces.
 *
 * @return bool True when the address is in one of the networks.
 */
function stream_rule_address_matches(string $address, string $networks): bool {
	$ip = @inet_pton($address);

	if ($ip === false) {
		return false;
	}

	foreach (preg_split('/[\s,]+/', trim($networks), -1, PREG_SPLIT_NO_EMPTY) as $network) {
		$parts = explode('/', $network, 2);
		$net   = @inet_pton($parts[0]);

		if ($net === false || strlen($net) != strlen($ip)) {
			continue;
		}

		$bits = isset($parts[1]) ? $parts[1] : (string) (strlen($ip) * 8);

		if (!ctype_digit($bits) || (int) $bits > strlen($ip) * 8) {
			continue;
		}

		$bits  = (int) $bits;
		$bytes = intdiv($bits, 8);

		if (substr($ip, 0, $bytes) !== substr($net, 0, $bytes)) {
			continue;
		}

		if ($bits % 8) {
			$mask = chr((0xff << (8 - $bits % 8)) & 0xff);

			if ((substr($ip, $bytes, 1) & $mask) !== (substr($net, $bytes, 1) & $mask)) {
				continue;
			}
		}

		return true;
	}

	return false;
}

/**
 * Checks that every entry of a network list is an address or CIDR network.
 *
 * @param string $networks The list.
 *
 * @return bool True when every entry is usable.
 */
function stream_rule_networks_valid(string $networks): bool {
	foreach (preg_split('/[\s,]+/', trim($networks), -1, PREG_SPLIT_NO_EMPTY) as $network) {
		$parts = explode('/', $network, 2);
		$net   = @inet_pton($parts[0]);

		if ($net === false) {
			return false;
		}

		if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > strlen($net) * 8)) {
			return false;
		}
	}

	return true;
}

/**
 * Checks one rule against a sender.
 *
 * @param array $rule   A stream_device_rules row.
 * @param array $sender The sender.
 *
 * @return array|null The hostname captures (|host:1| is index 1) when the
 *                    rule matches, otherwise null.
 */
function stream_rule_matches(array $rule, array $sender): ?array {
	if (($rule['provider'] ?? '') != '' && $rule['provider'] != ($sender['provider'] ?? '')) {
		return null;
	}

	$captures = array();
	$type     = (int) ($rule['host_match_type'] ?? STREAM_RULE_HOST_ANY);

	if ($type != STREAM_RULE_HOST_ANY && ($rule['host_match'] ?? '') != '') {
		if (!stream_rule_preg(stream_rule_regex($rule['host_match'], $type), (string) $sender['host'], $captures)) {
			return null;
		}
	}

	if (trim($rule['address_match'] ?? '') != '' && !stream_rule_address_matches((string) ($sender['address'] ?? ''), $rule['address_match'])) {
		return null;
	}

	if (($rule['tag_name'] ?? '') != '') {
		$tags = $sender['tags'] ?? array();

		if (!isset($tags[$rule['tag_name']]) || is_array($tags[$rule['tag_name']])) {
			return null;
		}

		if (($rule['tag_match'] ?? '') != '' && !stream_rule_preg(stream_rule_regex($rule['tag_match'], STREAM_RULE_HOST_REGEX), (string) $tags[$rule['tag_name']])) {
			return null;
		}
	}

	return $captures;
}

/**
 * Finds the first enabled rule that matches a sender.
 *
 * @param array $rules  The rules in sequence order.
 * @param array $sender The sender.
 *
 * @return array|null Array of rule and captures, or null when none match.
 */
function stream_rule_find(array $rules, array $sender): ?array {
	foreach ($rules as $rule) {
		if (($rule['enabled'] ?? '') != 'on') {
			continue;
		}

		$captures = stream_rule_matches($rule, $sender);

		if ($captures !== null) {
			return array('rule' => $rule, 'captures' => $captures);
		}
	}

	return null;
}

/**
 * Replaces the substitutions in a rule value: |host|, |host:N| (a hostname
 * capture), |address|, |provider| and |tag:name|.  Unknown ones become
 * empty.
 *
 * @param string $value    The rule value.
 * @param array  $sender   The sender.
 * @param array  $captures The hostname captures.
 *
 * @return string The value, trimmed.
 */
function stream_rule_substitute(string $value, array $sender, array $captures): string {
	$value = preg_replace_callback('/\|(host|address|provider|host:(\d+)|tag:([^|]+))\|/', function ($m) use ($sender, $captures) {
		if ($m[1] == 'host' || $m[1] == 'address' || $m[1] == 'provider') {
			return (string) ($sender[$m[1]] ?? '');
		}

		if (isset($m[3]) && $m[3] !== '') {
			$tag = $sender['tags'][$m[3]] ?? '';

			return is_array($tag) ? '' : (string) $tag;
		}

		return (string) ($captures[(int) $m[2]] ?? '');
	}, $value);

	return trim($value);
}

/**
 * Works out what a sender's Device gets.
 *
 * @param array|null $match  The result of stream_rule_find().
 * @param array      $sender The sender.
 *
 * @return array rule_id, ignore, host_template_id (0 for the provider
 *               default), site, location, external_id, description,
 *               stream_timeout (0 for the Stream setting), and attach_match
 *               and attach_value: the Device column and value an existing
 *               Device is looked for by, or '' to create one.  Empty values
 *               are left to Cacti's defaults.
 */
function stream_rule_device(?array $match, array $sender): array {
	$rule     = $match['rule'] ?? array();
	$captures = $match['captures'] ?? array();

	$device = array(
		'rule_id'          => (int) ($rule['id'] ?? 0),
		'ignore'           => ($rule['ignore_sender'] ?? '') == 'on',
		'host_template_id' => (int) ($rule['host_template_id'] ?? 0),
		'stream_timeout'   => (int) ($rule['stream_timeout'] ?? 0),
	);

	foreach (array('site', 'location', 'external_id', 'description') as $field) {
		$device[$field] = stream_rule_substitute((string) ($rule[$field] ?? ''), $sender, $captures);
	}

	// Attach To Existing Device looks for a Device by this column and value instead of creating one
	$device['attach_match'] = isset(stream_attach_columns()[$rule['attach_match'] ?? '']) ? $rule['attach_match'] : '';
	$device['attach_value'] = $device['attach_match'] != '' ? stream_rule_substitute((string) (($rule['attach_value'] ?? '') != '' ? $rule['attach_value'] : '|host|'), $sender, $captures) : '';

	return $device;
}

/**
 * The tag names that the rules use, for the Stream Devices page.
 *
 * @param array $rules The rules.
 *
 * @return array The tag names.
 */
function stream_rule_tag_names(array $rules): array {
	$names = array();

	foreach ($rules as $rule) {
		if (($rule['tag_name'] ?? '') != '') {
			$names[$rule['tag_name']] = true;
		}

		foreach (array('site', 'location', 'external_id', 'description', 'attach_value') as $field) {
			if (preg_match_all('/\|tag:([^|]+)\|/', (string) ($rule[$field] ?? ''), $m)) {
				foreach ($m[1] as $name) {
					$names[$name] = true;
				}
			}
		}
	}

	return array_keys($names);
}

/**
 * The enabled rules in sequence order, cached for a minute so long-running
 * receivers see changes.
 *
 * @return array The rules.
 */
function stream_device_rules(): array {
	return stream_cache_get('rules', 'enabled', 60, function () {
		$rules = db_fetch_assoc('SELECT * FROM stream_device_rules WHERE enabled = "on" ORDER BY sequence, id');

		return is_array($rules) ? $rules : array();
	});
}

/**
 * Builds the sender of a stored value.
 *
 * @param array  $s       A stored value: provider_id, host, tags (JSON).
 * @param string $address The sender's address, or '' to resolve the host.
 * @param bool   $resolve Whether to resolve the host when $address is ''.
 *
 * @return array The sender.
 */
function stream_rule_sender(array $s, string $address = '', bool $resolve = true): array {
	$tags = json_decode((string) ($s['tags'] ?? ''), true);

	if ($address == '' && $resolve) {
		$address = stream_resolve_host((string) $s['host']);
	}

	return array(
		'host'        => (string) $s['host'],
		'address'     => $address,
		'provider_id' => (int) $s['provider_id'],
		'provider'    => stream_provider_name((int) $s['provider_id']),
		'tags'        => is_array($tags) ? $tags : array(),
	);
}

/**
 * Finds a Site by name, creating it when it is new.
 *
 * @param string $name The Site name.
 *
 * @return int The Site id, or 0 for an empty name.
 */
function stream_site_id(string $name): int {
	if ($name == '') {
		return 0;
	}

	$id = (int) db_fetch_cell_prepared('SELECT id FROM sites WHERE name = ?', array($name));

	if (!$id) {
		$id = (int) sql_save(array('id' => 0, 'name' => $name), 'sites');
	}

	return $id;
}

/**
 * Loads the Cacti libraries that creating or changing a Device needs.
 *
 * @return void
 */
function stream_require_device_libraries(): void {
	global $config;

	foreach (array('api_device', 'api_automation', 'api_data_source', 'api_graph', 'api_tree', 'data_query',
		'html_tree', 'ping', 'poller', 'reports', 'snmp', 'template', 'utility') as $library) {
		require_once($config['library_path'] . '/' . $library . '.php');
	}
}

/**
 * The Device columns a rule's values set: Site, Location, External ID and
 * Description, each only when the rule gives it a value.
 *
 * @param array $device The result of stream_rule_device().
 *
 * @return array The SET clauses and their parameters.
 */
function stream_rule_device_columns(array $device): array {
	$set    = array();
	$params = array();

	if ($device['site'] != '') {
		$set[]    = 'site_id = ?';
		$params[] = stream_site_id($device['site']);
	}

	foreach (array('location', 'external_id', 'description') as $field) {
		if ($device[$field] != '') {
			$set[]    = "$field = ?";
			$params[] = $device[$field];
		}
	}

	return array($set, $params);
}

/**
 * Whether the tags a sender reports now change a value the rules read from
 * them: a tag the rules name that has a new value.  A tag the latest batch
 * did not carry is not a change, as a sender's batches carry different
 * tags.
 *
 * @param array $before    The tags stored before.
 * @param array $after     The tags of the latest batch.
 * @param array $tag_names The tag names the rules use.
 *
 * @return bool Whether one changed.
 */
function stream_rule_tags_changed(array $before, array $after, array $tag_names): bool {
	foreach ($tag_names as $name) {
		if (array_key_exists($name, $after) && !is_array($after[$name]) && (string) $after[$name] !== (string) ($before[$name] ?? '')) {
			return true;
		}
	}

	return false;
}

/**
 * Sets a Stream Device's Site, Location, External ID and Description again
 * from the first rule matching its sender, when a tag they are read from
 * changes.  The Device Template is not changed, nor is an Ignore rule
 * applied.
 *
 * @param int   $host_id The Device.
 * @param array $sender  The sender with its latest tags.
 *
 * @return bool Whether the Device changed.
 */
function stream_rule_refresh_device(int $host_id, array $sender): bool {
	$match = stream_rule_find(stream_device_rules(), $sender);

	if ($match === null) {
		return false;
	}

	$device = stream_rule_device($match, $sender);

	if ($device['ignore']) {
		return false;
	}

	list($set, $params) = stream_rule_device_columns($device);

	if (!cacti_sizeof($set)) {
		return false;
	}

	$params[] = $host_id;
	$params[] = AVAIL_STREAM;

	// Only a Stream Device; an attached Device keeps what its administrator set, as stream_apply_rules() does
	db_execute_prepared('UPDATE host
		SET ' . implode(', ', $set) . '
		WHERE id = ?
		AND availability_method = ?
		AND deleted = ""',
		$params);

	if (!db_affected_rows()) {
		return false;
	}

	cacti_log(sprintf('NOTE: Device[%d] took its Site, Location, External ID and Description again from Device Rule %d, as the tags of sender %s changed', $host_id, $device['rule_id'], stream_log_safe((string) $sender['host'])), false, 'STREAM', POLLER_VERBOSITY_MEDIUM);

	return true;
}

/**
 * Applies the rules to existing Stream Devices, overwriting the values the
 * matching rule sets.  A Device is only changed when its first matching
 * rule is one of $rule_ids.  Ignore rules never change existing Devices.
 *
 * @param array $rule_ids The rules to apply.
 * @param int   $skipped  Raised by the Devices left out because the user may
 *                        not change them.
 *
 * @return int The number of Devices changed.
 */
function stream_apply_rules(array $rule_ids, int &$skipped = 0): int {
	$rule_ids = array_map('intval', $rule_ids);
	$rules    = db_fetch_assoc('SELECT * FROM stream_device_rules WHERE enabled = "on" ORDER BY sequence, id') ?: [];

	$devices = db_fetch_assoc_prepared('SELECT h.id, h.hostname, h.host_template_id, sh.host, sh.provider_id, sh.address,
		' . stream_sender_tags_sql('sh') . ' AS tags
		FROM host AS h
		INNER JOIN stream_hosts AS sh
		ON sh.host_id = h.id
		WHERE h.availability_method = ?
		AND h.deleted = ""
		ORDER BY h.id, sh.last_received DESC',
		[AVAIL_STREAM]) ?: [];

	$changed = 0;
	$seen    = array();

	foreach ($devices as $d) {
		// A Device fed by several providers is matched as its most recent sender
		if (isset($seen[$d['id']])) {
			continue;
		}

		$seen[$d['id']] = true;

		$sender  = stream_rule_sender($d, (string) $d['address']);
		$match   = stream_rule_find($rules, $sender);

		if ($match === null || !in_array((int) $match['rule']['id'], $rule_ids, true)) {
			continue;
		}

		$device = stream_rule_device($match, $sender);

		if ($device['ignore']) {
			continue;
		}

		// Only the Devices the user may change are, as Manage on Data Streams > Devices allows
		if (!stream_device_allowed((int) $d['id'])) {
			$skipped++;

			continue;
		}

		list($set, $params) = stream_rule_device_columns($device);

		if ($device['stream_timeout'] > 0) {
			$set[]    = 'stream_timeout = ?';
			$params[] = $device['stream_timeout'];
		}

		if (cacti_sizeof($set)) {
			$params[] = $d['id'];

			db_execute_prepared('UPDATE host SET ' . implode(', ', $set) . ' WHERE id = ?', $params);
		}

		$template = $device['host_template_id'] > 0 && $device['host_template_id'] != (int) $d['host_template_id'];

		if ($template) {
			stream_require_device_libraries();

			stream_device_set_template((int) $d['id'], (int) $device['host_template_id']);
		}

		if (cacti_sizeof($set) || $template) {
			$changed++;
		}
	}

	return $changed;
}
