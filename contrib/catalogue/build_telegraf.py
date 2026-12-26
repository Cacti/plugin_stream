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
"""Build catalogue/telegraf.json from a Telegraf source checkout.

Telegraf's JSON serializer sends a measurement name, tags and fields but no
data source type, so the Stream plugin looks the type up in this catalogue.
The builder walks plugins/inputs/*/README.md, reads the measurements, tags and
fields documented in the "## Metrics" section (nested tags:/fields: bullet
lists and the looser variants some READMEs use) and the line protocol in the
"## Example Output" section, infers the data source type from the README
("counter"/"gauge" notes) or naming rules (inferred=true), then applies the
curated corrections in contrib/catalogue/telegraf_overrides.json
(inferred=false). Text fields are left out because they cannot be graphed.

Usage:
    git clone --depth 1 --branch v1.40.4 https://github.com/influxdata/telegraf /path/to/telegraf
    python3 contrib/catalogue/build_telegraf.py /path/to/telegraf > catalogue/telegraf.json
    python3 contrib/catalogue/build_telegraf.py /path/to/telegraf --output catalogue/telegraf.json
    php tests/bin/validate-catalogue.php catalogue/telegraf.json

Options:
    --output FILE     write the document to FILE instead of standard output
    --version TAG     the release tag of the checkout (default: git describe)
    --overrides FILE  the overrides document (default: telegraf_overrides.json
                      next to this script)

A summary of the parsed, skipped and catalogued plugins goes to standard error.
The output is deterministic: classes and fields are sorted and the JSON is
written with indent=2 and a trailing newline.

COUNTER and DERIVE fields that Telegraf sends as fractional floats (seconds,
milliseconds, kWh, ...) carry a "scale"; the receiver multiplies the value by
it and rounds to an integer, and "unit" is the unit of the stored value (see
SCALES).
"""

import hashlib
import json
import os
import re
import subprocess
import sys

GENERATED_BY = 'contrib/catalogue/build_telegraf.py'

REPOSITORY = 'https://github.com/influxdata/telegraf'

# Plugins whose measurement or field names are chosen by the user, come from
# the remote system's own schema, or that carry logs/events/traces rather than
# a fixed set of numeric series. A catalogue entry would be wrong or empty.
SKIP = {
    # generic parsers and listeners: measurement and fields come from the data format
    'amqp_consumer', 'cloud_pubsub', 'cloud_pubsub_push', 'directory_monitor',
    'eventhub_consumer', 'exec', 'execd', 'file', 'firehose', 'http',
    'http_listener_v2', 'influxdb_listener', 'influxdb_v2_listener',
    'kafka_consumer', 'kinesis_consumer', 'mqtt_consumer', 'multifile',
    'nats_consumer', 'nsq_consumer', 'socket_listener', 'tail',
    'riemann_listener', 'opentelemetry', 'prometheus',
    # user-defined queries, registers, nodes, OIDs and counters
    'cisco_telemetry_mdt', 'ctrlx_datalayer', 'elasticsearch_query', 'gnmi',
    'gnmi_listener', 'jolokia2_agent', 'jolokia2_proxy',
    'jti_openconfig_telemetry', 'knx_listener', 'logql', 'modbus', 'opcua',
    'opcua_listener', 'opensearch_query', 'postgresql_extensible', 'promql',
    's7comm', 'snmp', 'snmp_trap', 'sql', 'statsd', 'win_perf_counters',
    'win_wmi', 'dpdk',
    # fields named after whatever the remote side exposes (performance
    # counters, cgroup files, agent telemetry, sadc activities, PMT samples)
    'sqlserver', 'cgroup', 'consul_agent', 'nomad', 'graylog', 'sysstat',
    'intel_pmt', 'vault',
    # cloud metric APIs: metric names are the provider's, not Telegraf's
    'aliyuncms', 'azure_monitor', 'cloudwatch', 'cloudwatch_metric_streams',
    'stackdriver',
    # logs, events, flows and traces rather than time series
    'docker_log', 'netflow', 'syslog', 'webhooks', 'win_eventlog', 'zipkin',
    # test, demonstration and example plugins
    'example', 'mock', 'trig',
}

# Category of every plugin; anything missing falls back to the README's
# category tag (see README_CATEGORY) and then to Other.
CATEGORY = {
    'System': ['kernel', 'kernel_vmstat', 'interrupts', 'linux_sysctl_fs', 'system',
               'systemd_units', 'timex', 'chrony', 'ntpq', 'openntpd', 'ras',
               'slab', 'sysstat', 'puppetagent', 'win_services', 'x509_cert',
               'internal', 'filecount', 'filestat', 'whois', 'trig', 'linux_cpu'],
    'CPU': ['cpu', 'intel_pmu', 'intel_pmt', 'intel_rdt', 'turbostat'],
    'Memory': ['mem', 'swap', 'hugepages'],
    'Storage': ['disk', 'diskio', 'zfs', 'mdstat', 'lvm', 'bcache', 'dmcache', 'smart',
                'smartctl', 'nfsclient', 'lustre2', 'ceph', 'leofs', 'xtremio',
                'google_cloud_storage', 'marklogic'],
    'Network': ['net', 'netstat', 'nstat', 'conntrack', 'iptables', 'ip6tables', 'ipset',
                'nftables', 'ipvs', 'pf', 'synproxy', 'bond', 'ethtool', 'infiniband',
                'wireless', 'wireguard', 'socketstat', 'ping', 'net_response',
                'http_response', 'dns_query', 'internet_speed', 'tacacs', 'radius',
                'sip', 'ldap', 'openldap', 'bind', 'nsd', 'powerdns',
                'powerdns_recursor', 'unbound', 'fritzbox'],
    'Processes': ['processes', 'procstat', 'supervisor', 'monit'],
    'Sensors': ['temp', 'sensors', 'ipmi_sensor', 'hddtemp', 'redfish', 'nvidia_smi',
                'amd_rocm_smi', 'fireboard'],
    'Power': ['apcupsd', 'upsd', 'intel_powerstat', 'neptune_apex', 'neoom_beaam'],
    'Virtualization': ['vsphere', 'libvirt', 'proxmox', 'openstack'],
    'Containers': ['docker', 'kubernetes', 'kube_inventory', 'ecs', 'cgroup', 'dcos',
                   'mesos', 'nomad', 'aurora'],
    'Web Servers': ['nginx', 'nginx_plus', 'nginx_plus_api', 'nginx_sts',
                    'nginx_upstream_check', 'nginx_vts', 'apache', 'tengine', 'tomcat',
                    'passenger', 'phpfpm', 'uwsgi', 'raindrops', 'haproxy', 'varnish',
                    'trafficserver'],
    'Databases': ['mysql', 'postgresql', 'pgbouncer', 'sqlserver', 'mongodb', 'couchdb',
                  'couchbase', 'elasticsearch', 'influxdb', 'clickhouse', 'cassandra',
                  'rethinkdb', 'riak', 'ravendb', 'solr', 'opensearch', 'marklogic',
                  'zookeeper', 'consul', 'consul_agent', 'vault', 'aerospike'],
    'Messaging': ['rabbitmq', 'activemq', 'nats', 'nsq', 'kafka', 'burrow',
                  'beanstalkd', 'disque', 'mcrouter', 'twemproxy', 'postfix',
                  'opensmtpd', 'dovecot', 'azure_storage_queue', 'kapacitor'],
    'Caching': ['redis', 'redis_sentinel', 'memcached'],
    'Applications': ['jenkins', 'github', 'kibana', 'logstash', 'graylog', 'fluentd', 'beat',
                     'icinga2', 'teamspeak', 'minecraft', 'csgo', 'mailchimp',
                     'salesforce', 'slurm', 'intel_baseband', 'intel_dlb'],
    'Cloud': ['openweathermap'],
    'Network Devices': ['lanz', 'nsdp', 'p4runtime', 'cisco_telemetry_gnmi'],
    'IoT': ['fibaro', 'fritzbox_smarthome', 'huebridge', 'mavlink'],
    'Monitoring': ['internal'],
    'Security': ['fail2ban', 'suricata'],
}

