# Templates, Graphs and Metrics

The Device Templates the plugin ships, how Stream Devices get their graphs,
and the pages that show what the received data is used for.

## Contents

* [Device Templates](#device-templates)
  * [OpenTelemetry Host](#opentelemetry-host)
  * [MariaDB and MySQL servers](#mariadb-and-mysql-servers)
    * [Leaving tables out of the performance_schema graphs](#leaving-tables-out-of-the-performance_schema-graphs)
  * [Graphs follow the data](#graphs-follow-the-data)
  * [Stream Data Queries](#stream-data-queries)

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

Each graph's legend is formatted for what its values mean. Percentages use
the **Stream - Percent** GPRINT preset (`%8.2lf %%`). Counts, such as
threads, connections, sectors or power cycles, use Cacti's **Exact Numbers**
(`%8.0lf`). Readings in a unit, such as degrees, volts, amps, watts or dBm,
use **Stream - Two Decimals** (`%8.2lf`), and load averages use **Load
Average**. Rates, bytes and bits keep **Normal** (`%8.2lf %s`) with its SI
prefix, so a rate shown beside counts, such as threads created per second,
is not rounded to 0.

Cacti gives imported Data Templates the Data Source Profile chosen at import
time, not the one in the file. Choose **1 Minute Collection** (`--profile-id`
is its id, 3 on a stock install), which the templates are built for; the
system default is usually 5 minutes. Stream data sources take every value a
sender reports, so senders that report more often than the profile step,
such as Telegraf's default 10 seconds, are averaged into each step.

| Device Template | Device Class | Graphs |
|-----------------|--------------|--------|
| OpenTelemetry Host | Linux Related | Memory, uptime, load averages, CPU usage per CPU, filesystem usage per mount point, disk I/O per disk and traffic per interface |
| Telegraf Linux Host | Linux Related | Memory, Memory Commit (committed against the commit limit), Memory Detail, Kernel Slab Memory, Swap, Load Average, CPU Count (logical and physical), Uptime, Logged in Users, Processes, Context Switches and Interrupts, Process Forks, TCP Connections, Open File Handles, Asynchronous I/O Requests (against aio-max-nr), Kernel Inode and Dentry Cache; per CPU, mount point, disk and interface: CPU Utilization, CPU Frequency (against the hardware and governor bounds), Disk Space, Disk Space Used (space and inodes percent), Disk Inodes, Disk Throughput, Disk Operations, Disk Utilization, Interface Traffic, Packets, Errors and Drops; per drive with the smart input: SMART Drive Health, Temperature, Power On Hours and Power Cycles, NVMe Health and Wear, Errors and Warnings and Time Over Temperature, SATA Sector Health, Interface and Command Errors and Raw Error Rates, SSD Life Remaining |
| Telegraf Windows Host | Windows Related | Memory, Paging Activity, Context Switches and System Calls, Processor Queue Length; per processor, volume, disk, adapter and paging file: CPU Utilization, Volume Free Space, Volume Busy Time, Disk Throughput, Disk Operations, Disk Queue Length, Interface Traffic, Packets, Errors and Discards, Paging File Usage |
| Telegraf MariaDB/MySQL Server | Database Related | Everything Telegraf Linux Host has; per server: MySQL Connections, Connection Attempts, Thread Cache, Select Types, Sorts, Temporary Objects, Table Locks, Read, Write and Transaction Handlers, Transactions, Other Write Commands, Prepared Statements, Open Files and Tables, File and Table Openings, Table Open Cache, InnoDB Buffer Pool Data, Page Activity, Read Ahead and Free Page Waits, Data Throughput, Data Operations, Redo Log Written, Redo Log Operations, Pending I/O, History List Length, Deadlocks and Lock Timeouts, Row Lock Waits, Row Lock Time, MyISAM Key Cache; when reported: InnoDB Row Operations and Checkpoint Age (MySQL), InnoDB Checkpoint Age, Memory Used and Aria Page Cache (MariaDB), Replication Lag, Galera Cluster Size, Queues and Flow Control; detail graphs per subject: Queries, Rows Read and Sent, Optimizer Activity, Triggers, Events and Views, Prepared Statement Activity, Schema, Administrative and Show Commands by kind, Accounts and Privileges, Temporary Table, Index Condition Pushdown, Multi-Range Read and Other Handlers, Connection Errors, Thread Pool, Delayed Inserts, Uptime, Query, Busy and CPU Time, Temporary Space, File Syncs, Binary Log Written, Disk Use, Cache and Group Commits, Connected Replicas, Semi-Sync Replication, TLS Handshakes and Session Cache, Query Cache, MyISAM and Aria Cache Blocks, InnoDB History List Length, Deadlocks and Row Lock Waits from SHOW STATUS, Read Write Transactions, Doublewrite Buffer, Buffer Pool Pages, Page Flushing and LRU, Adaptive Hash Index, Log Sequence Number Rates, Asynchronous I/O, Online DDL, Page Compression, Encryption, Performance Schema Lost Instruments, MariaDB Feature Usage, Replica Health, Galera Node State, InnoDB LRU Batches, Activity Count and Cached Undo Slots; when reported: InnoDB Change Buffer and MyRocks; per active table, index and performance_schema instrument: Table I/O and Wait Time, Table Lock Waits and Wait Time, Index I/O and Wait Time, Wait Events and Wait Event Time, File I/O Operations, Bytes and Wait Time |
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
| OpenConfig gNMI Device | Network Router | Memory Usage; per interface: Interface Traffic, Packets, Errors and Drops, Multicast and Broadcast Packets, Ethernet Errors, Ethernet FEC Blocks; per CPU: CPU Usage; per component, power supply, fan and optical channel: Temperature, Power Supply, Fan Speed, Optical Power, Laser Bias Current; per BGP neighbor: BGP Messages, BGP Session Flaps, BGP Prefixes per address family |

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

### Drive health (S.M.A.R.T.)

The Telegraf Linux Host template, and the MariaDB/MySQL template that
includes it, graph the `smart_device` rows of Telegraf's smart input, one
graph set per drive. Every drive gets SMART Drive Health (the overall health
check and smartctl's exit status), Drive Temperature, Power On Hours and
Power Cycles. NVMe drives add SMART NVMe Health and Wear (endurance used,
available spare and its threshold, and the health check as 100 when it
passes), NVMe Errors and Warnings, and NVMe Time Over Temperature. SATA drives
add Sector Health (reallocated, pending and offline uncorrectable sectors) and
Interface and Command Errors, drives that report a raw error rate Raw Error
Rates, and SSDs that report a
normalized wear attribute SSD Life Remaining. The values are the drive's own
totals and states, stored as GAUGE, so a threshold can fire on any media
error, reallocated or pending sector, CRC error or a failed health check. The
raw error rates are vendor specific; on some drives they are packed counters.
Telegraf 1.41 reports smartctl's exit status as 0 for a SATA drive whose power
mode is ACTIVE or IDLE whatever smartctl returned, so set thresholds on the
health check rather than the exit status for those drives.
Each drive's model, serial number, World Wide Name and capacity are input
fields of the SMART queries, so they show on the Create Graphs page and can
name a drive in graph titles and thold (`|query_model|`, `|query_serial_no|`);
a drive replaced under the same device name has them updated at the next
re-index.

smartctl must be installed, and Telegraf needs sudo to run it. smartctl
reports every NVMe value graphed here; nvme-cli is only needed for the vendor
specific attributes that `enable_extensions` adds:

```toml
[[inputs.smart]]
  use_sudo = true
  enable_extensions = ["auto-on"]
```

```text
Cmnd_Alias SMARTCTL = /usr/sbin/smartctl
Cmnd_Alias NVME = /usr/sbin/nvme
telegraf ALL=(ALL) NOPASSWD: SMARTCTL, NVME
Defaults!SMARTCTL !logfile, !syslog, !pam_session
Defaults!NVME !logfile, !syslog, !pam_session
```

### OpenTelemetry Host

Use the [hostmetrics Collector example](RECEIVERS.md#send-host-metrics-from-a-linux-collector)
with Device Automation enabled. New OTLP Devices select **OpenTelemetry
Host** unless a Device Rule selects another template. For existing
Devices, assign the template in Data Streams. Allow a poller cycle for
new graphs and send another sample to populate their data sources.

Use cumulative sums for CPU time, disk bytes and interface bytes. The
CPU graph converts milliseconds per second to percent per logical CPU.
Disk I/O uses bytes per second and traffic uses bits per second. Stream
skips points whose aggregation type differs from the data source, so
delta counts cannot produce misleading rates on cumulative graphs.

### OpenConfig gNMI Device

The template of the gNMI Gateways' devices, stored under the **gNMI Gateway**
provider (`openconfig_gnmi`). It is vendor neutral: its data queries read the
OpenConfig classes of the [OpenConfig gNMI catalogue](../catalogue/openconfig_gnmi.json),
so any router or switch that streams those paths graphs the same way, and a
device only gets the graphs of the paths it streams. The graphs share the
colours and legend formats of the Telegraf, OpenTelemetry and Cisco templates
that show the same kind of data.

| Data Query | Class (path) | Indexed by |
|------------|--------------|------------|
| OpenConfig - Interfaces, Interface Multicast and Broadcast | `ifcounters` (`/interfaces/interface/state/counters`) | interface name |
| OpenConfig - Ethernet Errors | `ethernet_counters` (`/interfaces/interface/ethernet/state/counters`) | interface name |
| OpenConfig - CPU | `cpu` (`/system/cpus/cpu/state`) | CPU index, such as `ALL` and each core |
| OpenConfig - Temperature Sensors | `temperature` (`/components/component/state/temperature`) | component name |
| OpenConfig - Power Supplies | `power_supply` (`/components/component/power-supply/state`) | component name |
| OpenConfig - Fans | `fan` (`/components/component/fan/state`) | component name |
| OpenConfig - Optical Channels | `transceiver_channel` (`.../transceiver/physical-channels/channel/state`) | component name and channel |
| OpenConfig - BGP Neighbors | `bgp_neighbor` (`.../bgp/neighbors/neighbor/state`) | network instance, protocol instance and neighbor |
| OpenConfig - BGP Prefixes | `bgp_prefixes` (`.../afi-safis/afi-safi/state/prefixes`) | network instance, protocol instance, neighbor and address family |

Memory (`memory`, `/system/memory/state`) is a single graph. The templates
were checked against Nokia SR Linux, which streams the interface, CPU, memory
and temperature paths; the power supply, fan, optics and BGP graphs follow
the OpenConfig models and still need a device that streams them.

### MariaDB and MySQL servers

The Telegraf MariaDB/MySQL Server template adds about forty graphs to those
of the mysql application query, chosen from what dashboards such as Percona
PMM's MySQL Instance Summary and InnoDB Details show, and about 130 detail
graphs that cover the rest of what the mysql input sends, a data query per
subject. Configure Telegraf's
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
  ## SHOW GLOBAL VARIABLES, for the Configured Limits graphs; Telegraf 1.41
  ## gathers the variables only when interval_slow is set, at most that often
  interval_slow = "1s"
```

Telegraf keeps one "last gathered" time for the variables per
`[[inputs.mysql]]` section, not per server, and reads a section's servers in
parallel, so with several servers in one section the first to finish can
make the others skip their variables and leave gaps in their limit lines.
Give each server its own `[[inputs.mysql]]` section for these graphs.

The MySQL Configured Limits graphs draw usage against the limit the server
is configured with: Connections and max_connections, Open Files and
open_files_limit, the table caches and table_open_cache and
table_definition_cache, the Thread Cache and thread_cache_size, and the
InnoDB Buffer Pool data and innodb_buffer_pool_size. Telegraf sends the
variables as mysql_variables; the plugin stores those six in the mysql
class as variable_<name>, beside the status values, and the rest as they
arrive. An interval_slow longer than the agent interval leaves gaps in the
limit lines, as Boost stores the other samples without them.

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
* The detail graphs read SHOW GLOBAL STATUS wherever it and INNODB_METRICS
  report the same value, as every server sends SHOW GLOBAL STATUS while
  INNODB_METRICS needs the PROCESS privilege, so MariaDB servers get History
  List Length, Deadlocks and Row Lock graphs without it. INNODB_METRICS is
  only graphed for what it alone reports (LRU batches, activity count and
  cached undo slots); its other counters repeat SHOW GLOBAL STATUS and can
  be ignored on Data Streams > All Metrics. Its `buffer_pool_size` is stored
  but not graphed, as MariaDB reports it in pages and MySQL in bytes. The
  session values `last_query_cost`, `stack_usage` and `compression` describe
  Telegraf's own connection and are not graphed.
* Detail graphs of a feature a server does not use, such as the Query Cache,
  thread pool, replicas, semi-sync replication, Galera, encryption or
  userstat's Busy and CPU Time, stay flat at zero. The InnoDB Change Buffer
  and MyRocks graphs only appear where the server reports change buffer
  merges or MyRocks rows. MySQL
  8.0 removed the query cache and MariaDB disables it by default, MariaDB
  11.0 removed the change buffer and MySQL 8.4 disables it by default.
* With `performance_schema = ON` and Telegraf's `gather_table_io_waits`,
  `gather_index_io_waits`, `gather_table_lock_waits`, `gather_event_waits`
  and `gather_file_events_stats`, each table (`server.schema.table`, where server is the
  `server` Telegraf reads, such as `127.0.0.1:3306`) gets Table I/O,
  Table I/O Wait Time, Table Lock Waits and Table Lock Wait Time graphs, each
  index (`server.schema.table.index`; `NONE` is I/O that used no index, and the only
  index Telegraf sends insert, update and delete counts for) Index I/O and
  Index I/O Wait Time, each
  wait instrument (`event_name`) Wait Events and Wait Event Time, and each
  file instrument File I/O Operations, Bytes and Wait Time. Only tables,
  indexes and instruments with a count other than zero get graphs, as most
  are never used. The wait times are seconds waited per second, so 1 is one
  thread waiting all the time. Telegraf's misc file rows repeat the write
  count, so only their time is graphed. `gather_perf_events_statements`
  digests are stored but not graphed: Telegraf sends the 250 slowest seen in
  the last day, a ranking whose members change, so ignore them on Data
  Streams > All Metrics.
* The MariaDB and MySQL counters start again from zero when the server
  restarts, and SHOW GLOBAL STATUS counters also when FLUSH STATUS runs. The
  plugin compares each counter's previous sample with the server's start,
  told by its `uptime` (`uptime_since_flush_status` for SHOW GLOBAL STATUS),
  and stores the first sample after a restart as unknown, so a counter that
  climbs past its old value soon after the restart is not drawn as a spike.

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

#### Leaving tables out of the performance_schema graphs

Some programs create a table per hour, day or run and drop it later, so a
database can hold thousands of them at once: Cacti's Boost keeps
`poller_output_boost_arch_<unix time>` tables and FlowView a
`plugin_flowview_raw_<year day hour>` table per hour. Graphs of such tables
become orphans when the table is dropped. The Table I/O, Index I/O and Table
Lock Waits data queries therefore leave out every table whose name ends in a
stamp of six digits or more, with this `<index_exclude>` regular expression
in their `<stream>` block:

```xml
<index_exclude>_[0-9]{6,}(\.|$)</index_exclude>
```

The expression is matched against the whole index, `server.schema.table`
for tables and `server.schema.table.index` for indexes, so `(\.|$)` ends
the table name. Tables the expression leaves out get no graphs, but their
metrics count as having a template on Data Streams > All Metrics.

To leave out other tables, extend the expression in the three files in
Cacti's `resource/stream_queries` directory, `telegraf_mysql_pfs_table_io.xml`,
`telegraf_mysql_pfs_index_io.xml` and `telegraf_mysql_pfs_table_locks.xml`,
with alternatives separated by `|`. For example, to also leave out the
`audit_log_` tables and every table of a `scratch` schema:

```xml
<index_exclude>_[0-9]{6,}(\.|$)|\.audit_log_|\.scratch\.</index_exclude>
```

The next Stream poller run re-indexes the Devices: the tables that now match
lose their indexes, and their existing graphs become orphans, which you can
delete under Management > Graphs. An upgrade of the plugin copies the
shipped query files over changed ones, so make the change again after an
upgrade, or keep it in Telegraf instead.

Leaving the tables out in Telegraf also spares sending and storing their
values, which matters with thousands of tables. Add a `tagdrop` at the end
of the `[[inputs.mysql]]` section; Table I/O and Index I/O rows name the
table in the `name` tag and Table Lock Waits rows in the `table` tag, and
the values are glob patterns:

```toml
[[inputs.mysql]]
  ## ... the settings above ...

  ## Must come last in the section, after every plain setting
  [inputs.mysql.tagdrop]
    name  = ["plugin_flowview_raw_*", "poller_output_boost_arch_*"]
    table = ["plugin_flowview_raw_*", "poller_output_boost_arch_*"]
```

A tagdrop applies to every measurement of the input, so name only tables
that should not be graphed at all. The plugin's own expression keeps
working with it, and a future release of the plugin will make these
exclusions a setting instead of a file edit.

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
* Each row's **Association** is a status pill, and its Data Template or Data
  Query links to that template or query's edit page.
* **Type** says whether the Graph Template graphs a **Data Query**, one graph
  per index such as each disk or table, or **Data Templates**, one graph per
  Device; the **Type** filter shows one kind. **Class** is the class of
  metrics it shows, linked to Data Streams > Classes. A Data Query matching
  several classes shows its `class_match` pattern. The search also matches
  the class.

![Data Streams > Templates, with each Graph Template's Association](images/templates.png)

**Data Streams > Device Metrics** shows what the received data is used for,
one row per sender, metric and instance. It opens on the first sender whose
Device you may see, as listing every metric is slow on a large system;
choose **All** in the **Device** filter to see them all. The Device filter,
like those of Devices and Data Sources, is Cacti's autocomplete dropdown:
type part of a hostname to find it. Its **Template** filter and column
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

![Data Streams > Device Metrics, showing Graphed and No Graph Template states](images/device-metrics.png)

**Data Streams > All Metrics** lists each metric once, by provider, class and
field, whichever Devices send it, with how many Devices and instances report
it. It opens on the metrics with **No Graph Template**; the **Class** list
offers only the classes, with their counts, of the metrics the Status,
Provider and Search filters leave. Select metrics you
do not want graphed and choose **Ignore**: they become an Ignored Data
Source for every Device of that provider, now and later, until you choose
**Stop Ignoring**. Ignoring changes only how the metric is listed; an
associated Graph Template that stores it still graphs it, and it is then
shown as Graphed. The Devices count links to the metric on Device Metrics.

![Data Streams > All Metrics, listing the metrics no Graph Template uses](images/all-metrics.png)

![Ignoring two metrics from Data Streams > All Metrics](images/all-metrics-ignore.png)

Data Streams > Devices shows, next to each sender's metric count, how many
no Graph Template uses and how many are ignored, each linked to that list
on Device Metrics.

![Data Streams > Devices, with each sender's metric count and how many no Graph Template uses](images/devices.png)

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
  are left out; see [Devices that are also polled](DEVICES.md#devices-that-are-also-polled).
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
  With `<requires_nonzero>on</requires_nonzero>` the field must also have a
  value other than zero, so of a database's many tables and indexes only
  those in use get graphs; an instance that becomes active later gets its
  graphs at the next re-index, and one that already has graphs stays while
  it is reported, so a server restart that zeroes the counters keeps them.
* only instances whose index does not match an `<index_exclude>` regular
  expression, for objects a program creates and drops as it runs: the
  MariaDB/MySQL table and index queries leave out tables whose name ends
  in a date or time stamp of six digits or more (`_[0-9]{6,}`), which stack
  up by the thousands, such as Cacti's Boost archive tables
  (`poller_output_boost_arch_<unix time>`) and FlowView's raw flow tables
  (`plugin_flowview_raw_<year day hour>`).

An input field whose query name is `tag:<name>` stores that tag of each
index in the Device's index cache, as Cacti stores an SNMP query's
descriptive columns: the SMART queries keep each drive's model, serial number,
World Wide Name and capacity, Disk Space each mount's device, file system and
label, Disk I/O each disk's serial number and World Wide ID, the Docker
queries each container's image and version, and Redis its port. A re-index
also runs when a cached tag value no longer matches what the index reports.

Interface queries carry `<overlaps>snmp_interface</overlaps>`: on a Device
that is also polled and already has an SNMP interface query, graph creation
leaves their graphs out (see [Devices that are also polled](DEVICES.md#devices-that-are-also-polled)).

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
derived from stable names, so a rebuilt file imports over an older one. Graph
item hashes are first taken from the shipped `templates/*.xml`, matched by the
data source, graph type and consolidation function each item draws, so adding
an item does not renumber the ones after it. The build stops when a hash the
shipped templates use would no longer be built, as Cacti matches imported
objects by hash; set `ALLOW_REMOVED=1` only when objects were removed on
purpose.
