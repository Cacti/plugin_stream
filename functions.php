<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2025 The Cacti Group                                 |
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
 * Parses a JSON-formatted collectd metrics payload posted to a Stream
 * receiver, converting each metric into a normalized cache row (field
 * name derived from plugin/type/instance, value, dstype, timestamp,
 * etc.), refreshes the source device's tracked status, and detects/
 * applies any matching graph/data templates. Called from
 * stream_receiver.php when a receiver's configured provider is
 * 'collectd'. Warns (and aborts) if the legacy PUTVAL wire format is
 * detected instead of JSON.
 *
 * @param string $raw_post    Reference to the raw HTTP POST body
 *                            (collectd JSON payload).
 * @param string $host        The submitting host's name/address.
 * @param int    $receiver_id The stream_receivers.id that received this
 *                            payload.
 * @param int    $provider_id The stream_providers.id identifying this as
 *                            a collectd payload; defaults to 1.
 *
 * @return int|false The number of individual metrics processed, or false
 *                    when a legacy (non-JSON) collectd payload was
 *                    detected.
 */
function process_collectd(&$raw_post, $host, $receiver_id, $provider_id = 1) {
	if (strpos($raw_post, 'PUTVAL') !== false) {
		$log_message[] = sprintf('WARNING: Detected collectd stream feed from host %s with agent %s.  Change \'Format "JSON"\' in your collectd.conf file and restart!', $host, $agent);
		$email_message .= __('Detected collectd feed from host %s with agent %s, but Format is set to Collectd.  Change \'Format "JSON"\' in your collectd.conf file and restart!', $host, $agent);

		return false;
	}

	$json    = json_decode($raw_post, true, 10, JSON_INVALID_UTF8_IGNORE | JSON_INVALID_UTF8_SUBSTITUTE);
	$csaves  = array();
	$metrics = 0;
	$ip      = gethostbyname($host);

	$host_id = db_fetch_cell_prepared('SELECT id
		FROM host
		WHERE hostname IN (?, ?)
		AND deleted = ""',
		array($host, $ip));

	foreach($json as $r) {
		/* for updating records in the cache table */
		$save   = array();

		$save['sequence']       = 0;
		$save['provider_id']    = $provider_id;
		$save['receiver_id']    = $receiver_id;
		$save['client_address'] = $host;
		$save['tags']           = '';
		$save['host']           = $r['host'];
		$save['host_id']        = $host_id > 0 ? $host_id:0;
		$save['date_observed']  = date('Y-m-d H:i:s', intval($r['time']));
		$save['interval']       = $r['interval'];
		$save['class']          = $r['plugin'];
		$save['class_index']    = $r['plugin_instance'];

		foreach($r['dsnames'] as $index => $name) {
			if ($r['type'] == $r['plugin']) {
				$save['field']  = "{$r['type_instance']}" . ($name != 'value' ? "_{$name}":'');
			} elseif ($r['type_instance'] != '') {
				$save['field']  = "{$r['type']}_{$r['type_instance']}" . ($name != 'value' ? "_{$name}":'');
			} else {
				$save['field']  = "{$r['type']}" . ($name != 'value' ? "_{$name}":'');
			}

			$save['dstype'] = $r['dstypes'][$index];
			$save['value']  = $r['values'][$index];

			$csaves[] = $save;

			$metrics++;
		}
	}

	stream_track_device_status($host);

	stream_detect_templates_and_store($csaves);

	return $metrics;
}

/**
 * Parses a JSON-formatted Telegraf metrics payload (single object or an
 * array under a 'metrics' key) posted to a Stream receiver, extracting
 * host/tag/field data into normalized cache rows, refreshes the source
 * device's tracked status, and detects/applies any matching graph/data
 * templates. Called from stream_receiver.php when a receiver's
 * configured provider is 'telegraf'.
 *
 * @param string $raw_post    Reference to the raw HTTP POST body
 *                            (Telegraf JSON payload).
 * @param string $host        The submitting host's name/address
 *                            (potentially overridden by a 'host'/
 *                            'hostname' tag found in the payload).
 * @param int    $receiver_id The stream_receivers.id that received this
 *                            payload; defaults to 1.
 * @param int    $provider_id The stream_providers.id identifying this as
 *                            a Telegraf payload; defaults to 1.
 *
 * @return int The number of individual metrics processed.
 */