# The README "🏷️" tags, used when a plugin is not in CATEGORY.
README_CATEGORY = {
    'system': 'System', 'network': 'Network', 'hardware': 'Sensors',
    'containers': 'Containers', 'web': 'Web Servers', 'datastore': 'Databases',
    'messaging': 'Messaging', 'iot': 'IoT', 'cloud': 'Cloud',
    'applications': 'Applications', 'server': 'Applications', 'logging': 'Applications',
}

# Categories whose cumulative values are kept by the kernel or hardware and
# may wrap (COUNTER). Applications, processes, containers and guests restart
# from zero, so their totals are DERIVE with min 0. A plugin can override this
# with "counter_type".
COUNTER_CATEGORIES = {'System', 'CPU', 'Memory', 'Storage', 'Network', 'Sensors', 'Power',
                      'Network Devices'}

# Tags tried in this order when choosing the tag that tells instances apart;
# measurements with none of them are treated as a single instance unless the
# overrides name the index.
INDEX_TAGS = [
    'cpu', 'interface', 'device', 'disk', 'drive', 'path', 'mountpoint', 'name',
    'container_name', 'pod_name', 'vm_name', 'vmname', 'domain_name', 'db', 'database',
    'datname', 'pool', 'volume', 'zone', 'queue', 'topic', 'channel', 'exchange',
    'node', 'node_name', 'process_name', 'pattern', 'exe', 'url', 'server', 'service',
    'upstream', 'backend', 'proxy', 'instance', 'index', 'id', 'chip', 'sensor',
    'table', 'host_name',
]

VALUE_TYPES = {
    'int': 'integer', 'integer': 'integer', 'int64': 'integer', 'int32': 'integer',
    'uint': 'integer', 'uint64': 'integer', 'uint32': 'integer', 'unsigned': 'integer',
    'long': 'integer', 'float': 'float', 'float64': 'float', 'float32': 'float',
    'double': 'float', 'number': None, 'bool': 'boolean', 'boolean': 'boolean',
}

UNITS = {
    'percent': 'percent', 'percentage': 'percent', '%': 'percent', 'pct': 'percent',
    'bytes': 'bytes', 'byte': 'bytes', 'b': 'bytes', 'kb': 'kilobytes',
    'kilobytes': 'kilobytes', 'kib': 'kilobytes', 'mb': 'megabytes', 'megabytes': 'megabytes',
    'mib': 'megabytes', 'gb': 'gigabytes', 'gigabytes': 'gigabytes', 'gib': 'gigabytes',
    'bits': 'bits', 'seconds': 'seconds', 'second': 'seconds', 's': 'seconds',
    'sec': 'seconds', 'secs': 'seconds', 'milliseconds': 'milliseconds', 'ms': 'milliseconds',
    'microseconds': 'microseconds', 'us': 'microseconds', 'µs': 'microseconds',
    'nanoseconds': 'nanoseconds', 'ns': 'nanoseconds', 'minutes': 'minutes',
    'hours': 'hours', 'days': 'days', 'celsius': 'celsius', '°c': 'celsius',
    'degrees celsius': 'celsius', 'fahrenheit': 'fahrenheit', 'kelvin': 'kelvin',
    'watts': 'watts', 'watt': 'watts', 'w': 'watts', 'milliwatts': 'milliwatts',
    'kilowatts': 'kilowatts', 'kwh': 'kilowatt_hours', 'joules': 'joules', 'volts': 'volts',
    'volt': 'volts', 'v': 'volts', 'millivolts': 'millivolts', 'amperes': 'amperes',
    'amps': 'amperes', 'ampere': 'amperes', 'a': 'amperes', 'milliamperes': 'milliamperes',
    'hz': 'hertz', 'hertz': 'hertz', 'mhz': 'megahertz', 'ghz': 'gigahertz', 'rpm': 'rpm',
    'mbps': 'megabits_per_second', 'bps': 'bits_per_second', 'dbm': 'dbm', 'db': 'db',
}

# Unit suffixes recognised in field names.
NAME_UNITS = [
    (r'(^|_)bytes$', 'bytes'), (r'(^|_)(percent|pct|perc|percentage)$', 'percent'),
    (r'_ms$', 'milliseconds'), (r'_(ns|nanoseconds)$', 'nanoseconds'),
    (r'_(us|usec|microseconds)$', 'microseconds'), (r'_(seconds|secs|sec)$', 'seconds'),
    (r'_milliseconds$', 'milliseconds'), (r'_(celsius|degc)$', 'celsius'),
    (r'_(watts|watt)$', 'watts'), (r'_(volts|voltage)$', 'volts'), (r'_kb$', 'kilobytes'),
    (r'_mb$', 'megabytes'), (r'_mhz$', 'megahertz'), (r'_rpm$', 'rpm'),
]

# Names that describe a point-in-time value even when they also match a
# counter rule below.
GAUGE_RULES = [
    r'rate', r'per_?sec', r'_ps$', r'ratio', r'percent', r'_pct', r'avg', r'average',
    r'mean', r'usage', r'util', r'current', r'_now$', r'latency', r'(^|_)max', r'(^|_)min',
    r'in_progress', r'inflight', r'in_flight', r'_last', r'^last_', r'queue', r'pending',
    r'active', r'_size$', r'(^|_)uptime', r'_ratio$', r'speed', r'_age$', r'^n_',
]

