# Data Streams

The Cacti Data Streams Plugin is a Cacti plugin that has been designed to implemented
streaming protocols via a web server, mqtt, amqp, telemetry, etc.

## Features

* Seamless integration with Cacti 1.2.32 and above
* Telegraf and collectd over HTTPS, MQTT and AMQP, and statsd (with its own aggregation, like the statsd daemon) over UDP, HTTPS, MQTT and AMQP
* Tasmota, Shelly (Gen1 and Gen2+), Zigbee2MQTT, ESPHome and Sparkplug B devices over MQTT, each physical device a Cacti Device
* Cisco IOS XE, IOS XR and NX-OS model-driven telemetry through Telegraf's `cisco_telemetry_mdt` input, each router or switch a Cacti Device
* Leverages Cacti Graph and Data Templating engines
* Discovers Devices from Stream data, creates Cacti Devices for them, and creates the graphs of the data each Device actually sends
* Marks Stream Devices up or down by how long ago their data last arrived
* Device Rules set the Device Template, Site, Location, External ID and Description of new Devices from their hostname, address and tags, or ignore senders
* Maintains the state of built-in receivers eventually third party Stream Receivers.
* Will eventually support the ability to incorporate additional Stream Receivers as they come on board, for example graphite, telemetry.
* Ships a catalogue of the data source names, types and units that popular providers publish (see `catalogue/README.md`)

## Requirements

* Cacti 1.2.32 or later, with Boost enabled. Stream data is written straight to
  Boost, and Stream data sources have no poller items.
* For HTTPS receivers, nothing else: providers post to `plugins/stream/stream.php`
  through Cacti's web server.
* For MQTT receivers, the `php-mqtt/client` library. Cacti 1.2.32 and later
  include it in Cacti's own Composer dependencies (`include/vendor`), so
  nothing needs to be installed.
* For AMQP receivers, the `php-amqplib/php-amqplib` library, which Cacti does not
  include. Add it to Cacti's Composer dependencies from the Cacti base
  directory:

  ```shell
  composer require php-amqplib/php-amqplib
  ```

  Cacti 1.2.x keeps its Composer libraries in `include/vendor`, which a Cacti
  upgrade replaces, so run the command again after upgrading Cacti. AMQP
  receivers stay stopped while the library is missing.

The plugin has no Composer dependencies of its own: it does not ship a
`composer.json` or a `vendor/` directory, and it uses only the libraries that
Cacti's autoloader provides. Installing a second copy of a library inside the
plugin would conflict with the copy Cacti loads.

## Device Templates

`templates/` holds one file per Device Template, as Cacti's **Export
Templates** writes them: `cacti_host_template_<name>.xml`, each with its
Graph Templates, Data Templates, Stream Data Queries, the Stream data input
methods and everything else it needs, in Cacti 1.2.32 format. Import the
ones you want from **Import/Export > Import Templates**, or all of them with

```shell
for file in plugins/stream/templates/cacti_host_template_*.xml; do
  php cli/import_template.php --profile-id=N --filename=$file
done
```

Objects that several Device Templates share, such as the application data
queries, are in each of their files and import as the same object.

Cacti gives imported Data Templates the Data Source Profile chosen at import
time, not the one in the file. Choose **1 Minute Collection** (`--profile-id`
is its id, 3 on a stock install), which the templates are built for; the
system default is usually 5 minutes. Stream data sources take every value a
sender reports, so senders that report more often than the profile step,
such as Telegraf's default 10 seconds, are averaged into each step.

| Device Template | Device Class | Graphs |
|-----------------|--------------|--------|
| Telegraf Linux Host | Linux Related | Memory, Swap, Load Average, Logged in Users, Processes, Context Switches and Interrupts, Process Forks, TCP Connections; per CPU, mount point, disk and interface: CPU Utilization, Disk Space, Disk Inodes, Disk Throughput, Disk Operations, Disk Utilization, Interface Traffic, Packets, Errors and Drops |
| Telegraf Windows Host | Windows Related | Memory, Paging Activity, Context Switches and System Calls, Processor Queue Length; per processor, volume, disk, adapter and paging file: CPU Utilization, Volume Free Space, Volume Busy Time, Disk Throughput, Disk Operations, Disk Queue Length, Interface Traffic, Packets, Errors and Discards, Paging File Usage |
| Telegraf MariaDB/MySQL Server | Database Related | Everything Telegraf Linux Host has; per server: MySQL Connections, Connection Attempts, Thread Cache, Select Types, Sorts, Temporary Objects, Table Locks, Read, Write and Transaction Handlers, Transactions, Other Write Commands, Prepared Statements, Open Files and Tables, File and Table Openings, Table Open Cache, InnoDB Buffer Pool Data, Page Activity, Read Ahead and Free Page Waits, Data Throughput, Data Operations, Redo Log Written, Redo Log Operations, Pending I/O, History List Length, Deadlocks and Lock Timeouts, Row Lock Waits, Row Lock Time, MyISAM Key Cache; when reported: InnoDB Row Operations and Checkpoint Age (MySQL), InnoDB Checkpoint Age, Memory Used and Aria Page Cache (MariaDB), Replication Lag, Galera Cluster Size, Queues and Flow Control |
| collectd Linux Host | Linux Related | Load Average, Memory, Swap, Swap I/O, Processes, Process Forks, Logged in Users, Available Entropy, Context Switches; per CPU, filesystem, disk and interface: CPU Usage, Filesystem Usage, Disk Throughput, Disk Operations, Disk Utilization, Interface Traffic, Packets, Errors and Drops |
| StatsD Application | Application Related | per metric: Counter, Gauge, Timer Latency, Timer Rate, Set Size |
| Telegraf StatsD Application | Application Related | per metric: Counter, Gauge, Timing Latency, Timing Rate, Set Size |
| Tasmota Device | Power Related | Wi-Fi Signal, Wi-Fi Link Quality, Free Heap, Main Loop Load; when reported: Power, Voltage, Current, Power Factor, Energy Use, Energy Today, Pulse Counters; per sensor: Temperature, Humidity, Air Pressure, Carbon Dioxide, Equivalent CO2, Total VOC, Particulate Matter, Illuminance |
| Shelly Gen2+ Device | Power Related | Free Memory, Wi-Fi Signal; per switch, cover, meter or light: Power, Voltage, Current, Energy Use, Device Temperature, Cover Position, Brightness, Three Phase Power, Voltage, Current and Energy Use; per sensor: Temperature, Humidity, Illuminance, Battery |
| Shelly Gen1 Device | Power Related | per relay, meter, roller or light: Power, Voltage, Current, Energy Use, Roller Position; when reported: Temperature, Humidity, Battery, Illuminance, Device Temperature |
| Zigbee2MQTT Device | Facilities Related | when reported: Link Quality, Battery, Temperature, Humidity, Air Pressure, Illuminance, Carbon Dioxide, Volatile Organic Compounds, Particulate Matter, Power, Current, Energy Use, Occupancy, Contact, Thermostat, Heating Demand |
| ESPHome Node | Facilities Related | per sensor, total, binary sensor and switch, labelled with its unit |
| Sparkplug B Device | Generic Device | per edge node or device metric, labelled with its engineering unit |
| Cisco IOS XE Telemetry Device | Network Switch | CPU Utilization; per interface: Interface Traffic, Packets, Errors and Drops; per memory pool, sensor, transceiver, BGP neighbor and PoE port: Memory Pool, Environment Sensor, Optical Power, Transceiver Temperature, BGP Prefixes, BGP Messages, PoE Power |
| Cisco IOS XR Telemetry Router | Network Router | per interface: Interface Traffic, Packets, Errors and Drops, Interface Data Rate; per node: CPU Utilization, Memory; per BGP neighbor, optics port and sensor: BGP Prefixes, BGP Messages, Optical Power, Optics Temperature, Environment Sensor |
| Cisco NX-OS Telemetry Switch | Network Switch | CPU Utilization, Memory, Load Average; per interface direction: Interface Traffic, Packets; per sensor, fan, power supply and BGP peer: Temperature, Fan Speed, Power Supply, BGP Prefixes, BGP Messages |

