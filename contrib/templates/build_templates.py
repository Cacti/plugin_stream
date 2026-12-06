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
a hash and an updated package imports over the previous one.

Usage: build_templates.py BUILD_DIR
"""

import hashlib
import json
import os
import sys
from xml.sax.saxutils import escape

PLUGIN_DIR = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
QUERY_DIR  = os.path.join(PLUGIN_DIR, 'resource', 'stream_queries')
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


def load_catalogue(provider):
	with open(os.path.join(PLUGIN_DIR, 'catalogue', provider + '.json')) as fh:
		doc = json.load(fh)

	return {c['class']: c for c in doc['classes']}


CATALOGUES = {p: load_catalogue(p) for p in ('telegraf', 'collectd', 'statsd', 'telegraf_statsd')}


def cat_field(provider, cls, field):
	for f in CATALOGUES[provider][cls]['fields']:
		if f['field'] == field:
			return f

	raise KeyError('%s %s %s is not catalogued' % (provider, cls, field))


def field_key(name):
	"""Data query field names are XML element names."""
	key = ''.join(c if c.isalnum() or c == '_' else '_' for c in name)

	return key if key[0].isalpha() else 'f' + key


# --------------------------------------------------------------------------
# Specification
#
# A device template lists its data templates ('data', one instance per Device)
# and its Stream data queries ('queries', one instance per index).  Each names
# the catalogued class and fields it stores and the graphs drawn from them.
# Graph items are (kind, field, color, label[, cdef]); every item gets a
# Current, Average and Maximum legend.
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
		],
		'queries': [
			{'key': 'cpu', 'name': 'CPU', 'class': 'cpu', 'index': 'cpu', 'index_title': 'CPU',
				'fields': ['usage_user', 'usage_system', 'usage_iowait', 'usage_nice', 'usage_irq', 'usage_softirq', 'usage_steal', 'usage_idle'],
				'graphs': [{'key': 'cpu', 'name': 'CPU Utilization', 'gclass': 'cpu', 'label': 'percent', 'upper': 100, 'rigid': True, 'items': [
					area('usage_user', C['blue'], 'User'), stack('usage_system', C['red'], 'System'), stack('usage_iowait', C['yellow'], 'IO Wait'),
					stack('usage_nice', C['green'], 'Nice'), stack('usage_irq', C['purple'], 'IRQ'), stack('usage_softirq', C['orange'], 'Soft IRQ'),
					stack('usage_steal', C['gray'], 'Steal')]}]},
			{'key': 'disk', 'name': 'Disk Space', 'class': 'disk', 'index': 'path', 'index_title': 'Mount Point',
				'fields': ['used', 'free', 'total', 'used_percent', 'inodes_used', 'inodes_free', 'inodes_total'],
				'graphs': [
					{'key': 'disk', 'name': 'Disk Space', 'gclass': 'disk', 'label': 'bytes', 'base': 1024, 'items': [
						area('used', C['blue'], 'Used'), stack('free', C['green'], 'Free'), line1('total', C['slate'], 'Total')]},
					{'key': 'inodes', 'name': 'Disk Inodes', 'gclass': 'disk', 'label': 'inodes', 'items': [
						area('inodes_used', C['purple'], 'Used'), stack('inodes_free', C['teal'], 'Free'), line1('inodes_total', C['slate'], 'Total')]}]},
			{'key': 'diskio', 'name': 'Disk I/O', 'class': 'diskio', 'index': 'name', 'index_title': 'Device',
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
		],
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
			'fields': ['usage_percent'],
			'graphs': [{'key': 'docker_cpu', 'name': 'Container CPU', 'gclass': 'cpu', 'label': 'percent of one CPU', 'items': [
				area('usage_percent', C['blue'], 'CPU')]}]},
		{'key': 'docker_mem', 'name': 'Container Memory', 'class': 'docker_container_mem', 'index': 'container_name', 'index_title': 'Container',
			'fields': ['usage', 'limit', 'usage_percent'],
			'graphs': [{'key': 'docker_mem', 'name': 'Container Memory', 'gclass': 'mem', 'label': 'bytes', 'base': 1024, 'items': [
				area('usage', C['blue'], 'Used'), line1('limit', C['slate'], 'Limit')]}]},
		{'key': 'docker_net', 'name': 'Container Network', 'class': 'docker_container_net', 'index': 'container_name', 'index_title': 'Container',
			'fields': ['rx_bytes', 'tx_bytes', 'rx_packets', 'tx_packets', 'rx_errors', 'tx_errors', 'rx_dropped', 'tx_dropped'],
			'graphs': [
				{'key': 'docker_net_traffic', 'name': 'Container Traffic', 'gclass': 'net', 'label': 'bits per second', 'items': [
					area('rx_bytes', C['in'], 'Inbound', CDEF_BITS), line1('tx_bytes', C['out'], 'Outbound', CDEF_BITS)]},
				{'key': 'docker_net_packets', 'name': 'Container Packets', 'gclass': 'net', 'label': 'packets per second', 'items': [
					area('rx_packets', C['in'], 'Inbound'), line1('tx_packets', C['out'], 'Outbound'),
					line2('rx_errors', C['red'], 'Errors In'), line2('tx_errors', C['dorange'], 'Errors Out'),
					line1('rx_dropped', C['purple'], 'Drops In'), line1('tx_dropped', C['pink'], 'Drops Out')]}]},
		{'key': 'docker_blkio', 'name': 'Container Block I/O', 'class': 'docker_container_blkio', 'index': 'container_name', 'index_title': 'Container',
			'fields': ['io_service_bytes_recursive_read', 'io_service_bytes_recursive_write', 'io_serviced_recursive_read', 'io_serviced_recursive_write'],
			'graphs': [
				{'key': 'docker_blkio_bytes', 'name': 'Container Disk Throughput', 'gclass': 'diskio', 'label': 'bytes per second', 'base': 1024, 'items': [
					area('io_service_bytes_recursive_read', C['in'], 'Read'), line2('io_service_bytes_recursive_write', C['out'], 'Write')]},
				{'key': 'docker_blkio_ops', 'name': 'Container Disk Operations', 'gclass': 'diskio', 'label': 'operations per second', 'items': [
					area('io_serviced_recursive_read', C['in'], 'Reads'), line2('io_serviced_recursive_write', C['out'], 'Writes')]}]},
	],
}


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


def cdef_ms_percent():
	hash32 = h('cdef', CDEF_MS_PERCENT)
	items  = [(4, 'CURRENT_DATA_SOURCE'), (6, '10'), (2, '4')]
	out    = '\t<%s>\n' % ref('cdef', hash32) + x('name', 'Stream - Milliseconds per Second to Percent', 2) + '\t\t<items>\n'

	for seq, (itype, value) in enumerate(items, 1):
		ihash = ref('cdef_item', h('cdef_item', '%s:%d' % (CDEF_MS_PERCENT, seq)))
		out += '\t\t\t<%s>\n' % ihash + x('sequence', seq, 4) + x('type', itype, 4) + x('value', value, 4) + '\t\t\t</%s>\n' % ihash

	return out + '\t\t</items>\n\t</%s>\n' % ref('cdef', hash32)


def data_template(dev, dt, indexed):
	provider = dev['provider']
	key      = '%s:%s' % (dev['key'], dt['key'])
	hash32   = h('data_template', key)
	name     = '%s - %s' % (dev['prefix'], dt['name'])
	ds_name  = '|host_description| - %s' % name + (' - |query_%s|' % field_key(dt['index']) if indexed else '')

	out  = '\t<%s>\n' % ref('data_template', hash32) + x('name', name, 2)
	out += '\t\t<ds>\n'
	out += x('t_name', 'on' if indexed else '', 3) + x('name', ds_name, 3) + x('data_source_path', '', 3)
	out += x('data_input_id', ref('data_input_method', STREAM_QUERY if indexed else STREAM_DATA), 3)
	out += x('t_data_source_profile_id', '', 3) + x('data_source_profile_id', ref('data_source_profile', PROFILE_1MIN), 3)
	out += x('t_rrd_step', '', 3) + x('rrd_step', 60, 3) + x('t_active', '', 3) + x('active', 'on', 3)
	out += '\t\t</ds>\n\t\t<items>\n'

	for field in dt['fields']:
		f     = cat_field(provider, dt['class'], field)
		ihash = ref('data_template_item', h('data_template_item', '%s:%s' % (key, field)))
		out += '\t\t\t<%s>\n' % ihash
		out += x('t_data_source_name', '', 4) + x('data_source_name', f['ds_name'], 4)
		out += x('t_rrd_minimum', '', 4) + x('rrd_minimum', 0 if f.get('min') is None else f['min'], 4)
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
	title  = '|host_description| - %s' % graph['name'] + (' - |query_%s|' % field_key(dt['index']) if indexed else '')

	settings = dict(GRAPH_DEFAULTS)
	settings['base_value'] = graph.get('base', 1000)

	if 'upper' in graph:
		settings['upper_limit'] = graph['upper']

	if graph.get('rigid'):
		settings['auto_scale_rigid'] = 'on'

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

	for kind, field, color, label, cdef in graph['items']:
		cat_field(dev['provider'], dt['class'], field)

		task    = ref('data_template_item', h('data_template_item', '%s:%s:%s' % (dev['key'], dt['key'], field)))
		cdef_id = 0

		if cdef == CDEF_BITS:
			cdef_id = ref('cdef', CDEF_BITS)
		elif cdef == CDEF_MS_PERCENT:
			cdef_id = ref('cdef', h('cdef', CDEF_MS_PERCENT))

		rows = [
			(ITEM_TYPES[kind], color, CF_AVERAGE, label.ljust(width), '', LINE_WIDTHS[kind]),
			(GPRINT, '0', CF_LAST, 'Current:', '', '1.00'),
			(GPRINT, '0', CF_AVERAGE, 'Average:', '', '1.00'),
			(GPRINT, '0', CF_MAX, 'Maximum:', 'on', '1.00'),
		]

		for gtype, gcolor, cf, text, hard_return, line_width in rows:
			seq += 1
			ihash = h('graph_template_item', '%s:%d' % (key, seq))
			inputs.setdefault(field, []).append(ihash)

			out += '\t\t\t<%s>\n' % ref('graph_template_item', ihash)
			out += x('graph_type_id', gtype, 4) + x('task_item_id', task, 4) + x('color_id', gcolor, 4) + x('alpha', 'FF', 4)
			out += x('consolidation_function_id', cf, 4) + x('cdef_id', cdef_id, 4) + x('vdef_id', 0, 4) + x('shift', '', 4) + x('value', '', 4)
			out += x('gprint_id', ref('gprint_preset', GPRINT_NORMAL), 4) + x('textalign', '', 4) + x('text_format', text, 4)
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


def data_query(dev, q):
	key    = '%s:%s' % (dev['key'], q['key'])
	hash32 = h('data_query', key)
	name   = '%s - %s' % (dev['prefix'], q['name'])
	index  = field_key(q['index'])

	out  = '\t<%s>\n' % ref('data_query', hash32) + x('name', name, 2)
	out += x('description', 'Queries the %s that a %s stream reports' % (q['name'], dev['prefix']), 2)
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
		out += x('text', '|host_description| - %s - |query_%s|' % (graph['name'], index), 6) + '\t\t\t\t\t</%s>\n' % shash
		out += '\t\t\t\t</sv_graph>\n\t\t\t\t<sv_data_source>\n'
		dhash = ref('data_query_sv_data_source', h('data_query_sv_data_source', gkey))
		out += '\t\t\t\t\t<%s>\n' % dhash + x('field_name', 'name', 6)
		out += x('data_template_id', ref('data_template', h('data_template', key)), 6) + x('sequence', 1, 6)
		out += x('text', '|host_description| - %s %s - |query_%s|' % (dev['prefix'], q['name'], index), 6)
		out += '\t\t\t\t\t</%s>\n' % dhash
		out += '\t\t\t\t</sv_data_source>\n\t\t\t</%s>\n' % ghash

	out += '\t\t</graphs>\n\t</%s>\n' % ref('data_query', hash32)

	return out


def resource_xml(dev, q):
	"""The Stream data query file read by the plugin's run_data_query hook."""
	index = field_key(q['index'])

	out  = '<interface>\n'
	out += x('name', '%s - %s' % (dev['prefix'], q['name']), 1)
	out += x('description', 'The %s that a %s stream reports' % (q['name'], dev['prefix']), 1)
	out += '\t<stream>\n'
	out += x('provider', dev.get('stream_provider', dev['provider']), 2)
	out += x('catalogue', dev['provider'], 2)

	if 'filter' in q:
		out += x('catalogue_class', q['class'], 2)
		out += x('index_source', 'class', 2)
		out += '\t\t<filter>\n' + x('tag', q['filter'][0], 3) + x('value', q['filter'][1], 3) + '\t\t</filter>\n'
	else:
		out += x('class', q['class'], 2)
		out += x('index_source', 'class_index', 2)

	out += '\t</stream>\n'
	out += x('index_order', index, 1) + x('index_order_type', 'alphabetic', 1)
	out += x('index_title_format', '|chosen_order_field|', 1)
	out += '\t<fields>\n'
	out += '\t\t<%s>\n' % index + x('name', q['index_title'], 3) + x('direction', 'input', 3) + x('query_name', 'index', 3)
	out += '\t\t</%s>\n' % index

	for field in q['fields']:
		f   = cat_field(dev['provider'], q['class'], field)
		key = field_key(field)
		out += '\t\t<%s>\n' % key + x('name', f.get('description') or field, 3) + x('direction', 'output', 3)
		out += x('query_name', field, 3) + '\t\t</%s>\n' % key

	out += '\t</fields>\n</interface>\n'

	return out