# Names that are cumulative totals.
COUNTER_RULES = [
    r'(requests|errors|failures|connections|packets|messages|ops|operations|calls|commands|'
    r'events|retries|restarts|timeouts|drops|hits|misses|reads|writes|queries|accesses|'
    r'received|sent|processed|created|deleted|seconds)_total$',
    r'(^|_)(bytes|packets|pkts|octets|frames|datagrams|segments|segs)_(sent|recv|received|rcvd|'
    r'in|out|rx|tx|transmitted|read|written|dropped|dropped_in|dropped_out)$',
    r'^(rx|tx)_(bytes|packets|pkts|octets|errors|errs|dropped|drops|frames|discards|missed|'
    r'fifo_errors|over_errors|crc_errors|frame_errors|compressed|multicast|broadcast)',
    r'^(in|out)_(bytes|packets|pkts|octets|errors|discards|drops|ucast_pkts|mcast_pkts|'
    r'bcast_pkts)$',
    r'^(err|drop|errs|drops)_(in|out)$',
    r'^(reads|writes|read_bytes|write_bytes|read_count|write_count|read_ops|write_ops|'
    r'merged_reads|merged_writes)$',
    r'^(context_switches|interrupts|soft_interrupts|processes_forked|forks)$',
    r'_(errors|discards|retransmits|retransmitted)$',
    r'(^|_)(hits|misses)$',
    r'^(requests|accepts|handled|accepted|handled_requests)$',
    r'_(served|completed|processed|received_total|sent_total)$',
]

ABBREVIATIONS = [
    ('percentage', 'pct'), ('percent', 'pct'), ('connections', 'conn'), ('connection', 'conn'),
    ('transactions', 'txn'), ('transaction', 'txn'), ('requests', 'req'), ('request', 'req'),
    ('responses', 'resp'), ('response', 'resp'), ('received', 'rx'), ('receive', 'rx'),
    ('transmitted', 'tx'), ('transmit', 'tx'), ('memory', 'mem'), ('average', 'avg'),
    ('maximum', 'max'), ('minimum', 'min'), ('available', 'avail'), ('number', 'num'),
    ('count', 'cnt'), ('total', 'tot'), ('errors', 'err'), ('error', 'err'),
    ('seconds', 's'), ('milliseconds', 'ms'), ('microseconds', 'us'), ('nanoseconds', 'ns'),
    ('bytes', 'b'), ('packets', 'pkt'), ('current', 'cur'), ('messages', 'msg'),
    ('message', 'msg'), ('operations', 'ops'), ('operation', 'op'), ('commands', 'cmd'),
    ('command', 'cmd'), ('allocated', 'alloc'), ('allocation', 'alloc'), ('buffer', 'buf'),
    ('buffers', 'buf'), ('failed', 'fail'), ('failures', 'fail'), ('success', 'ok'),
    ('successful', 'ok'), ('temperature', 'temp'), ('utilization', 'util'),
    ('statistics', 'stat'), ('status', 'st'), ('threads', 'thr'), ('thread', 'thr'),
    ('process', 'proc'), ('processes', 'proc'), ('queue', 'q'), ('replication', 'repl'),
    ('replica', 'repl'), ('database', 'db'), ('compaction', 'cmpct'), ('pending', 'pend'),
    ('evictions', 'evict'), ('eviction', 'evict'), ('evicted', 'evict'), ('written', 'wr'),
    ('write', 'wr'), ('writes', 'wr'), ('read', 'rd'), ('reads', 'rd'), ('cache', 'c'),
    ('index', 'idx'), ('indices', 'idx'), ('documents', 'docs'), ('document', 'doc'),
    ('storage', 'stor'), ('network', 'net'), ('interface', 'if'), ('instance', 'inst'),
    ('duration', 'dur'), ('latency', 'lat'), ('throughput', 'tput'), ('capacity', 'cap'),
    ('virtual', 'virt'), ('physical', 'phys'), ('resident', 'res'), ('reserved', 'resv'),
    ('cluster', 'cl'), ('version', 'ver'), ('session', 'sess'), ('sessions', 'sess'),
    ('client', 'cli'), ('clients', 'cli'), ('server', 'srv'), ('servers', 'srv'),
    ('blocks', 'blk'), ('block', 'blk'), ('rejected', 'rej'), ('dropped', 'drop'),
    ('deleted', 'del'), ('delete', 'del'), ('inserted', 'ins'), ('insert', 'ins'),
    ('updated', 'upd'), ('update', 'upd'), ('time', 't'), ('size', 'sz'),
]

# Used only for names that do not fit in 19 characters with a separator between
# every word; ABBREVIATIONS alone decides every other name.
COMPACT_ABBREVIATIONS = [
    ('per sec', 'ps'), ('per second', 'ps'), ('per event', 'pe'), ('per min', 'pm'),
    ('remaining', 'rem'), ('nanos', 'ns'), ('millis', 'ms'), ('micros', 'us'),
    ('collection', 'coll'), ('collectors', 'coll'), ('aggregate', 'agg'),
    ('uncorrectable', 'unc'), ('correctable', 'cor'), ('microcontroller', 'mcu'),
    ('certificate', 'cert'), ('expiration', 'exp'), ('concurrent', 'conc'),
    ('streaming', 'strm'), ('generic', 'gen'), ('durable', 'dur'), ('daily', 'day'),
    ('unlocked', 'unlk'), ('locked', 'lk'), ('processed', 'proc'), ('processing', 'proc'),
    ('authorized', 'auth'), ('acknowledgements', 'acks'), ('acknowledgement', 'ack'),
    ('invalid', 'inv'), ('valid', 'vld'), ('events', 'ev'), ('event', 'ev'),
    ('reasons', 'rsn'), ('reason', 'rsn'), ('source', 'src'), ('slave', 'slv'),
    ('master', 'mst'), ('settings', 'set'), ('setting', 'set'), ('counters', 'ctr'),
    ('counter', 'ctr'), ('applications', 'app'), ('application', 'app'),
    ('descriptor', 'fd'), ('background', 'bg'), ('tracking', 'trk'), ('worker', 'wkr'),
    ('batches', 'bt'), ('batch', 'bt'), ('history', 'hist'), ('details', 'dtl'),
    ('query', 'qry'), ('store', 'st'), ('young', 'yng'),
]

STOP_WORDS = {'a', 'an', 'and', 'at', 'by', 'for', 'in', 'is', 'of', 'on', 'the', 'to'}

