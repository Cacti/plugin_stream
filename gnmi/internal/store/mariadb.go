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

package store

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
)

// schema is the local database, created when the gateway starts.
var schema = []string{
	`CREATE TABLE IF NOT EXISTS gateway_identity (
		id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
		uuid CHAR(36) NOT NULL,
		private_key TEXT NOT NULL,
		created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='The UUID and key pair this gateway registers with'`,
	`CREATE TABLE IF NOT EXISTS gnmi_targets (
		id INT UNSIGNED NOT NULL PRIMARY KEY,
		name VARCHAR(64) NOT NULL,
		address VARCHAR(255) NOT NULL,
		port INT UNSIGNED NOT NULL,
		username VARCHAR(100) NOT NULL DEFAULT '',
		password TEXT NULL COMMENT 'Sealed to this gateway key, as Cacti sent it',
		tls VARCHAR(20) NOT NULL DEFAULT 'tls',
		tls_server_name VARCHAR(255) NOT NULL DEFAULT '',
		origin VARCHAR(64) NOT NULL DEFAULT '',
		encoding VARCHAR(10) NOT NULL DEFAULT 'proto',
		mode VARCHAR(20) NOT NULL DEFAULT 'sample',
		sample_interval INT UNSIGNED NOT NULL DEFAULT 60,
		state VARCHAR(10) NOT NULL DEFAULT 'active',
		status VARCHAR(20) NOT NULL DEFAULT '',
		status_message VARCHAR(255) NOT NULL DEFAULT '',
		last_update TIMESTAMP NULL DEFAULT NULL,
		updates BIGINT UNSIGNED NOT NULL DEFAULT 0,
		updated TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='The gNMI devices Cacti last configured, so streaming carries on while Cacti is unreachable'`,
	`CREATE TABLE IF NOT EXISTS gnmi_target_classes (
		target_id INT UNSIGNED NOT NULL,
		class VARCHAR(64) NOT NULL,
		path VARCHAR(512) NOT NULL,
		PRIMARY KEY (target_id, class)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='The classes (subscription paths) of each device'`,
	`CREATE TABLE IF NOT EXISTS pending_removals (
		target_id INT UNSIGNED NOT NULL PRIMARY KEY,
		removed TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
	) ENGINE=InnoDB COMMENT='Devices stopped on removal, until Cacti is told'`,
	`CREATE TABLE IF NOT EXISTS stream_cache (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
		created TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
		metrics INT UNSIGNED NOT NULL DEFAULT 0,
		payload LONGBLOB NOT NULL COMMENT 'gzip compressed Telegraf JSON',
		KEY created (created)
	) ENGINE=InnoDB COMMENT='Batches of metrics cached while Cacti cannot be reached'`,
	`ALTER TABLE stream_cache ADD COLUMN IF NOT EXISTS bytes INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Length of the payload'`,
}

// Local is the gateway's local MariaDB database.
type Local struct {
	db *sql.DB
}

// OpenLocal opens the local database and creates its tables.
func OpenLocal(ctx context.Context, db *sql.DB) (*Local, error) {
	if err := db.PingContext(ctx); err != nil {
		return nil, err
	}

	for _, stmt := range schema {
		if _, err := db.ExecContext(ctx, stmt); err != nil {
			return nil, fmt.Errorf("creating the local tables: %w", err)
		}
	}

	// Batches cached by an earlier version have no length yet.  A failure, as on a full disk, must not
	// keep the gateway from starting: those batches are then only bounded by their number and age
	if _, err := db.ExecContext(ctx, `UPDATE stream_cache SET bytes = OCTET_LENGTH(payload) WHERE bytes = 0`); err != nil {
		slog.Warn("cannot measure the batches already cached", "error", err)
	}

	return &Local{db: db}, nil
}

// Identity returns the stored UUID and private key, if any.
func (l *Local) Identity(ctx context.Context) (string, string, bool, error) {
	var uuid, key string

	err := l.db.QueryRowContext(ctx, `SELECT uuid, private_key FROM gateway_identity WHERE id = 1`).Scan(&uuid, &key)
	if errors.Is(err, sql.ErrNoRows) {
		return "", "", false, nil
	}

	return uuid, key, err == nil, err
}

// SaveIdentity stores the identity.
func (l *Local) SaveIdentity(ctx context.Context, uuid, privatePEM string) error {
	_, err := l.db.ExecContext(ctx, `REPLACE INTO gateway_identity (id, uuid, private_key) VALUES (1, ?, ?)`, uuid, privatePEM)

	return err
}

