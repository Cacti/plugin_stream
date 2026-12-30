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
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/sender"
)

func TestHTTPSpeaksTheStreamProtocol(t *testing.T) {
	var seen []string

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		op := r.URL.Query().Get("gnmi")
		seen = append(seen, op)

		if r.Method != http.MethodPost || r.Header.Get("Authorization") != "Bearer key" || r.Header.Get("X-Gnmi-Gateway") != "uuid-1" || r.URL.Query().Get("x") != "1" {
			w.WriteHeader(http.StatusUnauthorized)

			return
		}

		body, _ := io.ReadAll(r.Body)

		switch op {
		case "register":
			var reg Registration
			_ = json.Unmarshal(body, &reg)

			if reg.PublicKey != "PEM" {
				w.WriteHeader(http.StatusBadRequest)

				return
			}

			_, _ = w.Write([]byte(`{"gateway_id":3,"name":"edge","enabled":true,"poll_interval":15}`))
		case "config":
			_, _ = w.Write([]byte(`{"gateway":{"id":3,"name":"edge","enabled":true},"poll_interval":30,"targets":[{"id":9,"name":"r1","address":"10.0.0.1","port":57400,"password":"rsa-oaep:x","state":"remove","classes":[{"class":"cpu","path":"/system/cpus/cpu/state"}]}]}`))
		case "status":
			var st StatusReport
			_ = json.Unmarshal(body, &st)

			if len(st.Removed) != 1 || st.Removed[0] != 9 {
				w.WriteHeader(http.StatusBadRequest)

				return
			}

			_, _ = w.Write([]byte(`{"updated":0,"removed":1}`))
		case "metrics":
			w.WriteHeader(http.StatusForbidden)
			_, _ = w.Write([]byte(`{"error":"this gateway is disabled"}`))
		}
	}))
	defer srv.Close()

	h := &HTTP{URL: srv.URL + "/plugins/stream/stream.php?x=1", APIKey: "key", UUID: "uuid-1"}
	ctx := context.Background()

	reg, err := h.Register(ctx, Registration{UUID: "uuid-1", PublicKey: "PEM"})
	if err != nil || reg.GatewayID != 3 || reg.PollInterval != 15 {
		t.Fatalf("Register() = %+v, %v", reg, err)
	}

	cfg, err := h.Config(ctx)
	if err != nil || len(cfg.Targets) != 1 || cfg.Targets[0].SealedPassword != "rsa-oaep:x" || cfg.Targets[0].Classes[0].Class != "cpu" {
		t.Fatalf("Config() = %+v, %v", cfg, err)
	}

	if err := h.Status(ctx, StatusReport{Removed: []int{9}}); err != nil {
		t.Fatal(err)
	}

	var drop *sender.DropError
	if err := h.Post(ctx, []byte(`{"metrics":[]}`)); !errors.As(err, &drop) {
		t.Fatalf("a disabled gateway's batch must be dropped, got %v", err)
	}

	if len(seen) != 4 {
		t.Fatalf("operations %v", seen)
	}
}

func TestHTTPMapsAnswers(t *testing.T) {
	status := http.StatusNotFound
	message := `{"error":"unregistered"}`

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(status)
		_, _ = w.Write([]byte(message))
	}))
	defer srv.Close()

	h := &HTTP{URL: srv.URL, APIKey: "k", UUID: "u"}
	ctx := context.Background()

	if _, err := h.Config(ctx); !errors.Is(err, ErrUnregistered) {
		t.Fatalf("Config() = %v, want ErrUnregistered", err)
	}

	if err := h.Status(ctx, StatusReport{}); !errors.Is(err, ErrUnregistered) {
		t.Fatalf("Status() = %v, want ErrUnregistered", err)
	}

	var drop *sender.DropError

	// Cacti being away is retried; a batch it cannot read is not
	status, message = http.StatusServiceUnavailable, ""
	if err := h.Post(ctx, nil); err == nil || errors.As(err, &drop) {
		t.Fatalf("a 503 must be retried, got %v", err)
	}

	// A gateway Cacti does not know yet registers, and keeps the batch meanwhile
	status, message = http.StatusNotFound, `{"error":"unregistered"}`
	if err := h.Post(ctx, nil); !errors.Is(err, ErrUnregistered) || errors.As(err, &drop) {
		t.Fatalf("an unregistered gateway's batch must be retried, got %v", err)
	}

	var refused *sender.RefusedError

	for _, code := range []int{http.StatusBadRequest, http.StatusRequestEntityTooLarge} {
		status = code
		if err := h.Post(ctx, nil); !errors.As(err, &refused) {
			t.Fatalf("a %d must have the batch split, got %v", code, err)
		}
	}

	status, message = http.StatusForbidden, `{"error":"this gateway is bound to another API Key"}`
	if err := h.Post(ctx, nil); err == nil || errors.As(err, &drop) {
		t.Fatalf("a refused key must be retried once fixed, got %v", err)
	}

	// A 200 is delivery only with Cacti's acknowledgement, not a PHP error page
	status, message = http.StatusOK, `<html>FATAL: Connection to Cacti database failed.</html>`
	if err := h.Post(ctx, nil); err == nil || errors.As(err, &drop) {
		t.Fatalf("an unacknowledged 200 must be retried, got %v", err)
	}

	message = `{"accepted":3,"dropped":0}`
	if err := h.Post(ctx, nil); err != nil {
		t.Fatalf("an acknowledged batch is delivered, got %v", err)
	}
}

