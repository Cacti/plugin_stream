# Stream Data Source Catalogue

The catalogue lists the metrics that popular Stream providers publish, with
the information Cacti needs to store them in an RRD file: the Cacti data
source name, the RRDtool data source type, the unit and the expected range.

The Stream plugin uses it to:

* decide the data source type of providers that do not send one (Telegraf,
  Cisco telemetry, most IoT devices), and check the type that collectd sends
* suggest Stream Data Templates and Graph Templates by category
* recognise known classes and fields on the Metrics and Templates pages

There is one JSON document per provider. Documents built from upstream
sources are regenerated with the scripts in `contrib/catalogue/`; curated
documents are edited by hand. Every document must pass
`php tests/bin/validate-catalogue.php`.

## How stream metrics map to the catalogue

Every inbound metric is stored as `class`, `class_index` and `field`:

| Provider | class | class_index | field |
|----------|-------|-------------|-------|
| Telegraf | measurement name | the tag named by `index` (for example `cpu`, `interface`, `device`) | field key |
| collectd | plugin | plugin_instance | `type_instance` when the type is named after the plugin, otherwise `type` or `type_type_instance`, falling back to `type`; plus `_dsname` when the data source is not `value` (see `collectd.json`) |
| statsd (native) | `statsd_<metric type>`, or the documented prefix of a known emitter (`airflow.scheduler`, `kong.service`, ...) | the metric name for the generic classes, otherwise as the emitter class documents | the derived statistic (`count`, `rate`, `mean`, `upper_90`, ...), prefixed by the rest of the metric name for emitter classes |
| statsd through Telegraf | the bucket name with `.` replaced by `_`; its `metric_type` tag selects the `telegraf_statsd_<type>` class | `''` | Telegraf's statistic (`value`, `mean`, `90_percentile`, ...) |
| telemetry and IoT | the topic, sensor path or metric family named by the document | the key named by `index` | the leaf or JSON key |

## Document format

```json
{
  "schema": 1,
  "provider": "telegraf",
  "name": "Telegraf",
  "version": "1.34.0",
  "generated_by": "contrib/catalogue/build_telegraf.py",
  "transports": ["mqtt", "amqp", "https"],
  "formats": ["json"],
  "notes": ["Free text notes on how the provider encodes data types."],
  "references": ["https://github.com/influxdata/telegraf/tree/master/plugins/inputs"],
  "classes": [
    {
      "class": "cpu",
      "plugin": "cpu",
      "category": "CPU",
      "description": "Per CPU and total CPU time percentages",
      "index": "cpu",
      "tags": ["cpu"],
      "popular": true,
      "references": ["https://github.com/influxdata/telegraf/blob/master/plugins/inputs/cpu/README.md"],
      "fields": [
        {
          "field": "usage_idle",
          "ds_name": "usage_idle",
          "type": "GAUGE",
          "unit": "percent",
          "min": 0,
          "max": 100,
          "value_type": "float",
          "description": "Percent of time the CPU was idle",
          "inferred": false
        }
      ]
    }
  ]
}
```

### Document keys

| Key | Required | Meaning |
|-----|----------|---------|
| `schema` | yes | Always `1` |
| `provider` | yes | Lower case provider id, the file name without `.json` |
| `name` | yes | Display name |
| `version` | no | Upstream version that was catalogued |
| `generated_by` | yes | The builder script, or `curated` |
| `transports` | yes | Any of `mqtt`, `amqp`, `https` |
| `formats` | yes | Payload formats, for example `json`, `influx`, `collectd-command`, `statsd`, `protobuf` |
| `notes` | no | How the provider encodes data types, counters and timestamps |
| `references` | yes | Upstream documentation used to build the document |
| `classes` | yes | The metric classes |

### Class keys

