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

const STREAM_OTLP_MAX_BYTES = 524288;

/**
 * Decode a single gzip member in small pieces to bound temporary allocations.
 * Require the trailer and its checksum, and never silently ignore a second member.
 *
 * @param string $body     The HTTP request body.
 * @param string $encoding The Content-Encoding header.
 *
 * @return array The HTTP status and either JSON input or an OTLP error.
 */
function stream_otlp_body(string $body, string $encoding): array {
	$large = array(413, array('code' => 8, 'message' => 'OTLP batch too large'));
	$bad   = array(400, array('code' => 3, 'message' => 'Invalid gzip body'));
	$size  = strlen($body);

	if ($size > STREAM_OTLP_MAX_BYTES) {
		return $large;
	}

	if ($encoding === 'identity') {
		return array(200, $body);
	}

	if ($encoding !== 'gzip' || !function_exists('inflate_init')) {
		return array(415, array('code' => 3, 'message' => 'Unsupported OTLP content encoding'));
	}

	$stream = inflate_init(ZLIB_ENCODING_GZIP);
	$json   = '';

	// zlib reports malformed input as a warning as well as returning false.
	set_error_handler(static fn () => true, E_WARNING);

	try {
		for ($offset = 0; $offset < $size; $offset += 512) {
			// A corrupt header, payload or CRC is an input error.
			$part = inflate_add($stream, substr($body, $offset, 512), ZLIB_NO_FLUSH);

			if ($part === false) {
				return $bad;
			}

			if (strlen($json) + strlen($part) > STREAM_OTLP_MAX_BYTES) {
				return $large;
			}

			$json .= $part;

			if (inflate_get_status($stream) === ZLIB_STREAM_END) {
				return inflate_get_read_len($stream) === $size ? array(200, $json) : $bad;
			}
		}
	} finally {
		restore_error_handler();
	}

	return $bad;
}

/**
 * Read an OTLP repeated field, distinguishing an omitted list from a malformed one.
 *
 * @param object $parent The enclosing message.
 * @param string $key    The JSON field name.
 *
 * @return array The list of messages.
 */
function stream_otlp_list(object $parent, string $key): array {
	$list = $parent->$key ?? array();

	if (!is_array($list) || (property_exists($parent, $key) && $parent->$key === null)) {
		throw new InvalidArgumentException();
	}

	foreach ($list as $message) {
		if (!is_object($message)) {
			throw new InvalidArgumentException();
		}
	}

	return $list;
}

/**
 * Read scalar dimensions. Never copy arbitrary resource metadata into a metric.
 *
 * @param object $message A resource or data point.
 *
 * @return array The attributes keyed by name.
 */
function stream_otlp_attributes(object $message): array {
	$tags = array();

	foreach (stream_otlp_list($message, 'attributes') as $attribute) {
		$key = $attribute->key ?? null;

		if (!is_string($key) || $key === '' || array_key_exists($key, $tags) || !is_object($attribute->value ?? null)) {
			throw new InvalidArgumentException();
		}

		$value = $attribute->value;
		$text  = $value->stringValue ?? null;

		if (isset($value->intValue) && $key !== 'host.name') {
			if (isset($value->stringValue) || (!is_string($value->intValue) && !is_int($value->intValue))
				|| filter_var($value->intValue, FILTER_VALIDATE_INT) === false) {
				throw new InvalidArgumentException();
			}

			$text = (string) $value->intValue;
		}

		$tags[$key] = is_string($text) ? $text : null;
	}

	return $tags;
}

/**
 * Resolve the instance and field of a catalogued hostmetrics point.
 *
 * @param string $name     The metric name.
 * @param array  $class    Its catalogue entry.
 * @param array  $tags     Point attributes.
 * @param array  $resource Resource attributes.
 *
 * @return array The instance and field, or an empty array for missing dimensions.
 */