// failing is a plane that cannot reach Cacti.
type failing struct{ err error }

func (f failing) Name() string { return "failing" }

func (f failing) Register(context.Context, Registration) (Registered, error) {
	return Registered{}, f.err
}

func (f failing) Config(context.Context) (Config, error) { return Config{}, f.err }

func (f failing) Status(context.Context, StatusReport) error { return f.err }

// working is a plane that answers.
type working struct{}

func (working) Name() string { return "working" }

func (working) Register(context.Context, Registration) (Registered, error) {
	return Registered{GatewayID: 1}, nil
}

func (working) Config(context.Context) (Config, error) {
	c := Config{}
	c.Gateway.ID = 1

	return c, nil
}

func (working) Status(context.Context, StatusReport) error { return nil }

// counting is a plane that answers, and counts what it is asked.
type counting struct {
	working
	calls int
}

func (c *counting) Register(ctx context.Context, r Registration) (Registered, error) {
	c.calls++

	return c.working.Register(ctx, r)
}

func (c *counting) Config(ctx context.Context) (Config, error) {
	c.calls++

	return c.working.Config(ctx)
}

func (c *counting) Status(ctx context.Context, s StatusReport) error {
	c.calls++

	return c.working.Status(ctx, s)
}

// refusals are answers of stream.php, or of the web server before it, that
// the database must not be asked to overrule.
var refusals = []int{400, 401, 403, 404, 409, 413, 429}

func TestFallbackBelievesARefusal(t *testing.T) {
	ctx := context.Background()

	for _, code := range refusals {
		next := &counting{}
		f := &Fallback{Planes: []Plane{failing{&StatusError{Code: code, Message: "no"}}, next}}

		var se *StatusError

		if _, err := f.Register(ctx, Registration{}); !errors.As(err, &se) || se.Code != code {
			t.Errorf("Register() after a %d = %v", code, err)
		}

		if _, err := f.Config(ctx); !errors.As(err, &se) || se.Code != code {
			t.Errorf("Config() after a %d = %v", code, err)
		}

		if err := f.Status(ctx, StatusReport{}); !errors.As(err, &se) || se.Code != code {
			t.Errorf("Status() after a %d = %v", code, err)
		}

		if next.calls != 0 {
			t.Errorf("a %d was passed on to the next plane %d times", code, next.calls)
		}
	}

	// A server or proxy that fails is one that cannot be reached
	for _, code := range []int{500, 502, 503, 504} {
		next := &counting{}
		f := &Fallback{Planes: []Plane{failing{&StatusError{Code: code}}, next}}

		if _, err := f.Register(ctx, Registration{}); err != nil {
			t.Errorf("Register() after a %d = %v", code, err)
		}

		if _, err := f.Config(ctx); err != nil {
			t.Errorf("Config() after a %d = %v", code, err)
		}

		if err := f.Status(ctx, StatusReport{}); err != nil || next.calls != 3 {
			t.Errorf("Status() after a %d = %v, %d calls", code, err, next.calls)
		}
	}
}

func TestRegisterFirstTakesTheKeyBeforeTheDatabaseIsUsed(t *testing.T) {
	ctx := context.Background()

	// stream.php knows the gateway by its key first, then the database is used
	api, database := &counting{}, &counting{}
	r := &RegisterFirst{API: api, Plane: database}

	if res, err := r.Register(ctx, Registration{}); err != nil || res.GatewayID != 1 || api.calls != 1 || database.calls != 1 {
		t.Fatalf("Register() = %+v, %v; %d and %d calls", res, err, api.calls, database.calls)
	}

	if _, err := r.Config(ctx); err != nil || api.calls != 1 || database.calls != 2 {
		t.Fatalf("Config() = %v; %d and %d calls", err, api.calls, database.calls)
	}

	// A refusal stands
	for _, code := range refusals {
		database = &counting{}
		r = &RegisterFirst{API: failing{&StatusError{Code: code}}, Plane: database}

		if _, err := r.Register(ctx, Registration{}); err == nil || database.calls != 0 {
			t.Errorf("Register() after a %d = %v, %d calls", code, err, database.calls)
		}
	}

	// While stream.php cannot be reached the database is used alone
	database = &counting{}
	r = &RegisterFirst{API: failing{errors.New("connection refused")}, Plane: database}

	if _, err := r.Register(ctx, Registration{}); err != nil || database.calls != 1 {
		t.Fatalf("Register() = %v, %d calls", err, database.calls)
	}
}

