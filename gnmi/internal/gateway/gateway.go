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

// Package gateway runs the gNMI Gateway: it registers with Cacti, keeps the
// devices Cacti configures subscribed, sends what they stream to Cacti, and
// reports their status, carrying on from its local database while Cacti
// cannot be reached.
package gateway

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"sync"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
	"github.com/Cacti/plugin_stream/gnmi/internal/config"
	"github.com/Cacti/plugin_stream/gnmi/internal/control"
	"github.com/Cacti/plugin_stream/gnmi/internal/identity"
	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
	"github.com/Cacti/plugin_stream/gnmi/internal/sender"
	"github.com/Cacti/plugin_stream/gnmi/internal/store"
)

// Gateway is a running gNMI Gateway.
type Gateway struct {
	cfg     config.Config
	version string
	log     *slog.Logger

	local    *store.Local
	ident    *identity.Identity
	plane    control.Plane
	manager  *collector.Manager
	sender   *sender.Sender
	interval time.Duration

	mu         sync.Mutex
	registered bool
	lastSync   time.Time
	syncError  string
	pending    map[int]bool
}

// Run runs the gateway until ctx ends.
func Run(ctx context.Context, cfg config.Config, version string, log *slog.Logger) error {
	g := &Gateway{cfg: cfg, version: version, log: log, interval: cfg.PollInterval, pending: map[int]bool{}}

	if err := g.openLocal(ctx); err != nil {
		return err
	}

	if err := g.loadIdentity(ctx); err != nil {
		return err
	}

	log.Info("gNMI Gateway starting", "name", cfg.Name, "uuid", g.ident.UUID, "version", version)

	poster, err := g.httpPlane()
	if err != nil {
		return err
	}

	planes, err := g.planes(poster)
	if err != nil {
		return err
	}

	g.plane = &control.Fallback{Planes: planes, Logger: log}

	metrics := make(chan metric.Metric, 10000)

	g.sender = sender.New(&metricsPoster{gateway: g, api: poster}, g.local, senderOptions(cfg, log))

	senderDone := make(chan struct{})

	go func() {
		defer close(senderDone)

		// The sender stops once the channel is closed, after the subscriptions, so nothing received is lost;
		// the end of ctx cancels a send in progress, so a hung Cacti cannot outlast the container's stop timeout
		g.sender.Run(ctx, metrics)
	}()

	roots, err := certPool(cfg.GNMICAFile)
	if err != nil {
		return err
	}

	g.manager = collector.NewManager(metrics, collectorOptions(cfg, roots, log))

	// Stream from the devices Cacti last configured, even before Cacti answers
	if targets, err := g.local.LoadTargets(ctx); err == nil && len(targets) > 0 {
		log.Info("starting the devices last configured", "devices", len(targets))
		g.manager.Reconcile(g.open(targets))
	}

	if ids, err := g.local.PendingRemovals(ctx); err == nil {
		for _, id := range ids {
			g.pending[id] = true
		}
	}

	stopHealth := g.serveHealth()
	defer stopHealth()

	for {
		g.sync(ctx)

		select {
		case <-ctx.Done():
			log.Info("stopping: ending every subscription")
			g.manager.StopAll()
			close(metrics)
			<-senderDone

			return nil
		case <-time.After(g.pollInterval()):
		}
	}
}

// senderOptions are how the configuration has metrics batched and cached.
func senderOptions(cfg config.Config, log *slog.Logger) sender.Options {
	return sender.Options{
		BatchSize:     cfg.BatchSize,
		FlushInterval: cfg.FlushInterval,
		RetryInterval: cfg.RetryInterval,
		CacheMaxRows:  cfg.CacheMaxRows,
		CacheMaxAge:   cfg.CacheMaxAge,
		Logger:        log,

		CacheMaxBytes:       cfg.CacheMaxBytes,
		CacheMemoryMaxBytes: cfg.CacheMemoryMaxBytes,
	}
}

