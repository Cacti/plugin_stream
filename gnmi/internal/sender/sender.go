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

// Package sender batches metrics and posts them to Cacti's stream.php.
// Batches that cannot be delivered are cached in the local database, or in
// memory while that is unavailable too, and sent again oldest first once
// Cacti answers; while any are cached, new batches queue behind them, so
// Cacti receives every device's samples in time order.
package sender

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"sync"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// Poster delivers a batch to Cacti.
type Poster interface {
	Post(ctx context.Context, body []byte) error
}

// DropError marks a batch Cacti will never take, such as a malformed one,
// which is dropped rather than retried.
type DropError struct {
	Err error
}

func (e *DropError) Error() string { return e.Err.Error() }

func (e *DropError) Unwrap() error { return e.Err }

// Permanent marks an error as one retrying cannot fix.
func Permanent(err error) error {
	return &DropError{Err: err}
}

// Options configure a Sender.
type Options struct {
	BatchSize     int
	MaxBatchBytes int
	FlushInterval time.Duration
	RetryInterval time.Duration
	// DrainPerRound bounds the cached batches sent before new metrics are read again.
	DrainPerRound int
	CacheMaxRows  int
	CacheMaxAge   time.Duration
	// CacheMaxBytes bounds the payloads cached in the local database, and
	// CacheMemoryMaxBytes those held in memory; 0 is no limit.
	CacheMaxBytes       int64
	CacheMemoryMaxBytes int64
	// ShutdownTimeout bounds the last send at shutdown.
	ShutdownTimeout time.Duration
	Logger          *slog.Logger
}

// Stats describe the sender for status reports.
type Stats struct {
	Backlog     int       `json:"backlog"`
	Sent        uint64    `json:"sent"`
	Cached      uint64    `json:"cached"`
	Dropped     uint64    `json:"dropped"`
	LastSuccess time.Time `json:"last_success"`
	LastError   string    `json:"last_error"`
}

// Sender batches and delivers metrics.
type Sender struct {
	poster   Poster
	primary  store.Cache
	fallback *store.Memory
	opts     Options

	mu    sync.Mutex
	stats Stats

	buf      []metric.Metric
	bufBytes int

	// nextTry is when Cacti may be tried again after a failed send
	nextTry time.Time

	// What the cache limits dropped since it was last logged
	trimmed    store.Trimmed
	trimLogged time.Time
}

// dropLogInterval is the least time between logging what the cache limits dropped.
const dropLogInterval = time.Minute

// batchEnvelope is the length of {"metrics":[]} around a batch's metrics.
const batchEnvelope = 14

// New creates a sender.  primary may be nil when there is no local database.
func New(poster Poster, primary store.Cache, opts Options) *Sender {
	if opts.BatchSize <= 0 {
		opts.BatchSize = 2000
	}

	if opts.MaxBatchBytes <= 0 {
		opts.MaxBatchBytes = 4 << 20
	}

	if opts.FlushInterval <= 0 {
		opts.FlushInterval = 5 * time.Second
	}

	if opts.RetryInterval <= 0 {
		opts.RetryInterval = 15 * time.Second
	}

	if opts.DrainPerRound <= 0 {
		opts.DrainPerRound = 20
	}

	if opts.ShutdownTimeout <= 0 {
		opts.ShutdownTimeout = 10 * time.Second
	}

	if opts.Logger == nil {
		opts.Logger = slog.Default()
	}

	return &Sender{poster: poster, primary: primary, fallback: store.NewMemory(0), opts: opts}
}

// Stats returns the sender's counters.
func (s *Sender) Stats() Stats {
	s.mu.Lock()
	defer s.mu.Unlock()

	return s.stats
}

// Run reads metrics until in is closed, then sends or caches what remains.
// Once ctx ends, as at shutdown, a send in progress is cancelled and its
// batch cached, and later batches are cached rather than sent, while the
// metrics still arriving are read until in is closed.
func (s *Sender) Run(ctx context.Context, in <-chan metric.Metric) {
	flush := time.NewTicker(s.opts.FlushInterval)
	defer flush.Stop()

	retry := time.NewTimer(0)
	defer retry.Stop()

	done := ctx.Done()

	var trimmed time.Time

	for {
		select {
		case m, ok := <-in:
			if !ok {
				s.shutdown()

				return
			}

			s.add(ctx, m)
		case <-flush.C:
			s.flush(ctx)
		case <-retry.C:
			more := s.drain(ctx)

			// Draining comes back every 100ms; the limits need not be checked that often
			if time.Since(trimmed) >= min(s.opts.RetryInterval, 10*time.Second) {
				s.trim(ctx)
				trimmed = time.Now()
			}

			s.updateBacklog(ctx)

			if more {
				retry.Reset(100 * time.Millisecond)
			} else {
				retry.Reset(s.opts.RetryInterval)
			}
		case <-done:
			// Stop waiting for the end of ctx; the input is read until it is closed
			done = nil
		}
	}
}

