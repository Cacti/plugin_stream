#!/usr/bin/env python3
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# |                                                                         |
# | This program is distributed in the hope that it will be useful,         |
# | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
# | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
# | GNU General Public License for more details.                            |
# +-------------------------------------------------------------------------+
"""Build the Stream Device Templates and their Stream data query resources.

Writes, from the specification in this file and the catalogue documents:

  resource/stream_queries/<provider>_<query>.xml             Stream data queries
                                                             (drafts, see the README)
  BUILD_DIR/stream_device_templates.import.xml               Cacti template XML

build_templates.sh imports the template XML into a scratch Cacti 1.2.32
database and exports each Device Template again, so the shipped
templates/cacti_host_template_<name>.xml files are genuine Cacti 1.2.32 export
output, one per Device Template with its dependencies.
Every object's hash is derived from a stable key, so rebuilding never changes
a hash and an updated package imports over the previous one.  Graph item
hashes are first taken from the shipped templates/*.xml, matched by what the
item draws, so inserting an item does not renumber the items after it, and the
build fails when a hash the shipped templates use would be lost.

Usage: build_templates.py [--allow-removed] BUILD_DIR

--allow-removed  Build although hashes of the shipped templates are missing,
                 for objects that were deliberately removed.
"""

import hashlib
import glob
import json
import os
import re
import sys
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

PLUGIN_DIR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
QUERY_DIR  = os.path.join(PLUGIN_DIR, 'resource', 'stream_queries')
SHIPPED    = os.path.join(PLUGIN_DIR, 'templates', 'cacti_host_template_*.xml')
# The query files are drafted in the plugin and will move to Cacti's resource directory, where
# the Device Templates already look for them
QUERY_PATH = '<path_cacti>/resource/stream_queries/'

VERSION = '0103'   # The template hash version of Cacti 1.2.30 to 1.2.32

TYPE_CODES = {
	'graph_template': '00', 'data_template': '01', 'host_template': '02', 'data_input_method': '03',
	'data_query': '04', 'cdef': '05', 'gprint_preset': '06', 'data_input_field': '07',
	'data_template_item': '08', 'graph_template_input': '09', 'graph_template_item': '10',
	'data_query_graph': '11', 'data_query_sv_graph': '12', 'data_query_sv_data_source': '13',
	'cdef_item': '14', 'data_source_profile': '20',
}

# Objects that Cacti or the Stream plugin already define, referenced by their hashes
PROFILE_1MIN    = '66d35da8f75c912ede3dbe901fedcae0'   # 1 Minute Collection
GPRINT_NORMAL   = 'e9c43831e54eca8069317a2ce8c6f751'   # Normal
GPRINT_EXACT    = '19414480d6897c8731c7dc6c5310653e'   # Exact Numbers
GPRINT_LOAD     = '304a778405392f878a6db435afffc1e9'   # Load Average
CDEF_BITS       = '73f95f8b77b5508157d64047342c421e'   # Turn Bytes into Bits
STREAM_DATA     = '7ed649bfa9cd627d7482b7700e88db53'   # Stream Data
STREAM_QUERY    = '8489967af7ec4addacc6a67ca4e36c16'   # Stream Data (Indexed)
FIELD_VALUE     = 'c18bed538761eb9dbdd79031830ef3a7'
FIELD_CLASS     = '1d85beeb34e5329ca28ce150666e72ad'
FIELD_FIELD     = '3f68a0a7f0fcf03da414b4fb036ee4c5'
FIELD_PROVIDER  = '01a0c1355832025db582d4d096bbd4e0'   # md5('plugin_stream:data_input_field:stream_data:provider')
FIELD_IDX_TYPE  = '61e7ba6365438e97220f02756a227a4a'
FIELD_IDX_VALUE = '58300df7bedfb0360a3b1d716ba744b3'
FIELD_OUT_TYPE  = '3db8579028a6890a60a3d0622d319b6f'

DS_TYPES = {'GAUGE': 1, 'COUNTER': 2, 'DERIVE': 3, 'ABSOLUTE': 4}

# Named colors from Cacti's colors table, chosen so neighbouring series contrast
C = {
	'blue':    '3090C7',   # Blue Ivy
	'green':   '89C35C',   # Green Peas
	'yellow':  'E9AB17',   # Bee Yellow
	'orange':  'F88158',   # Basket Ball Orange
	'red':     'C24641',   # Cherry Red
	'purple':  '9172EC',   # Crocus Purple
	'teal':    '77BFC7',   # Blue Hosta
	'gray':    'B6B6B4',   # Gray Cloud
	'slate':   '2B3856',   # Dark Slate Blue
	'dorange': 'F88017',   # Dark Orange
	'in':      '4CC417',   # Green Apple
	'out':     '1F45FC',   # Blue Orchid
	'pink':    'E56E94',   # Blush Red
}

AREA, STACK, LINE1, LINE2, GPRINT = 7, 8, 4, 5, 9
CF_AVERAGE, CF_MAX, CF_LAST = 1, 3, 4


def h(kind, key):
	"""A stable 32 character hash for an object."""
	return hashlib.md5(('plugin_stream:%s:%s' % (kind, key)).encode()).hexdigest()


def ref(kind, hash32):
	return 'hash_%s%s%s' % (TYPE_CODES[kind], VERSION, hash32)


HASH_RE = re.compile(r'hash_([0-9]{2})[0-9]{4}([0-9a-f]{32})')


def shipped_graph_items():
	"""The item hashes of the shipped Graph Templates: graph template hash =>
	(task item hash, graph type, consolidation function, occurrence) => item hash."""
	items = {}

	for file in sorted(glob.glob(SHIPPED)):
		for gt in ET.parse(file).getroot():
			match = HASH_RE.fullmatch(gt.tag)

			if not match or match.group(1) != TYPE_CODES['graph_template'] or gt.find('items') is None:
				continue

			kept = items.setdefault(match.group(2), {})
			seen = {}

			for item in sorted(gt.find('items'), key=lambda i: int(i.findtext('sequence') or 0)):
				task     = HASH_RE.fullmatch(item.findtext('task_item_id') or '')
				identity = (task.group(2) if task else '', item.findtext('graph_type_id'), item.findtext('consolidation_function_id'))
				seen[identity] = seen.get(identity, 0) + 1
				kept.setdefault(identity + (seen[identity],), HASH_RE.fullmatch(item.tag).group(2))

	return items


SHIPPED_ITEMS = shipped_graph_items()


def shipped_hashes(body):
	"""Every object definition of the shipped templates that the build must
	emit again, and the definitions the build emits.  Only definitions count:
	a hash a removed object is still referred to by would hide its loss.
	Cacti's own objects, such as Turn Bytes into Bits, are only referred to,
	so they are left out by name."""
	core    = {(TYPE_CODES['cdef'], CDEF_BITS), (TYPE_CODES['data_source_profile'], PROFILE_1MIN)}
	core   |= {(TYPE_CODES['gprint_preset'], g) for g in (GPRINT_NORMAL, GPRINT_EXACT, GPRINT_LOAD)}
	defined = set(re.findall(r'<hash_([0-9]{2})[0-9]{4}([0-9a-f]{32})>', body))
	hashes  = set()

	for file in glob.glob(SHIPPED):
		for obj in ET.parse(file).getroot():
			own = HASH_RE.fullmatch(obj.tag)

			if not own or own.groups() in core:
				continue

			for element in obj.iter():
				match = HASH_RE.fullmatch(element.tag)

				if match:
					hashes.add(match.groups())

	return hashes, defined


def load_catalogue(provider):
	with open(os.path.join(PLUGIN_DIR, 'catalogue', provider + '.json')) as fh:
		doc = json.load(fh)

	return {c['class']: c for c in doc['classes']}


CATALOGUES = {p: load_catalogue(p) for p in ('telegraf', 'collectd', 'otlp', 'statsd', 'telegraf_statsd', 'tasmota', 'shelly', 'zigbee2mqtt', 'esphome', 'sparkplug', 'cisco_mdt', 'openconfig_gnmi')}


def cat_field(provider, cls, field):
	for f in CATALOGUES[provider][cls]['fields']:
		if f['field'] == field:
			return f

	raise KeyError('%s %s %s is not catalogued' % (provider, cls, field))


def spec_field(dev, dt, field):
	"""A field of a data template: defined by the specification for metrics
	named by their users, otherwise catalogued."""
	if field in dt.get('ds', {}):
		return dt['ds'][field]

	return cat_field(dev['provider'], dt.get('catalogue_class', dt['class']), field)


def field_key(name):
	"""Data query field names are XML element names, and Cacti keeps 50
	characters of them (snmp_field_name), so a longer one ends in a hash."""
	key = ''.join(c if c.isalnum() or c == '_' else '_' for c in name)
	key = key if key[0].isalpha() else 'f' + key

	if len(key) > 50:
		key = key[:41] + '_' + hashlib.md5(key.encode()).hexdigest()[:8]

	return key


# --------------------------------------------------------------------------
# Specification
#
# A device template lists its data templates ('data', one instance per Device)
# and its Stream data queries ('queries', one instance per index).  Each names
# the catalogued class and fields it stores and the graphs drawn from them.
# Graph items are (kind, field, color, label[, cdef]); every item gets a
# Current, Average and Maximum legend.  'include' names Device Templates whose
# data templates and queries a Device Template also carries, by reference; an
# included template cannot include others.
# --------------------------------------------------------------------------

def area(field, color, label, cdef=None):
	return ('AREA', field, color, label, cdef)


def stack(field, color, label, cdef=None):
	return ('STACK', field, color, label, cdef)


def line1(field, color, label, cdef=None):
	return ('LINE1', field, color, label, cdef)


def line2(field, color, label, cdef=None):
	return ('LINE2', field, color, label, cdef)


CDEF_MS_PERCENT = 'ms_percent'   # milliseconds busy per second as a percent
CDEF_WH_WATTS   = 'wh_watts'     # watt hours per second as watts
CDEF_MWH_WATTS  = 'mwh_watts'    # milliwatt hours per second as watts
CDEF_WMIN_WATTS = 'wmin_watts'   # watt minutes per second as watts
CDEF_HUNDREDTHS = 'hundredths'   # IOS XR optics report hundredths of dBm, degrees, volts and mA
CDEF_THOUSANDTHS = 'thousandths' # milliseconds per second, as a scaled seconds counter arrives, to seconds per second
CDEF_DAYS       = 'days'         # seconds to days
CDEF_PERCENT    = 'percent'      # a 0 or 1 status as 0 or 100, beside percentages

# Stream CDEFs: name and items (type, value); type 4 is a special data source, 6 a number, 2 an operator (3 *, 4 /)
CDEFS = {
	CDEF_MS_PERCENT: ('Stream - Milliseconds per Second to Percent', [(4, 'CURRENT_DATA_SOURCE'), (6, '10'), (2, '4')]),
	CDEF_WH_WATTS:   ('Stream - Watt Hours per Second to Watts', [(4, 'CURRENT_DATA_SOURCE'), (6, '3600'), (2, '3')]),
	CDEF_MWH_WATTS:  ('Stream - Milliwatt Hours per Second to Watts', [(4, 'CURRENT_DATA_SOURCE'), (6, '3.6'), (2, '3')]),
	CDEF_WMIN_WATTS: ('Stream - Watt Minutes per Second to Watts', [(4, 'CURRENT_DATA_SOURCE'), (6, '60'), (2, '3')]),
	CDEF_HUNDREDTHS: ('Stream - Hundredths to Units', [(4, 'CURRENT_DATA_SOURCE'), (6, '100'), (2, '4')]),
	CDEF_THOUSANDTHS: ('Stream - Thousandths to Units', [(4, 'CURRENT_DATA_SOURCE'), (6, '1000'), (2, '4')]),
	CDEF_DAYS:       ('Stream - Seconds to Days', [(4, 'CURRENT_DATA_SOURCE'), (6, '86400'), (2, '4')]),
	CDEF_PERCENT:    ('Stream - Units to Percent', [(4, 'CURRENT_DATA_SOURCE'), (6, '100'), (2, '3')]),
}

# The plugin's GPRINT presets; Cacti's Normal, Exact Numbers and Load Average are referenced by hash
GPRINT_PERCENT  = 'percent'
GPRINT_DECIMALS = 'decimals'

GPRINTS = {
	GPRINT_PERCENT:  ('Stream - Percent', '%8.2lf %%'),
	GPRINT_DECIMALS: ('Stream - Two Decimals', '%8.2lf'),
}

# The legend format of each vertical label.  Counts are whole numbers, readings in
# units such as degrees or volts keep two decimals without an SI prefix, and rates,
# bytes and bits keep Normal's SI prefix.
GPRINT_LABELS = {
	GPRINT_PERCENT: ('percent', 'percent busy', 'percent of one CPU', 'percent (normalized)'),
	GPRINT_EXACT: (
		'CPUs', 'LQI', 'MHz', 'available', 'blocks', 'clients', 'closed', 'connections', 'count', 'entries', 'files',
		'handles', 'hours', 'inodes', 'keys', 'lost since start', 'microseconds', 'minutes', 'nodes', 'occupied', 'open',
		'operations', 'pages', 'power cycles', 'ppb', 'ppm', 'prefixes', 'processes', 'raw value', 'replicas', 'requests',
		'rows', 'rpm', 'sectors', 'seconds', 'slots', 'state', 'statements', 'status', 'tables', 'threads',
		'undo log entries', 'unique items', 'users', 'waits', 'write sets',
	),
	GPRINT_DECIMALS: (
		'amps', 'dBm', 'days', 'degrees', 'degrees Celsius', 'hPa', 'kWh', 'lux', 'mA', 'milliseconds', 'power factor',
		'reading', 'ug/m3', 'volts', 'watts',
	),
	GPRINT_LOAD: ('load', 'processes in the run queue'),
	GPRINT_NORMAL: ('bits', 'bytes', 'fraction of time paused', 'kbit/s', 'kilobytes', 'megabytes', 'value', '|query_unit|'),
}

GPRINT_BY_LABEL = {label: preset for preset, labels in GPRINT_LABELS.items() for label in labels}


def item_gprint(graph, field, dstype, cdef):
	"""The GPRINT preset of a graph item's legend: the graph's preset for the
	field, else its own gprint, else the one its vertical label calls for,
	such as decimals for a fractional period of seconds in a graph of counts.
	A rate in a graph of counts, such as threads created per second beside
	cached threads, keeps Normal so a fraction of one per second is not
	rounded away."""
	if field in graph.get('gprint_fields', {}):
		return graph['gprint_fields'][field]

	if cdef in (CDEF_MS_PERCENT, CDEF_PERCENT):
		return GPRINT_PERCENT

	label = graph['label']

	if 'gprint' in graph:
		preset = graph['gprint']
	elif label.endswith('per second'):
		preset = GPRINT_NORMAL
	elif label in GPRINT_BY_LABEL:
		preset = GPRINT_BY_LABEL[label]
	else:
		raise ValueError('%s: no GPRINT preset for the vertical label %r; add it to GPRINT_LABELS' % (graph['name'], label))

	if preset == GPRINT_EXACT and dstype in ('COUNTER', 'DERIVE', 'ABSOLUTE'):
		return GPRINT_NORMAL

	return preset


def gprint_ref(preset):
	return ref('gprint_preset', h('gprint_preset', preset) if preset in GPRINTS else preset)

# A single value for metrics that their users name: ESPHome sensors and Sparkplug B metrics
DS_VALUE_GAUGE  = {'value': {'field': 'value', 'ds_name': 'value', 'type': 'GAUGE', 'min': None, 'max': None, 'description': 'Value'}}
DS_VALUE_DERIVE = {'value': {'field': 'value', 'ds_name': 'value', 'type': 'DERIVE', 'min': 0, 'max': None, 'description': 'Value'}}
UNIT_INPUTS     = [('unit', 'Unit', 'tag:unit')]

# Tasmota sensor objects by what they measure; several sensors of a kind arrive as DS18B20-1, SHT3X-0x44
TASMOTA_TEMPERATURE = '^(DS18B20|DS18S20|BME280|BMP280|BME680|AM2301|DHT11|DHT22|SHT3X|SHT4X|SI7021|HTU21|SCD30|SCD40|ESP32)(-.+)?$'
TASMOTA_HUMIDITY    = '^(BME280|BME680|AM2301|DHT11|DHT22|SHT3X|SHT4X|SI7021|HTU21|SCD30|SCD40)(-.+)?$'

# Telegraf's smart input (smartctl, with nvme-cli for the NVMe health log) sends a
# smart_device row per drive.  Its values are the drive's own totals and states, kept as
# GAUGE so a threshold can fire on any media error, reallocated sector or a health check
# that fails.  Every drive gets the health, temperature and power on graphs; NVMe drives
# their health log, SATA drives their error attributes and SSDs their normalized life left,
# each only where the drive reports such a value.
def smart_query(key, name, fields, graphs, requires):
	return {'key': key, 'name': name, 'class': 'smart_device', 'index': 'device', 'index_title': 'Drive', 'fields': fields,
		'graphs': graphs, 'requires': requires, 'inputs': SMART_INPUTS}


# The drive's identity, for the Create Graphs page, graph titles and thold (|query_model|, |query_serial_no|)
SMART_INPUTS = [('model', 'Model', 'tag:model'), ('serial_no', 'Serial Number', 'tag:serial_no'), ('wwn', 'World Wide Name', 'tag:wwn'),
	('capacity', 'Capacity (bytes)', 'tag:capacity')]


SMART_SATA_ERRORS = ['reallocated_sectors_count', 'pending_sector_count', 'uncorrectable_sector_count', 'realloc_event_count',
	'udma_crc_errors', 'command_timeout', 'end_to_end_error', 'uncorrectable_errors']
SMART_SSD_LIFE    = ['percent_lifetime_remain', 'wear_leveling_count', 'media_wearout_indicator']
SMART_RAW_RATES   = ['read_error_rate', 'seek_error_rate', 'soft_read_error_rate', 'spin_retry_count']

SMART_QUERIES = [
	smart_query('smart_health', 'SMART Drive Health', ['health_ok', 'exit_status', 'temp_c', 'power_on_hours', 'power_cycle_count'], [
		{'key': 'smart_health', 'name': 'SMART Drive Health', 'gclass': 'disk', 'label': 'status', 'items': [
			area('health_ok', C['green'], 'Health Check Passed (1)'), line2('exit_status', C['red'], 'smartctl Exit Status')]},
		{'key': 'smart_temperature', 'name': 'SMART Drive Temperature', 'gclass': 'disk', 'label': 'degrees Celsius', 'autoscale': 1, 'items': [
			line2('temp_c', C['red'], 'Temperature')]},
		{'key': 'smart_power_on', 'name': 'SMART Power On Hours', 'gclass': 'disk', 'label': 'hours', 'items': [
			area('power_on_hours', C['blue'], 'Power On Hours')]},
		{'key': 'smart_power_cycles', 'name': 'SMART Power Cycles', 'gclass': 'disk', 'label': 'power cycles', 'items': [
			area('power_cycle_count', C['teal'], 'Power Cycles')]}],
		'health_ok'),
	smart_query('smart_nvme', 'SMART NVMe Health Log', ['percentage_used', 'available_spare', 'available_spare_threshold', 'health_ok',
		'media_errors', 'error_log_entries', 'critical_warning', 'unsafe_shutdowns', 'warning_temperature_time', 'critical_temperature_time'], [
		{'key': 'smart_nvme_wear', 'name': 'SMART NVMe Health and Wear', 'gclass': 'disk', 'label': 'percent', 'upper': 100, 'items': [
			area('percentage_used', C['dorange'], 'Endurance Used'), line2('available_spare', C['green'], 'Available Spare'),
			line1('available_spare_threshold', C['red'], 'Available Spare Threshold'),
			line2('health_ok', C['blue'], 'Health Check Passed (100)', CDEF_PERCENT)]},
		{'key': 'smart_nvme_errors', 'name': 'SMART NVMe Errors and Warnings', 'gclass': 'disk', 'label': 'count', 'items': [
			line2('media_errors', C['red'], 'Media and Data Integrity Errors'), line2('error_log_entries', C['dorange'], 'Error Log Entries'),
			line2('critical_warning', C['purple'], 'Critical Warning Bits'), line1('unsafe_shutdowns', C['slate'], 'Unsafe Shutdowns')]},
		{'key': 'smart_nvme_temp_time', 'name': 'SMART NVMe Time Over Temperature', 'gclass': 'disk', 'label': 'minutes', 'items': [
			area('warning_temperature_time', C['yellow'], 'Above Warning'), line2('critical_temperature_time', C['red'], 'Above Critical')]}],
		'percentage_used'),
	smart_query('smart_sata', 'SMART SATA Drive Errors', SMART_SATA_ERRORS, [
		{'key': 'smart_sata_sectors', 'name': 'SMART Sector Health', 'gclass': 'disk', 'label': 'sectors', 'items': [
			line2('reallocated_sectors_count', C['red'], 'Reallocated'), line2('pending_sector_count', C['dorange'], 'Pending'),
			line2('uncorrectable_sector_count', C['purple'], 'Offline Uncorrectable'), line1('realloc_event_count', C['slate'], 'Reallocation Events')]},
		{'key': 'smart_sata_errors', 'name': 'SMART Interface and Command Errors', 'gclass': 'disk', 'label': 'count', 'items': [
			line2('udma_crc_errors', C['red'], 'Interface CRC Errors'), line2('uncorrectable_errors', C['purple'], 'Reported Uncorrectable'),
			line2('command_timeout', C['dorange'], 'Command Timeouts'), line1('end_to_end_error', C['slate'], 'End to End Errors')]}],
		'|'.join(SMART_SATA_ERRORS)),
	# Drives with few attributes, such as some low cost SSDs, report only a raw error rate
	smart_query('smart_rates', 'SMART Raw Error Rates', SMART_RAW_RATES, [
		{'key': 'smart_rates', 'name': 'SMART Raw Error Rates', 'gclass': 'disk', 'label': 'raw value', 'items': [
			line2('read_error_rate', C['red'], 'Read Error Rate'), line2('seek_error_rate', C['dorange'], 'Seek Error Rate'),
			line1('soft_read_error_rate', C['purple'], 'Soft Read Error Rate'), line1('spin_retry_count', C['slate'], 'Spin Retries')]}],
		'|'.join(SMART_RAW_RATES)),
	smart_query('smart_ssd', 'SMART SSD Life', SMART_SSD_LIFE, [
		{'key': 'smart_ssd_life', 'name': 'SMART SSD Life Remaining', 'gclass': 'disk', 'label': 'percent (normalized)', 'upper': 100, 'items': [
			line2('percent_lifetime_remain', C['green'], 'Percent Lifetime Remaining'), line2('wear_leveling_count', C['blue'], 'Wear Leveling Count'),
			line2('media_wearout_indicator', C['dorange'], 'Media Wearout Indicator')]}],
		'|'.join(SMART_SSD_LIFE)),
]


