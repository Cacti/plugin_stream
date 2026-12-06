# Telemetry and IoT sources for the Stream plugin

A short survey of the network telemetry and IoT sources catalogued in
`catalogue/` and of other providers worth adding later. The Stream plugin
receives metrics over MQTT, AMQP or HTTPS POST (optional bearer token) and
stores each one as `class` / `class_index` / `field`; the catalogue gives the
RRD data source name and type per field.

One rule applies to every source below: RRDtool only accepts integers for
`COUNTER` and `DERIVE` (`rrdtool update` fails with "not a simple signed
integer: '1.5'"; checked with rrdtool 1.7.2), while `GAUGE` and `ABSOLUTE`
accept floats. Cumulative values sent as decimals (kWh, Wh with 3 decimals,
OTLP `asDouble` seconds) therefore carry a catalogue `scale` (1000): the
receiver multiplies the value by `scale` and rounds it to an integer for
`COUNTER`/`DERIVE`, and the field `unit` is the stored unit (kWh → Wh,
Wh → mWh, seconds → milliseconds). Integer counters, `GAUGE` and `ABSOLUTE`
fields have no scale.

## Catalogued sources

### Cisco model-driven telemetry (`cisco_mdt.json`)

* **Transport**: IOS XE / IOS XR / NX-OS gRPC dial-out (or TCP dial-out on
  IOS XR) with self-describing GPB to Telegraf `inputs.cisco_telemetry_mdt`,
  then Telegraf `outputs.mqtt`, `outputs.amqp` or `outputs.http` to the plugin.
* **Layout**: measurement = encoding path verbatim
  (`Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization`) unless an alias
  is configured; tags `source`, `path`, `subscription` plus every key leaf with
  `-` replaced by `_` (`interface_name`, `neighbor_id`); fields = content leaves
  with `-` replaced by `_`, nested containers joined with `/`
  (`statistics/in_octets`). NX-OS DME paths (`sys/intf`) give camelCase
  attribute fields and a `dn` tag; NX-API paths (`show system resources`) give
  the CLI JSON keys.
* **Example** (Telegraf JSON output):
  `{"name":"Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization","tags":{"source":"csr1","path":"Cisco-IOS-XE-process-cpu-oper:cpu-usage/cpu-utilization","subscription":"101"},"fields":{"five_seconds":3,"one_minute":2,"five_minutes":2},"timestamp":1764986400}`
* **Type**: not in the payload. Derived from the YANG model: counter leaves
  (`counter64`, octets, pkts, errors, drops) are `COUNTER`; session counts are
  `DERIVE`; rates, percentages, temperatures, power are `GAUGE`.
* **Auth**: gRPC TLS (optionally mutual) between router and Telegraf; Telegraf
  to plugin uses MQTT/AMQP credentials or HTTPS with
  `headers = {"Authorization" = "Bearer ..."}`.
* **Recommendation**: via Telegraf. The dial-out protocol is gRPC with Cisco
  protobufs; Telegraf already decodes kvGPB, DME and NX-API.

### OpenConfig gNMI (`openconfig_gnmi.json`)

* **Transport**: Telegraf `inputs.gnmi` dials in (gNMI Subscribe) to Arista
  EOS, Nokia SR Linux / SR OS, Juniper, Cisco and forwards like above.
  Juniper's older JTI OpenConfig service is read by
  `inputs.jti_openconfig_telemetry`.
* **Layout**: measurement = subscription `name` (or alias); tags = path keys
  (`name`, `index`, `neighbor_address`); fields = leaf path relative to the
  subscription path with `-` replaced by `_` (`in_octets`, `total/instant`).
  JTI uses full xpaths as field names (`/interfaces/interface/state/counters/in-octets`).
* **Example**: `{"name":"ifcounters","tags":{"source":"leaf1","name":"Ethernet1","path":"openconfig-interfaces:/interfaces/interface/state/counters"},"fields":{"in_octets":123456789,"out_octets":98765432},"timestamp":1764986400}`
* **Type**: OpenConfig `counter64` leaves are `COUNTER`; percentages,
  temperatures, power and optical levels are `GAUGE`.
* **Auth**: gNMI username/password plus TLS to the device.
* **Recommendation**: via Telegraf (gRPC dial-in client, subscription
  management and YANG decoding are out of scope for the plugin).

### Tasmota (`tasmota.json`)

* **Transport**: MQTT.
* **Layout**: `tele/<topic>/SENSOR`, `tele/<topic>/STATE` every `TelePeriod`
  (300 s by default), `stat/<topic>/...` for command results,
  `tele/<topic>/LWT` Online/Offline. Class = top level JSON object (`ENERGY`,
  `BME280`, `DS18B20-1`), class_index = `<topic>`.
* **Example**: `tele/plug1/SENSOR {"Time":"2026-12-05T21:00:00","ENERGY":{"Total":12.345,"Yesterday":0.512,"Today":0.233,"Period":2,"Power":45,"Voltage":231,"Current":0.26}}`
* **Type**: not in the payload. `ENERGY.Total` (kWh) and Counter `C1..Cn` are
  cumulative meters → `DERIVE` (`Total` has scale 1000, stored in Wh); `Today` resets at midnight
  and is a `GAUGE`; `Period` is the energy since the previous report →
  `ABSOLUTE`; everything else `GAUGE`.
* **Auth**: MQTT user/password; TLS on ESP32 only.
* **Recommendation**: native. Simple JSON over MQTT, very common.

### Shelly (`shelly.json`)

* **Transport**: MQTT; Gen2+ scripts/webhooks can also POST over HTTPS.
* **Layout**: Gen1 `shellies/<model>-<id>/relay/0/power` with one plain value
  per topic (`relay/0/energy` in watt-minutes since boot, `emeter/0/total` in
  Wh). Gen2+/Gen3/Gen4: `<prefix>/status/switch:0` full component status JSON
  and `<prefix>/events/rpc` `NotifyStatus` frames with partial updates.
* **Example**: `shellyplus1pm-a8032ab12345/status/switch:0 {"id":0,"output":true,"apower":45.3,"voltage":231.2,"current":0.21,"aenergy":{"total":11.679,"by_minute":[0,0,0],"minute_ts":1654511972},"temperature":{"tC":53.3,"tF":127.9}}`
* **Type**: from the documented units only. `aenergy.total`,
  `ret_aenergy.total`, `emdata` totals (Wh, kept across reboots) and Gen1
  `energy` (Wmin, reset on reboot) → `DERIVE`; power, voltage, current, pf,
  temperature → `GAUGE`.
* **Auth**: MQTT user/password; Gen2+ supports TLS and client certificates.
* **Recommendation**: native. Both generations are simple to map; handle
  `NotifyStatus` partial updates by merging them into the last known status.

### Zigbee2MQTT (`zigbee2mqtt.json`)

* **Transport**: MQTT.
* **Layout**: `zigbee2mqtt/<friendly_name>` with one flat JSON object of the
  device exposes; `zigbee2mqtt/bridge/state`, `bridge/health`,
  `<friendly_name>/availability`.
* **Example**: `zigbee2mqtt/kitchen/sensor {"temperature":21.4,"humidity":44.7,"battery":97,"voltage":3005,"linkquality":120}`
* **Type**: not marked. `energy` / `produced_energy` (kWh totals) → `DERIVE`,
  the rest `GAUGE`; booleans and ON/OFF map to 1/0. Units vary per device
  (`voltage` is mV on battery devices); `bridge/devices` exposes give the unit.
* **Auth**: MQTT user/password, TLS on the broker.
* **Recommendation**: native.

### ESPHome (`esphome.json`)

* **Transport**: MQTT (or HTTPS POST from the `http_request` component with a
  user defined body).
* **Layout**: `<topic_prefix>/<component_type>/<object_id>/state` with a plain
  text value; `<topic_prefix>/status` online/offline. Names are user defined;
  Home Assistant discovery (`homeassistant/sensor/<node>/<object_id>/config`)
  carries `unit_of_measurement`, `device_class` and `state_class`.
* **Example**: `livingroom/sensor/wifi_signal/state -61`
* **Type**: from the discovery `state_class`: `measurement` → `GAUGE`,
  `total_increasing` → `DERIVE`.
* **Auth**: MQTT user/password; TLS on ESP32.
* **Recommendation**: native, using the discovery config when present.

### OpenTelemetry OTLP (`otlp.json`)

* **Transport**: OTLP/HTTP `POST /v1/metrics`, `application/x-protobuf` or
  `application/json`, `Authorization: Bearer` via exporter headers. OTLP/gRPC
  needs a Collector in front.
* **Layout**: `resourceMetrics → scopeMetrics → metrics → dataPoints`.
  Class = metric name, class_index = instance attribute (`cpu`, `device`,
  `mountpoint`), field = dimension attribute value (`state`, `direction`).
* **Example**: `{"resourceMetrics":[{"resource":{"attributes":[{"key":"host.name","value":{"stringValue":"web1"}}]},"scopeMetrics":[{"metrics":[{"name":"system.network.io","unit":"By","sum":{"aggregationTemporality":2,"isMonotonic":true,"dataPoints":[{"attributes":[{"key":"device","value":{"stringValue":"eth0"}},{"key":"direction","value":{"stringValue":"receive"}}],"timeUnixNano":"1764986000000000000","asInt":"123456789"}]}}]}]}]}`
* **Type**: in the payload. `gauge` → `GAUGE`; monotonic cumulative `sum` →
  `DERIVE`; monotonic delta `sum` → `ABSOLUTE`; non monotonic `sum` → `GAUGE`.
  `asDouble` cumulative sums get scale 1000 (seconds stored as ms).
* **Auth**: bearer token, TLS.
* **Recommendation**: native for OTLP/HTTP (JSON first, protobuf when a
  protobuf decoder is available). This is the only source that states the
  type itself, and it lets the Collector front any other source.

### Eclipse Sparkplug B (`sparkplug.json`)

* **Transport**: MQTT.
* **Layout**: `spBv1.0/<group_id>/<NBIRTH|NDATA|NDEATH|DBIRTH|DDATA|DDEATH>/<edge_node_id>[/<device_id>]`,
  protobuf payload; data messages usually carry aliases defined in the birth
  messages; `spBv1.0/STATE/<host_id>` JSON.
* **Example** (decoded): `DDATA {"timestamp":1764986400000,"seq":12,"metrics":[{"alias":3,"datatype":10,"double_value":21.5}]}`
* **Type**: datatype enum (Int*/UInt*/Float/Double → `GAUGE`, Boolean → 0/1);
  no counter flag, so totals must be marked by the user.
* **Auth**: MQTT credentials or client certificates, TLS.
* **Recommendation**: native later. It needs a protobuf decoder and per edge
  node birth/alias state; worth it for industrial users (Ignition, HiveMQ).

## Other providers to consider

* **Juniper JTI native sensors** – Junos pushes GPB over UDP (`jvision`);
  needs Juniper .proto files, best via a collector. <https://www.juniper.net/documentation/us/en/software/junos/interfaces-telemetry/topics/concept/junos-telemetry-interface-oveview.html>
* **Arista TerminAttr** – streams to CloudVision; EOS also serves OpenConfig
  gNMI (`management api gnmi`), use `openconfig_gnmi`. <https://aristanetworks.github.io/openmgmt/>
* **Nokia SR OS / SR Linux** – gNMI with OpenConfig or native models; gnmic
  can publish to NATS/Kafka/MQTT/Prometheus. <https://gnmic.openconfig.net/>
* **Huawei telemetry** – gRPC dial-out with Huawei protobufs, decoded by
  Huawei's collectors or Huawei's Telegraf fork. <https://github.com/HuaweiDatacomm/telegraf>
* **Home Assistant MQTT statestream** – `<base>/<domain>/<object_id>/state`
  plus attribute topics, plain values. <https://www.home-assistant.io/integrations/mqtt_statestream/>
* **Node-RED** – any flow can publish MQTT or POST JSON; best fed into the
  Telegraf JSON format. <https://nodered.org/>
* **AWS IoT Core** – devices publish MQTT over TLS with X.509; a topic rule
  HTTPS action can POST to the plugin with a header token. <https://docs.aws.amazon.com/iot/latest/developerguide/https-rule-action.html>
* **Azure IoT Hub** – device-to-cloud over MQTT/AMQP 1.0; route to Event Hubs
  or Event Grid webhooks (the plugin's AMQP client may not speak AMQP 1.0). <https://learn.microsoft.com/azure/iot-hub/iot-concepts-and-iot-hub>
* **Google Cloud IoT Core** – retired 16 August 2023; Pub/Sub push
  subscriptions can POST JSON to HTTPS. <https://cloud.google.com/iot/docs/release-notes>
* **The Things Network / The Things Stack (LoRaWAN)** – uplinks on MQTT
  `v3/<app-id>@<tenant>/devices/<device-id>/up` or webhooks (HTTPS POST) with
  `uplink_message.decoded_payload`. <https://www.thethingsindustries.com/docs/integrations/mqtt/>
* **Victron Venus OS** – MQTT `N/<portal-id>/<service>/<instance>/<path>` with
  `{"value": ...}`, needs periodic `R/<portal-id>/keepalive`. <https://github.com/victronenergy/dbus-flashmq>
* **Prometheus remote_write** – HTTP POST of snappy compressed protobuf
  `WriteRequest`; 1.0 sends no metric type (metadata is separate), 2.0 does. <https://prometheus.io/docs/specs/prw/remote_write_spec/>
