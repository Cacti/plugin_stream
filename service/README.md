# Cacti Stream Receiver Service

This folder contains files for control plugin Cacti Stream receiver services:

- stream-receiver is for Linux OS with init.d
- stream-receiver.service is for Linux OS with systemd
- stream-receiver-freebsd and cacti-stream-receiver are for FreeBSD system

# Features

The Cacti Stream Receiver service if for capturing feeds from an MQTT
broker such as Mosquitto.  The service instance will manage
all children processes that are listening to feeds from any number
of topics and deliver that telemetry data into Cacti.

# Installation

The receivers never run as root.  Started as root, the service drops to the
account Cacti's poller and web server use before it loads Cacti: the
`--user=<account>` option, else the `STREAM_SERVICE_USER` environment
variable, else the owner of Cacti's `rra` directory, else the first of
`apache`, `www-data`, `www`, `nginx`, `wwwrun` and `http` that exists.  It
changes its supplementary groups, group and user for good, and stops with a
FATAL message when no such account is found or the change fails.

## Init.d Based Systems

* First, copy the stream-receiver file into /etc/init.d/

* Then, run 'chkconfig --add stream-receiver

* Then, edit /etc/init.d/stream-receiver and ensure the cacti_base variable is set
  properly.  When the web server account is not found automatically, start the
  service with `--user=<account>` or set `STREAM_SERVICE_USER`.

* Lastly, run:
  ```
  /etc/init.d/stream-receiver start
  ```

This will start the service.

## SystemD Based Systems

* First, copy the file stream-receiver.service into /etc/systemd/system

* Then, edit the file and ensure that the path to the stream-receiver script is
  accurate, and that `User=` and `Group=` name the account of the Web Server
  (`apache` by default; `www-data` on Debian and Ubuntu).  systemd then never
  runs the plugin's PHP as root, which matters because that account can
  usually change the plugin's files.

* Then, run 'systemctl daemon-reload'

* Then, run 'systemctl enable stream-receiver'

* Lastly, run:
  ```
  systemctl start stream-receiver
  ```

  followed by:
  ```
  systemctl status stream-receiver
  ```

To verify that the service is actually running as expected.

## FreeBSD

* First, copy the cacti-stream-receiver file into /usr/local/etc/rc.d

* Set permission chmod 775 /usr/local/etc/rc.d/cacti-stream-receiver

* Then, edit /etc/rc.conf and add these lines:
    cacti_stream_receiver_enable="YES"
    cacti_stream_receiver_args="/usr/local/share/cacti/plugins/stream/service/stream-receiver-freebsd"

* Optionally add `cacti_stream_receiver_account="<account>"` to /etc/rc.conf to
  choose the account the receivers run as; it is `www` by default.

* Lastly, run:
  ```
  /usr/local/etc/rc.d/cacti-stream-receiver start
  ```

  followed by:
  ```
  /usr/local/etc/rc.d/cacti-stream-receiver status
  ```

To verify that the service is actually running as expected.

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
