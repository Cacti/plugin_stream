#!/usr/bin/env python3
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# +-------------------------------------------------------------------------+
"""Writes sparkplug.json: Sparkplug B messages encoded by Eclipse Tahu.

The payloads are built with Tahu's own Python helpers (python/core of
https://github.com/eclipse-tahu/tahu: sparkplug_b.py, sparkplug_b_pb2.py and
array_packer.py), so they carry Tahu's encoding of every datatype, including
signed integers stored as their two's complement.

Usage: PROTOCOL_BUFFERS_PYTHON_IMPLEMENTATION=python make_sparkplug.py TAHU_CORE_DIR [OUTPUT [TIME_MS]]

OUTPUT defaults to sparkplug.json next to this script; TIME_MS, the time of the
birth messages, defaults to a fixed time so the fixture does not change.
"""

import base64
import json
import os
import sys

sys.path.insert(0, sys.argv[1])

import sparkplug_b as sparkplug   # noqa: E402
from sparkplug_b import MetricDataType as T   # noqa: E402
from sparkplug_b_pb2 import Payload   # noqa: E402

TIME = int(sys.argv[3]) if len(sys.argv) > 3 else 1764986400000


def unit(metric, value):
	metric.properties.keys.extend(['engUnit'])
	prop = metric.properties.values.add()
	prop.type = T.String
	prop.string_value = value


def message(topic, payload):
	return {'topic': topic, 'payload_base64': base64.b64encode(payload.SerializeToString()).decode()}


messages = []

nbirth = sparkplug.getNodeBirthPayload()
nbirth.timestamp = TIME
sparkplug.addMetric(nbirth, 'Node Control/Rebirth', 1, T.Boolean, False, TIME)
sparkplug.addMetric(nbirth, 'Uptime', 2, T.UInt64, 120, TIME)
unit(sparkplug.addMetric(nbirth, 'CPU Temperature', 3, T.Float, 41.5, TIME), '°C')
messages.append(message('spBv1.0/Plant1/NBIRTH/line3-gateway', nbirth))

dbirth = sparkplug.getDeviceBirthPayload()
dbirth.timestamp = TIME
unit(sparkplug.addMetric(dbirth, 'Hydraulic Pressure', 10, T.Double, 151.25, TIME), 'bar')
sparkplug.addMetric(dbirth, 'Cycle Count', 11, T.UInt64, 120000, TIME)
sparkplug.addMetric(dbirth, 'Motor Running', 12, T.Boolean, True, TIME)
unit(sparkplug.addMetric(dbirth, 'Oil Temperature Offset', 13, T.Int16, -5, TIME), '°C')
sparkplug.addMetric(dbirth, 'Drift', 14, T.Int32, -123456, TIME)
sparkplug.addMetric(dbirth, 'Position', 15, T.Int64, -9000000000, TIME)
sparkplug.addMetric(dbirth, 'Odometer', 16, T.UInt64, 18446744073709551000, TIME)
sparkplug.addMetric(dbirth, 'State', 17, T.String, 'RUN', TIME)
sparkplug.addMetric(dbirth, 'Trim', 18, T.Int8, -100, TIME)
sparkplug.addMetric(dbirth, 'Properties/Serial', 19, T.UInt32, 7741, TIME)
messages.append(message('spBv1.0/Plant1/DBIRTH/line3-gateway/press-07', dbirth))

ddata = sparkplug.getDdataPayload()
ddata.timestamp = TIME + 60000
sparkplug.addMetric(ddata, None, 10, T.Double, 152.75, TIME + 60000)
sparkplug.addMetric(ddata, None, 11, T.UInt64, 120034, TIME + 60000)
sparkplug.addMetric(ddata, None, 12, T.Boolean, False, TIME + 60000)
sparkplug.addMetric(ddata, None, 13, T.Int16, -7, TIME + 60000)
sparkplug.addMetric(ddata, None, 16, T.UInt64, 18446744073709551610, TIME + 60000)
sparkplug.addHistoricalMetric(ddata, None, 10, T.Double, 140.0)
sparkplug.addMetric(ddata, None, 99, T.Double, 1.0, TIME + 60000)

# Sparkplug 3.0 data messages should not repeat the datatype the birth gave (tck-id-payloads-metric-datatype-not-req)
for metric in ddata.metrics:
	metric.ClearField('datatype')

messages.append(message('spBv1.0/Plant1/DDATA/line3-gateway/press-07', ddata))

ndata = Payload()
ndata.timestamp = TIME + 60000
sparkplug.addMetric(ndata, None, 3, T.Float, 47.5, TIME + 60000)
sparkplug.addMetric(ndata, None, 2, T.UInt64, 180, TIME + 60000)
for metric in ndata.metrics:
	metric.ClearField('datatype')

messages.append(message('spBv1.0/Plant1/NDATA/line3-gateway', ndata))

output = sys.argv[2] if len(sys.argv) > 2 else os.path.join(os.path.dirname(os.path.abspath(__file__)), 'sparkplug.json')

with open(output, 'w') as fh:
	json.dump(messages, fh, indent='\t', ensure_ascii=False)
	fh.write('\n')