DEVICES = [
	{
		'key': 'telegraf_linux', 'name': 'Telegraf Linux Host', 'class': 'linux', 'provider': 'telegraf', 'prefix': 'Telegraf',
		'apps': True,
		'data': [
			{'key': 'mem', 'name': 'Memory', 'class': 'mem', 'fields': ['used', 'buffered', 'cached', 'free', 'total', 'available'],
				'graphs': [{'key': 'mem', 'name': 'Memory Usage', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['blue'], 'Used'), stack('buffered', C['yellow'], 'Buffers'), stack('cached', C['green'], 'Cached'),
					stack('free', C['gray'], 'Free'), line1('total', C['slate'], 'Total')]}]},
			{'key': 'swap', 'name': 'Swap', 'class': 'swap', 'fields': ['used', 'free', 'total'],
				'graphs': [{'key': 'swap', 'name': 'Swap Usage', 'gclass': 'swap', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['red'], 'Used'), stack('free', C['gray'], 'Free'), line1('total', C['slate'], 'Total')]}]},
			{'key': 'system', 'name': 'System', 'class': 'system', 'fields': ['load1', 'load5', 'load15', 'n_cpus', 'n_users', 'uptime'],
				'graphs': [
					{'key': 'load', 'name': 'Load Average', 'gclass': 'system', 'label': 'processes in the run queue', 'items': [
						area('load1', C['yellow'], '1 Minute'), line2('load5', C['dorange'], '5 Minute'), line2('load15', C['red'], '15 Minute'),
						line1('n_cpus', C['slate'], 'CPUs')]},
					{'key': 'users', 'name': 'Logged in Users', 'gclass': 'system', 'label': 'users', 'items': [
						area('n_users', C['blue'], 'Users')]}]},
			{'key': 'processes', 'name': 'Processes', 'class': 'processes', 'fields': ['running', 'sleeping', 'blocked', 'zombies', 'stopped', 'total', 'total_threads'],
				'graphs': [{'key': 'processes', 'name': 'Processes', 'gclass': 'process', 'label': 'processes', 'items': [
					area('running', C['green'], 'Running'), stack('sleeping', C['blue'], 'Sleeping'), stack('blocked', C['dorange'], 'Blocked'),
					stack('zombies', C['red'], 'Zombies'), stack('stopped', C['purple'], 'Stopped'), line1('total', C['slate'], 'Total')]}]},
			{'key': 'kernel', 'name': 'Kernel', 'class': 'kernel', 'fields': ['context_switches', 'interrupts', 'processes_forked'],
				'graphs': [
					{'key': 'kernel', 'name': 'Context Switches and Interrupts', 'gclass': 'kernel', 'label': 'per second', 'items': [
						area('context_switches', C['blue'], 'Context Switches'), line2('interrupts', C['dorange'], 'Interrupts')]},
					{'key': 'forks', 'name': 'Process Forks', 'gclass': 'kernel', 'label': 'forks per second', 'items': [
						area('processes_forked', C['green'], 'Forks')]}]},
			{'key': 'netstat', 'name': 'TCP Connections', 'class': 'netstat',
				'fields': ['tcp_established', 'tcp_time_wait', 'tcp_close_wait', 'tcp_syn_sent', 'tcp_syn_recv', 'tcp_listen', 'udp_socket'],
				'graphs': [{'key': 'netstat', 'name': 'TCP Connections', 'gclass': 'net', 'label': 'connections', 'items': [
					area('tcp_established', C['green'], 'Established'), stack('tcp_time_wait', C['yellow'], 'Time Wait'),
					stack('tcp_close_wait', C['dorange'], 'Close Wait'), stack('tcp_syn_sent', C['purple'], 'SYN Sent'),
					stack('tcp_syn_recv', C['red'], 'SYN Received'), line1('tcp_listen', C['blue'], 'Listening'),
					line1('udp_socket', C['slate'], 'UDP Sockets')]}]},
			# Data templates of their own beside Memory and System, so the data sources made from those keep their RRD files
			{'key': 'mem_detail', 'name': 'Memory Detail', 'class': 'mem',
				'fields': ['committed_as', 'commit_limit', 'active', 'inactive', 'dirty', 'write_back', 'mapped', 'shared', 'page_tables',
					'swap_cached', 'sreclaimable', 'sunreclaim'],
				'graphs': [
					{'key': 'mem_commit', 'name': 'Memory Commit', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
						area('committed_as', C['blue'], 'Committed'), line2('commit_limit', C['red'], 'Commit Limit')]},
					{'key': 'mem_detail', 'name': 'Memory Detail', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
						line2('active', C['blue'], 'Active'), line2('inactive', C['teal'], 'Inactive'), line1('mapped', C['green'], 'Mapped'),
						line1('shared', C['purple'], 'Shared'), line1('page_tables', C['slate'], 'Page Tables'), line1('swap_cached', C['pink'], 'Swap Cached'),
						line1('dirty', C['dorange'], 'Dirty'), line1('write_back', C['red'], 'Writeback')]},
					{'key': 'mem_slab', 'name': 'Kernel Slab Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
						area('sreclaimable', C['green'], 'Reclaimable'), stack('sunreclaim', C['dorange'], 'Unreclaimable')]}]},
			{'key': 'system_detail', 'name': 'System Detail', 'class': 'system', 'fields': ['uptime', 'n_cpus', 'n_physical_cpus'],
				'graphs': [
					{'key': 'uptime', 'name': 'Uptime', 'gclass': 'system', 'label': 'days', 'items': [
						area('uptime', C['teal'], 'Uptime', CDEF_DAYS)]},
					{'key': 'cpu_count', 'name': 'CPU Count', 'gclass': 'system', 'label': 'CPUs', 'items': [
						area('n_cpus', C['blue'], 'Logical CPUs'), line2('n_physical_cpus', C['dorange'], 'Physical Cores')]}]},
			# file-max is not graphed: Linux reports it as 2^63-1 unless it is limited
			{'key': 'sysctl_fs', 'name': 'File System Handles', 'class': 'linux_sysctl_fs',
				'fields': ['file-nr', 'aio-nr', 'aio-max-nr', 'inode-nr', 'inode-free-nr', 'dentry-nr', 'dentry-unused-nr'],
				'graphs': [
					{'key': 'file_handles', 'name': 'Open File Handles', 'gclass': 'system', 'label': 'handles', 'items': [
						area('file-nr', C['blue'], 'Allocated')]},
					{'key': 'aio_requests', 'name': 'Asynchronous I/O Requests', 'gclass': 'system', 'label': 'requests', 'items': [
						area('aio-nr', C['green'], 'In Use'), line2('aio-max-nr', C['red'], 'Limit (aio-max-nr)')]},
					{'key': 'vfs_cache', 'name': 'Kernel Inode and Dentry Cache', 'gclass': 'system', 'label': 'entries', 'items': [
						line2('inode-nr', C['blue'], 'Inodes'), line1('inode-free-nr', C['teal'], 'Free Inodes'),
						line2('dentry-nr', C['dorange'], 'Dentries'), line1('dentry-unused-nr', C['yellow'], 'Unused Dentries')]}]},
		],
		'queries': [
			{'key': 'cpu', 'name': 'CPU', 'class': 'cpu', 'index': 'cpu', 'index_title': 'CPU',
				'fields': ['usage_user', 'usage_system', 'usage_iowait', 'usage_nice', 'usage_irq', 'usage_softirq', 'usage_steal', 'usage_idle'],
				'graphs': [{'key': 'cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('usage_user', C['blue'], 'User'), stack('usage_system', C['red'], 'System'), stack('usage_iowait', C['yellow'], 'IO Wait'),
					stack('usage_nice', C['green'], 'Nice'), stack('usage_irq', C['purple'], 'IRQ'), stack('usage_softirq', C['orange'], 'Soft IRQ'),
					stack('usage_steal', C['gray'], 'Steal')]}]},
			{'key': 'disk', 'name': 'Disk Space', 'class': 'disk', 'index': 'path', 'index_title': 'Mount Point',
				'inputs': [('device', 'Device', 'tag:device'), ('fstype', 'File System', 'tag:fstype'), ('label', 'Label', 'tag:label')],
				'fields': ['used', 'free', 'total', 'used_percent', 'inodes_used', 'inodes_free', 'inodes_total'],
				'graphs': [
					{'key': 'disk', 'name': 'Disk Space', 'gclass': 'disk', 'label': 'bytes', 'base': 1024, 'items': [
						area('used', C['blue'], 'Used'), stack('free', C['green'], 'Free'), line1('total', C['slate'], 'Total')]},
					{'key': 'inodes', 'name': 'Disk Inodes', 'gclass': 'disk', 'label': 'inodes', 'items': [
						area('inodes_used', C['purple'], 'Used'), stack('inodes_free', C['teal'], 'Free'), line1('inodes_total', C['slate'], 'Total')]}]},
			{'key': 'diskio', 'name': 'Disk I/O', 'class': 'diskio', 'index': 'name', 'index_title': 'Device',
				'inputs': [('serial', 'Serial Number', 'tag:serial'), ('wwid', 'World Wide ID', 'tag:wwid')],
				'fields': ['read_bytes', 'write_bytes', 'reads', 'writes', 'io_time', 'weighted_io_time', 'read_time', 'write_time'],
				'graphs': [
					{'key': 'diskio_bytes', 'name': 'Disk Throughput', 'gclass': 'diskio', 'label': 'bytes per second', 'base': 1024, 'items': [
						area('read_bytes', C['in'], 'Read'), line2('write_bytes', C['out'], 'Write')]},
					{'key': 'diskio_ops', 'name': 'Disk Operations', 'gclass': 'diskio', 'label': 'operations per second', 'items': [
						area('reads', C['in'], 'Reads'), line2('writes', C['out'], 'Writes')]},
					{'key': 'diskio_util', 'name': 'Disk Utilization', 'gclass': 'diskio', 'label': 'percent busy', 'upper': 100, 'items': [
						area('io_time', C['yellow'], 'Busy', CDEF_MS_PERCENT)]}]},
			{'key': 'net', 'name': 'Interface', 'class': 'net', 'index': 'interface', 'index_title': 'Interface',
				'fields': ['bytes_recv', 'bytes_sent', 'packets_recv', 'packets_sent', 'err_in', 'err_out', 'drop_in', 'drop_out'],
				'graphs': [
					{'key': 'net_traffic', 'name': 'Interface Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
						area('bytes_recv', C['in'], 'Inbound', CDEF_BITS), line1('bytes_sent', C['out'], 'Outbound', CDEF_BITS)]},
					{'key': 'net_packets', 'name': 'Interface Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
						area('packets_recv', C['in'], 'Inbound'), line1('packets_sent', C['out'], 'Outbound')]},
					{'key': 'net_errors', 'name': 'Interface Errors and Drops', 'gclass': 'net', 'label': 'per second', 'items': [
						line2('err_in', C['red'], 'Errors In'), line2('err_out', C['dorange'], 'Errors Out'),
						line1('drop_in', C['purple'], 'Drops In'), line1('drop_out', C['pink'], 'Drops Out')]}]},
			# Percentages a threshold can use whatever the size of the file system; a query of its own beside Disk Space
			{'key': 'disk_used', 'name': 'Disk Space Used Percent', 'class': 'disk', 'index': 'path', 'index_title': 'Mount Point',
				'inputs': [('device', 'Device', 'tag:device'), ('fstype', 'File System', 'tag:fstype'), ('label', 'Label', 'tag:label')],
				'fields': ['used_percent', 'inodes_used_percent'],
				'graphs': [{'key': 'disk_used', 'name': 'Disk Space Used', 'gclass': 'disk', 'label': 'percent', 'upper': 100, 'items': [
					area('used_percent', C['blue'], 'Space Used'), line2('inodes_used_percent', C['purple'], 'Inodes Used')]}]},
			# linux_cpu reports kilohertz; the hardware and governor bounds frame the current frequency
			{'key': 'cpufreq', 'name': 'CPU Frequency', 'class': 'linux_cpu', 'index': 'cpu', 'index_title': 'CPU',
				'fields': ['scaling_cur_freq', 'scaling_min_freq', 'scaling_max_freq', 'cpuinfo_min_freq', 'cpuinfo_max_freq'],
				'graphs': [{'key': 'cpufreq', 'name': 'CPU Frequency', 'gclass': 'cpu', 'label': 'MHz', 'items': [
					area('scaling_cur_freq', C['blue'], 'Current', CDEF_THOUSANDTHS),
					line1('scaling_min_freq', C['teal'], 'Governor Minimum', CDEF_THOUSANDTHS),
					line1('scaling_max_freq', C['dorange'], 'Governor Maximum', CDEF_THOUSANDTHS),
					line2('cpuinfo_min_freq', C['green'], 'Hardware Minimum', CDEF_THOUSANDTHS),
					line2('cpuinfo_max_freq', C['red'], 'Hardware Maximum', CDEF_THOUSANDTHS)]}]},
		] + SMART_QUERIES,
	},
	{
		'key': 'collectd_linux', 'name': 'collectd Linux Host', 'class': 'linux', 'provider': 'collectd', 'prefix': 'collectd',
		'data': [
			{'key': 'load', 'name': 'Load', 'class': 'load', 'fields': ['load_shortterm', 'load_midterm', 'load_longterm'],
				'graphs': [{'key': 'load', 'name': 'Load Average', 'gclass': 'system', 'label': 'processes in the run queue', 'items': [
					area('load_shortterm', C['yellow'], '1 Minute'), line2('load_midterm', C['dorange'], '5 Minute'),
					line2('load_longterm', C['red'], '15 Minute')]}]},
			{'key': 'memory', 'name': 'Memory', 'class': 'memory', 'fields': ['used', 'buffered', 'cached', 'slab_recl', 'slab_unrecl', 'free'],
				'graphs': [{'key': 'memory', 'name': 'Memory Usage', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['blue'], 'Used'), stack('buffered', C['yellow'], 'Buffers'), stack('cached', C['green'], 'Cached'),
					stack('slab_recl', C['teal'], 'Slab Reclaimable'), stack('slab_unrecl', C['purple'], 'Slab Unreclaimable'),
					stack('free', C['gray'], 'Free')]}]},
			{'key': 'swap', 'name': 'Swap', 'class': 'swap', 'fields': ['used', 'cached', 'free', 'swap_io_in', 'swap_io_out'],
				'graphs': [
					{'key': 'swap', 'name': 'Swap Usage', 'gclass': 'swap', 'label': 'bytes', 'base': 1024, 'items': [
						area('used', C['red'], 'Used'), stack('cached', C['yellow'], 'Cached'), stack('free', C['gray'], 'Free')]},
					{'key': 'swap_io', 'name': 'Swap I/O', 'gclass': 'swap', 'label': 'bytes per second', 'base': 1024, 'items': [
						area('swap_io_in', C['in'], 'Swap In'), line2('swap_io_out', C['out'], 'Swap Out')]}]},
			{'key': 'processes', 'name': 'Processes', 'class': 'processes',
				'fields': ['ps_state_running', 'ps_state_sleeping', 'ps_state_blocked', 'ps_state_zombies', 'ps_state_stopped', 'ps_state_paging', 'fork_rate'],
				'graphs': [
					{'key': 'processes', 'name': 'Processes', 'gclass': 'process', 'label': 'processes', 'items': [
						area('ps_state_running', C['green'], 'Running'), stack('ps_state_sleeping', C['blue'], 'Sleeping'),
						stack('ps_state_blocked', C['dorange'], 'Blocked'), stack('ps_state_zombies', C['red'], 'Zombies'),
						stack('ps_state_stopped', C['purple'], 'Stopped'), stack('ps_state_paging', C['teal'], 'Paging')]},
					{'key': 'forks', 'name': 'Process Forks', 'gclass': 'process', 'label': 'forks per second', 'items': [
						area('fork_rate', C['green'], 'Forks')]}]},
			{'key': 'users', 'name': 'Users', 'class': 'users', 'fields': ['users'],
				'graphs': [{'key': 'users', 'name': 'Logged in Users', 'gclass': 'system', 'label': 'users', 'items': [
					area('users', C['blue'], 'Users')]}]},
			{'key': 'entropy', 'name': 'Entropy', 'class': 'entropy', 'fields': ['entropy'],
				'graphs': [{'key': 'entropy', 'name': 'Available Entropy', 'gclass': 'kernel', 'label': 'bits', 'items': [
					area('entropy', C['purple'], 'Entropy')]}]},
			{'key': 'contextswitch', 'name': 'Context Switches', 'class': 'contextswitch', 'fields': ['contextswitch'],
				'graphs': [{'key': 'contextswitch', 'name': 'Context Switches', 'gclass': 'kernel', 'label': 'per second', 'items': [
					area('contextswitch', C['blue'], 'Context Switches')]}]},
		],
		'queries': [
			{'key': 'cpu', 'name': 'CPU', 'class': 'cpu', 'index': 'plugin_instance', 'index_title': 'CPU',
				'fields': ['user', 'system', 'wait', 'nice', 'interrupt', 'softirq', 'steal', 'idle'],
				'graphs': [{'key': 'cpu', 'name': 'CPU Usage', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'items': [
					area('user', C['blue'], 'User'), stack('system', C['red'], 'System'), stack('wait', C['yellow'], 'IO Wait'),
					stack('nice', C['green'], 'Nice'), stack('interrupt', C['purple'], 'Interrupt'), stack('softirq', C['orange'], 'Soft IRQ'),
					stack('steal', C['gray'], 'Steal')]}]},
			{'key': 'df', 'name': 'Filesystem', 'class': 'df', 'index': 'plugin_instance', 'index_title': 'Filesystem',
				'fields': ['df_complex_used', 'df_complex_reserved', 'df_complex_free', 'df_inodes_used', 'df_inodes_free'],
				'graphs': [{'key': 'df', 'name': 'Filesystem Usage', 'gclass': 'disk', 'label': 'bytes', 'base': 1024, 'items': [
					area('df_complex_used', C['blue'], 'Used'), stack('df_complex_reserved', C['yellow'], 'Reserved'),
					stack('df_complex_free', C['green'], 'Free')]}]},
			{'key': 'disk', 'name': 'Disk I/O', 'class': 'disk', 'index': 'plugin_instance', 'index_title': 'Device',
				'fields': ['disk_octets_read', 'disk_octets_write', 'disk_ops_read', 'disk_ops_write', 'disk_io_time_io_time'],
				'graphs': [
					{'key': 'disk_bytes', 'name': 'Disk Throughput', 'gclass': 'diskio', 'label': 'bytes per second', 'base': 1024, 'items': [
						area('disk_octets_read', C['in'], 'Read'), line2('disk_octets_write', C['out'], 'Write')]},
					{'key': 'disk_ops', 'name': 'Disk Operations', 'gclass': 'diskio', 'label': 'operations per second', 'items': [
						area('disk_ops_read', C['in'], 'Reads'), line2('disk_ops_write', C['out'], 'Writes')]},
					{'key': 'disk_util', 'name': 'Disk Utilization', 'gclass': 'diskio', 'label': 'percent busy', 'upper': 100, 'items': [
						area('disk_io_time_io_time', C['yellow'], 'Busy', CDEF_MS_PERCENT)]}]},
			{'key': 'interface', 'name': 'Interface', 'class': 'interface', 'index': 'plugin_instance', 'index_title': 'Interface',
				'fields': ['if_octets_rx', 'if_octets_tx', 'if_packets_rx', 'if_packets_tx', 'if_errors_rx', 'if_errors_tx', 'if_dropped_rx', 'if_dropped_tx'],
				'graphs': [
					{'key': 'if_traffic', 'name': 'Interface Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
						area('if_octets_rx', C['in'], 'Inbound', CDEF_BITS), line1('if_octets_tx', C['out'], 'Outbound', CDEF_BITS)]},
					{'key': 'if_packets', 'name': 'Interface Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
						area('if_packets_rx', C['in'], 'Inbound'), line1('if_packets_tx', C['out'], 'Outbound')]},
					{'key': 'if_errors', 'name': 'Interface Errors and Drops', 'gclass': 'net', 'label': 'per second', 'items': [
						line2('if_errors_rx', C['red'], 'Errors In'), line2('if_errors_tx', C['dorange'], 'Errors Out'),
						line1('if_dropped_rx', C['purple'], 'Drops In'), line1('if_dropped_tx', C['pink'], 'Drops Out')]}]},
		],
	},
	{
		'key': 'telegraf_windows', 'name': 'Telegraf Windows Host', 'class': 'windows', 'provider': 'telegraf', 'prefix': 'Telegraf Windows',
		'apps': True,
		'data': [
			{'key': 'win_mem', 'name': 'Memory', 'class': 'win_mem',
				'fields': ['Available_Bytes', 'Pool_Paged_Bytes', 'Pool_Nonpaged_Bytes', 'Standby_Cache_Core_Bytes', 'Standby_Cache_Normal_Priority_Bytes',
					'Standby_Cache_Reserve_Bytes', 'Pages_persec', 'Page_Faults_persec', 'Cache_Faults_persec', 'Transition_Faults_persec'],
				'graphs': [
					{'key': 'win_mem', 'name': 'Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
						area('Available_Bytes', C['green'], 'Available'), line1('Standby_Cache_Core_Bytes', C['teal'], 'Standby Core'),
						line1('Standby_Cache_Normal_Priority_Bytes', C['blue'], 'Standby Normal'), line1('Standby_Cache_Reserve_Bytes', C['purple'], 'Standby Reserve'),
						line2('Pool_Paged_Bytes', C['yellow'], 'Paged Pool'), line2('Pool_Nonpaged_Bytes', C['red'], 'Nonpaged Pool')]},
					{'key': 'win_paging', 'name': 'Paging Activity', 'gclass': 'mem', 'label': 'per second', 'items': [
						area('Page_Faults_persec', C['yellow'], 'Page Faults'), line1('Cache_Faults_persec', C['blue'], 'Cache Faults'),
						line1('Transition_Faults_persec', C['purple'], 'Transition Faults'), line2('Pages_persec', C['red'], 'Pages')]}]},
			{'key': 'win_system', 'name': 'System', 'class': 'win_system',
				'fields': ['Context_Switches_persec', 'System_Calls_persec', 'Processor_Queue_Length', 'System_Up_Time'],
				'graphs': [
					{'key': 'win_kernel', 'name': 'Context Switches and System Calls', 'gclass': 'kernel', 'label': 'per second', 'items': [
						area('System_Calls_persec', C['blue'], 'System Calls'), line2('Context_Switches_persec', C['dorange'], 'Context Switches')]},
					{'key': 'win_queue', 'name': 'Processor Queue Length', 'gclass': 'system', 'label': 'threads', 'items': [
						area('Processor_Queue_Length', C['yellow'], 'Queued Threads')]}]},
		],
		'queries': [
			{'key': 'win_cpu', 'name': 'CPU', 'class': 'win_cpu', 'index': 'instance', 'index_title': 'Processor',
				'fields': ['Percent_User_Time', 'Percent_Privileged_Time', 'Percent_Interrupt_Time', 'Percent_DPC_Time', 'Percent_Processor_Time', 'Percent_Idle_Time'],
				'graphs': [{'key': 'win_cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('Percent_User_Time', C['blue'], 'User'), stack('Percent_Privileged_Time', C['red'], 'Privileged'),
					stack('Percent_Interrupt_Time', C['purple'], 'Interrupt'), stack('Percent_DPC_Time', C['orange'], 'DPC'),
					line1('Percent_Processor_Time', C['slate'], 'Processor Time')]}]},
			{'key': 'win_disk', 'name': 'Logical Disk', 'class': 'win_disk', 'index': 'instance', 'index_title': 'Volume',
				'fields': ['Free_Megabytes', 'Percent_Free_Space', 'Percent_Disk_Read_Time', 'Percent_Disk_Write_Time', 'Current_Disk_Queue_Length'],
				'graphs': [
					{'key': 'win_disk_free', 'name': 'Volume Free Space', 'gclass': 'disk', 'label': 'megabytes', 'base': 1024, 'items': [
						area('Free_Megabytes', C['green'], 'Free')]},
					{'key': 'win_disk_busy', 'name': 'Volume Busy Time', 'gclass': 'disk', 'label': 'percent', 'items': [
						area('Percent_Disk_Read_Time', C['in'], 'Read'), stack('Percent_Disk_Write_Time', C['out'], 'Write')]}]},
			{'key': 'win_diskio', 'name': 'Physical Disk', 'class': 'win_diskio', 'index': 'instance', 'index_title': 'Disk',
				'fields': ['Disk_Read_Bytes_persec', 'Disk_Write_Bytes_persec', 'Disk_Reads_persec', 'Disk_Writes_persec', 'Current_Disk_Queue_Length'],
				'graphs': [
					{'key': 'win_diskio_bytes', 'name': 'Disk Throughput', 'gclass': 'diskio', 'label': 'bytes per second', 'base': 1024, 'items': [
						area('Disk_Read_Bytes_persec', C['in'], 'Read'), line2('Disk_Write_Bytes_persec', C['out'], 'Write')]},
					{'key': 'win_diskio_ops', 'name': 'Disk Operations', 'gclass': 'diskio', 'label': 'operations per second', 'items': [
						area('Disk_Reads_persec', C['in'], 'Reads'), line2('Disk_Writes_persec', C['out'], 'Writes')]},
					{'key': 'win_diskio_queue', 'name': 'Disk Queue Length', 'gclass': 'diskio', 'label': 'requests', 'items': [
						area('Current_Disk_Queue_Length', C['yellow'], 'Queued Requests')]}]},
			{'key': 'win_net', 'name': 'Interface', 'class': 'win_net', 'index': 'instance', 'index_title': 'Adapter',
				'fields': ['Bytes_Received_persec', 'Bytes_Sent_persec', 'Packets_Received_persec', 'Packets_Sent_persec',
					'Packets_Received_Errors', 'Packets_Outbound_Errors', 'Packets_Received_Discarded', 'Packets_Outbound_Discarded'],
				'graphs': [
					{'key': 'win_net_traffic', 'name': 'Interface Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
						area('Bytes_Received_persec', C['in'], 'Inbound', CDEF_BITS), line1('Bytes_Sent_persec', C['out'], 'Outbound', CDEF_BITS)]},
					{'key': 'win_net_packets', 'name': 'Interface Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
						area('Packets_Received_persec', C['in'], 'Inbound'), line1('Packets_Sent_persec', C['out'], 'Outbound')]},
					{'key': 'win_net_errors', 'name': 'Interface Errors and Discards', 'gclass': 'net', 'label': 'per second', 'items': [
						line2('Packets_Received_Errors', C['red'], 'Errors In'), line2('Packets_Outbound_Errors', C['dorange'], 'Errors Out'),
						line1('Packets_Received_Discarded', C['purple'], 'Discards In'), line1('Packets_Outbound_Discarded', C['pink'], 'Discards Out')]}]},
			{'key': 'win_swap', 'name': 'Paging File', 'class': 'win_swap', 'index': 'instance', 'index_title': 'Paging File',
				'fields': ['Percent_Usage'],
				'graphs': [{'key': 'win_swap', 'name': 'Paging File Usage', 'gclass': 'swap', 'label': 'percent', 'upper': 100, 'items': [
					area('Percent_Usage', C['red'], 'Used')]}]},
		],
	},
	{
		'key': 'statsd_application', 'name': 'StatsD Application', 'class': 'application', 'provider': 'statsd', 'prefix': 'StatsD',
		'data': [],
		'queries': [
			{'key': 'counter', 'name': 'Counters', 'class': 'statsd_counter', 'index': 'metric', 'index_title': 'Metric', 'fields': ['count', 'rate'],
				'graphs': [{'key': 'counter', 'name': 'Counter', 'gclass': 'unspecified', 'label': 'events per second', 'items': [
					area('rate', C['blue'], 'Events')]}]},
			{'key': 'gauge', 'name': 'Gauges', 'class': 'statsd_gauge', 'index': 'metric', 'index_title': 'Metric', 'fields': ['value'],
				'graphs': [{'key': 'gauge', 'name': 'Gauge', 'gclass': 'unspecified', 'label': 'value', 'items': [
					line2('value', C['green'], 'Value')]}]},
			{'key': 'timer', 'name': 'Timers', 'class': 'statsd_timer', 'index': 'metric', 'index_title': 'Metric',
				'fields': ['lower', 'mean', 'upper_90', 'upper', 'count_ps'],
				'graphs': [
					{'key': 'timer', 'name': 'Timer Latency', 'gclass': 'unspecified', 'label': 'milliseconds', 'items': [
						area('mean', C['teal'], 'Mean'), line1('lower', C['green'], 'Lower'), line2('upper_90', C['dorange'], '90th Percentile'),
						line1('upper', C['red'], 'Upper')]},
					{'key': 'timer_rate', 'name': 'Timer Rate', 'gclass': 'unspecified', 'label': 'events per second', 'items': [
						area('count_ps', C['blue'], 'Events')]}]},
			{'key': 'set', 'name': 'Sets', 'class': 'statsd_set', 'index': 'metric', 'index_title': 'Metric', 'fields': ['count'],
				'graphs': [{'key': 'set', 'name': 'Set Size', 'gclass': 'unspecified', 'label': 'unique items', 'items': [
					area('count', C['purple'], 'Unique Items')]}]},
		],
	},
	{
		'key': 'telegraf_statsd_application', 'name': 'Telegraf StatsD Application', 'class': 'application', 'provider': 'telegraf_statsd',
		'stream_provider': 'telegraf', 'prefix': 'Telegraf StatsD',
		'data': [],
		'queries': [
			{'key': 'counter', 'name': 'Counters', 'class': 'telegraf_statsd_counter', 'index': 'measurement', 'index_title': 'Metric',
				'filter': ('metric_type', 'counter'), 'fields': ['value'],
				'graphs': [{'key': 'counter', 'name': 'Counter', 'gclass': 'unspecified', 'label': 'events per second', 'items': [
					area('value', C['blue'], 'Events')]}]},
			{'key': 'gauge', 'name': 'Gauges', 'class': 'telegraf_statsd_gauge', 'index': 'measurement', 'index_title': 'Metric',
				'filter': ('metric_type', 'gauge'), 'fields': ['value'],
				'graphs': [{'key': 'gauge', 'name': 'Gauge', 'gclass': 'unspecified', 'label': 'value', 'items': [
					line2('value', C['green'], 'Value')]}]},
			{'key': 'timing', 'name': 'Timings', 'class': 'telegraf_statsd_timing', 'index': 'measurement', 'index_title': 'Metric',
				'filter': ('metric_type', 'timing'), 'fields': ['lower', 'mean', '90_percentile', 'upper', 'count'],
				'graphs': [
					{'key': 'timing', 'name': 'Timing Latency', 'gclass': 'unspecified', 'label': 'milliseconds', 'items': [
						area('mean', C['teal'], 'Mean'), line1('lower', C['green'], 'Lower'), line2('90_percentile', C['dorange'], '90th Percentile'),
						line1('upper', C['red'], 'Upper')]},
					{'key': 'timing_rate', 'name': 'Timing Rate', 'gclass': 'unspecified', 'label': 'events per second', 'items': [
						area('count', C['blue'], 'Events')]}]},
			{'key': 'set', 'name': 'Sets', 'class': 'telegraf_statsd_set', 'index': 'measurement', 'index_title': 'Metric',
				'filter': ('metric_type', 'set'), 'fields': ['value'],
				'graphs': [{'key': 'set', 'name': 'Set Size', 'gclass': 'unspecified', 'label': 'unique items', 'items': [
					area('value', C['purple'], 'Unique Items')]}]},
		],
	},
]


