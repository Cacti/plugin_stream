## ChangeLog

--- develop ---

* issue#64: Keep both receiver services running when they check the database connection after five minutes
* issue#65: Keep the loaded receiver when a reload finds no row for it, redirect the Receivers page with a numeric id only, show names quoted in page messages as text escaped once on every supported Cacti, and end the form validation patterns with \z so a trailing newline fails
* feature#72: Add about 130 MariaDB and MySQL detail graphs to the Telegraf MariaDB/MySQL Server Device Template, in 27 data queries by subject, so nearly every SHOW GLOBAL STATUS value Telegraf sends is graphed, and catalogue those values
* issue#72: Write an unknown value to Boost for each item of a Stream data source that a batch has no value for, so RRDtool no longer refuses every update of a data source whose graphs use a field the sender does not report
* issue#72: Copy new and changed Stream Data Query files into Cacti and import new and changed Device Templates in the background on upgrade, as an install does
* issue#73: Run the upgrade on installs recorded at 1.3, so they receive the Data Queries and Device Templates added since
* issue#89: Recheck changed Device Templates on the main poller when an upgrade overlaps a running import
* feature#75: Graph the performance_schema data Telegraf sends for MariaDB and MySQL: Table I/O, Index I/O, Table Lock Waits, Wait Events and File I/O for each table, index and instrument in use, with a <requires_nonzero> data query option that leaves idle ones out and keeps those with graphs while they are reported
* feature#77: Receive OpenTelemetry host and process gauges and sums over OTLP/HTTP JSON with per-Device checks and rejected point counts
* feature#79: Accept a single gzip stream for OTLP/HTTP JSON and limit both the request and its decompressed data to 512 KiB
* feature#80: Provide an OpenTelemetry Collector hostmetrics configuration and a sample request for checking a Receiver
* feature#81: Show the last OTLP batch time, accepted and rejected points and reasons on the Receivers page
* feature#82: Graph OpenTelemetry Host metrics for CPU, memory, uptime, load, disk I/O, filesystems and interfaces
* issue#75: Index Telegraf's mysql_perf_schema rows by their server and every tag that tells them apart and name lock wait and file fields by their kind, with composite catalogue indexes and field_prefix, so its servers, tables, indexes and events no longer overwrite each other, bound indexes longer than the 191 characters stored with an md5, and catalogue its fields as DERIVE in seconds
* issue#75: Write a metric's template state only when it changes and read only a data query's required fields when checking its indexes, so Devices sending tens of thousands of metrics are looked at in seconds
* feature#75: Store the first sample of a MariaDB or MySQL counter after its server restarted, or after FLUSH STATUS, as unknown, told by the server's uptime through the catalogue's restart entry, so counters that start again draw no spikes
* feature#76: Add an <index_exclude> regular expression to Stream Data Queries, and leave tables stamped with a date or time, which stack up by the thousands, such as Cacti's Boost archive tables (poller_output_boost_arch_<time>) and FlowView's raw flow tables (plugin_flowview_raw_<year day hour>), out of the MariaDB/MySQL table, index and lock wait graphs
* feature#76: Add S.M.A.R.T. drive health graphs to the Telegraf Linux Host Device Template from Telegraf's smart input: health check, temperature, power on hours and cycles for every drive, NVMe health and wear (endurance used, available spare), errors and time over temperature, SATA sector health, interface and command errors and raw error rates, and SSD life remaining, and catalogue every smart_device field Telegraf 1.41 sends
* feature#76: Cache each index's identifying tags as data query input fields (SMART drive model, serial number, World Wide Name and capacity; mount device, file system and label; disk serial number and World Wide ID; container image and version; Redis port), and re-index when a cached tag value changes, such as a replaced drive's serial number
* feature#76: Graph static and limit values that Telegraf sends but no template drew: Memory Commit against the commit limit, Memory Detail and Kernel Slab Memory, CPU Count and Uptime, Open File Handles, Asynchronous I/O Requests against aio-max-nr and the Kernel Inode and Dentry Cache, Disk Space Used percent, CPU Frequency against its hardware and governor bounds, and MySQL Configured Limits (connections, open files, table caches, thread cache and buffer pool against their configured sizes), with the catalogue's store_as entry storing the MySQL variables beside the status values
* issue#76: Escape only the unescaped slashes of a data query's <index_exclude> and <class_match> expressions, let the newest metric's tags fill a data query's input fields, keep metrics of excluded indexes counted as having a template, and store up to 64 KB of tags (a TEXT column, converted from the varchar column of earlier installs) as valid JSON instead of cutting them at 255
* issue#76: Bound the stored tags to the width the install's column actually has, so an install still at 255 characters keeps saving metrics under strict SQL mode, and document one Telegraf [[inputs.mysql]] section per server for the Configured Limits graphs
* feature#88: Format each graph legend for what its values mean: percentages with the new Stream - Percent GPRINT preset, counts as Exact Numbers, readings such as degrees, volts and watts with the new Stream - Two Decimals, load averages with Load Average, and rates, bytes and bits with Normal, and give existing graphs their Graph Templates' GPRINT presets when the templates are imported
* feature#91: Show Stream data sources that receive nothing while their Device's sender still reports as Orphaned, and remove Orphaned and Silent data sources on Data Streams > Data Sources with their graphs, data query indexes and data queries, filtered by how long they have been silent
* feature#91: Enable or Disable each class a Device reports, on the Device's Manage page and for the Devices a Device Rule matches on its new Classes tab; a Disabled class's metrics still arrive but nothing is collected, new classes follow the matching rule or the New Classes setting, and the upgrade keeps the classes Devices graph Enabled
* feature#91: Link each hostname on Data Streams > Devices to its Device Metrics, show its Active, Silent and Orphaned data sources, open a details flyout on a row click, list Devices whose sender is gone, and remove a Device's Stream part, polled part or the whole Device
* feature#91: Add Orphaned to the Dashboard's data source states and a Stale Data Sources card listing them by age and Device
* issue#91: List every class of a sender on Data Streams > Devices; GROUP_CONCAT cut the list at 1024 bytes, hiding classes such as mysql and mysql_innodb behind performance_schema classes
* feature#91: Add Data Streams > Classes, listing each class with its senders, Devices, metrics and data sources, to Enable or Disable a class on every Device or for new Devices
* feature#91: Split the Device Rule edit page into Device Rule, Classes and Matching Devices tabs, with a search, page size and sortable columns on Classes
* issue#91: Keep each sender's tags on stream_hosts and summarise classes in stream_class_summary, so Device Rules Matching Devices and Classes no longer scan stream_metrics_last for each sender
* issue#91: Register the plugin's pages again when the list changes without a version change, so a new page is not refused with a 401, and open Dashboard Details and drilldowns with reset=true so remembered filters do not hide what the link asks for
* feature#91: Show each Graph Template's Type (Data Query or Data Template) and Class on Data Streams > Templates, with a Type filter, the class in the search, and a link to Data Streams > Classes
* feature#91: Make the Dashboard's Overview, Device Automation and Data Collectors counts links to what they count, add a Silent or Orphaned state to Data Streams > Data Sources and a Device Down filter to Data Streams > Devices
* issue#91: Lock each Device while its graphs are created or its classes, data sources or parts are removed, limit removals and class changes to the Devices the user may see, give each new class the Device Rule of the sender that reported it, remove graphs that show both Stream and polled data with either part, and open the Devices details from the keyboard
* issue#91: Format the Records, Classes and Metrics counts on Data Streams > Devices with number_format_i18n(), and explain that Records keeps the latest values of stopped metrics until Keep Latest Metric Values purges them
* feature: Add gNMI Gateways: a Go service in gnmi/, deployed with Docker Compose beside a MariaDB 13.1 cache, that registers itself through stream.php with an API Key or through the Cacti database, subscribes to the gNMI devices and classes Cacti configures, streams their updates to stream.php in batches as Telegraf JSON, stored under a gNMI Gateway provider (openconfig_gnmi) of its own with the OpenConfig gNMI catalogue's names, and caches batches locally while Cacti is unreachable; any number of gateways can run
* feature: Add Data Streams > Interface Gateways, listing each registered gateway with its status and backlog and the devices it streams from, and Data Streams > Interface Devices, filtering every gateway's devices by gateway and status; device passwords are sealed to each gateway's RSA key, each gateway is bound to the API Key it first used and to its public key, gateways always need credentials, and a gateway only delivers data for its own devices
* feature: Add Tags to Interface Gateways and Interface Devices, added to every value of the device as it is received, so Device Rules set the Cacti Device's Site and Location from them, and set them again when a tag a rule reads changes
* feature: Remove a gNMI device by having its gateway end the device's subscription, so it stops streaming, then disconnect and confirm before the device is deleted
* feature: Add the vendor neutral OpenConfig gNMI Device template, new gNMI Gateway Devices' default, with OpenConfig data queries for interfaces, Ethernet errors and FEC, CPU, memory, temperature, power supplies, fans, optical channels and BGP neighbors and prefixes, in the colours and legend formats of the matching Telegraf, OpenTelemetry and Cisco graphs, and index optical channels, BGP neighbors and BGP prefixes by every key that tells them apart
* issue: Look up metrics with source and path tags, as telemetry inputs send, in the OpenConfig gNMI and Cisco catalogues before Telegraf's, so the gNMI cpu class is indexed by its cpu rather than as Telegraf's cpu input
* feature#91: Confirm Purge on Data Streams > Devices in a dialog that says what it deletes and how much, and add a Purge icon per sender that deletes, now, the records of the metrics it stopped sending
* feature#91: Remove Never Received data sources with their graphs on Data Streams > Data Sources, as Orphaned and Silent ones
* issue#91: Load Cacti 1.3's CactiSecureHeaders in the plugin's bootstrap, so the receiver's page (a GET of stream.php) no longer fails with a fatal error

