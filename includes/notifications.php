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
 * Administrative Notifications: the plugin's notifications are registered
 * with Cacti as Notification Patterns on install and upgrade, and removed on
 * uninstall, so Console > Configuration > Admin Notifications lists each one
 * once by name with its debounce interval.  A notification about one sender,
 * Receiver, Data Collector or data source is raised as '<name>:<instance>',
 * which its '<name>:*' pattern matches, so the instance is debounced
 * separately but never becomes a pattern of its own.  Every notification goes
 * through stream_notify().  On a Cacti without Administrative Notifications
 * the registration does nothing and stream_notify() debounces as before.
 */

/**
 * The plugin's Administrative Notifications.  A pattern ending in ':*' is
 * raised once per instance, which follows the ':'.
 *
 * @return array Notification Patterns keyed to their English description and default debounce interval in seconds.
 */
function stream_notifications(): array {
	return array(
		'stream_unknown'               => array('Stream Protocol Not Supported', 14400),
		'stream_no_receiver:*'         => array('Stream Provider Has No Enabled HTTP/HTTPS Receiver', 14400),
		'stream_unauthorized:*'        => array('Stream Receiver Rejected an Unauthorized Sender', 3600),
		'stream_refused_network:*'     => array('Stream Sender Outside the Allowed Networks of a Receiver', 3600),
		'stream_too_large:*'           => array('Stream Receiver Refused a Request Over the Size Limit', 3600),
		'stream_format:*'              => array('Stream Receiver Was Sent a Format It Does Not Take', 3600),
		'stream_refused:*'             => array('Stream Receiver Dropped Devices It Does Not Allow', 3600),
		'stream_receiver_auth:*'       => array('Stream Receiver Not Started for Missing Credentials', 3600),
		'stream_receiver_error:*'      => array('Stream Receiver Skipped a Message After an Error', 3600),
		'stream_statsd_cap:*'          => array('Stream statsd Receiver Dropped Events', 3600),
		'stream_collectd_putval:*'     => array('Stream collectd Sender Uses the Command Format', 14400),
		'stream_rates:*'               => array('Stream collectd Rates Stored in a Counting Data Source', 14400),
		'stream_sparkplug:*'           => array('Stream Sparkplug B Message Could Not Be Decoded', 3600),
		'stream_sparkplug_alias:*'     => array('Stream Sparkplug B Metrics Received Before the Birth Message', 3600),
		'stream_sample_time:*'         => array('Stream Values Discarded for the Sender Clock', 3600),
		'stream_ambiguous:*'           => array('Stream Sender Matches Several Devices', 86400),
		'stream_ignore:*'              => array('Stream Device Rule Ignores a Sender', 14400),
		'stream_device_limit'          => array('Stream Device Automation Reached the Maximum New Devices per Hour', 3600),
		'stream_device_batch'          => array('Stream Device Automation Reached the Maximum New Devices per Request', 3600),
		'stream_disabled:*'            => array('Stream Device Disabled but Its Sender Still Reports', 86400),
		'stream_exclusive:*'           => array('Stream Values Dropped for Devices Reporting to Several Data Collectors', 3600),
		'stream_offline:*'             => array('Stream Device Automation Waiting for an Offline Data Collector', 3600),
		'stream_boost_disabled'        => array('Stream Data Sources Need Boost', 14400),
		'stream_dashboard_not_ready:*' => array('Stream Dashboard Tables Missing Until the Upgrade Runs', 3600),
		'stream_upgrade_stale_code'    => array('Stream Upgrade Waiting for PHP to Load the New Code', 600),
		'stream_core_support'          => array('Stream Plugin Stopped as Cacti Lacks Stream Device Support', 3600),
		'stream_gnmi_foreign:*'        => array('gNMI Gateway Sent Metrics for Devices It Does Not Stream From', 3600),
		'stream_gnmi_key_changed:*'    => array('gNMI Gateway Registration Refused for Another Public Key', 3600),
		'stream_gnmi_key_missing:*'    => array('gNMI Gateway Has No API Key Until It Registers Through stream.php', 3600),
	);
}

/**
 * The id a notification is raised with: the name, followed for a
 * notification with instances by ':' and the instance, so that its
 * '<name>:*' pattern matches it and no other pattern does.
 *
 * @param string     $name     The notification, a key of stream_notifications() without ':*'.
 * @param string|int $instance What it is about; ignored for a notification without instances.
 *
 * @return string The notification id.
 */
function stream_notification_id(string $name, $instance = ''): string {
	return isset(stream_notifications()[$name . ':*']) ? $name . ':' . $instance : $name;
}