// SaveTargets replaces the stored devices with those Cacti configured.
func (l *Local) SaveTargets(ctx context.Context, targets []collector.Target) error {
	tx, err := l.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback() //nolint:errcheck // a committed transaction ignores it

	if _, err := tx.ExecContext(ctx, `DELETE FROM gnmi_target_classes`); err != nil {
		return err
	}

	ids := make([]interface{}, 0, len(targets))
	for _, t := range targets {
		ids = append(ids, t.ID)
	}

	if len(ids) > 0 {
		if _, err := tx.ExecContext(ctx, `DELETE FROM gnmi_targets WHERE id NOT IN (?`+strings.Repeat(",?", len(ids)-1)+`)`, ids...); err != nil {
			return err
		}
	} else if _, err := tx.ExecContext(ctx, `DELETE FROM gnmi_targets`); err != nil {
		return err
	}

	for _, t := range targets {
		if _, err := tx.ExecContext(ctx, `INSERT INTO gnmi_targets
			(id, name, address, port, username, password, tls, tls_server_name, origin, encoding, mode, sample_interval, state)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE name = VALUES(name), address = VALUES(address), port = VALUES(port),
			username = VALUES(username), password = VALUES(password), tls = VALUES(tls),
			tls_server_name = VALUES(tls_server_name), origin = VALUES(origin), encoding = VALUES(encoding),
			mode = VALUES(mode), sample_interval = VALUES(sample_interval), state = VALUES(state), updated = NOW()`,
			t.ID, t.Name, t.Address, t.Port, t.Username, t.SealedPassword, t.TLS, t.TLSServerName, t.Origin, t.Encoding, t.Mode, t.SampleInterval, t.State); err != nil {
			return err
		}

		for _, c := range t.Classes {
			if _, err := tx.ExecContext(ctx, `INSERT INTO gnmi_target_classes (target_id, class, path) VALUES (?, ?, ?)`, t.ID, c.Class, c.Path); err != nil {
				return err
			}
		}
	}

	return tx.Commit()
}

