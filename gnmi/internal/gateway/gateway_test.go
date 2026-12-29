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

package gateway

import (
	"context"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/Cacti/plugin_stream/gnmi/internal/config"
	"github.com/Cacti/plugin_stream/gnmi/internal/control"
	"github.com/Cacti/plugin_stream/gnmi/internal/identity"
)

func TestPlanesFollowTheControlMode(t *testing.T) {
	ident, err := identity.New()
	if err != nil {
		t.Fatal(err)
	}

	api := &control.HTTP{}

	for mode, want := range map[string][]string{
		config.ModeAPI:      {"stream.php"},
		config.ModeAuto:     {"stream.php", "the Cacti database"},
		config.ModeDatabase: {"the Cacti database"},
	} {
		g := &Gateway{ident: ident, cfg: config.Config{ControlMode: mode, CactiDB: config.DB{Host: "db", User: "u", Name: "cacti"}}}

		planes, err := g.planes(api)
		if err != nil {
			t.Fatal(err)
		}

		var names []string
		for _, p := range planes {
			names = append(names, p.Name())
		}

		if len(names) != len(want) || names[0] != want[0] || names[len(names)-1] != want[len(want)-1] {
			t.Errorf("%s uses %v, want %v", mode, names, want)
		}

		// Metrics need the API Key, which stream.php takes only from a registration
		if first, ok := planes[0].(*control.RegisterFirst); mode == config.ModeDatabase && (!ok || first.API != control.Plane(api)) {
			t.Errorf("%s does not register through stream.php first", mode)
		}
	}
}

// A gateway whose metrics Cacti answers with "unregistered" registers again
// at its next exchange, also when it reads its configuration elsewhere.
func TestMetricsOfAnUnknownGatewayHaveItRegister(t *testing.T) {
	status, answer := http.StatusOK, `{"accepted":1}`

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(status)
		_, _ = w.Write([]byte(answer))
	}))
	defer srv.Close()

	g := &Gateway{registered: true, log: slog.New(slog.NewTextHandler(io.Discard, nil))}
	p := &metricsPoster{gateway: g, api: &control.HTTP{URL: srv.URL}}

	if err := p.Post(context.Background(), nil); err != nil || !g.registered {
		t.Fatalf("Post() = %v, registered %v", err, g.registered)
	}

	status, answer = http.StatusServiceUnavailable, ""
	if err := p.Post(context.Background(), nil); err == nil || !g.registered {
		t.Fatalf("Post() = %v, registered %v", err, g.registered)
	}

	status, answer = http.StatusNotFound, `{"error":"unregistered"}`
	if err := p.Post(context.Background(), nil); err == nil || g.registered {
		t.Fatalf("Post() = %v, registered %v", err, g.registered)
	}
}
