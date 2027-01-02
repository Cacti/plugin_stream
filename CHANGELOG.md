## ChangeLog

--- Unreleased ---

* issue#109: Copy a Device on a remote Data Collector to it after removing its polled part, when the collector is up, so it no longer checks the Device the old way
* issue#103: Accept a sender before reading its HTTP/HTTPS request, limit the memory a request can use and answer 413 above that, answer 4xx and log a request that is compressed or not in the sender's format, and answer 404 to senders while the plugin is disabled
* issue#103: Answer 503 to HTTP/HTTPS senders while the database is away, and 500 when a request ends in a PHP error
* issue#103: Create at most 25 new Devices from one request, with the setting Maximum New Devices per Request, and those of the other new senders from later ones, and look names up in DNS for at most 5 seconds a minute
* issue#103: Limit the tags stored with a value to 8 KB, those of a Telegraf or gNMI batch to 64 MB and the data source values of a batch to 500,000
* issue#97: Check Device permissions when linking or detaching a sender and when applying Device Rules, without refusing disabled Devices the Hide Disabled Devices setting hides, keep the class summary when the database clock is behind, and report a busy Device when removing its Stream or polled part
* issue#95: Change only classes each Device reports, keep graphs when saving fails, skip data sources that resume while removal waits, and report Device deletion failures
* issue#105: Ask for Cacti's Sites/Devices/Data permission before Delete Device and Remove Polled Part on Data Streams > Devices, and offer them only to a user who has it
* issue#106: Keep an API Key that another gNMI Gateway still uses when a gateway is deleted or its previous key is revoked or expires
* issue#106: Say which gNMI Gateways still use an API Key that was kept, and say a key no longer works only when it was deleted
* issue#106: Say when a rotated gNMI Gateway API Key keeps working because another gateway or a receiver has it, and what ends it
* issue#99: Give a gNMI Gateway the credentials of a device only while the gateway and the device are Enabled, and again once they are Enabled
* issue#99: Refuse a gNMI Gateway registering with a known UUID and another public key, and log it, and log when a rebuilt gateway takes the place of the one its API Key belongs to
* issue#99: Insert a gNMI Gateway that registers itself through the Cacti database Disabled until an administrator Enables it, also after an upgrade from 1.9, which has those without a device wait as well, and narrow the documented database grants to the columns a gateway writes; for an existing database user, follow gnmi/README.md
* issue#99: Give a gNMI Gateway using the Cacti database its API Key only when it registers through stream.php and proves that it holds its key pair, which it now does first, and again until stream.php answers; one of version 1.9 that has not delivered metrics yet needs the updated gateway, or Rotate Key
* issue#99: Always give gNMI Gateways their devices' passwords sealed to their own key, also over HTTPS, and remove the setting Seal gNMI Gateway Device Passwords
* issue#99: Have a gNMI Gateway use the Cacti database with CONTROL_MODE=auto only while stream.php cannot be reached, not when stream.php refuses it
* issue#99: Judge whether a gNMI Gateway is Online by the database's time when another registers with its API Key, so different PHP and database time zones no longer matter
* issue#99: Limit the nesting, tags, paths and size of the metrics a gNMI Gateway makes of one device notification, dropping and logging the excess
* issue#101: Limit the batches a gNMI Gateway caches by size as well as number, with a smaller limit for those held in memory (CACHE_MAX_BYTES, default 1G of compressed batches, and CACHE_MEMORY_MAX_BYTES, default 64M), and count and log what these limits drop; 1G lasts about 70 hours at one full batch a minute and 5.8 hours at one every 5 seconds, and a larger existing cache loses its oldest batches at the upgrade unless CACHE_MAX_BYTES is set larger, or to 0, first
* issue#101: Split a batch a gNMI Gateway cannot deliver after repeated server errors and drop only the metrics that fail while others are taken, so one batch no longer holds back every later one, and wait as long as Retry-After asks
* issue#101: Split a batch Cacti answers 413 or 400 to, so only a metric still refused on its own is dropped instead of the whole batch, and keep a batch of which nothing is taken, trying it ever more rarely, for 20 attempts before counting it as dropped
* issue#101: Have the gNMI Gateway ping a device that has been silent (GNMI_KEEPALIVE_TIME, GNMI_KEEPALIVE_TIMEOUT), so one that vanished is reconnected within minutes rather than staying Streaming for hours
* issue#101: Cut a gNMI Gateway's status text between UTF-8 characters, and report the other devices when the status of one cannot be written to the Cacti database
* issue#101: Keep the gNMI Gateway's wait between reconnects growing for a device that drops each subscription shortly after it starts, and spread the reconnects with jitter
* issue#101: Do not send a batch again and again when the gNMI Gateway cannot delete it from its local database after Cacti took it
* issue#101: Keep the gNMI Gateway's devices when an answer with status 200 is not a configuration from the Stream plugin, rather than stopping every subscription
* feature#92: Add Revoke Previous Key to a gNMI Gateway's page, which ends the previous API Key's 24 hour grace period at once, and register gateways only with their current key

