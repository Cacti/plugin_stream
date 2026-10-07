# Data Streams

The Cacti Data Streams Plugin is a Cacti plugin that has been designed to implemented
streaming protocols via a web server, mqtt, amqp, telemetry, etc.

## Features

* Seamless integration to Cacti 1.3.x and above
* Telegraf based Stream Providers are supported for both MQTT and HTTPS JSON Stream types
* Leverages Cacti Graph and Data Templating engines
* Discovers Devices from Stream data and automatically creates Cacti Devices and Graphs
* Maintains the state of built-in receivers eventually third party Stream Receivers.
* Will eventually support the ability to incorporate additional Stream Receivers as they come on board, for example graphite, telemetry.

## Cacti compatibility

If you are running a version of Cacti below 1.2.31, please add the function
below to the `applySkin()` function in `include/layout.js` to enable the Cancel
buttons on forms to work:

```js
$(document).off('click.cactiReturnTo', '.cactiReturnTo')
    .on('click.cactiReturnTo', '.cactiReturnTo', function(event) {
        event.preventDefault();
        cactiReturnTo($(this).attr('data-url'));
    });
```

## Installation

To install the stream plugin, simply copy the plugin_stream directory to Cacti's plugins directory and rename it to simply 'stream'. Once you have done this,go to Cacti's Plugin Management page, and Install and Enable the plugin.

## Upgrading

After upgrading the plugin (when new plugin files have been copied into place), restart the stream-receiver service so it runs the updated receiver code:

```
sudo systemctl restart stream-receiver
```

(or the equivalent `service`/`init.d` command on non-systemd systems). See the README in the `service` folder for the initial service setup.

## Possible Bugs and Feature Enhancements

We will be adding collectd and statsd Stream Receivers before initial release.

Bug and feature enhancements for the stream plugin are handled in GitHub. If you find a first search the Cacti forums for a solution before creating an issue in GitHub.

## Authors

The stream plugin has been initially developed by Cacti group members. Chief amongst them are Jimmy Conner, Larry Adams, and Mark Brugnoli-Vinten.

## ChangeLog

--- develop ---

* security: Replace the confirmation pages' inline `onClick='cactiReturnTo()'` Cancel buttons with the CSP-safe `cactiReturnTo` class so the pages no longer trip Cacti's Content-Security-Policy script-src-attr directive
* Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