# --------------------------------------------------------------------------
# IoT devices.  Each physical device is its own Cacti Device, and what it
# measures varies from one device to the next, so every optional reading is a
# data query that only lists a device that reports it ('requires'), and a
# device only gets the graphs of its readings.  Their temperatures, signal strengths
# and reactive powers go below zero, so a field without a catalogued minimum has none.  Queries whose index is a
# class name ('index_source': 'class') pick their classes with 'class_match';
# queries with one instance per device leave the index out of their titles.
# --------------------------------------------------------------------------

def sensor_query(key, name, match, catalogue, fields, graphs, requires=None, title_index=True, index_title='Sensor'):
	"""A query over the classes a device names after its sensors."""
	q = {'key': key, 'name': name, 'class': catalogue, 'catalogue_class': catalogue, 'index_source': 'class', 'class_match': match,
		'index': 'sensor', 'index_title': index_title, 'title_index': title_index, 'fields': fields, 'graphs': graphs}

	if requires:
		q['requires'] = requires

	return q


def single(key, name, cls, fields, graphs, requires=None):
	"""A query over one class that a device reports once, or not at all."""
	return sensor_query(key, name, '^%s$' % cls, cls, fields, graphs, requires, False)


def channel(key, name, cls, fields, graphs, requires=None, index_title='Channel'):
	"""A query over the numbered components of a class."""
	q = {'key': key, 'name': name, 'class': cls, 'index': 'id', 'index_title': index_title, 'fields': fields, 'graphs': graphs}

	if requires:
		q['requires'] = requires

	return q


def user_metrics(key, name, cls, ds, graph_name, label, kind, color, catalogue=None, upper=None):
	"""A query over metrics that their users name, one data source each.  A label such as |query_unit|
	shows the unit the metric reports, as Cacti substitutes query fields when it draws the graph."""
	graph = {'key': key, 'name': graph_name, 'gclass': 'unspecified', 'label': label, 'items': [kind('value', color, 'Value')]}

	if upper is not None:
		graph['upper'] = upper

	q = {'key': key, 'name': name, 'class': cls, 'index_source': 'field', 'index': 'metric', 'index_title': 'Metric',
		'ds': ds, 'fields': ['value'], 'inputs': UNIT_INPUTS, 'graphs': [graph]}

	if catalogue:
		q['catalogue_class'] = catalogue

	return q


def power_graphs(prefix, power, energy=None, cdef=None, voltage=None, current=None, returned=None):
	"""Power, voltage, current and energy graphs of a metered channel."""
	graphs = [{'key': prefix + '_power', 'name': 'Power', 'gclass': 'health', 'label': 'watts', 'items': [area(power, C['green'], 'Power')]}]

	if voltage:
		graphs.append({'key': prefix + '_voltage', 'name': 'Voltage', 'gclass': 'health', 'label': 'volts', 'autoscale': 1, 'items': [line2(voltage, C['orange'], 'Voltage')]})

	if current:
		graphs.append({'key': prefix + '_current', 'name': 'Current', 'gclass': 'health', 'label': 'amps', 'items': [area(current, C['yellow'], 'Current')]})

	if energy:
		items = [area(energy, C['blue'], 'Consumed', cdef)]

		if returned:
			items.append(line2(returned, C['dorange'], 'Returned', cdef))

		graphs.append({'key': prefix + '_energy', 'name': 'Energy Use', 'gclass': 'health', 'label': 'watts', 'items': items})

	return graphs


def temperature_graph(key, field, name='Temperature', dew=None):
	items = [line2(field, C['red'], 'Temperature')]

	if dew:
		items.append(line1(dew, C['blue'], 'Dew Point'))

	return {'key': key, 'name': name, 'gclass': 'health', 'label': 'degrees', 'autoscale': 1, 'items': items}


def percent_graph(key, field, name, label, color):
	return {'key': key, 'name': name, 'gclass': 'health', 'label': 'percent', 'upper': 100, 'items': [area(field, color, label)]}


def simple_graph(key, field, name, unit, color, label=None, gclass='health', autoscale=None):
	graph = {'key': key, 'name': name, 'gclass': gclass, 'label': unit, 'items': [area(field, color, label or name)]}

	if autoscale:
		graph['autoscale'] = autoscale
		graph['items'] = [line2(field, color, label or name)]

	return graph