// LoadTargets returns the devices Cacti last configured.
func (l *Local) LoadTargets(ctx context.Context) ([]collector.Target, error) {
	rows, err := l.db.QueryContext(ctx, `SELECT id, name, address, port, username, IFNULL(password, ''), tls, tls_server_name,
		origin, encoding, mode, sample_interval, state
		FROM gnmi_targets
		ORDER BY id`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var targets []collector.Target
	index := map[int]int{}

	for rows.Next() {
		var t collector.Target

		if err := rows.Scan(&t.ID, &t.Name, &t.Address, &t.Port, &t.Username, &t.SealedPassword, &t.TLS, &t.TLSServerName,
			&t.Origin, &t.Encoding, &t.Mode, &t.SampleInterval, &t.State); err != nil {
			return nil, err
		}

		index[t.ID] = len(targets)
		targets = append(targets, t)
	}

	if err := rows.Err(); err != nil {
		return nil, err
	}

	crows, err := l.db.QueryContext(ctx, `SELECT target_id, class, path FROM gnmi_target_classes ORDER BY target_id, class`)
	if err != nil {
		return nil, err
	}
	defer crows.Close()

	for crows.Next() {
		var id int
		var c collector.Class

		if err := crows.Scan(&id, &c.Class, &c.Path); err != nil {
			return nil, err
		}

		if i, ok := index[id]; ok {
			targets[i].Classes = append(targets[i].Classes, c)
		}
	}

	return targets, crows.Err()
}

// SaveStatuses records each device's status, for operators reading the
// local database.
func (l *Local) SaveStatuses(ctx context.Context, statuses []collector.Status) error {
	var failed []error

	for _, s := range statuses {
		var last interface{}
		if s.LastUpdate > 0 {
			last = time.Unix(s.LastUpdate, 0).UTC()
		}

		if _, err := l.db.ExecContext(ctx, `UPDATE gnmi_targets
			SET status = ?, status_message = ?, last_update = IFNULL(?, last_update), updates = ?
			WHERE id = ?`,
			s.Status, s.Message, last, s.Updates, s.ID); err != nil {
			failed = append(failed, fmt.Errorf("saving the status of device %d: %w", s.ID, err))
		}
	}

	return errors.Join(failed...)
}

// AddPendingRemovals remembers devices stopped on removal until Cacti is told.
func (l *Local) AddPendingRemovals(ctx context.Context, ids []int) error {
	for _, id := range ids {
		if _, err := l.db.ExecContext(ctx, `INSERT IGNORE INTO pending_removals (target_id) VALUES (?)`, id); err != nil {
			return err
		}
	}

	return nil
}

// PendingRemovals returns the removals Cacti has not been told of.
func (l *Local) PendingRemovals(ctx context.Context) ([]int, error) {
	rows, err := l.db.QueryContext(ctx, `SELECT target_id FROM pending_removals ORDER BY target_id`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	var ids []int

	for rows.Next() {
		var id int

		if err := rows.Scan(&id); err != nil {
			return nil, err
		}

		ids = append(ids, id)
	}

	return ids, rows.Err()
}

// ClearPendingRemovals forgets removals Cacti was told of.
func (l *Local) ClearPendingRemovals(ctx context.Context, ids []int) error {
	for _, id := range ids {
		if _, err := l.db.ExecContext(ctx, `DELETE FROM pending_removals WHERE target_id = ?`, id); err != nil {
			return err
		}
	}

	return nil
}

// Push caches a batch.
func (l *Local) Push(ctx context.Context, payload []byte, metrics int) error {
	z, err := compress(payload)
	if err != nil {
		return err
	}

	_, err = l.db.ExecContext(ctx, `INSERT INTO stream_cache (metrics, payload, bytes) VALUES (?, ?, ?)`, metrics, z, len(z))

	return err
}

// Oldest returns the oldest cached batch, or nil.
func (l *Local) Oldest(ctx context.Context) (*Batch, error) {
	return l.Next(ctx, 0)
}

// Next returns the oldest cached batch after the one with this id, or nil.
func (l *Local) Next(ctx context.Context, id int64) (*Batch, error) {
	var b Batch
	var z []byte

	err := l.db.QueryRowContext(ctx, `SELECT id, created, metrics, payload FROM stream_cache WHERE id > ? ORDER BY id LIMIT 1`, id).Scan(&b.ID, &b.Created, &b.Metrics, &z)
	if errors.Is(err, sql.ErrNoRows) {
		return nil, nil
	}

	if err != nil {
		return nil, err
	}

	if b.Payload, err = decompress(z); err != nil {
		// A batch that cannot be read is dropped rather than blocking every batch after it
		_ = l.Delete(ctx, b.ID)

		return nil, fmt.Errorf("dropped unreadable cached batch %d: %w", b.ID, err)
	}

	return &b, nil
}

// Replace gives a cached batch other contents, keeping its place.
func (l *Local) Replace(ctx context.Context, id int64, payload []byte, metrics int) error {
	z, err := compress(payload)
	if err != nil {
		return err
	}

	_, err = l.db.ExecContext(ctx, `UPDATE stream_cache SET metrics = ?, payload = ?, bytes = ? WHERE id = ?`, metrics, z, len(z), id)

	return err
}

// Delete removes a cached batch.
func (l *Local) Delete(ctx context.Context, id int64) error {
	_, err := l.db.ExecContext(ctx, `DELETE FROM stream_cache WHERE id = ?`, id)

	return err
}

// Count returns the number of cached batches.
func (l *Local) Count(ctx context.Context) (int, error) {
	var n int

	err := l.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM stream_cache`).Scan(&n)

	return n, err
}

// Trim drops cached batches older than limits.Age, then the oldest beyond
// limits.Rows and limits.Bytes.
func (l *Local) Trim(ctx context.Context, limits Limits) (Trimmed, error) {
	var dropped Trimmed

	if limits.Age > 0 {
		if err := l.drop(ctx, &dropped, `DELETE FROM stream_cache WHERE created < NOW(3) - INTERVAL ? SECOND RETURNING metrics`, int64(limits.Age.Seconds())); err != nil {
			return dropped, err
		}
	}

	if limits.Rows > 0 {
		count, err := l.Count(ctx)
		if err != nil {
			return dropped, err
		}

		if count > limits.Rows {
			if err := l.drop(ctx, &dropped, `DELETE FROM stream_cache ORDER BY id LIMIT ? RETURNING metrics`, count-limits.Rows); err != nil {
				return dropped, err
			}
		}
	}

	if limits.Bytes > 0 {
		var size int64

		if err := l.db.QueryRowContext(ctx, `SELECT IFNULL(SUM(bytes), 0) FROM stream_cache`).Scan(&size); err != nil {
			return dropped, err
		}

		if size > limits.Bytes {
			// The newest batch that no longer fits, counting from the newest one
			var last int64

			if err := l.db.QueryRowContext(ctx, `SELECT id FROM (SELECT id, SUM(bytes) OVER (ORDER BY id DESC) AS total FROM stream_cache) AS newest
				WHERE total > ? ORDER BY id DESC LIMIT 1`, limits.Bytes).Scan(&last); err != nil {
				return dropped, err
			}

			if err := l.drop(ctx, &dropped, `DELETE FROM stream_cache WHERE id <= ? RETURNING metrics`, last); err != nil {
				return dropped, err
			}
		}
	}

	return dropped, nil
}

// drop runs a DELETE that returns the metrics of each batch it deletes.
func (l *Local) drop(ctx context.Context, dropped *Trimmed, query string, args ...interface{}) error {
	rows, err := l.db.QueryContext(ctx, query, args...)
	if err != nil {
		return err
	}
	defer rows.Close()

	for rows.Next() {
		var metrics int

		if err := rows.Scan(&metrics); err != nil {
			return err
		}

		dropped.add(metrics)
	}

	return rows.Err()
}
