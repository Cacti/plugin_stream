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

	"github.com/Cacti/plugin_stream/gnmi/internal/collector"
)

// ErrUnregistered tells the gateway to register again, as Cacti no longer
// knows it, such as after an administrator deleted it.
var ErrUnregistered = errors.New("the gateway is not registered with Cacti")

// Registration is what a gateway tells Cacti about itself.
type Registration struct {
	UUID      string `json:"uuid"`
	Name      string `json:"name"`
	Hostname  string `json:"hostname"`
	Version   string `json:"version"`
	PublicKey string `json:"public_key"`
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

// Fallback uses its first plane, and the second when the first fails.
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

// Register registers through the first plane that answers.
func (f *Fallback) Register(ctx context.Context, r Registration) (Registered, error) {
	var err error

	for _, p := range f.Planes {
		var res Registered

		if res, err = p.Register(ctx, r); err == nil {
			return res, nil
		}

		f.logger().Warn("registration failed", "via", p.Name(), "error", err)
	}

	return Registered{}, err
}

// Config reads the configuration through the first plane that answers.  A
// plane that says the gateway is unknown is believed.
func (f *Fallback) Config(ctx context.Context) (Config, error) {
	var err error

	for _, p := range f.Planes {
		var cfg Config

		if cfg, err = p.Config(ctx); err == nil || errors.Is(err, ErrUnregistered) {
			return cfg, err
		}

		f.logger().Warn("reading the configuration failed", "via", p.Name(), "error", err)
	}

	return Config{}, err
}

// Status reports through the first plane that answers.
func (f *Fallback) Status(ctx context.Context, s StatusReport) error {
	var err error

	for _, p := range f.Planes {
		if err = p.Status(ctx, s); err == nil || errors.Is(err, ErrUnregistered) {
			return err
		}

		f.logger().Warn("reporting status failed", "via", p.Name(), "error", err)
	}

	return err
}