DEVICES += [
	{
		'key': 'tasmota_device', 'min_default': 'U', 'name': 'Tasmota Device', 'class': 'power', 'provider': 'tasmota', 'prefix': 'Tasmota',
		'data': [
			{'key': 'state', 'name': 'State', 'class': 'STATE', 'fields': ['Wifi_Signal', 'Wifi_RSSI', 'UptimeSec', 'Heap', 'LoadAvg'],
				'graphs': [
					{'key': 'wifi', 'name': 'Wi-Fi Signal', 'gclass': 'net', 'label': 'dBm', 'autoscale': 1, 'items': [
						line2('Wifi_Signal', C['blue'], 'Signal')]},
					percent_graph('wifi_quality', 'Wifi_RSSI', 'Wi-Fi Link Quality', 'Link Quality', C['green']),
					{'key': 'heap', 'name': 'Free Heap', 'gclass': 'mem', 'label': 'kilobytes', 'items': [area('Heap', C['teal'], 'Free Heap')]},
					{'key': 'load', 'name': 'Main Loop Load', 'gclass': 'system', 'label': 'load', 'items': [area('LoadAvg', C['yellow'], 'Load')]}]},
		],
		'queries': [
			single('energy', 'Energy Monitor', 'ENERGY', ['Power', 'ApparentPower', 'ReactivePower', 'Voltage', 'Current', 'Factor', 'Total', 'Today'],
				[{'key': 'power', 'name': 'Power', 'gclass': 'health', 'label': 'watts', 'items': [
					area('Power', C['green'], 'Active'), line1('ApparentPower', C['blue'], 'Apparent'), line1('ReactivePower', C['purple'], 'Reactive')]},
				{'key': 'voltage', 'name': 'Voltage', 'gclass': 'health', 'label': 'volts', 'autoscale': 1, 'items': [line2('Voltage', C['orange'], 'Voltage')]},
				{'key': 'current', 'name': 'Current', 'gclass': 'health', 'label': 'amps', 'items': [area('Current', C['yellow'], 'Current')]},
				{'key': 'factor', 'name': 'Power Factor', 'gclass': 'health', 'label': 'power factor', 'upper': 1, 'items': [line2('Factor', C['teal'], 'Power Factor')]},
				{'key': 'energy', 'name': 'Energy Use', 'gclass': 'health', 'label': 'watts', 'items': [area('Total', C['blue'], 'Consumed', CDEF_WH_WATTS)]},
				{'key': 'today', 'name': 'Energy Today', 'gclass': 'health', 'label': 'kWh', 'items': [area('Today', C['green'], 'Today')]}]),
			sensor_query('temperature', 'Temperature Sensors', TASMOTA_TEMPERATURE, 'BME680', ['Temperature', 'DewPoint'],
				[temperature_graph('temperature', 'Temperature', dew='DewPoint')], 'Temperature'),
			sensor_query('humidity', 'Humidity Sensors', TASMOTA_HUMIDITY, 'BME680', ['Humidity'],
				[percent_graph('humidity', 'Humidity', 'Humidity', 'Relative Humidity', C['teal'])], 'Humidity'),
			sensor_query('pressure', 'Pressure Sensors', '^(BME280|BMP280|BME680)(-.+)?$', 'BME680', ['Pressure'],
				[simple_graph('pressure', 'Pressure', 'Air Pressure', 'hPa', C['purple'], autoscale=1)], 'Pressure'),
			sensor_query('co2', 'CO2 Sensors', '^(SCD30|SCD40)(-.+)?$', 'SCD30', ['CarbonDioxide'],
				[simple_graph('co2', 'CarbonDioxide', 'Carbon Dioxide', 'ppm', C['green'], 'CO2')], 'CarbonDioxide'),
			sensor_query('voc', 'VOC Sensors', '^SGP30(-.+)?$', 'SGP30', ['eCO2', 'TVOC'],
				[simple_graph('eco2', 'eCO2', 'Equivalent CO2', 'ppm', C['teal'], 'eCO2'),
				simple_graph('tvoc', 'TVOC', 'Total VOC', 'ppb', C['purple'], 'TVOC')], 'TVOC'),
			sensor_query('particulates', 'Particulate Sensors', '^PMS5003(-.+)?$', 'PMS5003', ['PM1', 'PM2.5', 'PM10'],
				[{'key': 'particulates', 'name': 'Particulate Matter', 'gclass': 'health', 'label': 'ug/m3', 'items': [
					area('PM10', C['gray'], 'PM10'), area('PM2.5', C['dorange'], 'PM2.5'), area('PM1', C['red'], 'PM1')]}], 'PM2.5'),
			sensor_query('illuminance', 'Light Sensors', '^BH1750(-.+)?$', 'BH1750', ['Illuminance'],
				[simple_graph('illuminance', 'Illuminance', 'Illuminance', 'lux', C['yellow'])], 'Illuminance'),
			single('counter', 'Pulse Counters', 'COUNTER', ['C1', 'C2', 'C3', 'C4'],
				[{'key': 'counter', 'name': 'Pulse Counters', 'gclass': 'health', 'label': 'pulses per second', 'items': [
					line2('C1', C['blue'], 'Counter 1'), line2('C2', C['green'], 'Counter 2'), line2('C3', C['orange'], 'Counter 3'),
					line2('C4', C['purple'], 'Counter 4')]}]),
		],
	},
	{
		'key': 'shelly_gen2', 'min_default': 'U', 'name': 'Shelly Gen2+ Device', 'class': 'power', 'provider': 'shelly', 'prefix': 'Shelly',
		'data': [
			{'key': 'sys', 'name': 'System', 'class': 'sys', 'fields': ['uptime', 'ram_free', 'fs_free'],
				'graphs': [{'key': 'memory', 'name': 'Free Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('ram_free', C['teal'], 'Free RAM'), line2('fs_free', C['purple'], 'Free Flash')]}]},
			{'key': 'wifi', 'name': 'Wi-Fi', 'class': 'wifi', 'fields': ['rssi'],
				'graphs': [{'key': 'wifi', 'name': 'Wi-Fi Signal', 'gclass': 'net', 'label': 'dBm', 'autoscale': 1, 'items': [
					line2('rssi', C['blue'], 'Signal')]}]},
		],
		'queries': [
			channel('switch', 'Switch Power', 'switch', ['apower', 'voltage', 'current', 'aenergy_total', 'ret_aenergy_total'],
				power_graphs('switch', 'apower', 'aenergy_total', CDEF_MWH_WATTS, 'voltage', 'current', 'ret_aenergy_total'), 'apower', 'Switch'),
			channel('switch_temp', 'Switch Temperature', 'switch', ['temperature_tC'],
				[temperature_graph('switch_temp', 'temperature_tC', 'Device Temperature')], 'temperature_tC', 'Switch'),
			channel('cover', 'Cover', 'cover', ['apower', 'aenergy_total', 'current_pos'],
				power_graphs('cover', 'apower', 'aenergy_total', CDEF_MWH_WATTS) + [
					percent_graph('cover_pos', 'current_pos', 'Cover Position', 'Position', C['purple'])], 'apower', 'Cover'),
			channel('pm1', 'Power Meter', 'pm1', ['apower', 'voltage', 'current', 'aenergy_total', 'ret_aenergy_total'],
				power_graphs('pm1', 'apower', 'aenergy_total', CDEF_MWH_WATTS, 'voltage', 'current', 'ret_aenergy_total'), 'apower', 'Meter'),
			channel('em', 'Three Phase Meter', 'em',
				['a_act_power', 'b_act_power', 'c_act_power', 'total_act_power', 'a_voltage', 'b_voltage', 'c_voltage', 'a_current', 'b_current', 'c_current', 'n_current'],
				[{'key': 'em_power', 'name': 'Three Phase Power', 'gclass': 'health', 'label': 'watts', 'items': [
					area('a_act_power', C['green'], 'Phase A'), stack('b_act_power', C['blue'], 'Phase B'), stack('c_act_power', C['yellow'], 'Phase C'),
					line1('total_act_power', C['slate'], 'Total')]},
				{'key': 'em_voltage', 'name': 'Three Phase Voltage', 'gclass': 'health', 'label': 'volts', 'autoscale': 1, 'items': [
					line2('a_voltage', C['green'], 'Phase A'), line2('b_voltage', C['blue'], 'Phase B'), line2('c_voltage', C['yellow'], 'Phase C')]},
				{'key': 'em_current', 'name': 'Three Phase Current', 'gclass': 'health', 'label': 'amps', 'items': [
					line2('a_current', C['green'], 'Phase A'), line2('b_current', C['blue'], 'Phase B'), line2('c_current', C['yellow'], 'Phase C'),
					line1('n_current', C['gray'], 'Neutral')]}], 'total_act_power', 'Meter'),
			channel('emdata', 'Three Phase Energy', 'emdata', ['a_total_act_energy', 'b_total_act_energy', 'c_total_act_energy', 'total_act', 'total_act_ret'],
				[{'key': 'emdata', 'name': 'Three Phase Energy Use', 'gclass': 'health', 'label': 'watts', 'items': [
					area('a_total_act_energy', C['green'], 'Phase A', CDEF_MWH_WATTS), stack('b_total_act_energy', C['blue'], 'Phase B', CDEF_MWH_WATTS),
					stack('c_total_act_energy', C['yellow'], 'Phase C', CDEF_MWH_WATTS), line2('total_act_ret', C['dorange'], 'Returned', CDEF_MWH_WATTS)]}],
				'total_act', 'Meter'),
			channel('em1', 'Single Phase Meter', 'em1', ['act_power', 'voltage', 'current', 'pf'],
				power_graphs('em1', 'act_power', voltage='voltage', current='current'), 'act_power', 'Meter'),
			channel('em1data', 'Single Phase Energy', 'em1data', ['total_act_energy', 'total_act_ret_energy'],
				[{'key': 'em1data', 'name': 'Energy Use', 'gclass': 'health', 'label': 'watts', 'items': [
					area('total_act_energy', C['blue'], 'Consumed', CDEF_MWH_WATTS), line2('total_act_ret_energy', C['dorange'], 'Returned', CDEF_MWH_WATTS)]}],
				'total_act_energy', 'Meter'),
			channel('light', 'Light', 'light', ['apower', 'brightness'],
				power_graphs('light', 'apower') + [percent_graph('light_brightness', 'brightness', 'Brightness', 'Brightness', C['yellow'])], 'apower', 'Light'),
			channel('temperature', 'Temperature Sensors', 'temperature', ['tC'], [temperature_graph('temperature', 'tC')], 'tC', 'Sensor'),
			channel('humidity', 'Humidity Sensors', 'humidity', ['rh'],
				[percent_graph('humidity', 'rh', 'Humidity', 'Relative Humidity', C['teal'])], 'rh', 'Sensor'),
			channel('illuminance', 'Light Sensors', 'illuminance', ['lux'],
				[simple_graph('illuminance', 'lux', 'Illuminance', 'lux', C['yellow'])], 'lux', 'Sensor'),
			channel('battery', 'Battery', 'devicepower', ['battery_percent', 'battery_V'],
				[percent_graph('battery', 'battery_percent', 'Battery', 'Charge', C['green'])], 'battery_percent', 'Battery'),
		],
	},
	{
		'key': 'shelly_gen1', 'min_default': 'U', 'name': 'Shelly Gen1 Device', 'class': 'power', 'provider': 'shelly', 'prefix': 'Shelly Gen1',
		'data': [],
		'queries': [
			channel('gen1_relay', 'Relay Power', 'relay', ['power', 'energy'], power_graphs('relay', 'power', 'energy', CDEF_WMIN_WATTS), 'power', 'Relay'),
			channel('gen1_emeter', 'Energy Meter', 'emeter', ['power', 'reactive_power', 'voltage', 'current', 'pf', 'total', 'total_returned'],
				power_graphs('emeter', 'power', 'total', CDEF_MWH_WATTS, 'voltage', 'current', 'total_returned'), 'power', 'Meter'),
			channel('gen1_roller', 'Roller', 'roller', ['power', 'energy', 'pos'],
				power_graphs('roller', 'power', 'energy', CDEF_WMIN_WATTS) + [percent_graph('roller_pos', 'pos', 'Roller Position', 'Position', C['purple'])],
				'power', 'Roller'),
			channel('gen1_light', 'Light', 'light', ['power', 'energy'], power_graphs('light', 'power', 'energy', CDEF_WMIN_WATTS), 'power', 'Light'),
			single('gen1_temperature', 'Temperature', 'sensor', ['temperature'], [temperature_graph('temperature', 'temperature')], 'temperature'),
			single('gen1_humidity', 'Humidity', 'sensor', ['humidity'], [percent_graph('humidity', 'humidity', 'Humidity', 'Relative Humidity', C['teal'])], 'humidity'),
			single('gen1_battery', 'Battery', 'sensor', ['battery'], [percent_graph('battery', 'battery', 'Battery', 'Charge', C['green'])], 'battery'),
			single('gen1_illuminance', 'Illuminance', 'sensor', ['lux'], [simple_graph('illuminance', 'lux', 'Illuminance', 'lux', C['yellow'])], 'lux'),
			single('gen1_device_temp', 'Device Temperature', 'device', ['temperature'], [temperature_graph('device_temp', 'temperature', 'Device Temperature')], 'temperature'),
		],
	},
	{
		'key': 'zigbee2mqtt_device', 'min_default': 'U', 'name': 'Zigbee2MQTT Device', 'class': 'facilities', 'provider': 'zigbee2mqtt', 'prefix': 'Zigbee2MQTT',
		'data': [],
		'queries': [
			single('linkquality', 'Link Quality', 'device', ['linkquality'],
				[{'key': 'linkquality', 'name': 'Link Quality', 'gclass': 'net', 'label': 'LQI', 'upper': 255, 'items': [area('linkquality', C['blue'], 'Link Quality')]}],
				'linkquality'),
			single('battery', 'Battery', 'device', ['battery'], [percent_graph('battery', 'battery', 'Battery', 'Charge', C['green'])], 'battery'),
			single('temperature', 'Temperature', 'device', ['temperature'], [temperature_graph('temperature', 'temperature')], 'temperature'),
			single('humidity', 'Humidity', 'device', ['humidity'], [percent_graph('humidity', 'humidity', 'Humidity', 'Relative Humidity', C['teal'])], 'humidity'),
			single('pressure', 'Pressure', 'device', ['pressure'], [simple_graph('pressure', 'pressure', 'Air Pressure', 'hPa', C['purple'], autoscale=1)], 'pressure'),
			single('illuminance', 'Illuminance', 'device', ['illuminance'], [simple_graph('illuminance', 'illuminance', 'Illuminance', 'lux', C['yellow'])], 'illuminance'),
			single('co2', 'Carbon Dioxide', 'device', ['co2'], [simple_graph('co2', 'co2', 'Carbon Dioxide', 'ppm', C['green'], 'CO2')], 'co2'),
			single('voc', 'VOC', 'device', ['voc'], [simple_graph('voc', 'voc', 'Volatile Organic Compounds', 'ug/m3', C['purple'], 'VOC')], 'voc'),
			single('particulates', 'Particulates', 'device', ['pm1', 'pm25', 'pm10'],
				[{'key': 'particulates', 'name': 'Particulate Matter', 'gclass': 'health', 'label': 'ug/m3', 'items': [
					area('pm10', C['gray'], 'PM10'), area('pm25', C['dorange'], 'PM2.5'), area('pm1', C['red'], 'PM1')]}], 'pm25'),
			single('power', 'Power', 'device', ['power', 'current'], power_graphs('power', 'power', current='current'), 'power'),
			single('energy', 'Energy', 'device', ['energy'],
				[{'key': 'energy', 'name': 'Energy Use', 'gclass': 'health', 'label': 'watts', 'items': [area('energy', C['blue'], 'Consumed', CDEF_WH_WATTS)]}], 'energy'),
			single('occupancy', 'Occupancy', 'device', ['occupancy'],
				[{'key': 'occupancy', 'name': 'Occupancy', 'gclass': 'health', 'label': 'occupied', 'upper': 1, 'items': [area('occupancy', C['orange'], 'Occupied')]}], 'occupancy'),
			single('contact', 'Contact', 'device', ['contact'],
				[{'key': 'contact', 'name': 'Contact', 'gclass': 'health', 'label': 'closed', 'upper': 1, 'items': [area('contact', C['teal'], 'Closed')]}], 'contact'),
			single('thermostat', 'Thermostat', 'device', ['local_temperature', 'occupied_heating_setpoint', 'pi_heating_demand'],
				[{'key': 'thermostat', 'name': 'Thermostat', 'gclass': 'health', 'label': 'degrees', 'autoscale': 1, 'items': [
					line2('local_temperature', C['red'], 'Temperature'), line1('occupied_heating_setpoint', C['blue'], 'Setpoint')]},
				percent_graph('heating_demand', 'pi_heating_demand', 'Heating Demand', 'Demand', C['orange'])], 'local_temperature'),
		],
	},
	{
		'key': 'esphome_node', 'min_default': 'U', 'name': 'ESPHome Node', 'class': 'facilities', 'provider': 'esphome', 'prefix': 'ESPHome',
		'data': [],
		'queries': [
			user_metrics('sensor', 'Sensors', 'sensor', DS_VALUE_GAUGE, 'Sensor', '|query_unit|', line2, C['blue']),
			user_metrics('total', 'Totals', 'sensor_total', DS_VALUE_DERIVE, 'Rate', '|query_unit| per second', area, C['green'], 'sensor'),
			user_metrics('binary', 'Binary Sensors', 'binary_sensor', DS_VALUE_GAUGE, 'Binary Sensor', 'state', area, C['orange'], upper=1),
			user_metrics('switch', 'Switches', 'switch', DS_VALUE_GAUGE, 'Switch', 'state', area, C['purple'], upper=1),
		],
	},
	{
		'key': 'sparkplug_device', 'min_default': 'U', 'name': 'Sparkplug B Device', 'class': 'general', 'provider': 'sparkplug', 'prefix': 'Sparkplug B',
		'data': [],
		'queries': [
			user_metrics('node', 'Edge Node Metrics', 'node', DS_VALUE_GAUGE, 'Metric', '|query_unit|', line2, C['blue']),
			user_metrics('device', 'Device Metrics', 'device', DS_VALUE_GAUGE, 'Metric', '|query_unit|', line2, C['green']),
		],
	},
]


# --------------------------------------------------------------------------
# Cisco model-driven telemetry, decoded by Telegraf's cisco_telemetry_mdt
# input.  The measurement is the YANG encoding path (IOS XE, IOS XR) or the
# NX-OS DME or NX-API path, and the router or switch is the source tag.  What
# a device sends depends on its subscriptions, so everything is a data query
# that only lists what the device reports.
# --------------------------------------------------------------------------

XE_IF_STATS = 'Cisco-IOS-XE-interfaces-oper:interfaces/interface/statistics'
XE_IF       = 'Cisco-IOS-XE-interfaces-oper:interfaces/interface'
XE_CPU      = 'Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization'
XE_MEMORY   = 'Cisco-IOS-XE-memory-oper:memory-statistics/memory-statistic'
XE_ENV      = 'Cisco-IOS-XE-environment-oper:environment-sensors/environment-sensor'
XE_BGP      = 'Cisco-IOS-XE-bgp-oper:bgp-state-data/neighbors/neighbor'
XE_XCVR     = 'Cisco-IOS-XE-transceiver-oper:transceiver-oper-data/transceiver'
XE_POE      = 'Cisco-IOS-XE-poe-oper:poe-oper-data/poe-port-detail'
XR_COUNTERS = 'Cisco-IOS-XR-infra-statsd-oper:infra-statistics/interfaces/interface/latest/generic-counters'
XR_CUMULATE = 'Cisco-IOS-XR-infra-statsd-oper:infra-statistics/interfaces/interface/generic-counters'
XR_RATE     = 'Cisco-IOS-XR-infra-statsd-oper:infra-statistics/interfaces/interface/latest/data-rate'
XR_CPU      = 'Cisco-IOS-XR-wdsysmon-fd-oper:system-monitoring/cpu-utilization'
XR_MEMORY   = 'Cisco-IOS-XR-nto-misc-oper:memory-summary/nodes/node/summary'
XR_BGP      = 'Cisco-IOS-XR-ipv4-bgp-oper:bgp/instances/instance/instance-active/default-vrf/neighbors/neighbor'
XR_OPTICS   = 'Cisco-IOS-XR-controller-optics-oper:optics-oper/optics-ports/optics-port/optics-info'
XR_ENV      = 'Cisco-IOS-XR-envmon-oper:environmental-monitoring/rack/nodes/node/sensor-types/sensor-type/sensor-names/sensor-name'


def indexed(key, name, cls, index, index_title, fields, graphs, requires=None):
	"""A query over the instances of a telemetry path, by the key tag the catalogue names."""
	q = {'key': key, 'name': name, 'class': cls, 'index': index, 'index_title': index_title, 'fields': fields, 'graphs': graphs}

	if requires:
		q['requires'] = requires

	return q


def traffic_graphs(prefix, rx_bytes, tx_bytes, rx_pkts=None, tx_pkts=None, errors=()):
	"""Traffic in bits, packets and errors of an interface counter path."""
	graphs = [{'key': prefix + '_traffic', 'name': 'Interface Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
		area(rx_bytes, C['in'], 'Inbound', CDEF_BITS), line1(tx_bytes, C['out'], 'Outbound', CDEF_BITS)]}]

	if rx_pkts:
		graphs.append({'key': prefix + '_packets', 'name': 'Interface Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
			area(rx_pkts, C['in'], 'Inbound'), line1(tx_pkts, C['out'], 'Outbound')]})

	if errors:
		colors = [C['red'], C['dorange'], C['purple'], C['pink'], C['yellow']]
		graphs.append({'key': prefix + '_errors', 'name': 'Interface Errors and Drops', 'gclass': 'net', 'label': 'per second', 'items': [
			line2(field, colors[n % len(colors)], label) if n < 2 else line1(field, colors[n % len(colors)], label) for n, (field, label) in enumerate(errors)]})

	return graphs


def bgp_graphs(prefix, prefixes, messages):
	return [
		{'key': prefix + '_prefixes', 'name': 'BGP Prefixes', 'gclass': 'net', 'label': 'prefixes', 'items': [
			line2(field, color, label) for (field, label), color in zip(prefixes, [C['green'], C['blue'], C['orange']])]},
		{'key': prefix + '_messages', 'name': 'BGP Messages', 'gclass': 'net', 'label': 'messages per second', 'items': [
			area(messages[0][0], C['in'], messages[0][1])] + [line1(field, color, label) for (field, label), color in zip(messages[1:], [C['out'], C['teal'], C['purple']])]},
	]


DEVICES += [
	{
		'key': 'otlp_host', 'name': 'OpenTelemetry Host', 'class': 'linux', 'provider': 'otlp', 'prefix': 'OpenTelemetry',
		'data': [
			{'key': 'memory', 'name': 'Memory', 'class': 'system.memory.usage', 'fields': ['used', 'free', 'buffered', 'cached'],
				'graphs': [{'key': 'memory', 'name': 'Memory Usage', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['blue'], 'Used'), stack('buffered', C['yellow'], 'Buffers'),
					stack('cached', C['green'], 'Cached'), stack('free', C['gray'], 'Free')]}]},
			{'key': 'uptime', 'name': 'Uptime', 'class': 'system.uptime', 'fields': ['value'],
				'graphs': [{'key': 'uptime', 'name': 'Uptime', 'gclass': 'system', 'label': 'days', 'items': [
					area('value', C['green'], 'Uptime', CDEF_DAYS)]}]},
		] + [
			{'key': 'load_' + period, 'name': 'Load Average ' + period, 'class': 'system.cpu.load_average.' + period, 'fields': ['value'],
				'graphs': [simple_graph('load', 'value', 'Load Average ' + period, 'load', C['blue'], period, 'system')]}
			for period in ('1m', '5m', '15m')
		],
		'queries': [
			indexed('cpu', 'CPU', 'system.cpu.time', 'cpu', 'CPU', ['user', 'system', 'wait', 'nice', 'interrupt', 'softirq', 'steal'], [
				{'key': 'cpu', 'name': 'CPU Usage', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('user', C['blue'], 'User', CDEF_MS_PERCENT), stack('system', C['red'], 'System', CDEF_MS_PERCENT),
					stack('wait', C['yellow'], 'Wait', CDEF_MS_PERCENT), stack('nice', C['green'], 'Nice', CDEF_MS_PERCENT),
					stack('interrupt', C['purple'], 'IRQ', CDEF_MS_PERCENT), stack('softirq', C['orange'], 'Soft IRQ', CDEF_MS_PERCENT),
					stack('steal', C['gray'], 'Steal', CDEF_MS_PERCENT)]}]),
			indexed('filesystem', 'Filesystem', 'system.filesystem.usage', 'mountpoint', 'Mount Point', ['used', 'free', 'reserved'], [
				{'key': 'space', 'name': 'Filesystem Usage', 'gclass': 'disk', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['blue'], 'Used'), stack('reserved', C['yellow'], 'Reserved'), stack('free', C['gray'], 'Free')]}]),
			indexed('disk', 'Disk I/O', 'system.disk.io', 'device', 'Disk', ['read', 'write'], [
				{'key': 'io', 'name': 'Disk I/O', 'gclass': 'disk', 'label': 'bytes per second', 'base': 1024, 'items': [
					area('read', C['in'], 'Read'), line1('write', C['out'], 'Write')]}]),
			indexed('network', 'Interface', 'system.network.io', 'device', 'Interface', ['receive', 'transmit'],
				traffic_graphs('network', 'receive', 'transmit')),
		],
	},
	{
		'key': 'cisco_iosxe', 'name': 'Cisco IOS XE Telemetry Device', 'class': 'switch', 'provider': 'cisco_mdt', 'stream_provider': 'telegraf',
		'prefix': 'Cisco IOS XE', 'min_default': 'U',
		'data': [],
		'queries': [
			indexed('xe_if_stats', 'Interface Statistics', XE_IF_STATS, 'name', 'Interface',
				['in_octets', 'out_octets', 'in_unicast_pkts', 'out_unicast_pkts', 'in_errors', 'out_errors', 'in_discards', 'out_discards', 'in_crc_errors'],
				traffic_graphs('xe_if_stats', 'in_octets', 'out_octets', 'in_unicast_pkts', 'out_unicast_pkts',
					[('in_errors', 'Errors In'), ('out_errors', 'Errors Out'), ('in_discards', 'Discards In'), ('out_discards', 'Discards Out'), ('in_crc_errors', 'CRC Errors')])),
			indexed('xe_if', 'Interfaces', XE_IF, 'name', 'Interface',
				['statistics/in_octets', 'statistics/out_octets_64', 'statistics/in_unicast_pkts', 'statistics/out_unicast_pkts', 'statistics/out_errors',
					'statistics/out_discards', 'statistics/in_crc_errors'],
				traffic_graphs('xe_if', 'statistics/in_octets', 'statistics/out_octets_64', 'statistics/in_unicast_pkts', 'statistics/out_unicast_pkts',
					[('statistics/out_errors', 'Errors Out'), ('statistics/out_discards', 'Discards Out'), ('statistics/in_crc_errors', 'CRC Errors')]),
				'statistics/in_octets'),
			single('xe_cpu', 'CPU', XE_CPU, ['five_seconds', 'one_minute', 'five_minutes'],
				[{'key': 'xe_cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'items': [
					area('five_seconds', C['blue'], '5 Seconds'), line2('one_minute', C['dorange'], '1 Minute'), line2('five_minutes', C['red'], '5 Minutes')]}]),
			indexed('xe_memory', 'Memory Pools', XE_MEMORY, 'name', 'Memory Pool', ['used_memory', 'free_memory', 'total_memory'],
				[{'key': 'xe_memory', 'name': 'Memory Pool', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used_memory', C['blue'], 'Used'), stack('free_memory', C['green'], 'Free'), line1('total_memory', C['slate'], 'Total')]}]),
			indexed('xe_env', 'Environment Sensors', XE_ENV, 'name', 'Sensor', ['current_reading', 'high_normal_threshold', 'high_critical_threshold'],
				[{'key': 'xe_env', 'name': 'Environment Sensor', 'gclass': 'health', 'label': 'reading', 'autoscale': 1, 'items': [
					line2('current_reading', C['blue'], 'Reading'), line1('high_normal_threshold', C['orange'], 'High Normal'),
					line1('high_critical_threshold', C['red'], 'High Critical')]}]),
			indexed('xe_transceiver', 'Transceivers', XE_XCVR, 'name', 'Transceiver', ['input_power/instant', 'output_power/instant', 'internal_temp', 'laser_bias_current/instant'],
				[{'key': 'xe_optical_power', 'name': 'Optical Power', 'gclass': 'net', 'label': 'dBm', 'autoscale': 1, 'items': [
					line2('input_power/instant', C['in'], 'Receive'), line2('output_power/instant', C['out'], 'Transmit')]},
				temperature_graph('xe_transceiver_temp', 'internal_temp', 'Transceiver Temperature')]),
			indexed('xe_bgp', 'BGP Neighbors', XE_BGP, 'neighbor_id', 'Neighbor',
				['installed_prefixes', 'prefix_activity/received/current_prefixes', 'prefix_activity/sent/current_prefixes',
					'bgp_neighbor_counters/received/updates', 'bgp_neighbor_counters/sent/updates', 'bgp_neighbor_counters/received/keepalives'],
				bgp_graphs('xe_bgp', [('installed_prefixes', 'Installed'), ('prefix_activity/received/current_prefixes', 'Received'), ('prefix_activity/sent/current_prefixes', 'Sent')],
					[('bgp_neighbor_counters/received/updates', 'Updates Received'), ('bgp_neighbor_counters/sent/updates', 'Updates Sent'),
						('bgp_neighbor_counters/received/keepalives', 'Keepalives Received')])),
			indexed('xe_poe', 'PoE Ports', XE_POE, 'intf_name', 'Port', ['power_used', 'power_admin_max'],
				[{'key': 'xe_poe', 'name': 'PoE Power', 'gclass': 'health', 'label': 'watts', 'items': [
					area('power_used', C['green'], 'Used'), line1('power_admin_max', C['slate'], 'Maximum')]}]),
		],
	},
	{
		'key': 'cisco_iosxr', 'name': 'Cisco IOS XR Telemetry Router', 'class': 'router', 'provider': 'cisco_mdt', 'stream_provider': 'telegraf',
		'prefix': 'Cisco IOS XR', 'min_default': 'U',
		'data': [],
		'queries': [
			indexed('xr_counters', 'Interface Counters', XR_COUNTERS, 'interface_name', 'Interface',
				['bytes_received', 'bytes_sent', 'packets_received', 'packets_sent', 'input_errors', 'output_errors', 'input_drops', 'output_drops', 'crc_errors'],
				traffic_graphs('xr_counters', 'bytes_received', 'bytes_sent', 'packets_received', 'packets_sent',
					[('input_errors', 'Errors In'), ('output_errors', 'Errors Out'), ('input_drops', 'Drops In'), ('output_drops', 'Drops Out'), ('crc_errors', 'CRC Errors')])),
			indexed('xr_counters_all', 'Interface Counters (Cumulative)', XR_CUMULATE, 'interface_name', 'Interface',
				['bytes_received', 'bytes_sent', 'packets_received', 'packets_sent', 'input_errors', 'output_errors', 'input_drops', 'output_drops', 'crc_errors'],
				traffic_graphs('xr_counters_all', 'bytes_received', 'bytes_sent', 'packets_received', 'packets_sent',
					[('input_errors', 'Errors In'), ('output_errors', 'Errors Out'), ('input_drops', 'Drops In'), ('output_drops', 'Drops Out'), ('crc_errors', 'CRC Errors')])),
			indexed('xr_rate', 'Interface Data Rates', XR_RATE, 'interface_name', 'Interface', ['input_data_rate', 'output_data_rate', 'bandwidth'],
				[{'key': 'xr_rate', 'name': 'Interface Data Rate', 'gclass': 'net', 'label': 'kbit/s', 'items': [
					area('input_data_rate', C['in'], 'Inbound'), line1('output_data_rate', C['out'], 'Outbound'), line1('bandwidth', C['slate'], 'Bandwidth')]}]),
			indexed('xr_cpu', 'CPU', XR_CPU, 'node_name', 'Node', ['total_cpu_one_minute', 'total_cpu_five_minute', 'total_cpu_fifteen_minute'],
				[{'key': 'xr_cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'items': [
					area('total_cpu_one_minute', C['blue'], '1 Minute'), line2('total_cpu_five_minute', C['dorange'], '5 Minutes'),
					line2('total_cpu_fifteen_minute', C['red'], '15 Minutes')]}]),
			indexed('xr_memory', 'Memory', XR_MEMORY, 'node_name', 'Node', ['ram_memory', 'free_physical_memory', 'free_application_memory'],
				[{'key': 'xr_memory', 'name': 'Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('free_physical_memory', C['green'], 'Free Physical'), line2('free_application_memory', C['teal'], 'Free Application'),
					line1('ram_memory', C['slate'], 'Total')]}]),
			indexed('xr_bgp', 'BGP Neighbors', XR_BGP, 'neighbor_address', 'Neighbor',
				['af_data/prefixes_accepted', 'af_data/prefixes_advertised', 'update_messages_in', 'update_messages_out', 'messages_received'],
				bgp_graphs('xr_bgp', [('af_data/prefixes_accepted', 'Accepted'), ('af_data/prefixes_advertised', 'Advertised')],
					[('update_messages_in', 'Updates Received'), ('update_messages_out', 'Updates Sent'), ('messages_received', 'All Messages Received')])),
			indexed('xr_optics', 'Optics', XR_OPTICS, 'name', 'Optics Port', ['total_rx_power', 'total_tx_power', 'temperature'],
				[{'key': 'xr_optical_power', 'name': 'Optical Power', 'gclass': 'net', 'label': 'dBm', 'autoscale': 1, 'items': [
					line2('total_rx_power', C['in'], 'Receive', CDEF_HUNDREDTHS), line2('total_tx_power', C['out'], 'Transmit', CDEF_HUNDREDTHS)]},
				{'key': 'xr_optics_temp', 'name': 'Optics Temperature', 'gclass': 'health', 'label': 'degrees', 'autoscale': 1, 'items': [
					line2('temperature', C['red'], 'Temperature', CDEF_HUNDREDTHS)]}]),
			indexed('xr_env', 'Environment Sensors', XR_ENV, 'name', 'Sensor', ['sensor_value', 'major_high_threshold', 'critical_high_threshold'],
				[{'key': 'xr_env', 'name': 'Environment Sensor', 'gclass': 'health', 'label': 'reading', 'autoscale': 1, 'items': [
					line2('sensor_value', C['blue'], 'Reading'), line1('major_high_threshold', C['orange'], 'Major High'),
					line1('critical_high_threshold', C['red'], 'Critical High')]}]),
		],
	},
	{
		'key': 'cisco_nxos', 'name': 'Cisco NX-OS Telemetry Switch', 'class': 'switch', 'provider': 'cisco_mdt', 'stream_provider': 'telegraf',
		'prefix': 'Cisco NX-OS', 'min_default': 'U',
		'data': [],
		'queries': [
			indexed('nx_intf', 'Interface Counters', 'sys/intf', 'dn', 'Counter Object', ['octets', 'ucastPkts', 'errors', 'discards'],
				[{'key': 'nx_intf_traffic', 'name': 'Interface Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [area('octets', C['in'], 'Traffic', CDEF_BITS)]},
				{'key': 'nx_intf_packets', 'name': 'Interface Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
					area('ucastPkts', C['in'], 'Unicast'), line2('errors', C['red'], 'Errors'), line1('discards', C['purple'], 'Discards')]}],
				'octets'),
			indexed('nx_cpu', 'CPU', 'sys/procsys', 'dn', 'Object', ['user', 'kernel', 'idle'],
				[{'key': 'nx_cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('user', C['blue'], 'User'), stack('kernel', C['red'], 'Kernel'), stack('idle', C['gray'], 'Idle')]}], 'user'),
			indexed('nx_memory', 'Memory', 'sys/procsys', 'dn', 'Object', ['curr', 'total'],
				[{'key': 'nx_memory', 'name': 'Memory', 'gclass': 'mem', 'label': 'kilobytes', 'base': 1024, 'items': [
					area('curr', C['blue'], 'Current'), line1('total', C['slate'], 'Total')]}], 'curr'),
			indexed('nx_temperature', 'Temperature Sensors', 'sys/ch', 'dn', 'Sensor', ['tempValue', 'majorThresh', 'minorThresh'],
				[{'key': 'nx_temperature', 'name': 'Temperature', 'gclass': 'health', 'label': 'degrees', 'autoscale': 1, 'items': [
					line2('tempValue', C['red'], 'Temperature'), line1('minorThresh', C['orange'], 'Minor'), line1('majorThresh', C['purple'], 'Major')]}],
				'tempValue'),
			indexed('nx_fans', 'Fans', 'sys/ch', 'dn', 'Fan', ['speedInRpm'],
				[{'key': 'nx_fans', 'name': 'Fan Speed', 'gclass': 'health', 'label': 'rpm', 'items': [area('speedInRpm', C['teal'], 'Speed')]}], 'speedInRpm'),
			indexed('nx_power', 'Power Supplies', 'sys/ch', 'dn', 'Power Supply', ['pIn', 'pOut'],
				[{'key': 'nx_power', 'name': 'Power Supply', 'gclass': 'health', 'label': 'watts', 'items': [
					area('pOut', C['green'], 'Output'), line2('pIn', C['orange'], 'Input')]}], 'pOut'),
			indexed('nx_bgp', 'BGP Peers', 'sys/bgp', 'dn', 'Peer', ['acceptedPaths', 'pfxSent', 'updateRcvd', 'updateSent', 'msgRcvd'],
				bgp_graphs('nx_bgp', [('acceptedPaths', 'Accepted'), ('pfxSent', 'Sent')],
					[('updateRcvd', 'Updates Received'), ('updateSent', 'Updates Sent'), ('msgRcvd', 'All Messages Received')]), 'msgRcvd|acceptedPaths'),
			single('nx_resources', 'System Resources', 'show system resources',
				['cpu_state_user', 'cpu_state_kernel', 'memory_usage_used', 'memory_usage_free', 'load_avg_1min', 'load_avg_5min', 'load_avg_15min'],
				[{'key': 'nx_resources_cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'items': [
					area('cpu_state_user', C['blue'], 'User'), stack('cpu_state_kernel', C['red'], 'Kernel')]},
				{'key': 'nx_resources_memory', 'name': 'Memory', 'gclass': 'mem', 'label': 'kilobytes', 'base': 1024, 'items': [
					area('memory_usage_used', C['blue'], 'Used'), stack('memory_usage_free', C['green'], 'Free')]},
				{'key': 'nx_resources_load', 'name': 'Load Average', 'gclass': 'system', 'label': 'processes in the run queue', 'items': [
					area('load_avg_1min', C['yellow'], '1 Minute'), line2('load_avg_5min', C['dorange'], '5 Minute'), line2('load_avg_15min', C['red'], '15 Minute')]}]),
		],
	},
]

# --------------------------------------------------------------------------
# OpenConfig over gNMI: the gNMI Gateways' data, stored under the
# openconfig_gnmi provider, named as Telegraf's gnmi input names it.  The
# templates are vendor neutral: any router or switch that streams these
# OpenConfig paths graphs the same way.  Everything is a data query or a
# single class, so a device graphs only the paths it streams.
# --------------------------------------------------------------------------

DEVICES += [
	{
		'key': 'openconfig_gnmi', 'name': 'OpenConfig gNMI Device', 'class': 'router', 'provider': 'openconfig_gnmi', 'stream_provider': 'openconfig_gnmi',
		'prefix': 'OpenConfig', 'min_default': 'U',
		'data': [
			{'key': 'oc_memory', 'name': 'Memory', 'class': 'memory', 'fields': ['used', 'free', 'reserved', 'physical'],
				'graphs': [{'key': 'oc_memory', 'name': 'Memory Usage', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used', C['blue'], 'Used'), stack('reserved', C['yellow'], 'Reserved'), stack('free', C['gray'], 'Free'),
					line1('physical', C['slate'], 'Total')]}]},
		],
		'queries': [
			indexed('oc_interfaces', 'Interfaces', 'ifcounters', 'name', 'Interface',
				['in_octets', 'out_octets', 'in_unicast_pkts', 'out_unicast_pkts', 'in_errors', 'out_errors', 'in_discards', 'out_discards', 'in_fcs_errors'],
				traffic_graphs('oc_interfaces', 'in_octets', 'out_octets', 'in_unicast_pkts', 'out_unicast_pkts',
					[('in_errors', 'Errors In'), ('out_errors', 'Errors Out'), ('in_discards', 'Discards In'), ('out_discards', 'Discards Out'), ('in_fcs_errors', 'FCS Errors')]),
				'in_octets'),
			indexed('oc_interface_casts', 'Interface Multicast and Broadcast', 'ifcounters', 'name', 'Interface',
				['in_multicast_pkts', 'out_multicast_pkts', 'in_broadcast_pkts', 'out_broadcast_pkts'],
				[{'key': 'oc_interface_casts', 'name': 'Interface Multicast and Broadcast Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
					area('in_multicast_pkts', C['in'], 'Multicast In'), line1('out_multicast_pkts', C['out'], 'Multicast Out'),
					line1('in_broadcast_pkts', C['purple'], 'Broadcast In'), line1('out_broadcast_pkts', C['orange'], 'Broadcast Out')]}],
				'in_multicast_pkts'),
			indexed('oc_ethernet', 'Ethernet Errors', 'ethernet_counters', 'name', 'Interface',
				['in_crc_errors', 'in_fragment_frames', 'in_jabber_frames', 'in_oversize_frames', 'in_undersize_frames', 'fec_corrected_blocks', 'fec_uncorrectable_blocks'],
				[{'key': 'oc_ethernet_errors', 'name': 'Ethernet Errors', 'gclass': 'net', 'label': 'per second', 'items': [
					line2('in_crc_errors', C['red'], 'CRC Errors'), line2('in_fragment_frames', C['dorange'], 'Fragments'), line1('in_jabber_frames', C['purple'], 'Jabbers'),
					line1('in_oversize_frames', C['pink'], 'Oversize'), line1('in_undersize_frames', C['yellow'], 'Undersize')]},
				{'key': 'oc_ethernet_fec', 'name': 'Ethernet FEC Blocks', 'gclass': 'net', 'label': 'blocks per second', 'items': [
					area('fec_corrected_blocks', C['green'], 'Corrected'), line2('fec_uncorrectable_blocks', C['red'], 'Uncorrectable')]}],
				# An interface reporting only FEC, or only some error counters, still gets its graphs
				'in_crc_errors|in_fragment_frames|in_jabber_frames|in_oversize_frames|in_undersize_frames|fec_corrected_blocks|fec_uncorrectable_blocks'),
			indexed('oc_cpu', 'CPU', 'cpu', 'index', 'CPU',
				['user/instant', 'kernel/instant', 'wait/instant', 'nice/instant', 'hardware_interrupt/instant', 'software_interrupt/instant', 'total/instant'],
				[{'key': 'oc_cpu', 'name': 'CPU Usage', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('user/instant', C['blue'], 'User'), stack('kernel/instant', C['red'], 'System'), stack('wait/instant', C['yellow'], 'Wait'),
					stack('nice/instant', C['green'], 'Nice'), stack('hardware_interrupt/instant', C['purple'], 'IRQ'),
					stack('software_interrupt/instant', C['orange'], 'Soft IRQ'), line2('total/instant', C['slate'], 'Total')]}],
				'total/instant'),
			indexed('oc_temperature', 'Temperature Sensors', 'temperature', 'name', 'Component', ['instant', 'max', 'alarm_threshold'],
				[{'key': 'oc_temperature', 'name': 'Temperature', 'gclass': 'health', 'label': 'degrees', 'autoscale': 1, 'items': [
					line2('instant', C['red'], 'Temperature'), line1('max', C['orange'], 'Maximum'), line1('alarm_threshold', C['purple'], 'Alarm Threshold')]}],
				'instant'),
			indexed('oc_power_supply', 'Power Supplies', 'power_supply', 'name', 'Power Supply', ['output_power', 'capacity', 'input_voltage', 'output_current'],
				[{'key': 'oc_power_supply', 'name': 'Power Supply', 'gclass': 'health', 'label': 'watts', 'items': [
					area('output_power', C['green'], 'Output'), line1('capacity', C['slate'], 'Capacity')]}],
				'output_power'),
			indexed('oc_fans', 'Fans', 'fan', 'name', 'Fan', ['speed'],
				[{'key': 'oc_fans', 'name': 'Fan Speed', 'gclass': 'health', 'label': 'rpm', 'items': [area('speed', C['teal'], 'Speed')]}],
				'speed'),
			indexed('oc_optics', 'Optical Channels', 'transceiver_channel', 'name', 'Channel',
				['input_power/instant', 'output_power/instant', 'laser_bias_current/instant', 'laser_temperature/instant'],
				[{'key': 'oc_optical_power', 'name': 'Optical Power', 'gclass': 'net', 'label': 'dBm', 'autoscale': 1, 'items': [
					line2('input_power/instant', C['in'], 'Receive'), line2('output_power/instant', C['out'], 'Transmit')]},
				{'key': 'oc_laser_bias', 'name': 'Laser Bias Current', 'gclass': 'net', 'label': 'mA', 'autoscale': 1, 'items': [
					line2('laser_bias_current/instant', C['blue'], 'Bias Current')]}],
				'input_power/instant|output_power/instant'),
			indexed('oc_bgp_neighbors', 'BGP Neighbors', 'bgp_neighbor', 'neighbor_address', 'Neighbor',
				['messages/received/UPDATE', 'messages/sent/UPDATE', 'messages/received/NOTIFICATION', 'messages/sent/NOTIFICATION', 'established_transitions'],
				[{'key': 'oc_bgp_messages', 'name': 'BGP Messages', 'gclass': 'net', 'label': 'messages per second', 'items': [
					area('messages/received/UPDATE', C['in'], 'Updates Received'), line1('messages/sent/UPDATE', C['out'], 'Updates Sent'),
					line1('messages/received/NOTIFICATION', C['red'], 'Notifications Received'), line1('messages/sent/NOTIFICATION', C['purple'], 'Notifications Sent')]},
				{'key': 'oc_bgp_transitions', 'name': 'BGP Session Flaps', 'gclass': 'net', 'label': 'per second', 'items': [
					line2('established_transitions', C['red'], 'Established Transitions')]}],
				'messages/received/UPDATE'),
			indexed('oc_bgp_prefixes', 'BGP Prefixes', 'bgp_prefixes', 'neighbor_address', 'Neighbor and Address Family', ['received', 'sent', 'installed'],
				[{'key': 'oc_bgp_prefixes', 'name': 'BGP Prefixes', 'gclass': 'net', 'label': 'prefixes', 'items': [
					line2('received', C['green'], 'Received'), line2('installed', C['blue'], 'Installed'), line2('sent', C['orange'], 'Sent')]}],
				'received'),
		],
	},
]


