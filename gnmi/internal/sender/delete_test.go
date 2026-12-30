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
	"testing"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// stuckCache cannot delete while stuck, as a local database on a full or read only disk may not.
type stuckCache struct {
	*store.Memory
	stuck bool
}

func (c *stuckCache) Delete(ctx context.Context, id int64) error {
	if c.stuck {
		return errors.New("disk full")
	}

	return c.Memory.Delete(ctx, id)
}

func TestABatchThatCannotBeDeletedIsNotSentAgain(t *testing.T) {
	p := &picky{answer: func([]int64) error { return nil }}
	s, db, _ := queued(p, 2, 4, m)
	cache := &stuckCache{Memory: db, stuck: true}
	s.primary = cache

	rounds(s, 10)

	if p.posts != 1 || s.Stats().Sent != 2 {
		t.Fatalf("%d posts, %d sent while the delivered batch cannot be deleted; want 1 and 2", p.posts, s.Stats().Sent)
	}

	cache.stuck = false

	rounds(s, 2)
	check(t, s, db, p, upTo(4), 0)

	if p.posts != 2 {
		t.Fatalf("%d posts for 2 batches", p.posts)
	}
}

// strictDelete fails a delete made with a context that has ended, as database/sql does.
type strictDelete struct{ *store.Memory }

func (c strictDelete) Delete(ctx context.Context, id int64) error {
	if err := ctx.Err(); err != nil {
		return err
	}

	return c.Memory.Delete(ctx, id)
}

func TestADeliveryThatFinishesAtShutdownIsRecorded(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	// Cacti takes the batch just as the gateway is told to stop
	p := &picky{answer: func([]int64) error {
		cancel()

		return nil
	}}
	s, db, _ := queued(p, 2, 2, m)
	s.primary = strictDelete{db}
	s.nextTry = time.Time{}

	s.drain(ctx)

	if n, _ := db.Count(context.Background()); n != 0 {
		t.Fatal("the delivered batch stayed in the cache, to be sent again after a restart")
	}
}