Both Telegraf host templates and the Telegraf MariaDB/MySQL Server template
also carry application data queries. A query
whose application does not report on the host finds nothing and creates no
graphs, so the graphs appear on the hosts that run the application:

| Telegraf input | Indexed by | Graphs |
|----------------|------------|--------|
| nginx | server | Nginx Requests, Nginx Connections |
| mysql | server | MySQL Commands, Threads, Traffic, InnoDB Buffer Pool, InnoDB Buffer Pool Reads, Slow Queries and Aborted Connects |
| redis | server, and database for the keyspace | Redis Clients, Memory, Operations, Keyspace Hits and Misses, Evictions and Expirations, Traffic, Keys |
| docker | container name | Container CPU, Memory, Traffic, Packets, Disk Throughput, Disk Operations |

Docker sends a row per CPU, network and block device as well as a total; the
catalogue's `filter` keeps only the `cpu-total` and `total` rows, which the
graphs use. The Windows template expects `inputs.win_perf_counters` with the
objects and counters of Telegraf's sample configuration (Processor as
`win_cpu`, LogicalDisk as `win_disk`, PhysicalDisk as `win_diskio`, Network
Interface as `win_net`, System as `win_system`, Memory as `win_mem` and Paging
File as `win_swap`), with formatted values.

### MariaDB and MySQL servers

The Telegraf MariaDB/MySQL Server template adds about forty graphs to those
of the mysql application query, chosen from what dashboards such as Percona
PMM's MySQL Instance Summary and InnoDB Details show. Configure Telegraf's
mysql input on the database server with `metric_version = 2` (version 1 names
the command counters `commands_*`, which the templates do not read) and
`gather_innodb_metrics = true`, and give its account the PROCESS privilege,
without which INNODB_METRICS, and with it the History List Length, Deadlocks
and Row Lock graphs, stays empty:

```sql
CREATE USER 'telegraf'@'localhost' IDENTIFIED BY '...';
GRANT PROCESS, REPLICATION CLIENT ON *.* TO 'telegraf'@'localhost';
-- MariaDB 10.5 and later, for the replica status
GRANT SLAVE MONITOR ON *.* TO 'telegraf'@'localhost';
```

```toml
[[inputs.mysql]]
  servers = ["telegraf:...@tcp(127.0.0.1:3306)/?tls=false"]
  metric_version = 2
  gather_innodb_metrics = true
  ## MariaDB only
  mariadb_dialect = true
  ## On replicas, for the Replication Lag graph: SHOW REPLICA STATUS on
  ## MySQL 8.0.22 and later (8.4 removed SHOW SLAVE STATUS), SHOW ALL
  ## REPLICAS STATUS on MariaDB 10.5 and later
  # gather_replica_status = true
  ## Older MySQL and MariaDB: SHOW SLAVE STATUS instead
  # gather_slave_status = true
```

* MariaDB and MySQL report different status variables, and a graph is only
  made once one of its values arrives, so each server gets the graphs of its
  flavor: InnoDB Checkpoint Age, Memory Used and Aria Page Cache on MariaDB,
  InnoDB Row Operations on MySQL. MySQL's InnoDB Checkpoint Age reads the
  `log_lsn_checkpoint_age` and `log_max_modified_age_async` INNODB_METRICS
  counters; enable them with `innodb_monitor_enable` if the server does not.
* Replication Lag appears on replicas that Telegraf reads the replica status
  of: `slave_seconds_behind_source` from MySQL's SHOW REPLICA STATUS, or
  `slave_seconds_behind_master` from MariaDB and SHOW SLAVE STATUS. The
  Galera graphs appear on servers whose wsrep provider is loaded.
  Telegraf sends `Slave_IO_Running` and `Slave_SQL_Running` as text, which
  cannot be graphed.
* There are no Query Cache or Insert (Change) Buffer graphs: MySQL 8.0
  removed the query cache and MariaDB disables it by default, MariaDB 11.0
  removed the change buffer and MySQL 8.4 disables it by default.

When **Enable Device Automation** creates a Device, it gets the template of
its provider: collectd Linux Host for collectd, Telegraf StatsD Application
when the first Telegraf metric carries a statsd `metric_type` tag, and
Telegraf Windows Host when the first batch includes a Windows `win_*`
measurement, a Cisco telemetry template when the batch includes a Cisco
encoding path (`Cisco-IOS-XE-...` for IOS XE, `Cisco-IOS-XR-...` for IOS XR,
other catalogued paths for NX-OS), Telegraf MariaDB/MySQL Server when the
first batch includes the `mysql` input, and Telegraf Linux Host for other Telegraf metrics. IoT
providers get their own template, Shelly by the generation of its topics.
The template gives the Device its data queries and Graph Templates; its
graphs follow the data, as described next.

### Graphs follow the data