# Application data queries that both Telegraf Device Templates carry.  A query
# whose application does not report finds no instances and makes no graphs.
APPS = {
	'key': 'telegraf_apps', 'provider': 'telegraf', 'prefix': 'Telegraf',
	'data': [],
	'queries': [
		{'key': 'nginx', 'name': 'Nginx', 'class': 'nginx', 'index': 'server', 'index_title': 'Server',
			'fields': ['requests', 'accepts', 'handled', 'active', 'reading', 'writing', 'waiting'],
			'graphs': [
				{'key': 'nginx_requests', 'name': 'Nginx Requests', 'gclass': 'http', 'label': 'per second', 'items': [
					area('requests', C['blue'], 'Requests'), line2('accepts', C['green'], 'Accepted Connections'), line1('handled', C['slate'], 'Handled Connections')]},
				{'key': 'nginx_connections', 'name': 'Nginx Connections', 'gclass': 'http', 'label': 'connections', 'items': [
					area('reading', C['in'], 'Reading'), stack('writing', C['out'], 'Writing'), stack('waiting', C['gray'], 'Waiting'),
					line1('active', C['slate'], 'Active')]}]},
		{'key': 'mysql', 'name': 'MySQL', 'class': 'mysql', 'index': 'server', 'index_title': 'Server',
			'fields': ['com_select', 'com_insert', 'com_update', 'com_delete', 'questions', 'slow_queries', 'threads_connected', 'threads_running',
				'bytes_received', 'bytes_sent', 'innodb_buffer_pool_pages_data', 'innodb_buffer_pool_pages_free', 'innodb_buffer_pool_read_requests',
				'innodb_buffer_pool_reads', 'aborted_connects'],
			'graphs': [
				{'key': 'mysql_commands', 'name': 'MySQL Commands', 'gclass': 'mysql', 'label': 'per second', 'items': [
					area('com_select', C['blue'], 'Select'), stack('com_insert', C['green'], 'Insert'), stack('com_update', C['yellow'], 'Update'),
					stack('com_delete', C['red'], 'Delete'), line1('questions', C['slate'], 'Questions')]},
				{'key': 'mysql_threads', 'name': 'MySQL Threads', 'gclass': 'mysql', 'label': 'threads', 'items': [
					area('threads_running', C['dorange'], 'Running'), line2('threads_connected', C['blue'], 'Connected')]},
				{'key': 'mysql_traffic', 'name': 'MySQL Traffic', 'gclass': 'mysql', 'label': 'bits per second', 'items': [
					area('bytes_received', C['in'], 'Received', CDEF_BITS), line1('bytes_sent', C['out'], 'Sent', CDEF_BITS)]},
				{'key': 'mysql_buffer_pool', 'name': 'MySQL InnoDB Buffer Pool', 'gclass': 'mysql', 'label': 'pages', 'items': [
					area('innodb_buffer_pool_pages_data', C['blue'], 'Data'), stack('innodb_buffer_pool_pages_free', C['gray'], 'Free')]},
				{'key': 'mysql_buffer_reads', 'name': 'MySQL InnoDB Buffer Pool Reads', 'gclass': 'mysql', 'label': 'per second', 'items': [
					area('innodb_buffer_pool_read_requests', C['green'], 'Logical Reads'), line2('innodb_buffer_pool_reads', C['red'], 'Disk Reads')]},
				{'key': 'mysql_problems', 'name': 'MySQL Slow Queries and Aborted Connects', 'gclass': 'mysql', 'label': 'per second', 'items': [
					line2('slow_queries', C['dorange'], 'Slow Queries'), line2('aborted_connects', C['red'], 'Aborted Connects')]}]},
		{'key': 'redis', 'name': 'Redis', 'class': 'redis', 'index': 'server', 'index_title': 'Server',
			'inputs': [('port', 'Port', 'tag:port')],
			'fields': ['clients', 'blocked_clients', 'used_memory', 'used_memory_rss', 'instantaneous_ops_per_sec', 'keyspace_hits', 'keyspace_misses',
				'evicted_keys', 'expired_keys', 'total_net_input_bytes', 'total_net_output_bytes'],
			'graphs': [
				{'key': 'redis_clients', 'name': 'Redis Clients', 'gclass': 'unspecified', 'label': 'clients', 'items': [
					area('clients', C['blue'], 'Connected'), line2('blocked_clients', C['red'], 'Blocked')]},
				{'key': 'redis_memory', 'name': 'Redis Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
					area('used_memory', C['blue'], 'Used'), line2('used_memory_rss', C['dorange'], 'Resident')]},
				{'key': 'redis_ops', 'name': 'Redis Operations', 'gclass': 'unspecified', 'label': 'operations per second', 'items': [
					area('instantaneous_ops_per_sec', C['green'], 'Operations')]},
				{'key': 'redis_hits', 'name': 'Redis Keyspace Hits and Misses', 'gclass': 'unspecified', 'label': 'lookups per second', 'items': [
					area('keyspace_hits', C['green'], 'Hits'), stack('keyspace_misses', C['red'], 'Misses')]},
				{'key': 'redis_keys_gone', 'name': 'Redis Evictions and Expirations', 'gclass': 'unspecified', 'label': 'keys per second', 'items': [
					line2('evicted_keys', C['red'], 'Evicted'), line2('expired_keys', C['yellow'], 'Expired')]},
				{'key': 'redis_traffic', 'name': 'Redis Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
					area('total_net_input_bytes', C['in'], 'Input', CDEF_BITS), line1('total_net_output_bytes', C['out'], 'Output', CDEF_BITS)]}]},
		{'key': 'redis_keyspace', 'name': 'Redis Keyspace', 'class': 'redis_keyspace', 'index': 'database', 'index_title': 'Database',
			'fields': ['keys', 'expires'],
			'graphs': [{'key': 'redis_keys', 'name': 'Redis Keys', 'gclass': 'unspecified', 'label': 'keys', 'items': [
				area('keys', C['blue'], 'Keys'), line2('expires', C['yellow'], 'With Expiry')]}]},
		{'key': 'docker_cpu', 'name': 'Container CPU', 'class': 'docker_container_cpu', 'index': 'container_name', 'index_title': 'Container',
			'inputs': [('container_image', 'Image', 'tag:container_image'), ('container_version', 'Image Version', 'tag:container_version')],
			'fields': ['usage_percent'],
			'graphs': [{'key': 'docker_cpu', 'name': 'Container CPU', 'gclass': 'cpu', 'label': 'percent of one CPU', 'items': [
				area('usage_percent', C['blue'], 'CPU')]}]},
		{'key': 'docker_mem', 'name': 'Container Memory', 'class': 'docker_container_mem', 'index': 'container_name', 'index_title': 'Container',
			'inputs': [('container_image', 'Image', 'tag:container_image'), ('container_version', 'Image Version', 'tag:container_version')],
			'fields': ['usage', 'limit', 'usage_percent'],
			'graphs': [{'key': 'docker_mem', 'name': 'Container Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
				area('usage', C['blue'], 'Used'), line1('limit', C['slate'], 'Limit')]}]},
		{'key': 'docker_net', 'name': 'Container Network', 'class': 'docker_container_net', 'index': 'container_name', 'index_title': 'Container',
			'inputs': [('container_image', 'Image', 'tag:container_image'), ('container_version', 'Image Version', 'tag:container_version')],
			'fields': ['rx_bytes', 'tx_bytes', 'rx_packets', 'tx_packets', 'rx_errors', 'tx_errors', 'rx_dropped', 'tx_dropped'],
			'graphs': [
				{'key': 'docker_net_traffic', 'name': 'Container Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
					area('rx_bytes', C['in'], 'Inbound', CDEF_BITS), line1('tx_bytes', C['out'], 'Outbound', CDEF_BITS)]},
				{'key': 'docker_net_packets', 'name': 'Container Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
					area('rx_packets', C['in'], 'Inbound'), line1('tx_packets', C['out'], 'Outbound'),
					line2('rx_errors', C['red'], 'Errors In'), line2('tx_errors', C['dorange'], 'Errors Out'),
					line1('rx_dropped', C['purple'], 'Drops In'), line1('tx_dropped', C['pink'], 'Drops Out')]}]},
		{'key': 'docker_blkio', 'name': 'Container Block I/O', 'class': 'docker_container_blkio', 'index': 'container_name', 'index_title': 'Container',
			'inputs': [('container_image', 'Image', 'tag:container_image'), ('container_version', 'Image Version', 'tag:container_version')],
			'fields': ['io_service_bytes_recursive_read', 'io_service_bytes_recursive_write', 'io_serviced_recursive_read', 'io_serviced_recursive_write'],
			'graphs': [
				{'key': 'docker_blkio_bytes', 'name': 'Container Disk Throughput', 'gclass': 'diskio', 'label': 'bytes per second', 'base': 1024, 'items': [
					area('io_service_bytes_recursive_read', C['in'], 'Read'), line2('io_service_bytes_recursive_write', C['out'], 'Write')]},
				{'key': 'docker_blkio_ops', 'name': 'Container Disk Operations', 'gclass': 'diskio', 'label': 'operations per second', 'items': [
					area('io_serviced_recursive_read', C['in'], 'Reads'), line2('io_serviced_recursive_write', C['out'], 'Writes')]}]},
	],
}


# --------------------------------------------------------------------------
# MariaDB/MySQL servers.  A Telegraf agent on a database server sends its host
# metrics and its mysql input together, so the Device Template carries the
# Telegraf Linux Host's templates ('include') and the application queries
# besides the database graphs.  Telegraf's mysql input with metric_version = 2
# sends SHOW GLOBAL STATUS as the mysql class and, with gather_innodb_metrics
# and the PROCESS privilege, INFORMATION_SCHEMA.INNODB_METRICS as mysql_innodb.
# Status variables differ between MariaDB and MySQL; a graph is only made
# where one of its fields arrives, so a graph of the other flavor's fields
# stays away.  The graphs complement the six graphs of the Telegraf - MySQL
# application query, which they do not repeat.
# --------------------------------------------------------------------------

def mysql_query(key, name, cls, fields, graphs, requires=None):
	q = {'key': key, 'name': name, 'class': cls, 'index': 'server', 'index_title': 'Server', 'fields': fields, 'graphs': graphs}

	if requires:
		q['requires'] = requires

	return q


def mysql_graph(key, name, label, items, **settings):
	graph = {'key': key, 'name': name, 'gclass': 'mysql', 'label': label, 'items': items}
	graph.update(settings)

	return graph


# Colors in order for graphs of many series, such as the command counters
PALETTE = ['blue', 'green', 'yellow', 'red', 'purple', 'teal', 'dorange', 'slate', 'pink', 'gray', 'in', 'out', 'orange']


def stacked(series, cdef=None):
	"""An area and stacked areas of (field, label) pairs, for rates that add up."""
	return [(area if i == 0 else stack)(field, C[PALETTE[i]], label, cdef) for i, (field, label) in enumerate(series)]


def lines(series, cdef=None):
	"""Lines of (field, label) pairs, for values that do not add up."""
	return [line1(field, C[PALETTE[i]], label, cdef) for i, (field, label) in enumerate(series)]


def com(names):
	"""Command counter (field, label) pairs: com_create_table is Create Table."""
	return [('com_' + n, n.replace('_', ' ').title().replace('Db', 'Database').replace('Sql', 'SQL').replace('Xa ', 'XA ')) for n in names]


def mysql_fields(graphs):
	"""The fields of a query's graphs, in order and once each."""
	fields = []

	for graph in graphs:
		for item in graph['items']:
			if item[1] not in fields:
				fields.append(item[1])

	return fields


def mysql_detail(key, name, cls, graphs, requires=None):
	return mysql_query(key, name, cls, mysql_fields(graphs), graphs, requires)


