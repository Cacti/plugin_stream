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

/**
 * Caches of the receive path.  stream.php runs once per HTTP request, so a
 * PHP static starts empty on every POST.  When APCu is available the
 * answers are also shared by every worker of the web server, which keeps a
 * busy HTTPS receiver from repeating the same lookups for each request.
 * The long running receivers (MQTT, AMQP, statsd) keep them in the process
 * either way.  Every entry expires after its time to live, so a change made
 * elsewhere, such as in another process or by a CLI tool, which has APCu
 * memory of its own, is seen within that time.
 *
 * Entries are kept per Cacti database, so several Cacti installations on one
 * web server do not share them.
 */

/**
 * The process store: name => key => array(value, expires).
 *
 * @return array A reference to the store.
 */
function &stream_cache_store(): array {
	static $store = array();

	return $store;
}

/*
 * Entries per cache name a process keeps.  Keys such as sender names are
 * chosen by senders, and the receivers run for months, so the store must not
 * grow with every name a sender invents.
 */
const STREAM_CACHE_MAX_ENTRIES = 10000;

/**
 * Sets a key of a map that holds at most $max keys: a new key beyond the
 * limit replaces the oldest.  Used for state the parsers and receivers keep
 * per sender chosen name.
 *
 * @param array      $map   The map, updated.
 * @param int|string $key   The key.
 * @param mixed      $value The value.
 * @param int        $max   The most keys to keep.
 *
 * @return bool True when an older key made room.
 */
function stream_bounded_set(array &$map, $key, $value, int $max): bool {
	$evicted = false;

	if (!array_key_exists($key, $map) && cacti_sizeof($map) >= $max) {
		unset($map[array_key_first($map)]);

		$evicted = true;
	}

	$map[$key] = $value;

	return $evicted;
}

/**
 * Stores an entry in the process store.  At the limit, expired entries of
 * the cache are removed first, then the oldest.
 *
 * @param string $name  The cache name.
 * @param string $key   The entry key.
 * @param array  $entry The value and its expiry.
 *
 * @return void
 */
function stream_cache_put(string $name, string $key, array $entry): void {
	$store = &stream_cache_store();

	if (!isset($store[$name])) {
		$store[$name] = array();
	}

	if (!isset($store[$name][$key]) && cacti_sizeof($store[$name]) >= STREAM_CACHE_MAX_ENTRIES) {
		$now = time();

		foreach ($store[$name] as $old => $held) {
			if ($held[1] <= $now) {
				unset($store[$name][$old]);
			}
		}
	}

	stream_bounded_set($store[$name], $key, $entry, STREAM_CACHE_MAX_ENTRIES);
}

/**
 * Tells whether APCu shares the cache between processes.
 *
 * @return bool True when APCu is loaded and enabled.
 */
function stream_cache_shared(): bool {
	return function_exists('apcu_enabled') && apcu_enabled();
}

/**
 * The APCu key of an entry.
 *
 * @param string $name The cache name.
 * @param string $key  The entry key.
 *
 * @return string The key.
 */
function stream_cache_key(string $name, string $key): string {
	global $database_hostname, $database_port, $database_default;

	return 'cacti_stream:' . substr(md5($database_hostname . '|' . $database_port . '|' . $database_default), 0, 12) . ':' . $name . ':' . $key;
}

/**
 * Reads an entry.
 *
 * @param string $name  The cache name.
 * @param string $key   The entry key.
 * @param bool   $found Set to whether the entry was found.
 *
 * @return mixed The value, or null when it was not found.
 */
function stream_cache_fetch(string $name, string $key, ?bool &$found = null) {
	$store = &stream_cache_store();

	if (isset($store[$name][$key]) && $store[$name][$key][1] > time()) {
		$found = true;

		return $store[$name][$key][0];
	}

	if (stream_cache_shared()) {
		$entry = apcu_fetch(stream_cache_key($name, $key), $success);

		if ($success && is_array($entry) && $entry[1] > time()) {
			stream_cache_put($name, $key, $entry);

			$found = true;

			return $entry[0];
		}
	}

	$found = false;

	return null;
}

/**
 * Stores an entry.
 *
 * @param string $name  The cache name.
 * @param string $key   The entry key.
 * @param mixed  $value The value.
 * @param int    $ttl   Seconds to keep it.
 *
 * @return void
 */
function stream_cache_set(string $name, string $key, $value, int $ttl): void {
	$entry = array($value, time() + $ttl);

	stream_cache_put($name, $key, $entry);

	if (stream_cache_shared()) {
		apcu_store(stream_cache_key($name, $key), $entry, $ttl);
	}
}

/**
 * Reads an entry, loading and storing it when it is missing or expired.
 *
 * @param string   $name   The cache name.
 * @param string   $key    The entry key.
 * @param int      $ttl    Seconds to keep a loaded value.
 * @param callable $loader Returns the value.
 *
 * @return mixed The value.
 */
function stream_cache_get(string $name, string $key, int $ttl, callable $loader) {
	$value = stream_cache_fetch($name, $key, $found);

	if (!$found) {
		$value = $loader();

		stream_cache_set($name, $key, $value, $ttl);
	}

	return $value;
}

/**
 * Removes an entry, so the next read loads it again.  A CLI process only
 * reaches its own APCu memory; web workers see the change once their entry
 * expires.
 *
 * @param string $name The cache name.
 * @param string $key  The entry key.
 *
 * @return void
 */
function stream_cache_delete(string $name, string $key): void {
	$store = &stream_cache_store();

	unset($store[$name][$key]);

	if (stream_cache_shared()) {
		apcu_delete(stream_cache_key($name, $key));
	}
}

/**
 * Removes the entries of a cache from this process only, to free memory.
 *
 * @param string $name The cache name.
 *
 * @return void
 */
function stream_cache_release(string $name): void {
	$store = &stream_cache_store();

	unset($store[$name]);
}

/**
 * Tells whether work done at most once per period is due: true for the
 * first caller of the period, false for every other caller in any process
 * sharing the cache.
 *
 * @param string $name The cache name.
 * @param string $key  The entry key.
 * @param int    $ttl  The period in seconds.
 *
 * @return bool True when the caller should do the work.
 */
function stream_cache_once(string $name, string $key, int $ttl): bool {
	$store = &stream_cache_store();

	if (isset($store[$name][$key]) && $store[$name][$key][1] > time()) {
		return false;
	}

	$entry = array(true, time() + $ttl);

	stream_cache_put($name, $key, $entry);

	if (stream_cache_shared()) {
		return apcu_add(stream_cache_key($name, $key), $entry, $ttl);
	}

	return true;
}

/**
 * Empties the process store, for tests and long running receivers that
 * reload their configuration.
 *
 * @return void
 */
function stream_cache_reset(): void {
	$store = &stream_cache_store();

	$store = array();
}