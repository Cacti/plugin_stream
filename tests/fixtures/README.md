# Test fixtures

Example stream payloads used by the template mapping and discovery tests.
Hosts are documentation addresses (192.0.2.0/24) so no test resolves a name.

| File | Source |
|------|--------|
| `telegraf_linux_host.json` | The "Example Output" sections of the Telegraf v1.40.4 READMEs of the cpu, mem, swap, system, processes, kernel, netstat, disk, diskio and net inputs, converted from line protocol to Telegraf's JSON batch format; text fields are dropped and the timestamps aligned |
| `telegraf_statsd.json` | Telegraf v1.40.4 statsd input output for one counter, gauge, timing and set, following the measurement, `metric_type` tag and field names its README and `statsd.go` document |
| `collectd_linux_host.json` | collectd 5.12 write_http JSON for the cpu, load, memory, swap, processes, users, entropy, contextswitch, df, disk and interface plugins, in the layout of `contrib/catalogue/collectd_wire_formats.md`, with values taken from the Telegraf examples where both measure the same thing |
