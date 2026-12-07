# How collectd encodes data source types on the wire

This note documents, from the collectd source code, how collectd 5.x sends
values and their data source types over the transports the Stream plugin
receives: HTTPS (`write_http`), MQTT (`mqtt`) and AMQP (`amqp`). It explains
why a receiver must not blindly use the `dstypes` it receives as the RRD type,
and gives the algorithm the receiver should follow. `catalogue/collectd.json`,
built by `build_collectd.py`, carries the `types.db` table that algorithm needs.

## Sources

| Checkout | Commit | Notes |
|----------|--------|-------|
| tag `collectd-5.12.0` | `3f935d017e81` (2020-09-03) | Primary source: the last 5.x release. All citations without a prefix refer to it, paths relative to `src/` |
| branch `main` | `12eb0ab8df54` | Still the 5.x value list API. Adds `Format InfluxDB` to write_http and `Format JSON` to mqtt. Cited as `main:` |
| tag `collectd-6.1.3` (latest release) | `b9c812a6b59d` | collectd 6 uses metric families, not value lists. Cited as `6.1.3:`, see [collectd 6](#collectd-6) |

The Stream receiver's collectd field naming (type, type_instance, dsname) only
exists in collectd 5.x, so 5.12.0 is the version catalogued.

Receiver code referred to: `process_collectd()` in `includes/functions.php` (cited by function, as that file is changing).

## Data source types in collectd 5.x

`daemon/plugin.h:40-53` defines the four types and the strings used on the
wire:

| Constant | Value | `DS_TYPE_TO_STRING` | C type (`plugin.h:90-93`) | RRD type |
|----------|-------|---------------------|---------------------------|----------|
| `DS_TYPE_COUNTER` | 0 | `"counter"` | `counter_t` = `unsigned long long` | `COUNTER` |
| `DS_TYPE_GAUGE` | 1 | `"gauge"` | `gauge_t` = `double` | `GAUGE` |
| `DS_TYPE_DERIVE` | 2 | `"derive"` | `derive_t` = `int64_t` | `DERIVE` |
| `DS_TYPE_ABSOLUTE` | 3 | `"absolute"` | `absolute_t` = `uint64_t` | `ABSOLUTE` |

The type of every value comes from `types.db`, looked up by the value list's
`type`: `<type> <dsname>:<TYPE>:<min>:<max>[, ...]`, `U` for an unknown bound.

## a. write_http `Format "JSON"`

Code: `utils/format_json/format_json.c`, called from `write_http.c:497-509`.
`Content-Type: application/json` (`write_http.c:228`).

Layout (`value_list_to_json`, `format_json.c:305-377`); each value list is one
object, a POST body is a JSON array of them (`format_json_finalize`,
`format_json.c:425-450`):

```json
[
  {
    "values": [1901474177, 1089227306],
    "dstypes": ["derive", "derive"],
    "dsnames": ["rx", "tx"],
    "time": 1765000000.123,
    "interval": 10.000,
    "host": "web01",
    "plugin": "interface",
    "plugin_instance": "eth0",
    "type": "if_octets",
    "type_instance": "",
    "meta": {"network:received": true}
  }
]
```

* Key order is fixed: `values`, `dstypes`, `dsnames`, `time`, `interval`,
  `host`, `plugin`, `plugin_instance`, `type`, `type_instance`, then `meta`
  only when the value list has meta data (`format_json.c:332-369`).
* `time` and `interval` are cdtime converted to seconds as floats with three
  decimals: `"%.3f"` of `CDTIME_T_TO_DOUBLE()` (`format_json.c:344-345`).
* Strings are quoted with `"` and `\` escaped; control characters are replaced
  by `?` (`json_escape_string`, `format_json.c:46-85`).
* `values` (`values_to_json`, `format_json.c:87-150`):
  * GAUGE: `"%.15g"` (`JSON_GAUGE_FORMAT` = `GAUGE_FORMAT`,
    `format_json.h:34-35`, `daemon/collectd.h:249`); non finite (NaN, ±Inf)
    becomes `null` (`format_json.c:114-118`).
  * StoreRates **true**: COUNTER, DERIVE and ABSOLUTE are replaced by the per
    second rate from the value cache, `uc_get_rate()`, printed as `"%.15g"`,
    `null` when not finite (`format_json.c:119-131`). The first value after
    collectd starts has no previous value, so its rate is NaN and is sent as
    `null` (`daemon/utils_cache.c:163-183`).
  * StoreRates **false**: the raw integers: COUNTER `PRIu64`, DERIVE
    `PRIi64`, ABSOLUTE `PRIu64` (`format_json.c:132-137`). They are never
    `null`.
* `dstypes` (`dstypes_to_json`, `format_json.c:152-182`) prints
  `DS_TYPE_TO_STRING(ds->ds[i].type)` – the type from `types.db` – and does
  **not** look at `store_rates`. With StoreRates true a rate is therefore still
  labelled `"counter"`, `"derive"` or `"absolute"`.
* `StoreRates` defaults to **false** in write_http: the callback is
  `calloc()`ed (`write_http.c:683`) and only `StoreRates` sets
  `cb->store_rates` (`write_http.c:781-782`); documented in
  `collectd.conf.pod:11157-11160`. The default `Format` is `Command`
  (`write_http.c:690`); `JSON` and `KAIROSDB` are the other values
  (`write_http.c:644-650`).

The same function serves amqp `Format JSON` and, on `main`, mqtt
`Format JSON`.

Example with `StoreRates true` (same series, ten seconds later):

```json
[{"values":[12345.6789,2345.1],"dstypes":["derive","derive"],"dsnames":["rx","tx"],"time":1765000010.123,"interval":10.000,"host":"web01","plugin":"interface","plugin_instance":"eth0","type":"if_octets","type_instance":""}]
```

A real COUNTER (rrdcached journal, `types.db:44 counter value:COUNTER:U:U`)
and a GAUGE with an unknown value:

```json
[{"values":[183745],"dstypes":["counter"],"dsnames":["value"],"time":1765000000.001,"interval":10.000,"host":"rrd01","plugin":"rrdcached","plugin_instance":"","type":"counter","type_instance":"journal-bytes"},
 {"values":[null,0.52,0.48],"dstypes":["gauge","gauge","gauge"],"dsnames":["shortterm","midterm","longterm"],"time":1765000000.002,"interval":10.000,"host":"rrd01","plugin":"load","plugin_instance":"","type":"load","type_instance":""}]
```

## b. write_http `Format "Command"` and `Format "InfluxDB"`

### Command (PUTVAL) – the write_http default

`wh_write_command` (`write_http.c:402-441`), `Content-Type: text/plain`
(`write_http.c:230`):

```
PUTVAL <host>/<plugin>[-<plugin_instance>]/<type>[-<type_instance>] interval=<%.3f> <time>:<v1>[:<v2>...]\r\n
```

```
PUTVAL web01/interface-eth0/if_octets interval=10.000 1765000000.123:1901474177:1089227306
PUTVAL "web01/df-boot efi/df_complex-used" interval=10.000 1765000000.123:104857600
```

* The identifier is `format_name()` (`utils/common/common.c:863-903`, via
  `FORMAT_VL`, `common.h:323`), quoted only when it contains a space, tab,
  `"` or `\` (`escape_string`, `common.c`).
* The values are `format_values()` (`common.c:905-959`): `"%.3f"` time, then
  per data source GAUGE `"%.15g"`, a `"%.15g"` rate when StoreRates is true,
  else the raw integer. NaN is printed by `printf` as `nan` or `-nan`; there is
  no `U`.
* **No type information**: neither the data source names nor their types are
  sent. The receiver must look the `type` up in `types.db`, exactly as
  collectd's own `unixsock`/`exec` PUTVAL parser does (`parse_values`,
  `common.c:1101-1155`, which needs the `data_set_t`).