| Key | Required | Meaning |
|-----|----------|---------|
| `class` | yes | The class name as it arrives, unique within the document |
| `plugin` | no | The upstream plugin, sensor path or device family that produces it |
| `category` | yes | One of the categories below |
| `description` | yes | Short description |
| `index` | yes | The tag or key that distinguishes instances, `""` for a single instance. Telegraf classes whose rows are different kinds of object may name several tags separated by commas; the values of those a row carries, in that order, joined with `.` are its index, such as `mysql_perf_schema`'s `server,schema,name,table,index,event_name,digest` (`127.0.0.1:3306.cacti.host`, `127.0.0.1:3306.cacti.host.PRIMARY`, `127.0.0.1:3306.wait/io/file/sql/binlog`). An index longer than the 191 characters stored keeps its start and ends in an md5 of the whole value |
| `tags` | no | Other tags that identify the series |
| `filter` | no | `{"tag": ..., "value": ...}`: only rows whose tag has this value are stored, for providers that also send per CPU or per device rows that would share the index, such as Docker's `cpu=cpu-total` row |
| `field_prefix` | no | Telegraf: a list of tags whose values, each followed by `_`, prefix the field names of a row, for rows that send the same field names with a different meaning, such as `mysql_perf_schema`'s lock wait counts and times (`perf_query`: `sql_lock_waits_seconds_total_read_normal`) and file reads and writes (`mode`: `write_file_events_total`); the field entries list the prefixed names |
| `store_as` | no | Telegraf: `{"class": ..., "field_prefix": ...}`: a field the target class catalogues as `field_prefix` followed by its name is stored in that class instead, with the same index, so a graph can draw it beside that class's values, such as `mysql_variables`' `max_connections` as `mysql`'s `variable_max_connections`; other fields stay in their own class |
| `restart` | no | Telegraf: `{"class": ..., "field": ..., "tag": ...}`, the class and field that report the uptime of the server a row's counters come from, and the tag naming that server (the class's index, such as `mysql`'s `server`). The server started at its latest uptime sample's time less the uptime; the first sample of a COUNTER or DERIVE field whose previous sample is older is written to Boost as unknown, so a counter that a restart, or for `uptime_since_flush_status` FLUSH STATUS, sets back is never drawn as a rate across it |
| `popular` | no | `true` for commonly deployed classes, used to order suggestions |
| `references` | no | Class specific documentation |
| `fields` | yes | The numeric fields; text fields are left out because they cannot be graphed |

### Field keys

| Key | Required | Meaning |
|-----|----------|---------|
| `field` | yes | The field name as it arrives, unique within the class |
| `ds_name` | yes | The Cacti data source name: 1 to 19 of `A-Z a-z 0-9 _`, unique within the class without regard to case |
| `type` | yes | `GAUGE`, `COUNTER`, `DERIVE` or `ABSOLUTE` |
| `unit` | no | Unit of the stored value, for example `bytes`, `percent`, `seconds`, `celsius`, `watts` |
| `min` / `max` | no | Number, or `null` for unknown (`U`), in the stored unit |
| `scale` | no | Positive number the value is multiplied by before it is stored, default 1; `unit` is the stored unit |
| `value_type` | no | `integer`, `float` or `boolean` as the provider documents it |
| `description` | no | Short description |
| `inferred` | no | `true` when `type` comes from a naming rule rather than the provider's documentation |

### Choosing the data source type

* `GAUGE` – a value measured at a point in time, including rates and
  percentages the provider has already computed.
* `COUNTER` – a monotonically increasing total kept by the operating system or
  hardware that may wrap, such as interface octets.
* `DERIVE` with `min` 0 – a monotonically increasing total kept by an
  application that restarts from zero, such as requests served.
* `ABSOLUTE` – a count that the provider resets after every report, such as a
  statsd counter flushed every interval.

RRDtool accepts only whole numbers for `COUNTER` and `DERIVE` data sources.
When a provider sends such a total with decimals (seconds of CPU time, kWh of
energy), give the field a `scale` that turns it into a whole number of a
finer unit, for example 1000 to store kWh as Wh, and set `unit` to that
finer unit. The receiver multiplies by `scale` and then rounds `COUNTER` and
`DERIVE` values to whole numbers.

### Categories

`System`, `CPU`, `Memory`, `Storage`, `Network`, `Processes`, `Sensors`,
`Power`, `Virtualization`, `Containers`, `Web Servers`, `Databases`,
`Messaging`, `Caching`, `Applications`, `Cloud`, `Network Devices`,
`Telemetry`, `IoT`, `StatsD`, `Monitoring`, `Security`, `Other`.
