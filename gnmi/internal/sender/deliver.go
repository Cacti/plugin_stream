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

package sender

import (
	"context"
	"encoding/json"
	"errors"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// A batch Cacti answers that it cannot take is delivered in parts, so that
// one metric cannot hold back everything behind it.  It stays in its place in
// the cache, holding what is left of it, and is sent from its start: its
// metrics keep their order, and those taken are not sent again.

// FailedError is Cacti's answer that it could not take a batch.
type FailedError struct {
	Err error
	// Patient is set when the answer may as well mean that Cacti is away, so
	// it takes many more attempts before the batch is split.
	Patient bool
}

func (e *FailedError) Error() string { return e.Err.Error() }

func (e *FailedError) Unwrap() error { return e.Err }

// Failed marks an error as Cacti's answer that it could not take a batch.
func Failed(err error, patient bool) error {
	return &FailedError{Err: err, Patient: patient}
}

// RefusedError is Cacti refusing what a batch holds, as too large or
// malformed, so a part of it may still be taken.
type RefusedError struct{ Err error }

func (e *RefusedError) Error() string { return e.Err.Error() }

func (e *RefusedError) Unwrap() error { return e.Err }

// Refused marks an error as Cacti refusing what a batch holds.
func Refused(err error) error {
	return &RefusedError{Err: err}
}

// LaterError is Cacti's answer to try again after a time.
type LaterError struct {
	Err   error
	After time.Duration
}

func (e *LaterError) Error() string { return e.Err.Error() }

func (e *LaterError) Unwrap() error { return e.Err }

// Later marks an error as Cacti's answer to try again after a time.
func Later(err error, after time.Duration) error {
	return &LaterError{Err: err, After: after}
}

const (
	// failuresBeforeSplit and patientFailuresBeforeSplit are the attempts,
	// each a retry interval apart, before a failing batch is split.
	failuresBeforeSplit        = 3
	patientFailuresBeforeSplit = 20

	// refusedRounds is how often a batch of which nothing is taken is tried
	// before it is set aside, the wait doubling up to maxRefusedWait: about 80
	// minutes at the default retry interval.
	refusedRounds  = 20
	maxRefusedWait = 5 * time.Minute

	// maxRetryAfter bounds the wait Cacti may ask for.
	maxRetryAfter = time.Hour
)

// head is how far the delivery of the oldest cached batch has come.
type head struct {
	from store.Cache
	id   int64
	// metrics are those left, once the batch had to be decoded; nil before
	metrics []json.RawMessage
	// limit is the number of metrics tried at once; 0 is all of them
	limit int
	// failures of the part being tried, and probes made for a failing metric
	failures int
	probes   int
	// accepted is set while Cacti has taken something of the batch since a
	// metric of it was last dropped; stuck counts the rounds in which a
	// refused metric and another one were both refused
	accepted bool
	stuck    int
	// done is set once nothing is left to send but the batch could not be deleted
	done bool
}

func decode(body []byte) []json.RawMessage {
	var batch struct {
		Metrics []json.RawMessage `json:"metrics"`
	}

	if json.Unmarshal(body, &batch) != nil {
		return nil
	}

	return batch.Metrics
}

// encode cannot fail: the metrics were decoded from a batch.
func encode(metrics []json.RawMessage) []byte {
	body, _ := json.Marshal(map[string][]json.RawMessage{"metrics": metrics})

	return body
}

// seriesOf identifies the series a metric is a sample of.
func seriesOf(raw json.RawMessage) (key, name, source string) {
	var m struct {
		Name string            `json:"name"`
		Tags map[string]string `json:"tags"`
	}

	_ = json.Unmarshal(raw, &m)
	k, _ := json.Marshal(m)

	return string(k), m.Name, m.Tags["source"]
}

// wait notes a failed send and holds the next one back for the retry
// interval, or for as long as Cacti asked.
func (s *Sender) wait(err error) {
	s.count(func(st *Stats) { st.LastError = err.Error() })

	pause := s.opts.RetryInterval

	var later *LaterError

	if errors.As(err, &later) {
		pause = max(pause, min(later.After, maxRetryAfter))
	}

	s.nextTry = time.Now().Add(pause)
}

func (s *Sender) sent(n int) {
	s.count(func(st *Stats) {
		st.Sent += uint64(n)
		st.LastSuccess = time.Now()
		st.LastError = ""
	})
}

// record bounds a write of what was delivered, which the end of ctx does not
// stop: the batch would be sent again after a restart.
func record(ctx context.Context) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.WithoutCancel(ctx), 10*time.Second)
}