* The Stream receiver currently rejects PUTVAL bodies
  (the `PUTVAL` check at the top of `process_collectd()`).

### InfluxDB line protocol – `main` only

`main:write_http.c:76,713-714` adds `Format "InfluxDB"`, written by
`main:utils/format_influxdb/format_influxdb.c:75-212`:

```
<plugin>,host=<host>[,instance=<plugin_instance>][,type=<type>][,type_instance=<type_instance>] <dsname>=<value>[,...] <time>
interface,host=web01,instance=eth0,type=if_octets rx=1901474177i,tx=1089227306i 1765000000123000000
```

GAUGE and rates are `%lf` floats; raw COUNTER, DERIVE and ABSOLUTE get the
integer suffix `i` (`format_influxdb.c:148-185`); NaN values are left out;
the timestamp is in nanoseconds (`main:write_http.c:607-609`).
The data source type is not sent: an `i` only says "raw integer, cumulative or
reset on read", not which of the three. 5.12.0 has no InfluxDB format
(`write_http.c:72-74`).

## c. The mqtt plugin

`mqtt.c` publishes one message per value list.

* Topic (`format_topic`, `mqtt.c:488-510`):
  `<Prefix>/<host>/<plugin>[-<plugin_instance>]/<type>[-<type_instance>]`.
  `Prefix` defaults to `collectd` (`mqtt.c:44,584`); with an empty prefix the
  topic is just `FORMAT_VL`. `#` and `+` are replaced by `_` – only when a
  prefix is set (`mqtt.c:505-507`).