function stream_otlp_dimensions(string $name, array $class, array $tags, array $resource): array {
	$keys = array(
		'cpu'                    => $tags['cpu'] ?? $tags['cpu.logical_number'] ?? '',
		'device'                 => $tags['device'] ?? $tags['system.device.name'] ?? $tags['network.interface.name'] ?? '',
		'mountpoint'             => $tags['mountpoint'] ?? $tags['system.filesystem.mountpoint'] ?? '',
		'protocol'               => $tags['protocol'] ?? $tags['network.transport'] ?? '',
		'process.pid'            => $resource['process.pid'] ?? $tags['process.pid'] ?? '',
		'network.interface.name' => $tags['network.interface.name'] ?? '',
		'system.device.name'     => $tags['system.device.name'] ?? '',
	);

	$key   = $class['index'];
	$index = $keys[$key] ?? '';

	if (($key !== '' && $index === '') || strlen($index) > 191 || preg_match('/[\x00-\x1f\x7f]/', $index)) {
		return array();
	}

	$field = 'value';

	if ($class['fields'][0]['field'] !== 'value') {
		$direction = $tags['direction'] ?? $tags['disk.io.direction'] ?? $tags['network.io.direction'] ?? $tags['system.paging.direction'] ?? '';
		$type      = $tags['type'] ?? $tags['system.paging.fault.type'] ?? '';
		$state     = $tags['state'] ?? $tags['cpu.mode'] ?? $tags['system.memory.state'] ?? $tags['system.paging.state']
			?? $tags['system.filesystem.state'] ?? $tags['process.state'] ?? $tags['network.connection.state'] ?? '';

		switch ($name) {
			case 'system.paging.operations':
				$field = $type . '_' . $direction;

				break;
			case 'system.paging.faults':
				$field = $type;

				break;
			case 'system.processes.count':
				$field = $tags['status'] ?? $state;

				break;
			default:
				$field = $direction !== '' ? $direction : $state;
		}
	}

	return array($index, $field);
}

/**
 * Convert one OTLP NumberDataPoint to the Stream cache format.
 *
 * @param object $point    The number data point.
 * @param string $name     The metric name.
 * @param string $type     The data source type determined by the aggregation.
 * @param array  $resource The attributes of the originating resource.
 *
 * @return array A cache row, or an empty array for a rejected point.
 */
function stream_otlp_point(object $point, string $name, string $type, array $resource): array {
	$class = stream_catalogue_class('otlp', $name);
	$nanos = $point->timeUnixNano ?? null;

	if (!$class || ($point->flags ?? 0) !== 0 || (!is_string($nanos) && !is_int($nanos)) || !preg_match('/^[1-9][0-9]{9,19}$/D', (string) $nanos)) {
		return array();
	}

	$time = (int) substr((string) $nanos, 0, -9);

	if (!stream_sample_time_valid($time) || isset($point->asInt) === isset($point->asDouble)) {
		return array();
	}

	$value = $point->asInt ?? $point->asDouble;

	if (isset($point->asInt)) {
		if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT) === false) {
			return array();
		}
	} elseif ((!is_float($value) && !is_int($value)) || !is_finite($value)) {
		return array();
	}

	$tags       = stream_otlp_attributes($point);
	$dimensions = stream_otlp_dimensions($name, $class, $tags, $resource);

	if (!$dimensions) {
		return array();
	}

	list($index, $field) = $dimensions;
	$entry = stream_catalogue_field('otlp', $name, $field);
	$scale = $entry['scale'] ?? 1;
	$tags  = json_encode((object) $tags);

	if (!$entry || strlen($tags) > 255 || !is_finite((float) $value * $scale) || ($type !== 'gauge' && $value < 0)) {
		return array();
	}

	return array(
		'sequence'      => 0,
		'host'          => $resource['host.name'],
		'class'         => $name,
		'class_index'   => $index,
		'field'         => $field,
		'tags'          => $tags,
		'time'          => $time,
		'date_observed' => date('Y-m-d H:i:s', $time),
		'value'         => (string) $value,
		'dstype'        => $type,
		'scale'         => $scale,
	);
}

/**
 * Decode one metric and determine its RRD type from the OTLP aggregation.
 *
 * @param object $metric The OTLP metric.
 *
 * @return array The point list and data source type, empty for unsupported aggregations.
 */
function stream_otlp_metric(object $metric): array {
	$kinds = array_intersect(array('gauge', 'sum', 'histogram', 'exponentialHistogram', 'summary'), array_keys((array) $metric));
	$kind  = reset($kinds);

	if (!is_string($metric->name ?? null) || $metric->name === '' || cacti_sizeof($kinds) !== 1 || !is_object($metric->$kind)) {
		throw new InvalidArgumentException();
	}

	$data = $metric->$kind;
	$type = '';

	if ($kind === 'gauge') {
		$type = 'gauge';
	} elseif ($kind === 'sum') {
		$monotonic   = $data->isMonotonic ?? false;
		$temporality = $data->aggregationTemporality ?? 0;

		if (is_bool($monotonic) && $temporality === 2) {
			$type = $monotonic ? 'derive' : 'gauge';
		} elseif ($monotonic === true && $temporality === 1) {
			$type = 'absolute';
		}
	}

	return array(stream_otlp_list($data, 'dataPoints'), $type);
}

/**
 * Validate a whole request before looking up Devices or writing any samples.
 *
 * @param string $body     An OTLP/HTTP JSON ExportMetricsServiceRequest.
 * @param array  $receiver The authenticated HTTP receiver.
 *
 * @return array Normalized rows, the rejection count and counts by reason.
 */
