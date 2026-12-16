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
		'stream_disabled:*'            => array('Stream Device Disabled but Its Sender Still Reports', 86400),
		'stream_exclusive:*'           => array('Stream Values Dropped for Devices Reporting to Several Data Collectors', 3600),
		'stream_offline:*'             => array('Stream Device Automation Waiting for an Offline Data Collector', 3600),
		'stream_boost_disabled'        => array('Stream Data Sources Need Boost', 14400),
		'stream_dashboard_not_ready:*' => array('Stream Dashboard Tables Missing Until the Upgrade Runs', 3600),
		'stream_upgrade_stale_code'    => array('Stream Upgrade Waiting for PHP to Load the New Code', 600),
		'stream_core_support'          => array('Stream Plugin Stopped as Cacti Lacks Stream Device Support', 3600),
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
 * Decides whether a notification of the plugin is sent now, through Cacti's
 * debounce_run_notification().  The first time a process raises a
 * notification no pattern matches, as when Cacti gained Administrative
 * Notifications after the plugin was installed, the plugin's patterns are
 * registered first.
 *
 * @param string     $name     The notification, a key of stream_notifications() without ':*'.
 * @param string|int $instance What it is about, such as a sender or Receiver id; ignored for a notification without instances.
 *
 * @return bool True when the notification should be sent.
 */
function stream_notify(string $name, $instance = ''): bool {
	if (!function_exists('debounce_run_notification')) {
		return true;
	}

	$known = stream_notifications();
	$id    = stream_notification_id($name, (string) $instance);

	$available = function_exists('admin_notifications_available') && admin_notifications_available();

	if (empty($GLOBALS['stream_notifications_checked']) && $available && function_exists('admin_notification_find')) {
		// An exact match imported by core says nothing about the other patterns.
		if (!cacti_sizeof(admin_notification_find('stream_ambiguous:'))) {
			stream_notifications_register();
		}

		$GLOBALS['stream_notifications_checked'] = true;
	}

	if (isset($known[$name . ':*'])) {
		// Only the separator between the two parts changed. The sender itself can contain colons.
		if ($name === 'stream_ignore' || $name === 'stream_statsd_cap') {
			$instance = implode('_', explode(':', (string) $instance, 2));
		}

		$legacy = $name . '_' . $instance;

		if (!$available) {
			$id = $legacy;
		} elseif (function_exists('admin_notification_db')) {
			// Keep an administrator's exact override and its original debounce key.
			// A newer explicit override wins when both names were customized.
			$override = db_fetch_cell_prepared('SELECT pattern
				FROM admin_notifications
				WHERE match_type = "exact"
				AND pattern IN (?, ?)
				AND custom = "on"
				AND BINARY source IN ("stream", "unknown")
				ORDER BY pattern = ? DESC
				LIMIT 1',
				array($id, $legacy, $id), '', true, admin_notification_db());

			// Use the stored spelling when the database matched a different case.
			if (is_string($override) && $override !== '') {
				$id = $override;
			} else {
				// An administrator can also have turned an earlier id into a pattern, such as stream_ambiguous_*.
				$prefix = db_fetch_cell_prepared('SELECT pattern
					FROM admin_notifications
					WHERE match_type = "prefix"
					AND custom = "on"
					AND BINARY source IN ("stream", "unknown")
					AND CHAR_LENGTH(pattern) > ?
					AND (LEFT(?, CHAR_LENGTH(pattern)) = pattern OR LEFT(?, CHAR_LENGTH(pattern)) = pattern)
					ORDER BY CHAR_LENGTH(pattern) DESC, LEFT(?, CHAR_LENGTH(pattern)) = pattern DESC
					LIMIT 1',
					array(strlen($name), $id, $legacy, $id), '', true, admin_notification_db());

				if (is_string($prefix) && substr($prefix, strlen($name), 1) === '_') {
					$id = $legacy;
				}
			}
		}
	}

	return debounce_run_notification($id, ($known[$name . ':*'] ?? $known[$name] ?? array('', 3600))[1]);
}

/**
 * Registers the plugin's Notification Patterns with Cacti, taking over the
 * ones raised before they were registered and refreshing the name and
 * interval of those an administrator has not changed, then removes the
 * unchanged patterns discovered from the per instance ids earlier versions
 * raised, such as stream_ambiguous_<sender>, or imported by Cacti when it
 * gained Administrative Notifications.  Nothing happens on a Cacti without
 * them.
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

	if (!function_exists('admin_notification_delete') || !function_exists('admin_notification_db')) {
		return;
	}

	$rows = db_fetch_assoc_prepared('SELECT id, pattern, source
		FROM admin_notifications
		WHERE BINARY source IN (?, ?)
		AND discovered = ?
		AND custom != ?',
		array('stream', 'unknown', 'on', 'on'), true, admin_notification_db());

	if (!is_array($rows)) {
		return;
	}

	$ids = array();

	foreach ($rows as $row) {
		// Cacti does not know which plugin raised the ids it imports, so it stores them as 'unknown'
		if ($row['source'] == 'stream' || stream_notification_is_instance($row['pattern'])) {
			$ids[] = $row['id'];
		}
	}

	if (cacti_sizeof($ids)) {
		admin_notification_delete($ids);
	}
}

/**
 * Tells whether a notification id is one the plugin raises about an
 * instance, in the current form '<name>:<instance>' or in the earlier form
 * '<name>_<instance>'.
 *
 * @param string $id The notification id.
 *
 * @return bool True for an id of the plugin.
 */
function stream_notification_is_instance(string $id): bool {
	foreach (array_keys(stream_notifications()) as $pattern) {
		$name = substr($pattern, 0, -2);

		if (substr($pattern, -2) == ':*' && (strncmp($id, $name . ':', strlen($name) + 1) === 0 || strncmp($id, $name . '_', strlen($name) + 1) === 0)) {
			return true;
		}
	}

	return false;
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