func TestFallbackTriesTheNextPlaneButBelievesUnregistered(t *testing.T) {
	ctx := context.Background()
	f := &Fallback{Planes: []Plane{failing{errors.New("database down")}, working{}}}

	if f.Name() != "failing, then working" {
		t.Fatalf("Name() = %q", f.Name())
	}

	if r, err := f.Register(ctx, Registration{}); err != nil || r.GatewayID != 1 {
		t.Fatalf("Register() = %+v, %v", r, err)
	}

	if c, err := f.Config(ctx); err != nil || c.Gateway.ID != 1 {
		t.Fatalf("Config() = %+v, %v", c, err)
	}

	if err := f.Status(ctx, StatusReport{}); err != nil {
		t.Fatal(err)
	}

	f = &Fallback{Planes: []Plane{failing{ErrUnregistered}, working{}}}

	if _, err := f.Config(ctx); !errors.Is(err, ErrUnregistered) {
		t.Fatalf("Config() = %v, want ErrUnregistered", err)
	}

	f = &Fallback{Planes: []Plane{failing{errors.New("a")}, failing{errors.New("b")}}}

	if _, err := f.Register(ctx, Registration{}); err == nil || err.Error() != "b" {
		t.Fatalf("Register() = %v, want the last error", err)
	}
}

// answers is a plane whose registrations end with each error in turn.
type answers struct {
	working
	errs  []error
	calls int
}

func (a *answers) Name() string { return "stream.php" }

func (a *answers) Register(ctx context.Context, r Registration) (Registered, error) {
	err := a.errs[a.calls]
	a.calls++

	if err != nil {
		return Registered{}, err
	}

	return a.working.Register(ctx, r)
}

// A gateway that started while stream.php could not be reached registers
// there once it can, though it has no device whose metrics would tell it.
func TestRegisterFirstRegistersOnceStreamPHPIsBack(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		ctx := context.Background()
		down := errors.New("connection refused")
		api, database := &answers{errs: []error{down, down, &StatusError{Code: 502}, nil}}, &counting{}

		var log bytes.Buffer

		r := &RegisterFirst{API: api, Plane: database, Logger: slog.New(slog.NewTextHandler(&log, nil))}

		poll := func() {
			t.Helper()
			time.Sleep(30 * time.Second)

			if _, err := r.Config(ctx); err != nil {
				t.Fatalf("Config() = %v", err)
			}
		}

		if _, err := r.Register(ctx, Registration{UUID: "u1"}); err != nil {
			t.Fatalf("Register() = %v", err)
		}

		// Tried at 0:30, 1:30 and 3:30, each wait twice the last
		want := []int{2, 2, 3, 3, 3, 3, 4}
		for i, n := range want {
			if poll(); api.calls != n {
				t.Fatalf("%d registrations after %d polls, want %d", api.calls, i+1, n)
			}
		}

		// The database plane registers again, as stream.php may have joined the gateway with another row
		if database.calls != 1+len(want)+1 {
			t.Errorf("the database was asked %d times", database.calls)
		}

		if n := strings.Count(log.String(), "level=WARN"); n != 3 || !strings.Contains(log.String(), "level=INFO") {
			t.Errorf("logged:\n%s", log.String())
		}

		// Nothing is tried again once registered
		for i := 0; i < 20; i++ {
			poll()
		}

		if api.calls != 4 {
			t.Errorf("%d registrations after stream.php took one", api.calls)
		}
	})
}

func TestRegisterFirstWaitsAtMostFiveMinutes(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		ctx := context.Background()
		api := &answers{errs: make([]error, 100)}

		for i := range api.errs {
			api.errs[i] = errors.New("connection refused")
		}

		r := &RegisterFirst{API: api, Plane: &counting{}, Logger: slog.New(slog.DiscardHandler)}
		_, _ = r.Register(ctx, Registration{})

		for i := 0; i < 2*60; i++ {
			time.Sleep(30 * time.Second)

			_, _ = r.Config(ctx)
		}

		// 0:30, 1:30, 3:30, 7:30 and each 5 minutes after, beside the first
		if api.calls != 15 {
			t.Fatalf("%d registrations in an hour", api.calls)
		}
	})
}

