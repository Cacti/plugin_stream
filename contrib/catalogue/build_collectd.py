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
"""Build catalogue/collectd.json from a collectd checkout and collectd_plugins.json.

The data source types, minimum and maximum come from the checkout's
src/types.db; the plugins, their categories and the (type, type_instance)
pairs each one dispatches come from the curated collectd_plugins.json next to
this script. Field names follow the Stream receiver (process_collectd()):

    type == plugin       base = type_instance
    type_instance != ''  base = type + '_' + type_instance
    otherwise            base = type
    base == ''           base = type
    field = base [+ '_' + dsname]

where '_' + dsname is left out for the data source called 'value'. Series for
which this rule still yields an empty field, or one that starts with '_', are
listed under "unnamed_series" (the key is left out when there are none)
instead of "classes". The complete types.db table is written under "types" so
that receivers of formats without data source types (MQTT, PUTVAL) can look
them up by type name. See collectd_wire_formats.md.

Usage: build_collectd.py /path/to/collectd-checkout > catalogue/collectd.json
       The checkout should be a collectd 5.x tag, for example collectd-5.12.0.
"""

import hashlib
import json
import os
import re
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
PLUGINS_FILE = os.path.join(HERE, 'collectd_plugins.json')

DS_TYPES = {'GAUGE': 'GAUGE', 'COUNTER': 'COUNTER', 'DERIVE': 'DERIVE', 'ABSOLUTE': 'ABSOLUTE'}

UNITS = {
    'apache_bytes': 'bytes', 'bytes': 'bytes', 'df': 'bytes', 'df_complex': 'bytes',
    'disk_octets': 'bytes', 'dns_octets': 'bytes', 'if_octets': 'bytes', 'io_octets': 'bytes',
    'ipt_bytes': 'bytes', 'memcached_octets': 'bytes', 'memory': 'bytes', 'memory_lua': 'bytes',
    'mysql_bpool_bytes': 'bytes', 'mysql_octets': 'bytes', 'pg_db_size': 'bytes',
    'ps_code': 'bytes', 'ps_data': 'bytes', 'ps_rss': 'bytes', 'ps_stacksize': 'bytes',
    'ps_vm': 'bytes', 'swap': 'bytes', 'swap_io': 'bytes', 'total_bytes': 'bytes', 'vf_bytes': 'bytes',
    'percent': 'percent', 'percent_bytes': 'percent', 'percent_inodes': 'percent', 'humidity': 'percent',
    'temperature': 'celsius', 'smart_temperature': 'celsius', 'nvme_temperature': 'celsius',
    'power': 'watts', 'tdp': 'watts', 'voltage': 'volts', 'current': 'amperes',
    'frequency': 'hertz', 'cpufreq': 'hertz', 'fanspeed': 'rpm',
    'uptime': 'seconds', 'time_offset': 'seconds', 'time_offset_ntp': 'seconds',
    'time_offset_rms': 'seconds', 'time_dispersion': 'seconds', 'delay': 'seconds',
    'root_delay': 'seconds', 'root_dispersion': 'seconds', 'time_ref': 'seconds',
    'clock_last_update': 'seconds', 'clock_last_meas': 'seconds', 'timeleft': 'seconds',
    'ping': 'milliseconds', 'ping_stddev': 'milliseconds', 'entropy': 'bits',
    'cpu': 'jiffies', 'ps_cputime': 'microseconds', 'smart_poweron': 'seconds',
    'bitrate': 'bits per second', 'signal_power': 'dBm', 'signal_noise': 'dBm',
}