// collectorOptions are how the configuration has devices dialed.
func collectorOptions(cfg config.Config, roots *x509.CertPool, log *slog.Logger) collector.Options {
	return collector.Options{
		RootCAs:          roots,
		KeepaliveTime:    cfg.GNMIKeepaliveTime,
		KeepaliveTimeout: cfg.GNMIKeepaliveTimeout,
		Logger:           log,
	}
}

// openLocal waits for the local database, which Docker Compose starts
// beside the gateway; it holds the gateway's identity, so the gateway does
// not run without it.
func (g *Gateway) openLocal(ctx context.Context) error {
	db, err := sql.Open("mysql", g.cfg.LocalDB.DSN())
	if err != nil {
		return err
	}

	db.SetMaxOpenConns(8)
	db.SetConnMaxLifetime(time.Hour)

	wait := time.Second

	for {
		g.local, err = store.OpenLocal(ctx, db)
		if err == nil {
			return nil
		}

		g.log.Warn("waiting for the local database", "host", g.cfg.LocalDB.Host, "error", err)

		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(wait):
		}

		if wait < 30*time.Second {
			wait *= 2
		}
	}
}

// loadIdentity reads the gateway's identity, or creates it on first start.
func (g *Gateway) loadIdentity(ctx context.Context) error {
	uuid, key, ok, err := g.local.Identity(ctx)
	if err != nil {
		return err
	}

	if ok {
		g.ident, err = identity.Load(uuid, key)

		return err
	}

	if g.ident, err = identity.New(); err != nil {
		return err
	}

	g.log.Info("created the gateway identity", "uuid", g.ident.UUID)

	return g.local.SaveIdentity(ctx, g.ident.UUID, g.ident.PrivatePEM())
}

// httpPlane builds the client of stream.php, which also posts the metrics.
func (g *Gateway) httpPlane() (*control.HTTP, error) {
	roots, err := certPool(g.cfg.CactiCAFile)
	if err != nil {
		return nil, err
	}

	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: roots, InsecureSkipVerify: g.cfg.CactiSkipVerify} //nolint:gosec // the administrator's choice

	if g.cfg.CactiSkipVerify {
		g.log.Warn("CACTI_TLS_SKIP_VERIFY is set: the Cacti server's certificate is not verified")
	}

	return &control.HTTP{
		URL:       g.cfg.CactiURL,
		APIKey:    g.cfg.APIKey,
		UUID:      g.ident.UUID,
		UserAgent: "cacti-gnmi-gateway/" + g.version,
		Client:    &http.Client{Timeout: 60 * time.Second, Transport: transport},
	}, nil
}

// metricsPoster posts the metrics, and has the gateway register again when
// Cacti answers that it does not know it.  A gateway that reads its
// configuration from the database would not learn that otherwise.
type metricsPoster struct {
	gateway *Gateway
	api     *control.HTTP
}

// Post delivers a batch.
func (p *metricsPoster) Post(ctx context.Context, body []byte) error {
	err := p.api.Post(ctx, body)

	if errors.Is(err, control.ErrUnregistered) {
		p.gateway.mu.Lock()
		p.gateway.registered = false
		p.gateway.mu.Unlock()
	}

	return err
}

// planes orders the ways of talking to Cacti by CONTROL_MODE.
func (g *Gateway) planes(api *control.HTTP) ([]control.Plane, error) {
	var database control.Plane

	if g.cfg.CactiDB.Configured() {
		db, err := sql.Open("mysql", g.cfg.CactiDB.DSN())
		if err != nil {
			return nil, err
		}

		db.SetMaxOpenConns(2)
		db.SetConnMaxLifetime(time.Hour)

		database = &control.Database{DB: db, UUID: g.ident.UUID, Address: g.cfg.Address}
	}

	switch {
	case g.cfg.ControlMode == config.ModeDatabase:
		return []control.Plane{&control.RegisterFirst{Plane: database, API: api, Logger: g.log}}, nil
	case g.cfg.ControlMode == config.ModeAPI || database == nil:
		return []control.Plane{api}, nil
	}

	// auto: stream.php first, the database only while stream.php cannot be reached
	return []control.Plane{api, database}, nil
}

