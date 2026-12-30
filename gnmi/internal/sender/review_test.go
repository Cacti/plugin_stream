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
	"errors"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
)

// of is a sample of the named series.
func of(name string, ts int64) metric.Metric {
	mm := m(ts)
	mm.Tags = map[string]string{"source": "r1", "name": name}

	return mm
}

var errServer = errors.New("Cacti answered 500")

func TestASecondProbeKeepsTheOrderOfASeries(t *testing.T) {
	second := 0
	p := &picky{answer: func(ts []int64) error {
		for _, v := range ts {
			if v == 1 {
				return Failed(errServer, false)
			}
		}

		// The first probe fails by chance
		if len(ts) == 1 && ts[0] == 2 {
			if second++; second == 1 {
				return Failed(errServer, false)
			}
		}

		return nil
	}}
	s, db, _ := queued(p, 1, 0, m)
	ctx := context.Background()
	_ = db.Push(ctx, batchOf(of("x", 1)), 1)
	_ = db.Push(ctx, batchOf(of("y", 2), of("y", 3)), 2)

	rounds(s, 20)

	if !reflect.DeepEqual(p.taken, []int64{2, 3}) {
		t.Fatalf("delivered %v, want the samples of one series as [2 3]", p.taken)
	}
}

func TestAMetricIsSentOnceMoreBeforeItIsDropped(t *testing.T) {
	failures := 0
	// Cacti recovers right after the third send of the metric failed
	p := &picky{answer: func([]int64) error {
		if failures < failuresBeforeSplit {
			failures++

			return Failed(errServer, false)
		}

		return nil
	}}
	s, db, _ := queued(p, 1, 2, series)

	rounds(s, 10)
	check(t, s, db, p, []int64{1, 2}, 0)
}

func TestABatchIsKeptWhileEveryMetricIsRefused(t *testing.T) {
	refuse := true
	p := &picky{answer: func([]int64) error {
		if refuse {
			return Refused(errors.New("Cacti answered 413"))
		}

		return nil
	}}
	s, db, logs := queued(p, 64, 128, series)
	s.opts.RetryInterval = 15 * time.Second

	var waits []time.Duration

	for range refusedRounds - 1 {
		rounds(s, 1)
		waits = append(waits, time.Until(s.nextTry).Round(time.Second))
	}

	if st := s.Stats(); st.Dropped != 0 || st.Sent != 0 {
		t.Fatalf("counted %+v while every metric was refused", st)
	}

	// Halved down to one metric and one other tried, then one send and one try a round
	if p.posts > 8+2*refusedRounds {
		t.Fatalf("%d posts in %d rounds", p.posts, refusedRounds-1)
	}

	if waits[0] != 15*time.Second || waits[1] != 30*time.Second || waits[len(waits)-1] != 5*time.Minute {
		t.Fatalf("waits %v, want them to double from 15s up to 5m", waits)
	}

	refuse = false

	rounds(s, 20)
	check(t, s, db, p, upTo(128), 0)
	ordered(t, p.taken)

	if strings.Contains(logs.String(), "setting a batch aside") {
		t.Fatal("a batch was set aside")
	}
}

func TestABatchStillRefusedAfterTheLimitIsSetAside(t *testing.T) {
	p := &picky{answer: func([]int64) error { return Refused(errors.New("Cacti answered 400")) }}
	s, db, logs := queued(p, 4, 8, series)

	rounds(s, refusedRounds)

	if n, _ := db.Count(context.Background()); n != 1 || s.Stats().Dropped != 4 {
		t.Fatalf("%d batches held and %+v, want the first batch set aside and counted", n, s.Stats())
	}

	if got := strings.Count(logs.String(), "setting a batch aside"); got != 1 {
		t.Fatalf("logged %d times: %s", got, logs)
	}
}

func TestABrokenConnectionDuringATryDoesNotCountTowardsSettingABatchAside(t *testing.T) {
	p := &picky{answer: func(ts []int64) error {
		if ts[0] == 1 {
			return Refused(errors.New("Cacti answered 413"))
		}

		return errors.New("connection reset")
	}}
	s, db, _ := queued(p, 1, 2, series)

	rounds(s, 3*refusedRounds)

	if n, _ := db.Count(context.Background()); n != 2 || s.Stats().Dropped != 0 {
		t.Fatalf("%d batches held and %+v, want both kept", n, s.Stats())
	}
}

func TestAWaitCactiAsksForIsAtMostAnHour(t *testing.T) {
	s, _, _ := queued(&picky{answer: func([]int64) error { return Later(errors.New("Cacti answered 503"), 48*time.Hour) }}, 1, 1, m)

	rounds(s, 1)

	if wait := time.Until(s.nextTry); wait > time.Hour+time.Second || wait < 59*time.Minute {
		t.Fatalf("waits %v, want an hour", wait)
	}
}