/**
 * Maps a notification id the plugin raised, in this version's form or in
 * the '<name>_<instance>' form of versions before 1.2.8, to the id this
 * version raises for it.
 *
 * @param string $id The id, as stored in a discovered Notification Pattern.
 *
 * @return string The id raised now, or '' when it is not one of the plugin's.
 */
function stream_notification_current_id(string $id): string {
	$known     = stream_notifications();
	$instances = array();

	if (isset($known[$id])) {
		return $id;
	}

	foreach (array_keys($known) as $pattern) {
		if (substr($pattern, -2) == ':*') {
			$instances[] = substr($pattern, 0, -2);
		}
	}

	// the longest name first, so stream_refused_network_4 is not taken for stream_refused
	usort($instances, function ($a, $b) {
		return strlen($b) - strlen($a);
	});

	foreach ($instances as $name) {
		if (strncmp($id, $name . ':', strlen($name) + 1) === 0) {
			return $id;
		}
	}

	foreach ($instances as $name) {
		if (strncmp($id, $name . '_', strlen($name) + 1) !== 0) {
			continue;
		}

		$instance = (string) substr($id, strlen($name) + 1);

		if ($name == 'stream_ignore') {
			// <provider id>_<sender>, the provider id never holds a '_'
			$instance = preg_replace('/_/', ':', $instance, 1);
		} elseif ($name == 'stream_statsd_cap' && preg_match('/^(.*)_([a-f0-9]{32})$/', $instance, $matches)) {
			$instance = $matches[1] . ':' . $matches[2];
		}

		return $name . ':' . $instance;
	}

	return '';
}

/**
 * Reports whether every Notification Pattern of the plugin is registered.
 *
 * @return bool True when they all are.
 */
function stream_notifications_registered(): bool {
	$params = array();

	foreach (array_keys(stream_notifications()) as $pattern) {
		[$text, $match_type] = admin_notification_parse_pattern($pattern);

		$params[] = $text;
		$params[] = $match_type;
	}

	$count = db_fetch_cell_prepared('SELECT COUNT(*)
		FROM admin_notifications
		WHERE BINARY source = ?
		AND discovered != ?
		AND (' . implode(' OR ', array_fill(0, cacti_sizeof($params) / 2, '(pattern = ? AND match_type = ?)')) . ')',
		array_merge(array('stream', 'on'), $params), '', true, admin_notification_db());

	return (int) $count === cacti_sizeof(stream_notifications());
}

/**
 * Decides whether a notification of the plugin is sent now, through Cacti's
 * debounce_run_notification().  The first time a process raises a
 * notification while any of the plugin's patterns is missing, as when Cacti
 * gained Administrative Notifications after the plugin was installed, the
 * patterns are registered first, so no id is discovered on its own.  Only a
 * complete registration is remembered, so a failed one is tried again.
 *
 * @param string     $name     The notification, a key of stream_notifications() without ':*'.
 * @param string|int $instance What it is about, such as a sender or Receiver id; ignored for a notification without instances.
 *
 * @return bool True when the notification should be sent.
 */
function stream_notify(string $name, $instance = ''): bool {
	static $checked = false;

	if (!function_exists('debounce_run_notification')) {
		return true;
	}

	$known = stream_notifications();
	$id    = stream_notification_id($name, (string) $instance);

	if (!$checked && function_exists('admin_notification_register') && function_exists('admin_notification_parse_pattern') && function_exists('admin_notifications_available') && admin_notifications_available()) {
		if (!stream_notifications_registered()) {
			stream_notifications_register();
		}

		$checked = stream_notifications_registered();
	}

	return debounce_run_notification($id, ($known[$name . ':*'] ?? $known[$name] ?? array('', 3600))[1]);
}

/**
 * Registers the plugin's Notification Patterns with Cacti, taking over the
 * ones raised before they were registered and refreshing the name and
 * interval of those an administrator has not changed, then moves the ids
 * discovered before to the patterns: see stream_notifications_migrate().
 * Nothing happens on a Cacti without Administrative Notifications.
 *
 * @return void
 */
function stream_notifications_register(): void {
	if (!function_exists('admin_notification_register') || !function_exists('admin_notifications_available') || !admin_notifications_available()) {
		return;
	}

	foreach (stream_notifications() as $pattern => $details) {
		admin_notification_register($pattern, $details[0], $details[1], 'stream', true, true);
	}

	stream_notifications_migrate();
}