// save stores what is left of a batch, or deletes it when nothing is.
func (s *Sender) save(ctx context.Context, c store.Cache, id int64, left []json.RawMessage) error {
	ctx, cancel := record(ctx)
	defer cancel()

	if len(left) == 0 {
		return c.Delete(ctx, id)
	}

	return c.Replace(ctx, id, encode(left), len(left))
}

// finish deletes the head batch, which has nothing left to send.  While it
// cannot be deleted it is remembered, so it is not sent again and again; only
// a restart of the gateway sends it once more, which Cacti stores only once.
func (s *Sender) finish(ctx context.Context) bool {
	h := s.head
	h.done = true

	ctx, cancel := record(ctx)
	defer cancel()

	if err := h.from.Delete(ctx, h.id); err != nil {
		s.opts.Logger.Error("cannot delete a sent batch from the cache", "error", err)
		s.nextTry = time.Now().Add(s.opts.RetryInterval)

		return false
	}

	s.head = nil

	return true
}

// keep stores what is left of the head batch.  Failing that, the batch is
// still complete in the cache; what was sent of it is remembered while the
// gateway runs.
func (s *Sender) keep(ctx context.Context) bool {
	if len(s.head.metrics) == 0 {
		return s.finish(ctx)
	}

	if err := s.save(ctx, s.head.from, s.head.id, s.head.metrics); err != nil {
		s.opts.Logger.Error("cannot save what is left of a batch", "error", err)
	}

	return true
}

// deliver posts the head batch, or a part of it.  It reports whether
// delivery may go on at once.
func (s *Sender) deliver(ctx context.Context, from store.Cache, b *store.Batch) bool {
	if s.head == nil || s.head.from != from || s.head.id != b.ID {
		s.head = &head{from: from, id: b.ID}
	}

	h := s.head
	if h.done {
		return s.finish(ctx)
	}

	body, n := b.Payload, b.Metrics

	if h.metrics != nil {
		n = len(h.metrics)
		if h.limit > 0 {
			n = min(n, h.limit)
		}

		body = encode(h.metrics[:n])
	}

	err := s.poster.Post(ctx, body)

	var (
		failed  *FailedError
		refused *RefusedError
	)

	switch {
	case err == nil:
		s.sent(n)
		h.accepted, h.stuck = true, 0

		if h.metrics == nil {
			// A whole batch taken: what failed before is over
			s.suspect = false

			return s.finish(ctx)
		}

		h.metrics, h.failures = h.metrics[n:], 0
		if h.limit > 0 {
			h.limit = 2 * n
		}

		return s.keep(ctx)
	case isDrop(err):
		if h.metrics != nil {
			n = len(h.metrics)
		} else {
			n = b.Metrics
		}

		s.opts.Logger.Error("Cacti refused a cached batch; dropping it", "metrics", n, "error", err)
		s.count(func(st *Stats) {
			st.Dropped += uint64(n)
			st.LastError = err.Error()
		})

		return s.finish(ctx)
	case errors.As(err, &refused):
		return s.refusing(ctx, b, refused)
	case errors.As(err, &failed):
		return s.failing(ctx, b, failed)
	}

	s.wait(err)

	return false
}