function process_telegraf(&$raw_post, $host, $receiver_id = 1, $provider_id = 1) {
	$raw_json = json_decode($raw_post, true, 10, JSON_INVALID_UTF8_IGNORE | JSON_INVALID_UTF8_SUBSTITUTE);

	//cacti_log("NOTE: Telegraf Input received from $host", false, 'STREAM');

	$pjson = array();

	if (isset($raw_json['metrics']) && cacti_sizeof($raw_json['metrics'])) {
		//cacti_log("Found JSON with 'metrics' Index for $host", false, 'STREAM');

		foreach($raw_json['metrics'] as $jarray) {
			$pjson[] = $jarray;
		}
	} else {
		//cacti_log("Found JSON with NO 'metrics' Index for $host", false, 'STREAM');

		$pjson[] = $raw_json;
	}

	$metrics = 0;

	/* for updating records in the cache table */
	$save   = array();

	/* for template checkings */
	$csaves = array();

	$save['sequence']    = 0;
	$save['provider_id'] = $provider_id;
	$save['receiver_id'] = $receiver_id;
	$save['host']        = $host;

	$host_save = array();

	foreach($pjson as $index => $json) {
		foreach($json as $key => $detail) {
			// cacti_log("Host $host, Processing $key with " . json_encode($detail), false, 'STREAM');

			switch($key) {
				case 'fields':
					$fields = $detail;

					break;
				case 'name':
					$save['class'] = $detail;

					break;
				case 'tags':
					foreach($detail as $name => $value) {
						switch($name) {
							case 'host':
								$host = $value;
								$ip   = gethostbyname($host);

								$host_save['host'] = $host;
								$host_save['last_observed'] = date('Y-m-d H:i:s');

								$host_id = db_fetch_cell_prepared('SELECT id
									FROM host
									WHERE hostname IN (?, ?)
									AND deleted = ""',
									array($host, $ip));

								if ($host_id > 0) {
									$host_save['host_id'] = $host_id;
									$save['host_id'] = $host_id;
								} else {
									$host_save['host_id'] = 0;
									$save['host_id'] = 0;
								}

								$save['host'] = $value;
								unset($detail['host']);

								break;
							case 'name':
								$save['class_index'] = $value;
								unset($detail['name']);

								break;
							case 'cpu':
								$save['class_index'] = $value;
								unset($detail['cpu']);

								break;
							case 'device':
								$save['class_index'] = $value;
								unset($detail['device']);

								break;
							case 'agent_host':
								unset($detail['agent_host']);

								break;
							case 'hostname':
								$save['host'] = $value;
								unset($detail['hostname']);

								break;
							case 'interface':
								$save['class_index'] = $detail['interface'];
								unset($detail['interface']);

								break;
							case 'ifDescr':
								$save['class_index'] = $detail['ifDescr'];
								unset($detail['ifDescr']);

								break;
						}
					}

					if (cacti_sizeof($detail)) {
						$save['tags'] = json_encode($detail);
					}

					break;
				case 'timestamp':
					$save['date_observed']      = date('Y-m-d H:i:s', $detail);
					$host_save['last_observed'] = date('Y-m-d H:i:s', $detail);

					break;
			}
		}

		if (isset($save['date_observed']) && is_array($fields)) {
			if (!isset($save['tags'])) {
				$save['tags'] = json_encode(array());
			}

			foreach($fields as $name => $value) {
				$save['field'] = $name;
				$save['value'] = $value;

				$csaves[] = $save;
				$metrics++;
			}

			$save = array();

			$save['sequence']    = 0;
			$save['provider_id'] = $provider_id;
			$save['receiver_id'] = $receiver_id;
		}
	}

	stream_track_device_status($host);

	stream_detect_templates_and_store($csaves);

	return $metrics;
}

/**
 * Determines whether a string is valid JSON. Used throughout this
 * plugin's receiver-processing code before attempting to decode a
 * payload as JSON.
 *
 * @param string $string The string to check.
 *
 * @return bool True when $string decodes as valid JSON.
 */
