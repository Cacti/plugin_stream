# Cacti Data Streams Plugin (`stream`)

Streaming telemetry for Cacti 1.2.32 and later. Senders such as Telegraf,
collectd, StatsD, Tasmota, Shelly, Zigbee2MQTT, ESPHome, Sparkplug B and Cisco
model-driven telemetry push their data to Cacti over HTTPS, MQTT, AMQP or UDP.
The plugin turns each sender into a Cacti Device, creates the graphs of the
data it actually sends, and writes the values straight to Boost, so nothing
has to be polled.

New to the plugin? Read [Providers and Receivers](#providers-and-receivers)
first, then follow the [Quick start](#quick-start-telegraf-over-https). To see
what it looks like, take [a tour of the Data Streams pages](#a-tour-of-the-data-streams-pages).

![Data Streams > Devices, with each sender's metric count and how many no Graph Template uses](docs/images/devices.png)

## Features

### Many senders, one plugin

* Telegraf and collectd over HTTPS, MQTT and AMQP, and StatsD over UDP,
  HTTPS, MQTT and AMQP, with its own aggregation like the statsd daemon.
  See [Configuring Receivers](docs/RECEIVERS.md).
* OpenTelemetry host and process metrics over
  [OTLP/HTTP JSON](docs/RECEIVERS.md#opentelemetry).
* Tasmota, Shelly (Gen1 and Gen2+), Zigbee2MQTT, ESPHome and Sparkplug B
  devices read straight from their MQTT broker, each physical device its own
  Cacti Device. See [IoT devices over MQTT](docs/RECEIVERS.md#iot-devices-over-mqtt).
* Cisco IOS XE, IOS XR and NX-OS model-driven telemetry through Telegraf's
  `cisco_telemetry_mdt` input, each router or switch its own Cacti Device. See
  [Cisco model-driven telemetry](docs/RECEIVERS.md#cisco-model-driven-telemetry).
* gNMI devices on edge networks through any number of **gNMI Gateways**, a Go
  service deployed with Docker Compose from [gnmi/](gnmi/README.md). Each
  gateway is added on **Metric Gateways > Gateways**, which creates its own API
  Key and shows the lines for its `.env`; it registers through `stream.php`,
  subscribes to the OpenConfig classes chosen for each device, streams them
  to `stream.php`, and caches them locally while Cacti is unreachable. Device
  credentials, shared through **Metric Gateways > Credentials** profiles, are kept
  encrypted in Cacti and given only to the device's gateway.
* A catalogue of the data source names, types and units that popular senders
  publish (see [catalogue/README.md](catalogue/README.md)).

### Devices and graphs that follow the data

* Discovers senders and creates Cacti Devices for them. Device Rules set
  their Device Template, Site, Location, External ID and Description from
  their hostname, address and tags, or ignore them. See
  [Device Rules](docs/DEVICES.md#device-rules).
* Ships Device Templates for Linux, Windows, MariaDB/MySQL, StatsD
  applications, IoT devices and Cisco routers and switches, imported when
  the plugin is installed. See [Templates, Graphs and Metrics](docs/TEMPLATES.md).
* Creates only the graphs whose data arrives, so a host that sends only nginx
  metrics gets no CPU graphs. See [Graphs follow the data](docs/TEMPLATES.md#graphs-follow-the-data).
* Shows every metric received and whether a Graph Template uses it, and lets
  you ignore the ones you never mean to graph, so they stop showing as
  missing a template. See
  [A tour of the Data Streams pages](#a-tour-of-the-data-streams-pages).

### Works with the Devices you already poll

* Telemetry from a router or server that Cacti already polls attaches to its
  existing Device, next to its SNMP graphs, without changing how it is
  polled. See [Devices that are also polled](docs/DEVICES.md#devices-that-are-also-polled).
* **Stream Availability** marks a polled Device down when its telemetry goes
  silent (And), or keeps it up while telemetry arrives (Or). See
  [Telemetry that goes silent](docs/DEVICES.md#telemetry-that-goes-silent).
* Stream Devices go up and down by how long ago their data last arrived,
  through Cacti's own status handling. See [Device status](docs/DEVICES.md#device-status).
* Stream values reach thold like polled values. See
  [Thresholds (thold)](docs/OPERATIONS.md#thresholds-thold).

### Secure intake

* HTTP/HTTPS senders authenticate with an API Key or a user name and
  password; Cacti stores only their hashes. From plugin 1.2.3, **Data
  Streams > API Keys** generates keys and gives them to Receivers. See
  [HTTPS](docs/RECEIVERS.md#https).
* Each Receiver can be limited to some Device names and some networks, and
  Device Automation to a number of new Devices per hour. See
  [Which senders a receiver trusts](docs/RECEIVERS.md#which-senders-a-receiver-trusts).
* MQTT and AMQP Receivers can log in to their broker over TLS. Receivers you
  add have **Use TLS** checked; the built-in ones do not, so check it before
  enabling one against a broker on another host. The receiver service never
  runs as root.

### Built for distributed Cacti

* Receivers run on any Data Collector, and a Stream Device follows the
  collector its sender reports to. Conflicts, such as one sender reporting
  to two collectors, are flagged and emailed instead of guessed at. See
  [Remote Data Collectors](docs/OPERATIONS.md#remote-data-collectors).
* The receive path is kept bounded and cached, for thousands of senders. See
  [Performance and scaling](docs/OPERATIONS.md#performance-and-scaling).

## Contents

* [Features](#features)
* [Requirements](#requirements)
* [Installation](#installation)
* [Providers and Receivers](#providers-and-receivers)
  * [Built-in Providers](#built-in-providers)
  * [How data finds its Receiver](#how-data-finds-its-receiver)
* [Quick start: Telegraf over HTTPS](#quick-start-telegraf-over-https)
* [A tour of the Data Streams pages](#a-tour-of-the-data-streams-pages)
  * [The Dashboard](#the-dashboard)
* [Permissions and settings](#permissions-and-settings)
* [Documentation pages](#documentation-pages)
* [Upgrading](#upgrading)
* [Roadmap](#roadmap)
* [Known limitations](#known-limitations)
* [Development](#development)
* [Authors](#authors)
* [License](#license)
* [ChangeLog](#changelog)

## Requirements

* Cacti 1.2.32 or later, with Boost enabled. Stream data is written straight to
  Boost, and Stream data sources have no poller items.
* For HTTPS Receivers, nothing else: senders post to `plugins/stream/stream.php`
  through Cacti's web server. Install APCu (`php-pecl-apcu`) on Data Collectors
  that receive over HTTPS; see [Performance and scaling](docs/OPERATIONS.md#performance-and-scaling).
* For MQTT Receivers, the `php-mqtt/client` library. Cacti 1.2.32 and later
  include it in Cacti's own Composer dependencies (`include/vendor`), so
  nothing needs to be installed.
* For AMQP Receivers, the `php-amqplib/php-amqplib` library, which Cacti does not
  include. Add it to Cacti's Composer dependencies from the Cacti base
  directory:

  ```shell
  composer require php-amqplib/php-amqplib
  ```

  Cacti 1.2.x keeps its Composer libraries in `include/vendor`, which a Cacti
  upgrade replaces, so run the command again after upgrading Cacti. AMQP
  Receivers stay stopped while the library is missing.
* For MQTT, AMQP and UDP Receivers, the receiver service in [service/](service/README.md).
* For **Stream Availability** on polled Devices, Cacti 1.2.32 or 1.3.0 and
  later, and Spine of the same release.

The plugin has no Composer dependencies of its own: it does not ship a
`composer.json` or a `vendor/` directory, and it uses only the libraries that
Cacti's autoloader provides. Installing a second copy of a library inside the
plugin would conflict with the copy Cacti loads.

## Installation

Copy the plugin to Cacti's `plugins` directory as `plugins/stream`, then
**Install** and **Enable** it on Cacti's Plugin Management page.

Installing also prepares Cacti for the plugin:

* It copies the Stream Data Query files into Cacti's `resource/stream_queries`
  directory, when the web server can write there. Otherwise a message says
  so, and you copy them as described under
  [Stream Data Queries](docs/TEMPLATES.md#stream-data-queries).
* It imports every Device Template in `templates/` in the background, with
  the 1 Minute Collection Data Source Profile when there is one, and says so
  when the Install button returns. The Cacti log has a `STREAM IMPORT` line
  when it ends. Run `php plugins/stream/stream_import_templates.php` to
  import them all again.
* An upgrade does the same for what changed: it copies new and changed Stream
  Data Query files into `resource/stream_queries`, and imports in the
  background only the Device Templates that are new or changed since they
  were last imported, so templates that did not change keep any local edits.
  `php plugins/stream/stream_import_templates.php --pending` does the same by
  hand. The Stream poller then associates their Graph Templates and creates
  the graphs.
* It adds a **Default Device Rule**: new Devices take their Site and Location
  from the sender's `site` and `location` tags, and a sender attaches to an
  existing Device whose hostname, description or SNMP System Name it shares.
  The rule attaches whatever the **Attach to Existing Devices** setting is;
  edit or disable it to keep senders off polled Devices. See
  [How a sender finds its Device](docs/DEVICES.md#how-a-sender-finds-its-device).
* **Enable Device Automation** is on, so senders become Devices as soon as a
  Receiver takes their data.
* It creates the [built-in Providers and Receivers](#built-in-providers), all
  **disabled** and without credentials, so nothing is accepted until you
  enable and configure them.

The plugin refuses to install or enable on a Cacti without Stream Device
support, and says what that Cacti lacks.

For MQTT, AMQP or UDP, install the receiver service as described in
[service/README.md](service/README.md). HTTPS needs no service.

Uninstalling removes the plugin's tables, settings and, when no data source
uses them, its two data input methods. Devices, graphs, data sources and the
templates they use are kept, as they hold the data received so far.

## Providers and Receivers

Data reaches Cacti through two kinds of object, each on its own page:

* A **Provider** (**Data Streams > Providers**) is a kind of sender and the
  transport it uses: *Telegraf HTTP/HTTPS*, *Collectd MQTT*, *StatsD UDP* and
  so on. It tells the plugin how to read the data. It has no address, port
  or credentials, belongs to no Data Collector, and is the same across the
  whole Cacti install. The plugin ships its Providers and keeps their
  definitions up to date on upgrade; you only enable or disable them.
* A **Receiver** (**Data Streams > Receivers**) is where and how that
  Provider's data is accepted: on which Data Collector, from which broker,
  address, port and topic, with which authentication, and for which Device
  names and sender networks. A Provider can have several Receivers, for
  example one per Data Collector or per broker.

Data is stored only when **both** the Receiver and its Provider are enabled.
Disabling a Provider stops all of its Receivers at once, and they show
**Provider Disabled**; disabling a Receiver stops only that one.

| | Provider | Receiver |
|---|---|---|
| Answers | What is sending, and over which transport? | Where and how is it accepted? |
| How many | One per sender and transport | Any number per Provider |
| Data Collector | None; the same everywhere | One (`poller_id`) |
| Settings | Enabled only | Server, port, topic or exchange, TLS, Authentication Method, API Key or user name and password, Allowed Devices, Allowed Networks, collectd Sends Rates, Flush Interval |
| Decides | How the data is parsed; which Graph Templates, Device Rules and catalogue entries apply | Whether a given sender's data is accepted, and by which Data Collector |
| Runs as | Nothing of its own | `stream.php` in the web server for HTTP/HTTPS; a receiver service process for MQTT, AMQP and UDP |
| Status | Enabled or disabled, with what it has received | A **Status** pill: Up, Standby, Running, Not Running, Not Responding, Blocked, Disabled or Provider Disabled |

Several things use the Provider's *name* (`telegraf`, `collectd`, `statsd`,
`tasmota`, ...) rather than the Provider itself, so they apply whatever the
transport: Graph Template associations on **Data Streams > Templates**, the
**Provider** condition of Device Rules, Stream Data Templates and Queries,
and the catalogue. *Telegraf HTTP/HTTPS* and *Telegraf MQTT* share all of
them.

### Built-in Providers

Every Provider comes with one built-in Receiver on the main Data Collector.
All of them are installed disabled and without credentials, and the MQTT
and AMQP ones without **Use TLS**, as they point at a broker on
`localhost`. Check **Use TLS** when you point one at a broker on another
host, or its credentials cross the network in clear text.

| Provider name | Providers (transport) | Built-in Receiver defaults |
|---------------|-----------------------|----------------------------|
| telegraf | Telegraf HTTP/HTTPS, Telegraf MQTT, Telegraf AMQP | `stream.php`; MQTT `localhost:1883` topic `telegraf`; AMQP `localhost:5672` exchange `telegraf` |
| collectd | Collectd HTTP/HTTPS, Collectd MQTT, Collectd AMQP | `stream.php`; MQTT `localhost:1883` topic `collectd` with **collectd Sends Rates**; AMQP `localhost:5672` exchange `collectd` |
| statsd | StatsD UDP, StatsD HTTP/HTTPS, StatsD MQTT, StatsD AMQP | UDP `127.0.0.1:8125`; `stream.php`; MQTT topic `statsd`; AMQP exchange `statsd` |
| tasmota | Tasmota MQTT | `localhost:1883` topic `tele` |
| shelly | Shelly MQTT | `localhost:1883` topics `shellies, +/status/+, +/events/rpc` |
| zigbee2mqtt | Zigbee2MQTT MQTT | `localhost:1883` topic `zigbee2mqtt` |
| esphome | ESPHome MQTT | `localhost:1883` topics `homeassistant, esphome` |
| sparkplug | Sparkplug B MQTT | `localhost:1883` topic `spBv1.0` |

Add more Receivers, for example on a remote Data Collector or for a second
broker, from **Data Streams > Receivers**. [Configuring Receivers](docs/RECEIVERS.md)
covers each transport.

### How data finds its Receiver

* **HTTP/HTTPS.** Senders post to `https://<cacti>/cacti/plugins/stream/stream.php`
  on any Data Collector. The plugin recognises the Provider from the
  User-Agent or an explicit endpoint (`?provider=otlp` for OpenTelemetry,
  `?provider=statsd` for StatsD lines) and uses that
  Provider's enabled HTTP/HTTPS Receiver on the Data Collector that got the
  request. When a collector has more than one, the one with the lowest id is
  **Up** and takes the data, and the others show **Standby**. The Receiver
  then checks the request's credentials and its Allowed Devices and Allowed
  Networks.
* **MQTT, AMQP and UDP.** The receiver service on each Data Collector runs a
  process for each enabled Receiver of that collector. The process connects
  to its broker, or listens on its address and port, so the Provider is
  known from the Receiver. Its pill shows **Running**, **Not Running** or
  **Not Responding** from the process's heartbeat.

A Receiver whose authentication is not complete, such as an HTTP/HTTPS
Receiver without an API Key, shows **Blocked** and accepts nothing; its
hover text says what is missing.

## Quick start: Telegraf over HTTPS

This is the setup most sites start with: one Provider and one Receiver
enabled, and the other Providers left disabled until they are needed.

1. Install the plugin as above, and let the background template import
   finish (`STREAM IMPORT` in the Cacti log).
2. On **Data Streams > Providers**, select **Telegraf HTTP/HTTPS** and
   enable it.
3. Give the Receiver an API Key; Cacti keeps only its hash.
   * Plugin 1.2.3 and later: on **Data Streams > API Keys**, add a key,
     name it, and choose the **Telegraf HTTP/HTTPS** Receiver. Saving shows
     the key once, with a **Copy** button and a Telegraf example.
   * Any version: generate a key, for example with `openssl rand -base64 32`
     (HTTP/HTTPS keys may use letters, digits and `._~+/=-`), and enter it
     in the **API Key** field of **Telegraf HTTP/HTTPS** on **Data Streams >
     Receivers**, with Authentication Method **API Key**.
4. On **Data Streams > Receivers**, enable **Telegraf HTTP/HTTPS**. Its
   Status becomes **Up**. Optionally, set its **Allowed Devices** and
   **Allowed Networks**.
5. Point Telegraf at Cacti:

   ```toml
   [[outputs.http]]
     url = "https://cacti.example.com/cacti/plugins/stream/stream.php"
     data_format = "json"
     [outputs.http.headers]
       Authorization = "Bearer <key>"
   ```

6. Within a polling cycle each Telegraf host is a Device on **Data Streams >
   Devices**, with the Telegraf Linux Host (or Windows Host, or MariaDB/MySQL
   Server) Device Template, and its graphs appear as its data arrives.

To use another sender or transport, enable its Provider, configure and
enable its Receiver, and see [Configuring Receivers](docs/RECEIVERS.md).

## A tour of the Data Streams pages

The **Data Streams** menu holds the plugin's pages, and the **Metric
Gateways** menu below it those of the gNMI Gateways. The screenshots
are of plugin 1.2.3; pages marked 1.2.3 are new in that release.

| Page | What it is for |
|------|----------------|
| Dashboard | Cards of senders, Stream Devices, series, Receivers, data sources and the Stream poller, with trends over a timespan. 1.2.6. See [The Dashboard](#the-dashboard). |
| Providers | Enable or disable each kind of sender and transport, and see what it has received. See [Providers and Receivers](#providers-and-receivers). |
| Receivers | Configure where and how each Provider's data is accepted, with a Status pill for each. See [Configuring Receivers](docs/RECEIVERS.md). |
| Devices | Every sender, its Device, its Data Collector and its state, with its Active, Silent and Orphaned data sources. Click a hostname for its Device Metrics, or a row for its details. Manage a Device's classes, remove its Stream or polled part, link senders to polled Devices or detach them. See [Classes and stale data](docs/DEVICES.md#classes-and-stale-data). |
| Data Sources | The Stream data sources and whether their data arrives. Remove Orphaned, Silent and Never Received ones with their graphs and data queries. Opens on the first Device with Stream data sources; choose All in the Device filter for every Device. |
| Templates | Associate Graph Templates with Providers, so their graphs are created. See [Graphs follow the data](docs/TEMPLATES.md#graphs-follow-the-data). |
| Device Rules | Decide what new senders become, and which classes their Devices collect. Each rule has Device Rule, Classes and Matching Devices tabs. See [Device Rules](docs/DEVICES.md#device-rules). |
| Classes | Each class once per Provider: its senders, Devices, metrics and data sources, and where it is Enabled. Enable or Disable it on every Device, or for new Devices. See [The Classes page](docs/DEVICES.md#the-classes-page). |
| Device Metrics | Each metric each sender reports, and what it is used for. Opens on the first sender; choose All in the Device filter for every sender. Called Metrics before 1.2.3. |
| All Metrics | Each metric once, across all senders; ignore the ones you never mean to graph. 1.2.3. |
| API Keys | Generate API Keys for HTTP/HTTPS Receivers. The keys of gNMI Gateways are listed too, Used By their gateway, but are created and rotated on Metric Gateways > Gateways: they take no Receivers, and Refresh is refused for them. Each key shows its Status (Active, Expires in D:H:M during a rotated gateway key's grace period, Expired, or Unused) and when it Expires; a key still in use cannot be deleted. 1.2.3. See [HTTPS](docs/RECEIVERS.md#https). |

The **Metric Gateways** menu, new in 1.9:

| Page | What it is for |
|------|----------------|
| Gateways | Add gNMI Gateways, each with its own API Key and the lines for its `.env`; rotate a gateway's key with a 24 hour grace period; see each gateway's status and backlog, and add the gNMI devices it streams from and their classes. See [the gateway README](gnmi/README.md). |
| Devices | Every gNMI device of every gateway, filtered by gateway and status. Remove has the gateway end the device's subscription, so it stops streaming, before it disconnects. |
| Credentials | User names and passwords shared by gNMI devices, kept encrypted and given only to the gateways of the devices using them. |

### The Dashboard

**Data Streams > Dashboard**, the first page of the menu, shows the whole
plugin at a glance on the Card API that Cacti 1.2.32 and later provide, so it
follows the Cacti theme. Choose a **Provider** to see only its senders and
series (only providers in use are listed), a **Timespan** for the trends, and
how often the cards **Refresh** at the right of the toolbar.
Drag cards to reorder them, remove the ones you do not need and add them back
from **Add Card**; the layout is kept for each user. **Details** under a card
opens the page it summarizes, with that page's earlier filters cleared. On the
Overview, Device Automation and Data Collectors cards, click a count to list
what it counts: **Silent / Orphaned Data Sources**, for example, opens Data
Streams > Data Sources on those data sources, ready to remove.

| Card | Shows |
|------|-------|
| Overview | Senders, Stream Devices and those down, active and stored series, graphs, silent and orphaned data sources and Receivers up |
| Stream Devices | Stream Devices by status, and whether the Stream data of attached polled Devices arrives |
| Sender Freshness | Senders by how long ago their data last arrived |
| Graph Coverage | Stored series by whether a Graph Template graphs them |
| Data Source Health | Stream data sources receiving, orphaned, silent or never received |
| Stale Data Sources | Orphaned, silent and down data sources by how long they have received nothing, how many have had their metrics purged from Device Metrics, and the Devices with the most, each linked to Data Sources |
| Active Series, Active Senders | Trends per provider over the timespan |
| Devices Up and Down | Stream Devices up and down after each Stream poller cycle |
| Stream Poller | The Stream poller's run time against the polling interval, and each Data Collector's last cycle |
| Receivers | Each Receiver's status, senders and series |
| Senders by Provider, Series by Transport, Series Types | Breakdowns by provider (or by Receiver for one provider), transport, data source type and sender interval |
| Device Automation | Whether Devices, graphs and attaching are automatic, Devices created this hour against the limit, and senders linked to existing Devices |
| Top Classes, Top Senders | The classes with the most series, and the senders with the most metrics |
| Graph Creation | Graphs created from Stream data, over the timespan and per Graph Template |
| Data Collectors, Collector Events | Senders per Data Collector, Devices moving or needing attention, and moves and escalations over the timespan |
| Late and Discarded Data | Batches that arrived late and values thrown away, and the Devices they came from |

The trends start once the upgrade to 1.2.6 has run: the Stream poller records
each cycle and keeps a little over 30 days. The cards that count every stored
series read a summary the Stream poller rebuilds every five minutes, shown as
"as of" in their description. See
[Performance and scaling](docs/OPERATIONS.md#performance-and-scaling).

With the Intropage plugin installed, the Overview, Stream Devices, Sender
Freshness, Receivers, Active Series and Data Source Health cards are also
**Intropage panels**, listed as "Stream - ..." under Intropage's panels. Each
user sees the cards only with the **Data Stream Administration** realm;
others see a permission notice in the panel.

**Data Streams > Receivers** shows whether each Receiver takes data now.

![Data Streams > Receivers with its Status pills](docs/images/receivers.png)

**Data Streams > Devices** lists each sender with its metric count, and how
many of its metrics no Graph Template uses or are ignored, each linked to
that list on Device Metrics.

![Data Streams > Devices, with each sender's metric count and how many no Graph Template uses](docs/images/devices.png)

**Data Streams > Device Metrics** shows each metric of each sender, and
whether it is graphed, waiting for a Graph Template to be associated, or has
no Graph Template at all.

![Data Streams > Device Metrics, showing Graphed and No Graph Template states](docs/images/device-metrics.png)

**Data Streams > All Metrics** lists each metric once, by Provider, class and
field, opening on those with no Graph Template: the data a new template could
graph.

![Data Streams > All Metrics, listing the metrics no Graph Template uses](docs/images/all-metrics.png)

Select metrics you never mean to graph and choose **Ignore**; they are no
longer counted as missing a template, for every Device of that Provider.
Ignoring changes only how a metric is listed: an associated Graph Template
that stores it still graphs it. Disassociating the Graph Template on Data
Streams > Templates stops new graphs, but graphs that exist keep receiving
data until you delete them. See
[Graphs follow the data](docs/TEMPLATES.md#graphs-follow-the-data).

![Ignoring two metrics from Data Streams > All Metrics](docs/images/all-metrics-ignore.png)

A polled Device with an attached sender has a **Stream Availability** on its
edit page, next to Downed Device Detection.

![Stream Availability on the Device form of a polled Device with a sender attached](docs/images/device-stream-availability.png)

When that sender stops reporting, Data Streams > Devices shows **Telemetry
Silent**, and with Stream Availability **And** the poller marks the Device
down.

![A polled Device whose Telemetry is silent on Data Streams > Devices](docs/images/devices-telemetry-silent.png)

## Permissions and settings

Grant the **Data Stream Administration** realm to users who need to manage
Stream Providers, Receivers, Devices, metrics and templates.

The **Stream** tab under Settings holds the device automation options:

* **Enable Device Automation** - add Stream Devices to Cacti automatically
  (default on). Device Rules decide what new Devices get. While it is off,
  Data Streams > Device Rules and Devices say so and link to this setting.
* **Maximum New Devices per Hour** - the most Stream Devices automation
  creates in an hour (default 0, no limit); see
  [Which senders a receiver trusts](docs/RECEIVERS.md#which-senders-a-receiver-trusts).
* **Maximum New Devices per Request** - the most it creates from one request
  or broker message (default 25); later requests create the others.
* **Create Graphs from Stream Data** - create each Device's graphs once their
  data arrives (default on); see [Graphs follow the data](docs/TEMPLATES.md#graphs-follow-the-data).
* **New Classes** - whether a class a Device reports for the first time is
  collected when no Device Rule decides it (default Disabled until Enabled);
  see [Classes](docs/DEVICES.md#classes).
* **Keep Latest Metric Values** - how long the latest value of a metric that
  stopped arriving is kept (default a day); see
  [Performance and scaling](docs/OPERATIONS.md#performance-and-scaling).
* **Pass Stream Values to Threshold Plugins** - see [Thresholds (thold)](docs/OPERATIONS.md#thresholds-thold).
* **Stream Device Down Timeout** - how long a Stream Device may go without
  data before it is down (default 5 minutes).
* **Attach to Existing Devices** and **Create Duplicate Interface Graphs** -
  see [Devices that are also polled](docs/DEVICES.md#devices-that-are-also-polled).
* **Move Stream Devices Automatically**, **Moves per Day** and **Escalation
  Email** - see [Data Collector ownership](docs/OPERATIONS.md#data-collector-ownership).

The Device edit page adds **Stream Device Down Timeout** for Stream Devices
and Devices with attached senders, and **Stream Availability** for polled
Devices; see [Telemetry that goes silent](docs/DEVICES.md#telemetry-that-goes-silent).

## Documentation pages

The details are in [docs/](docs/):

* **[docs/RECEIVERS.md](docs/RECEIVERS.md)** - configuring Receivers for
  HTTPS (API Keys, trusted senders), MQTT (broker authentication), StatsD,
  AMQP, collectd, IoT devices and Cisco model-driven telemetry.
* **[docs/TEMPLATES.md](docs/TEMPLATES.md)** - the shipped Device Templates,
  how graphs follow the data, the Device Metrics and All Metrics pages,
  Stream Data Queries, and
  [leaving tables out of the MariaDB/MySQL performance_schema graphs](docs/TEMPLATES.md#leaving-tables-out-of-the-performance_schema-graphs).
* **[docs/DEVICES.md](docs/DEVICES.md)** - Device Rules, Device status,
  classes and cleaning up stale data, and attaching telemetry to polled
  Devices, including Stream Availability.
* **[docs/OPERATIONS.md](docs/OPERATIONS.md)** - thresholds, remote Data
  Collectors and Data Collector ownership, and performance and scaling.
* **[service/README.md](service/README.md)** - installing the receiver
  service for MQTT, AMQP and UDP.
* **[catalogue/README.md](catalogue/README.md)** - the data source catalogue.

## Upgrading

After upgrading the plugin (when new plugin files have been copied into place), restart the stream-receiver service so it runs the updated receiver code:

```shell
sudo systemctl restart stream-receiver
```

(or the equivalent `service`/`init.d` command on non-systemd systems). See the README in the `service` folder for the initial service setup.

Version 1.2.1 adds each receiver's Allowed Devices and Allowed Networks, and
replaces the stored API Keys and passwords of HTTP/HTTPS receivers with their
hashes; senders keep using the same keys. The systemd unit now sets `User=`
and `Group=` to `apache`; on systems without that account, such as Debian and
Ubuntu (`www-data`), change both before copying the unit into place.

After an upgrade that adds **Stream Availability**, the first polling cycle
sets it to **And** on Devices that senders were already attached to, once.
Set a Device back to **None** to keep its status on its own check alone.

The upgrade that adds classes records, once, the classes every Device
reports: those its Stream data sources use are Enabled, so the Device keeps
collecting what it graphs, and the others are Disabled. Classes seen after
that follow the matching Device Rule, else the **New Classes** setting. See
[Classes](docs/DEVICES.md#classes).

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
* **More Receivers:** third party Stream Receivers, such as Graphite.
* **Code quality:** clear the php-cs-fixer and PHPStan backlog and turn both
  checks back on in CI.
* **Translations:** native-speaker review of the machine translated
  catalogues, starting with the less common languages such as Kinyarwanda
  (rw-RW).

## Known limitations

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
* Leaving more tables out of the MariaDB/MySQL performance_schema graphs
  means editing the `<index_exclude>` expression of three data query files,
  which an upgrade replaces, or adding a `tagdrop` to Telegraf; see
  [Leaving tables out of the performance_schema graphs](docs/TEMPLATES.md#leaving-tables-out-of-the-performance_schema-graphs).
  A setting for it is planned.

Bugs and feature requests for the plugin are handled in
[GitHub issues](https://github.com/Cacti/plugin_stream/issues). Search the
Cacti forums and the existing issues for a solution before opening a new one.

## Development

The tests use Pest, with the plugin installed at `<cacti>/plugins/stream`;
see [AGENTS.md](AGENTS.md) for the layout and conventions, and
`.github/workflows/plugin-ci-workflow.yml` for how CI runs them. Cacti 1.2.x
has no development tools of its own, so CI runs the tests there with the
shared Pest harness from Cacti's `tests/tools/plugin-harness`
(`$CACTI_PEST_BIN`).

```shell
# From the Cacti base directory, on Cacti develop with its development
# dependencies installed (composer install, into include/vendor)
include/vendor/bin/pest --configuration=plugins/stream/phpunit.xml

# The top-level files and directories must match manifest.json
php plugins/stream/tests/bin/validate-manifest.php
```

The Device Templates and Stream Data Queries are generated by
`contrib/templates/build_templates.sh`; see
[Stream Data Queries](docs/TEMPLATES.md#stream-data-queries).

## Authors

The stream plugin has been initially developed by Cacti group members. Chief amongst them are Jimmy Conner, Larry Adams, and Mark Brugnoli-Vinten.

## License

MIT; see [LICENSE](LICENSE).

## ChangeLog

See [CHANGELOG.md](CHANGELOG.md).

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
