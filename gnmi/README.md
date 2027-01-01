# Cacti gNMI Gateway

The gNMI Gateway connects to gNMI enabled routers and switches on an edge
network, subscribes to the telemetry Cacti asks for, and streams it to the
Cacti Stream plugin's `stream.php`, the same HTTPS endpoint Telegraf and other
senders use. Any number of gateways can run, one per edge network or site;
each is added on **Metric Gateways > Gateways**, which gives it an API Key of
its own, and registers with Cacti when it starts.

```text
 gNMI devices                 gNMI Gateway (Docker Compose)              Cacti server
+-------------+   gNMI      +------------------------------+  HTTPS   +------------------+
| router, sw  | <---------- | gateway  --->  batches  ------+--------> | stream.php       |
|  (57400,    |  Subscribe  |    |              |           |          | (Stream plugin)  |
|   6030 ...) |  STREAM     |    v              v           |  SQL     |                  |
+-------------+             | mariadb:13.1 (local cache)   | - - - -> | Cacti database   |
                            +------------------------------+ opt-in   +------------------+
```

- **Registration and configuration.** The gateway registers, reads the
  devices and classes it must stream, and reports their status through
  `stream.php`, authenticated by its own API Key. Device credentials are kept
  encrypted in Cacti and given to the gateway with its configuration. A
  direct Cacti database connection remains as an opt-in for sites that
  already run Cacti remote pollers that way.
- **Streaming.** Updates are converted to Telegraf JSON metrics, named as
  Telegraf's gNMI input names them, so the Stream plugin's OpenConfig gNMI
  catalogue describes them. They are sent in batches to `stream.php` as soon
  as they arrive, and Cacti stores them under the **gNMI Gateway** provider,
  apart from Telegraf's own data.
- **Caching.** While Cacti cannot be reached, batches are kept in the local
  MariaDB database and sent again, oldest first, once it answers. Streaming
  from devices carries on from the last configuration Cacti gave the
  gateway, even across restarts.
  An answer that is not a configuration from the Stream plugin, such as a
  proxy's page with status 200, changes nothing.
- **Removal.** When an administrator removes a device in Cacti, the gateway
  ends the device's gNMI subscription, so the device stops streaming, then
  disconnects and confirms the removal to Cacti.

## Requirements

- Docker Engine with the Compose plugin (`docker compose`), or Podman with
  `podman-compose` (use `podman-compose` wherever this README says `docker
  compose`). On a Kubernetes node, prefer Podman: Docker CE installs a second
  containerd and changes the firewall's forwarding policy.
- Cacti with the Stream plugin 1.9 or later, with the **gNMI Gateway
  HTTP/HTTPS** Provider and its Receiver enabled on **Data Streams >
  Providers** and **Receivers** for the Data Collector the gateway reaches
  (its Allowed Networks also apply to gateways). The gateway's API Key comes
  from **Metric Gateways > Gateways**; the receiver's own credentials do not
  admit gateways.
- Network access from the gateway to the devices' gNMI ports and to the
  Cacti server's HTTPS port (and its database port, if used).

## Deploying

1. Copy this directory to the edge host. It does not need to run on the
   Cacti server, and it should not run from inside Cacti's web root.

   ```bash
   scp -r /var/www/html/cacti/plugins/stream/gnmi edge-host:/opt/cacti-gnmi-gateway
   ```

2. In Cacti, open **Metric Gateways > Gateways** and add the gateway with the
   **+**: give it a name, and optionally notes and tags. Saving it creates
   the gateway's own API Key and shows, once, the lines for its `.env`:

   ```text
   GATEWAY_NAME=edge-1
   CACTI_URL=https://cacti.example.com/cacti/plugins/stream/stream.php
   CACTI_API_KEY=cacti_stream_1a2b3c4d_...
   CONTROL_MODE=api
   ```

3. Create the `.env` file from the example, paste those lines over the ones
   of the same name, and set the local database passwords:

   ```bash
   cd /opt/cacti-gnmi-gateway
   cp .env.example .env
   chmod 600 .env
   vi .env      # the lines from Cacti, LOCAL_DB_PASSWORD, LOCAL_DB_ROOT_PASSWORD
   ```

4. Start it:

   ```bash
   docker compose up -d --build
   docker compose logs -f gateway
   ```

The gateway registers within a few seconds, and its page on **Metric Gateways >
Gateways** shows it Online. Add there the devices it should stream from.

### Rotating the API Key