--- 1.9 ---

* issue#92: Look up metrics with source and path tags, as telemetry inputs send, in the OpenConfig gNMI and Cisco catalogues before Telegraf's, so the gNMI cpu class is indexed by its cpu rather than as Telegraf's cpu input
* issue#92: Answer 503 when a batch's Boost values or latest values cannot be written, as process_telegraf() and stream_write_boost() now report a failed write, so senders that resend, such as OTLP/HTTP clients and gNMI Gateways, keep the batch instead of losing RRD history
* issue#92: Make Go a highlighted submit button on every Stream filter, as on Cacti's own pages
* issue#92: Right-align the numeric column headers of a Stream Device's classes over their values
* feature#92: Enable the classes a gNMI Gateway Device subscribes to when they are first seen, whatever the New Classes setting, and let graph automation revisit them
* feature#92: Open a details flyout from each row of Metric Gateways > Devices, with its gateway, credentials, tags, subscribed paths and their metrics, and its Cacti Device
* feature#92: Add gNMI Gateways: a Go service in gnmi/, deployed with Docker Compose beside a MariaDB 13.1 cache, that registers through stream.php with its own API Key (or, opt-in, reads its configuration from the Cacti database), subscribes to the gNMI devices and classes Cacti configures, streams their updates to stream.php in batches as Telegraf JSON, stored under a gNMI Gateway provider (openconfig_gnmi) of its own with the OpenConfig gNMI catalogue's names, and caches batches locally while Cacti is unreachable; any number of gateways can run
* feature#92: Add Metric Gateways > Gateways, where a gateway is added with an API Key of its own and the lines for its .env shown once, its key rotated with a 24 hour grace period, and its status, backlog and devices shown, and Metric Gateways > Devices, filtering every gateway's devices by gateway and status; gateways are admitted only by their own Data Streams API Key, a rebuilt gateway registers again with its key without any password entered again, gateways may register themselves only with Let gNMI Gateways Register Themselves set and then wait Disabled for approval, and a gateway only delivers data for its own devices
* feature#92: Add Metric Gateways > Credentials, profiles of user names and passwords shared by gNMI devices; device passwords are kept encrypted in Cacti (AES-256-GCM) and given only to the device's gateway, readable over HTTPS and otherwise sealed to the gateway's own RSA key, which Cacti seals again whenever a gateway's key or a device's gateway changes, so a device moved to another gateway keeps its password
* feature#92: Show each API Key's Status on Data Streams > API Keys (Active, Expires in D:H:M while a rotated gNMI Gateway key is in its grace period, Expired, or Unused) and when it Expires, and keep keys still in use by Receivers or gateways from being deleted
* feature#92: Show the API Keys of gNMI Gateways on Data Streams > API Keys as Used By their gateway, refuse Refresh and Receivers for them in favour of the gateway's Rotate Key, and warn which gateways are cut off when one is deleted
* feature#92: Put the gNMI Gateway pages in a Metric Gateways menu of their own, directly below Data Streams: Gateways, Devices and Credentials
* feature#92: Add Tags to gNMI Gateways and gNMI Gateway Devices, added to every value of the device as it is received, so Device Rules set the Cacti Device's Site and Location from them, and set them again when a tag a rule reads changes
* feature#92: Remove a gNMI device by having its gateway end the device's subscription, so it stops streaming, then disconnect and confirm before the device is deleted
* feature#92: Add the vendor neutral OpenConfig gNMI Device template, new gNMI Gateway Devices' default, with OpenConfig data queries for interfaces, Ethernet errors and FEC, CPU, memory, temperature, power supplies, fans, optical channels and BGP neighbors and prefixes, in the colours and legend formats of the matching Telegraf, OpenTelemetry and Cisco graphs, and index optical channels, BGP neighbors and BGP prefixes by every key that tells them apart

