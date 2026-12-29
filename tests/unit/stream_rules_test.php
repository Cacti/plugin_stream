<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for Stream Device Rules: matching, first-match order and
 * substitutions.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

function stream_test_rule(array $rule): array {
	return $rule + array('id' => 1, 'enabled' => 'on', 'provider' => '', 'host_match_type' => 0, 'host_match' => '',
		'address_match' => '', 'tag_name' => '', 'tag_match' => '', 'ignore_sender' => '', 'host_template_id' => 0,
		'site' => '', 'location' => '', 'external_id' => '', 'description' => '', 'stream_timeout' => 0);
}

function stream_test_sender(array $sender = array()): array {
	return $sender + array('host' => 'nyc-r12-web01', 'address' => '10.20.30.40', 'provider_id' => 2, 'provider' => 'telegraf',
		'tags' => array('datacenter' => 'NYC1', 'rack' => 'R12'));
}

it('matches wildcards and regular expressions case insensitively with captures', function () {
	$wildcard = stream_test_rule(array('host_match_type' => STREAM_RULE_HOST_WILDCARD, 'host_match' => 'NYC-r*-web??'));
	$regex    = stream_test_rule(array('host_match_type' => STREAM_RULE_HOST_REGEX, 'host_match' => '^(nyc|lon)-r(\d+)-'));

	expect(stream_rule_matches($wildcard, stream_test_sender()))->toBe(array('nyc-r12-web01', '12', '0', '1'));
	expect(stream_rule_matches($wildcard, stream_test_sender(array('host' => 'nyc-r12-db01'))))->toBeNull();
	expect(stream_rule_matches($regex, stream_test_sender()))->toBe(array('nyc-r12-', 'nyc', '12'));
	expect(stream_rule_matches($regex, stream_test_sender(array('host' => 'sfo-r1-web01'))))->toBeNull();
});

it('matches providers, IPv4 and IPv6 networks and tags', function () {
	expect(stream_rule_matches(stream_test_rule(array('provider' => 'collectd')), stream_test_sender()))->toBeNull();
	expect(stream_rule_matches(stream_test_rule(array('provider' => 'telegraf')), stream_test_sender()))->toBe(array());

	$networks = stream_test_rule(array('address_match' => '192.0.2.0/24, 10.20.0.0/14 2001:db8::/32'));

	expect(stream_rule_matches($networks, stream_test_sender()))->not->toBeNull();
	expect(stream_rule_matches($networks, stream_test_sender(array('address' => '10.24.0.1'))))->toBeNull();
	expect(stream_rule_matches($networks, stream_test_sender(array('address' => '2001:db8:1::5'))))->not->toBeNull();
	expect(stream_rule_matches($networks, stream_test_sender(array('address' => 'nyc-r12-web01'))))->toBeNull();

	expect(stream_rule_matches(stream_test_rule(array('tag_name' => 'datacenter', 'tag_match' => '^nyc')), stream_test_sender()))->not->toBeNull();
	expect(stream_rule_matches(stream_test_rule(array('tag_name' => 'datacenter', 'tag_match' => '^lon')), stream_test_sender()))->toBeNull();
	expect(stream_rule_matches(stream_test_rule(array('tag_name' => 'role')), stream_test_sender()))->toBeNull();

	expect(stream_rule_networks_valid('192.0.2.0/24 2001:db8::/32 10.1.1.1'))->toBeTrue();
	expect(stream_rule_networks_valid('192.0.2.0/33'))->toBeFalse();
	expect(stream_rule_networks_valid('web01'))->toBeFalse();
	expect(stream_rule_pattern_valid('^(nyc', STREAM_RULE_HOST_REGEX))->toBeFalse();
});