**Rotate Key** on the gateway's page gives it a new key, shown once with the
same `.env` lines. The previous key keeps working for 24 hours, so update
`CACTI_API_KEY` in `.env` and run `docker compose up -d` before then; the
Stream poller deletes the previous key afterwards. **Data Streams > API
Keys** shows the previous key's time left, such as `Expires in 23H:41M`. Deleting the gateway in
Cacti deletes its keys.

The previous key only keeps the running gateway working: it cannot register.
A gateway restarted with it streams from its last configuration, and reads
its configuration again once `.env` has the new key.

When a key may be known to others, do not wait for the 24 hours: use
**Rotate Key**, then **Revoke Previous Key** on the same page, which ends the
previous key at once. The gateway is refused until its `.env` has the new key,
and keeps what it receives meanwhile in its local cache.

### Gateways that register themselves

With **Let gNMI Gateways Register Themselves** set (Settings > Stream),
a gateway may also register with any Data Streams API Key that no gateway
uses yet. It then appears Disabled on **Metric Gateways > Gateways** and starts
streaming once an administrator Enables it. Give each gateway its own key: a
key already used by a running gateway is refused to another one.

## Configuration (.env)

| Variable | Default | Meaning |
| --- | --- | --- |
| `GATEWAY_NAME` | host name | The name suggested to Cacti on first registration; Cacti keeps the name an administrator gives it. |
| `GATEWAY_ADDRESS` | | The address shown in Cacti when registering through the database. |
| `CACTI_URL` | | The URL of `stream.php`, such as `https://cacti.example.com/cacti/plugins/stream/stream.php`. Required. |
| `CACTI_API_KEY` | | The gateway's API Key, shown when it is added on Metric Gateways > Gateways or its key is rotated. Required. |
| `CACTI_CA_FILE` | | A PEM CA bundle (in `./certs`) for the Cacti server's certificate. |
| `CACTI_TLS_SKIP_VERIFY` | `false` | Skip verifying the Cacti server's certificate. For tests only. |
| `CONTROL_MODE` | `api` | `api`: `stream.php` only, the recommended setup; `auto`: `stream.php`, and the Cacti database while `stream.php` cannot be reached; `database`: the database for the configuration and status, `stream.php` to register and for metrics. |
| `CACTI_DB_HOST`, `CACTI_DB_PORT`, `CACTI_DB_NAME`, `CACTI_DB_USER`, `CACTI_DB_PASSWORD`, `CACTI_DB_TLS` | `3306`, `cacti`, `false` | Opt-in: the Cacti database, for `auto` and `database`. |
| `LOCAL_DB_NAME`, `LOCAL_DB_USER`, `LOCAL_DB_PASSWORD`, `LOCAL_DB_ROOT_PASSWORD` | `gnmi_gateway` | The local MariaDB container's database and credentials. The passwords are required. |
| `BATCH_SIZE` | `2000` | Metrics per batch. A batch that is too large for Cacti (HTTP 413), as at a PHP `memory_limit` of 64M, is sent again in halves. |
| `FLUSH_INTERVAL` | `5s` | The longest a metric waits before its batch is sent. |
| `RETRY_INTERVAL` | `15s` | How often cached batches are retried while Cacti is unreachable. |
| `POLL_INTERVAL` | `30s` | How often the configuration is read and status reported, until Cacti names an interval. |
| `CACHE_MAX_BATCHES`, `CACHE_MAX_AGE` | `100000`, `72h` | Bounds of the local cache; older batches are dropped beyond them. |
| `CACHE_MAX_BYTES` | `1G` | The most the cached batches take in the local database, compressed. `K`, `M` or `G`, at least `4M`; `0` is no limit. |
| `CACHE_MEMORY_MAX_BYTES` | `64M` | The most held in memory while the local database cannot be used. |
| `GNMI_CA_FILE` | | A PEM CA bundle (in `./certs`) for devices set to verify their certificate. |
| `GNMI_KEEPALIVE_TIME`, `GNMI_KEEPALIVE_TIMEOUT` | `5m`, `20s` | A device that sends nothing for this long is pinged, and reconnected when it does not answer in time, so one that vanished, as at a power loss, is noticed. Shorten the time only for devices whose gRPC server allows pings more often than every 5 minutes; others close the connection. At least `10s`. |
| `LOG_LEVEL` | `info` | `debug`, `info`, `warn` or `error`. |
| `HEALTH_ADDR` | `127.0.0.1:8080` | The health endpoint inside the container, read by the health check. |