/**
 * Moves the ids of the plugin that were discovered as patterns of their
 * own: by Cacti from the per instance ids earlier versions raised, such as
 * stream_ambiguous_<sender>, or by Cacti's upgrade from the debounce
 * settings it replaces, which it records with the source 'unknown'.  One
 * an administrator has not changed is removed, its debounce state kept by
 * the pattern that matches its current id, so a notification just sent is
 * not sent again.  One an administrator changed, by disabling it or
 * changing its interval, keeps its settings and state as an exact pattern
 * of the current id, which Cacti prefers to the plugin's wildcard, and
 * belongs to the plugin so uninstall removes it.  Ids not of the plugin
 * are left alone.
 *
 * @return void
 */
function stream_notifications_migrate(): void {
	if (!function_exists('admin_notification_db') || !function_exists('admin_notification_delete') || !function_exists('admin_notification_hash')) {
		return;
	}

	$db   = admin_notification_db();
	$rows = db_fetch_assoc_prepared('SELECT id, pattern, source, custom
		FROM admin_notifications
		WHERE discovered = ?
		AND match_type = ?
		AND source IN (?, ?)
		AND pattern LIKE ?
		ORDER BY custom = ? DESC, id',
		array('on', 'exact', 'stream', 'unknown', 'stream\_%', 'on'), true, $db);

	foreach (is_array($rows) ? $rows : array() as $row) {
		$id = stream_notification_current_id($row['pattern']);

		if ($id === '') {
			continue;
		}

		$states = db_fetch_assoc_prepared('SELECT last_logged, last_sent, pending_logged, pending_sent
			FROM admin_notifications_state
			WHERE notification_id = ?',
			array($row['id']), true, $db);

		if ($row['custom'] == 'on') {
			$target = db_fetch_cell_prepared('SELECT id
				FROM admin_notifications
				WHERE pattern = ?
				AND match_type = ?',
				array($id, 'exact'), '', true, $db);

			// a second override of the same id, as both forms were changed, leaves the first in place
			if ($target > 0 && $target != $row['id']) {
				continue;
			}

			// an override of a notification without instances becomes its registration
			db_execute_prepared('UPDATE admin_notifications
				SET pattern = ?, source = ?, discovered = IF(?, "", discovered)
				WHERE id = ?',
				array($id, 'stream', isset(stream_notifications()[$id]) ? 1 : 0, $row['id']), true, $db);

			$target = $row['id'];
		} else {
			$target = stream_notification_find_excluding($id, (int) $row['id']);

			if ($target <= 0) {
				continue;
			}
		}

		db_execute_prepared('DELETE FROM admin_notifications_state
			WHERE notification_id = ?',
			array($row['id']), true, $db);

		foreach (is_array($states) ? $states : array() as $state) {
			db_execute_prepared('INSERT INTO admin_notifications_state
				(hash, notification_id, instance, last_logged, last_sent, pending_logged, pending_sent)
				VALUES (?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE notification_id = VALUES(notification_id),
					last_logged = GREATEST(last_logged, VALUES(last_logged)),
					last_sent = GREATEST(last_sent, VALUES(last_sent)),
					pending_logged = pending_logged + VALUES(pending_logged),
					pending_sent = pending_sent + VALUES(pending_sent)',
				array(admin_notification_hash($id), $target, substr($id, 0, 1024), $state['last_logged'], $state['last_sent'], $state['pending_logged'], $state['pending_sent']), true, $db);
		}

		if ($target != $row['id']) {
			admin_notification_delete(array($row['id']));
		}
	}
}

/**
 * Finds the pattern that will match an id once the discovered pattern of
 * its earlier form is removed: an exact pattern of the id, or the longest
 * matching prefix, as admin_notification_find() does.
 *
 * @param string $id      The notification id.
 * @param int    $exclude The id of the discovered pattern being removed.
 *
 * @return int The admin_notifications id, 0 when none matches.
 */
function stream_notification_find_excluding(string $id, int $exclude): int {
	return (int) db_fetch_cell_prepared('SELECT id
		FROM admin_notifications
		WHERE id != ?
		AND ((match_type = "exact" AND pattern = ?)
		OR (match_type = "prefix" AND pattern != "" AND LEFT(?, CHAR_LENGTH(pattern)) = pattern))
		ORDER BY match_type = "exact" DESC, CHAR_LENGTH(pattern) DESC
		LIMIT 1',
		array($exclude, $id, $id), '', true, admin_notification_db());
}

/**
 * Removes every Notification Pattern of the plugin, registered or
 * discovered, with the debounce state of its ids.
 *
 * @return void
 */
function stream_notifications_unregister(): void {
	if (function_exists('admin_notification_unregister')) {
		admin_notification_unregister('stream');
	}
}
