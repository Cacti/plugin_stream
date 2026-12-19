<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Validates all Device Templates under templates/ and Stream Data Queries
 * under resource/stream_queries/.  Checks XML well-formedness, 32-char hash
 * integrity, cross-template hash consistency, <xml_path> resolution,
 * Data Query output field matches, and Data Source metadata.  Non-zero exit
 * on any failure.
 */

$root       = dirname(__DIR__, 2);
$templates  = glob($root . '/templates/cacti_host_template_*.xml') ?: array();
$queryFiles = glob($root . '/resource/stream_queries/*.xml') ?: array();
$errors     = array();
$hashDefs   = array();

sort($templates);
sort($queryFiles);

if (empty($templates)) {
	fwrite(STDERR, "No host templates found in templates/\n");
	exit(1);
}

$queryOutputFields = array();

foreach ($queryFiles as $qfile) {
	$qname = basename($qfile);
	$prev  = libxml_use_internal_errors(true);
	$qxml  = simplexml_load_file($qfile);
	$errs  = libxml_get_errors();
	libxml_clear_errors();
	libxml_use_internal_errors($prev);

	if ($qxml === false) {
		$errors[] = sprintf('%s: invalid XML (%s)', $qname, isset($errs[0]) ? trim($errs[0]->message) : 'parse error');
		continue;
	}

	if ($qxml->getName() !== 'interface') {
		$errors[] = sprintf('%s: root element must be <interface>, got <%s>', $qname, $qxml->getName());
	}

	if (!isset($qxml->name) || trim((string) $qxml->name) === '') {
		$errors[] = sprintf('%s: missing <name>', $qname);
	}

	if (!isset($qxml->fields) || count($qxml->fields->children()) === 0) {
		$errors[] = sprintf('%s: missing or empty <fields>', $qname);
		continue;
	}

	$inputs  = 0;
	$outputs = array();

	foreach ($qxml->fields->children() as $fname => $fnode) {
		$dir = (string) ($fnode->direction ?? '');
		if ($dir === 'input') {
			$inputs++;
		} elseif ($dir === 'output') {
			$outputs[$fname] = true;
		} else {
			$errors[] = sprintf('%s: field %s has invalid direction %s', $qname, $fname, $dir);
		}
	}

	if ($inputs === 0 || empty($outputs)) {
		$errors[] = sprintf('%s: must define at least one input and one output field', $qname);
	}

	$queryOutputFields[$qname] = $outputs;
}

foreach ($templates as $tfile) {
	$tname = basename($tfile);
	$prev  = libxml_use_internal_errors(true);
	$xml   = simplexml_load_file($tfile);
	$errs  = libxml_get_errors();
	libxml_clear_errors();
	libxml_use_internal_errors($prev);

	if ($xml === false) {
		$errors[] = sprintf('%s: invalid XML (%s)', $tname, isset($errs[0]) ? trim($errs[0]->message) : 'parse error');
		continue;
	}

	$defined32 = array();

	foreach ($xml->children() as $tag => $node) {
		$xmlStr = $node->asXML();
		if (isset($hashDefs[$tag]) && $hashDefs[$tag]['xml'] !== $xmlStr) {
			$errors[] = sprintf('%s: hash %s differs from %s', $tname, $tag, $hashDefs[$tag]['file']);
		} else {
			$hashDefs[$tag] = array('file' => $tname, 'xml' => $xmlStr);
		}
	}

	$collectHashes = function (SimpleXMLElement $el) use (&$collectHashes, &$defined32): void {
		$name = $el->getName();
		if (strpos($name, 'hash_') === 0 && strlen($name) === 43) {
			$defined32[substr($name, 11)] = true;
		}
		foreach ($el->children() as $child) {
			$collectHashes($child);
		}
	};
	$collectHashes($xml);

	$checkRefs = function (SimpleXMLElement $el) use (&$checkRefs, &$defined32, &$errors, $tname): void {
		$text = trim((string) $el);
		if ($text !== '' && strpos($text, 'hash_') !== false) {
			foreach (explode('|', $text) as $part) {
				$part = trim($part);
				if (strpos($part, 'hash_') === 0 && strlen($part) === 43 && !isset($defined32[substr($part, 11)])) {
					$errors[] = sprintf('%s: dangling hash reference %s in <%s>', $tname, $part, $el->getName());
				}
			}
		}
		foreach ($el->children() as $child) {
			$checkRefs($child);
		}
	};
	$checkRefs($xml);

	foreach ($xml->children() as $tag => $node) {
		if (strpos($tag, 'hash_01') === 0) {
			$dname = (string) ($node->name ?? $tag);
			$step  = (string) ($node->ds->rrd_step ?? '');
			if ($step !== '60' && $step !== '300') {
				$errors[] = sprintf('%s (%s): unexpected ds/rrd_step=%s', $tname, $dname, $step);
			}

			if (isset($node->items)) {
				foreach ($node->items->children() as $item) {
					$dsName = (string) ($item->data_source_name ?? '');
					$hb     = (int) ($item->rrd_heartbeat ?? 0);
					$dst    = (string) ($item->data_source_type_id ?? '');

					if ($dsName === '' || strlen($dsName) > 19) {
						$errors[] = sprintf('%s (%s): invalid data_source_name=%s', $tname, $dname, $dsName);
					}
					if ($hb <= 0) {
						$errors[] = sprintf('%s (%s/%s): invalid rrd_heartbeat=%d', $tname, $dname, $dsName, $hb);
					}
					if (!in_array($dst, array('1', '2', '3', '4'), true)) {
						$errors[] = sprintf('%s (%s/%s): invalid data_source_type_id=%s', $tname, $dname, $dsName, $dst);
					}
				}
			}
		}

		if (strpos($tag, 'hash_04') === 0) {
			$qpath = str_replace('<path_cacti>/', '', (string) ($node->xml_path ?? ''));
			$qbase = basename($qpath);

			if ($qpath === '' || !is_file($root . '/' . $qpath)) {
				$errors[] = sprintf('%s (%s): missing xml_path %s', $tname, $tag, $qpath);
				continue;
			}

			if (isset($node->graph_templates) && isset($queryOutputFields[$qbase])) {
				foreach ($node->graph_templates->children() as $gtTag => $gtNode) {
					if (isset($gtNode->datasources)) {
						foreach ($gtNode->datasources->children() as $dsNode) {
							$field = (string) ($dsNode->snmp_field_name ?? '');
							if ($field !== '' && !isset($queryOutputFields[$qbase][$field])) {
								$errors[] = sprintf('%s (%s -> %s): field %s is not an output field in %s', $tname, $tag, $gtTag, $field, $qbase);
							}
						}
					}
				}
			}
		}
	}
}

if (!empty($errors)) {
	foreach ($errors as $err) {
		fwrite(STDERR, $err . "\n");
	}
	exit(1);
}

printf("Templates OK (%d host templates, %d stream queries)\n", count($templates), count($queryFiles));