Place CA bundles in the `certs` directory beside `docker-compose.yml`; it is
mounted read-only at `/etc/gnmi-gateway/certs`. When the Cacti web server
does not send its intermediate certificate, put that intermediate in a file
there, such as `certs/cacti-ca.pem`, and set
`CACTI_CA_FILE=/etc/gnmi-gateway/certs/cacti-ca.pem`; the system roots are
still trusted.

### Opt-in: the Cacti database

Most sites need only `stream.php`. Sites that already let Cacti remote
pollers reach the Cacti database can also let the gateway read its
configuration there, with `CONTROL_MODE=auto` (`stream.php` first) or
`database`. Metrics always go to `stream.php`, so the API Key is still
required. Such a gateway reads its devices' passwords there sealed to its own
key, never Cacti's encrypted copies.

In both modes the gateway registers through `stream.php` first, which ties its
API Key to it, so add it in Cacti as above. What `stream.php` refuses, such as
a previous key, the gateway does not try through the database. Only while
`stream.php` cannot be reached does it register through the database: a new
gateway then appears Disabled on **Metric Gateways > Gateways**, without an API
Key, and keeps its metrics in its local cache. It tries `stream.php` again after
30 seconds, then less often, at least every 5 minutes. Once `stream.php`
answers, it registers there and takes the place of the gateway its key belongs
to, with any device added to it meanwhile.

To take that place the gateway signs the registration with its private key, so
its UUID and public key, which others with database credentials can read, are
not enough once it has a device. A gateway of version 1.9 does not sign, and one
with `CONTROL_MODE=database` that has not delivered metrics yet has no API Key in
Cacti either. Update it, or use **Rotate Key** on its page and put the new key
in its `.env`.

Give the gateway a database user that can write only what it reports:

```sql
CREATE USER 'gnmi_gateway'@'192.0.2.%' IDENTIFIED BY 'a-long-random-password';
GRANT SELECT,
  INSERT (uuid, name, hostname, address, version, registration, public_key, last_seen, registered),
  UPDATE (hostname, address, version, registration, backlog, status_message, last_seen, registered)
  ON cacti.stream_gnmi_gateways TO 'gnmi_gateway'@'192.0.2.%';
GRANT SELECT, DELETE,
  UPDATE (status, status_message, status_changed, last_update, updates)
  ON cacti.stream_gnmi_targets TO 'gnmi_gateway'@'192.0.2.%';
GRANT SELECT, DELETE ON cacti.stream_gnmi_target_classes TO 'gnmi_gateway'@'192.0.2.%';
GRANT SELECT (id, username) ON cacti.stream_gnmi_credentials TO 'gnmi_gateway'@'192.0.2.%';
```

Grants add up, so for a user created with the wider grants of version 1.9, first
update Cacti's Stream plugin and the gateway, then run
`REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'gnmi_gateway'@'192.0.2.%';`.

The database cannot tell one gateway's rows from another's. Every gateway with
database credentials can read the devices of all gateways, report their status
and delete them, so gateways using the database share one trust domain. Use
`CONTROL_MODE=api` for a gateway that should reach only its own devices.

Use `CACTI_DB_TLS=true` when the database connection crosses an untrusted
network.

## Reconnecting to devices

A device whose subscription fails is dialed again after 1 second, then after
twice the last wait, up to a minute, each wait shortened by up to half at
random. The wait starts over once a subscription has streamed for a minute.

## Adding devices in Cacti

On **Metric Gateways > Gateways**, open the gateway and add a device with
the **+** of its device list:

- **Name**: the sender name its data arrives under, and so the Cacti Device
  it is stored on. Device Rules and Attach to Existing Devices apply to it as
  to any sender. A device streams through one gateway only.
- **Address** and **Port** of the device's gNMI service (often 57400 for
  Nokia and Cisco IOS XR, 6030 for Arista, 9339, the IANA port, or 32767 for
  Juniper).
- **Credentials**: a profile from **Metric Gateways > Credentials**,
  shared by many devices so a password changes in one place, or the device's
  own **User Name** and **Password**. Passwords are kept encrypted in Cacti
  (AES-256-GCM, with a key Cacti creates in its settings) and given only to
  the device's gateway, sealed to the gateway's own key (RSA-OAEP), also over
  HTTPS. The gateway keeps them only sealed.
- **Transport Security**: TLS with certificate verification (with
  `GNMI_CA_FILE` for a private CA), TLS without verification, or plain text.
