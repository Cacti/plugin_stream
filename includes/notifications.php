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
	static $checked = false;

	if (!function_exists('debounce_run_notification')) {
		return true;
	}

	$known = stream_notifications();
	$id    = stream_notification_id($name, (string) $instance);

	if (!$checked && function_exists('admin_notification_find') && function_exists('admin_notifications_available')) {
		$checked = true;

		if (admin_notifications_available() && !cacti_sizeof(admin_notification_find($id))) {
			stream_notifications_register();
		}
	}

	return debounce_run_notification($id, ($known[$name . ':*'] ?? $known[$name] ?? array('', 3600))[1]);
}

/**
 * Registers the plugin's Notification Patterns with Cacti, taking over the
 * ones raised before they were registered and refreshing the name and
 * interval of those an administrator has not changed, then removes the
 * unchanged patterns discovered from the per instance ids earlier versions
 * raised, such as stream_ambiguous_<sender>.  Nothing happens on a Cacti
 * without Administrative Notifications.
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

	$ids = db_fetch_assoc_prepared('SELECT id
		FROM admin_notifications
		WHERE BINARY source = ?
		AND discovered = ?
		AND custom != ?',
		array('stream', 'on', 'on'), true, admin_notification_db());

	if (is_array($ids) && cacti_sizeof($ids)) {
		admin_notification_delete(array_column($ids, 'id'));
	}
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