// refusing handles Cacti refusing the part just tried: it is halved at once.
// A metric refused alone is dropped when Cacti has just taken another one of
// the batch.  Before that, a proxy or a wrong URL may be refusing everything,
// so another metric is tried first.
func (s *Sender) refusing(ctx context.Context, b *store.Batch, refused *RefusedError) bool {
	h := s.head
	s.count(func(st *Stats) { st.LastError = refused.Error() })

	if h.metrics == nil {
		if h.metrics = decode(b.Payload); len(h.metrics) == 0 {
			s.opts.Logger.Error("Cacti refused a cached batch; dropping it", "metrics", b.Metrics, "error", refused)
			s.count(func(st *Stats) { st.Dropped += uint64(b.Metrics) })

			return s.finish(ctx)
		}
	}

	part := len(h.metrics)
	if h.limit > 0 {
		part = min(part, h.limit)
	}

	if part > 1 {
		h.limit, h.failures = (part+1)/2, 0

		return true
	}

	if !h.accepted {
		return s.probe(ctx, refused)
	}

	_, name, source := seriesOf(h.metrics[0])
	s.lose(name, source, refused)

	// One at a time next, growing again as metrics are taken, so many refused ones cost few sends each
	h.metrics, h.limit, h.failures, h.accepted = h.metrics[1:], 1, 0, false

	return s.keep(ctx)
}

// failing handles Cacti's answer that it cannot take the part just tried:
// after some attempts the batch is halved, a part that fails is halved again,
// and a metric that fails alone is dropped if Cacti takes another one.
func (s *Sender) failing(ctx context.Context, b *store.Batch, failed *FailedError) bool {
	h := s.head
	h.failures++

	if h.metrics == nil {
		if h.metrics = decode(b.Payload); len(h.metrics) == 0 {
			h.metrics = nil
			s.wait(failed)

			return false
		}
	}

	part := len(h.metrics)
	if h.limit > 0 {
		part = min(part, h.limit)
	}

	need := failuresBeforeSplit

	switch {
	case s.suspect:
		// Metrics were dropped from an earlier batch that failed; do not wait again
		need = 1
	case failed.Patient && h.limit == 0:
		need = patientFailuresBeforeSplit
	}

	// Once a batch is being split, a part that fails is halved at once
	if part > 1 && (h.limit > 0 || h.failures >= need) {
		h.limit, h.failures = (part+1)/2, 0
		s.count(func(st *Stats) { st.LastError = failed.Error() })

		return true
	}

	if h.failures < need {
		s.wait(failed)

		return false
	}

	return s.probe(ctx, failed)
}