// A gateway rebuilt during an outage is refused while the one it replaces
// is Online, and is not configured from the database meanwhile.
func TestRegisterFirstBelievesARefusalAfterAnOutage(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		ctx := context.Background()
		refused := &StatusError{Code: 409, Message: "another running gateway uses this API Key"}
		api, database := &answers{errs: []error{errors.New("connection refused"), refused, refused, nil}}, &counting{}
		r := &RegisterFirst{API: api, Plane: database, Logger: slog.New(slog.DiscardHandler)}

		if _, err := r.Register(ctx, Registration{}); err != nil {
			t.Fatal(err)
		}

		time.Sleep(time.Minute)

		// The gateway registers again, and reports the refusal as a registration's
		if _, err := r.Config(ctx); !errors.Is(err, ErrUnregistered) || database.calls != 1 {
			t.Fatalf("Config() after a refusal = %v, %d database calls", err, database.calls)
		}

		if _, err := r.Register(ctx, Registration{}); !errors.Is(err, error(refused)) || database.calls != 1 {
			t.Fatalf("Register() = %v, %d database calls", err, database.calls)
		}

		if _, err := r.Register(ctx, Registration{}); err != nil || database.calls != 2 {
			t.Fatalf("Register() = %v, %d database calls", err, database.calls)
		}

		time.Sleep(time.Hour)

		if _, err := r.Config(ctx); err != nil || api.calls != 4 {
			t.Fatalf("Config() = %v, %d registrations", err, api.calls)
		}
	})
}

func TestFallbackNamesThePlaneThatRefused(t *testing.T) {
	var log bytes.Buffer

	logger := slog.New(slog.NewTextHandler(&log, nil))
	api := &answers{errs: []error{&StatusError{Code: 403}}}
	f := &Fallback{Planes: []Plane{&RegisterFirst{API: api, Plane: working{}, Logger: logger}}, Logger: logger}

	if _, err := f.Register(context.Background(), Registration{}); err == nil {
		t.Fatal("the refusal was lost")
	}

	if got := log.String(); !strings.Contains(got, "via=stream.php") || strings.Contains(got, "via=working") {
		t.Errorf("logged: %s", got)
	}
}

func TestHTTPTellsAFailedBatchFromAWait(t *testing.T) {
	var (
		status int
		after  string
	)

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		if after != "" {
			w.Header().Set("Retry-After", after)
		}

		w.WriteHeader(status)
		_, _ = w.Write([]byte("<html>Fatal error</html>"))
	}))
	defer srv.Close()

	h := &HTTP{URL: srv.URL}

	for _, c := range []struct {
		status  int
		after   string
		failed  bool
		patient bool
		wait    time.Duration
	}{
		{status: 200, failed: true},
		{status: 500, failed: true},
		{status: 502, failed: true},
		{status: 503, failed: true, patient: true},
		{status: 503, after: "60", wait: time.Minute},
		{status: 503, after: "soon", failed: true, patient: true},
		{status: 429, after: "5", wait: 5 * time.Second},
		{status: 401},
		{status: 404},
		{status: 429},
	} {
		status, after = c.status, c.after

		err := h.Post(context.Background(), nil)

		var (
			failed *sender.FailedError
			later  *sender.LaterError
			drop   *sender.DropError
		)

		if err == nil || errors.As(err, &drop) {
			t.Fatalf("%d must be retried, got %v", c.status, err)
		}

		if errors.As(err, &failed) != c.failed || (c.failed && failed.Patient != c.patient) {
			t.Fatalf("%d %q: failed = %+v, want %v patient %v", c.status, c.after, failed, c.failed, c.patient)
		}

		if errors.As(err, &later) != (c.wait > 0) || (c.wait > 0 && later.After != c.wait) {
			t.Fatalf("%d %q: later = %+v, want %v", c.status, c.after, later, c.wait)
		}
	}
}

func TestHTTPRefusesAnAnswerThatIsNotCactis(t *testing.T) {
	var body string

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte(body))
	}))
	defer srv.Close()

	h := &HTTP{URL: srv.URL}
	ctx := context.Background()

	// A proxy or another service answering 200 must not read as a gateway without devices
	for _, body = range []string{`{}`, `{"status":"ok","targets":[]}`, `{"gateway":{"id":3}}`, `{"gateway":{"id":3},"targets":null}`} {
		if cfg, err := h.Config(ctx); err == nil || answered(err) {
			t.Errorf("Config() of %s = %+v, %v; want an error that tries the next way", body, cfg, err)
		}
	}

	body = `{"gateway":{"id":3},"targets":[]}`
	if _, err := h.Config(ctx); err != nil {
		t.Errorf("Config() of a gateway without devices: %v", err)
	}

	body = `{}`
	if res, err := h.Register(ctx, Registration{}); err == nil {
		t.Errorf("Register() of %s = %+v", body, res)
	}
}
