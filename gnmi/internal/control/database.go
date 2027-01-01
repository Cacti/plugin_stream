/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

package control

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"strings"
	"sync"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
	"github.com/Cacti/plugin_stream/gnmi/internal/text"
)

// DefaultPollInterval is used when Cacti names none.
const DefaultPollInterval = 30

// Database talks to Cacti through its database, in the tables the Stream
// plugin keeps for gNMI Gateways (stream_gnmi_gateways, stream_gnmi_targets
// and stream_gnmi_target_classes), as stream.php would.
type Database struct {
	DB      *sql.DB
	UUID    string
	Address string

	mu        sync.Mutex
	gatewayID int
}

// Name names the plane.
func (d *Database) Name() string {
	return "the Cacti database"
}

func (d *Database) id(ctx context.Context) (int, error) {
	d.mu.Lock()
	id := d.gatewayID
	d.mu.Unlock()

	if id > 0 {
		return id, nil
	}

	err := d.DB.QueryRowContext(ctx, `SELECT id FROM stream_gnmi_gateways WHERE uuid = ?`, d.UUID).Scan(&id)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, ErrUnregistered
	}

	if err != nil {
		return 0, err
	}

	d.mu.Lock()
	d.gatewayID = id
	d.mu.Unlock()

	return id, nil
}

// ErrKeyChanged refuses a registration whose public key differs from the
// one Cacti holds for the UUID, as stream.php does.
var ErrKeyChanged = errors.New("Cacti holds another public key for this gateway; an administrator must delete the gateway in Cacti before it can register again")

// Register registers the gateway, or updates its registration.  As through
// stream.php, another public key for a known UUID is refused, and the name
// an administrator gave the gateway is kept.  A new gateway waits Disabled for
// an administrator to Enable it, by the table's default, as the gateway needs
// no right to set it; only version 1.9 of the plugin made it Enabled.  Whether gateways may register themselves is
// not read, as Cacti's settings hold secrets a gateway must not reach.
func (d *Database) Register(ctx context.Context, r Registration) (Registered, error) {
	tx, err := d.DB.BeginTx(ctx, nil)
	if err != nil {
		return Registered{}, err
	}
	defer tx.Rollback() //nolint:errcheck // a committed transaction ignores it

	var (
		id      int
		key     sql.NullString
		name    string
		enabled string
	)

	err = tx.QueryRowContext(ctx, `SELECT id, public_key, name, enabled FROM stream_gnmi_gateways WHERE uuid = ? FOR UPDATE`, r.UUID).Scan(&id, &key, &name, &enabled)

	switch {
	case errors.Is(err, sql.ErrNoRows):
		name = r.Name
		res, err := tx.ExecContext(ctx, `INSERT INTO stream_gnmi_gateways
			(uuid, name, hostname, address, version, registration, public_key, last_seen, registered)
			VALUES (?, ?, ?, ?, ?, 'database', ?, NOW(), NOW())`,
			r.UUID, truncate(r.Name, 100), truncate(r.Hostname, 255), d.Address, truncate(r.Version, 32), r.PublicKey)
		if err != nil {
			return Registered{}, err
		}

		last, err := res.LastInsertId()
		if err != nil {
			return Registered{}, err
		}

		id = int(last)

		if err := tx.QueryRowContext(ctx, `SELECT enabled FROM stream_gnmi_gateways WHERE id = ?`, id).Scan(&enabled); err != nil {
			return Registered{}, err
		}

		if enabled != "" {
			if _, err := tx.ExecContext(ctx, `UPDATE stream_gnmi_gateways SET enabled = '' WHERE id = ?`, id); err != nil {
				return Registered{}, fmt.Errorf("update the Stream plugin in Cacti, whose version 1.9 Enables a gateway that registers itself: %w", err)
			}

			enabled = ""
		}
	case err != nil:
		return Registered{}, err
	default:
		if key.String != r.PublicKey {
			return Registered{}, ErrKeyChanged
		}

		if _, err := tx.ExecContext(ctx, `UPDATE stream_gnmi_gateways
			SET hostname = ?, address = ?, version = ?, registration = 'database', last_seen = NOW(), registered = NOW()
			WHERE id = ?`,
			truncate(r.Hostname, 255), d.Address, truncate(r.Version, 32), id); err != nil {
			return Registered{}, err
		}
	}

	if err := tx.Commit(); err != nil {
		return Registered{}, err
	}

	d.mu.Lock()
	d.gatewayID = id
	d.mu.Unlock()

	return Registered{GatewayID: id, Name: name, Enabled: enabled == "on", PollInterval: DefaultPollInterval}, nil
}