// shutdown sends or caches the metrics still buffered, and moves batches
// held in memory to the local database, so a restart loses none of them.
func (s *Sender) shutdown() {
	ctx, cancel := context.WithTimeout(context.Background(), s.opts.ShutdownTimeout)
	defer cancel()

	s.flush(ctx)

	if s.primary == nil {
		return
	}

	for {
		b, _ := s.fallback.Oldest(context.Background())
		if b == nil {
			return
		}

		if err := s.store(s.primary, b.Payload, b.Metrics); err != nil {
			s.opts.Logger.Error("batches held in memory are lost at shutdown", "error", err)

			return
		}

		_ = s.fallback.Delete(context.Background(), b.ID)
	}
}

// store writes a batch to a cache with a context of its own, so a send that
// used up its time, such as at shutdown, does not also fail the write.
func (s *Sender) store(c store.Cache, body []byte, n int) error {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()

	return c.Push(ctx, body, n)
}

// add buffers a metric, sending the batch once it is full.  Batches are
// sized by their encoded length, so none passes MaxBatchBytes, which Cacti
// would refuse whole; a metric too large for any batch is dropped alone.
func (s *Sender) add(ctx context.Context, m metric.Metric) {
	encoded, err := json.Marshal(m)
	if err != nil {
		s.opts.Logger.Error("dropping a metric that cannot be encoded", "class", m.Name, "error", err)
		s.count(func(st *Stats) { st.Dropped++ })

		return
	}

	// Each metric after the first adds a comma
	size := len(encoded) + 1

	if size+batchEnvelope > s.opts.MaxBatchBytes {
		s.opts.Logger.Error("dropping a metric larger than a batch may be", "class", m.Name, "bytes", len(encoded))
		s.count(func(st *Stats) { st.Dropped++ })

		return
	}

	if len(s.buf) > 0 && s.bufBytes+size+batchEnvelope > s.opts.MaxBatchBytes {
		s.flush(ctx)
	}

	s.buf = append(s.buf, m)
	s.bufBytes += size

	if len(s.buf) >= s.opts.BatchSize || s.bufBytes+batchEnvelope >= s.opts.MaxBatchBytes {
		s.flush(ctx)
	}
}

// flush sends the buffered metrics, or caches them behind the backlog.
func (s *Sender) flush(ctx context.Context) {
	if len(s.buf) == 0 {
		return
	}

	body, err := metric.Batch(s.buf)
	n := len(s.buf)

	s.buf = nil
	s.bufBytes = 0

	if err != nil {
		s.opts.Logger.Error("dropping a batch that cannot be encoded", "error", err)
		s.count(func(st *Stats) { st.Dropped += uint64(n) })

		return
	}

	if pending, known := s.backlog(ctx); pending > 0 || !known {
		s.cache(ctx, body, n)
		s.drain(ctx)
		s.updateBacklog(ctx)

		return
	}

	err = s.poster.Post(ctx, body)

	switch {
	case err == nil:
		s.count(func(st *Stats) {
			st.Sent += uint64(n)
			st.LastSuccess = time.Now()
			st.LastError = ""
		})
	case isDrop(err):
		s.opts.Logger.Error("Cacti refused a batch; dropping it", "metrics", n, "error", err)
		s.count(func(st *Stats) {
			st.Dropped += uint64(n)
			st.LastError = err.Error()
		})
	default:
		s.opts.Logger.Warn("Cacti is unavailable; caching the batch locally", "metrics", n, "error", err)
		s.count(func(st *Stats) { st.LastError = err.Error() })
		s.nextTry = time.Now().Add(s.opts.RetryInterval)
		s.cache(ctx, body, n)
		s.updateBacklog(ctx)
	}
}

// cache stores a batch in the local database, or in memory when that fails.
// While batches are held in memory, new ones queue behind them there, so
// moving them to the local database later keeps them in time order.
func (s *Sender) cache(ctx context.Context, body []byte, n int) {
	if held, _ := s.fallback.Count(ctx); s.primary != nil && held == 0 {
		err := s.store(s.primary, body, n)
		if err == nil {
			s.count(func(st *Stats) { st.Cached += uint64(n) })

			return
		}

		s.opts.Logger.Error("the local database cannot cache the batch; keeping it in memory", "error", err)
	}

	_ = s.fallback.Push(ctx, body, n)
	s.count(func(st *Stats) { st.Cached += uint64(n) })

	// At once, so memory never holds more than its limit
	s.trimCache(ctx, s.fallback, s.opts.CacheMemoryMaxBytes)
}