* Payload: `format_values()` (`mqtt.c:529`), the same text as the PUTVAL
  values: `<time %.3f>:<v1>[:<v2>...]`. On 5.12.0 the payload length is
  `strlen(payload) + 1`, so **the message ends with a NUL byte**
  (`mqtt.c:535`); `main` sends `strlen(payload)` (`main:mqtt.c:558`).
* `StoreRates` defaults to **true** (`mqtt.c:585`, `mqtt.c:621`,
  `collectd.conf.pod:5415-5418`), so by default COUNTER, DERIVE and ABSOLUTE
  values arrive as `"%.15g"` rates.
* **No data source type and no data source names are transmitted.**
  collectd's own MQTT subscriber shows what a receiver has to do: keep the last
  three topic levels (`strip_prefix`, `mqtt.c:155-174`), parse them as an
  identifier (`parse_identifier_vl`, `mqtt.c:197`; the first `-` separates the
  instance, `common.c:993,999`), look the type up in its local `types.db`
  (`plugin_get_ds(vl.type)`, `mqtt.c:205`) and parse the values with it
  (`parse_values`, `mqtt.c:228`).
* `main` adds `Format "Plain"|"JSON"` (`main:mqtt.c:72-73,538-556,714-716`,
  default Plain `main:mqtt.c:768`); with JSON the payload is the write_http
  JSON array above, including `dstypes`.

```
topic:   collectd/web01/interface-eth0/if_octets
payload: 1765000000.123:12345.6789:2345.1\0        (StoreRates true, the default)
topic:   collectd/web01/load/load
payload: 1765000000.123:0.12:0.34:0.45\0
```

## d. The amqp plugin

* Formats `Command`, `JSON`, `Graphite` (`amqp.c:61-63,853-875`), default
  `Command` (`amqp.c:893`); `content_type` is `text/collectd`,
  `application/json` or `text/graphite` (`amqp.c:767-772`).
* `StoreRates` defaults to **false** (`amqp.c:912`); setting it also sets the
  Graphite `GRAPHITE_STORE_RATES` flag (`amqp.c:995-998`).
* Routing key (`amqp.c:800-815`): `RoutingKey` when configured, otherwise
  `collectd/<host>/<plugin>/<plugin_instance>/<type>/<type_instance>` with
  every `.` turned into `/` and every `/` into `.`, so on the wire it is
  `collectd.<host>.<plugin>.<plugin_instance>.<type>.<type_instance>` (empty
  parts stay empty; dots inside host names become `/`).
* `Command` uses `cmd_create_putval()` which always passes
  `store rates = false` (`utils/cmds/putval.c:304-327`, line 316):
  **amqp PUTVAL ignores StoreRates** and sends raw values, without `\r\n`.
* `JSON` is the write_http JSON for a single value list, honouring StoreRates
  (`amqp.c:823-829`), with the same `dstypes` caveat.
* `Graphite` (`utils/format_graphite/format_graphite.c:297-377`): one line per
  data source, `<prefix><host><postfix>.<plugin>[-<pi>].<type>[-<ti>][.<dsname>] <value> <epoch>\r\n`,
  the dsname appended when the type has more than one data source; rates are
  `"%f"`. No type information.

```
routing key: collectd.web01.interface.eth0.if_octets.
text/collectd:    PUTVAL web01/interface-eth0/if_octets interval=10.000 1765000000.123:1901474177:1089227306
application/json: [{"values":[1901474177,1089227306],"dstypes":["derive","derive"],...}]
text/graphite:    web01.interface-eth0.if_octets.rx 1901474177 1765000000
```

## e. Semantics of the four types

