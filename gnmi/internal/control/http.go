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
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/Cacti/plugin_stream/gnmi/internal/sender"
)

// HTTP talks to Cacti through stream.php, presenting the gateway's API Key
// as a bearer token and its UUID in the X-Gnmi-Gateway header.  It also
// posts the metrics.
type HTTP struct {
	URL       string
	APIKey    string
	UUID      string
	UserAgent string
	Client    *http.Client
}

// Name names the plane.
func (h *HTTP) Name() string {
	return "stream.php"
}

// endpoint is the URL of an operation: stream.php?gnmi=<op>.
func (h *HTTP) endpoint(op string) (string, error) {
	u, err := url.Parse(h.URL)
	if err != nil {
		return "", err
	}

	q := u.Query()
	q.Set("gnmi", op)
	u.RawQuery = q.Encode()

	return u.String(), nil
}

// StatusError is an HTTP answer other than success.
type StatusError struct {
	Code    int
	Message string
	// RetryAfter is the wait the Retry-After header asks for, nil without one
	RetryAfter *time.Duration
}

func (e *StatusError) Error() string {
	if e.Message != "" {
		return fmt.Sprintf("Cacti answered %d: %s", e.Code, e.Message)
	}

	return fmt.Sprintf("Cacti answered %d", e.Code)
}

func (h *HTTP) post(ctx context.Context, op string, body []byte) ([]byte, error) {
	endpoint, err := h.endpoint(op)
	if err != nil {
		return nil, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}

	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+h.APIKey)
	req.Header.Set("X-Gnmi-Gateway", h.UUID)
	req.Header.Set("User-Agent", h.UserAgent)

	client := h.Client
	if client == nil {
		client = http.DefaultClient
	}

	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()

	data, err := io.ReadAll(io.LimitReader(resp.Body, 16<<20))
	if err != nil {
		return nil, err
	}

	if resp.StatusCode < 200 || resp.StatusCode > 299 {
		var answer struct {
			Error string `json:"error"`
		}

		_ = json.Unmarshal(data, &answer)

		return nil, &StatusError{Code: resp.StatusCode, Message: answer.Error, RetryAfter: retryAfter(resp.Header.Get("Retry-After"))}
	}

	return data, nil
}

// retryAfter reads a Retry-After header: seconds, or a date.
func retryAfter(value string) *time.Duration {
	if seconds, err := strconv.ParseInt(value, 10, 32); err == nil && seconds >= 0 {
		d := time.Duration(seconds) * time.Second

		return &d
	}

	if at, err := http.ParseTime(value); err == nil {
		d := max(time.Until(at), 0)

		return &d
	}

	return nil
}

// unregistered maps Cacti's "unregistered" answer to ErrUnregistered.
func unregistered(err error) error {
	var se *StatusError

	if errors.As(err, &se) && se.Code == http.StatusNotFound && se.Message == "unregistered" {
		return ErrUnregistered
	}

	return err
}

// notCacti is a success that is not stream.php's answer.
func notCacti(data []byte) error {
	return fmt.Errorf("the answer is not from the Stream plugin: %.80q", data)
}

// Register registers the gateway.
func (h *HTTP) Register(ctx context.Context, r Registration) (Registered, error) {
	body, _ := json.Marshal(r)

	data, err := h.post(ctx, "register", body)
	if err != nil {
		return Registered{}, err
	}

	var res Registered

	if err := json.Unmarshal(data, &res); err != nil || res.GatewayID <= 0 {
		return Registered{}, notCacti(data)
	}

	return res, nil
}

// Config reads the gateway's configuration.
func (h *HTTP) Config(ctx context.Context) (Config, error) {
	data, err := h.post(ctx, "config", []byte("{}"))
	if err != nil {
		return Config{}, unregistered(err)
	}

	var cfg Config

	// Without both, a foreign or proxy answer would end every subscription and forget the devices
	if err := json.Unmarshal(data, &cfg); err != nil || cfg.Gateway.ID <= 0 || cfg.Targets == nil {
		return Config{}, notCacti(data)
	}

	return cfg, nil
}

// Status reports the gateway's status.
func (h *HTTP) Status(ctx context.Context, s StatusReport) error {
	body, _ := json.Marshal(s)

	_, err := h.post(ctx, "status", body)

	return unregistered(err)
}

// Post delivers a batch of metrics.  A batch Cacti refuses as the gateway is
// disabled is dropped.  One refused as too large or malformed is split, and a
// metric still refused alone is dropped while Cacti takes others.  A server error marks
// the batch as failed, so it is split if it keeps failing; a 503 without
// Retry-After may also mean that Cacti is away, so it takes longer.  Anything
// else is retried as it is, after Retry-After if Cacti gave one, with
// ErrUnregistered when the gateway must register first.  Only Cacti's
// acknowledgement counts as delivery, as a PHP error page can come with a 200
// status.
func (h *HTTP) Post(ctx context.Context, body []byte) error {
	data, err := h.post(ctx, "metrics", body)
	if err == nil {
		var ack struct {
			Accepted *int64 `json:"accepted"`
		}

		if json.Unmarshal(data, &ack) != nil || ack.Accepted == nil {
			return sender.Failed(fmt.Errorf("Cacti answered without acknowledging the batch: %.80q", data), false)
		}

		return nil
	}

	var se *StatusError

	if errors.As(err, &se) {
		switch {
		case se.Code == http.StatusBadRequest, se.Code == http.StatusRequestEntityTooLarge:
			return sender.Refused(err)
		case se.Code == http.StatusForbidden && strings.Contains(se.Message, "disabled"):
			return sender.Permanent(err)
		case se.RetryAfter != nil && (se.Code == http.StatusServiceUnavailable || se.Code == http.StatusTooManyRequests):
			return sender.Later(err, *se.RetryAfter)
		case se.Code >= http.StatusInternalServerError:
			return sender.Failed(err, se.Code == http.StatusServiceUnavailable)
		}
	}

	return unregistered(err)
}