--- 1.8 ---

* issue#91: List every class of a sender on Data Streams > Devices; GROUP_CONCAT cut the list at 1024 bytes, hiding classes such as mysql and mysql_innodb behind performance_schema classes
* issue#91: Keep each sender's tags on stream_hosts and summarise classes in stream_class_summary, so Device Rules Matching Devices and Classes no longer scan stream_metrics_last for each sender
* issue#91: Register the plugin's pages again when the list changes without a version change, so a new page is not refused with a 401, and open Dashboard Details and drilldowns with reset=true so remembered filters do not hide what the link asks for
* issue#91: Lock each Device while its graphs are created or its classes, data sources or parts are removed, limit removals and class changes to the Devices the user may see, give each new class the Device Rule of the sender that reported it, remove graphs that show both Stream and polled data with either part, and open the Devices details from the keyboard
* issue#91: Format the Records, Classes and Metrics counts on Data Streams > Devices with number_format_i18n(), and explain that Records keeps the latest values of stopped metrics until Keep Latest Metric Values purges them
* issue#91: Load Cacti 1.3's CactiSecureHeaders in the plugin's bootstrap, so the receiver's page (a GET of stream.php) no longer fails with a fatal error
* feature#91: Show Stream data sources that receive nothing while their Device's sender still reports as Orphaned, and remove Orphaned and Silent data sources on Data Streams > Data Sources with their graphs, data query indexes and data queries, filtered by how long they have been silent
* feature#91: Enable or Disable each class a Device reports, on the Device's Manage page and for the Devices a Device Rule matches on its new Classes tab; a Disabled class's metrics still arrive but nothing is collected, new classes follow the matching rule or the New Classes setting, and the upgrade keeps the classes Devices graph Enabled
* feature#91: Link each hostname on Data Streams > Devices to its Device Metrics, show its Active, Silent and Orphaned data sources, open a details flyout on a row click, list Devices whose sender is gone, and remove a Device's Stream part, polled part or the whole Device
* feature#91: Add Orphaned to the Dashboard's data source states and a Stale Data Sources card listing them by age and Device
* feature#91: Add Data Streams > Classes, listing each class with its senders, Devices, metrics and data sources, to Enable or Disable a class on every Device or for new Devices
* feature#91: Split the Device Rule edit page into Device Rule, Classes and Matching Devices tabs, with a search, page size and sortable columns on Classes
* feature#91: Show each Graph Template's Type (Data Query or Data Template) and Class on Data Streams > Templates, with a Type filter, the class in the search, and a link to Data Streams > Classes
* feature#91: Make the Dashboard's Overview, Device Automation and Data Collectors counts links to what they count, add a Silent or Orphaned state to Data Streams > Data Sources and a Device Down filter to Data Streams > Devices
* feature#91: Confirm Purge on Data Streams > Devices in a dialog that says what it deletes and how much, and add a Purge icon per sender that deletes, now, the records of the metrics it stopped sending
* feature#91: Remove Never Received data sources with their graphs on Data Streams > Data Sources, as Orphaned and Silent ones

--- 1.7 ---

* issue#89: Recheck changed Device Templates on the main poller when an upgrade overlaps a running import
* feature#82: Graph OpenTelemetry Host metrics for CPU, memory, uptime, load, disk I/O, filesystems and interfaces
* feature#88: Format each graph legend for what its values mean: percentages with the new Stream - Percent GPRINT preset, counts as Exact Numbers, readings such as degrees, volts and watts with the new Stream - Two Decimals, load averages with Load Average, and rates, bytes and bits with Normal, and give existing graphs their Graph Templates' GPRINT presets when the templates are imported

--- 1.6 ---

* feature#81: Show the last OTLP batch time, accepted and rejected points and reasons on the Receivers page

--- 1.5 ---

