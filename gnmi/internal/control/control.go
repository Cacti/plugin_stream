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

// Package control talks to the Cacti server: registering the gateway,
// reading the devices and classes Cacti wants streamed, and reporting their
// status.  It does so through stream.php with an API Key (HTTP), or straight
// through the Cacti database when the gateway is given credentials for it,
// falling back from one to the other.
package control

import (
	"context"
	"errors"
	"log/slog"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
)

// ErrUnregistered tells the gateway to register again, as Cacti no longer
// knows it, such as after an administrator deleted it.
var ErrUnregistered = errors.New("the gateway is not registered with Cacti")

// Registration is what a gateway tells Cacti about itself.  Proof is
// identity.Proof(), which only stream.php asks for.
type Registration struct {
	UUID      string `json:"uuid"`
	Name      string `json:"name"`
	Hostname  string `json:"hostname"`
	Version   string `json:"version"`
	PublicKey string `json:"public_key"`
	Proof     string `json:"proof"`
}

// Registered is Cacti's answer to a registration.
type Registered struct {
	GatewayID    int    `json:"gateway_id"`
	Name         string `json:"name"`
	Enabled      bool   `json:"enabled"`
	PollInterval int    `json:"poll_interval"`
}

// Config is the configuration Cacti gives a gateway.
type Config struct {
	Gateway struct {
		ID      int    `json:"id"`
		Name    string `json:"name"`
		Enabled bool   `json:"enabled"`
	} `json:"gateway"`
	PollInterval int                `json:"poll_interval"`
	Targets      []collector.Target `json:"targets"`
}

// StatusReport is what a gateway reports: its backlog, each device's
// status, and the devices it stopped streaming from on removal.
type StatusReport struct {
	Backlog int                `json:"backlog"`
	Message string             `json:"message"`
	Targets []collector.Status `json:"targets"`
	Removed []int              `json:"removed"`
}

// Plane is a way of talking to Cacti.
type Plane interface {
	Name() string
	Register(ctx context.Context, r Registration) (Registered, error)
	Config(ctx context.Context) (Config, error)
	Status(ctx context.Context, s StatusReport) error
}

// answered tells whether an error is Cacti's answer, such as a refusal,
// rather than a sign that a plane cannot be reached.  Asking another plane
// would overrule it.  A 5xx comes from a server or proxy that fails.
func answered(err error) bool {
	var se *StatusError

	return errors.Is(err, ErrUnregistered) || (errors.As(err, &se) && se.Code >= 400 && se.Code < 500)
}

// Fallback uses its first plane, and the next while the first cannot be
// reached.  A plane's refusal is believed.
type Fallback struct {
	Planes []Plane
	Logger *slog.Logger
}

// Name names the planes.
func (f *Fallback) Name() string {
	name := ""

	for i, p := range f.Planes {
		if i > 0 {
			name += ", then "
		}

		name += p.Name()
	}

	return name
}

func (f *Fallback) logger() *slog.Logger {
	if f.Logger != nil {
		return f.Logger
	}

	return slog.Default()
}

// Register registers through the first plane that can be reached.
func (f *Fallback) Register(ctx context.Context, r Registration) (Registered, error) {
	var err error

	for _, p := range f.Planes {
		var res Registered

		if res, err = p.Register(ctx, r); err == nil {
			return res, nil
		}

		via := p.Name()
		if first, ok := p.(*RegisterFirst); ok && answered(err) {
			via = first.API.Name()
		}

		f.logger().Warn("registration failed", "via", via, "error", err)

		if answered(err) {
			break
		}
	}

	return Registered{}, err
}

// Config reads the configuration through the first plane that can be reached.
func (f *Fallback) Config(ctx context.Context) (Config, error) {
	var err error

	for _, p := range f.Planes {
		var cfg Config

		if cfg, err = p.Config(ctx); err == nil || errors.Is(err, ErrUnregistered) {
			return cfg, err
		}

		f.logger().Warn("reading the configuration failed", "via", p.Name(), "error", err)

		if answered(err) {
			break
		}
	}

	return Config{}, err
}

// Status reports through the first plane that can be reached.
func (f *Fallback) Status(ctx context.Context, s StatusReport) error {
	var err error

	for _, p := range f.Planes {
		if err = p.Status(ctx, s); err == nil || errors.Is(err, ErrUnregistered) {
			return err
		}

		f.logger().Warn("reporting status failed", "via", p.Name(), "error", err)

		if answered(err) {
			break
		}
	}

	return err
}

// A registration stream.php could not be reached for is tried again after
// registerWait, then after twice the last wait, up to registerWaitMost.
const (
	registerWait     = 30 * time.Second
	registerWaitMost = 5 * time.Minute
)

// RegisterFirst is a plane for a gateway that reads its configuration from
// the database.  Its metrics still go to stream.php, which takes an API Key
// for a gateway only when it registers there, so it registers there first.
// One goroutine uses it.
type RegisterFirst struct {
	Plane
	API    Plane
	Logger *slog.Logger

	// The registration to make once stream.php can be reached, and when to try; a zero next is none
	owed Registration
	wait time.Duration
	next time.Time
}

func (r *RegisterFirst) logger() *slog.Logger {
	if r.Logger != nil {
		return r.Logger
	}

	return slog.Default()
}

// later has the registration tried again after wait.
func (r *RegisterFirst) later(wait time.Duration, err error) {
	r.wait = min(wait, registerWaitMost)
	r.next = time.Now().Add(r.wait)

	r.logger().Warn("registration failed", "via", r.API.Name(), "error", err, "retry_after", r.wait)
}

// Register registers through stream.php, then through the database.  A
// refusal is believed; while stream.php cannot be reached, the gateway uses
// the database, and Config tries stream.php again.
func (r *RegisterFirst) Register(ctx context.Context, reg Registration) (Registered, error) {
	r.next = time.Time{}

	if _, err := r.API.Register(ctx, reg); err != nil {
		if answered(err) {
			return Registered{}, err
		}

		r.owed = reg
		r.later(registerWait, err)
	}

	return r.Plane.Register(ctx, reg)
}

// Config reads the configuration from the database, after making the
// registration stream.php could not be reached for.  Refused, the gateway is
// told to register, which reports why.
func (r *RegisterFirst) Config(ctx context.Context) (Config, error) {
	if r.next.IsZero() || time.Now().Before(r.next) {
		return r.Plane.Config(ctx)
	}

	_, err := r.API.Register(ctx, r.owed)

	switch {
	case err == nil:
		r.next = time.Time{}

		// stream.php may have given the gateway the row its API Key belongs to
		res, err := r.Plane.Register(ctx, r.owed)
		if err != nil {
			return Config{}, err
		}

		r.logger().Info("registered with Cacti", "via", r.API.Name(), "gateway_id", res.GatewayID, "name", res.Name, "enabled", res.Enabled)
	case answered(err):
		r.next = time.Time{}

		return Config{}, ErrUnregistered
	default:
		r.later(2*r.wait, err)
	}

	return r.Plane.Config(ctx)
}
