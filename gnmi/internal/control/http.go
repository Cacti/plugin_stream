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
	"strings"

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

		return nil, &StatusError{Code: resp.StatusCode, Message: answer.Error}
	}

	return data, nil
}

// unregistered maps Cacti's "unregistered" answer to ErrUnregistered.
func unregistered(err error) error {
	var se *StatusError

	if errors.As(err, &se) && se.Code == http.StatusNotFound && se.Message == "unregistered" {
		return ErrUnregistered
	}

	return err
}

// Register registers the gateway.
func (h *HTTP) Register(ctx context.Context, r Registration) (Registered, error) {
	body, _ := json.Marshal(r)

	data, err := h.post(ctx, "register", body)
	if err != nil {
		return Registered{}, err
	}

	var res Registered

	return res, json.Unmarshal(data, &res)
}

// Config reads the gateway's configuration.
func (h *HTTP) Config(ctx context.Context) (Config, error) {
	data, err := h.post(ctx, "config", []byte("{}"))
	if err != nil {
		return Config{}, unregistered(err)
	}

	var cfg Config

	return cfg, json.Unmarshal(data, &cfg)
}

// Status reports the gateway's status.
func (h *HTTP) Status(ctx context.Context, s StatusReport) error {
	body, _ := json.Marshal(s)

	_, err := h.post(ctx, "status", body)

	return unregistered(err)
}

// Post delivers a batch of metrics.  A batch Cacti cannot take, or refuses
// as the gateway is disabled, is dropped; anything else is retried, with
// ErrUnregistered when the gateway must register first.  Only
// Cacti's acknowledgement counts as delivery, as a PHP error page can come
// with a 200 status.
func (h *HTTP) Post(ctx context.Context, body []byte) error {
	data, err := h.post(ctx, "metrics", body)
	if err == nil {
		var ack struct {
			Accepted *int64 `json:"accepted"`
		}

		if json.Unmarshal(data, &ack) != nil || ack.Accepted == nil {
			return fmt.Errorf("Cacti answered without acknowledging the batch: %.80q", data)
		}

		return nil
	}

	var se *StatusError

	if errors.As(err, &se) {
		switch {
		case se.Code == http.StatusBadRequest, se.Code == http.StatusRequestEntityTooLarge:
			return sender.Permanent(err)
		case se.Code == http.StatusForbidden && strings.Contains(se.Message, "disabled"):
			return sender.Permanent(err)
		}
	}

	return unregistered(err)
}