# Word abbreviations used, from the first word on, when a field is longer
# than the 19 characters RRDtool allows for a data source name.
ABBREVIATIONS = {
    'action': 'act', 'activation': 'act', 'allocated': 'alloc', 'attribute': 'attr',
    'available': 'avail', 'backends': 'be', 'bandwidth': 'bw', 'bpool': 'bp', 'cache': 'c',
    'children': 'chld', 'clients': 'cli', 'clock': 'clk', 'command': 'cmd', 'commands': 'cmd',
    'common': 'cn', 'compressed': 'comp', 'compression': 'comp', 'connections': 'conn',
    'contextswitch': 'cs', 'counter': 'cnt', 'counters': 'cnt', 'critical': 'crit',
    'current': 'cur', 'daemon': 'dmn', 'data': 'dat', 'dblwr': 'dw', 'delay': 'dly',
    'deleted': 'del', 'demand': 'dm', 'dirty': 'drty', 'disabled': 'dis', 'disk': 'dsk',
    'dispersion': 'disp', 'dropped': 'drop', 'error': 'err', 'errors': 'err', 'events': 'ev',
    'eviction': 'evict', 'evictions': 'evict', 'feature': 'feat', 'fetch': 'ftch',
    'freepages': 'freepg', 'frequency': 'freq', 'fsyncs': 'fsync', 'ghost': 'gh',
    'handler': 'hdl', 'heartbeat': 'hb', 'immediate': 'immed', 'ineligible': 'inelig',
    'innodb': 'idb', 'inserted': 'ins', 'inserts': 'ins', 'instance': 'inst',
    'interface': 'if', 'involuntary': 'invol', 'items': 'itm', 'journal': 'jrnl', 'last': 'lst',
    'listen': 'lsn', 'majflt': 'maj', 'measurement': 'meas', 'memcached': 'mc', 'memory': 'mem',
    'metadata': 'meta', 'minflt': 'min', 'misses': 'miss', 'mysql': 'my', 'nvme': 'nv',
    'offset': 'ofs', 'operation': 'op', 'operations': 'ops', 'output': 'out', 'overhead': 'ovh',
    'packets': 'pkts', 'pagefaults': 'pf', 'pages': 'pg', 'percent': 'pct', 'position': 'pos',
    'prefetch': 'pf', 'procedure': 'proc', 'processes': 'procs', 'reachability': 'reach',
    'read': 'rd', 'received': 'rcvd', 'reject': 'rej', 'request': 'req', 'requests': 'req',
    'response': 'resp', 'result': 'res', 'rotates': 'rot', 'running': 'run', 'scoreboard': 'sb',
    'select': 'sel', 'sensor': 'sens', 'skew': 'skw', 'slave': 'slv', 'source': 'src',
    'spare': 'spr', 'stratum': 'strat', 'temperature': 'temp', 'thresh': 'thr', 'threshold': 'thr',
    'throttle': 'thrtl', 'total': 'tot', 'update': 'upd', 'updated': 'upd', 'uncompressed': 'uncomp',
    'vmpage': 'vmp', 'voltampere': 'va', 'voluntary': 'vol', 'waits': 'wait', 'warning': 'warn',
    'write': 'wr', 'writes': 'wr', 'written': 'wrtn',
}


def parse_number(text):
    """Converts a types.db bound to a number, or None for U."""
    if text == 'U':
        return None
    if re.match(r'^-?\d+$', text):
        return int(text)
    return float(text)


def parse_types_db(path):
    """Returns {type: [{dsname, type, min, max}]} from a types.db file."""
    types = {}
    with open(path, encoding='utf-8') as handle:
        for line in handle:
            line = line.split('#', 1)[0].strip()
            if not line:
                continue
            name, rest = line.split(None, 1)
            sources = []
            for spec in re.split(r'[,\s]+', rest.strip()):
                if not spec:
                    continue
                dsname, dstype, low, high = spec.split(':')
                dstype = dstype.upper()
                if dstype not in DS_TYPES:
                    raise ValueError('%s: unknown data source type %s' % (name, dstype))
                sources.append({'dsname': dsname, 'type': DS_TYPES[dstype],
                                'min': parse_number(low), 'max': parse_number(high)})
            types[name] = sources
    return types