function is_json($string) {
	json_decode($string);

	return json_last_error() === JSON_ERROR_NONE;
}

/**
 * Processes a batch of normalized metric cache rows from a Stream
 * receiver: auto-creates approved-but-unknown devices (when host
 * automation is enabled), resolves each metric's mapped graph/data
 * templates via stream_providers_templates, and upserts each metric's
 * latest value into stream_metrics_last. Called from
 * process_collectd()/process_telegraf() (and other provider parsers)
 * after building a batch of parsed metrics.
 *
 * @param array &$saves Reference to the list of normalized metric rows
 *                       to process/store.
 *
 * @return bool Always returns true.
 *
 * @global array $config Cacti global configuration array; used when
 *                        auto-creating a new device via api_device_save().
 */
function stream_detect_templates_and_store(&$saves) {
	global $config;

	include_once(CACTI_PATH_LIBRARY . '/api_device.php');
	include_once(CACTI_PATH_LIBRARY . '/api_automation.php');
	include_once(CACTI_PATH_LIBRARY . '/api_data_source.php');
	include_once(CACTI_PATH_LIBRARY . '/api_device.php');
	include_once(CACTI_PATH_LIBRARY . '/api_graph.php');
	include_once(CACTI_PATH_LIBRARY . '/api_tree.php');
	include_once(CACTI_PATH_LIBRARY . '/data_query.php');
	include_once(CACTI_PATH_LIBRARY . '/html_tree.php');
	include_once(CACTI_PATH_LIBRARY . '/ping.php');
	include_once(CACTI_PATH_LIBRARY . '/poller.php');
	include_once(CACTI_PATH_LIBRARY . '/reports.php');
	include_once(CACTI_PATH_LIBRARY . '/snmp.php');
	include_once(CACTI_PATH_LIBRARY . '/template.php');
	include_once(CACTI_PATH_LIBRARY . '/utility.php');

	static $mapped_templates         = array();
	static $processed_host_templates = array();
	static $added_devices            = array();

	static $data_input_id = false;
	static $data_query_id = false;

	$saves_unmapped = array();
	$saves_mapped   = array();

	//return true;

	if ($data_input_id === false) {
		$data_input_id = db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array('7ed649bfa9cd627d7482b7700e88db53'));
	}

	if ($data_query_id === false) {
		$data_query_id = db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array('8489967af7ec4addacc6a67ca4e36c16'));
	}

	$processed_templates = array();

	if (cacti_sizeof($saves)) {
		foreach($saves as $s) {
			if (!isset($s['class_index'])) {
				$s['class_index'] = '';
			}

			/* check for a new host and add it if not */
			if ($s['host_id'] == 0 && !isset($added_devices[$s['host']])) {
				if (stream_is_approved_host($s['host']) && read_config_option('stream_host_automation') == 'on') {
					// cacti_log("Approved Host {$s['host']}", false, 'STREAM');
					$site_id     = stream_detect_site_id($s);
					$location    = stream_detect_location($s);
					$external_id = stream_detect_external_id($s);
					$hostname    = gethostbyname($s['host']);

					/* create the device as it's approved */
					$s['host_id'] = api_device_save(
						0, 0,                              // Host ID, Host Template ID
						$s['host'], $hostname,             // Host Description, Hostname
						'', 0, '', '', 0, 0,               // SNMP Base Info
						'', AVAIL_STREAM,                  // Disabled, Availability
						0, 0, 0, 0,                        // Ping Data
						'',                                // Notes
						'MD5', '', 'AES', '', '', 5, 1,    // SNMPv3, Threads
						$config['poller_id'],              // Data Collector
						$site_id,                          // Site Name
						$external_id,                      // External ID
						$location,                         // Location
						0                                  // Bulk Walk Size
					);

					if ($s['host_id'] > 0) {
						api_plugin_hook_function('host_save', array('host_id' => $s['host_id']));
					}

					$added_devices[$s['host']] = $s['host_id'];

					db_execute_prepared('UPDATE host
						SET status = 3
						WHERE id = ?',
						array($s['host_id']));
				} else {
					/* enter the host into an unapproved host table */
					$saves_unmapped[] = $s;

					continue;
				}
			} elseif (isset($added_devices[$s['host']])) {
				if (isset($added_devices[$s['host']])) {
					$s['host_id'] = $added_devices[$s['host']];
				}

				/* set the last updated time as applicable */
				$saves_unmapped[] = $s;

				continue;
			}

			$key = "{$s['class']}||{$s['class_index']}||{$s['field']}";

			if ($s['host_id'] > 0) {
				if (!isset($mapped_templates[$key])) {
					if ($s['class_index'] == '') {
						$input_id = $data_input_id;
					} else {
						$input_id = $data_query_id;
					}

					// Check for a valid template mapping
					// And make it.
					$data_template_id = db_fetch_cell_prepared('SELECT dtd.id
						FROM data_template_data AS dtd
						INNER JOIN data_template_rrd AS dtr
						ON dtd.local_data_id = dtr.local_data_id
						INNER JOIN stream_providers_templates AS spt
						ON dtd.id = spt.data_template_id
						WHERE data_source_name = ?
						AND dtd.local_data_id = 0
						AND dtd.data_input_id = ?
						AND spt.provider_id = ?',
						array(
							$s['field'],
							$input_id,
							$s['provider_id']
						)
					);

					if (!empty($data_template_id)) {
						/* find the mapped graph templates */
						$templates = db_fetch_assoc_prepared('SELECT DISTINCT gti.graph_template_id, dtr.local_data_id
							FROM graph_templates_item AS gti
							INNER JOIN data_template_rrd AS dtr
							ON dtr.id = gti.task_item_id
							WHERE dtr.data_template_id = ?',
							array($data_template_id));

						/* store the graph template in the cache */
						if (cacti_sizeof($templates)) {
							foreach($templates as $t) {
								$mapped_templates[$key] = $t;
							}
						}
					}
				}

				/* now check for the presence of templates and process */
				if (isset($mapped_templates[$key])) {
					/**
					 * The cache_array, which is returned from the create complete graph from template
					 * has the following indexes:
					 *
					 * 'local_graph_id' - The graph that was created
					 * 'local_data_id'  - An array of local_data_id's by data template for the Graph
					 */
					if (isset($processes_host_template[$s['host_id']][$key])) {
						/* set the graph and data attributes now */
						$cache_array = $processed_host_templates[$s['host_id']][$key];
					} else {
						/* create complete graph from template */
						$suggested_values = array();

						foreach($mapped_templates as $gt) {
							if ($s['class_index'] != '') {
								// $suggested_values['cg'][graph_template_id]['graph_template'][field_name] = $value  // graph template
								// $suggested_values['cg'][graph_template_id]['graph_template_item'][graph_template_item_id][field_name] = $value  // graph template item
								// $suggested_values['cg'][data_template_id]['data_template'][field_name] = $value  // data template
								// $suggested_values['cg'][data_template_id]['data_template_item'][data_template_item_id][field_name] = $value  // data template item
							} else {
							}

							//$cache_array = create_complete_graph_from_template($gt, $s['host_id'], 0, $suggested_values);
							//$processed_host_templates[$s['host_id'][$key] = $cache_array;
						}
					}
				} else {
					/* put entries from receiver into unmapped table */
				}
			}
		}
	}

	$sql_prefix = 'INSERT INTO stream_metrics_last (provider_id, receiver_id, host, host_id, interval_time, dstype, field, class, class_index, value, tags, last_observed) VALUES ';
	$sql_suffix = ' ON DUPLICATE KEY UPDATE last_observed=VALUES(last_observed), value=VALUES(value)';
	$sql_params = [];
	$sql        = [];

	if (cacti_sizeof($saves)) {
		foreach($saves as $s) {
			if (!isset($s['class_index']) || $s['class_index'] == null) {
				$s['class_index'] = '';
			}

			$sql[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';


			$sql_params[] = $s['provider_id'];
			$sql_params[] = $s['receiver_id'];
			$sql_params[] = $s['host'];
			$sql_params[] = $s['host_id'];
			$sql_params[] = (isset($s['interval']) ? $s['interval']:'-1');
			$sql_params[] = (isset($s['dstype'])   ? $s['dstype']:'guage');
			$sql_params[] = $s['field'];
			$sql_params[] = $s['class'];
			$sql_params[] = $s['class_index'];
			$sql_params[] = $s['value'];
			$sql_params[] = $s['tags'];
			$sql_params[] = $s['date_observed'];
		}
	}

	db_execute_prepared($sql_prefix . implode(', ', $sql) . $sql_suffix, $sql_params);

	return true;
}