// Config reads the gateway's devices and classes.
func (d *Database) Config(ctx context.Context) (Config, error) {
	var cfg Config

	id, err := d.id(ctx)
	if err != nil {
		return cfg, err
	}

	var enabled string

	err = d.DB.QueryRowContext(ctx, `SELECT name, enabled FROM stream_gnmi_gateways WHERE id = ?`, id).Scan(&cfg.Gateway.Name, &enabled)
	if errors.Is(err, sql.ErrNoRows) {
		d.forget()

		return cfg, ErrUnregistered
	}

	if err != nil {
		return cfg, err
	}

	_, _ = d.DB.ExecContext(ctx, `UPDATE stream_gnmi_gateways SET last_seen = NOW() WHERE id = ?`, id)

	cfg.Gateway.ID = id
	cfg.Gateway.Enabled = enabled == "on"
	cfg.PollInterval = DefaultPollInterval

	// One snapshot for the devices and their classes, so a device saved meanwhile is read wholly before or after its save
	tx, err := d.DB.BeginTx(ctx, &sql.TxOptions{Isolation: sql.LevelRepeatableRead, ReadOnly: true})
	if err != nil {
		return cfg, err
	}
	defer func() { _ = tx.Rollback() }()

	// Only the copy Cacti sealed to this gateway's key is read, and a profile's user name; Cacti's encrypted passwords are not
	rows, err := tx.QueryContext(ctx, `SELECT t.id, t.name, t.address, t.port,
		IF(t.credential_id > 0, IFNULL((SELECT c.username FROM stream_gnmi_credentials AS c WHERE c.id = t.credential_id), t.username), t.username),
		IF(IFNULL(t.sealed_password, '') != '', t.sealed_password, IF(IFNULL(t.password, '') LIKE 'rsa-oaep:%', t.password, '')),
		t.tls, t.tls_server_name, t.origin, t.encoding, t.mode, t.sample_interval, t.enabled, t.desired_state
		FROM stream_gnmi_targets AS t
		WHERE t.gateway_id = ?
		ORDER BY t.id`, id)
	if err != nil {
		return cfg, err
	}
	defer rows.Close()

	index := map[int]int{}

	for rows.Next() {
		var t collector.Target
		var targetEnabled, desired string

		if err := rows.Scan(&t.ID, &t.Name, &t.Address, &t.Port, &t.Username, &t.SealedPassword, &t.TLS, &t.TLSServerName,
			&t.Origin, &t.Encoding, &t.Mode, &t.SampleInterval, &targetEnabled, &desired); err != nil {
			return cfg, err
		}

		switch {
		case desired == collector.StateRemove:
			t.State = collector.StateRemove
		case cfg.Gateway.Enabled && targetEnabled == "on":
			t.State = collector.StateActive
		default:
			t.State = collector.StateDisabled
		}

		// Credentials come only with a device to stream from, as through stream.php
		if t.State != collector.StateActive {
			t.Username, t.SealedPassword = "", ""
		}

		index[t.ID] = len(cfg.Targets)
		cfg.Targets = append(cfg.Targets, t)
	}

	if err := rows.Err(); err != nil {
		return cfg, err
	}

	_ = rows.Close()

	crows, err := tx.QueryContext(ctx, `SELECT tc.target_id, tc.class, tc.path
		FROM stream_gnmi_target_classes AS tc
		INNER JOIN stream_gnmi_targets AS t
		ON t.id = tc.target_id
		WHERE t.gateway_id = ?
		ORDER BY tc.target_id, tc.class`, id)
	if err != nil {
		return cfg, err
	}
	defer crows.Close()

	for crows.Next() {
		var tid int
		var c collector.Class

		if err := crows.Scan(&tid, &c.Class, &c.Path); err != nil {
			return cfg, err
		}

		if i, ok := index[tid]; ok {
			cfg.Targets[i].Classes = append(cfg.Targets[i].Classes, c)
		}
	}

	if err := crows.Err(); err != nil {
		return cfg, err
	}

	return cfg, tx.Commit()
}

