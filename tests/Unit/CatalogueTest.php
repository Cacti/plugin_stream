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
 * Unit coverage for the data source catalogue in includes/catalogue.php.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/catalogue.php';
});

function stream_test_catalogue_document(): array {
	return array(
		'schema'       => 1,
		'provider'     => 'example',
		'name'         => 'Example',
		'generated_by' => 'curated',
		'transports'   => array('mqtt', 'https'),
		'formats'      => array('json'),
		'references'   => array('https://example.com'),
		'classes'      => array(
			array(
				'class'       => 'net',
				'category'    => 'Network',
				'description' => 'Interface counters',
				'index'       => 'interface',
				'fields'      => array(
					array('field' => 'bytes_recv', 'ds_name' => 'bytes_recv', 'type' => 'COUNTER', 'min' => 0, 'max' => null),
				),
			),
		),
	);
}

it('ships only catalogue documents that pass validation', function () {
	$providers = stream_catalogue_providers();

	foreach ($providers as $provider) {
		$document = stream_catalogue_load($provider);

		expect($document)->not->toBe(array())
			->and(stream_catalogue_validate($document, $provider))->toBe(array());
	}
});

it('accepts a valid document', function () {
	expect(stream_catalogue_validate(stream_test_catalogue_document(), 'example'))->toBe(array());
});

it('rejects data source names Cacti cannot store and unknown types', function () {
	$document = stream_test_catalogue_document();

	$document['classes'][0]['fields'][] = array('field' => 'too_long', 'ds_name' => 'a_data_source_name_of_20', 'type' => 'GAUGE');
	$document['classes'][0]['fields'][] = array('field' => 'bad_type', 'ds_name' => 'bad_type', 'type' => 'gauge');
	$document['classes'][0]['fields'][] = array('field' => 'dup', 'ds_name' => 'bytes_recv', 'type' => 'GAUGE');
	$document['classes'][0]['fields'][] = array('field' => 'dup_case', 'ds_name' => 'Bytes_Recv', 'type' => 'GAUGE');
	$document['classes'][0]['fields'][] = array('field' => 'energy', 'ds_name' => 'energy', 'type' => 'DERIVE', 'scale' => 0);

	expect(stream_catalogue_validate($document, 'example'))->toBe(array(
		"class 'net' field 'too_long' has an invalid ds_name",
		"class 'net' field 'bad_type' has an invalid type",
		"class 'net' field 'dup' ds_name 'bytes_recv' is duplicated",
		"class 'net' field 'dup_case' ds_name 'Bytes_Recv' is duplicated",
		"class 'net' field 'energy' scale must be a positive number",
	));
});

it('rejects a document stored under another provider name or with unknown categories', function () {
	$document = stream_test_catalogue_document();

	$document['classes'][0]['category'] = 'Toasters';

	expect(stream_catalogue_validate($document, 'other'))->toBe(array(
		"provider must be 'other'",
		"class 'net' has an unknown category",
	));
});

it('refuses provider names that are not plain identifiers', function () {
	expect(stream_catalogue_load('../INFO'))->toBe(array())
		->and(stream_catalogue_class('../INFO', 'cpu'))->toBe(array())
		->and(stream_catalogue_field('nonexistent', 'cpu', 'usage_idle'))->toBe(array());
});