/**
 * Determines whether a previously-unknown reporting host is approved for
 * automatic device creation. Currently always returns true (no allow-
 * list/denial logic implemented). Called from
 * stream_detect_templates_and_store() before auto-creating a device for
 * a newly observed host.
 *
 * @param string $hostname The reporting host's name.
 *
 * @return bool Always returns true.
 */
function stream_is_approved_host($hostname) {
	return true;
}

/**
 * Resolves (and auto-creates if necessary) a Cacti site id for a metric
 * row, based on a configured tag name mapped to Cacti's 'site' concept,
 * when tag-based mapping is enabled. Called from
 * stream_detect_templates_and_store() while auto-creating a device for a
 * newly observed host.
 *
 * @param array $s The metric row, including a JSON-encoded 'tags' field.
 *
 * @return int The resolved (or newly created) sites.id, or 0 when tag
 *             mapping is disabled or no matching tag was found.
 */
function stream_detect_site_id($s) {
	if (read_config_option('stream_tag_mapping_enabled') == 'on') {
		$site_index = read_config_option('stream_tag_site');

		if (isset($s['tags']) && $site_index != '') {
			$tags = json_decode($s['tags'], true);

			if (isset($tags[$site_index])) {
				$id = db_fetch_cell_prepared('SELECT id
					FROM sites
					WHERE name = ?',
					array($tags[$site_index]));

				if ($id == 0) {
					$save = array();
					$save['id']   = 0;
					$save['name'] = $tags[$site_index];

					$id = sql_save($save, 'sites');
				}

				return $id;
			}
		}
	}

	return 0;
}

