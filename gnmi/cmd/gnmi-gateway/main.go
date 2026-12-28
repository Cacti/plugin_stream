// Command gnmi-gateway is the Cacti gNMI Gateway: it connects to gNMI
// devices on an edge network and streams their telemetry to Cacti's Stream
// plugin.  See README.md.
package main

import (
	"context"
	"flag"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	_ "github.com/go-sql-driver/mysql"

	"github.com/Cacti/plugin_stream/gnmi/internal/config"
	"github.com/Cacti/plugin_stream/gnmi/internal/gateway"
)

// version is set at build time with -ldflags "-X main.version=...".
var version = "1.0.0"

func main() {
	healthcheck := flag.Bool("healthcheck", false, "check the health endpoint of a running gateway and exit")
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Parse()

	if *showVersion {
		fmt.Println(version)

		return
	}

	if *healthcheck {
		os.Exit(check())
	}

	cfg, err := config.Load(nil)

	log := slog.New(slog.NewTextHandler(os.Stdout, &slog.HandlerOptions{Level: level(cfg.LogLevel)}))
	slog.SetDefault(log)

	if err != nil {
		log.Error("the configuration in .env is incomplete", "error", err)
		os.Exit(2)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	if err := gateway.Run(ctx, cfg, version, log); err != nil && ctx.Err() == nil {
		log.Error("the gateway stopped", "error", err)
		os.Exit(1)
	}
}

// check asks the local health endpoint whether the gateway runs.
func check() int {
	addr := os.Getenv("HEALTH_ADDR")
	if addr == "" {
		addr = "127.0.0.1:8080"
	}

	client := &http.Client{Timeout: 5 * time.Second}

	resp, err := client.Get("http://" + addr + "/healthz")
	if err != nil {
		fmt.Fprintln(os.Stderr, err)

		return 1
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return 1
	}

	return 0
}

func level(name string) slog.Level {
	switch name {
	case "debug":
		return slog.LevelDebug
	case "warn", "warning":
		return slog.LevelWarn
	case "error":
		return slog.LevelError
	}

	return slog.LevelInfo
}
