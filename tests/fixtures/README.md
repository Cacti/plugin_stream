# Test fixtures

Example stream payloads used by the template mapping and discovery tests.
Hosts are documentation addresses (192.0.2.0/24) so no test resolves a name.

| File | Source |
|------|--------|
| `telegraf_linux_host.json` | The "Example Output" sections of the Telegraf v1.40.4 READMEs of the cpu, mem, swap, system, processes, kernel, netstat, disk, diskio and net inputs, converted from line protocol to Telegraf's JSON batch format; text fields are dropped and the timestamps aligned |
| `telegraf_statsd.json` | Telegraf v1.40.4 statsd input output for one counter, gauge, timing and set, following the measurement, `metric_type` tag and field names its README and `statsd.go` document |
| `telegraf_windows_host.json` | win_perf_counters has no example output; the objects, counters and tags of its v1.40.4 sample configuration (`instance`, `objectname`, `------` for single instance objects) with field names cleaned as `win_perf_counters.go` does, and plausible values |
| `telegraf_apps.json` | The "Example Output" sections of the Telegraf v1.40.4 nginx, redis and docker READMEs, plus the `network=total` and `device=total` rows Docker sends by default (`total_include`), and a mysql metric of SHOW GLOBAL STATUS values plus a mysql_innodb metric of INNODB_METRICS counters, combining the MariaDB 13 and MySQL 8 status variables and the replica and Galera fields the templates read (its README has no example output) |
| `collectd_linux_host.json` | collectd 5.12 write_http JSON for the cpu, load, memory, swap, processes, users, entropy, contextswitch, df, disk and interface plugins, in the layout of `contrib/catalogue/collectd_wire_formats.md`, with values taken from the Telegraf examples where both measure the same thing |
| `telegraf_cisco_mdt.json` | Telegraf v1.40.4 cisco_telemetry_mdt output for an IOS XE switch, an IOS XR router and an NX-OS switch: the `source`, `path` and `subscription` tags, key leaves as tags, `_` and `/` joined field names and aliased measurements as the input's README and `testcases/` show them, with the encoding paths and leaves of `catalogue/cisco_mdt.json` and plausible values |
| `iot/` | IoT MQTT messages; see `iot/README.md` |