// open decrypts the devices' passwords.  A device whose password cannot be
// decrypted is not dialed, and Cacti is told why.
func (g *Gateway) open(targets []collector.Target) []collector.Target {
	out := make([]collector.Target, len(targets))

	for i, t := range targets {
		password, err := g.ident.Open(t.SealedPassword)
		if err != nil {
			t.Problem = err.Error()
		}

		t.Password = password
		out[i] = t
	}

	return out
}

func (g *Gateway) pollInterval() time.Duration {
	g.mu.Lock()
	defer g.mu.Unlock()

	return g.interval
}

// sync registers when needed, applies Cacti's configuration and reports
// status.  A gateway Cacti no longer knows registers again at once.
func (g *Gateway) sync(ctx context.Context) {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()

	if errors.Is(g.syncOnce(ctx), control.ErrUnregistered) {
		_ = g.syncOnce(ctx)
	}
}

// cancelRemovals forgets the removal confirmations of devices the
// configuration no longer removes, first in the local database so a
// restart does not bring them back.
func (g *Gateway) cancelRemovals(ctx context.Context, targets []collector.Target) error {
	g.mu.Lock()
	var cancelled []int

	for _, t := range targets {
		if g.pending[t.ID] && t.State != collector.StateRemove {
			cancelled = append(cancelled, t.ID)
		}
	}
	g.mu.Unlock()

	if len(cancelled) == 0 {
		return nil
	}

	if err := g.local.ClearPendingRemovals(ctx, cancelled); err != nil {
		return err
	}

	g.mu.Lock()
	for _, id := range cancelled {
		delete(g.pending, id)
	}
	g.mu.Unlock()

	g.log.Info("devices were put back before their removal was confirmed", "devices", cancelled)

	return nil
}

// syncOnce runs one exchange with Cacti.
func (g *Gateway) syncOnce(ctx context.Context) error {
	g.mu.Lock()
	registered := g.registered
	g.mu.Unlock()

	if !registered {
		proof, err := g.ident.Proof(g.cfg.APIKey)
		if err != nil {
			g.failed("registration failed: " + err.Error())

			return err
		}

		res, err := g.plane.Register(ctx, control.Registration{
			UUID:      g.ident.UUID,
			Name:      g.cfg.Name,
			Hostname:  hostname(),
			Version:   g.version,
			PublicKey: g.ident.PublicPEM(),
			Proof:     proof,
		})
		if err != nil {
			g.failed("registration failed: " + err.Error())

			return err
		}

		g.log.Info("registered with Cacti", "gateway_id", res.GatewayID, "name", res.Name, "enabled", res.Enabled)

		g.mu.Lock()
		g.registered = true
		if res.PollInterval > 0 {
			g.interval = time.Duration(res.PollInterval) * time.Second
		}
		g.mu.Unlock()
	}

	cfg, err := g.plane.Config(ctx)
	if errors.Is(err, control.ErrUnregistered) {
		g.log.Warn("Cacti does not know this gateway; registering again")

		g.mu.Lock()
		g.registered = false
		g.mu.Unlock()

		return err
	}

	if err != nil {
		g.failed("reading the configuration failed: " + err.Error())

		return err
	}

	// Version 1.9 of the Stream plugin sends passwords readable over HTTPS; they are kept only sealed to this gateway's key
	for i := range cfg.Targets {
		if cfg.Targets[i].Secret == "" {
			continue
		}

		sealed, err := g.ident.Seal(cfg.Targets[i].Secret)
		if err != nil {
			g.failed("sealing a device password failed: " + err.Error())

			return err
		}

		cfg.Targets[i].SealedPassword = sealed
		cfg.Targets[i].Secret = ""
	}

	// A device put back since its removal was stopped must not have that removal confirmed later
	if err := g.cancelRemovals(ctx, cfg.Targets); err != nil {
		g.failed("clearing cancelled removals failed: " + err.Error())

		return err
	}

	if err := g.local.SaveTargets(ctx, cfg.Targets); err != nil {
		g.log.Error("cannot save the configuration locally", "error", err)
	}

	removed := g.manager.Reconcile(g.open(cfg.Targets))

	if len(removed) > 0 {
		g.log.Info("stopped streaming from removed devices", "devices", removed)

		if err := g.local.AddPendingRemovals(ctx, removed); err != nil {
			g.log.Error("cannot record removals locally", "error", err)
		}
	}

	g.mu.Lock()
	for _, id := range removed {
		g.pending[id] = true
	}

	pending := make([]int, 0, len(g.pending))
	for id := range g.pending {
		pending = append(pending, id)
	}
	g.mu.Unlock()

	statuses := g.manager.Statuses()
	stats := g.sender.Stats()

	message := ""
	if stats.LastError != "" {
		message = "Delivering metrics: " + stats.LastError
	}

	if err := g.plane.Status(ctx, control.StatusReport{Backlog: stats.Backlog, Message: message, Targets: statuses, Removed: pending}); err != nil {
		if errors.Is(err, control.ErrUnregistered) {
			g.mu.Lock()
			g.registered = false
			g.mu.Unlock()
		}

		g.failed("reporting status failed: " + err.Error())

		return err
	}

	if len(pending) > 0 {
		if err := g.local.ClearPendingRemovals(ctx, pending); err != nil {
			g.log.Error("cannot clear confirmed removals", "error", err)
		}

		g.mu.Lock()
		for _, id := range pending {
			delete(g.pending, id)
		}
		g.mu.Unlock()
	}

	if err := g.local.SaveStatuses(ctx, statuses); err != nil {
		g.log.Debug("cannot save statuses locally", "error", err)
	}

	g.mu.Lock()
	g.lastSync = time.Now()
	g.syncError = ""
	g.mu.Unlock()

	return nil
}