# More of SHOW GLOBAL STATUS and INNODB_METRICS, a query per subject.  These
# are queries of their own rather than more fields of the queries above, so
# data sources already made keep their RRD files as they are.  SHOW GLOBAL
# STATUS is the source of what both report, since every server sends it while
# mysql_innodb needs the PROCESS privilege; mysql_innodb is graphed for what
# only it reports.  Graphs of features a server does not use stay flat.
MYSQL_DETAIL = [
	mysql_detail('mysql_statements', 'MySQL Statements and Rows', 'mysql', [
		mysql_graph('mysql_queries', 'MySQL Queries', 'per second', [
			area('queries', C['blue'], 'Statements'), line2('empty_queries', C['yellow'], 'Empty Results'),
			line1('max_statement_time_exceeded', C['red'], 'Over max_statement_time')]),
		mysql_graph('mysql_rows', 'MySQL Rows Read and Sent', 'rows per second', [
			area('rows_read', C['green'], 'Read'), line2('rows_sent', C['blue'], 'Sent'), line1('rows_tmp_read', C['dorange'], 'Temporary Tables Read')]),
		mysql_graph('mysql_scan_writes', 'MySQL Scanning Updates and Deletes', 'per second', [
			line2('update_scan', C['yellow'], 'Updates Scanning a Table'), line2('delete_scan', C['red'], 'Deletes Scanning a Table')]),
		mysql_graph('mariadb_optimizer', 'MariaDB Optimizer Activity', 'per second', [
			area('subquery_cache_hit', C['green'], 'Subquery Cache Hits'), line2('subquery_cache_miss', C['red'], 'Subquery Cache Misses'),
			line1('sort_priority_queue_sorts', C['blue'], 'Priority Queue Sorts'),
			line1('optimizer_join_prefixes_check_calls', C['purple'], 'Join Prefix Checks')]),
		mysql_graph('mysql_stored_executions', 'MySQL Triggers, Events and Views', 'per second', [
			area('executed_triggers', C['blue'], 'Triggers Run'), line2('executed_events', C['green'], 'Events Run'),
			line1('opened_views', C['dorange'], 'Views Opened')])]),
	mysql_detail('mysql_prepared', 'MySQL Prepared Statements', 'mysql', [
		mysql_graph('mysql_prepared_count', 'MySQL Prepared Statements Allocated', 'statements', [
			area('prepared_stmt_count', C['blue'], 'Allocated')]),
		mysql_graph('mysql_prepared_activity', 'MySQL Prepared Statement Fetches and Resets', 'per second',
			stacked(com(['stmt_fetch', 'stmt_reset', 'stmt_reprepare', 'stmt_send_long_data']) + [('resultset_metadata_skipped', 'Metadata Skipped')])),
		mysql_graph('mysql_sql_prepare', 'MySQL SQL PREPARE and EXECUTE', 'per second',
			stacked(com(['prepare_sql', 'execute_sql', 'dealloc_sql', 'execute_immediate'])))]),
	mysql_detail('mysql_schema_commands', 'MySQL Schema Commands', 'mysql', [
		mysql_graph('mysql_table_commands', 'MySQL Table Definition Commands', 'per second',
			stacked(com(['create_table', 'alter_table', 'drop_table', 'rename_table', 'truncate', 'create_index', 'drop_index',
				'create_temporary_table', 'drop_temporary_table', 'alter_tablespace']))),
		mysql_graph('mysql_database_commands', 'MySQL Database, View and Sequence Commands', 'per second',
			stacked(com(['create_db', 'alter_db', 'alter_db_upgrade', 'drop_db', 'create_view', 'drop_view', 'create_sequence', 'alter_sequence',
				'drop_sequence', 'create_server', 'alter_server', 'drop_server']))),
		mysql_graph('mysql_routine_commands', 'MySQL Procedure and Function Commands', 'per second',
			stacked(com(['create_procedure', 'alter_procedure', 'drop_procedure', 'create_function', 'alter_function', 'drop_function', 'create_udf',
				'create_package', 'create_package_body', 'drop_package', 'drop_package_body', 'compound_sql']))),
		mysql_graph('mysql_trigger_commands', 'MySQL Trigger and Event Commands', 'per second',
			stacked(com(['create_trigger', 'drop_trigger', 'create_event', 'alter_event', 'drop_event'])))]),
	mysql_detail('mysql_admin_commands', 'MySQL Administrative Commands', 'mysql', [
		mysql_graph('mysql_session_commands', 'MySQL Session Commands', 'per second',
			stacked(com(['set_option', 'change_db', 'admin_commands', 'do', 'empty_query', 'kill', 'help']))),
		mysql_graph('mysql_handler_commands', 'MySQL HANDLER, Diagnostics and Signal Commands', 'per second',
			stacked(com(['ha_open', 'ha_read', 'ha_close', 'get_diagnostics', 'signal', 'resignal', 'multi']))),
		mysql_graph('mysql_lock_commands', 'MySQL Lock and Savepoint Commands', 'per second',
			stacked(com(['lock_tables', 'unlock_tables', 'backup_lock', 'backup', 'savepoint', 'release_savepoint', 'rollback_to_savepoint']))),
		mysql_graph('mysql_xa_commands', 'MySQL XA Transaction Commands', 'per second',
			stacked(com(['xa_start', 'xa_end', 'xa_prepare', 'xa_commit', 'xa_rollback', 'xa_recover']))),
		mysql_graph('mysql_maintenance_commands', 'MySQL Table Maintenance Commands', 'per second',
			stacked(com(['analyze', 'check', 'checksum', 'optimize', 'repair', 'flush', 'assign_to_keycache', 'preload_keys']))),
		mysql_graph('mysql_account_commands', 'MySQL Account Commands', 'per second',
			stacked(com(['create_user', 'alter_user', 'drop_user', 'rename_user', 'grant', 'revoke', 'revoke_all', 'create_role', 'drop_role',
				'grant_role', 'revoke_role']))),
		mysql_graph('mysql_server_commands', 'MySQL Replication and Server Commands', 'per second',
			stacked(com(['change_master', 'start_slave', 'stop_slave', 'start_all_slaves', 'stop_all_slaves', 'purge', 'purge_before_date', 'binlog',
				'reset', 'install_plugin', 'uninstall_plugin', 'shutdown']) + [('opened_plugin_libraries', 'Plugin Libraries Opened')]))]),
	mysql_detail('mysql_show_commands', 'MySQL Show Commands', 'mysql', [
		mysql_graph('mysql_show_status_commands', 'MySQL Show Status Commands', 'per second',
			stacked(com(['show_status', 'show_variables', 'show_processlist', 'show_engine_status', 'show_engine_logs', 'show_engine_mutex',
				'show_slave_status', 'show_binlog_status', 'show_slave_hosts', 'show_warnings', 'show_errors', 'show_explain', 'show_analyze']))),
		mysql_graph('mysql_show_schema_commands', 'MySQL Show Schema Commands', 'per second',
			stacked(com(['show_databases', 'show_tables', 'show_fields', 'show_keys', 'show_table_status', 'show_open_tables', 'show_create_db',
				'show_create_table', 'show_triggers', 'show_create_trigger', 'show_events', 'show_create_event']))),
		mysql_graph('mysql_show_routine_commands', 'MySQL Show Account and Routine Commands', 'per second',
			stacked(com(['show_grants', 'show_create_user', 'show_privileges', 'show_procedure_status', 'show_function_status', 'show_create_proc',
				'show_create_func', 'show_package_status', 'show_package_body_status', 'show_create_package', 'show_create_package_body',
				'show_create_server']))),
		mysql_graph('mysql_show_server_commands', 'MySQL Show Server Commands', 'per second',
			stacked(com(['show_binlogs', 'show_binlog_events', 'show_relaylog_events', 'show_plugins', 'show_storage_engines', 'show_charsets',
				'show_collations', 'show_authors', 'show_contributors', 'show_generic', 'show_profile', 'show_profiles'])))]),
	mysql_detail('mysql_accounts', 'MySQL Accounts and Privileges', 'mysql', [
		mysql_graph('mysql_acl', 'MySQL Accounts and Privileges', 'entries', lines([
			('acl_users', 'Users'), ('acl_roles', 'Roles'), ('acl_role_grants', 'Role Grants'), ('acl_proxy_users', 'Proxy Users'),
			('acl_database_grants', 'Database Grants'), ('acl_table_grants', 'Table Grants'), ('acl_column_grants', 'Column Grants'),
			('acl_procedure_grants', 'Procedure Grants'), ('acl_function_grants', 'Function Grants'),
			('acl_package_spec_grants', 'Package Grants'), ('acl_package_body_grants', 'Package Body Grants')]))]),
	mysql_detail('mysql_handler_detail', 'MySQL Handler Detail', 'mysql', [
		mysql_graph('mysql_tmp_handlers', 'MySQL Temporary Table Handlers', 'rows per second', [
			area('handler_tmp_write', C['green'], 'Write'), stack('handler_tmp_update', C['yellow'], 'Update'),
			stack('handler_tmp_delete', C['red'], 'Delete')]),
		mysql_graph('mysql_icp', 'MySQL Index Condition Pushdown', 'per second', [
			area('handler_icp_attempts', C['blue'], 'Attempts'), line2('handler_icp_match', C['green'], 'Matches')]),
		mysql_graph('mysql_mrr', 'MySQL Multi-Range Reads', 'per second', [
			area('handler_mrr_init', C['blue'], 'Scans Started'), line2('handler_mrr_key_refills', C['dorange'], 'Key Buffer Refills'),
			line2('handler_mrr_rowid_refills', C['red'], 'Rowid Buffer Refills')]),
		mysql_graph('mysql_other_handlers', 'MySQL Other Handlers', 'per second', lines([
			('handler_external_lock', 'External Locks'), ('handler_read_retry', 'Read Retries'),
			('handler_read_rnd_deleted', 'Deleted Rows Skipped'), ('handler_discover', 'Table Discoveries')]))]),
	mysql_detail('mysql_connection_detail', 'MySQL Connection and Thread Detail', 'mysql', [
		mysql_graph('mysql_connection_errors', 'MySQL Connection Errors', 'per second', lines([
			('connection_errors_accept', 'accept() Errors'), ('connection_errors_select', 'select() Errors'),
			('connection_errors_peer_address', 'Peer Address Errors'), ('connection_errors_tcpwrap', 'TCP Wrapper Refusals'),
			('aborted_connects_preauth', 'Aborted Before Authentication'), ('slow_launch_threads', 'Slow Thread Launches')])),
		mysql_graph('mysql_thread_pool', 'MySQL Thread Pool', 'threads', [
			area('threadpool_threads', C['blue'], 'Threads'), line2('threadpool_idle_threads', C['green'], 'Idle')]),
		mysql_graph('mysql_delayed_rows', 'MySQL Delayed Insert Rows', 'rows per second', [
			area('delayed_writes', C['green'], 'Written'), line2('delayed_errors', C['red'], 'Errors')]),
		mysql_graph('mysql_delayed_queue', 'MySQL Delayed Insert Queue', 'count', [
			area('not_flushed_delayed_rows', C['yellow'], 'Rows Waiting'), line2('delayed_insert_threads', C['blue'], 'Handler Threads')])]),
	mysql_detail('mysql_server_detail', 'MySQL Server Detail', 'mysql', [
		mysql_graph('mysql_uptime', 'MySQL Uptime', 'days', [
			area('uptime', C['teal'], 'Since Start', CDEF_DAYS), line2('uptime_since_flush_status', C['blue'], 'Since FLUSH STATUS', CDEF_DAYS)]),
		mysql_graph('mariadb_time', 'MariaDB Query, Busy and CPU Time', 'seconds per second', [
			area('query_time', C['blue'], 'Query Time', CDEF_THOUSANDTHS), line2('busy_time', C['dorange'], 'Busy Time', CDEF_THOUSANDTHS),
			line2('cpu_time', C['red'], 'CPU Time', CDEF_THOUSANDTHS)]),
		mysql_graph('mariadb_tmp_space', 'MariaDB Temporary Space', 'bytes', [
			area('tmp_space_used', C['blue'], 'Used'), line2('max_tmp_space_used', C['red'], 'Most Used')], base=1024),
		mysql_graph('mariadb_initial_memory', 'MariaDB Memory Used at Startup', 'bytes', [
			area('memory_used_initial', C['teal'], 'Memory Used at Startup')], base=1024),
		mysql_graph('mysql_syncs', 'MySQL File Syncs', 'per second', [
			area('syncs', C['blue'], 'my_sync() Calls'), line2('aria_transaction_log_syncs', C['dorange'], 'Aria Log Syncs')]),
		mysql_graph('mysql_multi_engine', 'MySQL Multi-Engine Transactions', 'per second', lines([
			('transactions_multi_engine', 'Multi-Engine'), ('rpl_transactions_multi_engine', 'Replicated Multi-Engine'),
			('transactions_gtid_foreign_engine', 'GTID in Another Engine')])),
		mysql_graph('mariadb_column_compression', 'MariaDB Column Compression', 'per second', [
			area('column_compressions', C['blue'], 'Compressions'), line2('column_decompressions', C['green'], 'Decompressions')]),
		mysql_graph('mysql_table_cache_instances', 'MySQL Table Cache Instances and Open Streams', 'count', [
			line2('table_open_cache_active_instances', C['blue'], 'Table Cache Instances'), line2('open_streams', C['dorange'], 'Open Streams')]),
		mysql_graph('mysql_page_sizes', 'MySQL Page Sizes', 'bytes', [
			line2('innodb_page_size', C['blue'], 'InnoDB Page Size'), line2('tc_log_page_size', C['dorange'], 'TC Log Page Size')], base=1024)]),
	mysql_detail('mysql_binlog', 'MySQL Binary Log', 'mysql', [
		mysql_graph('mysql_binlog_written', 'MySQL Binary Log Written', 'bytes per second', [
			area('binlog_bytes_written', C['purple'], 'Written')], base=1024),
		mysql_graph('mysql_binlog_disk', 'MySQL Binary Log Disk Use', 'bytes', [
			area('binlog_disk_use', C['blue'], 'Disk Use'), line2('binlog_snapshot_position', C['dorange'], 'Current File Position')], base=1024),
		mysql_graph('mysql_binlog_cache', 'MySQL Binary Log Cache', 'transactions per second', [
			area('binlog_cache_use', C['green'], 'Transaction Cache'), line2('binlog_cache_disk_use', C['red'], 'Transaction Cache to Disk'),
			line1('binlog_stmt_cache_use', C['blue'], 'Statement Cache'), line1('binlog_stmt_cache_disk_use', C['dorange'], 'Statement Cache to Disk')]),
		mysql_graph('mysql_binlog_group_commits', 'MySQL Binary Log Group Commits', 'per second', [
			area('binlog_commits', C['green'], 'Commits'), line2('binlog_group_commits', C['blue'], 'Group Commits'),
			line1('binlog_group_commit_trigger_count', C['purple'], 'Triggered by Count'),
			line1('binlog_group_commit_trigger_timeout', C['dorange'], 'Triggered by Timeout'),
			line1('binlog_group_commit_trigger_lock_wait', C['red'], 'Triggered by Lock Wait')]),
		mysql_graph('mariadb_binlog_gtid_index', 'MariaDB Binary Log GTID Index', 'lookups per second', [
			area('binlog_gtid_index_hit', C['green'], 'Hits'), line2('binlog_gtid_index_miss', C['red'], 'Misses')]),
		mysql_graph('mysql_tc_log', 'MySQL Transaction Coordinator Log', 'pages', [
			line2('tc_log_max_pages_used', C['blue'], 'Most Pages Used'), line2('tc_log_page_waits', C['red'], 'Page Waits per Second')])]),
	mysql_detail('mysql_replication_primary', 'MySQL Replication Primary', 'mysql', [
		mysql_graph('mysql_replicas_connected', 'MySQL Connected Replicas', 'replicas', [
			area('slaves_connected', C['blue'], 'Connected'), line2('slaves_running', C['green'], 'Replica Threads Running'),
			line2('rpl_semi_sync_master_clients', C['purple'], 'Semi-Sync Replicas')]),
		mysql_graph('mysql_replica_registrations', 'MySQL Replica Registrations and GTID Waits', 'per second', lines([
			('slave_connections', 'Replica Registrations'), ('master_gtid_wait_count', 'MASTER_GTID_WAIT() Calls'),
			('master_gtid_wait_timeouts', 'MASTER_GTID_WAIT() Timeouts')])),
		mysql_graph('mariadb_gtid_wait_time', 'MariaDB GTID Wait Time', 'microseconds per second', [
			area('master_gtid_wait_time', C['dorange'], 'MASTER_GTID_WAIT() Time')])]),
	mysql_detail('mysql_semisync', 'MySQL Semi-Sync Replication', 'mysql', [
		mysql_graph('mysql_semisync_status', 'MySQL Semi-Sync Status', 'count', lines([
			('rpl_semi_sync_master_status', 'Primary Enabled'), ('rpl_semi_sync_slave_status', 'Replica Enabled'),
			('rpl_semi_sync_master_wait_sessions', 'Sessions Waiting')])),
		mysql_graph('mysql_semisync_tx', 'MySQL Semi-Sync Transactions', 'per second', [
			area('rpl_semi_sync_master_yes_tx', C['green'], 'Acknowledged'), stack('rpl_semi_sync_master_no_tx', C['red'], 'Not Acknowledged'),
			line1('rpl_semi_sync_master_no_times', C['dorange'], 'Switched Off'), line1('rpl_semi_sync_master_tx_waits', C['blue'], 'Transaction Waits'),
			line1('rpl_semi_sync_master_net_waits', C['purple'], 'Network Waits'),
			line1('rpl_semi_sync_master_wait_pos_backtraverse', C['slate'], 'Waits Out of Order'),
			line1('rpl_semi_sync_master_timefunc_failures', C['pink'], 'Time Function Failures')]),
		mysql_graph('mysql_semisync_acks', 'MySQL Semi-Sync Acknowledgements', 'per second', lines([
			('rpl_semi_sync_master_request_ack', 'Primary Requests'), ('rpl_semi_sync_master_get_ack', 'Primary Received'),
			('rpl_semi_sync_slave_send_ack', 'Replica Sent')])),
		mysql_graph('mysql_semisync_avg_wait', 'MySQL Semi-Sync Average Wait', 'microseconds', lines([
			('rpl_semi_sync_master_tx_avg_wait_time', 'Transaction'), ('rpl_semi_sync_master_net_avg_wait_time', 'Network')])),
		mysql_graph('mysql_semisync_wait_time', 'MySQL Semi-Sync Wait Time', 'microseconds per second', lines([
			('rpl_semi_sync_master_tx_wait_time', 'Transaction'), ('rpl_semi_sync_master_net_wait_time', 'Network')]))]),
	mysql_detail('mysql_replica_health', 'MySQL Replica Health', 'mysql', [
		mysql_graph('mysql_replica_events', 'MySQL Replica Retries, Skips and Heartbeats', 'per second', lines([
			('slave_retried_transactions', 'Retried Transactions'), ('slave_skipped_errors', 'Skipped Errors'),
			('slave_received_heartbeats', 'Heartbeats Received')])),
		mysql_graph('mysql_replica_state', 'MySQL Replica State', 'count', lines([
			('slave_running', 'Replica Running'), ('slave_open_temp_tables', 'Open Temporary Tables'),
			('slave_heartbeat_period', 'Heartbeat Period (seconds)')]), gprint_fields={'slave_heartbeat_period': GPRINT_DECIMALS})]),
	mysql_detail('mysql_tls', 'MySQL TLS', 'mysql', [
		mysql_graph('mysql_tls_handshakes', 'MySQL TLS Handshakes', 'per second', lines([
			('ssl_accepts', 'Accepts Started'), ('ssl_finished_accepts', 'Accepts Finished'), ('ssl_accept_renegotiates', 'Accept Renegotiations'),
			('ssl_client_connects', 'Connects Started'), ('ssl_finished_connects', 'Connects Finished'),
			('ssl_connect_renegotiates', 'Connect Renegotiations')])),
		mysql_graph('mysql_tls_session_cache', 'MySQL TLS Session Cache', 'per second', lines([
			('ssl_session_cache_hits', 'Hits'), ('ssl_session_cache_misses', 'Misses'), ('ssl_session_cache_overflows', 'Overflows'),
			('ssl_session_cache_timeouts', 'Timeouts'), ('ssl_sessions_reused', 'Sessions Reused'), ('ssl_callback_cache_hits', 'Callback Hits')])),
		mysql_graph('mysql_tls_session_entries', 'MySQL TLS Session Cache Entries', 'entries', [
			area('ssl_used_session_cache_entries', C['blue'], 'Used'), line2('ssl_session_cache_size', C['red'], 'Size')]),
		mysql_graph('mysql_tls_settings', 'MySQL TLS Verification Settings', 'value', lines([
			('ssl_verify_mode', 'Verify Mode'), ('ssl_verify_depth', 'Verify Depth'), ('ssl_ctx_verify_mode', 'Context Verify Mode'),
			('ssl_ctx_verify_depth', 'Context Verify Depth'), ('ssl_default_timeout', 'Default Timeout (seconds)')]), gprint=GPRINT_EXACT)]),
	mysql_detail('mysql_cache_detail', 'MySQL Query Cache and Cache Blocks', 'mysql', [
		mysql_graph('mysql_qcache_activity', 'MySQL Query Cache Activity', 'queries per second', [
			area('qcache_hits', C['green'], 'Hits'), line2('qcache_inserts', C['blue'], 'Inserts'), line2('qcache_not_cached', C['yellow'], 'Not Cachable'),
			line2('qcache_lowmem_prunes', C['red'], 'Low Memory Prunes')]),
		mysql_graph('mysql_qcache_contents', 'MySQL Query Cache Contents', 'count', [
			area('qcache_queries_in_cache', C['blue'], 'Queries Cached'), line2('qcache_total_blocks', C['slate'], 'Blocks'),
			line2('qcache_free_blocks', C['dorange'], 'Free Blocks')]),
		mysql_graph('mysql_qcache_memory', 'MySQL Query Cache Free Memory', 'bytes', [area('qcache_free_memory', C['teal'], 'Free Memory')], base=1024),
		mysql_graph('mysql_key_cache_blocks', 'MySQL MyISAM Key Cache Blocks', 'blocks', [
			area('key_blocks_used', C['blue'], 'Used'), stack('key_blocks_unused', C['gray'], 'Unused'),
			line2('key_blocks_not_flushed', C['red'], 'Not Flushed'), line1('key_blocks_warm', C['dorange'], 'Warm')]),
		mysql_graph('mariadb_aria_blocks', 'MariaDB Aria Page Cache Blocks', 'blocks', [
			area('aria_pagecache_blocks_used', C['blue'], 'Used'), stack('aria_pagecache_blocks_unused', C['gray'], 'Unused'),
			line2('aria_pagecache_blocks_not_flushed', C['red'], 'Not Flushed')])]),
	mysql_detail('mysql_innodb_status', 'MySQL InnoDB Status', 'mysql', [
		mysql_graph('mariadb_innodb_history', 'MariaDB InnoDB History List Length', 'undo log entries', [
			area('innodb_history_list_length', C['dorange'], 'History List Length')]),
		mysql_graph('mariadb_innodb_deadlocks', 'MariaDB InnoDB Deadlocks', 'per second', [line2('innodb_deadlocks', C['red'], 'Deadlocks')]),
		mysql_graph('mysql_innodb_row_locks', 'MySQL InnoDB Row Lock Waiting', 'waits', [
			area('innodb_row_lock_current_waits', C['yellow'], 'Waiting Now'), line2('innodb_row_lock_waits', C['red'], 'Waits per Second')]),
		mysql_graph('mysql_innodb_row_lock_wait', 'MySQL InnoDB Row Lock Wait Time', 'milliseconds', [
			area('innodb_row_lock_time_avg', C['blue'], 'Average Wait'), line2('innodb_row_lock_time_max', C['red'], 'Longest Wait'),
			line1('innodb_row_lock_time', C['dorange'], 'Waited per Second')]),
		mysql_graph('mysql_innodb_trx_ids', 'MySQL InnoDB Read Write Transactions', 'per second', [
			area('innodb_max_trx_id', C['green'], 'Transaction IDs Assigned')]),
		mysql_graph('mysql_innodb_doublewrite', 'MySQL InnoDB Doublewrite Buffer', 'per second', [
			area('innodb_dblwr_pages_written', C['blue'], 'Pages Written'), line2('innodb_dblwr_writes', C['dorange'], 'Writes')]),
		mysql_graph('mysql_innodb_files_undo', 'MySQL InnoDB Open Files and Undo Logs', 'count', [
			area('innodb_num_open_files', C['blue'], 'Open Files'), line2('innodb_available_undo_logs', C['green'], 'Rollback Segments'),
			line1('innodb_undo_truncations', C['dorange'], 'Undo Truncations per Second'),
			line1('innodb_truncated_status_writes', C['gray'], 'Truncated Status Outputs per Second')])]),
	mysql_detail('mysql_innodb_buffer_detail', 'MySQL InnoDB Buffer Pool Detail', 'mysql', [
		mysql_graph('mysql_innodb_pool_pages', 'MySQL InnoDB Buffer Pool Pages', 'pages', [
			area('innodb_buffer_pool_pages_dirty', C['red'], 'Dirty'), line2('innodb_buffer_pool_pages_old', C['blue'], 'Old Sublist'),
			line1('innodb_buffer_pool_pages_misc', C['dorange'], 'Miscellaneous'), line2('innodb_buffer_pool_pages_total', C['slate'], 'Total'),
			line1('innodb_buffer_pool_load_incomplete', C['gray'], 'Load Incomplete')]),
		mysql_graph('mysql_innodb_flushing', 'MySQL InnoDB Page Flushing', 'pages per second', [
			area('innodb_buffer_pool_pages_flushed', C['blue'], 'Flushed'), line2('innodb_buffer_pool_pages_lru_flushed', C['dorange'], 'Flushed from LRU'),
			line2('innodb_buffer_pool_pages_lru_freed', C['green'], 'Freed from LRU'),
			line1('innodb_buffer_pool_write_requests', C['purple'], 'Write Requests')]),
		mysql_graph('mysql_innodb_lru', 'MySQL InnoDB Buffer Pool LRU', 'pages per second', [
			area('innodb_buffer_pool_pages_made_young', C['green'], 'Made Young'),
			line2('innodb_buffer_pool_pages_made_not_young', C['dorange'], 'Not Made Young')]),
		mysql_graph('mysql_innodb_split_rnd', 'MySQL InnoDB Page Splits and Random Read Ahead', 'pages per second', [
			line2('innodb_buffer_pool_pages_split', C['red'], 'Page Splits'),
			line2('innodb_buffer_pool_read_ahead_rnd', C['blue'], 'Random Read Ahead')])]),
	mysql_detail('mysql_innodb_internals', 'MySQL InnoDB Internals', 'mysql', [
		mysql_graph('mysql_innodb_ahi', 'MySQL InnoDB Adaptive Hash Index', 'per second', [
			area('innodb_adaptive_hash_hash_searches', C['green'], 'Hash Searches'),
			line2('innodb_adaptive_hash_non_hash_searches', C['dorange'], 'B-tree Searches'),
			line1('innodb_adaptive_hash_pages_added', C['blue'], 'Pages Added'), line1('innodb_adaptive_hash_rows_added', C['purple'], 'Rows Added')]),
		mysql_graph('mariadb_innodb_memory', 'MariaDB InnoDB Memory', 'bytes', [
			area('innodb_mem_dictionary', C['blue'], 'Dictionary'), stack('innodb_mem_adaptive_hash', C['green'], 'Adaptive Hash Index')], base=1024),
		mysql_graph('mysql_innodb_master_thread', 'MySQL InnoDB Master Thread', 'per second', [
			area('innodb_master_thread_active_loops', C['blue'], 'Active Loops'), line2('innodb_master_thread_idle_loops', C['gray'], 'Idle Loops'),
			line1('innodb_background_log_sync', C['dorange'], 'Background Log Syncs')]),
		mysql_graph('mysql_innodb_lsn_rates', 'MySQL InnoDB Log Sequence Number Rates', 'bytes per second', [
			area('innodb_lsn_current', C['purple'], 'Generated'), line2('innodb_lsn_flushed', C['blue'], 'Flushed'),
			line2('innodb_lsn_last_checkpoint', C['green'], 'Checkpointed'), line1('innodb_lsn_archived', C['dorange'], 'Archived')], base=1024),
		mysql_graph('mariadb_innodb_async_queue', 'MariaDB InnoDB Asynchronous I/O Queue', 'requests', lines([
			('innodb_async_reads_pending', 'Reads Pending'), ('innodb_async_reads_queue_size', 'Reads Queued'),
			('innodb_async_reads_tasks_running', 'Read Tasks Running'), ('innodb_async_writes_pending', 'Writes Pending'),
			('innodb_async_writes_queue_size', 'Writes Queued'), ('innodb_async_writes_tasks_running', 'Write Tasks Running')])),
		mysql_graph('mariadb_innodb_async_requests', 'MariaDB InnoDB Asynchronous I/O Requests', 'per second', [
			area('innodb_async_reads_total_count', C['in'], 'Reads'), line1('innodb_async_reads_total_enqueues', C['green'], 'Reads Queued'),
			line2('innodb_async_writes_total_count', C['out'], 'Writes'), line1('innodb_async_writes_total_enqueues', C['blue'], 'Writes Queued')]),
		mysql_graph('mariadb_innodb_async_waits', 'MariaDB InnoDB Asynchronous I/O Slot Waits', 'seconds per second', [
			line2('innodb_async_reads_wait_slot_sec', C['in'], 'Reads', CDEF_THOUSANDTHS),
			line2('innodb_async_writes_wait_slot_sec', C['out'], 'Writes', CDEF_THOUSANDTHS)]),
		mysql_graph('mariadb_innodb_bulk', 'MariaDB InnoDB Bulk and Instant Operations', 'per second', [
			line2('innodb_bulk_operations', C['blue'], 'Bulk Inserts'), line2('innodb_instant_alter_column', C['green'], 'Instant ALTER TABLE')]),
		mysql_graph('mariadb_innodb_online_ddl', 'MariaDB InnoDB Online DDL Progress', 'percent', [
			area('innodb_onlineddl_pct_progress', C['blue'], 'Progress', CDEF_HUNDREDTHS),
			line2('innodb_onlineddl_rowlog_pct_used', C['red'], 'Row Log Used', CDEF_HUNDREDTHS)], upper=100),
		mysql_graph('mariadb_innodb_online_ddl_rows', 'MariaDB InnoDB Online DDL Row Log', 'rows', [
			area('innodb_onlineddl_rowlog_rows', C['dorange'], 'Rows in Row Log')]),
		mysql_graph('mysql_innodb_redo_fsyncs', 'MySQL InnoDB Redo Log Fsyncs', 'per second', [area('innodb_os_log_fsyncs', C['purple'], 'Fsyncs')]),
		mysql_graph('mysql_innodb_redo_pending', 'MySQL InnoDB Redo Log Pending I/O', 'operations', [
			area('innodb_os_log_pending_writes', C['out'], 'Writes'), stack('innodb_os_log_pending_fsyncs', C['dorange'], 'Fsyncs')]),
		mysql_graph('mysql_innodb_system_rows', 'MySQL InnoDB System Table Rows', 'rows per second', [
			area('innodb_system_rows_read', C['green'], 'Read'), line2('innodb_system_rows_inserted', C['blue'], 'Inserted'),
			line2('innodb_system_rows_updated', C['yellow'], 'Updated'), line2('innodb_system_rows_deleted', C['red'], 'Deleted')]),
		mysql_graph('mariadb_innodb_cluster_reads', 'MariaDB InnoDB Secondary Index Clustered Reads', 'per second', [
			area('innodb_secondary_index_triggered_cluster_reads', C['dorange'], 'Clustered Index Reads'),
			line2('innodb_secondary_index_triggered_cluster_reads_avoided', C['green'], 'Avoided')]),
		mysql_graph('mariadb_innodb_defragment', 'MariaDB InnoDB Defragmentation', 'per second', [
			area('innodb_defragment_count', C['blue'], 'Defragmented'), line2('innodb_defragment_failures', C['red'], 'Failures'),
			line1('innodb_defragment_compression_failures', C['dorange'], 'Compression Failures')])]),
	mysql_detail('mysql_innodb_change_buffer', 'MySQL InnoDB Change Buffer', 'mysql', [
		mysql_graph('mysql_innodb_ibuf_merges', 'MySQL InnoDB Change Buffer Merges', 'per second', [
			area('innodb_ibuf_merges', C['blue'], 'Merges'), line2('innodb_ibuf_merged_inserts', C['green'], 'Inserts Merged'),
			line1('innodb_ibuf_merged_deletes', C['red'], 'Deletes Merged'), line1('innodb_ibuf_merged_delete_marks', C['dorange'], 'Delete Marks Merged'),
			line1('innodb_ibuf_discarded_inserts', C['purple'], 'Inserts Discarded'), line1('innodb_ibuf_discarded_deletes', C['pink'], 'Deletes Discarded'),
			line1('innodb_ibuf_discarded_delete_marks', C['slate'], 'Delete Marks Discarded')]),
		mysql_graph('mysql_innodb_ibuf_size', 'MySQL InnoDB Change Buffer Size', 'pages', [
			area('innodb_ibuf_size', C['blue'], 'Size'), line2('innodb_ibuf_free_list', C['green'], 'Free List'),
			line2('innodb_ibuf_segment_size', C['slate'], 'Segment Size')])],
		requires='innodb_ibuf_merges'),
	mysql_detail('mysql_innodb_compression', 'MySQL InnoDB Compression and Encryption', 'mysql', [
		mysql_graph('mariadb_innodb_page_compression', 'MariaDB InnoDB Page Compression', 'pages per second', [
			area('innodb_num_pages_page_compressed', C['blue'], 'Compressed'), line2('innodb_num_pages_page_decompressed', C['green'], 'Decompressed'),
			line1('innodb_num_page_compressed_trim_op', C['dorange'], 'Trim Operations'),
			line1('innodb_num_pages_page_compression_error', C['red'], 'Compression Errors')]),
		mysql_graph('mariadb_innodb_compression_saved', 'MariaDB InnoDB Page Compression Saved', 'bytes', [
			area('innodb_page_compression_saved', C['teal'], 'Saved')], base=1024),
		mysql_graph('mariadb_innodb_encryption_pages', 'MariaDB InnoDB Encryption Pages', 'pages per second', lines([
			('innodb_num_pages_encrypted', 'Encrypted'), ('innodb_num_pages_decrypted', 'Decrypted'),
			('innodb_encryption_rotation_pages_read_from_cache', 'Rotation Read from Cache'),
			('innodb_encryption_rotation_pages_read_from_disk', 'Rotation Read from Disk'),
			('innodb_encryption_rotation_pages_modified', 'Rotation Modified'), ('innodb_encryption_rotation_pages_flushed', 'Rotation Flushed')])),
		mysql_graph('mariadb_innodb_encryption_blocks', 'MariaDB InnoDB Encryption Blocks and Keys', 'per second', lines([
			('innodb_encryption_n_merge_blocks_encrypted', 'Merge Encrypted'), ('innodb_encryption_n_merge_blocks_decrypted', 'Merge Decrypted'),
			('innodb_encryption_n_rowlog_blocks_encrypted', 'Row Log Encrypted'), ('innodb_encryption_n_rowlog_blocks_decrypted', 'Row Log Decrypted'),
			('innodb_encryption_n_temp_blocks_encrypted', 'Temporary Encrypted'), ('innodb_encryption_n_temp_blocks_decrypted', 'Temporary Decrypted'),
			('innodb_encryption_num_key_requests', 'Key Requests')])),
		mysql_graph('mariadb_innodb_rotation_iops', 'MariaDB InnoDB Key Rotation IOPS', 'operations per second', [
			line2('innodb_encryption_rotation_estimated_iops', C['blue'], 'Estimated IOPS')]),
		mysql_graph('mariadb_innodb_compression_libs', 'MariaDB InnoDB Compression Support', 'available', lines([
			('innodb_have_lz4', 'LZ4'), ('innodb_have_lzo', 'LZO'), ('innodb_have_lzma', 'LZMA'), ('innodb_have_bzip2', 'bzip2'),
			('innodb_have_snappy', 'Snappy'), ('innodb_have_punch_hole', 'Hole Punching')]))]),
	mysql_detail('mysql_galera_detail', 'MySQL Galera Node', 'mysql', [
		mysql_graph('mysql_galera_node', 'MySQL Galera Node State', 'state', lines([
			('wsrep_connected', 'Connected'), ('wsrep_ready', 'Ready'), ('wsrep', 'Provider Loaded'), ('wsrep_local_index', 'Node Index')])),
		mysql_graph('mysql_galera_threads', 'MySQL Galera Threads', 'threads', lines([
			('wsrep_thread_count', 'All'), ('wsrep_applier_thread_count', 'Appliers'), ('wsrep_rollbacker_thread_count', 'Rollbackers')])),
		mysql_graph('mysql_galera_aborts', 'MySQL Galera Brute Force Aborts and Membership Changes', 'per second', [
			line2('wsrep_local_bf_aborts', C['red'], 'Brute Force Aborts'), line2('wsrep_cluster_conf_id', C['blue'], 'Membership Changes')])]),
	mysql_detail('mysql_perf_schema_lost', 'MySQL Performance Schema Lost', 'mysql', [
		mysql_graph('mysql_pfs_lost_classes', 'MySQL Performance Schema Lost Classes', 'lost since start', lines(
			[('performance_schema_%s_classes_lost' % n, n.title()) for n in
				['cond', 'file', 'memory', 'mutex', 'rwlock', 'socket', 'stage', 'statement', 'thread']])),
		mysql_graph('mysql_pfs_lost_instances', 'MySQL Performance Schema Lost Instances', 'lost since start', lines(
			[('performance_schema_%s_instances_lost' % n, n.title() + ' Instances') for n in ['cond', 'file', 'mutex', 'rwlock', 'socket', 'table', 'thread']] +
			[('performance_schema_file_handles_lost', 'File Handles'), ('performance_schema_table_handles_lost', 'Table Handles')])),
		mysql_graph('mysql_pfs_lost_stats', 'MySQL Performance Schema Lost Statistics', 'lost since start', lines(
			[('performance_schema_%s_lost' % n, n.replace('_', ' ').title()) for n in
				['accounts', 'hosts', 'users', 'digest', 'index_stat', 'table_lock_stat', 'locker', 'metadata_lock', 'nested_statement',
				'prepared_statements', 'program', 'session_connect_attrs']]))]),
	mysql_detail('mariadb_features', 'MariaDB Feature Usage', 'mysql', [
		mysql_graph('mariadb_sql_features', 'MariaDB SQL Feature Usage', 'uses per second', stacked(
			[('feature_' + n, n.replace('_', ' ').title().replace('Json', 'JSON').replace('Gis', 'GIS').replace('Xml', 'XML')) for n in
				['json', 'subquery', 'window_functions', 'timezone', 'locale', 'fulltext', 'gis', 'xml', 'dynamic_columns',
				'custom_aggregate_functions', 'insert_returning', 'into_outfile', 'into_variable']])),
		mysql_graph('mariadb_schema_features', 'MariaDB Schema Feature Usage', 'uses per second', stacked(
			[('feature_' + n, n.replace('_', ' ').title()) for n in
				['check_constraint', 'trigger', 'invisible_columns', 'system_versioning', 'application_time_periods', 'delay_key_write',
				'vector_index']]))]),
	mysql_detail('mariadb_myrocks_rows', 'MariaDB MyRocks Rows and Keys', 'mysql', [
		mysql_graph('mariadb_myrocks_rows', 'MariaDB MyRocks Rows', 'rows per second', [
			area('rocksdb_rows_read', C['green'], 'Read'), line2('rocksdb_rows_inserted', C['blue'], 'Inserted'),
			line2('rocksdb_rows_updated', C['yellow'], 'Updated'), line2('rocksdb_rows_deleted', C['red'], 'Deleted'),
			line1('rocksdb_rows_deleted_blind', C['dorange'], 'Deleted Blind'), line1('rocksdb_rows_expired', C['purple'], 'Expired'),
			line1('rocksdb_rows_filtered', C['slate'], 'Filtered')]),
		mysql_graph('mariadb_myrocks_system_rows', 'MariaDB MyRocks System Table Rows', 'rows per second', [
			area('rocksdb_system_rows_read', C['green'], 'Read'), line2('rocksdb_system_rows_inserted', C['blue'], 'Inserted'),
			line2('rocksdb_system_rows_updated', C['yellow'], 'Updated'), line2('rocksdb_system_rows_deleted', C['red'], 'Deleted')]),
		mysql_graph('mariadb_myrocks_queries', 'MariaDB MyRocks Lookups', 'per second', [
			area('rocksdb_queries_point', C['blue'], 'Point Lookups'), stack('rocksdb_queries_range', C['green'], 'Range Scans'),
			line1('rocksdb_covered_secondary_key_lookups', C['dorange'], 'Covered Secondary Key Lookups')]),
		mysql_graph('mariadb_myrocks_iteration', 'MariaDB MyRocks Iteration', 'per second', lines([
			('rocksdb_number_db_seek', 'Seeks'), ('rocksdb_number_db_seek_found', 'Seeks Found'), ('rocksdb_number_db_next', 'Next'),
			('rocksdb_number_db_next_found', 'Next Found'), ('rocksdb_number_db_prev', 'Previous'), ('rocksdb_number_db_prev_found', 'Previous Found'),
			('rocksdb_number_reseeks_iteration', 'Reseeks')])),
		mysql_graph('mariadb_myrocks_keys', 'MariaDB MyRocks Keys', 'keys per second', lines([
			('rocksdb_number_keys_read', 'Read'), ('rocksdb_number_keys_written', 'Written'), ('rocksdb_number_keys_updated', 'Updated'),
			('rocksdb_number_multiget_get', 'Multiget Calls'), ('rocksdb_number_multiget_keys_read', 'Multiget Keys Read'),
			('rocksdb_number_deletes_filtered', 'Deletes Filtered'), ('rocksdb_number_merge_failures', 'Merge Failures')])),
		mysql_graph('mariadb_myrocks_sst_entries', 'MariaDB MyRocks SST Entries', 'entries per second', stacked([
			('rocksdb_number_sst_entry_put', 'Put'), ('rocksdb_number_sst_entry_delete', 'Delete'),
			('rocksdb_number_sst_entry_singledelete', 'Single Delete'), ('rocksdb_number_sst_entry_merge', 'Merge'),
			('rocksdb_number_sst_entry_other', 'Other')])),
		mysql_graph('mariadb_myrocks_locks', 'MariaDB MyRocks Lock Conflicts', 'per second', [
			line2('rocksdb_row_lock_deadlocks', C['red'], 'Deadlocks'), line2('rocksdb_row_lock_wait_timeouts', C['purple'], 'Lock Wait Timeouts'),
			line2('rocksdb_snapshot_conflict_errors', C['dorange'], 'Snapshot Conflicts')])],
		requires='rocksdb_rows_read'),
	mysql_detail('mariadb_myrocks_io', 'MariaDB MyRocks I/O and Compaction', 'mysql', [
		mysql_graph('mariadb_myrocks_bytes', 'MariaDB MyRocks Bytes Read and Written', 'bytes per second', [
			area('rocksdb_bytes_read', C['in'], 'Read'), line2('rocksdb_bytes_written', C['out'], 'Written'),
			line1('rocksdb_iter_bytes_read', C['green'], 'Read by Iterators'), line1('rocksdb_number_multiget_bytes_read', C['teal'], 'Read by Multiget')],
			base=1024),
		mysql_graph('mariadb_myrocks_background_bytes', 'MariaDB MyRocks Flush, Compaction and WAL Bytes', 'bytes per second', lines([
			('rocksdb_flush_write_bytes', 'Flush Written'), ('rocksdb_compact_read_bytes', 'Compaction Read'),
			('rocksdb_compact_write_bytes', 'Compaction Written'), ('rocksdb_wal_bytes', 'WAL Written')]), base=1024),
		mysql_graph('mariadb_myrocks_compaction_keys', 'MariaDB MyRocks Compaction', 'per second', lines([
			('rocksdb_compaction_key_drop_new', 'Keys Dropped as Overwritten'), ('rocksdb_compaction_key_drop_obsolete', 'Keys Dropped as Obsolete'),
			('rocksdb_compaction_key_drop_user', 'Keys Dropped by Filter'), ('rocksdb_manual_compactions_processed', 'Manual Compactions')])),
		mysql_graph('mariadb_myrocks_running', 'MariaDB MyRocks Compactions and Iterators Running', 'count', [
			line2('rocksdb_manual_compactions_running', C['blue'], 'Manual Compactions'), line2('rocksdb_num_iterators', C['green'], 'Iterators')]),
		mysql_graph('mariadb_myrocks_writes', 'MariaDB MyRocks Writes and WAL Syncs', 'per second', lines([
			('rocksdb_write_self', 'Written by Self'), ('rocksdb_write_other', 'Written by Another Thread'), ('rocksdb_write_wal', 'Written to WAL'),
			('rocksdb_write_timedout', 'Timed Out'), ('rocksdb_wal_synced', 'WAL Syncs'), ('rocksdb_wal_group_syncs', 'WAL Group Syncs'),
			('rocksdb_getupdatessince_calls', 'GetUpdatesSince Calls')])),
		mysql_graph('mariadb_myrocks_stalls', 'MariaDB MyRocks Write Stalls', 'per second', lines([
			('rocksdb_stall_total_slowdowns', 'All Slowdowns'), ('rocksdb_stall_total_stops', 'All Stops'),
			('rocksdb_stall_memtable_limit_slowdowns', 'Memtable Slowdowns'), ('rocksdb_stall_memtable_limit_stops', 'Memtable Stops'),
			('rocksdb_stall_l0_file_count_limit_slowdowns', 'L0 Files Slowdowns'), ('rocksdb_stall_l0_file_count_limit_stops', 'L0 Files Stops'),
			('rocksdb_stall_locked_l0_file_count_limit_slowdowns', 'Locked L0 Slowdowns'),
			('rocksdb_stall_locked_l0_file_count_limit_stops', 'Locked L0 Stops'),
			('rocksdb_stall_pending_compaction_limit_slowdowns', 'Pending Compaction Slowdowns'),
			('rocksdb_stall_pending_compaction_limit_stops', 'Pending Compaction Stops')])),
		mysql_graph('mariadb_myrocks_stall_time', 'MariaDB MyRocks Write Stall Time', 'microseconds per second', [
			area('rocksdb_stall_micros', C['red'], 'Stalled')]),
		mysql_graph('mariadb_myrocks_files', 'MariaDB MyRocks Files and Superversions', 'per second', lines([
			('rocksdb_no_file_opens', 'File Opens'), ('rocksdb_no_file_closes', 'File Closes'), ('rocksdb_no_file_errors', 'File Errors'),
			('rocksdb_number_superversion_acquires', 'Superversion Acquires'), ('rocksdb_number_superversion_releases', 'Superversion Releases'),
			('rocksdb_number_superversion_cleanups', 'Superversion Cleanups')]))],
		requires='rocksdb_rows_read'),
	mysql_detail('mariadb_myrocks_cache', 'MariaDB MyRocks Caches', 'mysql', [
		mysql_graph('mariadb_myrocks_block_cache', 'MariaDB MyRocks Block Cache', 'per second', [
			area('rocksdb_block_cache_hit', C['green'], 'Hits'), line2('rocksdb_block_cache_miss', C['red'], 'Misses'),
			line1('rocksdb_block_cache_add', C['blue'], 'Adds'), line1('rocksdb_block_cache_add_failures', C['dorange'], 'Add Failures')]),
		mysql_graph('mariadb_myrocks_block_cache_types', 'MariaDB MyRocks Block Cache by Block Type', 'per second', lines([
			('rocksdb_block_cache_data_hit', 'Data Hits'), ('rocksdb_block_cache_data_miss', 'Data Misses'),
			('rocksdb_block_cache_index_hit', 'Index Hits'), ('rocksdb_block_cache_index_miss', 'Index Misses'),
			('rocksdb_block_cache_filter_hit', 'Filter Hits'), ('rocksdb_block_cache_filter_miss', 'Filter Misses'),
			('rocksdb_block_cachecompressed_hit', 'Compressed Hits'), ('rocksdb_block_cachecompressed_miss', 'Compressed Misses')])),
		mysql_graph('mariadb_myrocks_block_cache_adds', 'MariaDB MyRocks Block Cache Adds', 'blocks per second', lines([
			('rocksdb_block_cache_data_add', 'Data'), ('rocksdb_block_cache_index_add', 'Index'), ('rocksdb_block_cache_filter_add', 'Filter'),
			('rocksdb_number_block_not_compressed', 'Blocks Not Compressed')])),
		mysql_graph('mariadb_myrocks_block_cache_bytes', 'MariaDB MyRocks Block Cache Bytes', 'bytes per second', lines([
			('rocksdb_block_cache_bytes_read', 'Read'), ('rocksdb_block_cache_bytes_write', 'Written'),
			('rocksdb_block_cache_data_bytes_insert', 'Data Inserted'), ('rocksdb_block_cache_index_bytes_insert', 'Index Inserted'),
			('rocksdb_block_cache_filter_bytes_insert', 'Filter Inserted'), ('rocksdb_block_cache_index_bytes_evict', 'Index Evicted'),
			('rocksdb_block_cache_filter_bytes_evict', 'Filter Evicted')]), base=1024),
		mysql_graph('mariadb_myrocks_memtable', 'MariaDB MyRocks Memtable and Level Hits', 'per second', lines([
			('rocksdb_memtable_hit', 'Memtable Hits'), ('rocksdb_memtable_miss', 'Memtable Misses'), ('rocksdb_get_hit_l0', 'L0 Hits'),
			('rocksdb_get_hit_l1', 'L1 Hits'), ('rocksdb_get_hit_l2_and_up', 'L2 and Up Hits')])),
		mysql_graph('mariadb_myrocks_memtable_size', 'MariaDB MyRocks Memtable Size', 'bytes', [
			area('rocksdb_memtable_total', C['blue'], 'Total'), line2('rocksdb_memtable_unflushed', C['red'], 'Unflushed')], base=1024),
		mysql_graph('mariadb_myrocks_bloom', 'MariaDB MyRocks Bloom Filters', 'per second', lines([
			('rocksdb_bloom_filter_useful', 'Useful'), ('rocksdb_bloom_filter_full_positive', 'Full Positive'),
			('rocksdb_bloom_filter_full_true_positive', 'Full True Positive'), ('rocksdb_bloom_filter_prefix_checked', 'Prefix Checked'),
			('rocksdb_bloom_filter_prefix_useful', 'Prefix Useful')]))],
		requires='rocksdb_rows_read'),
	# MariaDB's INNODB_METRICS buffer_pool_size counts pages where MySQL's counts
	# bytes, so it is stored but not graphed; Buffer Pool Pages graphs the total.
	mysql_query('mysql_innodb_metrics_detail', 'MySQL InnoDB Metrics Detail', 'mysql_innodb',
		['buffer_lru_batch_flush_total_pages', 'buffer_lru_batch_evict_total_pages', 'buffer_pool_size', 'innodb_activity_count',
			'trx_undo_slots_cached'], [
		mysql_graph('mysql_innodb_lru_batches', 'MySQL InnoDB LRU Batch Flushing and Eviction', 'pages per second', [
			area('buffer_lru_batch_flush_total_pages', C['blue'], 'Flushed'), line2('buffer_lru_batch_evict_total_pages', C['dorange'], 'Evicted')]),
		mysql_graph('mysql_innodb_activity', 'MySQL InnoDB Server Activity', 'per second', [
			area('innodb_activity_count', C['blue'], 'Activity Count')]),
		mysql_graph('mysql_innodb_undo_slots', 'MySQL InnoDB Undo Slots Cached', 'slots', [
			area('trx_undo_slots_cached', C['green'], 'Cached Undo Slots')])]),
]


