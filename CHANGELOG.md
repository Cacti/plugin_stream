# Changelog

## Unreleased

- Fix the receiver landing page to list Collectd HTTP as supported instead of under development, matching the implemented `process_collectd()` handler.
- dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
- Remove MQTT credentials from receiver debug output (#24).