--- 1.3 ---

* security#4: Refuse data from unauthenticated senders, never run the receiver service as root, cap the state kept per sender, escape sender supplied names on the Metrics and Devices pages, and reorder Device Rules with a CSRF protected POST
* security#13: Emit the plugin's inline scripts with Cacti's Content Security Policy nonce on the Cacti versions that provide one
* security#23: Move the filter onChange handlers out of inline attributes so the pages work under a Content Security Policy
* security#24: Stop writing MQTT credentials into the receiver debug output
* security#41: Check a Receiver's Allowed Devices before parser lookups and ESPHome discovery changes
* issue#6: Fix the autoload path of the receiver example so it runs as shipped
* issue#31: List Collectd over HTTP as a supported provider
* issue#45: Keep the shipped template hashes when templates are rebuilt, check metrics again after the upgrade, and limit the All Metrics Class filter to the classes the other filters leave
* issue#48: Index sender summaries by provider and host, and count them at most once a minute without APCu, so large installs no longer read millions of rows per sender
* issue#52: Write the INFO compat floor as a bare version so Cacti 1.2 refuses the plugin on releases older than 1.2.32
* issue#54: Rotate the Dashboard ranked list bars through sixteen series colours and give each trend legend chip the colour of its line
* issue#55: Keep the Stream poller and API Keys page working when a database query fails, treating the failed read as an empty list, except that an API Key refresh, receiver change or delete whose receivers cannot be read is refused and leaves the existing key and its receivers in place
* issue#57: Restore the built-in providers on MySQL 8 without replacing custom providers, and keep their enabled state when they are refreshed
* issue#60: Take the upgrade, Device creation and Dashboard snapshot locks in Cacti's process registry so they hold across the nodes of a Galera cluster
* feature#36: Receive Telegraf, collectd, StatsD, Tasmota, Shelly, Zigbee2MQTT, ESPHome, Sparkplug B and Cisco model-driven telemetry over HTTP/HTTPS, MQTT, AMQP and UDP, create Devices with Device Rules, create graphs from the data that arrives, and write the values through Boost, Device status and thold
* feature#39: Add a Receiver Authentication Method (None, API Key, or User Name and Password), API Keys for MQTT receivers, and read-only built-in Providers
* feature#42: Add the Telegraf MariaDB/MySQL Server Device Template with about forty MariaDB and MySQL graphs
* feature#44: Add Stream Availability on the Device form, the All Metrics page with Ignore, the API Keys page, status pills and a reordered Data Streams menu
* feature#51: Add the Data Streams Dashboard on Cacti's Card API with status, coverage, health and trend cards, filtered by Provider and Timespan
* feature#53: Register the Dashboard cards as Intropage panels, list only the providers in use, and wait for the new plugin code to load before running the upgrade
* feature#59: Register the plugin's notifications with Cacti's Administrative Notifications and debounce each one through a single named pattern