LINE_PROTOCOL_MEASUREMENT = re.compile(r'^[A-Za-z0-9_][A-Za-z0-9_.\-]*$')

# RRDtool only stores integers in COUNTER and DERIVE data sources, so float
# cumulative fields with a sub-unit fraction get a "scale": the receiver
# multiplies the value by it and rounds. Override fields may set "scale" (and
# then "unit" is the stored unit) or "scale": 1 for floats that are always
# whole numbers. unit of the value as sent -> (scale, unit of the stored value).
SCALES = {
    'seconds': (1000, 'milliseconds'),
    'milliseconds': (1000, 'microseconds'),
    'microseconds': (1000, 'nanoseconds'),
    'kilowatt_hours': (1000, 'Wh'),
    'Wh': (1000, 'mWh'),
    'watt_hours': (1000, 'mWh'),
    'joules': (1000, 'millijoules'),
    'kilobytes': (1024, 'bytes'),
    'megabytes': (1048576, 'bytes'),
    'gigabytes': (1073741824, 'bytes'),
}
FIELD_NAME = re.compile(r'^[A-Za-z0-9_][A-Za-z0-9_.\-/]*$')

# Field names that hold text; used only when neither the README nor the
# example output gives the field a numeric type.
TEXT_NAMES = re.compile(r'^(firmware|version|.*_version|serial|serial_number|model|.*_date|'
                        r'last_transfer|hostname|.*_url|.*_urls|uuid|.*_uuid|description|'
                        r'.*_description|.*_message|message|.*_text|address|.*_address)$', re.I)


def warn(message):
    sys.stderr.write(message + '\n')


def read(path):
    with open(path, encoding='utf-8') as handle:
        return handle.read()


def sections(text):
    """Return the README split into {level-2 heading: body}."""
    result = {}
    current = None
    fence = False

    for line in text.splitlines():
        if line.lstrip().startswith('```'):
            fence = not fence
        if not fence and line.startswith('## '):
            current = re.sub(r'\s*<!--.*?-->\s*', '', line[3:]).strip()
            result.setdefault(current, [])
            continue
        if current is not None:
            result[current].append(line)

    return result


def describe_plugin(text):
    """Return the README title and the first sentence of its introduction."""
    lines = text.splitlines()
    title = ''
    intro = []

    for position, line in enumerate(lines):
        if line.startswith('# '):
            title = line[2:].strip()
            for following in lines[position + 1:]:
                if following.startswith('#') or re.match(r'^(⭐|🏷|💻|💬|\[[^\]]+\]:)', following):
                    if intro:
                        break
                    continue
                if not following.strip():
                    if intro:
                        break
                    continue
                if following.startswith('>') or following.startswith('```'):
                    if intro:
                        break
                    continue
                intro.append(following.strip())
            break

    paragraph = clean_markdown(' '.join(intro))
    match = re.match(r'(.+?[.!?])(\s+[A-Z(]|$)', paragraph)
    sentence = match.group(1) if match else paragraph
    sentence = re.sub(r'^This (service |input )?plugin (will )?', '', sentence)
    sentence = sentence[:1].upper() + sentence[1:]

    if len(sentence) > 240:
        sentence = sentence[:237].rstrip() + '...'

    return title, sentence


def readme_tags(text):
    match = re.search(r'^🏷️?\s*(.+)$', text, re.M)
    if not match:
        return []
    return [tag.strip() for tag in re.sub(r'<!--.*?-->', '', match.group(1)).split(',') if tag.strip()]


def clean_markdown(text):
    text = re.sub(r'\[([^\]]+)\]\[[^\]]*\]', r'\1', text)
    text = re.sub(r'\[([^\]]+)\]\([^)]*\)', r'\1', text)
    text = text.replace('`', '').replace('**', '').replace('\\_', '_').replace('\\', '')
    return re.sub(r'\s+', ' ', text).strip()


# ---------------------------------------------------------------- README bullets

class Node:
    def __init__(self, indent, text, context=''):
        self.indent = indent
        self.text = text
        self.context = context
        self.children = []


def bullet_tree(lines):
    """Parse the bullet lists of a section into a tree of Nodes.

    Every top level node remembers the heading or paragraph line before its
    list, which some READMEs use to name the measurement.
    """
    root = Node(-1, '')
    stack = [root]
    last = None
    fence = False
    context = ''

    for line in lines:
        if line.lstrip().startswith('```'):
            fence = not fence
            last = None
            continue
        if fence:
            continue
        if line.startswith('#'):
            stack = [root]
            last = None
            context = line.lstrip('#').strip()
            continue
        match = re.match(r'^(\s*)[-*+]\s+(.*)$', line)
        if match:
            indent = len(match.group(1).expandtabs(4))
            node = Node(indent, match.group(2).strip(), context)
            while stack[-1].indent >= indent:
                stack.pop()
            stack[-1].children.append(node)
            stack.append(node)
            last = node
        elif line.strip() and last is not None and line.startswith(' ') and not line.strip().startswith('**'):
            last.text += ' ' + line.strip()
        elif not line.strip():
            continue
        else:
            last = None
            stack = [root]
            context = line.strip()

    return root


def parse_tables(lines, plugin):
    """Return {measurement: [field, ...]} from markdown field tables.

    The measurement is the backticked name in the heading or paragraph before
    the table, or the plugin name.
    """
    found = {}
    context = ''
    header = None
    fence = False

    for line in lines:
        stripped = line.strip()
        if stripped.startswith('```'):
            fence = not fence
            continue
        if fence:
            continue
        if not stripped.startswith('|'):
            header = None
            if stripped:
                context = stripped
            continue
        cells = [cell.strip() for cell in stripped.strip('|').split('|')]
        if header is None:
            header = [strip_label(cell) for cell in cells]
            continue
        if all(re.match(r'^:?-+:?$', cell) for cell in cells if cell):
            continue
        # A "Field Name" column wins over a "Name" column that only holds a display label
        name_column = next((header.index(h) for h in ('field name', 'field', 'fields', 'metric', 'name') if h in header), None)
        if name_column is None or name_column >= len(cells):
            continue
        type_column = next((i for i, h in enumerate(header) if h in ('type', 'data type', 'value type')), None)
        unit_column = next((i for i, h in enumerate(header) if h in ('unit', 'units')), None)
        desc_column = next((i for i, h in enumerate(header) if h.startswith('description')), None)
        info = []
        for column in (type_column, unit_column):
            if column is not None and column < len(cells):
                info.append(clean_markdown(cells[column]))
        text = '`%s` (%s)' % (clean_markdown(cells[name_column]), ', '.join(i for i in info if i))
        if desc_column is not None and desc_column < len(cells):
            text += ' - ' + cells[desc_column]
        parsed = parse_field(text)
        if not parsed:
            continue
        names = re.findall(r'`([^`]+)`', context)
        measurement = names[0] if names and LINE_PROTOCOL_MEASUREMENT.match(names[0]) else plugin
        found.setdefault(measurement, []).append(parsed)

    return found