// Status records the gateway's status, and deletes the devices it stopped
// streaming from on removal.
func (d *Database) Status(ctx context.Context, s StatusReport) error {
	id, err := d.id(ctx)
	if err != nil {
		return err
	}

	res, err := d.DB.ExecContext(ctx, `UPDATE stream_gnmi_gateways
		SET backlog = ?, status_message = ?, last_seen = NOW()
		WHERE id = ?`, s.Backlog, truncate(s.Message, 255), id)
	if err != nil {
		return err
	}

	if n, _ := res.RowsAffected(); n == 0 {
		var exists int
		if err := d.DB.QueryRowContext(ctx, `SELECT COUNT(*) FROM stream_gnmi_gateways WHERE id = ?`, id).Scan(&exists); err == nil && exists == 0 {
			d.forget()

			return ErrUnregistered
		}
	}

	// One device that cannot be written does not keep the others' status from Cacti
	var failed []error

	for _, t := range s.Targets {

		// status_changed is assigned before status, as MySQL assigns from left to right
		if _, err := d.DB.ExecContext(ctx, `UPDATE stream_gnmi_targets
			SET status_changed = IF(status != IF(desired_state = 'remove', 'removing', ?), NOW(), status_changed),
			status = IF(desired_state = 'remove', 'removing', ?),
			status_message = ?,
			last_update = IF(? > 0, FROM_UNIXTIME(?), last_update),
			updates = ?
			WHERE id = ?
			AND gateway_id = ?`,
			t.Status, t.Status, truncate(t.Message, 255), t.LastUpdate, t.LastUpdate, t.Updates, t.ID, id); err != nil {
			failed = append(failed, fmt.Errorf("updating device %d: %w", t.ID, err))
		}
	}

	for _, tid := range s.Removed {
		if err := d.removed(ctx, id, tid); err != nil {
			failed = append(failed, fmt.Errorf("removing device %d: %w", tid, err))
		}
	}

	return errors.Join(failed...)
}

// removed deletes a device the gateway stopped on removal, unless it was
// put back in the meantime.
func (d *Database) removed(ctx context.Context, gatewayID, targetID int) error {
	tx, err := d.DB.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback() //nolint:errcheck // a committed transaction ignores it

	res, err := tx.ExecContext(ctx, `DELETE FROM stream_gnmi_targets WHERE id = ? AND gateway_id = ? AND desired_state = 'remove'`, targetID, gatewayID)
	if err != nil {
		return err
	}

	if n, _ := res.RowsAffected(); n > 0 {
		if _, err := tx.ExecContext(ctx, `DELETE FROM stream_gnmi_target_classes WHERE target_id = ?`, targetID); err != nil {
			return err
		}
	}

	return tx.Commit()
}

func (d *Database) forget() {
	d.mu.Lock()
	d.gatewayID = 0
	d.mu.Unlock()
}

func truncate(s string, n int) string {
	return text.Truncate(strings.TrimSpace(s), n)
}
