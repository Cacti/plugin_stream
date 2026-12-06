# Data Streams

The Cacti Data Streams Plugin is a Cacti plugin that has been designed to implemented
streaming protocols via a web server, mqtt, amqp, telemetry, etc.

## Features

* Seamless integration with Cacti 1.2.32 and above
* Telegraf and collectd based Stream Providers are supported for both MQTT and HTTPS JSON Stream types
* Leverages Cacti Graph and Data Templating engines
* Discovers Devices from Stream data and automatically creates Cacti Devices and Graphs
* Marks Stream Devices up or down by how long ago their data last arrived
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

`templates/stream_device_templates.xml` holds four Device Templates, with
their Graph Templates, Data Templates, Stream Data Queries and the two Stream
data input methods, in one Cacti 1.2.32 template file. Import it from
**Import/Export > Import Templates**, or with
`php cli/import_template.php --profile-id=N --filename=plugins/stream/templates/stream_device_templates.xml`.

Cacti gives imported Data Templates the Data Source Profile chosen at import
time, not the one in the file. Choose **1 Minute Collection** (`--profile-id`
is its id, 3 on a stock install), which the templates are built for; the
system default is usually 5 minutes. Stream data sources take every value a
sender reports, so senders that report more often than the profile step,
such as Telegraf's default 10 seconds, are averaged into each step.

| Device Template | Device Class | Graphs |
|-----------------|--------------|--------|
| Telegraf Linux Host | Linux Related | Memory, Swap, Load Average, Logged in Users, Processes, Context Switches and Interrupts, Process Forks, TCP Connections; per CPU, mount point, disk and interface: CPU Utilization, Disk Space, Disk Inodes, Disk Throughput, Disk Operations, Disk Utilization, Interface Traffic, Packets, Errors and Drops |
| collectd Linux Host | Linux Related | Load Average, Memory, Swap, Swap I/O, Processes, Process Forks, Logged in Users, Available Entropy, Context Switches; per CPU, filesystem, disk and interface: CPU Usage, Filesystem Usage, Disk Throughput, Disk Operations, Disk Utilization, Interface Traffic, Packets, Errors and Drops |
| StatsD Application | Application Related | per metric: Counter, Gauge, Timer Latency, Timer Rate, Set Size |
| Telegraf StatsD Application | Application Related | per metric: Counter, Gauge, Timing Latency, Timing Rate, Set Size |

When **Enable Device Automation** creates a Device, it gets the template of
its provider: collectd Linux Host for collectd, Telegraf StatsD Application
when the first Telegraf metric carries a statsd `metric_type` tag, and
Telegraf Linux Host for other Telegraf metrics (Windows `win_*` inputs get no
template yet). Cacti's automation then creates the template's graphs.

Graph Templates carry a class (cpu, mem, net, disk, diskio, ...) that Cacti
1.3 and later store; Cacti 1.2.x ignores it.

### Stream Data Queries

Telegraf and collectd send a complete table every interval: one metric per
CPU, mount point, disk and interface, tagged with the instance. Those classes
use Stream Data Queries. A `<stream>` block in each data query file names the
provider and the class whose instances are the indexes, or for Telegraf's
statsd metrics, the `metric_type` tag that selects them; the plugin answers
the queries from the data it received.

The data query files are drafted in the plugin's `resource/stream_queries`
directory. They belong in Cacti's own `resource/stream_queries` directory,
where the Device Templates look for them, and will move there, likely as
Device Packages. Until then, copy them there to use the templates:

```shell
mkdir -p <cacti>/resource/stream_queries
cp <cacti>/plugins/stream/resource/stream_queries/*.xml <cacti>/resource/stream_queries/
```

Stream Devices are not polled, so Cacti's re-index methods do not apply: the
plugin sets them to None and re-runs a Device's Stream Data Queries from its
poller whenever the instances it streams change. An instance that stops
reporting keeps its index until its data is purged; after that its graphs
and data sources become orphans, which Cacti lists as usual.

Both the template file and the data query files are generated by
`contrib/templates/build_templates.sh`, which imports them into a scratch
Cacti 1.2.32 and exports them with Cacti's own export code; object hashes are
derived from stable names, so a rebuilt file imports over an older one.

## Installation

To install the stream plugin, simply copy the plugin_stream directory to Cacti's plugins directory and rename it to simply 'stream'. Once you have done this,go to Cacti's Plugin Management page, and Install and Enable the plugin.

## Configuring providers

### HTTPS

HTTP/HTTPS providers post JSON to `https://<cacti>/cacti/plugins/stream/stream.php`.
The plugin recognises the provider from its User-Agent and stores the data
with that provider's enabled HTTP/HTTPS Stream Receiver on the Data
Collector that received the request.

Give the receiver a **Bearer Token** to accept only requests that send it in
an `Authorization: Bearer <token>` header. Without a token, the receiver
accepts every request. Some Apache configurations do not pass the
Authorization header on to PHP; add `CGIPassAuth On` (or the equivalent
`SetEnvIf Authorization` rule) for the Cacti directory when requests are
rejected even though the token is right.

Telegraf:

```toml
[[outputs.http]]
  url = "https://cacti.example.com/cacti/plugins/stream/stream.php"
  data_format = "json"
  [outputs.http.headers]
    Authorization = "Bearer <token>"
```

collectd:

```
<Plugin write_http>
  <Node "cacti">
    URL "https://cacti.example.com/cacti/plugins/stream/stream.php"
    Format "JSON"
    StoreRates false
    Header "Authorization: Bearer <token>"
  </Node>
</Plugin>
```

### MQTT

MQTT receivers subscribe to `<topic>/#` on their broker. Telegraf publishes
`<topic>/<host>/<measurement>` with `data_format = "json"`; collectd's MQTT
plugin publishes `<topic>/<host>/<plugin>[-<instance>]/<type>[-<instance>]`.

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

## Permissions and settings

Grant the **Data Stream Administration** realm to users who need to manage
stream providers, receivers, devices, metrics and templates.

The **Stream** tab under Settings holds the device automation options:

* **Enable Device Automation** - add Stream Devices to Cacti automatically.
* **Enable Device Tag Detection** - set Cacti Device metadata from stream tags.
* **Site Tag Name**, **Location Tag Name** and **External ID Tag Name** - the
  tag names used to set the Cacti Site, Location and External ID.
* **Stream Device Down Timeout** - how long a Stream Device may go without
  data before it is down (default 5 minutes).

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

## Upgrading

After upgrading the plugin (when new plugin files have been copied into place), restart the stream-receiver service so it runs the updated receiver code:

```
sudo systemctl restart stream-receiver
```

(or the equivalent `service`/`init.d` command on non-systemd systems). See the README in the `service` folder for the initial service setup.

## Possible Bugs and Feature Enhancements

The Telegraf and collectd Stream Providers are supported. A statsd Stream Provider is not available.

Bug and feature enhancements for the stream plugin are handled in GitHub. If you find a first search the Cacti forums for a solution before creating an issue in GitHub.

## Authors

The stream plugin has been initially developed by Cacti group members. Chief amongst them are Jimmy Conner, Larry Adams, and Mark Brugnoli-Vinten.

## ChangeLog

--- develop ---

* feature: Add Device Templates, Graph Templates and Stream Data Queries for Telegraf, collectd and StatsD streams, and assign them to Devices that automation creates
* feature: Add a data source catalogue of the names, types and units that popular Stream providers publish
* feature: Use the MQTT client from Cacti's own Composer dependencies (Cacti 1.2.32 and later) and stop shipping a plugin composer.json and vendor/ directory
* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