function stream_otlp_decode(string $body, array $receiver): array {
	stream_memory_reserve(stream_json_memory($body));

	$request = json_decode($body, false, 32, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);

	if (!is_object($request) || (!property_exists($request, 'resourceMetrics') && (array) $request)) {
		throw new InvalidArgumentException();
	}

	$rows     = array();
	$rejected = 0;
	$counts   = array('host' => 0, 'unsupported' => 0, 'invalid' => 0);
	$hosts    = array();

	foreach (stream_otlp_list($request, 'resourceMetrics') as $batch) {
		$resource = $batch->resource ?? new stdClass();

		if (!is_object($resource)) {
			throw new InvalidArgumentException();
		}

		$attributes = stream_otlp_attributes($resource);
		$host       = $attributes['host.name'] ?? '';
		$allowed    = preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,63}$/D', $host)
			&& stream_host_allowed($host, (string) ($receiver['allowed_hosts'] ?? ''));

		foreach (stream_otlp_list($batch, 'scopeMetrics') as $scope) {
			foreach (stream_otlp_list($scope, 'metrics') as $metric) {
				list($points, $type) = stream_otlp_metric($metric);

				foreach ($points as $point) {
					if (cacti_sizeof($rows) + $rejected >= 4096) {
						throw new LengthException();
					}

					$row = $allowed && $type !== '' ? stream_otlp_point($point, $metric->name, $type, $attributes) : array();

					if (!$row) {
						if (!$allowed) {
							$counts['host']++;
						} elseif ($type === '' || !stream_catalogue_class('otlp', $metric->name)) {
							$counts['unsupported']++;
						} else {
							$counts['invalid']++;
						}

						$rejected++;

						continue;
					}

					$hosts[$host] = true;

					if (cacti_sizeof($hosts) > 64) {
						throw new LengthException();
					}

					$rows[] = $row;

					stream_memory_reserve(cacti_sizeof($rows) * STREAM_ROW_MEMORY);
				}
			}
		}
	}

	return array($rows, $rejected, $counts);
}

/**
 * Ingest an authenticated ExportMetricsServiceRequest through the regular Stream pipeline.
 *
 * @param string $body     The bounded JSON request body.
 * @param array  $receiver The enabled receiver.
 *
 * @return array HTTP status, OTLP JSON response and counts for the Receiver.
 */
function stream_otlp_http(string $body, array $receiver): array {
	try {
		list($rows, $rejected, $counts) = stream_otlp_decode($body, $receiver);
	} catch (LengthException $e) {
		return array(413, array('code' => 8, 'message' => 'OTLP batch too large'));
	} catch (JsonException | InvalidArgumentException $e) {
		return array(400, array('code' => 3, 'message' => 'Invalid OTLP metrics request'));
	}

	if ($rows) {
		stream_use_main_database();

		$hosts = array();

		foreach ($rows as &$row) {
			$host = $row['host'];

			$hosts[$host] ??= stream_receiver_lookup_host_id((int) $receiver['id'], $host);

			$row['host_id']     = $hosts[$host];
			$row['receiver_id'] = $receiver['id'];
			$row['provider_id'] = $receiver['provider_id'];
		}

		unset($row);

		$total = cacti_sizeof($rows);

		try {
			$stored = stream_detect_templates_and_store($rows);
		} catch (LengthException $e) {
			return array(413, array('code' => 8, 'message' => 'OTLP batch too large'));
		}

		if (!$stored) {
			return array(503, array('code' => 14, 'message' => 'Metric storage unavailable'));
		}

		$counts['filtered'] = $total - cacti_sizeof($rows);
		$rejected += $counts['filtered'];

		foreach (array_keys($hosts) as $host) {
			stream_track_device_status($host, $receiver['provider_id']);
		}
	}

	$counts['accepted'] = cacti_sizeof($rows);

	if ($rejected) {
		return array(200, array('partialSuccess' => array(
			'rejectedDataPoints' => (string) $rejected,
			'errorMessage'       => 'Unsupported, invalid or disallowed metric points',
		)), $counts);
	}

	return array(200, new stdClass(), $counts);
}

/**
 * Save the outcome of one authenticated request. Only fixed keys and counts
 * are persisted. A malformed batch has no meaningful point counts.
 *
 * @param int   $id     The receiver id.
 * @param int   $status The HTTP status.
 * @param array $counts Point counts from the validated batch.
 *
 * @return void
 */
function stream_otlp_record(int $id, int $status, array $counts = array()): void {
	$summary = array('time' => time(), 'status' => $status);

	if ($status === 200) {
		foreach (array('accepted', 'host', 'unsupported', 'invalid', 'filtered') as $key) {
			$summary[$key] = (int) ($counts[$key] ?? 0);
		}
	}

	db_execute_prepared('UPDATE stream_receivers SET otlp_last_batch = ? WHERE id = ?', array(json_encode($summary), $id));
}