/**
 * Resolves a device's Location value from a configured tag name, when
 * tag-based mapping is enabled. Called from
 * stream_detect_templates_and_store() while auto-creating a device for a
 * newly observed host.
 *
 * @param array $s The metric row, including a JSON-encoded 'tags' field.
 *
 * @return string The resolved location string, or '' when tag mapping is
 *                disabled or no matching tag was found.
 */
function stream_detect_location($s) {
	if (read_config_option('stream_tag_mapping_enabled') == 'on') {
		$location_index = read_config_option('stream_tag_location');

		if (isset($s['tags']) && $location_index != '') {
			$tags = json_decode($s['tags'], true);

			if (isset($tags[$location_index])) {
				return $tags[$location_index];
			}
		}
	}

	return '';
}

/**
 * Resolves a device's External ID value from a configured tag name, when
 * tag-based mapping is enabled. Called from
 * stream_detect_templates_and_store() while auto-creating a device for a
 * newly observed host.
 *
 * @param array $s The metric row, including a JSON-encoded 'tags' field.
 *
 * @return string The resolved external id string, or '' when tag mapping
 *                is disabled or no matching tag was found.
 */
function stream_detect_external_id($s) {
	if (read_config_option('stream_tag_mapping_enabled') == 'on') {
		$external_id_index = read_config_option('stream_tag_external_id');

		if (isset($s['tags']) && $external_id_index != '') {
			$tags = json_decode($s['tags'], true);

			if (isset($tags[$external_id_index])) {
				return $tags[$external_id_index];
			}
		}
	}

	return '';
}

/**
 * Refreshes a reporting host's summary row in stream_hosts (record/class/
 * metric counts, class names, mapped tag names present, last-observed
 * time), throttled to once per minute per host via an in-process static
 * cache to avoid excessive writes on high-frequency streams. Called from
 * process_collectd()/process_telegraf() after processing each batch of
 * metrics for a host.
 *
 * This devices structure will keep track of statistics for active
 * devices. These devices will time out over time and update the
 * stream_receivers and stream_providers tables.
 *
 * @param string $host The reporting host's name.
 *
 * @return bool Always returns true.
 */