// oldest returns the oldest cached batch of either cache.  An error means
// the local database cannot be read, so which batch is oldest is unknown.
func (s *Sender) oldest(ctx context.Context) (*store.Batch, store.Cache, error) {
	var pb *store.Batch

	if s.primary != nil {
		b, err := s.primary.Oldest(ctx)
		if err != nil {
			return nil, nil, err
		}

		pb = b
	}

	mb, _ := s.fallback.Oldest(ctx)

	switch {
	case pb == nil && mb == nil:
		return nil, nil, nil
	case pb == nil:
		return mb, s.fallback, nil
	case mb == nil:
		return pb, s.primary, nil
	case mb.Created.Before(pb.Created):
		return mb, s.fallback, nil
	}

	return pb, s.primary, nil
}

// drain sends cached batches, oldest first, until one fails or a round's
// worth are sent.  It reports whether more remain to be sent now.  After a
// failed send it waits for the retry interval, so new batches are cached
// at once rather than each waiting on an unavailable Cacti.
func (s *Sender) drain(ctx context.Context) bool {
	if time.Now().Before(s.nextTry) {
		return false
	}

	for i := 0; i < s.opts.DrainPerRound; i++ {
		b, from, err := s.oldest(ctx)
		if err != nil {
			// Delivery waits for the local database, so a batch it holds is not sent after newer ones
			s.opts.Logger.Warn("cannot read the local cache; delivery waits for it", "error", err)

			return false
		}

		if b == nil {
			return false
		}

		err = s.poster.Post(ctx, b.Payload)

		if err != nil && !isDrop(err) {
			s.count(func(st *Stats) { st.LastError = err.Error() })
			s.nextTry = time.Now().Add(s.opts.RetryInterval)

			return false
		}

		if err != nil {
			s.opts.Logger.Error("Cacti refused a cached batch; dropping it", "metrics", b.Metrics, "error", err)
			s.count(func(st *Stats) { st.Dropped += uint64(b.Metrics) })
		} else {
			s.count(func(st *Stats) {
				st.Sent += uint64(b.Metrics)
				st.LastSuccess = time.Now()
				st.LastError = ""
			})
		}

		if err := from.Delete(ctx, b.ID); err != nil {
			s.opts.Logger.Error("cannot delete a sent batch from the cache", "error", err)

			return false
		}
	}

	return true
}

// trim bounds the caches by age, number and size.
func (s *Sender) trim(ctx context.Context) {
	if s.primary != nil {
		s.trimCache(ctx, s.primary, s.opts.CacheMaxBytes)
	}

	s.trimCache(ctx, s.fallback, s.opts.CacheMemoryMaxBytes)
}

// trimCache drops the oldest batches of a cache beyond its limits, counts
// their metrics as dropped and logs them, once in dropLogInterval at most.
func (s *Sender) trimCache(ctx context.Context, c store.Cache, maxBytes int64) {
	dropped, err := c.Trim(ctx, store.Limits{Rows: s.opts.CacheMaxRows, Bytes: maxBytes, Age: s.opts.CacheMaxAge})
	if err != nil {
		s.opts.Logger.Warn("cannot apply the cache limits", "error", err)
	}

	s.count(func(st *Stats) { st.Dropped += uint64(dropped.Metrics) })

	s.trimmed.Batches += dropped.Batches
	s.trimmed.Metrics += dropped.Metrics

	if s.trimmed.Batches == 0 || time.Since(s.trimLogged) < dropLogInterval {
		return
	}

	s.opts.Logger.Warn("dropped the oldest cached batches beyond the cache limits", "batches", s.trimmed.Batches, "metrics", s.trimmed.Metrics)

	s.trimmed, s.trimLogged = store.Trimmed{}, time.Now()
}

// backlog counts the cached batches.  Known is false when the local
// database cannot be counted, which may hold older batches, so new ones
// must queue behind it.
func (s *Sender) backlog(ctx context.Context) (n int, known bool) {
	n, _ = s.fallback.Count(ctx)

	if s.primary != nil {
		p, err := s.primary.Count(ctx)
		if err != nil {
			return n, false
		}

		n += p
	}

	return n, true
}

func (s *Sender) updateBacklog(ctx context.Context) {
	n, known := s.backlog(ctx)

	// An unknown backlog keeps the last count of the local database
	if known {
		s.count(func(st *Stats) { st.Backlog = n })
	}
}

func (s *Sender) count(update func(*Stats)) {
	s.mu.Lock()
	defer s.mu.Unlock()

	update(&s.stats)
}

func isDrop(err error) bool {
	var d *DropError

	return errors.As(err, &d)
}