// probe tells a metric Cacti cannot store from a Cacti that stores nothing:
// it sends one other metric, and only when Cacti takes that sends the failing
// one once more, dropping it if that fails too.  The other one is taken from
// the next batch, or from further back in this one, and is never a later
// sample of a series than one that still waits.  One of another series than
// the failing metric is preferred; with none, a later sample of its series is
// tried and the failing one is dropped without the second send.
func (s *Sender) probe(ctx context.Context, cause error) bool {
	h := s.head

	type candidate struct {
		next *store.Batch
		from store.Cache
		all  []json.RawMessage
		i    int
		// own is set for a sample of the failing metric's series
		own bool
	}

	var here, there []candidate

	failing, name, source := seriesOf(h.metrics[0])
	waiting := map[string]bool{}

	for i := 1; i < len(h.metrics); i++ {
		key, _, _ := seriesOf(h.metrics[i])
		if !waiting[key] {
			here = append(here, candidate{all: h.metrics, i: i, own: key == failing})
			waiting[key] = true
		}
	}

	next, from, err := s.after(ctx, h.from, h.id)
	if err != nil {
		s.wait(err)

		return false
	}

	if next != nil {
		all := decode(next.Payload)

		for i := range all {
			if key, _, _ := seriesOf(all[i]); !waiting[key] {
				there = append(there, candidate{next: next, from: from, all: all, i: i, own: key == failing})
				// A later sample of this series must not be tried before it
				waiting[key] = true
			}
		}
	}

	// The next batch and this one in turn, as either may hold more that fails
	var others, own []candidate

	for i := 0; i < max(len(here), len(there)); i++ {
		for _, list := range [][]candidate{there, here} {
			switch {
			case i >= len(list):
			case list[i].own:
				own = append(own, list[i])
			default:
				others = append(others, list[i])
			}
		}
	}

	candidates := others
	if len(candidates) == 0 {
		candidates = own
	}

	if len(candidates) == 0 {
		return s.stuck(ctx, cause, cause)
	}

	c := candidates[h.probes%len(candidates)]

	if err := s.poster.Post(ctx, encode(c.all[c.i:c.i+1])); err != nil {
		h.probes++

		return s.stuck(ctx, cause, err)
	}

	s.sent(1)
	h.stuck = 0

	left := append(append([]json.RawMessage{}, c.all[:c.i]...), c.all[c.i+1:]...)

	if c.next == nil {
		h.metrics = left
		s.keep(ctx)
	} else if err := s.save(ctx, c.from, c.next.ID, left); err != nil {
		s.opts.Logger.Error("cannot save what is left of a batch", "error", err)
	}

	// Cacti may have recovered just before it took the other one
	if !c.own {
		var (
			failed  *FailedError
			refused *RefusedError
		)

		switch err := s.poster.Post(ctx, encode(h.metrics[:1])); {
		case err == nil:
			s.sent(1)
			h.metrics, h.limit, h.failures, h.probes, h.accepted = h.metrics[1:], 0, 0, 0, true

			return s.keep(ctx)
		case errors.As(err, &failed):
			cause = err
		case errors.As(err, &refused):
			cause = err
		default:
			s.wait(err)

			return false
		}
	}

	s.lose(name, source, cause)

	limit := 0

	var refused *RefusedError

	if errors.As(cause, &refused) {
		limit = 1
	} else {
		s.suspect = true
	}

	h.metrics, h.limit, h.failures, h.probes, h.accepted = h.metrics[1:], limit, 0, 0, false

	return s.keep(ctx)
}

// stuck waits after neither the failing metric nor another one was taken.  A
// batch Cacti refuses that way is tried ever more rarely, and set aside after
// refusedRounds: nothing tells a proxy that refuses everything from a batch of
// which every metric is bad.  Other failures are waited out however long.
func (s *Sender) stuck(ctx context.Context, cause, last error) bool {
	h := s.head

	var first, second *RefusedError

	if !errors.As(cause, &first) || !errors.As(last, &second) {
		s.wait(last)

		return false
	}

	if h.stuck++; h.stuck >= refusedRounds {
		s.opts.Logger.Error("setting a batch aside: every metric of it is refused, as by a proxy's body limit or a wrong CACTI_URL",
			"metrics", len(h.metrics), "attempts", h.stuck, "error", last)
		s.count(func(st *Stats) {
			st.Dropped += uint64(len(h.metrics))
			st.LastError = last.Error()
		})

		return s.finish(ctx)
	}

	s.wait(last)

	pause := s.opts.RetryInterval
	for i := 1; i < h.stuck && pause < maxRefusedWait; i++ {
		pause *= 2
	}

	s.nextTry = time.Now().Add(max(s.opts.RetryInterval, min(pause, maxRefusedWait)))

	return false
}

// after returns the batch that follows one, or nil.
func (s *Sender) after(ctx context.Context, from store.Cache, id int64) (*store.Batch, store.Cache, error) {
	b, err := from.Next(ctx, id)
	if err != nil || b != nil {
		return b, from, err
	}

	var other store.Cache = s.fallback

	if from == other {
		other = s.primary
	}

	if other == nil {
		return nil, nil, nil
	}

	b, err = other.Oldest(ctx)

	return b, other, err
}

// lose counts a metric Cacti cannot store, and logs such drops, once in
// dropLogInterval at most.
func (s *Sender) lose(class, source string, err error) {
	s.count(func(st *Stats) { st.Dropped++ })

	s.lost++

	if time.Since(s.lostLogged) < dropLogInterval {
		return
	}

	s.opts.Logger.Error("dropping a metric Cacti cannot store", "class", class, "source", source, "dropped", s.lost, "error", err)

	s.lost, s.lostLogged = 0, time.Now()
}
