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

// Package store keeps the gateway's state in its local MariaDB database:
// its identity, the devices and classes Cacti last configured, removals
// not yet confirmed to Cacti, and the batches of metrics cached while Cacti
// cannot be reached.  An in-memory cache stands in while that database is
// unavailable too.
package store

import (
	"bytes"
	"compress/gzip"
	"context"
	"io"
	"sync"
	"time"
)

// Batch is a cached batch of metrics.
type Batch struct {
	ID      int64
	Created time.Time
	Metrics int
	Payload []byte
}

// Cache holds batches until Cacti takes them, oldest first.
type Cache interface {
	Push(ctx context.Context, payload []byte, metrics int) error
	Oldest(ctx context.Context) (*Batch, error)
	// Next returns the oldest batch after the one with this id, or nil
	Next(ctx context.Context, id int64) (*Batch, error)
	// Replace gives a batch other contents, keeping its place
	Replace(ctx context.Context, id int64, payload []byte, metrics int) error
	Delete(ctx context.Context, id int64) error
	Count(ctx context.Context) (int, error)
	Trim(ctx context.Context, limits Limits) (Trimmed, error)
}

// Limits bound a cache; 0 is no limit.
type Limits struct {
	Rows  int
	Bytes int64 // of the payloads as the cache stores them
	Age   time.Duration
}

// Trimmed counts what Trim dropped.
type Trimmed struct {
	Batches int
	Metrics int
}

func (t *Trimmed) add(metrics int) {
	t.Batches++
	t.Metrics += metrics
}

// Memory is a bounded in-memory Cache.
type Memory struct {
	mu      sync.Mutex
	next    int64
	batches []Batch
	max     int
	now     func() time.Time
}

// NewMemory creates an in-memory cache keeping at most max batches; the
// oldest are dropped beyond it.
func NewMemory(max int) *Memory {
	return &Memory{max: max, now: time.Now}
}

// Push adds a batch.
func (m *Memory) Push(_ context.Context, payload []byte, metrics int) error {
	m.mu.Lock()
	defer m.mu.Unlock()

	m.next++
	m.batches = append(m.batches, Batch{ID: m.next, Created: m.now(), Metrics: metrics, Payload: payload})

	if m.max > 0 && len(m.batches) > m.max {
		m.batches = m.batches[len(m.batches)-m.max:]
	}

	return nil
}

// Oldest returns the oldest batch, or nil.
func (m *Memory) Oldest(_ context.Context) (*Batch, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	if len(m.batches) == 0 {
		return nil, nil
	}

	b := m.batches[0]

	return &b, nil
}

// Next returns the oldest batch after the one with this id, or nil.
func (m *Memory) Next(_ context.Context, id int64) (*Batch, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	for _, b := range m.batches {
		if b.ID > id {
			return &b, nil
		}
	}

	return nil, nil
}

// Replace gives a batch other contents, keeping its place.
func (m *Memory) Replace(_ context.Context, id int64, payload []byte, metrics int) error {
	m.mu.Lock()
	defer m.mu.Unlock()

	for i := range m.batches {
		if m.batches[i].ID == id {
			m.batches[i].Payload, m.batches[i].Metrics = payload, metrics

			break
		}
	}

	return nil
}

// Delete removes a batch.
func (m *Memory) Delete(_ context.Context, id int64) error {
	m.mu.Lock()
	defer m.mu.Unlock()

	for i, b := range m.batches {
		if b.ID == id {
			m.batches = append(m.batches[:i], m.batches[i+1:]...)

			break
		}
	}

	return nil
}

// Count returns the number of batches.
func (m *Memory) Count(_ context.Context) (int, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	return len(m.batches), nil
}

// Trim drops the oldest batches while they are beyond the limits.
func (m *Memory) Trim(_ context.Context, limits Limits) (Trimmed, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	var (
		dropped Trimmed
		size    int64
	)

	for _, b := range m.batches {
		size += int64(len(b.Payload))
	}

	cutoff := m.now().Add(-limits.Age)

	for len(m.batches) > 0 {
		oldest := m.batches[0]

		if !(limits.Age > 0 && oldest.Created.Before(cutoff)) && !(limits.Rows > 0 && len(m.batches) > limits.Rows) &&
			!(limits.Bytes > 0 && size > limits.Bytes) {
			break
		}

		size -= int64(len(oldest.Payload))
		dropped.add(oldest.Metrics)

		// Cleared, so the dropped payload is not kept alive by the array behind the slice
		m.batches[0] = Batch{}
		m.batches = m.batches[1:]
	}

	return dropped, nil
}

func compress(b []byte) ([]byte, error) {
	var buf bytes.Buffer

	w := gzip.NewWriter(&buf)

	if _, err := w.Write(b); err != nil {
		return nil, err
	}

	if err := w.Close(); err != nil {
		return nil, err
	}

	return buf.Bytes(), nil
}

func decompress(b []byte) ([]byte, error) {
	r, err := gzip.NewReader(bytes.NewReader(b))
	if err != nil {
		return nil, err
	}
	defer r.Close()

	return io.ReadAll(r)
}