* feature#77: Receive OpenTelemetry host and process gauges and sums over OTLP/HTTP JSON with per-Device checks and rejected point counts
* feature#79: Accept a single gzip stream for OTLP/HTTP JSON and limit both the request and its decompressed data to 512 KiB
* feature#80: Provide an OpenTelemetry Collector hostmetrics configuration and a sample request for checking a Receiver

--- 1.4 ---

* issue#64: Keep both receiver services running when they check the database connection after five minutes
* issue#65: Keep the loaded receiver when a reload finds no row for it, redirect the Receivers page with a numeric id only, show names quoted in page messages as text escaped once on every supported Cacti, and end the form validation patterns with \z so a trailing newline fails
* issue#72: Write an unknown value to Boost for each item of a Stream data source that a batch has no value for, so RRDtool no longer refuses every update of a data source whose graphs use a field the sender does not report
* issue#72: Copy new and changed Stream Data Query files into Cacti and import new and changed Device Templates in the background on upgrade, as an install does
* issue#73: Run the upgrade on installs recorded at 1.3, so they receive the Data Queries and Device Templates added since
* issue#75: Index Telegraf's mysql_perf_schema rows by their server and every tag that tells them apart and name lock wait and file fields by their kind, with composite catalogue indexes and field_prefix, so its servers, tables, indexes and events no longer overwrite each other, bound indexes longer than the 191 characters stored with an md5, and catalogue its fields as DERIVE in seconds
* issue#75: Write a metric's template state only when it changes and read only a data query's required fields when checking its indexes, so Devices sending tens of thousands of metrics are looked at in seconds
* issue#76: Escape only the unescaped slashes of a data query's <index_exclude> and <class_match> expressions, let the newest metric's tags fill a data query's input fields, keep metrics of excluded indexes counted as having a template, and store up to 64 KB of tags (a TEXT column, converted from the varchar column of earlier installs) as valid JSON instead of cutting them at 255
* issue#76: Bound the stored tags to the width the install's column actually has, so an install still at 255 characters keeps saving metrics under strict SQL mode, and document one Telegraf [[inputs.mysql]] section per server for the Configured Limits graphs
* feature#72: Add about 130 MariaDB and MySQL detail graphs to the Telegraf MariaDB/MySQL Server Device Template, in 27 data queries by subject, so nearly every SHOW GLOBAL STATUS value Telegraf sends is graphed, and catalogue those values
* feature#75: Graph the performance_schema data Telegraf sends for MariaDB and MySQL: Table I/O, Index I/O, Table Lock Waits, Wait Events and File I/O for each table, index and instrument in use, with a <requires_nonzero> data query option that leaves idle ones out and keeps those with graphs while they are reported
* feature#75: Store the first sample of a MariaDB or MySQL counter after its server restarted, or after FLUSH STATUS, as unknown, told by the server's uptime through the catalogue's restart entry, so counters that start again draw no spikes
* feature#76: Add an <index_exclude> regular expression to Stream Data Queries, and leave tables stamped with a date or time, which stack up by the thousands, such as Cacti's Boost archive tables (poller_output_boost_arch_<time>) and FlowView's raw flow tables (plugin_flowview_raw_<year day hour>), out of the MariaDB/MySQL table, index and lock wait graphs
* feature#76: Add S.M.A.R.T. drive health graphs to the Telegraf Linux Host Device Template from Telegraf's smart input: health check, temperature, power on hours and cycles for every drive, NVMe health and wear (endurance used, available spare), errors and time over temperature, SATA sector health, interface and command errors and raw error rates, and SSD life remaining, and catalogue every smart_device field Telegraf 1.41 sends
* feature#76: Cache each index's identifying tags as data query input fields (SMART drive model, serial number, World Wide Name and capacity; mount device, file system and label; disk serial number and World Wide ID; container image and version; Redis port), and re-index when a cached tag value changes, such as a replaced drive's serial number
* feature#76: Graph static and limit values that Telegraf sends but no template drew: Memory Commit against the commit limit, Memory Detail and Kernel Slab Memory, CPU Count and Uptime, Open File Handles, Asynchronous I/O Requests against aio-max-nr and the Kernel Inode and Dentry Cache, Disk Space Used percent, CPU Frequency against its hardware and governor bounds, and MySQL Configured Limits (connections, open files, table caches, thread cache and buffer pool against their configured sizes), with the catalogue's store_as entry storing the MySQL variables beside the status values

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