def strip_label(text):
    return re.sub(r'[`*_:]', '', text).strip().lower()


def is_label(node, label):
    return re.match(r'^' + label + r'\b', strip_label(node.text)) is not None


def parse_field(text):
    """Parse a README field bullet into (name, info) or None."""
    text = text.strip()
    match = re.match(
        r'^\*{0,2}`?(?P<name>[A-Za-z0-9_][A-Za-z0-9_.\-/]*)`?\*{0,2}\s*'
        r'(?:\((?P<info>[^)]*)\)?)?\s*(?:(?:-|–|—|:|=)\s*(?P<desc>.*))?$', text)
    if not match:
        return None
    name = match.group('name').rstrip('.:-')
    if not FIELD_NAME.match(name):
        return None
    info = (match.group('info') or '').strip()
    desc = clean_markdown(match.group('desc') or '')
    value_type, unit, kind, string = None, None, None, False

    for token in re.split(r'[,;/]', info.lower()):
        token = token.strip().strip('`.')
        if not token:
            continue
        word = token.split()[0]
        if word in VALUE_TYPES and value_type is None:
            value_type = VALUE_TYPES[word] or value_type
        elif word in ('string', 'str', 'text') or token.startswith('string'):
            string = True
        elif 'counter' in token or 'cumulative' in token or 'monotonic' in token:
            kind = 'counter'
        elif word == 'gauge':
            kind = 'gauge'
        elif token in UNITS:
            unit = UNITS[token]
        elif word in UNITS and len(token.split()) <= 2 and word not in ('a', 's', 'b', 'v', 'w', 'db'):
            unit = UNITS[word]

    if desc:
        match = re.match(r'(.+?[.!?])(\s|$)', desc)
        desc = match.group(1) if match else desc
        if len(desc) > 200:
            desc = desc[:197].rstrip() + '...'

    return {'name': name, 'value_type': value_type, 'unit': unit, 'kind': kind,
            'string': string, 'description': desc}


def collect_fields(node, fields):
    for child in node.children:
        if child.text.rstrip().endswith(':') and child.children:
            collect_fields(child, fields)
            continue
        parsed = parse_field(child.text)
        if parsed:
            fields.append(parsed)
        if child.children:
            collect_fields(child, fields)


def collect_tags(node):
    tags = []
    inline = re.sub(r'^[`*_\s]*tags[`*_\s]*:?', '', node.text, flags=re.I)
    for token in re.split(r'[,\s]+', clean_markdown(inline)):
        token = token.strip('`().:')
        if re.match(r'^[a-z][a-z0-9_]*$', token) and token not in ('none', 'and', 'or', 'the'):
            tags.append(token)
    for child in node.children:
        match = re.match(r'^\*{0,2}`?([A-Za-z0-9_][A-Za-z0-9_.\-]*)`?', child.text)
        if match:
            tags.append(match.group(1))
    return tags


def measurement_name(text, plugin):
    stripped = text.strip().lstrip('*').strip()
    candidates = re.findall(r'`([^`]+)`', stripped)
    if candidates and stripped.startswith('`'):
        name = candidates[0]
    else:
        name = clean_markdown(stripped).split(' ')[0] if stripped else ''
        generic = name.strip('*:').lower() in ('measurement', 'measurements', 'metric', 'metrics')
        if candidates and (generic or not LINE_PROTOCOL_MEASUREMENT.match(name.strip('*:'))):
            name = candidates[0]
    name = name.strip().strip('*:').strip()
    if name.lower() in ('measurement', 'measurements', 'metric', 'metrics', 'fields', 'tags'):
        return plugin
    if LINE_PROTOCOL_MEASUREMENT.match(name) and not re.search(r'[<>\[\]{}*]', name):
        return name
    return None


def parse_metrics(lines, plugin):
    """Return {measurement: {'tags': [...], 'fields': [...]}} from the Metrics section."""
    root = bullet_tree(lines)
    found = {}

    def walk(node):
        labels = [child for child in node.children if is_label(child, 'tags') or is_label(child, 'fields')]
        if node is not root and labels:
            name = measurement_name(node.text, plugin)
            if name:
                entry = found.setdefault(name, {'tags': [], 'fields': []})
                for child in node.children:
                    if is_label(child, 'tags'):
                        entry['tags'].extend(collect_tags(child))
                    elif is_label(child, 'fields'):
                        collect_fields(child, entry['fields'])
            return
        for child in node.children:
            walk(child)

    walk(root)

    # "tags"/"fields" lists at the top level, named by the line before them.
    for node in root.children:
        if not (is_label(node, 'tags') or is_label(node, 'fields')):
            continue
        names = [n for n in re.findall(r'`([^`]+)`', node.context) if LINE_PROTOCOL_MEASUREMENT.match(n)]
        name = names[0] if names else plugin
        entry = found.setdefault(name, {'tags': [], 'fields': []})
        if is_label(node, 'tags'):
            entry['tags'].extend(collect_tags(node))
        else:
            collect_fields(node, entry['fields'])

    for name, fields in parse_tables(lines, plugin).items():
        entry = found.setdefault(name, {'tags': [], 'fields': []})
        entry['fields'].extend(fields)

    if not found:
        # Looser layout: a top level bullet naming the measurement whose
        # children are the fields (nginx, redis, ...).
        for node in root.children:
            if not node.children:
                continue
            word = clean_markdown(node.text).split(' ')[0].rstrip(':') if node.text.strip() else ''
            if word.lower() in ('measurement', 'measurements'):
                name = plugin
            elif re.match(r'^[a-z][a-z0-9_]*$', word) and re.match(r'^`?' + re.escape(word) + r'`?\s*(:|$|\(|-)', node.text):
                name = word
            else:
                continue
            entry = found.setdefault(name, {'tags': [], 'fields': []})
            collect_fields(node, entry['fields'])

    return found


# ---------------------------------------------------------------- line protocol

def split_unescaped(text, separator, quotes=False):
    parts, current, quoted, escape = [], '', False, False
    for char in text:
        if escape:
            current += char
            escape = False
            continue
        if char == '\\':
            current += char
            escape = True
            continue
        if quotes and char == '"':
            quoted = not quoted
        if char == separator and not quoted:
            parts.append(current)
            current = ''
            continue
        current += char
    parts.append(current)
    return parts