| collectd | Stored as | Rate computed by collectd (`daemon/utils_cache.c:359-386`) | RRD |
|----------|-----------|-------------------------------------------------------------|-----|
| gauge | double | the value itself | `GAUGE` |
| counter | unsigned 64 bit, wraps | `counter_diff()` (`common.c:1322-1335`) assumes a 32 bit wrap when the old value was <= 2^32-1, else a 64 bit wrap; never negative | `COUNTER` |
| derive | signed 64 bit | plain difference / time; **can be negative** after a reset; `types.db` gives min 0 so RRDtool (and collectd's own consumers) discard the negative rate | `DERIVE`, min 0 |
| absolute | unsigned 64 bit, reset by the source on every read | value / time since the last value | `ABSOLUTE` |

* `types.db.pod:47-48`: ABSOLUTE is supported "for historic reasons" and its
  use is "strongly discouraged"; 5.12.0 has a single ABSOLUTE type,
  `absolute` (`types.db:1`).
* Since collectd 5.0 the cumulative types in `types.db` are DERIVE:
  `cpu` (`types.db:45`), `disk_octets` (`:64`), `if_octets` (`:134`), ...
  5.12.0 `types.db` defines 366 types with 419 data sources: 229 GAUGE,
  176 DERIVE, 1 ABSOLUTE and only 13 COUNTER, in 6 types: `counter` (`:44`),
  `dpdk_telemetry` (`:86`) and the "Legacy types (required for the v5 upgrade
  target)" `arc_counts`, `arc_l2_bytes`, `mysql_qcache`, `mysql_threads`
  (`types.db:361-371`). `types.db.pod:11-12`
  still shows the collectd 4 definition
  `if_octets rx:COUNTER:0:4294967295, tx:COUNTER:0:4294967295`; hosts with an
  old or custom `TypesDB` send `counter` for interface and disk octets.
* JSON numbers: raw COUNTER and ABSOLUTE values go up to 2^64-1 and DERIVE
  spans ±2^63. PHP's `json_decode()` keeps integers up to `PHP_INT_MAX`
  (2^63-1) exact but returns a float for larger ones
  (`18446744073709551615` decodes to `1.844674407371E+19`), losing the low
  digits and printing in exponent form, which `rrdtool update` rejects for a
  COUNTER. JavaScript and other double based parsers already lose precision
  above 2^53. Decode with `JSON_BIGINT_AS_STRING` and hand the digit string
  to rrdtool. Rates are always doubles.

## f. The counter oddity

What goes wrong when a receiver stores the received `dstypes` entry as the RRD
type and the received number as its value, as `process_collectd()` does
(`$save['dstype'] = $r['dstypes'][$index]` and `$save['value'] = $r['values'][$index]`):

1. **StoreRates true sends rates labelled as cumulative types.** With JSON and
   StoreRates true (opt in for write_http and amqp, the default for mqtt on
   `main` with Format JSON) the value is already a per second rate but
   `dstypes` still says `"derive"`/`"counter"`/`"absolute"`
   (`format_json.c:119-131` versus `format_json.c:175`). Stored in a DERIVE or
   COUNTER RRD, RRDtool differentiates the rate a second time: the graph shows
   the change of the rate (near zero, negative values dropped by min 0)
   instead of the traffic. The JSON cannot tell the two cases apart, except
   that rates are usually non integers and can be `null`.
2. **MQTT and PUTVAL carry no type at all.** The receiver must take the type
   from `types.db` by the collectd type name. Because mqtt defaults to
   StoreRates true, the `types.db` type must then be **overridden to GAUGE**
   unless the publisher is known to use `StoreRates false`.
3. **counter versus derive.** The same series can arrive as `"counter"` (old
   or custom `types.db`, `rrdcached`'s `counter` type) or `"derive"` (5.x
   `types.db`). An RRD created as COUNTER treats a reset to zero as a 32 or 64
   bit wrap and records a huge spike; DERIVE with min 0 drops it. Changing a
   collectd upgrade's `dstypes` under an existing RRD silently changes the
   meaning of the data source, and an RRD whose DS type differs from the
   template's cannot be updated consistently.
4. **absolute.** A raw ABSOLUTE stored as DERIVE or COUNTER produces nonsense
   (the value is not cumulative); stored as GAUGE it is a count per interval,
   not per second.
5. **null and nan.** JSON `null` (first value after a restart, NaN gauges) and
   PUTVAL/MQTT `nan`/`-nan` must be written as `U`, not `0`.