# performance_schema, gathered by Telegraf's gather_table_io_waits, gather_index_io_waits,
# gather_table_lock_waits, gather_event_waits and gather_file_events_stats, arrives as
# mysql_perf_schema: a row per table (server.schema.table), index (server.schema.table.index)
# and wait or file event (server.event_name) of each server Telegraf reads, every value
# cumulative since the server started.  A database
# has many tables, indexes and instruments that are never used, so an instance only gets
# graphs once one of its counts is not zero (requires_nonzero), and keeps them while reported.  The *_seconds_total values
# arrive in seconds and are stored as milliseconds, so the time graphs show seconds waited
# per second: 1 is one thread waiting all the time.  gather_perf_events_statements' digests
# are not graphed: Telegraf sends the 250 slowest seen in the last day, a ranking whose
# members come and go, not a set of instances to keep graphs of.  Nor are tables whose name
# ends in a date or time stamp of six digits or more, which a program creates and drops as it
# runs and which stack up by the thousands: Cacti's Boost archive tables,
# poller_output_boost_arch_<unix time>, and FlowView's plugin_flowview_raw_<year day hour>.
PFS_TABLE_EXCLUDE = r'_[0-9]{6,}(\.|$)'


def pfs_query(key, name, index, index_title, graphs, requires, exclude=None):
	q = mysql_query(key, name, 'mysql_perf_schema', mysql_fields(graphs), graphs, '|'.join(requires))
	q.update({'index': index, 'index_title': index_title, 'requires_nonzero': True})

	if exclude:
		q['index_exclude'] = exclude

	return q


PFS_IO = [('fetch', 'Fetch'), ('insert', 'Insert'), ('update', 'Update'), ('delete', 'Delete')]
PFS_SQL_LOCKS = [('read_normal', 'Read'), ('read_with_shared_locks', 'Read with Shared Locks'), ('read_high_priority', 'Read High Priority'),
	('read_no_insert', 'Read No Insert'), ('write_normal', 'Write'), ('write_allow_write', 'Write Allow Write'),
	('write_concurrent_insert', 'Write Concurrent Insert'), ('write_low_priority', 'Write Low Priority')]

MYSQL_PERF_SCHEMA = [
	pfs_query('mysql_pfs_table_io', 'MySQL Table I/O', 'table', 'Table', [
		mysql_graph('mysql_pfs_table_io', 'MySQL Table I/O', 'rows per second',
			stacked([('table_io_waits_total_' + op, label) for op, label in PFS_IO])),
		mysql_graph('mysql_pfs_table_io_time', 'MySQL Table I/O Wait Time', 'seconds per second',
			stacked([('table_io_waits_seconds_total_' + op, label) for op, label in PFS_IO], CDEF_THOUSANDTHS))],
		['table_io_waits_total_' + op for op, _ in PFS_IO], PFS_TABLE_EXCLUDE),
	pfs_query('mysql_pfs_index_io', 'MySQL Index I/O', 'table_index', 'Index', [
		mysql_graph('mysql_pfs_index_io', 'MySQL Index I/O', 'rows per second',
			stacked([('index_io_waits_total_' + op, label) for op, label in PFS_IO])),
		mysql_graph('mysql_pfs_index_io_time', 'MySQL Index I/O Wait Time', 'seconds per second',
			stacked([('index_io_waits_seconds_total_' + op, label) for op, label in PFS_IO], CDEF_THOUSANDTHS))],
		['index_io_waits_total_' + op for op, _ in PFS_IO], PFS_TABLE_EXCLUDE),
	pfs_query('mysql_pfs_table_locks', 'MySQL Table Lock Waits', 'table', 'Table', [
		mysql_graph('mysql_pfs_table_locks', 'MySQL Table Lock Waits', 'waits per second',
			stacked([('sql_lock_waits_total_' + op, 'SQL ' + label) for op, label in PFS_SQL_LOCKS] +
				[('external_lock_waits_total_read', 'External Read'), ('external_lock_waits_total_write', 'External Write')])),
		mysql_graph('mysql_pfs_table_lock_time', 'MySQL Table Lock Wait Time', 'seconds per second',
			stacked([('sql_lock_waits_seconds_total_' + op, 'SQL ' + label) for op, label in PFS_SQL_LOCKS] +
				[('external_lock_waits_seconds_total_read', 'External Read'), ('external_lock_waits_seconds_total_write', 'External Write')],
				CDEF_THOUSANDTHS))],
		['sql_lock_waits_total_' + op for op, _ in PFS_SQL_LOCKS] + ['external_lock_waits_total_read', 'external_lock_waits_total_write'], PFS_TABLE_EXCLUDE),
	pfs_query('mysql_pfs_wait_events', 'MySQL Wait Events', 'event_name', 'Event', [
		mysql_graph('mysql_pfs_wait_events', 'MySQL Wait Events', 'waits per second', [
			area('events_waits_total', C['blue'], 'Waits')]),
		mysql_graph('mysql_pfs_wait_event_time', 'MySQL Wait Event Time', 'seconds per second', [
			area('events_waits_seconds_total', C['red'], 'Time Waited', CDEF_THOUSANDTHS)])],
		['events_waits_total']),
	# Telegraf's misc rows repeat the write count as file_events_total, so only their time is graphed
	pfs_query('mysql_pfs_file_io', 'MySQL File I/O', 'event_name', 'File Event', [
		mysql_graph('mysql_pfs_file_io', 'MySQL File I/O Operations', 'operations per second', [
			area('read_file_events_total', C['in'], 'Reads'), line2('write_file_events_total', C['out'], 'Writes')]),
		mysql_graph('mysql_pfs_file_bytes', 'MySQL File I/O Bytes', 'bytes per second', [
			area('read_file_events_bytes_totals', C['in'], 'Read'), line2('write_file_events_bytes_totals', C['out'], 'Written')], base=1024),
		mysql_graph('mysql_pfs_file_time', 'MySQL File I/O Wait Time', 'seconds per second', stacked([
			('read_file_events_seconds_total', 'Reads'), ('write_file_events_seconds_total', 'Writes'),
			('misc_file_events_seconds_total', 'Other Operations')], CDEF_THOUSANDTHS))],
		['read_file_events_total', 'write_file_events_total', 'misc_file_events_seconds_total']),
]


# The configured limits, from SHOW GLOBAL VARIABLES, beside the usage they bound.  Telegraf 1.41
# only gathers the variables when interval_slow is set; the plugin stores the ones the mysql class
# catalogues as variable_<name> in that class (store_as), so a graph can draw both.
MYSQL_LIMITS = [
	mysql_detail('mysql_limits', 'MySQL Configured Limits', 'mysql', [
		mysql_graph('mysql_limit_connections', 'MySQL Connections and max_connections', 'connections', [
			area('threads_connected', C['blue'], 'Connected'), line2('max_used_connections', C['dorange'], 'Most Used Since Start'),
			line2('variable_max_connections', C['red'], 'max_connections')]),
		mysql_graph('mysql_limit_files', 'MySQL Open Files and open_files_limit', 'files', [
			area('open_files', C['blue'], 'Open Files'), line2('variable_open_files_limit', C['red'], 'open_files_limit')]),
		mysql_graph('mysql_limit_tables', 'MySQL Table Caches and Their Sizes', 'tables', [
			area('open_tables', C['blue'], 'Open Tables'), line2('variable_table_open_cache', C['red'], 'table_open_cache'),
			line2('open_table_definitions', C['green'], 'Open Table Definitions'),
			line1('variable_table_definition_cache', C['dorange'], 'table_definition_cache')]),
		mysql_graph('mysql_limit_threads', 'MySQL Thread Cache and thread_cache_size', 'threads', [
			area('threads_cached', C['teal'], 'Cached Threads'), line2('variable_thread_cache_size', C['red'], 'thread_cache_size')]),
		mysql_graph('mysql_limit_buffer_pool', 'MySQL InnoDB Buffer Pool Data and innodb_buffer_pool_size', 'bytes', [
			area('innodb_buffer_pool_bytes_data', C['blue'], 'Data'), line2('variable_innodb_buffer_pool_size', C['red'], 'innodb_buffer_pool_size')],
			base=1024)],
		requires='variable_max_connections'),
]


DEVICES.append({
	'key': 'telegraf_mysql', 'name': 'Telegraf MariaDB/MySQL Server', 'class': 'database', 'provider': 'telegraf', 'prefix': 'Telegraf',
	'include': ['telegraf_linux'], 'apps': True,
	'data': [],
	'queries': [
		mysql_query('mysql_connections', 'MySQL Connections', 'mysql',
			['threads_connected', 'max_used_connections', 'connections', 'aborted_clients', 'aborted_connects', 'access_denied_errors',
				'connection_errors_max_connections', 'connection_errors_internal', 'threads_cached', 'threads_created'],
			[mysql_graph('mysql_connections', 'MySQL Connections', 'connections', [
				area('threads_connected', C['blue'], 'Connected'), line2('max_used_connections', C['red'], 'Most Used Since Start')]),
			mysql_graph('mysql_connection_rate', 'MySQL Connection Attempts', 'per second', [
				area('connections', C['green'], 'Attempts'), line2('aborted_clients', C['dorange'], 'Aborted Clients'),
				line2('aborted_connects', C['red'], 'Aborted Connects'), line1('access_denied_errors', C['purple'], 'Access Denied'),
				line1('connection_errors_max_connections', C['pink'], 'Refused at Max Connections'),
				line1('connection_errors_internal', C['slate'], 'Internal Errors')]),
			mysql_graph('mysql_thread_cache', 'MySQL Thread Cache', 'threads', [
				area('threads_cached', C['teal'], 'Cached'), line2('threads_created', C['red'], 'Created per Second')])]),
		mysql_query('mysql_query_execution', 'MySQL Query Execution', 'mysql',
			['select_full_join', 'select_full_range_join', 'select_range', 'select_range_check', 'select_scan',
				'sort_rows', 'sort_range', 'sort_merge_passes', 'sort_scan',
				'created_tmp_tables', 'created_tmp_disk_tables', 'created_tmp_files', 'table_locks_immediate', 'table_locks_waited'],
			[mysql_graph('mysql_select_types', 'MySQL Select Types', 'per second', [
				area('select_range', C['green'], 'Range'), stack('select_scan', C['yellow'], 'Full Scan'),
				stack('select_full_join', C['red'], 'Full Join'), stack('select_full_range_join', C['dorange'], 'Full Range Join'),
				stack('select_range_check', C['purple'], 'Range Check')]),
			mysql_graph('mysql_sorts', 'MySQL Sorts', 'per second', [
				area('sort_rows', C['blue'], 'Rows Sorted'), line2('sort_range', C['green'], 'Range Sorts'),
				line2('sort_scan', C['yellow'], 'Scan Sorts'), line2('sort_merge_passes', C['red'], 'Merge Passes')]),
			mysql_graph('mysql_temporary_objects', 'MySQL Temporary Objects', 'per second', [
				area('created_tmp_tables', C['blue'], 'Temporary Tables'), line2('created_tmp_disk_tables', C['red'], 'On Disk Tables'),
				line1('created_tmp_files', C['dorange'], 'Temporary Files')]),
			mysql_graph('mysql_table_locks', 'MySQL Table Locks', 'per second', [
				area('table_locks_immediate', C['green'], 'Granted Immediately'), line2('table_locks_waited', C['red'], 'Waited')])]),
		mysql_query('mysql_handlers', 'MySQL Handlers', 'mysql',
			['handler_read_key', 'handler_read_next', 'handler_read_prev', 'handler_read_first', 'handler_read_last', 'handler_read_rnd',
				'handler_read_rnd_next', 'handler_write', 'handler_update', 'handler_delete',
				'handler_commit', 'handler_rollback', 'handler_savepoint', 'handler_savepoint_rollback', 'handler_prepare'],
			[mysql_graph('mysql_read_handlers', 'MySQL Read Handlers', 'rows per second', [
				area('handler_read_key', C['green'], 'Index Lookup'), stack('handler_read_next', C['blue'], 'Index Next'),
				stack('handler_read_prev', C['teal'], 'Index Previous'), stack('handler_read_first', C['purple'], 'Index First'),
				stack('handler_read_last', C['gray'], 'Index Last'), stack('handler_read_rnd', C['dorange'], 'Position'),
				stack('handler_read_rnd_next', C['red'], 'Table Scan')]),
			mysql_graph('mysql_write_handlers', 'MySQL Write Handlers', 'rows per second', [
				area('handler_write', C['green'], 'Insert'), stack('handler_update', C['yellow'], 'Update'), stack('handler_delete', C['red'], 'Delete')]),
			mysql_graph('mysql_transaction_handlers', 'MySQL Transaction Handlers', 'per second', [
				area('handler_commit', C['green'], 'Commit'), line2('handler_rollback', C['red'], 'Rollback'),
				line1('handler_savepoint', C['blue'], 'Savepoint'), line1('handler_savepoint_rollback', C['dorange'], 'Savepoint Rollback'),
				line1('handler_prepare', C['purple'], 'Prepare')])]),
		mysql_query('mysql_command_counters', 'MySQL Command Counters', 'mysql',
			['com_begin', 'com_commit', 'com_rollback', 'com_replace', 'com_insert_select', 'com_replace_select', 'com_update_multi',
				'com_delete_multi', 'com_load', 'com_call_procedure', 'com_stmt_prepare', 'com_stmt_execute', 'com_stmt_close'],
			[mysql_graph('mysql_transactions', 'MySQL Transactions', 'per second', [
				area('com_commit', C['green'], 'Commit'), line2('com_rollback', C['red'], 'Rollback'), line1('com_begin', C['blue'], 'Begin')]),
			mysql_graph('mysql_other_commands', 'MySQL Other Write Commands', 'per second', [
				area('com_replace', C['blue'], 'Replace'), stack('com_insert_select', C['green'], 'Insert Select'),
				stack('com_replace_select', C['teal'], 'Replace Select'), stack('com_update_multi', C['yellow'], 'Multi Table Update'),
				stack('com_delete_multi', C['red'], 'Multi Table Delete'), stack('com_load', C['purple'], 'Load Data'),
				line1('com_call_procedure', C['slate'], 'Procedure Calls')]),
			mysql_graph('mysql_prepared_statements', 'MySQL Prepared Statements', 'per second', [
				area('com_stmt_execute', C['green'], 'Execute'), line2('com_stmt_prepare', C['blue'], 'Prepare'),
				line1('com_stmt_close', C['gray'], 'Close')])]),
		mysql_query('mysql_files_tables', 'MySQL Files and Tables', 'mysql',
			['open_files', 'open_tables', 'open_table_definitions', 'opened_files', 'opened_tables', 'opened_table_definitions',
				'table_open_cache_hits', 'table_open_cache_misses', 'table_open_cache_overflows'],
			[mysql_graph('mysql_open_objects', 'MySQL Open Files and Tables', 'open', [
				area('open_tables', C['blue'], 'Tables'), line2('open_table_definitions', C['green'], 'Table Definitions'),
				line2('open_files', C['dorange'], 'Files')]),
			mysql_graph('mysql_openings', 'MySQL File and Table Openings', 'per second', [
				area('opened_tables', C['blue'], 'Tables'), line2('opened_table_definitions', C['green'], 'Table Definitions'),
				line2('opened_files', C['dorange'], 'Files')]),
			mysql_graph('mysql_table_open_cache', 'MySQL Table Open Cache', 'lookups per second', [
				area('table_open_cache_hits', C['green'], 'Hits'), stack('table_open_cache_misses', C['red'], 'Misses'),
				line2('table_open_cache_overflows', C['purple'], 'Overflows')])]),
		mysql_query('mysql_innodb_buffer', 'MySQL InnoDB Buffer Pool', 'mysql',
			['innodb_buffer_pool_bytes_data', 'innodb_buffer_pool_bytes_dirty', 'innodb_pages_created', 'innodb_pages_read', 'innodb_pages_written',
				'innodb_buffer_pool_read_ahead', 'innodb_buffer_pool_read_ahead_evicted', 'innodb_buffer_pool_wait_free'],
			[mysql_graph('mysql_innodb_buffer_memory', 'MySQL InnoDB Buffer Pool Data', 'bytes', [
				area('innodb_buffer_pool_bytes_data', C['blue'], 'Data'), line2('innodb_buffer_pool_bytes_dirty', C['red'], 'Dirty')], base=1024),
			mysql_graph('mysql_innodb_page_activity', 'MySQL InnoDB Page Activity', 'pages per second', [
				area('innodb_pages_read', C['in'], 'Read'), line2('innodb_pages_written', C['out'], 'Written'),
				line1('innodb_pages_created', C['dorange'], 'Created')]),
			mysql_graph('mysql_innodb_read_ahead', 'MySQL InnoDB Read Ahead and Free Page Waits', 'per second', [
				area('innodb_buffer_pool_read_ahead', C['green'], 'Pages Read Ahead'),
				line2('innodb_buffer_pool_read_ahead_evicted', C['dorange'], 'Evicted Unused'),
				line2('innodb_buffer_pool_wait_free', C['red'], 'Free Page Waits')])]),
		mysql_query('mysql_innodb_io', 'MySQL InnoDB I/O', 'mysql',
			['innodb_data_read', 'innodb_data_written', 'innodb_data_reads', 'innodb_data_writes', 'innodb_data_fsyncs', 'innodb_os_log_written',
				'innodb_log_write_requests', 'innodb_log_writes', 'innodb_log_waits',
				'innodb_data_pending_reads', 'innodb_data_pending_writes', 'innodb_data_pending_fsyncs'],
			[mysql_graph('mysql_innodb_data_bytes', 'MySQL InnoDB Data Throughput', 'bytes per second', [
				area('innodb_data_read', C['in'], 'Read'), line2('innodb_data_written', C['out'], 'Written')], base=1024),
			mysql_graph('mysql_innodb_data_ops', 'MySQL InnoDB Data Operations', 'operations per second', [
				area('innodb_data_reads', C['in'], 'Reads'), line2('innodb_data_writes', C['out'], 'Writes'),
				line2('innodb_data_fsyncs', C['dorange'], 'Fsyncs')]),
			mysql_graph('mysql_innodb_redo_bytes', 'MySQL InnoDB Redo Log Written', 'bytes per second', [
				area('innodb_os_log_written', C['purple'], 'Redo Written')], base=1024),
			mysql_graph('mysql_innodb_redo_ops', 'MySQL InnoDB Redo Log Operations', 'per second', [
				area('innodb_log_write_requests', C['blue'], 'Write Requests'), line2('innodb_log_writes', C['green'], 'Writes'),
				line2('innodb_log_waits', C['red'], 'Log Buffer Waits')]),
			mysql_graph('mysql_innodb_pending_io', 'MySQL InnoDB Pending I/O', 'operations', [
				area('innodb_data_pending_reads', C['in'], 'Reads'), stack('innodb_data_pending_writes', C['out'], 'Writes'),
				stack('innodb_data_pending_fsyncs', C['dorange'], 'Fsyncs')])]),
		mysql_query('mysql_server_flavor', 'MySQL Server Specific', 'mysql',
			['innodb_rows_read', 'innodb_rows_inserted', 'innodb_rows_updated', 'innodb_rows_deleted',
				'innodb_checkpoint_age', 'innodb_checkpoint_max_age', 'memory_used'],
			[mysql_graph('mysql_innodb_rows', 'MySQL InnoDB Row Operations', 'rows per second', [
				area('innodb_rows_read', C['green'], 'Read'), line2('innodb_rows_inserted', C['blue'], 'Inserted'),
				line2('innodb_rows_updated', C['yellow'], 'Updated'), line2('innodb_rows_deleted', C['red'], 'Deleted')]),
			mysql_graph('mariadb_checkpoint_age', 'MariaDB InnoDB Checkpoint Age', 'bytes', [
				area('innodb_checkpoint_age', C['blue'], 'Checkpoint Age'), line2('innodb_checkpoint_max_age', C['red'], 'Maximum')], base=1024),
			mysql_graph('mariadb_memory', 'MariaDB Memory Used', 'bytes', [area('memory_used', C['teal'], 'Memory Used')], base=1024)]),
		mysql_query('mysql_innodb_metrics', 'MySQL InnoDB Metrics', 'mysql_innodb',
			['trx_rseg_history_len', 'lock_deadlocks', 'lock_timeouts', 'lock_row_lock_current_waits', 'lock_row_lock_waits', 'lock_row_lock_time',
				'log_lsn_checkpoint_age', 'log_max_modified_age_async'],
			[mysql_graph('mysql_innodb_history', 'MySQL InnoDB History List Length', 'undo log entries', [
				area('trx_rseg_history_len', C['dorange'], 'History List Length')]),
			mysql_graph('mysql_innodb_deadlocks', 'MySQL InnoDB Deadlocks and Lock Timeouts', 'per second', [
				line2('lock_deadlocks', C['red'], 'Deadlocks'), line2('lock_timeouts', C['purple'], 'Lock Wait Timeouts')]),
			mysql_graph('mysql_innodb_row_lock_waits', 'MySQL InnoDB Row Lock Waits', 'waits', [
				area('lock_row_lock_current_waits', C['yellow'], 'Waiting Now'), line2('lock_row_lock_waits', C['red'], 'Waits per Second')]),
			mysql_graph('mysql_innodb_row_lock_time', 'MySQL InnoDB Row Lock Time', 'milliseconds per second', [
				area('lock_row_lock_time', C['red'], 'Time Waited')]),
			mysql_graph('mysql_innodb_checkpoint_age', 'MySQL InnoDB Checkpoint Age', 'bytes', [
				area('log_lsn_checkpoint_age', C['blue'], 'Checkpoint Age'), line2('log_max_modified_age_async', C['red'], 'Async Flush Point')],
				base=1024)]),
		mysql_query('mysql_replication', 'MySQL Replication', 'mysql',
			['slave_seconds_behind_master', 'slave_seconds_behind_source'],
			[mysql_graph('mysql_replication_lag', 'MySQL Replication Lag', 'seconds', [
				area('slave_seconds_behind_master', C['dorange'], 'Behind Primary'),
				area('slave_seconds_behind_source', C['red'], 'Behind Source')])],
			requires='slave_seconds_behind_master|slave_seconds_behind_source'),
		mysql_query('mysql_galera', 'MySQL Galera Cluster', 'mysql',
			['wsrep_cluster_size', 'wsrep_local_recv_queue', 'wsrep_local_send_queue', 'wsrep_flow_control_paused'],
			[mysql_graph('mysql_galera_size', 'MySQL Galera Cluster Size', 'nodes', [line2('wsrep_cluster_size', C['blue'], 'Nodes')]),
			mysql_graph('mysql_galera_queues', 'MySQL Galera Queues', 'write sets', [
				area('wsrep_local_recv_queue', C['in'], 'Receive Queue'), line2('wsrep_local_send_queue', C['out'], 'Send Queue')]),
			mysql_graph('mysql_galera_flow_control', 'MySQL Galera Flow Control', 'fraction of time paused', [
				area('wsrep_flow_control_paused', C['red'], 'Paused')], upper=1)],
			requires='wsrep_local_recv_queue'),
		mysql_query('mysql_caches', 'MySQL MyISAM and Aria Caches', 'mysql',
			['key_read_requests', 'key_reads', 'key_write_requests', 'key_writes',
				'aria_pagecache_read_requests', 'aria_pagecache_reads', 'aria_pagecache_write_requests', 'aria_pagecache_writes'],
			[mysql_graph('mysql_key_cache', 'MySQL MyISAM Key Cache', 'blocks per second', [
				area('key_read_requests', C['green'], 'Read Requests'), line2('key_reads', C['red'], 'Disk Reads'),
				line1('key_write_requests', C['blue'], 'Write Requests'), line1('key_writes', C['dorange'], 'Disk Writes')]),
			mysql_graph('mariadb_aria_cache', 'MariaDB Aria Page Cache', 'pages per second', [
				area('aria_pagecache_read_requests', C['green'], 'Read Requests'), line2('aria_pagecache_reads', C['red'], 'Disk Reads'),
				line1('aria_pagecache_write_requests', C['blue'], 'Write Requests'), line1('aria_pagecache_writes', C['dorange'], 'Disk Writes')])]),
	] + MYSQL_DETAIL + MYSQL_PERF_SCHEMA + MYSQL_LIMITS,
})


