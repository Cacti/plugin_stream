# StatsD semantics for the Stream catalogue

This note records the research behind `catalogue/statsd.json` (statsd lines that
the Stream plugin aggregates itself) and `catalogue/telegraf_statsd.json`
(statsd aggregated by Telegraf and forwarded as JSON).

Sources consulted:

| Source | Version | Files |
|--------|---------|-------|
| [statsd/statsd](https://github.com/statsd/statsd) (etsy statsd) | 0.10.2, commit `f7157b8` (2025-05-20) | `stats.js`, `lib/process_metrics.js`, `lib/helpers.js`, `backends/graphite.js`, `exampleConfig.js`, `docs/metric_types.md` |
| [influxdata/telegraf](https://github.com/influxdata/telegraf) `plugins/inputs/statsd` | v1.40.4 (identical to master `3da25a5`, 2026-12-03) | `README.md`, `sample.conf`, `statsd.go`, `running_stats.go`, `statsd_test.go`, `plugins/serializers/json/json.go` |
| Datadog DogStatsD docs | 2026-12 | [metric submission](https://docs.datadoghq.com/metrics/custom_metrics/dogstatsd_metrics_submission/), [datagram format](https://docs.datadoghq.com/extend/dogstatsd/datagram_shell/), [distributions](https://docs.datadoghq.com/metrics/distributions/) |

Line numbers below refer to those versions.

## a. etsy statsd flush semantics

### Parsing

* A packet holds one metric per line; each line is `key:value|type[|@rate]`,
  with optional DogStatsD tags after `|#` that statsd folds into the key as
  `;tag=value` (`stats.js:256-267`). Extra colons give several values for one
  key (`stats.js:261-262`, loop at `:281`).
* Keys are sanitised: whitespace to `_`, `/` to `-`, anything outside
  `[a-zA-Z_\-0-9.;=]` removed (`stats.js:164-172`).
* Validation (`lib/helpers.js:27-56`): a type is required, a sample rate must
  be `@<non negative number>`, gauges and counters need a number, timers need a
  number `>= 0`, sets accept anything.
* Types (`stats.js:294-321`): `ms` timer, `g` gauge, `s` set; **everything
  else, including `h` and `d`, takes the counter branch**. etsy statsd has no
  histogram or distribution type.

### Sample rate

`sampleRate` is parsed from `@<rate>` (`stats.js:282-292`).

* Counter: `counters[key] += value * (1 / sampleRate)` (`stats.js:317-321`), a
  float.
* Timer: the value is stored once, `timer_counters[key] += 1 / sampleRate`
  (`stats.js:295-301`). Only `count` and `count_ps` are scaled; `lower`,
  `upper`, `mean`, `sum` and the percentiles use the received values only.
* Gauge and set: sample rate ignored (`stats.js:302-316`).

### Counters

* `process_metrics.js:15-20`: `counter_rates[key] = value / (flushInterval / 1000)`.
* Graphite backend (`backends/graphite.js:187-202`): with `legacyNamespace`
  (default `true`, `:283`) it sends `stats.<name>` = rate and
  `stats_counts.<name>` = count; otherwise
  `stats.counters.<name>.rate` and `stats.counters.<name>.count`
  (`:289-316`). `flush_counts` (default `true`, `:329`) controls the count.
* After every flush the counter is reset to 0, or deleted with
  `deleteCounters` (`stats.js:94-107`).

So the derived fields are **`count`** (events in the flush interval) and
**`rate`** (events per second).

### Timers

`lib/process_metrics.js:22-136` sorts the values and computes:

| Field | Source line | Meaning |
|-------|-------------|---------|
| `count` | `:97` | `timer_counters[key]`, samples scaled by 1/rate |
| `count_ps` | `:98` | `count / (flushInterval / 1000)` |
| `lower` / `upper` | `:95-96` | min / max |
| `mean` | `:83`, `:101` | `sum / count of received values` |
| `median` | `:90-91`, `:102` | middle value, mean of the two middle values for even counts |
| `std` | `:85-94` | population standard deviation (`/ count`) |
| `sum` / `sum_squares` | `:81-82`, `:99-100` | of the received values |
| `count_<p>`, `mean_<p>`, `upper_<p>`, `sum_<p>`, `sum_squares_<p>` | `:48-79` | for each `percentThreshold` (default `90`, `stats.js:447-450`); `numInThreshold = round(p/100 * count)`, skipped when it is 0; `.` in `p` becomes `_` (`99.9` gives `upper_99_9`), a negative `p` gives `lower_top<p>` etc. |
| `histogram.bin_<limit>` | `:104-127` | only when `config.histogram` matches the key; absolute frequency per bin, values above the last limit dropped |

An idle timer sends `count = count_ps = 0` only (`:129-133`).
`calculatedTimerMetrics` can restrict the list (`:147-162`,
`exampleConfig.js:75-77`). Graphite names them `stats.timers.<name>.<field>`
(`backends/graphite.js:206-219`). The timer is emptied after every flush or
deleted with `deleteTimers` (`stats.js:110-120`).

### Gauges

* `stats.js:302-311`: a value that starts with `+` or `-` is **added** to the
  kept value if the gauge exists, otherwise it replaces it. A negative gauge
  therefore has to be set by sending `0` first (`docs/metric_types.md:87-98`).
* Gauges are never reset; the last value is sent every flush
  (`docs/metric_types.md:84-85`). With `deleteGauges` a gauge is deleted after
  `gaugesMaxTTL` (default 1) flushes without an update (`stats.js:132-143`,
  `:192-198`).
* Graphite: `stats.gauges.<name>` (`backends/graphite.js:223-225`).

### Sets

`stats.js:312-316` inserts the value into a set; the flush sends
`stats.sets.<name>.count` = number of unique values (`backends/graphite.js:228-230`),
and the set is emptied or, with `deleteSets`, deleted (`stats.js:122-130`).

### Idle metrics

`deleteIdleStats` turns on `deleteCounters`, `deleteTimers`, `deleteSets` and
`deleteGauges` unless they are set individually (`stats.js:200-206`;
`exampleConfig.js:61-68`). Without them idle counters, timers and sets are sent
as 0 and gauges repeat their last value; with them nothing is sent, which an
RRD file records as unknown.

statsd also counts its own `statsd.bad_lines_seen`, `statsd.packets_received`,
`statsd.metrics_received` and gauge `statsd.timestamp_lag`
(`stats.js:213-225`, `:73-75`); these are never forwarded by the repeater
backend and are not catalogued.

### DogStatsD histogram and distribution

DogStatsD adds `h` and `d`. A histogram is aggregated per flush by the agent
into `.count`, `.avg`, `.median`, `.max` and `.95percentile`; `.count` is a
count corrected by the sample rate, the other statistics are gauges. A
distribution sends every value to the server, which computes global
percentiles (p50, p75, p90, p95, p99); its values are counted `1/rate` times.
The Stream plugin cannot aggregate across receivers, so it summarises `h` like
`ms` (`statsd_histogram`) and `d` like `ms` with percentiles 90, 95 and 99
(`statsd_distribution`), using the etsy field names.

### Example native payload

```text
gorets:1|c|@0.1
gorets:1|c|@0.1
gorets:1|c|@0.1
gorets:2|c
glork:1|ms
glork:11|ms
glork:1|ms
glork:1|ms
glork:1|ms
gaugor:333|g
gaugor:-10|g
gaugor:+4|g
uniques:765|s
uniques:765|s
uniques:766|s
api.latency:12.5|h|#endpoint:checkout
api.latency:250|d|#endpoint:checkout
```

With a 10 second flush interval the plugin stores:

| class | instance | fields |
|-------|----------|--------|
| `statsd_counter` | `gorets` | `count` 32, `rate` 3.2 |
| `statsd_timer` | `glork` | `count` 5, `count_ps` 0.5, `lower` 1, `upper` 11, `mean` 3, `median` 1, `std` 4, `sum` 15, `sum_squares` 125, `count_90` 5, `mean_90` 3, `upper_90` 11, `sum_90` 15, `sum_squares_90` 125 |
| `statsd_gauge` | `gaugor` | `value` 327 |
| `statsd_set` | `uniques` | `count` 2 |
| `statsd_histogram` | `api.latency` (tag `endpoint=checkout`) | `count` 1, `mean` 12.5, ... |
| `statsd_distribution` | `api.latency` (tag `endpoint=checkout`) | `count` 1, `mean` 250, ... |

## b. Telegraf inputs.statsd

### Type tag

Every metric gets the tag **`metric_type`** with value `counter`, `gauge`,
`set`, `timing` (`|ms`), `histogram` (`|h`) or `distribution` (`|d`)
(`statsd.go:727-748`; README "Meta: tags: `metric_type=<gauge|set|counter|timing|histogram>`",
`README.md:207`, which omits `distribution`). Statsd tags are merged after it
(`statsd.go:749-751`). The plugin must choose the class from
`tags.metric_type`.

### Measurement and field names

* `parseName` (`statsd.go:772-811`): Influx style tags after commas in the
  bucket become tags; the name goes through the graphite parser with
  `metric_separator` (default `_`, `statsd.go:39`, `:274-276`) and the default
  template `measurement*` (`plugins/parsers/graphite/parser.go:39`), so
  `users.current` becomes measurement `users_current` (test:
  `test.timing` is asserted as `test_timing`, `statsd_test.go:761`). Templates
  may also set a field name; otherwise the field is `value`
  (`statsd.go:37`, `:807-809`). `convert_names` and `sanitize_name_method`
  change the name further (`:788-806`).
* Counter: field `value`, int64 (`statsd.go:705-720`, `:879-896`), float64 with
  `float_counters` (`:397-401`). The sample rate divides the integer value and
  truncates: `int64(float64(v) / samplerate)` (`:717-719`).
* Gauge: field `value`, float64; `+n`/`-n` add to the cached value
  (`:897-917`); a leading `+`/`-` is only accepted for gauges and counters (`:688-695`).
* Set: field `value` = number of unique values, int64 or float64 with
  `float_sets` (`:408-421`).
* Timing and histogram (`:345-376`, both handled by `case "ms", "h"` at
  `:851-878`): fields `mean`, `median`, `stddev`, `sum`, `upper`, `lower`,
  `count` (int64, float64 with `float_timings`) and `<p>_percentile` for each
  entry of `percentiles` (`:366-369`, formatted with `%v`, so `90_percentile`,
  `99.9_percentile`). With a template field name each is prefixed
  `<field>_` (`:351-354`). The sample rate repeats the value
  `int(1/samplerate)` times (`:869-874`), so `count` **and** `sum` are scaled.
  `stddev` is the population standard deviation (`running_stats.go:114-120`)
  although the README calls it "sample"; `median` uses at most the 1000
  most recent values (`running_stats.go:10`, `:100-112`); percentiles are
  nearest rank over at most `percentile_limit` values
  (`running_stats.go:138-150`).
* Percentiles: the struct has **no default** (`statsd.go:1068-1083`); the
  sample configuration written by `telegraf config` sets
  `[50.0, 90.0, 99.0, 99.9, 99.95, 100.0]` (`sample.conf:38`,
  `README.md:70`). The catalogue lists those six.
* Distribution: only when `datadog_extensions` **and**
  `datadog_distributions` are true (`:842-850`); otherwise `|d` lines are
  dropped silently. Each sample is emitted as its own metric with field
  `value` (`:334-343`).
* Accepted types are `g c s ms h d` (`:680-685`); anything else is a parse
  error.

### DogStatsD extensions

`datadog_extensions` (default false) strips `|#tag:v,...` segments and parses
them as tags (`:618-638`); the optional `|c:<container>` is kept as tag
`container` only with `datadog_keep_container_tag`. Without
`datadog_extensions`, a `|#...` segment is taken as a malformed sample rate and
ignored with a debug message (`:663-677`), so the tags are lost. Service checks
(`_sc|...`) become measurement `statsd_service_check` with field `status`
(`README.md:256-287`).

### delete_* defaults

`delete_gauges`, `delete_counters`, `delete_sets` and `delete_timings` all
default to **true** (`statsd.go:1076-1079`, `sample.conf:24-30`). In
`Gather` the caches are replaced after each interval when the option is set
(`:377-379`, `:388-390`, `:404-406`, `:423-425`).

| Type | `delete_*` = true (default) | `delete_*` = false |
|------|-----------------------------|--------------------|
| counter `value` | sum of increments in the Telegraf interval; absent when idle | running total since Telegraf started |
| gauge `value` | last value of the interval; absent when idle; a `+n` after deletion starts from 0 | last value, re-sent every interval |
| set `value` | unique values in the interval | unique values since start |
| timing statistics | over the interval | over everything since start |

`max_ttl` drops cached metrics that have not been updated
(`statsd.go:1024-1047`). `enable_aggregation_temporality` adds the tag
`temporality=delta|cumulative` to counters (`:731-737`) and a string field
`start_time` to every metric.

### Example Telegraf JSON

Telegraf `outputs.mqtt`, `outputs.amqp` or `outputs.http` with
`data_format = "json"` (json serializer: `fields`, `name`, `tags`,
`timestamp`, `plugins/serializers/json/json.go:114-121`), same input lines as
above, `percentiles = [90.0]`, `datadog_extensions = true`,
`datadog_distributions = true`:

```json
{"fields":{"value":32},"name":"gorets","tags":{"host":"web1","metric_type":"counter"},"timestamp":1765000000}
{"fields":{"value":327},"name":"gaugor","tags":{"host":"web1","metric_type":"gauge"},"timestamp":1765000000}
{"fields":{"value":2},"name":"uniques","tags":{"host":"web1","metric_type":"set"},"timestamp":1765000000}
{"fields":{"90_percentile":11,"count":5,"lower":1,"mean":3,"median":1,"stddev":4,"sum":15,"upper":11},"name":"glork","tags":{"host":"web1","metric_type":"timing"},"timestamp":1765000000}
{"fields":{"90_percentile":12.5,"count":1,"lower":12.5,"mean":12.5,"median":12.5,"stddev":0,"sum":12.5,"upper":12.5},"name":"api_latency","tags":{"endpoint":"checkout","host":"web1","metric_type":"histogram"},"timestamp":1765000000}
{"fields":{"value":250},"name":"api_latency","tags":{"endpoint":"checkout","host":"web1","metric_type":"distribution"},"timestamp":1765000000}
```

The timing values match `TestParse_Timings` (`statsd_test.go:727-761`).
When an output sends a batch the serializer wraps the list in `{"metrics":[...]}` (`plugins/serializers/json/README.md:66-71`).

## c. RRD data source types

| Derived statistic | Native (plugin aggregates) | Telegraf (defaults) | Reason |
|-------------------|----------------------------|---------------------|--------|
| counter `count` | `ABSOLUTE` | `value` `ABSOLUTE` | a count reset after every report; RRDtool divides by the elapsed time and stores events per second independent of the flush interval |
| counter `rate` | `GAUGE` | n/a | already per second |
| counter, Telegraf `delete_counters = false` | n/a | `value` `DERIVE`, min 0 | running total that restarts at 0 when Telegraf restarts; a `-n` decrement can make it fall, which `DERIVE` with min 0 drops as unknown |
| gauge `value` | `GAUGE` | `GAUGE` | point in time |
| set `count` / `value` | `GAUGE` | `GAUGE` | number of unique items; resetting, but not additive across intervals, so not a rate |
| timer `count`, `count_<p>` | `ABSOLUTE` | `count` `ABSOLUTE` (`DERIVE` with `delete_timings = false`) | events per interval |
| timer `count_ps` | `GAUGE` | n/a | already per second |
| `lower`, `upper`, `mean`, `median`, `std`/`stddev`, `sum`, `sum_squares`, `mean_<p>`, `upper_<p>`, `sum_<p>`, `sum_squares_<p>`, `<p>_percentile` | `GAUGE` | `GAUGE` | statistics of the interval's sample |
| distribution (Telegraf) `value` | n/a | `GAUGE` | one raw sample per metric; better summarised like `statsd_distribution` |

Trade-offs:

* **ABSOLUTE vs GAUGE for per interval counts.** `GAUGE` keeps "events per
  flush" and graphs the number that was sent, but it is only meaningful while
  the flush interval equals the RRD step, and consolidation averages it.
  `ABSOLUTE` stores events per second, which survives any step, matches
  `rate`, and turns into totals with `rrdtool` `TOTAL`. The catalogue uses
  `ABSOLUTE`, following `catalogue/README.md`. Storing both `count` and `rate`
  is redundant; templates may choose either.
* **Idle intervals.** Native `deleteCounters` and Telegraf's default
  `delete_counters = true` send nothing for an idle counter, so the RRD gets
  unknown instead of 0. The plugin should write 0 for idle counters and timers
  unless the user asked for the delete behaviour.
* **sum** is additive like `count`, but it is catalogued as `GAUGE` so that it
  keeps the unit of the samples (milliseconds per flush); with an `ABSOLUTE`
  `sum` RRDtool would store milliseconds of timed work per second.
* **Sample rate.** Native counters keep fractional counts; Telegraf truncates
  `value/rate` to an integer and repeats timing samples `int(1/rate)` times,
  so Telegraf `sum` is scaled while etsy `sum` is not.

## Emitters

Emitter classes in `statsd.json` describe metrics whose names the emitter
documents. The class is a dot separated prefix of the metric name; the field is
the rest of the name plus the derived statistic (`<leaf>.count` for counters
and sets, `<leaf>.count|mean|median|upper|upper_90` for timers, histograms and
distributions, `<leaf>` for gauges). When `index` is set and no tag of that
name arrives, the text between the class and the field is the instance.

| Emitter | Classes | Source |
|---------|---------|--------|
| Apache Airflow 2.10 | `airflow`, `airflow.scheduler`, `airflow.executor`, `airflow.pool`, `airflow.dag_processing`, `airflow.dagrun`, `airflow.task`, `airflow.ti`, `airflow.triggers`, `airflow.dataset` | [metrics.rst](https://github.com/apache/airflow/blob/v2-10-stable/docs/apache-airflow/administration-and-deployment/logging-monitoring/metrics.rst) (Counters, Gauges, Timers tables); per pool/DAG/task names use the tagged form (`statsd_datadog_enabled`) |
| Envoy | `envoy.cluster`, `envoy.http`, `envoy.listener`, `envoy.server` | statsd sink sends counters as deltas `|c`, gauges `|g`, histograms `|ms` (percent histograms `|h`), default prefix `envoy` (`source/extensions/stat_sinks/common/statsd/statsd.cc:86-162`, `statsd.h:28`); stat names from `cluster_stats.rst`, `http_conn_man/stats.rst`, `listeners/stats.rst`, `observability/statistics.rst` |
| Kong Gateway | `kong.service`, `kong.global.unmatched`, `kong.shdict` | default metrics and stat types in `kong/plugins/statsd/schema.lua:31-127` (`request_size`/`response_size` are counters of bytes), names in `log.lua:149-266`, `:380-425`; per status and per consumer counters are not catalogued because they carry two variable segments |
| Gunicorn | `gunicorn`, `gunicorn.request.status` | `docs/content/instrumentation.md:23-31`, `gunicorn/instrument/statsd.py:47-130`, `gunicorn/arbiter.py:708-724` |
| Sidekiq Pro / Enterprise | `sidekiq.jobs`, `sidekiq.batch`, `sidekiq.batches`, `sidekiq`, `sidekiq.queue` | wiki Pro-Metrics and Ent-Historical-Metrics; Enterprise history types are not documented and are marked `inferred` |

Not catalogued: HAProxy and PgBouncer have no statsd output; GitLab and
Celery/Flower expose Prometheus rather than statsd; django-statsd and
Graphite carbon do not publish a fixed metric list.
