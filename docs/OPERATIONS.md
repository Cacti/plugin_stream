# Operations

Running Data Streams in production: thresholds, remote Data Collectors and
performance.

## Contents

* [Thresholds (thold)](#thresholds-thold)
* [Remote Data Collectors](#remote-data-collectors)
  * [Data Collector ownership](#data-collector-ownership)
* [Performance and scaling](#performance-and-scaling)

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

## Performance and scaling

Where the work is done, and how it is kept bounded:

| Path | Runs | Work |
|------|------|------|
| `stream.php` | Once per HTTPS POST, in a web server worker | Receiver lookup and authentication, parsing, Device lookup, the `stream_metrics_last` upsert, Data Collector admission, the data source map, the Boost insert, the received-time upsert, and once a minute per sender the Device's `stream_hosts` row |
| `stream_receiver.php` | Long running, per MQTT, AMQP or UDP statsd receiver | The same pipeline per message or batch |
| `poller_stream.php` | Every polling cycle on each Data Collector | Statistics, purging, Data Collector moves, statsd flushes, re-indexing, graph creation (main server), Device status, silent data sources, and the Dashboard's trends and summary |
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
* **Dashboard.** Data Streams > Dashboard never reads all of
  `stream_metrics_last` in a page view. The main server's Stream poller
  rebuilds a summary of it, of the Stream data sources and of the graphs every
  five minutes into `stream_dashboard_cache`, and records one row per
  provider and per Data Collector each cycle in `stream_statistics_history`
  and `stream_poller_history`, read by time and purged at midnight after a
  little over 30 days. Every data set a card reads is cached for a minute with
  the receivers' cache, shared by every viewer and auto-refresh with APCu, so
  a dashboard costs a few indexed queries a minute however many people watch
  it.