def unescape(text):
    return re.sub(r'\\(.)', r'\1', text)


def parse_line_protocol(line):
    """Parse one line protocol line into (measurement, tags, {field: value_type})."""
    line = line.strip()
    if line.startswith('>'):
        line = line[1:].strip()
    if not line or line.startswith('#') or re.match(r'^\d{4}-\d\d-\d\dT', line):
        return None
    parts = [part for part in split_unescaped(line, ' ', quotes=True) if part != '']
    if len(parts) < 2:
        return None
    head = split_unescaped(parts[0], ',')
    measurement = unescape(head[0])
    if not LINE_PROTOCOL_MEASUREMENT.match(measurement):
        return None
    tags = []
    for tag in head[1:]:
        if '=' not in tag:
            return None
        tags.append(unescape(tag.split('=', 1)[0]))
    fields = {}
    for field in split_unescaped(parts[1], ',', quotes=True):
        if '=' not in field:
            return None
        key, value = field.split('=', 1)
        key = unescape(key)
        if value.startswith('"'):
            fields[key] = 'string'
        elif re.match(r'^-?\d+[iu]$', value):
            fields[key] = 'integer'
        elif value in ('t', 'T', 'true', 'True', 'TRUE', 'f', 'F', 'false', 'False', 'FALSE'):
            fields[key] = 'boolean'
        elif re.match(r'^[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?$', value) or value in ('NaN', '+Inf', '-Inf'):
            fields[key] = 'float'
        else:
            return None
    if len(parts) > 2 and not re.match(r'^-?\d+$', parts[2]):
        return None
    return measurement, tags, fields


def parse_examples(lines):
    found = {}
    fence = False
    for line in lines:
        if line.lstrip().startswith('```'):
            fence = not fence
            continue
        if not fence:
            continue
        parsed = parse_line_protocol(line)
        if not parsed:
            continue
        measurement, tags, fields = parsed
        entry = found.setdefault(measurement, {'tags': [], 'fields': {}})
        for tag in tags:
            if tag not in entry['tags']:
                entry['tags'].append(tag)
        for key, value_type in fields.items():
            entry['fields'].setdefault(key, value_type)
    return found


# ---------------------------------------------------------------- types and names

def name_unit(field):
    lower = field.lower()
    for pattern, unit in NAME_UNITS:
        if re.search(pattern, lower):
            return unit
    return None


def infer_kind(field):
    lower = field.lower()
    for pattern in GAUGE_RULES:
        if re.search(pattern, lower):
            return 'gauge'
    for pattern in COUNTER_RULES:
        if re.search(pattern, lower):
            return 'counter'
    return 'gauge'


def shorten(base):
    """Shorten an identifier to 19 characters, keeping each word recognisable."""
    parts = re.findall(r'_|[A-Z][a-z]+|[a-z]+|[A-Z]+(?![a-z])|\d+', base)
    if ''.join(parts) != base:
        parts = re.split(r'(_)', base)
    words = [i for i, part in enumerate(parts) if part != '_']

    def length():
        return sum(len(part) for part in parts)

    for i in reversed(words):
        if length() <= 19:
            break
        if len(parts[i]) > 3:
            parts[i] = parts[i][0] + re.sub(r'[aeiouAEIOU]', '', parts[i][1:])
    while length() > 19:
        longest = max(words, key=lambda i: (len(parts[i]), i))
        if len(parts[longest]) <= 2:
            break
        parts[longest] = parts[longest][:-1]
    if length() > 19:
        return compact(base)
    return ''.join(parts)


def compact(base):
    """Shorten an identifier with too many words to keep a separator between each.

    The leading words, which usually name the subsystem, are joined in camel
    case and the trailing words that tell sibling fields apart keep their
    separators, so the result stays readable instead of a run of letters.
    """
    text = base.replace('_', ' ')
    for long, short in ABBREVIATIONS + COMPACT_ABBREVIATIONS:
        text = re.sub(r'(?<![A-Za-z0-9])' + long + r'(?![A-Za-z0-9])', short, text, flags=re.I)
    words = re.findall(r'[A-Z][a-z]+|[a-z]+|[A-Z]+(?![a-z])|\d+', text)
    groups = [[word] for word in words if word.lower() not in STOP_WORDS] or [[word] for word in words]

    def render():
        return '_'.join(group[0] + ''.join(word[:1].upper() + word[1:] for word in group[1:]) for group in groups)

    def trim(minimum):
        while len(render()) > 19:
            longest = [(len(word), g, i) for g, group in enumerate(groups) for i, word in enumerate(group) if len(word) > minimum]
            if not longest:
                return
            _, g, i = max(longest)
            groups[g][i] = groups[g][i][:-1]

    for group in reversed(groups):
        for i in reversed(range(len(group))):
            if len(render()) <= 19:
                break
            if len(group[i]) > 3:
                group[i] = group[i][0] + re.sub(r'[aeiouAEIOU]', '', group[i][1:])
    trim(3)
    while len(render()) > 19 and len(groups) > 1:
        groups[0:2] = [groups[0] + groups[1]]
    trim(2)
    return render()


def abbreviate(name, used):
    """Return a unique ds_name of at most 19 characters for a field.

    Names are compared without regard to case, since names that differ only
    in case are easy to confuse in the user interface.
    """
    # Ceph sends pairs such as cap+ and cap-, which would otherwise both become cap
    name = re.sub(r'\+$', '_plus', re.sub(r'-$', '_minus', name))
    used_lower = {item.lower() for item in used}
    base = re.sub(r'[^A-Za-z0-9_]', '_', name)
    base = re.sub(r'_+', '_', base).strip('_') or 'value'
    if len(base) > 19:
        for long, short in ABBREVIATIONS:
            base = re.sub(r'(?<![A-Za-z0-9])' + long + r'(?![A-Za-z0-9])', short,
                          base.replace('_', ' ')).replace(' ', '_')
            if len(base) <= 19:
                break
    if len(base) > 19:
        base = shorten(base)
    if len(base) > 19:
        digest = hashlib.md5(name.encode('utf-8')).hexdigest()[:3]
        base = base[:15] + '_' + digest
    candidate = base
    if candidate.lower() in used_lower:
        digest = hashlib.md5(name.encode('utf-8')).hexdigest()
        candidate = base[:15] + '_' + digest[:3]
        position = 3
        while candidate.lower() in used_lower:
            position += 1
            candidate = base[:15] + '_' + digest[position:position + 3]
    used.add(candidate)
    return candidate