it('uses the first enabled matching rule and substitutes its values', function () {
	$rules = array(
		stream_test_rule(array('id' => 1, 'enabled' => '', 'ignore_sender' => 'on')),
		stream_test_rule(array('id' => 2, 'host_match_type' => STREAM_RULE_HOST_REGEX, 'host_match' => '^(nyc)-r(\d+)-',
			'host_template_id' => 7, 'site' => '|tag:datacenter|', 'location' => 'Rack |host:2|', 'external_id' => '|tag:missing|',
			'description' => '|provider| |host| (|address|)', 'stream_timeout' => 900)),
		stream_test_rule(array('id' => 3, 'ignore_sender' => 'on')),
	);

	expect(stream_rule_device(stream_rule_find($rules, stream_test_sender()), stream_test_sender()))->toBe(array(
		'rule_id'          => 2,
		'ignore'           => false,
		'host_template_id' => 7,
		'stream_timeout'   => 900,
		'site'             => 'NYC1',
		'location'         => 'Rack 12',
		'external_id'      => '',
		'description'      => 'telegraf nyc-r12-web01 (10.20.30.40)',
		'attach_match'     => '',
		'attach_value'     => '',
	));

	$other = stream_test_sender(array('host' => 'lon-r1-web01'));

	expect(stream_rule_device(stream_rule_find($rules, $other), $other)['ignore'])->toBeTrue();
	expect(stream_rule_device(stream_rule_find(array(), $other), $other)['rule_id'])->toBe(0);
	expect(stream_rule_tag_names($rules))->toBe(array('datacenter', 'missing'));
});

it('attaches by the rule column and substitutes the name to look for', function () {
	$rule   = stream_test_rule(array('host_match_type' => STREAM_RULE_HOST_WILDCARD, 'host_match' => '*-web??', 'attach_match' => 'sysname', 'attach_value' => '|host:1|.|tag:datacenter|'));
	$device = stream_rule_device(stream_rule_find(array($rule), stream_test_sender()), stream_test_sender());

	expect($device['attach_match'])->toBe('sysname');
	expect($device['attach_value'])->toBe('nyc-r12.NYC1');

	// An empty value looks for the sender's own name; an unknown column does not attach
	$device = stream_rule_device(array('rule' => stream_test_rule(array('attach_match' => 'any', 'attach_value' => '')), 'captures' => array()), stream_test_sender());

	expect($device['attach_value'])->toBe('nyc-r12-web01');
	expect(stream_rule_device(array('rule' => stream_test_rule(array('attach_match' => 'bogus')), 'captures' => array()), stream_test_sender())['attach_match'])->toBe('');
	expect(stream_rule_tag_names(array($rule)))->toBe(array('datacenter'));
});
it('sets a Device\'s Site and Location again from its rule when a tag the rules read changes', function () {
	$names = array('site', 'location');

	expect(stream_rule_tags_changed(array('site' => 'NYC1'), array('site' => 'NYC1', 'cpu' => '0'), $names))->toBeFalse()
		->and(stream_rule_tags_changed(array('site' => 'NYC1'), array('cpu' => '0'), $names))->toBeFalse()
		->and(stream_rule_tags_changed(array('site' => 'NYC1'), array('site' => 'LON2'), $names))->toBeTrue()
		->and(stream_rule_tags_changed(array(), array('location' => 'Rack 12'), $names))->toBeTrue();

	$GLOBALS['__test_db_affected_rows'] = 1;
	$GLOBALS['__test_db_routes']        = array(
		array('/FROM stream_device_rules/', array(stream_test_rule(array('site' => '|tag:site|', 'location' => 'Rack |tag:rack|')))),
		array('/SELECT id FROM sites WHERE name = \?/', 4),
	);

	$sender = array('host' => 'srl1', 'address' => '192.0.2.7', 'provider_id' => 9, 'provider' => 'openconfig_gnmi', 'tags' => array('site' => 'LON2', 'rack' => 'R3'));

	expect(stream_rule_refresh_device(132, $sender))->toBeTrue();

	$update = array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return preg_match('/UPDATE host\s+SET/', $call['sql']);
	}));

	expect($update[0]['sql'])->toContain('site_id = ?, location = ?')
		->and($update[0]['sql'])->toContain('availability_method = ?')
		->and($update[0]['params'])->toBe(array(4, 'Rack R3', 132, AVAIL_STREAM));
});