function stream_track_device_status($host) {
	/**
	 * This devices structure will keep track of statistics
	 * for active devices.  These devices will time out over time
	 * and update the stream_receivers and stream_providers
	 * tables.
	 */
	static $device_last_update = array();

	$refresh = true;

	if (!isset($device_last_update[$host])) {
		$device_last_update[$host] = time();
	} elseif (time() - $device_last_update[$host] < 60) {
		$refresh = false;
	}

	if (read_config_option('stream_tag_mapping_enabled') == 'on') {
		$tag_names['site']        = read_config_option('stream_tag_site');
		$tag_names['location']    = read_config_option('stream_tag_location');
		$tag_names['external_id'] = read_config_option('stream_tag_external_id');
	}

	foreach($tag_names as $type => $value) {
		if (empty($value)) {
			unset($tag_names[$type]);
		}
	}

	if ($refresh) {
		$metrics = db_fetch_row_prepared("SELECT provider_id, receiver_id, host, host_id,
			COUNT(*) AS records,
			COUNT(DISTINCT class) AS classes,
			COUNT(DISTINCT field) AS metrics,
			GROUP_CONCAT(DISTINCT class) AS class_names,
			GROUP_CONCAT(DISTINCT tags) AS tags,
			MAX(last_observed) AS last_observed
			FROM stream_metrics_last
			WHERE host = ?
			GROUP BY host",
			array($host));

		if (cacti_sizeof($metrics)) {
			$tags = array();

			if (cacti_sizeof($tag_names)) {
				foreach($tag_names as $type => $tag) {
					if ($tag != '') {
						if (strpos($metrics['tags'], "\"$tag\":") !== false) {
							$tags[] = $tag;
						}
					}
				}
			}

			if (cacti_sizeof($tags)) {
				$tag_data = json_encode($tags);
			} else {
				$tag_data = '';
			}

			if ($metrics['class_names'] != '') {
				$metrics['class_names'] = json_encode(explode(',', $metrics['class_names']));
			}

			db_execute_prepared('INSERT INTO stream_hosts
				(receiver_id, host, host_id, host_tags, records, classes, metrics, class_names, last_observed)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					host_id = VALUES(host_id),
					host_tags = VALUES(host_tags),
					records = VALUES(records),
					classes = VALUES(classes),
					metrics = VALUES(metrics),
					class_names = VALUES(class_names),
					last_observed = VALUES(last_observed)',
				array(
					$metrics['receiver_id'],
					$metrics['host'],
					$metrics['host_id'],
					$tag_data,
					$metrics['records'],
					$metrics['classes'],
					$metrics['metrics'],
					$metrics['class_names'],
					$metrics['last_observed']
				)
			);

			$device_last_update[$host] = time();
		}
	}

	return true;
}

/**
 * Determines whether a stream receiver (and its associated provider) is
 * currently enabled, caching the result per-receiver for up to one
 * minute to avoid repeated database lookups on high-frequency streams.
 * Called from stream_receiver.php before processing an incoming payload
 * for a given receiver.
 *
 * @param int $id The stream_receivers.id to check.
 *
 * @return bool True when both the receiver and its provider are enabled.
 */
function is_receiver_enabled($id) {
	static $last_checked = array();
	static $last_status  = array();

	$check = true;

	if (!isset($last_checked[$id])) {
		$last_checked[$id] = time();
	} elseif (time() - $last_checked[$id] < 60) {
		$check = false;
	}

	if ($check) {
		$enabled = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM stream_providers AS sp
			INNER JOIN stream_receivers AS sr
			ON sr.provider_id = sp.id
			WHERE sr.id = ?
			AND sp.enabled = "on"
			AND sr.enabled = "on"',
			array($id));

		$last_status[$id] = $enabled;
		$last_checked[$id] = time();
	} else {
		$enabled = $last_status[$id];
	}

	if ($enabled && api_plugin_is_enabled('stream')) {
		return true;
	} else {
		return false;
	}
}