def bounds(field):
    if field['type'] in ('COUNTER', 'DERIVE', 'ABSOLUTE'):
        return 0, None
    if field.get('value_type') == 'boolean':
        return 0, 1
    if field.get('unit') == 'percent':
        return 0, 100
    if field.get('unit') in ('bytes', 'kilobytes', 'megabytes', 'gigabytes'):
        return 0, None
    return None, None


def choose_index(tags):
    for tag in INDEX_TAGS:
        if tag in tags:
            return tag
    return ''


# ---------------------------------------------------------------- build

def git_version(checkout):
    try:
        output = subprocess.run(['git', '-C', checkout, 'describe', '--tags', '--exact-match'],
                                stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                universal_newlines=True, check=True).stdout.strip()
        return output or None
    except (OSError, subprocess.CalledProcessError):
        return None


def plugin_category(plugin, tags):
    for category, plugins in CATEGORY.items():
        if plugin in plugins:
            return category
    for tag in tags:
        if tag in README_CATEGORY:
            return README_CATEGORY[tag]
    return 'Other'


def merge_fields(target, other):
    """Add the fields of another plugin's class of the same name to target."""
    known = {field['field'] for field in target['fields']}
    used = {field['ds_name'] for field in target['fields']}
    for field in other['fields']:
        if field['field'] in known:
            continue
        field = dict(field)
        if field['ds_name'].lower() in {name.lower() for name in used}:
            field['ds_name'] = abbreviate(field['field'] + '_' + other['plugin'], used)
        else:
            used.add(field['ds_name'])
        target['fields'].append(field)
    target['fields'].sort(key=lambda field: field['field'])
    for tag in other['tags']:
        if tag not in target['tags']:
            target['tags'].append(tag)
    target['tags'].sort()
    target['popular'] = target['popular'] or other['popular']


def build(checkout, version, overrides):
    inputs = os.path.join(checkout, 'plugins', 'inputs')
    tag = version or 'master'
    plugin_overrides = overrides.get('plugins', {})
    classes = {}
    stats = {'parsed': 0, 'skipped': [], 'empty': [], 'catalogued': set(), 'seen': {}}

    for plugin in sorted(os.listdir(inputs)):
        readme = os.path.join(inputs, plugin, 'README.md')
        if not os.path.isfile(readme):
            continue
        # A skipped plugin can still be catalogued from measurements curated in the overrides
        if plugin in SKIP and not plugin_overrides.get(plugin, {}).get('curated'):
            stats['skipped'].append(plugin)
            continue
        stats['parsed'] += 1
        text = read(readme)
        parts = sections(text)
        title, description = describe_plugin(text)
        settings = plugin_overrides.get(plugin, {})
        category = settings.get('category') or plugin_category(plugin, readme_tags(text))
        counter_type = settings.get('counter_type') or ('COUNTER' if category in COUNTER_CATEGORIES else 'DERIVE')
        popular = bool(settings.get('popular', False))
        reference = '%s/blob/%s/plugins/inputs/%s/README.md' % (REPOSITORY, tag, plugin)
        renames = settings.get('rename_measurements', {})
        skip_measurements = set(settings.get('skip_measurements', []))
        merge_into = settings.get('merge_into')
        strip_prefix = settings.get('strip_field_prefix')

        def target_name(name):
            name = renames.get(name, name)
            if merge_into and name not in settings.get('measurements', {}):
                return merge_into
            return name

        def field_key(key):
            return re.sub(strip_prefix, '', key) if strip_prefix else key

        documented = parse_metrics(parts.get('Metrics', []), plugin)
        examples = parse_examples(parts.get('Example Output', []))

        measurements = {}
        for name, entry in documented.items():
            target = measurements.setdefault(target_name(name), {'tags': [], 'fields': {}})
            target['tags'].extend(t for t in entry['tags'] if t not in target['tags'])
            for field in entry['fields']:
                field = dict(field, name=field_key(field['name']))
                target['fields'].setdefault(field['name'], field)
        for name, entry in examples.items():
            target = measurements.setdefault(target_name(name), {'tags': [], 'fields': {}})
            target['tags'].extend(t for t in entry['tags'] if t not in target['tags'])
            for key, value_type in entry['fields'].items():
                key = field_key(key)
                field = target['fields'].get(key)
                if field is None:
                    target['fields'][key] = {'name': key, 'value_type': None if value_type == 'string' else value_type,
                                             'unit': None, 'kind': None, 'string': value_type == 'string',
                                             'description': ''}
                elif field['value_type'] is None and value_type != 'string':
                    field['value_type'] = value_type
                elif value_type == 'string' and field['value_type'] is None:
                    field['string'] = True

        for name, extra in settings.get('measurements', {}).items():
            if name != '*' and name not in measurements and extra.get('fields'):
                measurements[name] = {'tags': [], 'fields': {}}
        stats['seen'][plugin] = set(measurements)

        produced = False
        for name in sorted(measurements):
            if name in skip_measurements:
                continue
            entry = measurements[name]
            extra = dict(settings.get('measurements', {}).get('*', {}))
            specific = settings.get('measurements', {}).get(name, {})
            # Fields named for every measurement ("*") only adjust fields that
            # exist; fields named for one measurement are added when missing.
            shared_fields = dict(extra.get('fields', {}))
            extra_fields = dict(shared_fields)
            extra_fields.update(specific.get('fields', {}))
            patterns = specific.get('patterns', []) + extra.get('patterns', [])
            drop = set(extra.get('drop_fields', [])) | set(specific.get('drop_fields', []))
            extra.update(specific)

            for key, field_override in specific.get('fields', {}).items():
                if key not in entry['fields'] and not field_override.get('drop'):
                    entry['fields'][key] = {'name': key, 'value_type': field_override.get('value_type'),
                                            'unit': None, 'kind': None, 'string': False, 'description': ''}

            tags = [t for t in entry['tags'] if t != 'host']
            if 'tags' in extra:
                tags = list(extra['tags'])
            index = extra['index'] if 'index' in extra else choose_index(tags)
            # A composite index names several tags separated by commas
            for index_tag in reversed([t.strip() for t in index.split(',') if t.strip()] if index else []):
                if index_tag not in tags:
                    tags.insert(0, index_tag)
            for prefix_tag in extra.get('field_prefix', []):
                if prefix_tag not in tags:
                    tags.append(prefix_tag)

            fields = []
            used = set()
            explicit_names = {o['ds_name'] for k, o in extra_fields.items() if 'ds_name' in o}
            used.update(explicit_names)

            for key in sorted(entry['fields']):
                field = entry['fields'][key]
                override = extra_fields.get(key, {})
                if key in drop or override.get('drop'):
                    continue
                if field['string'] and 'type' not in override:
                    continue
                if field['value_type'] is None and field['string']:
                    continue
                if (override.get('value_type') or field['value_type']) is None and 'type' not in override and TEXT_NAMES.match(key):
                    continue
                result = {'field': key}
                value_type = override.get('value_type') or field['value_type']
                unit = override['unit'] if 'unit' in override else (field['unit'] or name_unit(key))
                inferred = True
                field_type = None
                rule_bounds = {}
                dropped = False
                for rule in patterns:
                    if re.search(rule['match'], key):
                        if rule.get('drop'):
                            dropped = True
                            break
                        field_type = rule.get('type')
                        if 'unit' in rule and 'unit' not in override:
                            unit = rule['unit']
                        if 'value_type' in rule and 'value_type' not in override:
                            value_type = rule['value_type']
                        inferred = field_type is None
                        rule_bounds = rule
                        break
                if dropped and 'type' not in override:
                    continue
                if 'scale' in rule_bounds and 'scale' not in override:
                    override = dict(override, scale=rule_bounds['scale'])
                if 'type' in override:
                    field_type = override['type']
                    inferred = False
                elif field_type is None:
                    if field['kind']:
                        kind = field['kind']
                        inferred = False
                    elif value_type == 'boolean':
                        kind = 'gauge'
                    else:
                        kind = infer_kind(key)
                    field_type = counter_type if kind == 'counter' else 'GAUGE'
                result['ds_name'] = override.get('ds_name') or abbreviate(key, used)
                result['type'] = field_type
                if field_type in ('COUNTER', 'DERIVE') and value_type == 'float':
                    # Unitless float totals are counts that only travel as
                    # floats; rounding them loses nothing, so they keep scale 1.
                    if 'scale' in override:
                        scale = override['scale']
                    else:
                        scale, unit = SCALES.get(unit, (1, unit))
                    if scale != 1:
                        result['scale'] = scale
                if unit:
                    result['unit'] = unit
                if value_type:
                    result['value_type'] = value_type
                low, high = bounds(dict(result))
                for bound, value in (('min', low), ('max', high)):
                    if bound in rule_bounds:
                        value = rule_bounds[bound]
                    if bound in override:
                        value = override[bound]
                    result[bound] = value
                desc = override.get('description') or field.get('description')
                if desc:
                    result['description'] = desc
                result['inferred'] = inferred
                fields.append(result)

            if not fields:
                continue

            entry_class = {
                'class': name,
                'plugin': plugin,
                'category': extra.get('category', category),
                'description': extra.get('description') or description or title,
                'index': index,
                'tags': sorted(tags),
                'popular': bool(extra.get('popular', popular)),
                'references': [reference],
                'fields': fields,
            }
            if 'filter' in extra:
                # Rows whose tag has another value (per CPU, per device) would share the index; keep only this one
                entry_class['filter'] = extra['filter']
            if 'field_prefix' in extra:
                # Rows that send the same field names, told apart by these tags, store each as a field of its own
                entry_class['field_prefix'] = extra['field_prefix']
            if 'restart' in extra:
                # The uptime of the server a row is from, so a counter's first sample after a restart is not a rate across it
                entry_class['restart'] = extra['restart']
            if 'store_as' in extra:
                # Fields the target class catalogues under a prefix are stored there, beside the values they belong with
                entry_class['store_as'] = extra['store_as']
            if name in classes:
                # Several plugins can emit the same measurement; the class
                # belongs to the plugin of the same name, otherwise to the
                # first, and gains the other plugin's fields.
                existing = classes[name]
                if plugin == name and existing['plugin'] != name:
                    entry_class, existing = existing, entry_class
                    classes[name] = existing
                merge_fields(existing, entry_class)
            else:
                classes[name] = entry_class
            produced = True

        if produced:
            stats['catalogued'].add(plugin)
        else:
            stats['empty'].append(plugin)

    for plugin in sorted(plugin_overrides):
        if plugin not in stats['seen']:
            warn('warning: overrides name plugin %s, which was not parsed' % plugin)
            continue
        for name in sorted(plugin_overrides[plugin].get('measurements', {})):
            if name != '*' and name not in stats['seen'][plugin]:
                warn('warning: overrides name measurement %s of %s, which was not found' % (name, plugin))

    document = {
        'schema': 1,
        'provider': 'telegraf',
        'name': 'Telegraf',
        'version': version.lstrip('v') if version else 'master',
        'generated_by': GENERATED_BY,
        'transports': ['mqtt', 'amqp', 'https'],
        'formats': ['json'],
        'notes': overrides.get('notes', []),
        'references': ['%s/tree/%s/plugins/inputs' % (REPOSITORY, tag),
                       '%s/tree/%s/plugins/serializers/json' % (REPOSITORY, tag)],
        'classes': [classes[name] for name in sorted(classes)],
    }

    return document, stats