A Stream Device gets a graph because the data the graph shows has arrived,
not because its Device Template lists the Graph Template. Cacti's own
automation, which creates every Graph Template's graph as soon as a Device
gets its template, is not used for Stream Devices: the plugin creates the
Device without a template and sets the template itself, so a Telegraf Linux
Host that only reports nginx gets no memory or CPU graphs.

Every polling cycle, the Stream poller on the main server looks at the
Devices whose metrics are new since it last looked
(`stream_metrics_last.graphed = 0`) and creates:

* a **Stream Data graph** when, for every Data Template the Graph Template
  uses, a field that one of its data sources stores has arrived. The Data
  Template's `provider` and `class` input fields and its data source names
  decide which fields those are;
* the graphs of a **Stream Data Query** whose provider the Device sends, for
  each index the query finds, on the same rule per index. The query is added
  to the Device if its template did not list it.

Whether a field belongs to a data source is decided exactly as Boost decides
where to write it, so a graph is only made where values will be stored, from
any provider whose Stream Data Templates or Data Queries match the data.

Only Graph Templates **associated** with the provider on **Data Streams >
Templates** get graphs, so a template still being built does not spray
half-finished graphs over every Device sending its data:

* The page lists each provider with the Graph Templates that can show its
  data: those of Stream Data templates whose `provider` input names it, and
  those of the Stream Data Queries reading it. **Associate** and
  **Disassociate** act on the selected rows, and the Stream poller looks at
  every Device again on its next cycle. Disassociating keeps the graphs that
  exist; it only stops new ones.
* **Shipped** templates, the Graph Templates of the plugin's own Device
  Templates, are associated when they are imported. They are recognized by
  the hashes in `templates/*.xml`, so a template built locally, or imported
  from elsewhere, starts **Not Associated**. A shipped template that was
  disassociated stays that way, even when it is imported again. Editing a
  shipped template does not disassociate it; do that by hand while you work
  on it.
* Associations are per provider (Telegraf, collectd, StatsD, Tasmota, ...),
  whatever transport the data came in on.

**Data Streams > Device Metrics** shows what the received data is used for,
one row per sender, metric and instance. Its **Template** filter and column
put every metric in one of these states, which the Stream poller records
each time it looks at the Device:

| Template | Meaning |
|----------|---------|
| Graphed | An associated Graph Template stores the metric. |
| Template Not Associated | A Graph Template would store it, but is not associated yet. |
| No Graph Template | No Graph Template stores it: data that a new template could graph. |
| Ignored Data Source | Ignored on Data Streams > All Metrics, so it is not counted as missing a template. |
| No Device | The sender has no Device. |
| Not Checked Yet | The Stream poller has not looked at the Device since the metric arrived. |

![Data Streams > Device Metrics, showing Graphed and No Graph Template states](docs/images/device-metrics.png)

**Data Streams > All Metrics** lists each metric once, by provider, class and
field, whichever Devices send it, with how many Devices and instances report
it. It opens on the metrics with **No Graph Template**. Select metrics you
do not want graphed and choose **Ignore**: they become an Ignored Data
Source for every Device of that provider, now and later, until you choose
**Stop Ignoring**. Ignoring changes only how the metric is listed; an
associated Graph Template that stores it still graphs it, and it is then
shown as Graphed. The Devices count links to the metric on Device Metrics.

![Data Streams > All Metrics, listing the metrics no Graph Template uses](docs/images/all-metrics.png)

![Ignoring two metrics from Data Streams > All Metrics](docs/images/all-metrics-ignore.png)

Data Streams > Devices shows, next to each sender's metric count, how many
no Graph Template uses and how many are ignored, each linked to that list
on Device Metrics.