def collectd_version(checkout):
    """Returns the collectd version of the checkout: the exact tag, else version-gen.sh."""
    try:
        tag = subprocess.run(['git', '-C', checkout, 'describe', '--tags', '--exact-match'],
                             stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                             universal_newlines=True, check=True).stdout.strip()
        if tag.startswith('collectd-'):
            return tag[len('collectd-'):]
    except (OSError, subprocess.CalledProcessError):
        pass
    try:
        with open(os.path.join(checkout, 'version-gen.sh'), encoding='utf-8') as handle:
            match = re.search(r'DEFAULT_VERSION="([^"]+)"', handle.read())
            if match:
                return match.group(1).replace('.git', '')
    except OSError:
        pass
    return 'unknown'


def field_name(plugin, ctype, type_instance, dsname):
    """The field name process_collectd() stores; keep in step with includes/functions.php."""
    if ctype == plugin:
        base = type_instance
    elif type_instance != '':
        base = ctype + '_' + type_instance
    else:
        base = ctype
    if base == '':
        base = ctype
    return base + ('_' + dsname if dsname != 'value' else '')


def ds_name_for(field, used):
    """A unique Cacti data source name of at most 19 characters of [A-Za-z0-9_]."""
    base = re.sub(r'[^A-Za-z0-9_]', '_', field.replace('{', '').replace('}', ''))
    base = re.sub(r'_+', '_', base).strip('_') or 'value'
    words = base.split('_')
    for position, word in enumerate(words):
        if len('_'.join(words)) <= 19:
            break
        words[position] = ABBREVIATIONS.get(word.lower(), word)
    for position in range(len(words) - 1):
        if len('_'.join(words)) <= 19:
            break
        words[position] = words[position][:3]
    name = '_'.join(words)
    if len(name) > 19 or name in used:
        digest = hashlib.md5(field.encode('utf-8')).hexdigest()[:4]
        name = name[:14].rstrip('_') + '_' + digest
    if name in used:
        raise ValueError('cannot make a unique ds_name for %s' % field)
    used.add(name)
    return name


