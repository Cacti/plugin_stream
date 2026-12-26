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
 * The Stream data source catalogue: one JSON document per provider in the
 * plugin's catalogue/ directory, described in catalogue/README.md.
 */

const STREAM_CATALOGUE_SCHEMA = 1;

const STREAM_CATALOGUE_TYPES = ['GAUGE', 'COUNTER', 'DERIVE', 'ABSOLUTE'];

const STREAM_CATALOGUE_TRANSPORTS = ['mqtt', 'amqp', 'https'];

const STREAM_CATALOGUE_CATEGORIES = [
	'System', 'CPU', 'Memory', 'Storage', 'Network', 'Processes', 'Sensors',
	'Power', 'Virtualization', 'Containers', 'Web Servers', 'Databases',
	'Messaging', 'Caching', 'Applications', 'Cloud', 'Network Devices',
	'Telemetry', 'IoT', 'StatsD', 'Monitoring', 'Security', 'Other',
];

/**
 * Returns the directory that holds the catalogue documents.
 *
 * @return string The absolute catalogue directory.
 */
function stream_catalogue_directory(): string {
	return dirname(__DIR__) . '/catalogue';
}

/**
 * Lists the providers that have a catalogue document.
 *
 * @return array The provider ids, sorted.
 */
function stream_catalogue_providers(): array {
	$providers = [];

	foreach (glob(stream_catalogue_directory() . '/*.json') ?: [] as $file) {
		$providers[] = basename($file, '.json');
	}

	sort($providers);

	return $providers;
}

/**
 * Loads and caches the catalogue document of a provider.
 *
 * @param string $provider The provider id, the document file name without .json.
 *
 * @return array The decoded document, or an empty array when the provider has
 *               no readable, valid JSON document.
 */
function stream_catalogue_load(string $provider): array {
	static $documents = [];

	if (!preg_match('/^[a-z0-9_]+$/', $provider)) {
		return [];
	}

	if (!array_key_exists($provider, $documents)) {
		$file  = stream_catalogue_directory() . '/' . $provider . '.json';
		$mtime = is_readable($file) ? (int) filemtime($file) : 0;

		// Web requests start empty, so keep decoded documents in APCu when it is available
		$key  = 'cacti_stream_catalogue_' . $provider . '_' . $mtime;
		$data = $mtime && function_exists('apcu_fetch') ? apcu_fetch($key) : false;

		if (!is_array($data)) {
			$json = $mtime ? file_get_contents($file) : false;
			$data = $json === false ? null : json_decode($json, true);

			if (is_array($data) && function_exists('apcu_store')) {
				apcu_store($key, $data, 86400);
			}
		}

		$documents[$provider] = is_array($data) ? $data : [];
	}

	return $documents[$provider];
}

/**
 * Finds a class in a provider's catalogue.
 *
 * @param string $provider The provider id.
 * @param string $class    The class name as it arrives.
 *
 * @return array The class entry, or an empty array when it is not catalogued.
 */
function stream_catalogue_class(string $provider, string $class): array {
	static $index = [];

	if (!isset($index[$provider])) {
		$index[$provider] = [];

		foreach (stream_catalogue_load($provider)['classes'] ?? [] as $entry) {
			if (isset($entry['class'])) {
				$index[$provider][$entry['class']] = $entry;
			}
		}
	}

	return $index[$provider][$class] ?? [];
}

/**
 * Finds a field in a provider's catalogue.
 *
 * @param string $provider The provider id.
 * @param string $class    The class name as it arrives.
 * @param string $field    The field name as it arrives.
 *
 * @return array The field entry, or an empty array when it is not catalogued.
 */
function stream_catalogue_field(string $provider, string $class, string $field): array {
	foreach (stream_catalogue_class($provider, $class)['fields'] ?? [] as $entry) {
		if (($entry['field'] ?? null) === $field) {
			return $entry;
		}
	}

	return [];
}

/**
 * Finds the field of a class that a Cacti data source name stores.
 *
 * @param string $provider The provider id.
 * @param string $class    The class name as it arrives.
 * @param string $ds_name  The data source name.
 *
 * @return array The field entry, or an empty array when no field has that name.
 */
function stream_catalogue_field_by_ds_name(string $provider, string $class, string $ds_name): array {
	foreach (stream_catalogue_class($provider, $class)['fields'] ?? [] as $entry) {
		if (($entry['ds_name'] ?? null) === $ds_name) {
			return $entry;
		}
	}

	return [];
}

/**
 * Checks a catalogue document against the format in catalogue/README.md.
 *
 * @param array  $document The decoded document.
 * @param string $provider The provider id the document is stored under.
 *
 * @return array The problems found, empty when the document is valid.
 */
