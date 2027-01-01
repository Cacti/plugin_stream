# Configuring Receivers

How each kind of sender reaches Cacti, and how to set up its Receiver on
**Data Streams > Receivers**. For what Providers and Receivers are, and how
they fit together, see [Providers and Receivers](../README.md#providers-and-receivers).

## Contents

* [Overview](#overview)
  * [HTTPS](#https)
  * [OpenTelemetry](#opentelemetry)
  * [MQTT](#mqtt)
  * [StatsD](#statsd)
  * [AMQP](#amqp)
  * [collectd counters and StoreRates](#collectd-counters-and-storerates)
  * [IoT devices over MQTT](#iot-devices-over-mqtt)
  * [Cisco model-driven telemetry](#cisco-model-driven-telemetry)

## Overview

Data Streams > Receivers lists each receiver with a **Status** pill telling
whether it takes data now: Up (or Standby) for HTTP/HTTPS receivers, and
Running, Not Running or Not Responding for the MQTT, AMQP and UDP service
processes, besides Disabled, Provider Disabled and Blocked.

| Status | Meaning |
|--------|---------|
| Up | An HTTP/HTTPS Receiver that takes its Provider's streams on this Data Collector. It is up while the web server is. |
| Standby | Another enabled HTTP/HTTPS Receiver of the same Provider on the same Data Collector has a lower id, and it takes the streams. |
| Running | The receiver service runs the MQTT, AMQP or UDP process and it reports once a minute. |
| Not Running | The receiver service has not started the process, or it stopped. Check the Cacti log and the service. |
| Not Responding | The process has stopped reporting. |
| Unknown | The Receiver runs on another Data Collector, which keeps its status. |
| Blocked | Its authentication is incomplete, such as an HTTP/HTTPS Receiver without an API Key; the hover text says what is missing. It accepts nothing. |
| Provider Disabled | Its Provider is disabled on Data Streams > Providers. |
| Disabled | The Receiver itself is disabled. |

![Data Streams > Receivers with its Status pills](images/receivers.png)

### HTTPS

HTTP/HTTPS providers post JSON to `https://<cacti>/cacti/plugins/stream/stream.php`.
The plugin recognises the provider from its User-Agent or endpoint and stores the data
with that provider's enabled HTTP/HTTPS Stream Receiver on the Data
Collector that received the request.

Choose how senders authenticate with the receiver's **Authentication
Method**:

* **API Key** (the default) - requests must send the key in an
  `Authorization: Bearer <key>` header.
* **User Name and Password** - requests must send them as HTTP Basic
  credentials (`username`/`password` in Telegraf's `outputs.http`,
  `User`/`Password` in collectd's `write_http`).
* **None** - the receiver accepts data from anyone who can reach Cacti. Use
  it only behind something else that authenticates the senders.

A receiver whose API Key or credentials are not set accepts nothing. The
built-in HTTP/HTTPS receivers are created disabled and without a key; set
one and enable the receiver. A stored key or password is never written into
the edit form: the form shows whether one is **Set**, a blank field keeps
it, and **Clear** removes it. Some Apache configurations do not pass the
Authorization header on to PHP; add `CGIPassAuth On` (or the equivalent
`SetEnvIf Authorization` rule) for the Cacti directory when requests are
rejected even though the key is right.

An HTTP/HTTPS receiver only checks its API Key and password, so Cacti
stores only their SHA-256 hashes; upgrading hashes the ones already stored.
Over MQTT and AMQP the receiver logs in to the broker with them, so those
are stored as entered, and moving a receiver from HTTP/HTTPS to a broker
needs them entered again.

To set a key on the Receiver itself, which works on every version,
generate a random one, for example with `openssl rand -base64 32`. An
HTTP/HTTPS key may use letters, digits and `._~+/=-`. Enter it in the
Receiver's **API Key** field with Authentication Method **API Key**, and
give the same key to the senders.

From plugin 1.2.3, **Data Streams > API Keys** generates HTTP/HTTPS API
Keys, as Cacti has no key store of its own. Add a key, name it and choose its Receivers; saving
shows the key once, with a Copy button and a Telegraf `outputs.http`
example, and keeps only its hash, which it gives to those Receivers. The
list shows each key's prefix (`cacti_stream_<prefix>_…`) to tell keys apart.
**Refresh** replaces a key on all its Receivers at once, so senders using the
old one are refused; **Delete**, or no longer choosing a Receiver, leaves the
Receiver without a key and disabled. Entering or clearing a key on the
Receiver itself replaces the one from API Keys. MQTT and AMQP brokers issue
their own keys, which are entered on the Receiver.

#### Size of a request

`stream.php` checks a sender's API Key or password and its address before it
reads the data. It reads up to 16 MiB of a request from Telegraf, collectd,
a statsd sender or a gNMI Gateway, and less when PHP's `memory_limit` for web
requests is small: a batch takes much more memory than its text, about 2 KB
for each value. It answers HTTP 413 and logs a warning above that.

The largest batches accepted in a test with usual metrics were:

| `memory_limit` | Telegraf or gNMI values, or statsd lines |
| --- | --- |
| 128M | 30,000 |
| 256M | 70,000 |
| 512M | 140,000 |

The senders' defaults stay below the limit from 128M: Telegraf sends 1,000
metrics at a time (`metric_batch_size`), 10,000 values when each metric has
ten, a gNMI Gateway 2,000 metrics (`BATCH_SIZE`) and collectd 4 KiB
(`BufferSize`). At 64M, a gNMI Gateway's default batch is too large as well.
If you see HTTP 413, lower them or raise `memory_limit`. Telegraf otherwise
keeps sending the batch that was refused.

What a batch stores is limited too, whatever `memory_limit` is, with the same
answer:

* 64 MiB of tags for a batch of Telegraf or a gNMI Gateway. Every field is
  stored with the tags of its metric, so a metric with 10 fields counts its
  tags 10 times. Of the tags of one metric 8 KiB are kept; the longest are
  left out first.
* 500,000 values in Stream data sources. Each sample time of a data source
  counts all its items, also those the batch has no value for.

A request also creates only a few new Devices; see
[Which senders a receiver trusts](#which-senders-a-receiver-trusts).

While Cacti's database is away `stream.php` answers
HTTP 503 with `Retry-After`, so senders that keep their data send it again. A
request that ends in a PHP error gets HTTP 500.

A request in another format is refused and logged as well: HTTP 415 for
compressed data and for text that is neither JSON nor statsd lines, and
HTTP 400 for JSON that is not in the sender's format. Leave
`content_encoding` in Telegraf's `outputs.http` at `identity`, its default.
[OpenTelemetry](#opentelemetry) has a smaller limit of its own.

#### Which senders a receiver trusts

A receiver's API Key or broker login covers every Device name a sender
reports, so anyone holding it could report data for any Device, including
existing polled ones, and make Device Automation create Devices. Limit it
with the receiver's:

* **Allowed Devices** - the Device names it accepts, with `*` and `?`
  wildcards, for example `web*.example.com, db01`. Values for other names are
  dropped and logged.
* **Allowed Networks** - the addresses and CIDR networks that may send, for
  example `10.1.0.0/16, 2001:db8::/32`. HTTP/HTTPS requests from elsewhere are
  refused with 403. It applies to HTTP/HTTPS and UDP only, because over MQTT
  and AMQP the sender Cacti sees is the broker.

Both are empty by default, which accepts every name and address. The Stream
setting **Maximum New Devices per Hour** caps how many Devices automation
creates, and **Maximum New Devices per Request** (default 25) how many it
creates from one request or broker message, as each takes a moment and the
sender waits for the answer. The values of the other new senders are stored,
one log line tells how many there were, and their next requests create their
Devices. The same happens to names not yet looked up once DNS took 5 seconds
of a minute. Raise the setting when one agent reports for hundreds of new hosts.

Telegraf:

```toml
[[outputs.http]]
  url = "https://cacti.example.com/cacti/plugins/stream/stream.php"
  data_format = "json"
  [outputs.http.headers]
    Authorization = "Bearer <key>"
```

collectd:

```
<Plugin write_http>
  <Node "cacti">
    URL "https://cacti.example.com/cacti/plugins/stream/stream.php"
    Format "JSON"
    StoreRates false
    Header "Authorization: Bearer <key>"
  </Node>
</Plugin>
```

### OpenTelemetry

Enable the **OpenTelemetry HTTP/HTTPS** Provider and Receiver. Assign the
Receiver an API Key and restrict **Allowed Networks** to your Collectors
and **Allowed Devices** to the hosts they report. The network check uses
the client address. Each resource needs its own `host.name` (at most 64
characters), even when one Collector sends data for many hosts.

Set your exporter's metrics URL to
`https://<cacti>/cacti/plugins/stream/stream.php?provider=otlp`. If your web
server passes path information to PHP, you can also use
`stream.php/v1/metrics`. Send an OTLP/HTTP JSON metrics POST
with `Content-Type: application/json` and `Authorization: Bearer <key>`.
Select JSON encoding explicitly. To compress the request, send one gzip
stream with `Content-Encoding: gzip`. PHP needs zlib for gzip support.
The 512 KiB limit applies before and after decompression. Binary protobuf, gRPC,
logs and traces are unsupported.

Check **Data Streams > All Metrics** for the host and process metrics in
[the OTLP catalogue](../catalogue/otlp.json). A gauge or non-monotonic
cumulative sum becomes GAUGE. A monotonic sum becomes DERIVE for cumulative
values and ABSOLUTE for deltas. For example, `system.cpu.time` uses the
CPU as its index and the CPU state as its field. Stream scales seconds
to milliseconds. The [OpenTelemetry Host template](TEMPLATES.md#opentelemetry-host)
uses gauges and cumulative sums.

Limit each batch to 512 KiB, 4,096 points and 64 accepted hosts. Success
returns `{}`. Check `partialSuccess.rejectedDataPoints` for points that
were skipped, including uncatalogued fields, unsupported aggregations,
disallowed hosts and timestamps outside the Stream sample window. Split
a batch that returns HTTP 413 before sending it again.

Hover over **Up** in **Data Streams > Receivers** to see the time and
outcome of the last authenticated OTLP request. Up means this Receiver
takes requests. A failed request shows its HTTP status. For a decoded
batch, the tooltip gives accepted and rejected point counts by reason.

* **Host** covers missing, invalid or disallowed host names.
* **Unsupported** covers unknown metrics and unsupported aggregations.
* **Invalid** covers bad values, timestamps, fields and dimensions.
* **Filtered** counts points removed by Stream's final policy and time checks.

Only the most recent outcome is kept. Counts describe ingestion, not
the number of graphs or RRD updates.

#### Send host metrics from a Linux Collector

Use [otel-hostmetrics.yaml](../examples/otel-hostmetrics.yaml) with one
OpenTelemetry Collector Contrib instance per host. This example assigns
one name to every measurement. A gateway serving several hosts should
preserve their individual `host.name` attributes instead.

Set these variables in the Collector service environment and in your
shell for the test below. Supply the key through your secret manager.

| Variable | Value |
|----------|-------|
| `CACTI_METRICS_URL` | Full HTTPS metrics URL above, including `?provider=otlp` |
| `CACTI_HOST_NAME` | Host allowed by the Receiver, such as `web-01` |
| `CACTI_STREAM_KEY` | Receiver API Key without the Bearer prefix |

Validate the file with
`otelcol-contrib validate --config=examples/otel-hostmetrics.yaml`.
Start the Collector with the same configuration. The example sends
gauges and cumulative sums every minute. Boost stores every sample,
so a ten-second interval sends six samples per minute per data source.

To check the endpoint separately, use Bash, jq and curl on an allowed
host. Use a test Device since this writes a sample. The request sends
the local one-minute load average with a fresh nanosecond timestamp.

```bash
set -eu
: "${CACTI_METRICS_URL:?}" "${CACTI_HOST_NAME:?}" "${CACTI_STREAM_KEY:?}"
read -r load _ < /proc/loadavg
body=$(jq -cn --arg host "$CACTI_HOST_NAME" --argjson load "$load" \
  --arg ts "$(date +%s)000000000" '{
    resourceMetrics: [{
      resource: {attributes: [{key: "host.name", value: {stringValue: $host}}]},
      scopeMetrics: [{metrics: [{
        name: "system.cpu.load_average.1m",
        gauge: {dataPoints: [{timeUnixNano: $ts, asDouble: $load}]}
      }]}]
    }]
  }')
printf 'Authorization: Bearer %s\n' "$CACTI_STREAM_KEY" |
  curl --fail-with-body --silent --show-error --header @- \
    --header 'Content-Type: application/json' --data-binary "$body" \
    "$CACTI_METRICS_URL"
```

Expect `{}` and a `system.cpu.load_average.1m` value in **All Metrics**.
For HTTP 401 check the key and forwarding of the Authorization header.
For 403 check the Collector's address against Allowed Networks. For 415
check JSON encoding and gzip support. For a partial result check the
Device name, clock and metric names against the catalogue.

### MQTT

MQTT receivers subscribe to `<topic>/#` on their broker. Telegraf publishes
`<topic>/<host>/<measurement>` with `data_format = "json"`; collectd's MQTT
plugin publishes `<topic>/<host>/<plugin>[-<instance>]/<type>[-<instance>]`.

MQTT and AMQP receivers log in to their broker as set by the receiver's
**Authentication Method**; the broker decides who may publish to their topic
or exchange. The built-in MQTT and AMQP receivers are created disabled and
without credentials. Check **Use TLS** to
connect to the broker over TLS, verifying its certificate against the
system's trusted authorities, usually on port 8883 (MQTT) or 5671 (AMQP).
Without TLS the credentials, and any token, cross the network in clear text.
Receivers you add have **Use TLS** checked. The built-in receivers do not, as
they point at a broker on `localhost`; check it when you point one at another
host. Saving a receiver that logs in to a broker on another host without TLS
shows a warning.

#### MQTT broker authentication

The receivers speak MQTT 3.1.1 through php-mqtt/client, which Cacti ships.
MQTT 3.1.1 has only a user name and a password at login, so a
broker that issues tokens or API keys takes them in one of those fields.
MQTT 5 Enhanced Authentication (the `AUTH` packet, used for SCRAM, Kerberos
or OAuth exchanges) is not available, since php-mqtt/client does not support
MQTT 5 in any version.

| Authentication Method | User Name | Sent to the broker |
|---|---|---|
| User Name and Password | required | the User Name and Password (not `guest`/`guest`) |
| API Key | set | the User Name, and the API Key as the password |
| API Key | blank | the API Key as the user name, and no password |
| None | - | no credentials, for brokers that allow anonymous clients |

Common brokers:

| Broker | Setting |
|---|---|
| Mosquitto (password file, dynamic security) | **User Name and Password** |
| Mosquitto with a JWT plugin (Pro Mosquitto, mosquitto-go-auth) | **API Key** with the JWT, and the User Name the plugin expects |
| EMQX, built-in database or LDAP | **User Name and Password** |
| EMQX, JWT authentication | **API Key** with the JWT. EMQX reads the JWT from the password by default (`from = password`): set any User Name. With `from = username`, leave the User Name blank |
| RabbitMQ MQTT plugin, HiveMQ | **User Name and Password** |
| flespi (`mqtt.flespi.io`) | **API Key** with the flespi token, User Name blank |
| A local broker that allows anonymous clients | **None** |

The API Key may be up to 1024 printable characters. A password is limited
to 64 characters, so use **API Key** for long tokens such as JWTs.

Not supported:

* **AWS IoT Core custom authorizers** need port 443 with the TLS ALPN
  extension set to `mqtt`, which the receivers do not send yet.
* **Azure IoT Hub** and **ThingsBoard** take a token at login (a SAS token as
  the password, or the access token as the user name), but their MQTT
  endpoints are device APIs: a device cannot subscribe to the telemetry of
  other devices, so they cannot feed a receiver. Have them forward their
  data to a broker, or to the HTTPS endpoint, instead.

### StatsD

The plugin is its own statsd server. Senders send raw events
(`name:value|type[|@rate][|#tag:value,...]`, types `c`, `g`, `ms`, `h`, `d`
and `s`), and the plugin aggregates them per sender like the etsy statsd
daemon. Every flush interval it stores the statistics named in
`catalogue/statsd.json`:

* counters: count and rate;
* gauges: the value, with `+n` and `-n` adjusting it;
* timers, histograms and distributions: count, count_ps, lower, upper,
  mean, median, std, sum, sum_squares, and the 90th percentile statistics
  (distributions also get the 95th and 99th);
* sets: the number of unique values.

Each metric is stored under its generic class (`statsd_counter` and so on,
indexed by the metric name), which the StatsD Application Device Template's
data queries graph. Metrics of a catalogued emitter, such as
`envoy.cluster.<cluster>.upstream_cx_total`, are stored under the emitter's
class as well.

Idle counters, timers and sets are sent as 0, and idle gauges repeat their
value, for an hour. Then the metric is forgotten.

A sender is its `host` (or `hostname`) tag when it sends one. Otherwise it
is the address the data came from, or for MQTT, the host in the topic.

* **UDP** - the native statsd transport. Enable the **StatsD UDP** receiver
  and set the address and port to listen on (127.0.0.1 and 8125 by
  default). UDP cannot authenticate its senders, so anyone who can reach the
  address can send metrics; listen on a wider address only on a trusted
  network. The Stream
  receiver service runs it and flushes every **Flush Interval**, 1 minute by
  default to match the Stream Device Templates.
* **HTTPS** - post the lines to `stream.php`, as `text/plain`. They are
  recognised by their format, or by `?provider=statsd`, and the receiver's
  Authentication Method works as for the other providers. Requests are stateless, so the
  aggregation is kept in the database and the Stream poller flushes it every
  polling cycle.
* **MQTT** - the **StatsD MQTT** receiver subscribes to `<topic>/#`. Publish
  the lines to `<topic>/<host>`.

```
echo "checkout.orders:1|c|#host:app01" | nc -u -w0 cacti.example.com 8125
curl -H 'Authorization: Bearer <key>' --data-binary 'checkout.latency:42|ms' https://cacti.example.com/cacti/plugins/stream/stream.php
```

Telegraf's statsd input aggregates on its own and sends Telegraf metrics; it
uses the Telegraf StatsD Application template instead.

### AMQP

AMQP receivers (**Telegraf AMQP**, **Collectd AMQP** and **StatsD AMQP**) need
the php-amqplib library described under
[Requirements](../README.md#requirements). A receiver's **Topic**
is the exchange. The receiver declares the exchange as a durable topic
exchange if it does not exist, and binds a durable queue,
`cacti.stream.<poller>.<receiver>`, to it with `#`. The queue keeps messages
for up to 10 minutes while the receiver restarts. Each message is
acknowledged once it is processed.

Telegraf:

```toml
[[outputs.amqp]]
  brokers = ["amqp://cacti.example.com:5672/"]
  exchange = "telegraf"
  exchange_type = "topic"
  routing_tag = "host"
  data_format = "json"
```

collectd:

```
<Plugin amqp>
  <Publish "cacti">
    Host "cacti.example.com"
    Exchange "collectd"
    ExchangeType "topic"
    Format "JSON"
    StoreRates false
  </Publish>
</Plugin>
```

statsd lines can be published to the `statsd` exchange. The routing key names
the sender, unless a line carries a `host` tag.

### collectd counters and StoreRates

collectd's StoreRates option turns counters into per second rates before they
are sent, but collectd still labels them `counter` or `derive`. Check
**collectd Sends Rates** on a collectd receiver whose senders use
`StoreRates true`, so those values are stored as gauges; leave it clear for
raw counters, which Cacti then stores as COUNTER, DERIVE or ABSOLUTE data
sources. collectd's default is `StoreRates false` for write_http and AMQP and
`StoreRates true` for MQTT, which is how the built-in receivers are set up.
The MQTT plugin sends no data source types at all, so they come from the
collectd types in `catalogue/collectd.json`.

### IoT devices over MQTT

The plugin reads Tasmota, Shelly, Zigbee2MQTT, ESPHome and Sparkplug B
directly from their MQTT broker; no Telegraf or bridge is needed. Each
physical device becomes its own Cacti Device, named after its MQTT topic,
friendly name, node or edge node, and gets its provider's Device Template.
Their receivers are installed disabled: enable the provider under **Data
Streams > Providers** and the receiver under **Data Streams > Receivers**,
and set the broker. A broker without authentication needs an empty username.

A receiver's **Topic** can list several subscriptions separated by commas. A
topic without MQTT wildcards subscribes to everything below it.

| Provider | Default topic | Device | Notes |
|----------|---------------|--------|-------|
| Tasmota | `tele` | the Tasmota topic, from `tele/<topic>/SENSOR` and `STATE` | Each sensor object is its own instance (`BME280`, `DS18B20-1`). Multi channel energy monitors report the sum of their channels' power, current and energy, and the first channel's voltage and power factor. |
| Shelly | `shellies, +/status/+, +/events/rpc` | the MQTT prefix: the device id by default, or `shellies/<id>` on Gen1 | Gen2 and later need **Generic status update over MQTT** enabled; `NotifyStatus` partial updates are read too. A Gen2 device with a prefix such as `shellies/kitchen` is found under `shellies`. |
| Zigbee2MQTT | `zigbee2mqtt` | the friendly name | The bridge topics and `availability`, `set` and `get` are left out. Booleans and ON/OFF are stored as 1 and 0. |
| ESPHome | `homeassistant, esphome` | the last level of the topic prefix, the node name by default | Set `topic_prefix: esphome/<node>` so one subscription finds every node, and keep `discovery` on: its configs give each sensor its unit and state class, so list the discovery topic first. `total_increasing` sensors are stored as rates; totals in kWh, Wh, m³ and L are stored a thousand times larger, in Wh, mWh, L and mL, as RRDtool counts only whole numbers. |
| Sparkplug B | `spBv1.0` | the edge node, or `<edge node>/<device>` | Birth messages name the metrics behind the aliases that data messages use, and give their datatype and engineering unit, which data messages leave out. Data that arrives before its birth, such as after the receiver restarts, is noted in the log and waits for the next birth; send **Node Control/Rebirth** to the edge node, or restart it, to resume at once. Numeric and boolean metrics are stored as gauges, as Sparkplug does not mark totals. |

Tasmota, Shelly, Zigbee2MQTT and ESPHome send no time zone with their data,
so values are stored at the time they arrive; Sparkplug B's UTC timestamps
are used as sent.

### Cisco model-driven telemetry

Routers and switches stream to Telegraf's `cisco_telemetry_mdt` input (gRPC
dial-out or TCP), and Telegraf sends the decoded metrics on to a Telegraf
receiver over HTTPS, MQTT or AMQP, as for any other Telegraf metrics:

```toml
[[inputs.cisco_telemetry_mdt]]
  transport = "grpc"
  service_address = ":57000"

[[outputs.http]]
  url = "https://cacti.example.com/cacti/plugins/stream/stream.php"
  data_format = "json"
```

Each router or switch becomes its own Cacti Device, named after the `source`
tag the input sets, the hostname the device sends. Telegraf's own `host` tag,
the Telegraf box, is not used for telemetry, so one Telegraf can decode for
any number of devices. The measurement is the YANG encoding path, which can
be up to about 120 characters; the class, instance and field columns of the
Stream tables are 191 characters wide for it and for long leaf names such as
`class_stats/general_stats/pre_policy_matched_packets`. Aliases set with the
input's `aliases` option are recognized through the `path` tag, which keeps
the full encoding path.

The templates cover these subscriptions, which are the ones Cisco's
configuration guides use as examples:

| Platform | Encoding paths |
|----------|----------------|
| IOS XE | `Cisco-IOS-XE-interfaces-oper:interfaces/interface` and `.../interface/statistics`, `Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization`, `Cisco-IOS-XE-memory-oper:memory-statistics/memory-statistic`, `Cisco-IOS-XE-environment-oper:environment-sensors/environment-sensor`, `Cisco-IOS-XE-transceiver-oper:transceiver-oper-data/transceiver`, `Cisco-IOS-XE-bgp-oper:bgp-state-data/neighbors/neighbor`, `Cisco-IOS-XE-poe-oper:poe-oper-data/poe-port-detail` |
| IOS XR | `Cisco-IOS-XR-infra-statsd-oper:infra-statistics/interfaces/interface/latest/generic-counters` (or the cumulative `.../interface/generic-counters`), `.../latest/data-rate`, `Cisco-IOS-XR-wdsysmon-fd-oper:system-monitoring/cpu-utilization`, `Cisco-IOS-XR-nto-misc-oper:memory-summary/nodes/node/summary`, `Cisco-IOS-XR-ipv4-bgp-oper:bgp/instances/instance/instance-active/default-vrf/neighbors/neighbor`, `Cisco-IOS-XR-controller-optics-oper:optics-oper/optics-ports/optics-port/optics-info`, `Cisco-IOS-XR-envmon-oper:environmental-monitoring/rack/nodes/node/sensor-types/sensor-type/sensor-names/sensor-name` |
| NX-OS | DME paths `sys/intf`, `sys/procsys`, `sys/ch`, `sys/bgp`, and the NX-API path `show system resources` |

IOS XR reports optical power and temperature in hundredths, which the graphs
divide back. NX-OS DME instances are their `dn`, so interface input and output
counters (`.../dbgIfIn` and `.../dbgIfOut`) are separate instances.

A router or switch that is already a polled Cacti Device keeps its Device:
its telemetry attaches to it, as
[Devices that are also polled](DEVICES.md#devices-that-are-also-polled) describes.