def build(checkout):
    types = parse_types_db(os.path.join(checkout, 'src', 'types.db'))
    version = collectd_version(checkout)
    tag = 'collectd-' + version if re.match(r'^\d+\.\d+\.\d+$', version) else 'main'
    source_url = 'https://github.com/collectd/collectd/blob/%s/' % tag

    with open(PLUGINS_FILE, encoding='utf-8') as handle:
        curated = json.load(handle)['plugins']

    classes = []
    unnamed = []

    for plugin in sorted(curated):
        meta = curated[plugin]
        fields = []
        seen = set()
        used = set()

        for series in meta['series']:
            ctype = series['type']
            if ctype not in types:
                raise ValueError('%s: type %s is not in types.db' % (plugin, ctype))
            for type_instance in series['type_instances']:
                for source in types[ctype]:
                    field = field_name(plugin, ctype, type_instance, source['dsname'])
                    if field == '' or field.startswith('_'):
                        unnamed.append({'plugin': plugin, 'type': ctype,
                                        'type_instance': type_instance,
                                        'dsname': source['dsname'],
                                        'field': field,
                                        'rrd_type': source['type']})
                    if field == '' or field in seen:
                        continue
                    seen.add(field)

                    low = source['min']
                    if source['type'] == 'DERIVE' and low is None:
                        low = 0

                    entry = {
                        'field': field,
                        'ds_name': ds_name_for(field, used),
                        'type': source['type'],
                        'min': low,
                        'max': source['max'],
                        'value_type': 'float' if source['type'] == 'GAUGE' else 'integer',
                        'description': ' '.join(x for x in (ctype, type_instance,
                                                            source['dsname'] if source['dsname'] != 'value' else '') if x),
                        'inferred': False,
                        'collectd': {'type': ctype, 'type_instance': type_instance,
                                     'dsname': source['dsname']},
                    }
                    if ctype in UNITS:
                        entry['unit'] = UNITS[ctype]
                    if '{' in type_instance:
                        entry['pattern'] = True
                    if 'note' in series:
                        entry['description'] += ' (' + series['note'] + ')'
                    fields.append(entry)

        if not fields:
            continue

        classes.append({
            'class': plugin,
            'plugin': plugin,
            'category': meta['category'],
            'description': meta['description'],
            'index': 'plugin_instance' if meta['index'] else '',
            'index_description': meta['index'],
            'popular': bool(meta.get('popular')),
            'references': [source_url + s.strip() for s in meta['source'].split(',')],
            'fields': fields,
        })

    document = {
        'schema': 1,
        'provider': 'collectd',
        'name': 'collectd',
        'version': version,
        'generated_by': 'contrib/catalogue/build_collectd.py',
        'transports': ['mqtt', 'amqp', 'https'],
        'formats': ['json', 'collectd-command', 'collectd-mqtt'],
        'notes': [
            'Field types come from types.db. Since collectd 5.0 almost every cumulative type is DERIVE '
            '(if_octets, disk_octets, cpu ...); COUNTER is left only for counter, dpdk_telemetry and the '
            'legacy arc_*/mysql_qcache/mysql_threads types. Older or custom types.db files may still say COUNTER.',
            'write_http and amqp Format JSON send "dstypes" from types.db even when StoreRates is true; the '
            'values are then per second rates (floats), so a "derive"/"counter"/"absolute" label does not mean '
            'the value is cumulative. Store such values as GAUGE.',
            'StoreRates defaults to false for write_http and amqp and to true for mqtt.',
            'The mqtt plugin and Format Command (PUTVAL) carry no data source type: look the type up in the '
            '"types" table of this document by the collectd type name taken from the topic or identifier.',
            'NaN is sent as null by Format JSON and as nan (or -nan) by mqtt and PUTVAL.',
            'COUNTER and ABSOLUTE values are unsigned and DERIVE values signed 64 bit integers. PHP json_decode() '
            'turns integers above PHP_INT_MAX (2^63-1) into lossy floats, and JavaScript or other double based '
            'parsers lose precision above 2^53; decode with JSON_BIGINT_AS_STRING and pass the digits to rrdtool.',
            'Fields with "pattern": true contain a {placeholder} for a run time type_instance (device, peer, '
            'sensor ...).',
            'Field names: base = type_instance when type == plugin, else type + "_" + type_instance, else '
            'type; an empty base becomes the type; then "_" + dsname is appended unless the data source is '
            '"value". So uptime/uptime is "uptime", load/load is "load_shortterm", cpu/cpu-user is "user" and '
            'interface/if_octets is "if_octets_rx".',
            'See contrib/catalogue/collectd_wire_formats.md for the wire formats and the receiver algorithm.',
        ],
        'references': [
            source_url + 'src/types.db',
            source_url + 'src/types.db.pod',
            source_url + 'src/collectd.conf.pod',
            source_url + 'src/utils/format_json/format_json.c',
            source_url + 'src/mqtt.c',
            source_url + 'src/amqp.c',
            source_url + 'src/write_http.c',
        ],
        'classes': classes,
        'types': types,
    }
    if unnamed:
        document['unnamed_series'] = unnamed
        document['notes'].append('"unnamed_series" lists series for which the naming rule yields an empty '
                                 'field or one that starts with "_".')
    return document


def main():
    if len(sys.argv) != 2 or not os.path.isfile(os.path.join(sys.argv[1], 'src', 'types.db')):
        sys.stderr.write('Usage: %s /path/to/collectd-checkout > catalogue/collectd.json\n' % sys.argv[0])
        return 2
    document = build(sys.argv[1])
    sys.stdout.write(json.dumps(document, indent=2, sort_keys=True) + '\n')
    return 0


if __name__ == '__main__':
    sys.exit(main())