![Data Streams > Devices, with each sender's metric count and how many no Graph Template uses](docs/images/devices.png)

* **Timing.** A Device's graphs appear within a polling cycle of its data.
  Values that arrive before their data source exists are not stored, so
  each graph starts with the next sample after it is created.
* **Deleted graphs stay deleted.** A graph created this way is recorded in
  `stream_graphs`; deleting it does not make it come back. Create it again
  on the Create Graphs page, which lists the Device's data queries and Graph
  Templates as usual.
* **New templates.** Importing or removing Graph Templates, Data Templates or
  data query graphs makes the Stream poller look at every Device again, so
  data that arrived before its template gets its graphs.
* **Polled Devices.** The same rule applies to Devices that senders are
  attached to, except that interface graphs repeating the Device's SNMP ones
  are left out; see [Devices that are also polled](#devices-that-are-also-polled).
* **Rate.** At most 200 Devices are looked at per polling cycle; the rest
  wait for the next cycle.
* **Off.** Uncheck **Create Graphs from Stream Data** under Settings > Stream
  to create the graphs by hand instead.
* **Graph Rules.** Cacti's Graph Rules still run when a data query is re-run,
  as for any Device. The stock rules only cover SNMP interfaces; a rule made
  for a Stream Data Query creates graphs for every index it matches.

Graph Templates carry a class (cpu, mem, net, disk, diskio, ...) that Cacti
1.3 and later store; Cacti 1.2.x ignores it.

### Stream Data Queries

Telegraf and collectd send a complete table every interval: one metric per
CPU, mount point, disk and interface, tagged with the instance. Those classes
use Stream Data Queries. A `<stream>` block in each data query file names the
provider and the class whose instances are the indexes, or for Telegraf's
statsd metrics, the `metric_type` tag that selects them; the plugin answers
the queries from the data it received.

IoT devices differ from one to the next even within a provider, so all their
optional readings are Stream Data Queries too, and a Device only gets the
graphs of what it reports. The `<stream>` block can also index:

* class names matching a `<class_match>` regular expression, such as
  Tasmota's sensors (`BME280`, `DS18B20-1`, `SHT3X-0x44`);
* the field names of a class (`<index_source>field</index_source>`), for
  ESPHome sensors and Sparkplug B metrics, which their users name, with an
  input field `tag:unit` that labels each graph with its unit;
* only instances that report a `<requires>` field, so a Zigbee2MQTT sensor
  without a battery gets no Battery graph.  Alternatives are separated by
  `|`: NX-OS reports a BGP peer's message counters and its prefix counts on
  different objects, so its query requires `msgRcvd|acceptedPaths`.

Interface queries carry `<overlaps>snmp_interface</overlaps>`: on a Device
that is also polled and already has an SNMP interface query, graph creation
leaves their graphs out (see [Devices that are also polled](#devices-that-are-also-polled)).

The data query files are drafted in the plugin's `resource/stream_queries`
directory. They belong in Cacti's own `resource/stream_queries` directory,
where the Device Templates look for them, and will move there, likely as
Device Packages. Until then, installing the plugin copies them there when the
web server can write to that directory; otherwise copy them yourself:

```shell
mkdir -p <cacti>/resource/stream_queries
cp <cacti>/plugins/stream/resource/stream_queries/*.xml <cacti>/resource/stream_queries/
```

Stream Devices are not polled, so Cacti's re-index methods do not apply: the
plugin sets them to None and re-runs a Device's Stream Data Queries from its
poller whenever the instances it streams change. An instance that stops
reporting keeps its index until its latest values are purged, after **Keep
Latest Metric Values** (a day by default); after that its graphs and data
sources become orphans, which Cacti lists as usual.

Both the template file and the data query files are generated by
`contrib/templates/build_templates.sh`, which imports them into a scratch
Cacti 1.2.32 and exports them with Cacti's own export code; object hashes are
derived from stable names, so a rebuilt file imports over an older one.

## Installation

To install the stream plugin, simply copy the plugin_stream directory to Cacti's plugins directory and rename it to simply 'stream'. Once you have done this,go to Cacti's Plugin Management page, and Install and Enable the plugin.

Installing also prepares Cacti for the plugin:

* It copies the Stream Data Query files into Cacti's `resource/stream_queries`
  directory, when the web server can write there. Otherwise a message says
  so, and you copy them as [above](#stream-data-queries).
* It imports every Device Template in `templates/` in the background, with
  the 1 Minute Collection Data Source Profile when there is one, and says so
  when the Install button returns. The Cacti log has a `STREAM IMPORT` line
  when it ends. Run `php plugins/stream/stream_import_templates.php` to
  import them again, for example after an upgrade.
* It adds a **Default Device Rule**: new Devices take their Site and Location
  from the sender's `site` and `location` tags, and a sender attaches to an
  existing Device whose hostname, description or SNMP System Name it shares.
* **Enable Device Automation** is on, so senders become Devices as soon as a
  Receiver takes their data.

The plugin refuses to install or enable on a Cacti without Stream Device
support, and says what that Cacti lacks.

Uninstalling removes the plugin's tables, settings and, when no data source
uses them, its two data input methods. Devices, graphs, data sources and the
templates they use are kept, as they hold the data received so far.

## Configuring providers

Data Streams > Receivers lists each receiver with a **Status** pill telling
whether it takes data now: Up (or Standby) for HTTP/HTTPS receivers, and
Running, Not Running or Not Responding for the MQTT, AMQP and UDP service
processes, besides Disabled, Provider Disabled and Blocked.

![Data Streams > Receivers with its Status pills](docs/images/receivers.png)

### HTTPS

HTTP/HTTPS providers post JSON to `https://<cacti>/cacti/plugins/stream/stream.php`.
The plugin recognises the provider from its User-Agent and stores the data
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

**Data Streams > API Keys** generates HTTP/HTTPS API Keys, as Cacti has no
key store of its own. Add a key, name it and choose its Receivers; saving
shows the key once, with a Copy button and a Telegraf `outputs.http`
example, and keeps only its hash, which it gives to those Receivers. The
list shows each key's prefix (`cacti_stream_<prefix>_…`) to tell keys apart.
**Refresh** replaces a key on all its Receivers at once, so senders using the
old one are refused; **Delete**, or no longer choosing a Receiver, leaves the
Receiver without a key and disabled. Entering or clearing a key on the
Receiver itself replaces the one from API Keys. MQTT and AMQP brokers issue
their own keys, which are entered on the Receiver.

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
creates.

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
New receivers have **Use TLS** checked, and saving a receiver that logs in to
a broker on another host without TLS shows a warning.

#### MQTT broker authentication

The receivers speak MQTT 3.1.1 through php-mqtt/client, which Cacti ships
(v2.3.2). MQTT 3.1.1 has only a user name and a password at login, so a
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
the php-amqplib library described under Requirements. A receiver's **Topic**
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
its telemetry attaches to it, as the next section describes.

## Devices that are also polled

A router or switch is often polled over SNMP and streams telemetry too, as
Cisco's telemetry guides deploy it. Its telemetry then belongs on the polled
Device, not on a Stream Device of its own. Such a sender **attaches** to the
existing Device, and the Device gets the telemetry graphs next to its SNMP
graphs.

### What stays the same

* **Polling.** The Device keeps its Device Template, availability method
  and Data Collector. Cacti's poller, spine or cmd.php, keeps polling its
  SNMP data exactly as before. Neither needs any change: the telemetry data
  sources use the Stream data input methods, which never get poller items,
  so the poller never sees them.
* **Status.** The poller alone decides whether the Device is up. The plugin
  never changes the status of a polled Device, even when its telemetry
  stops.
* **Data Collector.** An administrator chooses it, as for any polled
  Device. Unlike a Stream Device, an attached Device is never moved or
  locked by the plugin.
* **Storage.** The receivers write telemetry values to Boost
  (`poller_output_boost`) and hand them to thold, as for a Stream Device.

### How a sender finds its Device

For every batch, a sender is matched to a Device in this order:

1. **Its link.** A sender attached before, by name, by a rule or by hand,
   uses the Device in its link (`stream_host_links`).
2. **Its hostname.** A Device whose hostname is the sender's name or its
   resolved address. A Stream Device is preferred over a polled one. Polled
   Devices are skipped when **Attach to Existing Devices** is Never, when
   Device Automation is off, or when the sender was detached by hand.
3. **A Device Rule.** With Device Automation on, the first matching rule
   applies. A rule that ignores the sender ends the search. A rule with
   **Attach To Existing Device** looks for a polled Device by the column it
   names (Hostname, Description, SNMP System Name, or any of them) and the
   name it gives, which can use substitutions such as `|host:1|.example.com`.
4. **The setting.** With **Attach to Existing Devices** set to By Hostname,
   Address, Description or SNMP System Name, a polled Device
   whose description is the sender's name, or whose hostname or SNMP system
   name is the sender's name or starts with it followed by a dot, so
   `asr9k-pe1` finds `asr9k-pe1.example.com`. Like steps 2 and 3, this step
   only runs while Device Automation is on, so no sender changes an existing
   Device unless an administrator turned automation on.
5. **A new Stream Device**, when Device Automation is on and nothing
   matched.

| Attach to Existing Devices | Polled Devices a new sender finds |
|----------------------------|-----------------------------------|
| Never, Only Stream Devices (default) | none; senders only find Stream Devices |
| By Hostname or Address | hostname is the sender's name or address (step 2) |
| By Hostname, Address, Description or SNMP System Name | as above, plus description, SNMP system name and fully qualified names (step 4) |

Only the main Cacti server attaches senders. A sender that reaches only a
Data Collector that cannot reach the main server is attached once it can.

### When several Devices match

When steps 3 or 4 find more than one Device, and exactly one of them has the
sender's own address as its hostname, the sender attaches to that one: a
host polled by its address that also runs Telegraf is the sender, while a
copy of it named by hostname is not. Otherwise the plugin does not guess:
the sender attaches to none and its data is not stored. It is shown as **Several
Devices Match**, listing the Device IDs, under **Needs Attention** on Data
Streams > Devices, logged, and emailed to the Escalation Email addresses
once a day. Link it by hand, or make the names unique; it is looked at again
with every batch, so renaming a Device resolves it.

### What the Device gets

With the sender's first data, the Device gets the data queries and Graph
Templates of the Device Template a new Stream Device of that sender would
get from its provider, such as Cisco IOS XR Telemetry Router. A Device
Rule's Device Template is not used for this. The Device's own Device
Template does not change.

* The data queries are added with the re-index method None; the Stream
  poller re-runs them when the instances the sender reports change.
* As for a Stream Device, the graphs follow the data: the Stream poller
  creates each graph once its data arrives (see
  [Graphs follow the data](#graphs-follow-the-data)). Adding the Device
  Template creates no graphs by itself.
* Interface queries carry `<overlaps>snmp_interface</overlaps>`. On a Device
  that already has an SNMP interface data query, their graphs are left out,
  as they would repeat the SNMP ones; the data queries are still added, so
  those graphs can be created by hand. Check **Create Duplicate Interface
  Graphs** to have them created too.
* On a remote Data Collector, the Device is copied to the collector again.
* This happens once per Device Template. Linking the sender to another
  Device gives that Device the data queries too.

### Linking and detaching by hand

On **Data Streams > Devices**, the link icon of a sender links it to a
polled Device chosen by name, and the unlink icon detaches it. The **Attached
to Polled Devices** filter lists the attached senders.

* **Link.** The sender's data goes to the chosen Device from its next batch.
  A Stream Device it fed before stops receiving and can be deleted. A link
  made by hand or by a rule is never replaced by a name match.
* **Detach.** The sender is never attached again, by name or by the
  setting. With Device Automation on, its next data makes a Stream Device of
  its own. The Device keeps the data queries and graphs the sender fed,
  which stop receiving; delete them if they are no longer wanted.
* Receivers take up to five minutes to notice either change.

### Telemetry that goes silent

The Device's **Stream Device Down Timeout**, which the Device form shows for
Devices with attached senders, decides when the telemetry is silent. After
that long without data:

* its data sources are handed to thold as unavailable (`U`), so thresholds
  show the reading as unknown instead of the last value;
* Data Streams > Devices shows **Telemetry Silent**, and Data Streams > Data
  Sources shows the data sources as Silent;
* the Cacti log says once that the Device's Stream data stopped arriving, and
  once when it arrives again;
* the Device's **Stream Availability** decides whether that changes its
  status, as below.

#### Stream Availability

On Cacti 1.2.32 and 1.3.0 and later, the Device form has a **Stream
Availability** next to Downed Device Detection. It combines the Device's own
check, such as SNMP Uptime or Ping, with its Stream data:

| Stream Availability | The Device is |
|---------------------|---------------|
| And | Down when its own check fails, or when its Stream data is silent. |
| Or | Up while its own check passes, or while its Stream data arrives. |
| None | Up or down by its own check alone, whatever its Stream data does. |

![Stream Availability on the Device form of a polled Device with a sender attached](docs/images/device-stream-availability.png)

Attaching a sender to a Device sets **And**, unless the Device already has a
Stream Availability. After an upgrade, the first polling cycle gives **And**
to the Devices that senders were attached to before, once; a Device you set
back to None stays that way. Each polling cycle the Stream poller records in
`host.stream_state` whether the Device's Stream data arrives, and Cacti's
poller, `cmd.php` or spine, combines it with the Device's own check, so the
Ping Failure and Recovery Counts, availability statistics and Device DOWN
events apply as usual. A Device downed this way reports "No Stream data has
arrived within the Stream timeout". Stream Devices ignore the setting; their
status always comes from their Stream data. Spine needs the same release as
Cacti to use it.

The Stream poller also stamps `host.stream_state_time` every cycle. Cacti and
spine ignore a state older than two polling intervals, so disabling the
plugin, or a poller run that fails, returns each Device to its own check
instead of leaving it down or up. If Cacti was already upgraded to 1.2.32
before it had these columns, the plugin adds them.

### States on Data Streams > Devices

| State | Meaning |
|-------|---------|
| Attached | The sender's data is stored on this polled Device. |
| Attached, Received Elsewhere | The sender reports to a Data Collector other than the one that polls its Device. Its data is stored all the same; see below. |
| Telemetry Silent | Nothing has arrived for longer than the Device's timeout. With a Stream Availability of And, the poller marks the Device down. |
| Several Devices Match | More than one Device matches the sender, so its data is not stored. |
| Detached | The sender was detached by hand and has no Device yet; with Device Automation on, its next data makes a Stream Device of its own, which then shows its usual state. |

![A polled Device whose Telemetry is silent on Data Streams > Devices](docs/images/devices-telemetry-silent.png)

### Data Collectors

A polled Device's Data Collector is chosen by an administrator, so a sender
can report to a different collector than the one that polls its Device. Its
data is stored all the same, and Data Streams > Devices shows **Attached,
Received Elsewhere**. If that collector cannot reach the main server, the
sender's data is lost until it can, because only the main server knows the
Device. Point the sender at its Device's own Data Collector to avoid that.

### Example

A Cisco ASR 9000 is a Cacti Device `Core Router PE1`, hostname `10.0.0.1`,
polled over SNMP with the Cisco Router Device Template. Its SNMP system name
is `asr9k-pe1.example.com`. It streams telemetry through Telegraf, whose
`source` tag is the router's hostname, `asr9k-pe1`.

1. The first telemetry batch finds no Device by the name `asr9k-pe1`, so
   step 4 looks further and finds `Core Router PE1` by its SNMP system name.
2. The sender attaches to it, and the Device gets the eight data queries of
   Cisco IOS XR Telemetry Router. Within a polling cycle the Stream poller
   creates the CPU, memory, BGP, optics and sensor graphs whose data arrived,
   and leaves out the telemetry interface graphs, as the Device already has
   SNMP interface graphs.
3. spine keeps polling the router's SNMP items and deciding whether it is
   up; the receivers write the telemetry values to Boost.
4. When the telemetry stops for longer than the Device's timeout, its data
   sources show as unavailable in thold, and the router stays up.

### Moving from a Stream Device

A Stream Device cannot become a polled Device, as Cacti keeps its
availability method. To poll a router that already has a Stream Device, add
it as an SNMP Device, link its sender to that Device on Data Streams >
Devices, and delete the Stream Device.
## Permissions and settings

Grant the **Data Stream Administration** realm to users who need to manage
stream providers, receivers, devices, metrics and templates.

The **Stream** tab under Settings holds the device automation options:

* **Enable Device Automation** - add Stream Devices to Cacti automatically
  (default on). Device Rules decide what new Devices get. While it is off,
  Data Streams > Device Rules and Devices say so and link to this setting.
* **Maximum New Devices per Hour** - the most Stream Devices automation
  creates in an hour (default 0, no limit); see
  [Which senders a receiver trusts](#which-senders-a-receiver-trusts).
* **Create Graphs from Stream Data** - create each Device's graphs once their
  data arrives (default on); see [Graphs follow the data](#graphs-follow-the-data).
* **Keep Latest Metric Values** - how long the latest value of a metric that
  stopped arriving is kept (default a day); see
  [Performance and scaling](#performance-and-scaling).
* **Pass Stream Values to Threshold Plugins** - see [Thresholds (thold)](#thresholds-thold).
* **Stream Device Down Timeout** - how long a Stream Device may go without
  data before it is down (default 5 minutes).
* **Attach to Existing Devices** and **Create Duplicate Interface Graphs** -
  see [Devices that are also polled](#devices-that-are-also-polled).
* **Move Stream Devices Automatically**, **Moves per Day** and **Escalation
  Email** - see [Data Collector ownership](#data-collector-ownership).

## Device Rules

**Data Streams > Device Rules** decides how a new sender becomes a Cacti
Device when Device Automation is on. Rules are checked in sequence, and the
first enabled rule that matches wins. A sender that matches no rule gets its
provider's Device Template and Cacti's defaults.

A rule can match on these conditions; every condition that is set must hold:

* **Provider** - telegraf, collectd and so on, over any transport.
* **Hostname** - a wildcard (`web-*`) or a case-insensitive regular
  expression (`^(nyc|lon)-r(\d+)-`).
* **Address Networks** - addresses and CIDR networks, IPv4 or IPv6. For
  HTTPS this is the address the data came from. MQTT and AMQP only reveal
  their broker, so the hostname is resolved instead.
* **Tag** - a tag name, and optionally a regular expression for its value.

A rule can ignore matching senders: no Device is created, but their data
still shows under Data Streams. It can attach them to an existing polled
Device found by hostname, description or SNMP system name (see
[Devices that are also polled](#devices-that-are-also-polled)); when no
Device matches, a new one is created as the rule says. Otherwise it sets the new Device's Device
Template (and with it the Device Class), Description, Site, Location,
External ID and Stream Device Down Timeout. A new Site name creates the
Site. Text values can use these substitutions:

| Substitution | Value |
|--------------|-------|
| `\|host\|` | the hostname the sender reports |
| `\|host:N\|` | the Nth capture of the hostname pattern; each wildcard `*` or `?` is a capture |
| `\|address\|` | the sender's address |
| `\|provider\|` | the provider name |
| `\|tag:name\|` | the value of a tag |

For example, the pattern `^(nyc|lon)-r(\d+)-` with Site `|host:1|` and
Location `Rack |host:2|` puts `nyc-r12-web01` in Site `nyc`, Location
`Rack 12`. The hostname tags Telegraf uses for the Device (`host`,
`agent_host`, `hostname`) are available as `|host|`, not as tags.

The edit page lists the senders already reporting that the rule matches, and
what their Devices would get, a page at a time, with a search on the
sender's hostname or address. Rules apply when Devices are created. To bring
existing Stream Devices in line, select rules and choose **Apply to Existing
Stream Devices**. It changes the Devices whose first matching rule is one of
those selected, and overwrites the values the rule sets, including values
edited by hand. Ignore rules never change existing Devices.

Earlier versions set Site, Location and External ID from the **Device Tag
Detection** settings. Upgrading turns those settings into an equivalent
catch-all rule. An install, or an upgrade, with no rules gets the **Default
Device Rule** described under [Installation](#installation).

## Thresholds (thold)

Stream values reach thold, and other plugins that read polled values, the way
polled values do. After each batch is stored, the plugin calls Cacti's
`poller_output` hook with the values it writes to Boost, converted for each
data source's RRD type. thold then works out COUNTER and DERIVE rates and
ABSOLUTE counts itself, and checks the thresholds every polling cycle. Each
sample time gets its own call, oldest first, so a sender that reports every
10 seconds is followed sample by sample. **Pass Stream Values to Threshold
Plugins** under Settings > Stream turns this off on busy systems without such
plugins.

* **Thresholds** - create them on Stream graphs as on any other graph, or
  through thold templates for the Stream data templates. thold creates
  thresholds automatically when the Stream poller creates the graphs, as for
  any graph Cacti creates.
* **Device down and up notices** - thold's notices use the Device status, so
  Stream Devices get them as well. A notice follows the Stream Device Down
  Timeout, then the Ping Failure Count to mark the Device down, then thold's
  failure count again before it notifies, one polling cycle each.

## Remote Data Collectors

Receivers can run on any Data Collector, and everything they produce goes to
the main Cacti server as Cacti's design expects: Boost output, Devices,
Device status, data query results and the Stream tables. `stream_hosts`
records which Data Collector last received each sender. A remote collector's
web server (`stream.php`) already uses the main server while online. Its CLI
processes, the MQTT receiver and `poller_stream.php`, switch to it with
Cacti's `db_switch_remote_to_main()`, as Cacti's own CLI tools do.

* **Device status:** the Stream poller of the Device's Data Collector works
  it out on the main server, then copies it into the collector's local host
  table, which Cacti pushes to the main server every polling cycle.
* **Offline or recovering collectors:** values of existing Devices go to the
  local `poller_output_boost`, using the data sources Cacti replicated to the
  collector, and Cacti's recovery moves them to the main server once it is
  back online. New senders become Devices only once it is online again.
  Status and data queries also wait.
* **Requirement:** this needs the Cacti fix that gives a remote collector's
  connection to the main server Cacti's SQL mode, which is in 1.2.32.

### Data Collector ownership

A Stream Device is not polled, so it belongs to the Data Collector whose
receiver gets its data, and only the Device can move itself. Cacti locks its
**Poller Association** on the Device edit page, and the **Change Device
Settings** action leaves the Data Collector of Stream Devices alone.

Each receiver records the Devices it hears from in `stream_host_collectors`.
Every polling cycle the main server compares them:

* **Move:** a Data Collector is live while it keeps hearing from the Device
  about as often as the sender reports. When the only live collector is
  another one, which has received at least two batches, the Device moves
  there. Cacti's own move steps run: the old remote collector drops the
  Device, or is told to once reachable, and the new one gets a copy. A
  remote collector that is not up gets its copy once it is (**Waiting for
  Collector**).
* **Checking Two Collectors:** a sender switching collectors can briefly
  reach both, so two live collectors only become a conflict once they stay
  live together for five minutes (or the timeout, if shorter). A sender that
  reports elsewhere for a moment and comes back changes nothing.
* **Backlog:** a batch whose newest sample is older than the timeout, such
  as a broker queue drained after a receiver restarts, does not count as
  the Device reporting to that collector.

These cases need a person. The Device stays where it is and does not move
automatically. The plugin logs a warning and emails the **Escalation Email**
addresses, if any. **Data Streams > Devices** shows the Collector State; its
**Needs Attention** filter lists these Devices. The state clears by itself
once the evidence agrees again.

| Collector State | Cause | Usual fix |
|-----------------|-------|-----------|
| Reporting to Two Collectors | One sender reports to receivers on two Data Collectors at once: two Telegraf outputs, or a load balancer or DNS name spread across collectors | Point the sender at one collector |
| Two Senders, One Name | Different addresses report the same host name, such as cloned images, containers or `localhost` | Give the senders unique names, or set Telegraf's `hostname` |
| Shared Broker Topic | Receivers on two Data Collectors subscribe to the same MQTT or AMQP topic, so each gets every message | Give each collector its own topic or receiver |
| Moving Too Often | The Device moved **Moves per Day** times in a day | Find why the sender keeps changing collectors |
| Collector Disabled / Unknown Collector | The collector receiving the Device is disabled, or is not a Cacti Data Collector | Enable it, or fix the receiver's configuration |
| Collector Not Up | The Device's new remote collector has not been reachable for an hour to receive its copy | Bring the collector up; the copy is retried every cycle |
| Move Needed | **Move Stream Devices Automatically** is off and another collector receives the Device | Turn the setting on, or fix the sender |

While a Device reports to two Data Collectors, or two senders share its name,
only the Device's own Data Collector writes its values to Boost. Writing both
would store each time twice, or mix two senders' counters in one data source.
The other collector logs how many values it dropped.

## Device status

Cacti does not poll Stream Devices (Availability Method **Stream Device**).
Each polling cycle, the Stream poller checks when the Data Collector last
received data from each one. A Device is up when that was within its timeout,
and down otherwise. The status goes through Cacti's own status handling:

* The **Ping Failure Count** and **Ping Recovery Count** under Settings >
  Poller apply, one check per polling cycle.
* Availability statistics and the Device DOWN and recovered events in the
  Cacti log work as they do for polled Devices.

The timeout is the **Stream Device Down Timeout** setting. A Device can
override it with the field of the same name on its edit page, shown only for
Stream Devices. Choose a timeout longer than the sender's reporting interval.
The time is when the data arrived, not the sender's timestamp, so a sender
with a wrong clock does not look down. A Stream Device that has never
received data stays Unknown.

### Disabled Stream Devices

As for any Cacti Device, a disabled Stream Device collects nothing:
receivers discard its values instead of writing them to Boost or handing
them to thold. Its sender may still be reporting, so the plugin keeps track:

* **Data Streams > Devices** shows **Disabled, Still Receiving** while values
  keep arriving within the Stream Device Down Timeout. The hover text says how
  many were discarded and when the last one came. The **Disabled, Still
  Receiving** filter lists these Devices.
* **Data Streams > Data Sources** shows its data sources as **Device
  Disabled**.
* The Cacti log notes once a day per Device that its sender still reports.

Enable the Device to collect again, or stop the sender, or ignore it with a
Device Rule and delete the Device.

## Performance and scaling

Where the work is done, and how it is kept bounded:

| Path | Runs | Work |
|------|------|------|
| `stream.php` | Once per HTTPS POST, in a web server worker | Receiver lookup and authentication, parsing, Device lookup, the `stream_metrics_last` upsert, Data Collector admission, the data source map, the Boost insert, the received-time upsert, and once a minute per sender the Device's `stream_hosts` row |
| `stream_receiver.php` | Long running, per MQTT, AMQP or UDP statsd receiver | The same pipeline per message or batch |
| `poller_stream.php` | Every polling cycle on each Data Collector | Statistics, purging, Data Collector moves, statsd flushes, re-indexing, graph creation (main server), Device status and silent data sources |
| Boost | Cacti's Boost schedule | RRD updates, unchanged |

* **Caching.** Receivers cache what they look up for each sender and Device:
  its Device (5 minutes, misses too), its data source map (1 minute), its
  Data Collector admission (1 minute), Device Rules, receivers and providers.
  A web request starts with empty PHP memory, so with APCu loaded the
  answers are shared by every web server worker; without APCu each HTTPS
  POST looks them up again. **Install APCu** (`php-pecl-apcu`) on Data
  Collectors that receive over HTTPS. Long running receivers keep their
  cache in memory either way.
* **When changes are seen.** A change is seen at once only by the processes
  whose entries it clears, and otherwise when the entries expire:

  | Change | Made by | Seen by HTTPS receivers | Seen by long running receivers |
  |--------|---------|-------------------------|--------------------------------|
  | Link or detach a sender | Data Streams > Devices (web) | at once with APCu, else within 5 minutes | within 5 minutes |
  | New sender's Device | the receiver that created it | at once with APCu (web), else within 5 minutes | within 5 minutes |
  | New graphs and data sources | Stream poller (CLI) | within 1 minute | within 1 minute |
  | Data Collector move, Device disabled | Stream poller, Device page | within 1 minute | within 1 minute |
  | Device Rules | Data Streams > Device Rules | within 1 minute | within 1 minute |

  A CLI process has APCu memory of its own, and a long running receiver
  reads its own memory before APCu, so neither clears what web workers hold.
  Values that arrive for a new data source before the receivers see it are
  not stored.
* **Large batches.** Multi-row writes are split into statements of 1,000
  rows, as MySQL and MariaDB refuse a statement with more than 65,535 bound
  values: a Telegraf batch of 1,000 metrics with ten fields each would
  otherwise fail as a whole. Rows are written in key order, so receivers
  writing at once lock them in the same order.
* **New senders.** Several web workers can receive a new sender at once;
  Device creation takes a database lock per sender, so only one Device is
  made.
* **Latest values.** `stream_metrics_last` keeps one row per sender, class,
  instance and field. Rows that stop arriving are purged every polling cycle
  after **Keep Latest Metric Values**, a few thousand at a time, and the
  statistics read only the last five minutes through an index. The list of
  detected classes, which reads the whole table, is refreshed once an hour.
* **Graph creation** looks only at Devices with new metrics, at most 200 per
  cycle, on the main server.
* **Boost volume.** Boost stores every sample. A sender that reports every 10
  seconds into a 1 minute data source writes six rows per data source per
  minute, and Boost's table and RRD update time grow accordingly. Match the
  sender's interval to the Data Source Profile, or size Boost for it.
* **Large sites.** For thousands of senders, prefer the long running
  receivers (MQTT, AMQP, UDP statsd) or HTTPS with APCu, and spread senders
  over Data Collectors.

## Upgrading

After upgrading the plugin (when new plugin files have been copied into place), restart the stream-receiver service so it runs the updated receiver code:

```
sudo systemctl restart stream-receiver
```

(or the equivalent `service`/`init.d` command on non-systemd systems). See the README in the `service` folder for the initial service setup.

Version 1.2.1 adds each receiver's Allowed Devices and Allowed Networks, and
replaces the stored API Keys and passwords of HTTP/HTTPS receivers with their
hashes; senders keep using the same keys. The systemd unit now sets `User=`
and `Group=` to `apache`; on systems without that account, such as Debian and
Ubuntu (`www-data`), change both before copying the unit into place.

## Roadmap

Planned after the first release:

* **Thresholds:** thold templates for the shipped Device Templates, so stream
  Devices get alerts as they get graphs.
* **gNMI / OpenConfig:** Device Templates for the OpenConfig paths the
  catalogue already lists.
* **Cisco QoS:** templates for `Cisco-IOS-XE-qos-oper` and
  `Cisco-IOS-XR-qos-ma-oper`, indexed by interface, policy and class rather
  than by class name alone.
* **Stream Data Queries:** move `resource/stream_queries` into Cacti core or
  into Device Packages, so the XML files travel with their templates.
* **Remote Data Collectors:** test and support Devices that are attached to a
  sender on a remote Data Collector.
* **Shipped template edits:** notice when a shipped Graph Template has been
  changed locally and return it to Not Associated until it is associated
  again.
* **Code quality:** clear the php-cs-fixer and PHPStan backlog and turn both
  checks back on in CI.
* **Translations:** native-speaker review of the machine translated
  catalogues, starting with the less common languages such as Kinyarwanda
  (rw-RW).

## Possible Bugs and Feature Enhancements

Current limitations:

* A Stream Device cannot become a polled Device: core keeps its availability
  method. To poll a router that already has a Stream Device, add it as an
  SNMP Device, link its sender to it on Data Streams > Devices, and delete
  the Stream Device.
* A sender attached to a polled Device that reports to another Data
  Collector loses its data while that collector cannot reach the main
  server.
* The data queries an attached Device gets come from its provider's default
  Device Template; a Device Rule's Device Template is not used for them.
* Detaching a sender leaves its data queries and graphs on the Device.
* Attached Devices on remote Data Collectors have been tested on the main
  server only.
* Cisco QoS paths (`Cisco-IOS-XE-qos-oper`, `Cisco-IOS-XR-qos-ma-oper`) have no
  templates: their instances are class names, which repeat across interfaces
  and policies.
* Without APCu, every HTTPS POST repeats the lookups the receivers cache, and
  a CLI change such as new graphs reaches web workers only when their cache
  entry expires.
* Values that arrive before a Device's graphs exist are not stored; graphs
  start with the first sample after the Stream poller creates them.
* Editing a shipped Graph Template does not disassociate it; disassociate it
  by hand while it is being changed.
* Metric template states are recorded when the Stream poller looks at a
  Device, so a template imported or associated since shows on Data Streams
  > All Metrics and Device Metrics after the next polling cycle.

Bug and feature enhancements for the stream plugin are handled in GitHub. If you find a first search the Cacti forums for a solution before creating an issue in GitHub.

## Authors

The stream plugin has been initially developed by Cacti group members. Chief amongst them are Jimmy Conner, Larry Adams, and Mark Brugnoli-Vinten.

## ChangeLog

--- develop ---

* security: Accept page saves, bulk actions and metric purges only over POST, so Cacti's CSRF protection covers them (#4)
* security: Load the receiver service only from a real Cacti tree, escape the paths of background commands, and validate the identifiers of dynamic ALTER TABLE statements (#4)
* security: Add per-receiver Allowed Devices and Allowed Networks, and a Maximum New Devices per Hour setting, so a receiver's key is not trusted for every Device name
* security: Store only hashes of HTTP/HTTPS receiver API Keys and passwords, and keep no cleartext secret in the shared cache
* security: Stop disabled or deleted receivers and providers from accepting data until their cache entry expires
* security: Escape the sender's User-Agent in the unsupported-feed email and log, and stop keying its notifications by client address
* security: Ship the systemd unit with User= and Group= set, so the service never runs the plugin's PHP as root
* security: Check Use TLS for new receivers and warn when broker credentials would be sent in clear text
* issue: Fix the SQL error the search filter of the Providers and Receivers pages raised
* feature: Add Device Templates, Graph Templates and Stream Data Queries for Telegraf, collectd and StatsD streams, and assign them to Devices that automation creates
* feature: Add a data source catalogue of the names, types and units that popular Stream providers publish
* feature: Use the MQTT client from Cacti's own Composer dependencies (Cacti 1.2.32 and later) and stop shipping a plugin composer.json and vendor/ directory
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