- **Encoding** (Protobuf keeps 64 bit counters exact), **Mode** (Sample is
  what Cacti's graphs need) and **Sample Interval**.
- **Classes**: the OpenConfig classes of the Stream plugin's catalogue, such
  as `ifcounters`, `cpu`, `memory`, `temperature` and `bgp_neighbor`, and any
  **Additional Paths**, one per line as `class /gnmi/path`.

### Tags: Sites and Locations

A gateway and each of its devices can carry **Tags**, one `name=value` per
line, such as `site=NYC1`, `location=Rack 12` or `datacenter=DC2`. Cacti adds
them to every value the device streams as it receives it: the gateway's tags,
overridden by the device's own of the same name. A tag a value carries itself,
such as an interface `name`, is kept, and `source`, `path`, `host` and
`subscription-name` cannot be set.

Device Rules read the tags as they read any sender's: a rule matching
provider **gNMI Gateway** with Site `|tag:site|` and Location
`|tag:location|` sets them on the Cacti Device when it is created. When a tag
a rule reads later changes, for a device moved to another site, the Cacti
Device's Site, Location, External ID and Description are set again from the
matching rule within about a minute. Its Device Template is not changed.

**Metric Gateways > Devices** lists the devices of every gateway, with
filters for the gateway and the status. **Remove** has the gateway end the
device's subscription and disconnect before the device is deleted;
**Forget** deletes it at once, for a gateway that is gone. A device moved to
another gateway keeps its password: Cacti gives it to the new gateway.
Passwords saved by an earlier version, sealed to one gateway's key, follow
that gateway only until they are entered again.

## How data is named

Each update becomes a Telegraf metric, as Telegraf's `inputs.gnmi` would
produce it:

- the measurement is the class, such as `ifcounters`;
- the fields are the leaf paths relative to the subscription path, with
  dashes as underscores (`in-octets` becomes `in_octets`, `total/instant`);
- every path key is a tag with dashes as underscores (`name`, `index`,
  `neighbor_address`); a repeated key is kept as `<element>/<key>`;
- `source` holds the device's Name and `path` the subscription path with its
  module, so the Stream plugin stores the data on the device, not the
  gateway.

One notification may nest values 32 levels deep, give a metric 16 KiB of tags
and become 64 MiB of metrics, and the paths of its updates may hold 64 MiB,
each with the notification's prefix, well above OpenConfig data. What exceeds that is
dropped, and the gateway logs how much at most once a minute per device.

Cacti stores them under the `openconfig_gnmi` provider (**gNMI Gateway**),
so Devices, Classes, Templates and Device Rules show them apart from
Telegraf's, while the class and field names stay those of the OpenConfig gNMI
catalogue. The Stream plugin only accepts a gateway's metrics for its own
devices.

## Delivery when Cacti does not take a batch

Batches are sent oldest first, and a metric Cacti has taken is not sent again.
What the gateway does otherwise depends on the answer:

| Answer | The gateway |
| --- | --- |
| 413 or 400 | Sends the batch in halves at once, and drops a metric still refused on its own, as too large or malformed, while Cacti takes others. When nothing is taken, see below. |
| 403 as the gateway is disabled | Drops the batch. |
| No answer (connection refused, closed or timed out), 401, 404, 429, or a gateway that is not registered | Keeps the batch and tries it again after `RETRY_INTERVAL`. |
| 503 or 429 with `Retry-After` | Waits as long as it asks, at least `RETRY_INTERVAL` and at most an hour. |
| 500 and other server errors, or success without an acknowledgement | After 3 attempts, sends the batch in halves, and halves again what fails. |
| 503 without `Retry-After` | The same, but only after 20 attempts. |

A metric that fails on its own, or is refused before anything else of its batch
was taken, is dropped only when Cacti takes another metric and then fails or
refuses that one once more. So nothing is dropped while Cacti answers everything
with a server error. When it refuses everything with 413 or 400, which points to
a proxy's body limit or a wrong `CACTI_URL` rather than to the data, the batch
is kept and tried again after `RETRY_INTERVAL`, then after twice as long each
time, up to 5 minutes. After 20 attempts, about 80 minutes at the default, it is
set aside: its metrics are counted as dropped and one line is logged. A restart
of the gateway starts the count again.

A metric Cacti could take may still be lost when Cacti fails at random, or when
everything that waits is of one series, such as a single counter of one
interface, which leaves no other series to try first.

A drop is counted on the health endpoint; single metrics are logged at most once
a minute. After one that failed with a server error, the next batches that fail
are split without waiting, until a whole batch is taken.

## Operations

```bash
docker compose ps                      # both services should be healthy
docker compose logs -f gateway         # registration, subscriptions, delivery
docker compose exec gateway /usr/local/bin/gnmi-gateway -healthcheck
docker compose restart gateway         # reconnects and resubscribes
docker compose down                    # ends every subscription, keeps the local data
```

To update a gateway, copy the new `gnmi` directory over the old one, keeping
`.env` and `certs`, and rebuild:

```bash
docker compose up -d --build gateway
```

Docker recreates the container from the new image. `podman-compose` keeps
the old container, so remove it first: `podman rm -f
cacti-gnmi-gateway_gateway_1`, then `podman-compose up -d --build gateway`.
Check with `podman inspect cacti-gnmi-gateway_gateway_1 --format
'{{.Created}}'`.

The health endpoint answers JSON with the registration, the backlog and each
device's status. The local database (`docker compose exec mariadb mariadb -u
root -p gnmi_gateway`) holds:

| Table | Content |
| --- | --- |
| `gateway_identity` | The gateway's UUID and RSA private key. |
| `gnmi_targets`, `gnmi_target_classes` | The devices and classes Cacti last configured, with their status. |
| `pending_removals` | Devices stopped on removal that Cacti has not been told of yet. |
| `stream_cache` | Batches (gzip compressed Telegraf JSON) waiting for Cacti. |

While a limit of the cache is reached, the oldest batches are dropped, so the
newest data is kept. The gateway counts their metrics as dropped on the health
endpoint and logs them at most once a minute. `CACHE_MAX_BYTES` bounds the
batches, not the database files, which keep some space of their own and do not
shrink when batches are deleted.

How long `1G` lasts while Cacti cannot be reached depends on the data. A batch of
2000 metrics with 18 counters each takes about 250 KiB compressed, so `1G` holds
about 4200 of them: about 70 hours at one full batch a minute, and 5.8 hours at
one every 5 seconds. Earlier versions bounded the cache only by
`CACHE_MAX_BATCHES` and `CACHE_MAX_AGE`. A gateway whose cache is larger than
`1G` when it is updated loses the oldest batches at its first start. To keep
them, add `CACHE_MAX_BYTES=0` (no limit), or a larger size, to `.env` before the
update.

A gateway whose local database is lost, or that is rebuilt on another host,
needs only its `.env`, with its current API Key: it registers again through
`stream.php`, whatever its `CONTROL_MODE`, takes its place in Cacti with a new
UUID and key pair, and Cacti gives it its devices' passwords again. Cacti logs
the replacement. While the gateway it replaces is Online, which it stays for 3
minutes after it was last heard, the registration is refused, and the gateway
tries again at each poll. Another public key for a UUID Cacti knows is always
refused, with a log line. Back up the `mariadb-data` volume to keep batches
cached while Cacti was unreachable.

## Security notes

- Keep `.env` out of version control and readable only by the Docker
  administrator. The directory's `.htaccess` refuses web access in case it is
  left inside Cacti's web root, but deploy it elsewhere.
- The API Key is sent as a bearer token; use HTTPS for `CACTI_URL`.
- Each gateway has its own API Key, created and rotated on **Metric Gateways >
  Gateways**. Disable or delete the gateway to cut it off, and use **Rotate
  Key** and **Revoke Previous Key** to replace a key at once; **Data Streams >
  API Keys** does not delete a key its gateway may still use. A key used by a
  running gateway is refused to a second one.
- Device passwords are kept encrypted in Cacti and given only to the
  gateway of the device, while both the gateway and the device are Enabled.
  They are always sealed to the gateway's own key, whose private key never leaves
  it. The gateway stores them only sealed.
- Gateways are only accepted with a Data Streams API Key; the gNMI Gateway
  receiver's own credentials, or its accepting data without authentication,
  never admit one.
- The container runs as a non-root user in a distroless image, and the local
  database is not published outside the Compose network.

## Building and testing

```bash
go test ./...                     # unit tests
go vet ./...
docker compose build              # the image
```

The local store and database control plane tests run against MariaDB when
`GNMI_TEST_LOCAL_DSN` and `GNMI_TEST_CACTI_DSN` name scratch databases, for
example `user:pass@tcp(127.0.0.1:3306)/gnmi_test?parseTime=true`.
