# IoT MQTT fixtures

Example MQTT messages of the native IoT providers, as `[{"topic": ..., "payload": ...}]`
(`payload_base64` for the binary Sparkplug B payloads). They come from published
examples, so the parsers and Device Templates are checked against what real
devices send:

| File | Source |
|------|--------|
| `shelly_gen2.json` | The component statuses of a Shelly Pro 3EM, 2PM Gen3 (switch and cover modes) and Power Strip Gen4, captured from real devices in Home Assistant's Shelly test fixtures (`home-assistant/core` `tests/components/shelly/fixtures`, Apache License 2.0, commit c476500c494882bf2a63fd72c4a79b1a467f43b9), published per component as `<prefix>/status/<component>`, plus a `NotifyStatus` update as the [Shelly Gen2 API](https://shelly-api-docs.shelly.cloud/gen2/General/Notifications) documents it. |
| `shelly_gen1.json` | Topics and values of a Shelly 1PM, EM, H&T and 2.5 as the [Shelly Gen1 MQTT API](https://shelly-api-docs.shelly.cloud/gen1/#shelly-family-overview) documents them. |
| `tasmota.json` | `SENSOR` and `STATE` payloads of [Tasmota's JSON Status Responses](https://tasmota.github.io/docs/JSON-Status-Responses/) (POW, DHT11 with SHT3X, BMP280, AM2301, DS18B20, HTU21 with PMS5003), and the three phase and per phase energy meters of Home Assistant's Tasmota sensor tests (`tests/components/tasmota/test_sensor.py`). |
| `zigbee2mqtt.json` | Device state of an Aqara WSDCGQ11LM, a metering plug, a motion sensor, a door contact, a thermostatic radiator valve and an air quality sensor, with the properties and units their [zigbee2mqtt.io device pages](https://www.zigbee2mqtt.io/devices/WSDCGQ11LM.html) document. |
| `esphome.json` | Home Assistant discovery configs with the abbreviated keys ESPHome sends, and the state topics of an [ESPHome MQTT](https://esphome.io/components/mqtt/) node. |
| `sparkplug.json` | NBIRTH, DBIRTH, DDATA and NDATA messages encoded with [Eclipse Tahu](https://github.com/eclipse-tahu/tahu)'s own Python helpers (commit 6387724a89f808e6ccb797698b47b508c77ee73e) by `make_sparkplug.py`. |

Host names, MAC addresses and addresses are anonymized or documentation
values.