# --------------------------------------------------------------------------
# XML writers, in Cacti's template export layout
# --------------------------------------------------------------------------

def x(tag, value, indent):
	return '%s<%s>%s</%s>\n' % ('\t' * indent, tag, escape(str(value)), tag)


def data_input_methods():
	out = ''

	methods = [
		(STREAM_DATA, 'Stream Data', 7, [
			(FIELD_VALUE, 'The value returned be the stream service', 'out', 'value', '', 'on'),
			(FIELD_PROVIDER, 'The Stream Provider', 'in', 'provider', '', ''),
			(FIELD_CLASS, 'The Data Class', 'in', 'class', '', ''),
			(FIELD_FIELD, 'The Data Class Field', 'in', 'field', '', ''),
		]),
		(STREAM_QUERY, 'Stream Data (Indexed)', 8, [
			(FIELD_IDX_TYPE, 'Index Type', 'in', 'index_type', 'index_type', ''),
			(FIELD_IDX_VALUE, 'Index Value', 'in', 'index_value', 'index_value', ''),
			(FIELD_OUT_TYPE, 'Output Type ID', 'in', 'output_type', 'output_type', ''),
		]),
	]

	for hash32, name, type_id, fields in methods:
		out += '\t<%s>\n' % ref('data_input_method', hash32)
		out += x('name', name, 2) + x('type_id', type_id, 2) + x('input_string', '', 2)
		out += '\t\t<fields>\n'

		for fhash, fname, direction, data_name, type_code, update_rra in fields:
			out += '\t\t\t<%s>\n' % ref('data_input_field', fhash)
			out += x('name', fname, 4) + x('update_rra', update_rra, 4) + x('regexp_match', '', 4) + x('allow_nulls', '', 4)
			out += x('type_code', type_code, 4) + x('input_output', direction, 4) + x('data_name', data_name, 4)
			out += '\t\t\t</%s>\n' % ref('data_input_field', fhash)

		out += '\t\t</fields>\n\t</%s>\n' % ref('data_input_method', hash32)

	return out


def cdefs():
	out = ''

	for key, (name, items) in CDEFS.items():
		hash32 = h('cdef', key)
		out   += '\t<%s>\n' % ref('cdef', hash32) + x('name', name, 2) + '\t\t<items>\n'

		for seq, (itype, value) in enumerate(items, 1):
			ihash = ref('cdef_item', h('cdef_item', '%s:%d' % (key, seq)))
			out += '\t\t\t<%s>\n' % ihash + x('sequence', seq, 4) + x('type', itype, 4) + x('value', value, 4) + '\t\t\t</%s>\n' % ihash

		out += '\t\t</items>\n\t</%s>\n' % ref('cdef', hash32)

	return out


def gprint_presets():
	out = ''

	for key, (name, text) in GPRINTS.items():
		hash32 = ref('gprint_preset', h('gprint_preset', key))
		out   += '\t<%s>\n' % hash32 + x('name', name, 2) + x('gprint_text', text, 2) + '\t</%s>\n' % hash32

	return out


def index_suffix(dt, indexed):
	"""The index in names and titles, which a query with a single instance per Device leaves out."""
	return ' - |query_%s|' % field_key(dt['index']) if indexed and dt.get('title_index', True) else ''


def data_template(dev, dt, indexed):
	provider = dev['provider']
	key      = '%s:%s' % (dev['key'], dt['key'])
	hash32   = h('data_template', key)
	name     = '%s - %s' % (dev['prefix'], dt['name'])
	ds_name  = '|host_description| - %s' % name + index_suffix(dt, indexed)

	out  = '\t<%s>\n' % ref('data_template', hash32) + x('name', name, 2)
	out += '\t\t<ds>\n'
	out += x('t_name', 'on' if indexed else '', 3) + x('name', ds_name, 3) + x('data_source_path', '', 3)
	out += x('data_input_id', ref('data_input_method', STREAM_QUERY if indexed else STREAM_DATA), 3)
	out += x('t_data_source_profile_id', '', 3) + x('data_source_profile_id', ref('data_source_profile', PROFILE_1MIN), 3)
	out += x('t_rrd_step', '', 3) + x('rrd_step', 60, 3) + x('t_active', '', 3) + x('active', 'on', 3)
	out += '\t\t</ds>\n\t\t<items>\n'

	for field in dt['fields']:
		f     = spec_field(dev, dt, field)
		ihash = ref('data_template_item', h('data_template_item', '%s:%s' % (key, field)))
		out += '\t\t\t<%s>\n' % ihash
		out += x('t_data_source_name', '', 4) + x('data_source_name', f['ds_name'], 4)
		out += x('t_rrd_minimum', '', 4) + x('rrd_minimum', dev.get('min_default', 0) if f.get('min') is None else f['min'], 4)
		out += x('t_rrd_maximum', '', 4) + x('rrd_maximum', 'U' if f.get('max') is None else f['max'], 4)
		out += x('t_data_source_type_id', '', 4) + x('data_source_type_id', DS_TYPES[f['type']], 4)
		out += x('t_rrd_heartbeat', '', 4) + x('rrd_heartbeat', 600, 4)
		out += x('t_data_input_field_id', '', 4) + x('data_input_field_id', 0, 4)
		out += '\t\t\t</%s>\n' % ihash

	out += '\t\t</items>\n\t\t<data>\n'

	if indexed:
		data = [(FIELD_IDX_TYPE, 'on', ''), (FIELD_IDX_VALUE, 'on', ''), (FIELD_OUT_TYPE, 'on', '')]
	else:
		data = [(FIELD_PROVIDER, '', dev.get('stream_provider', provider)), (FIELD_CLASS, '', dt['class']), (FIELD_FIELD, '', '')]

	for seq, (fhash, t_value, value) in enumerate(data):
		out += '\t\t\t<item_%03d>\n' % seq
		out += x('data_input_field_id', ref('data_input_field', fhash), 4) + x('t_value', t_value, 4) + x('value', value, 4)
		out += '\t\t\t</item_%03d>\n' % seq

	out += '\t\t</data>\n\t</%s>\n' % ref('data_template', hash32)

	return out


GRAPH_DEFAULTS = [
	('image_format_id', 3), ('height', 200), ('width', 700), ('base_value', 1000), ('slope_mode', 'on'), ('auto_scale', 'on'),
	('auto_scale_opts', 2), ('auto_scale_log', ''), ('scale_log_units', ''), ('auto_scale_rigid', ''), ('upper_limit', 100),
	('lower_limit', 0), ('unit_value', ''), ('unit_exponent_value', ''), ('unit_length', ''), ('no_gridfit', ''), ('alt_y_grid', ''),
	('right_axis', ''), ('right_axis_label', ''), ('right_axis_format', 0), ('right_axis_formatter', 0), ('left_axis_formatter', 0),
	('auto_padding', 'on'), ('dynamic_labels', ''), ('force_rules_legend', ''), ('tab_width', 40), ('legend_position', 0),
	('legend_direction', 0),
]

ITEM_TYPES = {'AREA': AREA, 'STACK': STACK, 'LINE1': LINE1, 'LINE2': LINE2}
LINE_WIDTHS = {'AREA': '0.00', 'STACK': '0.00', 'LINE1': '1.00', 'LINE2': '2.00'}


def graph_template(dev, dt, graph, indexed):
	key    = '%s:%s:%s' % (dev['key'], dt['key'], graph['key'])
	hash32 = h('graph_template', key)
	name   = '%s - %s' % (dev['prefix'], graph['name'])
	title  = '|host_description| - %s' % graph['name'] + index_suffix(dt, indexed)

	settings = dict(GRAPH_DEFAULTS)
	settings['base_value'] = graph.get('base', 1000)

	if 'upper' in graph:
		settings['upper_limit'] = graph['upper']

	if graph.get('rigid'):
		settings['auto_scale_rigid'] = 'on'

	# Temperatures and pressures are graphed around their values instead of from zero
	if 'autoscale' in graph:
		settings['auto_scale_opts'] = graph['autoscale']

	out  = '\t<%s>\n' % ref('graph_template', hash32) + x('name', name, 2)
	out += x('class', graph['gclass'], 2)
	out += x('multiple', '', 2) + x('test_source', '', 2)
	out += '\t\t<graph>\n'
	out += x('t_title', 'on' if indexed else '', 3) + x('title', title, 3)
	out += x('t_vertical_label', '', 3) + x('vertical_label', graph['label'], 3)

	for field, _ in GRAPH_DEFAULTS:
		out += x('t_' + field, '', 3) + x(field, settings[field], 3)

	out += '\t\t</graph>\n\t\t<items>\n'

	width  = max(len(i[3]) for i in graph['items'])
	seq    = 0
	inputs = {}
	kept   = SHIPPED_ITEMS.get(hash32, {})
	taken  = set(kept.values())
	seen   = {}

	for kind, field, color, label, cdef in graph['items']:
		spec    = spec_field(dev, dt, field)
		gprint  = gprint_ref(item_gprint(graph, field, spec.get('type'), cdef))

		task    = ref('data_template_item', h('data_template_item', '%s:%s:%s' % (dev['key'], dt['key'], field)))
		cdef_id = 0

		if cdef == CDEF_BITS:
			cdef_id = ref('cdef', CDEF_BITS)
		elif cdef in CDEFS:
			cdef_id = ref('cdef', h('cdef', cdef))

		rows = [
			(ITEM_TYPES[kind], color, CF_AVERAGE, label.ljust(width), '', LINE_WIDTHS[kind]),
			(GPRINT, '0', CF_LAST, 'Current:', '', '1.00'),
			(GPRINT, '0', CF_AVERAGE, 'Average:', '', '1.00'),
			(GPRINT, '0', CF_MAX, 'Maximum:', 'on', '1.00'),
		]

		for gtype, gcolor, cf, text, hard_return, line_width in rows:
			seq += 1
			identity = (task[-32:], str(gtype), str(cf))
			seen[identity] = seen.get(identity, 0) + 1
			ihash = kept.get(identity + (seen[identity],))

			# A new item must not take the hash a shipped item of this graph already has
			if ihash is None:
				ihash = h('graph_template_item', '%s:%d' % (key, seq))

				if ihash in taken:
					ihash = h('graph_template_item', '%s:%s:%s:%s:%d' % ((key,) + identity + (seen[identity],)))

			taken.add(ihash)
			inputs.setdefault(field, []).append(ihash)

			out += '\t\t\t<%s>\n' % ref('graph_template_item', ihash)
			out += x('graph_type_id', gtype, 4) + x('task_item_id', task, 4) + x('color_id', gcolor, 4) + x('alpha', 'FF', 4)
			out += x('consolidation_function_id', cf, 4) + x('cdef_id', cdef_id, 4) + x('vdef_id', 0, 4) + x('shift', '', 4) + x('value', '', 4)
			out += x('gprint_id', gprint, 4) + x('textalign', '', 4) + x('text_format', text, 4)
			out += x('hard_return', hard_return, 4) + x('line_width', line_width, 4) + x('dashes', '', 4) + x('dash_offset', 0, 4)
			out += x('sequence', seq, 4)
			out += '\t\t\t</%s>\n' % ref('graph_template_item', ihash)

	out += '\t\t</items>\n\t\t<inputs>\n'

	for field, hashes in inputs.items():
		ihash = ref('graph_template_input', h('graph_template_input', '%s:%s' % (key, field)))
		label = next(i[3] for i in graph['items'] if i[1] == field)
		out += '\t\t\t<%s>\n' % ihash
		out += x('name', '%s Data Source' % label, 4) + x('description', '', 4) + x('column_name', 'task_item_id', 4)
		out += x('items', '|'.join(ref('graph_template', i) for i in hashes), 4)
		out += '\t\t\t</%s>\n' % ihash

	out += '\t\t</inputs>\n\t</%s>\n' % ref('graph_template', hash32)

	return out


def query_description(dev, q, prefix):
	article = 'an' if dev['provider'] in ('otlp', 'openconfig_gnmi') else 'a'

	return '%s %s that %s %s stream reports' % (prefix, q['name'], article, dev['prefix'])


def data_query(dev, q):
	key    = '%s:%s' % (dev['key'], q['key'])
	hash32 = h('data_query', key)
	name   = '%s - %s' % (dev['prefix'], q['name'])
	index  = field_key(q['index'])

	out  = '\t<%s>\n' % ref('data_query', hash32) + x('name', name, 2)
	out += x('description', query_description(dev, q, 'Queries the'), 2)
	out += x('xml_path', QUERY_PATH + '%s_%s.xml' % (dev['provider'], q['key']), 2)
	out += x('data_input_id', ref('data_input_method', STREAM_QUERY), 2)
	out += '\t\t<graphs>\n'

	for graph in q['graphs']:
		gkey  = '%s:%s' % (key, graph['key'])
		ghash = ref('data_query_graph', h('data_query_graph', gkey))
		out += '\t\t\t<%s>\n' % ghash
		out += x('graph_template_id', ref('graph_template', h('graph_template', '%s:%s' % (key, graph['key']))), 4)
		out += x('name', graph['name'], 4) + '\t\t\t\t<rrd>\n'

		for seq, field in enumerate(q['fields']):
			out += '\t\t\t\t\t<item_%03d>\n' % seq
			out += x('snmp_field_name', field_key(field), 6)
			out += x('data_template_id', ref('data_template', h('data_template', key)), 6)
			out += x('data_template_rrd_id', ref('data_template_item', h('data_template_item', '%s:%s' % (key, field))), 6)
			out += '\t\t\t\t\t</item_%03d>\n' % seq

		out += '\t\t\t\t</rrd>\n\t\t\t\t<sv_graph>\n'
		shash = ref('data_query_sv_graph', h('data_query_sv_graph', gkey))
		out += '\t\t\t\t\t<%s>\n' % shash + x('field_name', 'title', 6) + x('sequence', 1, 6)
		out += x('text', '|host_description| - %s' % graph['name'] + index_suffix(q, True), 6) + '\t\t\t\t\t</%s>\n' % shash

		# A label naming a query field, such as |query_unit|, is only filled in through a suggested value
		if '|query_' in graph['label']:
			lhash = ref('data_query_sv_graph', h('data_query_sv_graph', gkey + ':vertical_label'))
			out += '\t\t\t\t\t<%s>\n' % lhash + x('field_name', 'vertical_label', 6) + x('sequence', 1, 6)
			out += x('text', graph['label'], 6) + '\t\t\t\t\t</%s>\n' % lhash
		out += '\t\t\t\t</sv_graph>\n\t\t\t\t<sv_data_source>\n'
		dhash = ref('data_query_sv_data_source', h('data_query_sv_data_source', gkey))
		out += '\t\t\t\t\t<%s>\n' % dhash + x('field_name', 'name', 6)
		out += x('data_template_id', ref('data_template', h('data_template', key)), 6) + x('sequence', 1, 6)
		out += x('text', '|host_description| - %s %s' % (dev['prefix'], q['name']) + index_suffix(q, True), 6)
		out += '\t\t\t\t\t</%s>\n' % dhash
		out += '\t\t\t\t</sv_data_source>\n\t\t\t</%s>\n' % ghash

	out += '\t\t</graphs>\n\t</%s>\n' % ref('data_query', hash32)

	return out


def resource_xml(dev, q):
	"""The Stream data query file read by the plugin's run_data_query hook."""
	index  = field_key(q['index'])
	source = q.get('index_source', 'class' if 'filter' in q else 'class_index')

	out  = '<interface>\n'
	out += x('name', '%s - %s' % (dev['prefix'], q['name']), 1)
	out += x('description', query_description(dev, q, 'The'), 1)
	out += '\t<stream>\n'
	out += x('provider', dev.get('stream_provider', dev['provider']), 2)
	out += x('catalogue', dev['provider'], 2)

	if source == 'class':
		out += x('catalogue_class', q.get('catalogue_class', q['class']), 2)
		out += x('index_source', 'class', 2)

		if 'filter' in q:
			out += '\t\t<filter>\n' + x('tag', q['filter'][0], 3) + x('value', q['filter'][1], 3) + '\t\t</filter>\n'

		if 'class_match' in q:
			out += x('class_match', q['class_match'], 2)
	else:
		out += x('class', q['class'], 2)

		if 'catalogue_class' in q:
			out += x('catalogue_class', q['catalogue_class'], 2)

		out += x('index_source', source, 2)

	if 'requires' in q:
		out += x('requires', q['requires'], 2)

	if q.get('requires_nonzero'):
		out += x('requires_nonzero', 'on', 2)

	if 'index_exclude' in q:
		out += x('index_exclude', q['index_exclude'], 2)

	# Interface graphs repeat what SNMP graphs on a Device that is also polled
	if any(g['name'].startswith('Interface') for g in q['graphs']):
		out += x('overlaps', 'snmp_interface', 2)

	out += '\t</stream>\n'
	out += x('index_order', index, 1) + x('index_order_type', 'alphabetic', 1)
	out += x('index_title_format', '|chosen_order_field|', 1)
	out += '\t<fields>\n'
	out += '\t\t<%s>\n' % index + x('name', q['index_title'], 3) + x('direction', 'input', 3) + x('query_name', 'index', 3)
	out += '\t\t</%s>\n' % index

	for key, title, query_name in q.get('inputs', []):
		out += '\t\t<%s>\n' % key + x('name', title, 3) + x('direction', 'input', 3) + x('query_name', query_name, 3)
		out += '\t\t</%s>\n' % key

	for field in q['fields']:
		f   = spec_field(dev, q, field)
		key = field_key(field)
		out += '\t\t<%s>\n' % key + x('name', f.get('description') or field, 3) + x('direction', 'output', 3)
		out += x('query_name', field, 3) + '\t\t</%s>\n' % key

	out += '\t</fields>\n</interface>\n'

	return out


def included_devices(dev):
	"""The Device Templates that dev includes.  An include is one level deep, so a
	typo or a nested include would lose objects without notice; both are errors."""
	parts = []

	for key in dev.get('include', []):
		found = [d for d in DEVICES if d['key'] == key]

		if not found:
			raise ValueError('%s includes the unknown Device Template %s' % (dev['key'], key))

		if found[0].get('include'):
			raise ValueError('%s includes %s, which includes others; includes are one level deep' % (dev['key'], key))

		parts.append(found[0])

	return parts


def host_template(dev):
	hash32  = h('host_template', dev['key'])
	graphs  = []
	queries = []

	# A Device Template that includes another refers to that template's objects instead of copying them
	for part in included_devices(dev) + [dev]:
		graphs  += [ref('graph_template', h('graph_template', '%s:%s:%s' % (part['key'], dt['key'], g['key']))) for dt in part['data'] for g in dt['graphs']]
		queries += [ref('data_query', h('data_query', '%s:%s' % (part['key'], q['key']))) for q in part['queries']]

	if dev.get('apps'):
		queries += [ref('data_query', h('data_query', '%s:%s' % (APPS['key'], q['key']))) for q in APPS['queries']]

	out  = '\t<%s>\n' % ref('host_template', hash32) + x('name', dev['name'], 2) + x('class', dev['class'], 2)
	out += x('graph_templates', '|'.join(graphs), 2) + x('data_queries', '|'.join(queries), 2)

	return out + '\t</%s>\n' % ref('host_template', hash32)


def main():
	args          = sys.argv[1:]
	allow_removed = '--allow-removed' in args
	args          = [a for a in args if a != '--allow-removed']

	if len(args) != 1:
		sys.exit(__doc__)

	build = args[0]
	os.makedirs(build, exist_ok=True)
	os.makedirs(QUERY_DIR, exist_ok=True)

	body = data_input_methods() + cdefs() + gprint_presets()

	# The shared application queries come before the Device Templates that use them
	for dev in [APPS] + DEVICES:
		for dt in dev['data']:
			body += data_template(dev, dt, False)

			for graph in dt['graphs']:
				body += graph_template(dev, dt, graph, False)

		for q in dev['queries']:
			body += data_template(dev, q, True)

			for graph in q['graphs']:
				body += graph_template(dev, q, graph, True)

			body += data_query(dev, q)

			with open(os.path.join(QUERY_DIR, '%s_%s.xml' % (dev['provider'], q['key'])), 'w') as fh:
				fh.write(resource_xml(dev, q))

		if dev is not APPS:
			body += host_template(dev)

	# Cacti matches imported objects by hash, so a lost hash orphans what was imported with it
	shipped, defined = shipped_hashes(body)
	missing          = shipped - defined

	if missing and not allow_removed:
		for code, hash32 in sorted(missing):
			print('build_templates.py: hash_%s%s%s of the shipped templates is no longer built' % (code, VERSION, hash32), file=sys.stderr)

		sys.exit('build_templates.py: %d shipped hashes would be lost; restore their objects or rerun with --allow-removed' % len(missing))

	with open(os.path.join(build, 'stream_device_templates.import.xml'), 'w') as fh:
		fh.write('<cacti>\n' + body + '</cacti>\n')

	graphs = sum(len(d['graphs']) for dev in [APPS] + DEVICES for d in dev['data'] + dev['queries'])

	print('%d device templates, %d graph templates, %d data queries' % (len(DEVICES), graphs, sum(len(d['queries']) for d in [APPS] + DEVICES)), file=sys.stderr)


if __name__ == '__main__':
	main()
