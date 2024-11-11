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

function process_telegraf(&$json, $host) {
	$pjson = array();

	if (isset($json['metrics']) && cacti_sizeof($json['metrics'])) {
		foreach($json['metrics'] as $jarray) {
			$pjson[] = $jarray;
		}
	} else {
		$pjson[] = $json;
	}

	$metrics = 0;

	$save = array();
	$save['sequence'] = 0;

	$host_save = array();

	if (PHP_SAPI == 'cli') {
		$save['client_address']   = gethostbyname($host);
		$save['provider_id']      = 2;
		$host_save['provider_id'] = 1;
	} else {
		$save['client_address']   = get_client_addr();
		$save['provider_id']      = 1;
		$host_save['provider_id'] = 1;
	}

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
								$host_save['last_observed'] = date('Y-d-m H:i:s');

								$host_id = db_fetch_cell_prepared('SELECT id
									FROM host
									WHERE hostname IN (?, ?)',
									array($host, $ip));

								if ($host_id > 0) {
									$host_save['host_id'] = $host_id;
								} else {
									$host_save['host_id'] = 0;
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

					if (sizeof($detail)) {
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
			foreach($fields as $name => $value) {
				$save['field'] = $name;
				$save['value'] = $value;
				sql_save($save, 'stream_metrics');
				$metrics++;
			}

			$save = array();
			$save['sequence'] = 0;
		}
	}

	db_execute_prepared('REPLACE INTO stream_hosts
		(provider_id, host, host_id)
		VALUES (?, ?, ?)',
		array($host_save['provider_id'], $host_save['host'], $host_save['host_id']));

	return $metrics;
}