def host_template(dev):
	hash32  = h('host_template', dev['key'])
	graphs  = [ref('graph_template', h('graph_template', '%s:%s:%s' % (dev['key'], dt['key'], g['key']))) for dt in dev['data'] for g in dt['graphs']]
	queries = [ref('data_query', h('data_query', '%s:%s' % (dev['key'], q['key']))) for q in dev['queries']]

	if dev.get('apps'):
		queries += [ref('data_query', h('data_query', '%s:%s' % (APPS['key'], q['key']))) for q in APPS['queries']]

	out  = '\t<%s>\n' % ref('host_template', hash32) + x('name', dev['name'], 2) + x('class', dev['class'], 2)
	out += x('graph_templates', '|'.join(graphs), 2) + x('data_queries', '|'.join(queries), 2)

	return out + '\t</%s>\n' % ref('host_template', hash32)


def main():
	if len(sys.argv) != 2:
		sys.exit(__doc__)

	build = sys.argv[1]
	os.makedirs(build, exist_ok=True)
	os.makedirs(QUERY_DIR, exist_ok=True)

	body = data_input_methods() + cdef_ms_percent()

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

	with open(os.path.join(build, 'stream_device_templates.import.xml'), 'w') as fh:
		fh.write('<cacti>\n' + body + '</cacti>\n')

	graphs = sum(len(d['graphs']) for dev in [APPS] + DEVICES for d in dev['data'] + dev['queries'])

	print('%d device templates, %d graph templates, %d data queries' % (len(DEVICES), graphs, sum(len(d['queries']) for d in [APPS] + DEVICES)), file=sys.stderr)


if __name__ == '__main__':
	main()
