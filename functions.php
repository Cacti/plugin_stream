<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2024 The Cacti Group                                 |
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

function process_telegraf(&$json, $host, $receiver_id = 1, $provider_id = 1) {
	$pjson = array();

	if (isset($json['metrics']) && cacti_sizeof($json['metrics'])) {
		foreach($json['metrics'] as $jarray) {
			$pjson[] = $jarray;
		}
	} else {
		$pjson[] = $json;
	}

	$metrics = 0;

	/* for updating records in the cache table */
	$save   = array();

	/* for template checkings */
	$csaves = array();

	$save['sequence']    = 0;
	$save['provider_id'] = $provider_id;
	$save['receiver_id'] = $receiver_id;

	$host_save = array();

	foreach($pjson as $json) {
		foreach($json as $key => $detail) {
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
									WHERE hostname IN (?, ?)',
									array($host, $ip));

								if ($host_id > 0) {
									$host_save['host_id'] = $host_id;
									$save['host_id'] = $host_id;
								} else {
									$host_save['host_id'] = 0;
									$save['host_id'] = 0;
									cacti_log('Unknown Cacti Host');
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
//				sql_save($save, 'stream_metrics');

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

function stream_detect_templates_and_store(&$saves) {
	static $mapped_templates         = array();
	static $processed_host_templates = array();
	static $data_input_id = false;

	$saves_unmapped = array();
	$saves_mapped   = array();

	//return true;

	if ($data_input_id === false) {
		$data_input_id = db_fetch_cell_prepared('SELECT id
			FROM data_input
			WHERE hash = ?',
			array('7ed649bfa9cd627d7482b7700e88db53'));
	}

	$processed_templates = array();

	if (cacti_sizeof($saves)) {
		foreach($saves as $s) {
			/* check for a new host and add it if not */
			if ($s['host_id'] == 0) {
				if (stream_is_approved_host($s['host']) && read_config_option('stream_host_automation') == 'on') {
					/* create the device as it's approved */
					//$s['host_id'] = api_device_save();

					/* set last updated time as applicable */
				} else {
					/* enter the host into an unapproved host table */
					$saves_unmapped[] = $s;

					continue;
				}
			} else {
				/* set the last updated time as applicable */
				$saves_unmapped[] = $s;

				continue;
			}

			$key = "{$s['class']}||{$s['class_index']}||{$s['field']}";

			if ($s['host_id'] > 0) {
				if (!isset($mapped_templates[$key])) {
					// Check for a valid template mapping
					// And make it.
					$data_template_id = db_fetch_cell('SELECT dtd.id
						FROM data_template_data AS dtd
						INNER JOIN data_template_rrd AS dtr
						ON dtd.id = dtr.data_template_data_id
						INNER JOIN stream_provider_templates AS spt
						ON dtd.id = spt.data_template_id
						WHERE data_source_name = ?
						AND dtd.local_data_id = 0
						AND dtr.data_input_id = ?
						AND spt.provider_id = ?',
						array(
							$s['field'],
							$data_input_id,
							$s['provider_id']
						)
					);

					if (!empty($data_template_id)) {
						/* find the mapped graph templates */
						$templates = db_fetch_assoc('SELECT DISTINCT gti.graph_template_id, dtr.data_template_id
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
					 * The cache_array, which is retured from the create complete graph from template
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
							// $suggested_values['cg'][graph_template_id]['graph_template'][field_name] = $value  // graph template
							// $suggested_values['cg'][graph_template_id]['graph_template_item'][graph_template_item_id][field_name] = $value  // graph template item
							// $suggested_values['cg'][data_template_id]['data_template'][field_name] = $value  // data template
							// $suggested_values['cg'][data_template_id]['data_template_item'][data_template_item_id][field_name] = $value  // data template item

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

	if (cacti_sizeof($saves_unmapped)) {
		foreach($saves_unmapped as $s) {
			if (!isset($s['class_index']) || $s['class_index'] == null) {
				$s['class_index'] = '';
			}

			$save = array();

			$save['provider_id']   = $s['provider_id'];
			$save['receiver_id']   = $s['receiver_id'];
			$save['host']          = $s['host'];
			$save['host_id']       = $s['host_id'];
			$save['field']         = $s['field'];
			$save['class']         = $s['class'];
			$save['class_index']   = $s['class_index'];
			$save['value']         = $s['value'];
			$save['tags']          = $s['tags'];
			$save['last_observed'] = $s['date_observed'];

			sql_save($save, 'stream_metrics_last');
		}
	}

	return true;
}

function stream_is_approved_host($hostname) {
	return true;
}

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

	$tag_names['site']        = read_config_option('stream_tag_site');
	$tag_names['location']    = read_config_option('stream_tag_location');
	$tag_names['external_id'] = read_config_option('stream_tag_external_id');

	foreach($tag_names as $type => $value) {
		if (empty($value)) {
			unset($tag_names[$type]);
		}
	}

	if ($refresh) {
		$metrics = db_fetch_row_prepared("SELECT provider_id, host, host_id,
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
				(provider_id, host, host_id, host_tags, records, classes, metrics, class_names, last_observed)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE
					host_tags = VALUES(host_tags),
					records = VALUES(records),
					classes = VALUES(classes),
					metrics = VALUES(metrics),
					class_names = VALUES(class_names),
					last_observed = VALUES(last_observed)',
				array(
					$metrics['provider_id'],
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
			AND sp.disabled = ""
			AND sr.disabled = ""',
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

