# Changelog

## Unreleased

- Add Device Templates for Telegraf and collectd Linux hosts and for StatsD applications (native and through Telegraf) in `templates/stream_device_templates.xml`, with 79 Graph Templates and 29 Stream Data Queries in all whose draft files are in `resource/stream_queries` until they move to Cacti's resource directory; Devices created by automation get their template and Device Class.
- Ship the Device Templates as one file per Device Template, `templates/cacti_host_template_<name>.xml` with all its dependencies, as Cacti exports them; upgrades remove the former single `stream_device_templates.xml`. The build also drops the leftover SNMP IP Address input data that Cacti 1.2.x's cacti.sql gives new data templates, which the files used to reference without defining.
- Add Data Streams > Data Sources, which shows when every Stream data source last received a value and whether it is receiving, silent, never received or on a down Device, and hand thold an unknown value for data sources silent for longer than their Device's Stream Device Down Timeout.
- Hand Stream values to plugins that read polled values, such as thold, through Cacti's `poller_output` hook, one sample time at a time, with a Pass Stream Values to Threshold Plugins setting.
- Add a Telegraf Windows Host Device Template (win_perf_counters), and nginx, MySQL, Redis and Docker container data queries on both Telegraf host templates; catalogue the win_perf_counters measurements of Telegraf's sample configuration, and keep only Docker's total rows through a new catalogue class `filter`.
- Add AMQP receivers for Telegraf, collectd and statsd: each consumes its exchange through a durable queue, `cacti.stream.<poller>.<receiver>`, which holds messages for up to 10 minutes while the receiver restarts.
- Add a native statsd server over UDP, HTTPS and MQTT, which aggregates counters, gauges, timers, histograms, distributions and sets per sender like the etsy statsd daemon, stores the catalogued statistics every flush interval (catalogued emitter classes such as Envoy as well), and feeds the StatsD Application Device Template.
- Fix `stream.php` failing on Cacti 1.2.x, which has no `include/global_path.php` and needs its HTML helpers loaded before its languages.
- Write everything a remote Data Collector receives to the main Cacti server, as Cacti's design expects: Boost output, Devices, Device status, data query results and the Stream tables. Offline collectors queue Boost output locally for Cacti's recovery and hold back new Devices. `stream_hosts` records the receiving Data Collector, which the Stream Devices page shows.
- Add Stream Device Rules (Data Streams > Device Rules): matched in sequence by provider, hostname wildcard or regular expression, address network and tag, they set the Device Template, Description, Site, Location, External ID and Down Timeout of new Devices with substitutions, or ignore senders; they can be applied to existing Stream Devices, and replace the Device Tag Detection settings, which upgrades turn into a rule.
- Fix the Stream Devices page failing on senders without tags or classes.
- Mark Stream Devices up or down by how long ago their data arrived, through Cacti's Device status handling, with a Stream Device Down Timeout setting and a per-Device override on the Device form.
- Write received values to Boost (`poller_output_boost`) for the Stream data sources that store them, converted for each data source's RRD type; Stream data sources need On Demand RRD Updating.
- Build the Device Templates with the 1 Minute Collection Data Source Profile and document choosing it on import, because Cacti applies the profile chosen at import time.
- Answer Stream Data Queries through Cacti's `run_data_query` hook, keep their re-index method at None and re-run them from the Stream poller when a Device's instances change.
- Fix the Stream Data input fields, which were attached to the Stream Data (Indexed) input method, and add its provider field.
- Add a data source catalogue (`catalogue/`) of the names, RRD types and units that popular Stream providers publish, with `tests/bin/validate-catalogue.php` to check it.
- Use the MQTT client from Cacti's own Composer dependencies (Cacti 1.2.32 and later) and stop shipping a plugin `composer.json`, `composer.lock` and `vendor/` directory; upgrades remove them. Raise the minimum Cacti version to 1.2.32.
- dev: Batch permission changes in plugin CI and fail the log check when the Cacti log is missing or unreadable.
- Fix the receiver landing page to list Collectd HTTP as supported instead of under development, matching the implemented `process_collectd()` handler.
- dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
- Remove MQTT credentials from receiver debug output (#24).