function stream_catalogue_validate(array $document, string $provider): array {
	$errors = [];

	if (($document['schema'] ?? null) !== STREAM_CATALOGUE_SCHEMA) {
		$errors[] = 'schema must be ' . STREAM_CATALOGUE_SCHEMA;
	}

	if (($document['provider'] ?? null) !== $provider) {
		$errors[] = "provider must be '$provider'";
	}

	foreach (['name', 'generated_by'] as $key) {
		if (!is_string($document[$key] ?? null) || $document[$key] === '') {
			$errors[] = "$key must be a non empty string";
		}
	}

	foreach (['transports', 'formats', 'references', 'classes'] as $key) {
		if (!is_array($document[$key] ?? null) || !count($document[$key])) {
			$errors[] = "$key must be a non empty list";
		}
	}

	foreach ($document['transports'] ?? [] as $transport) {
		if (!in_array($transport, STREAM_CATALOGUE_TRANSPORTS, true)) {
			$errors[] = "unknown transport '$transport'";
		}
	}

	$classes = [];

	foreach ($document['classes'] ?? [] as $position => $class) {
		$name  = is_string($class['class'] ?? null) ? $class['class'] : '';
		$label = $name !== '' ? "class '$name'" : "class #$position";

		if ($name === '') {
			$errors[] = "$label has no class name";
		} elseif (isset($classes[$name])) {
			$errors[] = "$label is duplicated";
		}

		$classes[$name] = true;

		if (!in_array($class['category'] ?? null, STREAM_CATALOGUE_CATEGORIES, true)) {
			$errors[] = "$label has an unknown category";
		}

		if (!is_string($class['description'] ?? null) || $class['description'] === '') {
			$errors[] = "$label has no description";
		}

		if (!is_string($class['index'] ?? null)) {
			$errors[] = "$label index must be a string";
		}

		if (isset($class['field_prefix']) && (!is_array($class['field_prefix']) || !count($class['field_prefix']) || count(array_filter($class['field_prefix'], function ($tag) {
			return !is_string($tag) || $tag === '';
		})))) {
			$errors[] = "$label field_prefix must be a list of tag names";
		}

		if (isset($class['restart']) && count(array_filter(array('class', 'field', 'tag'), function ($key) use ($class) {
			return !is_string($class['restart'][$key] ?? null) || $class['restart'][$key] === '';
		}))) {
			$errors[] = "$label restart must name a class, a field and a tag";
		}

		if (isset($class['store_as']) && (!is_string($class['store_as']['class'] ?? null) || $class['store_as']['class'] === '' || !is_string($class['store_as']['field_prefix'] ?? null))) {
			$errors[] = "$label store_as must name a class and a field_prefix";
		}

		if (isset($class['filter']) && (!is_string($class['filter']['tag'] ?? null) || $class['filter']['tag'] === '' || !is_string($class['filter']['value'] ?? null))) {
			$errors[] = "$label filter must name a tag and a value";
		}

		if (!is_array($class['fields'] ?? null) || !count($class['fields'])) {
			$errors[] = "$label has no fields";

			continue;
		}

		$fields   = [];
		$ds_names = [];

		foreach ($class['fields'] as $field) {
			$fname  = is_string($field['field'] ?? null) ? $field['field'] : '';
			$flabel = "$label field '$fname'";

			if ($fname === '') {
				$errors[] = "$label has a field without a name";
			} elseif (isset($fields[$fname])) {
				$errors[] = "$flabel is duplicated";
			}

			$fields[$fname] = true;

			$ds_name = $field['ds_name'] ?? '';

			if (!is_string($ds_name) || !preg_match('/^[A-Za-z0-9_]{1,19}$/', $ds_name)) {
				$errors[] = "$flabel has an invalid ds_name";
			} elseif (isset($ds_names[strtolower($ds_name)])) {
				// Names that differ only in case are easy to confuse in the user interface
				$errors[] = "$flabel ds_name '$ds_name' is duplicated";
			} else {
				$ds_names[strtolower($ds_name)] = true;
			}

			if (!in_array($field['type'] ?? null, STREAM_CATALOGUE_TYPES, true)) {
				$errors[] = "$flabel has an invalid type";
			}

			foreach (['min', 'max'] as $bound) {
				if (array_key_exists($bound, $field) && $field[$bound] !== null && !is_int($field[$bound]) && !is_float($field[$bound])) {
					$errors[] = "$flabel $bound must be a number or null";
				}
			}

			if (array_key_exists('scale', $field) && ((!is_int($field['scale']) && !is_float($field['scale'])) || $field['scale'] <= 0)) {
				$errors[] = "$flabel scale must be a positive number";
			}

			if (isset($field['value_type']) && !in_array($field['value_type'], ['integer', 'float', 'boolean'], true)) {
				$errors[] = "$flabel has an invalid value_type";
			}
		}
	}

	return $errors;
}