func (g *Gateway) failed(msg string) {
	g.log.Warn("cannot reach Cacti; streaming continues from the last configuration", "error", msg)

	g.mu.Lock()
	g.syncError = msg
	g.mu.Unlock()
}

// Health is what the health endpoint answers.
type Health struct {
	UUID       string             `json:"uuid"`
	Registered bool               `json:"registered"`
	LastSync   time.Time          `json:"last_sync"`
	SyncError  string             `json:"sync_error,omitempty"`
	Sender     sender.Stats       `json:"sender"`
	Devices    []collector.Status `json:"devices"`
}

// serveHealth answers /healthz on HEALTH_ADDR, for the container health check.
func (g *Gateway) serveHealth() func() {
	if g.cfg.HealthAddr == "" || g.cfg.HealthAddr == "off" {
		return func() {}
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/healthz", func(w http.ResponseWriter, _ *http.Request) {
		g.mu.Lock()
		h := Health{UUID: g.ident.UUID, Registered: g.registered, LastSync: g.lastSync, SyncError: g.syncError}
		g.mu.Unlock()

		h.Sender = g.sender.Stats()
		h.Devices = g.manager.Statuses()

		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(h)
	})

	srv := &http.Server{Addr: g.cfg.HealthAddr, Handler: mux, ReadHeaderTimeout: 5 * time.Second}

	go func() {
		if err := srv.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
			g.log.Error("the health endpoint stopped", "error", err)
		}
	}()

	return func() {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()

		_ = srv.Shutdown(ctx)
	}
}

// certPool reads a PEM bundle, or returns nil for the system roots.
func certPool(file string) (*x509.CertPool, error) {
	if file == "" {
		return nil, nil
	}

	pem, err := os.ReadFile(file)
	if err != nil {
		return nil, err
	}

	pool, err := x509.SystemCertPool()
	if err != nil || pool == nil {
		pool = x509.NewCertPool()
	}

	if !pool.AppendCertsFromPEM(pem) {
		return nil, fmt.Errorf("%s holds no PEM certificates", file)
	}

	return pool, nil
}

func hostname() string {
	h, _ := os.Hostname()

	return h
}
