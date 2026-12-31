# Devices

How senders become Cacti Devices, how their status is worked out, and how
telemetry attaches to Devices that Cacti already polls.

## Contents

* [Device Rules](#device-rules)
* [Device status](#device-status)
  * [Disabled Stream Devices](#disabled-stream-devices)
* [Classes and stale data](#classes-and-stale-data)
  * [Classes](#classes)
  * [Orphaned and silent data sources](#orphaned-and-silent-data-sources)
  * [Purging the latest values of stopped metrics](#purging-the-latest-values-of-stopped-metrics)
  * [Device details](#device-details)
  * [Removing part of a Device](#removing-part-of-a-device)
* [Devices that are also polled](#devices-that-are-also-polled)
  * [What stays the same](#what-stays-the-same)
  * [How a sender finds its Device](#how-a-sender-finds-its-device)
  * [When several Devices match](#when-several-devices-match)
  * [What the Device gets](#what-the-device-gets)
  * [Linking and detaching by hand](#linking-and-detaching-by-hand)
  * [Telemetry that goes silent](#telemetry-that-goes-silent)
  * [States on Data Streams > Devices](#states-on-data-streams--devices)
  * [Data Collectors](#data-collectors)
  * [Example](#example)
  * [Moving from a Stream Device](#moving-from-a-stream-device)

## Device Rules

**Data Streams > Device Rules** decides how a new sender becomes a Cacti
Device when Device Automation is on. Rules are checked in sequence, and the
first enabled rule that matches wins. A sender that matches no rule gets its
provider's Device Template and Cacti's defaults.

A rule can match on these conditions; every condition that is set must hold:

* **Provider** - telegraf, collectd and so on, over any transport.
* **Hostname** - a wildcard (`web-*`) or a case-insensitive regular
  expression (`^(nyc|lon)-r(\d+)-`).
* **Address Networks** - addresses and CIDR networks, IPv4 or IPv6. For
  HTTPS this is the address the data came from. MQTT and AMQP only reveal
  their broker, so the hostname is resolved instead.
* **Tag** - a tag name, and optionally a regular expression for its value.

A rule can ignore matching senders: no Device is created, but their data
still shows under Data Streams. It can attach them to an existing polled
Device found by hostname, description or SNMP system name (see
[Devices that are also polled](#devices-that-are-also-polled)); when no
Device matches, a new one is created as the rule says. Otherwise it sets the new Device's Device
Template (and with it the Device Class), Description, Site, Location,
External ID and Stream Device Down Timeout. A new Site name creates the
Site. Text values can use these substitutions:

| Substitution | Value |
|--------------|-------|
| `\|host\|` | the hostname the sender reports |
| `\|host:N\|` | the Nth capture of the hostname pattern; each wildcard `*` or `?` is a capture |
| `\|address\|` | the sender's address |
| `\|provider\|` | the provider name |
| `\|tag:name\|` | the value of a tag |

For example, the pattern `^(nyc|lon)-r(\d+)-` with Site `|host:1|` and
Location `Rack |host:2|` puts `nyc-r12-web01` in Site `nyc`, Location
`Rack 12`. The hostname tags Telegraf uses for the Device (`host`,
`agent_host`, `hostname`) are available as `|host|`, not as tags.

The edit page has three tabs. **Device Rule**, the one it opens on, is the
rule's form. **Classes** lists the classes that the senders the rule matches
report, and which of them the rule Enables or Disables on their Devices (see
[Classes](#classes)), with a search, a page size and sortable columns.
**Matching Devices** lists the senders already reporting that the rule
matches, and what their Devices would get, a page at a time, with a search on the
sender's hostname or address. The rule's form shows only on its own tab. Rules apply when Devices are created. To bring
existing Stream Devices in line, select rules and choose **Apply to Existing
Stream Devices**. It changes the Devices whose first matching rule is one of
those selected, and overwrites the values the rule sets, including values
edited by hand. Ignore rules never change existing Devices.

Earlier versions set Site, Location and External ID from the **Device Tag
Detection** settings. Upgrading turns those settings into an equivalent
catch-all rule. An install, or an upgrade, with no rules gets the **Default
Device Rule** described under [Installation](../README.md#installation).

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

### Disabled Stream Devices

As for any Cacti Device, a disabled Stream Device collects nothing:
receivers discard its values instead of writing them to Boost or handing
them to thold. Its sender may still be reporting, so the plugin keeps track:

* **Data Streams > Devices** shows **Disabled, Still Receiving** while values
  keep arriving within the Stream Device Down Timeout. The hover text says how
  many were discarded and when the last one came. The **Disabled, Still
  Receiving** filter lists these Devices.
* **Data Streams > Data Sources** shows its data sources as **Device
  Disabled**.
* The Cacti log notes once a day per Device that its sender still reports.

Enable the Device to collect again, or stop the sender, or ignore it with a
Device Rule and delete the Device.

## Classes and stale data

### Classes

A sender reports its metrics in classes, such as `cpu`, `disk` or
`mysql_perf_schema`. Each class a Device's senders report is **Enabled** or
**Disabled** on that Device:

* An Enabled class gets its graphs, data sources and data query indexes as
  its data arrives, as [Graphs follow the data](TEMPLATES.md#graphs-follow-the-data)
  describes.
* The metrics of a Disabled class still arrive and show on Data Streams >
  Device Metrics, but nothing is collected from them: no graphs, data
  sources or data query indexes are created, and their values are not
  written to the RRD files.

The **Manage** icon (the cog) of a Device on Data Streams > Devices lists
its classes with their metrics, data sources and graphs. Select classes and
choose **Enable** or **Disable**:

* Enabling has the next Stream poller cycle create the class's graphs and
  data sources.
* Disabling, after a confirmation, removes the class's graphs and data
  sources, and the Stream Data Queries that only list it, with their index
  cache. If you Enable the class again, its graphs are created again.

A class first seen on a Device takes the state that the first Device Rule
matching the sender that reported it gives it. When several senders of a
Device report a class their rules decide differently, Enabled wins. When no rule decides the class, it takes the
state set for every Device on **Data Streams > Classes**, else the **New
Classes** setting under Settings > Stream, which Disables new classes until
they are Enabled. On a rule's **Classes** tab, select classes and choose:

| Action | Effect |
|--------|--------|
| Enable for New Devices / Disable for New Devices | The state the class takes when it is first seen on a Device the rule matches |
| Enable for New and Matching Devices / Disable for New and Matching Devices | That, and the state of the class on every Device the rule matches now; Disabling removes their graphs and data sources |
| Use the New Classes Setting | The rule no longer decides the class |

The upgrade that adds classes Enables, once, the classes each Device's Stream
data sources use, so Devices keep collecting what they graph, and Disables
the other classes they report.

#### The Classes page

**Data Streams > Classes** lists each class once per Provider, with the
senders and Devices that report it, its metrics and fields, how many metrics
a Graph Template uses, its data sources, and on how many Devices it is
Enabled and Disabled. Filter by search, Provider, Device and state:
Enabled on Every Device, Disabled on Every Device, Enabled on Some Devices,
With Data Sources, Not Graphed or No Device. A class links to its Device Metrics,
and its sender count to Data Streams > Devices for that class. The list is
built from a summary the Stream poller refreshes every five minutes. Select
classes and choose:

| Action | Effect |
|--------|--------|
| Enable on Every Device / Disable on Every Device | The state of the class on every Device that reports it now; Disabling removes their graphs and data sources, after a confirmation |
| Enable for New Devices / Disable for New Devices | The state the class takes when a Device first reports it and no Device Rule decides it |
| Use the New Classes Setting | Clears that, so the New Classes setting decides again |

So the state of a new class comes from, in order: the first matching Device
Rule, the Classes page, the New Classes setting.

### Orphaned and silent data sources

**Data Streams > Data Sources** gives each Stream data source one state:

| State | Meaning |
|-------|---------|
| **Receiving** | A value arrived within its Device's Stream Device Down Timeout |
| **Orphaned** | Nothing for longer than the timeout, while the Device's sender still reports |
| **Silent** | Nothing for longer than the timeout, and the sender stopped reporting too |
| **Never Received** | No value has ever been written to it |
| **Device Down** | Its Device is down |
| **Device Disabled** | Its Device is disabled, so its values are discarded |

**Never Received** is normal for a minute or two after a data source is
created, until its first value arrives. If it stays, the data source cannot
match anything the sender reports:

* Its creation did not finish, so it has no RRD file. Cacti's Data Sources
  page shows it without a Data Source Path, and Boost never writes to it.
  An interrupted graph creation leaves data sources like this.
* Its index no longer matches the sender's. A Stream Data Query changed how
  it indexes, for example from a disk's device name to its mount point,
  after the data source was created, so its instance never reports again.
* It was created from a metric that stopped before Stream began recording
  when each data source receives a value.

Select Never Received data sources that stay, and remove them as below.

A Stream data source that has received no value for longer than its Device's
Stream Device Down Timeout is:

* **Orphaned** while the Device's sender still reports. The sender stopped
  sending that class or instance, for example after `performance_schema`
  was turned off on a MariaDB server, or a table or disk went away.
* **Silent** when the sender stopped reporting too. A Stream Device whose
  sender stopped is down, and its data sources show as **Device Down**.

On **Data Streams > Data Sources**, the **State** filter lists them, each
state or both with **Silent or Orphaned**, which the Dashboard's Overview
count of them opens. **Silent For** narrows them to those silent for over an hour, a day or a week,
or to those whose metrics have already been purged from Device Metrics (Keep
Latest Metric Values). Only Orphaned, Silent and Never Received data sources
can be selected; the state is checked again before anything is removed.
Choose:

* **Remove Graphs and Data Sources** - removes them, the graphs that use
  them, and the data query indexes they leave unused.
* **Remove Graphs, Data Sources and Data Queries** - also removes a Stream
  Data Query from its Device once none of its data sources are left.

The latest values of the removed instances that stopped arriving are deleted
too, so the data query does not list them again. If their metrics return to
an Enabled class, Stream creates their graphs again.

Data Streams > Devices shows each Device's **Active**, **Silent** and
**Orphaned** data sources, each linked to Data Sources. Senders that have not
reported for a week drop off the list; when Devices still have Stream data
sources without a sender, a notice above the list links to the **Sender
Gone, Data Sources Left** Collector State, which lists those Devices. The
**Stale Data Sources** card of the Dashboard counts them by age and lists the
Devices with the most.

### Purging the latest values of stopped metrics

Data Streams > Devices keeps the latest value of each metric a sender
reports, its **Records**, and keeps those of metrics that stop arriving until
**Keep Latest Metric Values** (Settings > Stream) purges them. The Stream
poller purges them every minute. Two choices purge them sooner, each after a
dialog that says what is deleted and how many records:

* **Purge**, beside Go and Clear, deletes every sender's records older than
  Keep Latest Metric Values now.
* The eraser icon in a sender's Actions deletes, now, the records of the
  metrics that sender stopped sending: those not received for longer than its
  Device's Stream Device Down Timeout, such as every `performance_schema`
  class after it is turned off. Its Records count drops at once.

Graphs, data sources and RRD files are not changed, and a metric that
arrives again is listed again. Remove Orphaned data sources on Data Streams
> Data Sources.

### Device details

On Data Streams > Devices, the hostname links to the sender's Device
Metrics. A click anywhere else on the row opens the Device's details at the
right edge of the page: the sender and its Device, its data sources by state,
its classes with their state, metrics, data sources and graphs, and links to
its Device Metrics, Data Sources, Manage page and Device. From the keyboard,
Tab to a row and press Enter or Space. Escape or the close button closes it,
and returns the focus to the row.

### Removing part of a Device

The Manage page of a Device removes, after a confirmation:

| Choice | Offered for | Removes | Keeps |
|--------|-------------|---------|-------|
| **Remove Stream Part** | Polled Devices with senders or Stream data | Stream graphs, data sources, Stream Data Queries with their index cache and Stream Graph Templates; the senders are detached | The polled graphs, data sources and data queries, which Cacti keeps polling |
| **Remove Polled Part** | Polled Devices with senders | The graphs, data sources and data queries Cacti's poller collects, and the other Graph Templates; the Device becomes a Stream Device | The Stream part, fed by its senders |
| **Delete Device** | Every Device | The Device with all its graphs and data sources | Nothing |

**Remove Polled Part** and **Delete Device** remove what Cacti itself
manages, so they are offered only to users who also have the
**Sites/Devices/Data** permission of Cacti's own Devices page.

A detached sender is never attached to the Device again. With Device
Automation on, a sender that still reports gets a Stream Device of its own,
and a deleted Device's sender gets a Device again; ignore it with a Device
Rule to keep it out.

A graph that shows both Stream and polled data would not work without
either, so it is removed with either part; the confirmation says how many
there are. A removal waits for the Stream poller to finish creating the
Device's graphs, so it never creates them again from what is being removed.
Removals here, on Data Streams > Data Sources, on a rule's Classes tab and
on Data Streams > Classes change only the Devices you may see.

## Devices that are also polled

A router or switch is often polled over SNMP and streams telemetry too, as
Cisco's telemetry guides deploy it. Its telemetry then belongs on the polled
Device, not on a Stream Device of its own. Such a sender **attaches** to the
existing Device, and the Device gets the telemetry graphs next to its SNMP
graphs.

### What stays the same

* **Polling.** The Device keeps its Device Template, availability method
  and Data Collector. Cacti's poller, spine or cmd.php, keeps polling its
  SNMP data exactly as before. Neither needs any change: the telemetry data
  sources use the Stream data input methods, which never get poller items,
  so the poller never sees them.
* **Status.** The poller alone decides whether the Device is up. The plugin
  never changes the status of a polled Device, even when its telemetry
  stops.
* **Data Collector.** An administrator chooses it, as for any polled
  Device. Unlike a Stream Device, an attached Device is never moved or
  locked by the plugin.
* **Storage.** The receivers write telemetry values to Boost
  (`poller_output_boost`) and hand them to thold, as for a Stream Device.

### How a sender finds its Device

For every batch, a sender is matched to a Device in this order:

1. **Its link.** A sender attached before, by name, by a rule or by hand,
   uses the Device in its link (`stream_host_links`).
2. **Its hostname.** A Device whose hostname is the sender's name or its
   resolved address. A Stream Device is preferred over a polled one. Polled
   Devices are skipped when **Attach to Existing Devices** is Never, when
   Device Automation is off, or when the sender was detached by hand.
3. **A Device Rule.** With Device Automation on, the first matching rule
   applies. A rule that ignores the sender ends the search. A rule with
   **Attach To Existing Device** looks for a polled Device by the column it
   names (Hostname, Description, SNMP System Name, or any of them) and the
   name it gives, which can use substitutions such as `|host:1|.example.com`.
4. **The setting.** With **Attach to Existing Devices** set to By Hostname,
   Address, Description or SNMP System Name, a polled Device
   whose description is the sender's name, or whose hostname or SNMP system
   name is the sender's name or starts with it followed by a dot, so
   `asr9k-pe1` finds `asr9k-pe1.example.com`. Like steps 2 and 3, this step
   only runs while Device Automation is on, so no sender changes an existing
   Device unless an administrator turned automation on.
5. **A new Stream Device**, when Device Automation is on and nothing
   matched.

| Attach to Existing Devices | Polled Devices a new sender finds through the setting |
|----------------------------|-----------------------------------|
| Never, Only Stream Devices (default) | none by the setting; Device Rules still apply |
| By Hostname or Address | hostname is the sender's name or address (step 2) |
| By Hostname, Address, Description or SNMP System Name | as above, plus description, SNMP system name and fully qualified names (step 4) |

A Device Rule with **Attach To Existing Device** (step 3) applies whatever
this setting is. The **Default Device Rule** that installing the plugin
adds attaches by any column to `|host|`, so on a new install senders
attach to polled Devices whose hostname, description or SNMP System Name
they share, even with the setting at Never. Edit or disable that rule on
Data Streams > Device Rules to keep senders off polled Devices.

Only the main Cacti server attaches senders. A sender that reaches only a
Data Collector that cannot reach the main server is attached once it can.

### When several Devices match

When steps 3 or 4 find more than one Device, and exactly one of them has the
sender's own address as its hostname, the sender attaches to that one: a
host polled by its address that also runs Telegraf is the sender, while a
copy of it named by hostname is not. Otherwise the plugin does not guess:
the sender attaches to none and its data is not stored. It is shown as **Several
Devices Match**, listing the Device IDs, under **Needs Attention** on Data
Streams > Devices, logged, and emailed to the Escalation Email addresses
once a day. Link it by hand, or make the names unique; it is looked at again
with every batch, so renaming a Device resolves it.

### What the Device gets

With the sender's first data, the Device gets the data queries and Graph
Templates of the Device Template a new Stream Device of that sender would
get from its provider, such as Cisco IOS XR Telemetry Router. A Device
Rule's Device Template is not used for this. The Device's own Device
Template does not change.

* The data queries are added with the re-index method None; the Stream
  poller re-runs them when the instances the sender reports change.
* As for a Stream Device, the graphs follow the data: the Stream poller
  creates each graph once its data arrives (see
  [Graphs follow the data](TEMPLATES.md#graphs-follow-the-data)). Adding the Device
  Template creates no graphs by itself.
* Interface queries carry `<overlaps>snmp_interface</overlaps>`. On a Device
  that already has an SNMP interface data query, their graphs are left out,
  as they would repeat the SNMP ones; the data queries are still added, so
  those graphs can be created by hand. Check **Create Duplicate Interface
  Graphs** to have them created too.
* On a remote Data Collector, the Device is copied to the collector again.
* This happens once per Device Template. Linking the sender to another
  Device gives that Device the data queries too.

### Linking and detaching by hand

On **Data Streams > Devices**, the link icon of a sender links it to a
polled Device chosen by name, and the unlink icon detaches it. The **Attached
to Polled Devices** filter lists the attached senders.

* **Link.** The sender's data goes to the chosen Device from its next batch.
  A Stream Device it fed before stops receiving and can be deleted. A link
  made by hand or by a rule is never replaced by a name match.
* **Detach.** The sender is never attached again, by name or by the
  setting. With Device Automation on, its next data makes a Stream Device of
  its own. The Device keeps the data queries and graphs the sender fed,
  which stop receiving; delete them if they are no longer wanted.
* Receivers take up to five minutes to notice either change.

### Telemetry that goes silent

The Device's **Stream Device Down Timeout**, which the Device form shows for
Devices with attached senders, decides when the telemetry is silent. After
that long without data:

* its data sources are handed to thold as unavailable (`U`), so thresholds
  show the reading as unknown instead of the last value;
* Data Streams > Devices shows **Telemetry Silent**, and Data Streams > Data
  Sources shows the data sources as Silent;
* the Cacti log says once that the Device's Stream data stopped arriving, and
  once when it arrives again;
* the Device's **Stream Availability** decides whether that changes its
  status, as below.

#### Stream Availability

On Cacti 1.2.32 and 1.3.0 and later, the Device form has a **Stream
Availability** next to Downed Device Detection. It combines the Device's own
check, such as SNMP Uptime or Ping, with its Stream data:

| Stream Availability | The Device is |
|---------------------|---------------|
| And | Down when its own check fails, or when its Stream data is silent. |
| Or | Up while its own check passes, or while its Stream data arrives. |
| None | Up or down by its own check alone, whatever its Stream data does. |

![Stream Availability on the Device form of a polled Device with a sender attached](images/device-stream-availability.png)

Attaching a sender to a Device sets **And**, unless the Device already has a
Stream Availability. After an upgrade, the first polling cycle gives **And**
to the Devices that senders were attached to before, once; a Device you set
back to None stays that way. Each polling cycle the Stream poller records in
`host.stream_state` whether the Device's Stream data arrives, and Cacti's
poller, `cmd.php` or spine, combines it with the Device's own check, so the
Ping Failure and Recovery Counts, availability statistics and Device DOWN
events apply as usual. A Device downed this way reports "No Stream data has
arrived within the Stream timeout". Stream Devices ignore the setting; their
status always comes from their Stream data. Spine needs the same release as
Cacti to use it.

The Stream poller also stamps `host.stream_state_time` every cycle. Cacti and
spine ignore a state older than two polling intervals, so disabling the
plugin, or a poller run that fails, returns each Device to its own check
instead of leaving it down or up. If Cacti was already upgraded to 1.2.32
before it had these columns, the plugin adds them.

### States on Data Streams > Devices

| State | Meaning |
|-------|---------|
| Attached | The sender's data is stored on this polled Device. |
| Attached, Received Elsewhere | The sender reports to a Data Collector other than the one that polls its Device. Its data is stored all the same; see below. |
| Telemetry Silent | Nothing has arrived for longer than the Device's timeout. With a Stream Availability of And, the poller marks the Device down. |
| Several Devices Match | More than one Device matches the sender, so its data is not stored. |
| Detached | The sender was detached by hand and has no Device yet; with Device Automation on, its next data makes a Stream Device of its own, which then shows its usual state. |

![A polled Device whose Telemetry is silent on Data Streams > Devices](images/devices-telemetry-silent.png)

### Data Collectors

A polled Device's Data Collector is chosen by an administrator, so a sender
can report to a different collector than the one that polls its Device. Its
data is stored all the same, and Data Streams > Devices shows **Attached,
Received Elsewhere**. If that collector cannot reach the main server, the
sender's data is lost until it can, because only the main server knows the
Device. Point the sender at its Device's own Data Collector to avoid that.

### Example

A Cisco ASR 9000 is a Cacti Device `Core Router PE1`, hostname `10.0.0.1`,
polled over SNMP with the Cisco Router Device Template. Its SNMP system name
is `asr9k-pe1.example.com`. It streams telemetry through Telegraf, whose
`source` tag is the router's hostname, `asr9k-pe1`.

1. The first telemetry batch finds no Device by the name `asr9k-pe1`, so
   step 4 looks further and finds `Core Router PE1` by its SNMP system name.
2. The sender attaches to it, and the Device gets the eight data queries of
   Cisco IOS XR Telemetry Router. Within a polling cycle the Stream poller
   creates the CPU, memory, BGP, optics and sensor graphs whose data arrived,
   and leaves out the telemetry interface graphs, as the Device already has
   SNMP interface graphs.
3. spine keeps polling the router's SNMP items and deciding whether it is
   up; the receivers write the telemetry values to Boost.
4. When the telemetry stops for longer than the Device's timeout, its data
   sources show as unavailable in thold. Attaching the sender set the
   Device's Stream Availability to **And**, so the router is also marked
   down; set it to **None** to keep the router up on SNMP alone.

### Moving from a Stream Device

A Stream Device cannot become a polled Device, as Cacti keeps its
availability method. To poll a router that already has a Stream Device, add
it as an SNMP Device, link its sender to that Device on Data Streams >
Devices, and delete the Stream Device.
