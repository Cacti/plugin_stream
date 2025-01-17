# Cacti Stream Receiver Service

This folder contains files for control plugin Cacti Stream receiver services:

- stream-receiver is for Linux OS with init.d
- stream-receiver.service is for Linux OS with systemd
- stream-receiver.freebsd and cacti-stream-receiverare for FreeBSD system

# Features

The Cacti Stream Receiver service if for capturing feeds from a AMQP
feed such as Reddis, Mosquitto, etc.  The service instance will manage
all children processes that are listening to feeds from any number
of topics and deliver that telemetry data into Cacti.

# Installation

## Init.d Based Systems

* First, copy the stream-receiver file into /etc/init.d/

* Then, run 'chkconfig --add stream-receiver

* Then, edit /etc/init.d/stream-receiver and ensure the cacti_base variable is set
  properly and the $webuser variable is set correctly per your operating system.

* Lastly, run:
  ```
  /etc/init.d/stream-receiver start
  ```

This will start the service.

## SystemD Based Systems

* First, copy the file stream-receiver.service into /etc/systemd/system

* Then, edit the file and ensure that the path to the stream-receiver script is
  accurate and the user account matches that of the Web Server.  This second
  point is pretty important.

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
Copyright (c) 2004-2024 - The Cacti Group, Inc.