def main(argv):
    args = list(argv[1:])
    output = None
    version = None
    overrides_file = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'telegraf_overrides.json')
    positional = []

    while args:
        arg = args.pop(0)
        if arg in ('-h', '--help'):
            sys.stdout.write(__doc__)
            return 0
        if arg in ('--output', '--version', '--overrides') and args:
            value = args.pop(0)
            if arg == '--output':
                output = value
            elif arg == '--version':
                version = value
            else:
                overrides_file = value
        else:
            positional.append(arg)

    if len(positional) != 1 or not os.path.isdir(os.path.join(positional[0], 'plugins', 'inputs')):
        sys.stderr.write('usage: build_telegraf.py TELEGRAF_CHECKOUT [--output FILE] [--version TAG]\n')
        return 2

    checkout = positional[0]
    version = version or git_version(checkout)
    overrides = json.loads(read(overrides_file)) if os.path.isfile(overrides_file) else {}
    document, stats = build(checkout, version, overrides)

    text = json.dumps(document, indent=2, ensure_ascii=False) + '\n'

    if output:
        with open(output, 'w', encoding='utf-8', newline='\n') as handle:
            handle.write(text)
    else:
        sys.stdout.write(text)

    classes = document['classes']
    fields = [field for entry in classes for field in entry['fields']]
    inferred = sum(1 for field in fields if field.get('inferred'))
    warn('telegraf %s: %d plugins parsed, %d skipped, %d catalogued, %d without numeric metrics'
         % (document['version'], stats['parsed'], len(stats['skipped']), len(stats['catalogued']),
            len(stats['empty'])))
    warn('%d classes, %d fields (%d inferred, %d documented or curated)'
         % (len(classes), len(fields), inferred, len(fields) - inferred))
    if stats['empty']:
        warn('no numeric metrics found: ' + ' '.join(sorted(stats['empty'])))

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