6. **Big integers.** See section e.
7. **Empty field names (fixed).** The receiver's original naming rule made
   field `''` for every series whose type equals the plugin, has no
   type_instance and a single data source called `value` (`uptime`, `users`,
   `entropy`, `contextswitch`, the totals of `conntrack` and `cpufreq`) and
   `_shortterm`, `_midterm`, `_longterm` for `load`. The current rule falls
   back to the type name, see [Field naming](#field-naming).

### Recommended receiver algorithm

For each value list (JSON object, PUTVAL line or MQTT message):

1. Identify `host`, `plugin`, `plugin_instance`, `type`, `type_instance`:
   JSON keys; PUTVAL identifier; MQTT the **last three** topic levels, splitting
   plugin and type at the first `-`; AMQP the routing key or the body.
   Strip a trailing NUL from MQTT payloads.
2. Look up `type` in the `types` table of `catalogue/collectd.json` (the
   sender's own `types.db` if the site provides one). This gives, per data
   source, `dsname`, `type`, `min`, `max`. For JSON use the received
   `dsnames`; if `dsnames`/`dstypes` disagree with the table, trust the
   payload's `dsnames` and its `dstypes` for raw values (they come from the
   sender's `types.db`); if the type is unknown and the payload has no
   `dstypes`, store GAUGE.
3. Decide whether the values are rates:
   * JSON / InfluxDB: the sender's StoreRates setting is not on the wire. Use a
     per receiver option "collectd sends rates (StoreRates true)" defaulting to
     **false** for HTTPS and AMQP and **true** for MQTT. As a safety net, a
     value for a non gauge data source that is `null` or not an integer means
     rates.
   * MQTT plain: rates unless the receiver option says StoreRates false.
   * PUTVAL over AMQP: never rates. PUTVAL over write_http: rates only with
     StoreRates true.
4. Effective RRD type and value per data source:
   * `gauge` → `GAUGE`, value as received.
   * rate (step 3) → `GAUGE`, value as received; keep the `types.db` `min`
     (0 for DERIVE, so negative rates after a reset are dropped) and `max`
     (both are per second bounds already).
   * raw `counter` → `COUNTER`; raw `derive` → `DERIVE` with min 0 (or the
     table's min); raw `absolute` → `ABSOLUTE`.
   * Keep the RRD type a data source was created with: if a later value list
     reports a different type (collectd upgrade, StoreRates change), log it and
     convert to the existing type rather than recreating the RRD.
5. Values: `null`, `nan`, `-nan`, `inf` → `U`. Keep integers as strings
   (`JSON_BIGINT_AS_STRING`) so 64 bit counters reach rrdtool unchanged.
6. Field name: see [Field naming](#field-naming).

### Field naming

The receiver stores class = plugin, class_index = plugin_instance and, per
data source, this field (implemented in `build_collectd.py`, `field_name()`):

```
if type == plugin:          base = type_instance
elif type_instance != '':   base = type + '_' + type_instance
else:                       base = type
if base == '':              base = type
field = base + ('_' + dsname if dsname != 'value' else '')
```

| plugin / type-type_instance, dsnames | field(s) |
|---------------------------------------|----------|
| cpu / cpu-user, value | `user` |
| uptime / uptime, value | `uptime` |
| load / load, shortterm midterm longterm | `load_shortterm`, `load_midterm`, `load_longterm` |
| conntrack / conntrack, value | `conntrack` |
| conntrack / conntrack-max, value | `max` |
| interface / if_octets, rx tx | `if_octets_rx`, `if_octets_tx` |
| df / df_complex-used, value | `df_complex_used` |

## collectd 6

collectd 6 (the 6.x tags, latest `collectd-6.1.3`) replaced value lists with
metric families. `6.1.3:utils/format_json/format_json.c:194-288` writes

```json
[{"name":"system.network.io","type":"COUNTER","metrics":[{"labels":{"system.device":"eth0","network.io.direction":"receive"},"timestamp_ms":"1765000000123","value":"1901474177"}]}]
```

with metric types `GAUGE`, `COUNTER`, `FPCOUNTER`, `UP_DOWN_COUNTER`, ...
(`6.1.3:format_json.c:160-176`), values and timestamps as strings, and
`store_rates` ignored (`/* TODO(octo): handle store_rates. */`,
`6.1.3:format_json.c:219`). write_http also gained `InfluxDB` and `OTLP_JSON`
formats (`6.1.3:write_http.c:71-75`). There is no `plugin`/`type`/`dsnames`
in that JSON, so the Stream receiver's collectd parser and this catalogue
apply to collectd 5.x senders only; `types.db` is kept in 6.x for the
`target_v5upgrade` compatibility path.
