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

package collector

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"log/slog"
	"math/rand/v2"
	"net"
	"sort"
	"strconv"
	"sync"
	"sync/atomic"
	"time"

	gpb "github.com/openconfig/gnmi/proto/gnmi"
	"google.golang.org/grpc"
	"google.golang.org/grpc/credentials"
	"google.golang.org/grpc/credentials/insecure"
	"google.golang.org/grpc/keepalive"
	"google.golang.org/grpc/metadata"

	"github.com/Cacti/plugin_stream/gnmi/internal/metric"
	"github.com/Cacti/plugin_stream/gnmi/internal/text"
)

// Options tune how the manager dials devices.
type Options struct {
	// RootCAs verifies device certificates; nil uses the system roots.
	RootCAs *x509.CertPool
	// MinBackoff and MaxBackoff bound the wait between reconnects.
	MinBackoff time.Duration
	MaxBackoff time.Duration
	// StableAfter is how long a subscription must have streamed before the
	// wait between reconnects starts again at MinBackoff.
	StableAfter time.Duration
	// StopGrace is how long a device may take to end a subscription the
	// gateway half-closed, before the RPC is cancelled.
	StopGrace time.Duration
	// StopTimeout bounds how long a device's subscription may take to end.
	StopTimeout time.Duration
	// KeepaliveTime is how long a connection may be silent before the device
	// is pinged, and KeepaliveTimeout how long it has to answer.
	KeepaliveTime    time.Duration
	KeepaliveTimeout time.Duration
	// DialOptions are added to every connection, as tests do.
	DialOptions []grpc.DialOption
	Logger      *slog.Logger
}

// Manager runs one gNMI subscription per active device, and stops them
// when Cacti disables or removes the device.
type Manager struct {
	opts     Options
	out      chan<- metric.Metric
	mu       sync.Mutex
	sessions map[int]*session
	statuses map[int]*Status
}

type session struct {
	target Target
	hash   string
	cancel context.CancelFunc
	done   chan struct{}

	mu       sync.Mutex
	stream   gpb.GNMI_SubscribeClient
	stopping atomic.Bool

	// Values left out since dropLogged, when they were last logged; only run uses them
	dropped    uint64
	dropLogged time.Time
}

// dropLogInterval is the least time between logging dropped values of a device.
const dropLogInterval = time.Minute

// NewManager creates a manager that sends the metrics it receives to out.
func NewManager(out chan<- metric.Metric, opts Options) *Manager {
	if opts.MinBackoff <= 0 {
		opts.MinBackoff = time.Second
	}

	if opts.MaxBackoff <= 0 {
		opts.MaxBackoff = time.Minute
	}

	if opts.StableAfter <= 0 {
		opts.StableAfter = time.Minute
	}

	if opts.StopGrace <= 0 {
		opts.StopGrace = 2 * time.Second
	}

	if opts.StopTimeout <= 0 {
		opts.StopTimeout = 10 * time.Second
	}

	// Servers refuse pings more often than every 5 minutes unless set otherwise
	if opts.KeepaliveTime <= 0 {
		opts.KeepaliveTime = 5 * time.Minute
	}

	if opts.KeepaliveTimeout <= 0 {
		opts.KeepaliveTimeout = 20 * time.Second
	}

	if opts.Logger == nil {
		opts.Logger = slog.Default()
	}

	return &Manager{opts: opts, out: out, sessions: map[int]*session{}, statuses: map[int]*Status{}}
}

// Reconcile brings the running subscriptions in line with the devices Cacti
// configured.  A device that changed is resubscribed; one disabled, removed
// or no longer configured has its subscription ended, so it stops
// streaming, before the connection closes.  It returns the devices that were
// to be removed, now stopped, whose removal Cacti waits to be told of.
func (m *Manager) Reconcile(targets []Target) []int {
	desired := map[int]Target{}
	for _, t := range targets {
		desired[t.ID] = t
	}

	var stopping []*session

	m.mu.Lock()

	for id, s := range m.sessions {
		t, ok := desired[id]

		if !ok || t.State != StateActive || t.Problem != "" || t.Hash() != s.hash {
			stopping = append(stopping, s)
			delete(m.sessions, id)
		}
	}

	m.mu.Unlock()

	m.stopAll(stopping)

	var removed []int

	m.mu.Lock()
	defer m.mu.Unlock()

	for _, t := range targets {
		switch t.State {
		case StateActive:
			if t.Problem != "" {
				m.statusLocked(t.ID).Status = StatusError
				m.statusLocked(t.ID).Message = t.Problem

				continue
			}

			if _, running := m.sessions[t.ID]; !running {
				m.startLocked(t)
			}
		case StateRemove:
			removed = append(removed, t.ID)
			delete(m.statuses, t.ID)
		default:
			st := m.statusLocked(t.ID)
			st.Status = StatusDisabled
			st.Message = ""
		}
	}

	for id := range m.statuses {
		if _, ok := desired[id]; !ok {
			delete(m.statuses, id)
		}
	}

	sort.Ints(removed)

	return removed
}

// StopAll ends every subscription, as the gateway does when it shuts down.
func (m *Manager) StopAll() {
	m.mu.Lock()

	var stopping []*session
	for id, s := range m.sessions {
		stopping = append(stopping, s)
		delete(m.sessions, id)
	}

	m.mu.Unlock()

	m.stopAll(stopping)
}

// Statuses returns each device's status, by device id.
func (m *Manager) Statuses() []Status {
	m.mu.Lock()
	defer m.mu.Unlock()

	out := make([]Status, 0, len(m.statuses))
	for _, s := range m.statuses {
		out = append(out, *s)
	}

	sort.Slice(out, func(i, j int) bool { return out[i].ID < out[j].ID })

	return out
}

// Running tells whether a device has a subscription running.
func (m *Manager) Running(id int) bool {
	m.mu.Lock()
	defer m.mu.Unlock()

	_, ok := m.sessions[id]

	return ok
}

func (m *Manager) statusLocked(id int) *Status {
	st, ok := m.statuses[id]
	if !ok {
		st = &Status{ID: id}
		m.statuses[id] = st
	}

	return st
}

func (m *Manager) setStatus(id int, update func(*Status)) {
	m.mu.Lock()
	defer m.mu.Unlock()

	update(m.statusLocked(id))
}

func (m *Manager) startLocked(t Target) {
	ctx, cancel := context.WithCancel(context.Background())
	s := &session{target: t, hash: t.Hash(), cancel: cancel, done: make(chan struct{})}

	m.sessions[t.ID] = s
	st := m.statusLocked(t.ID)
	st.Status = StatusConnecting
	st.Message = ""

	go m.run(ctx, s)
}

// stopAll stops sessions in parallel and waits for them.
func (m *Manager) stopAll(sessions []*session) {
	var wg sync.WaitGroup

	for _, s := range sessions {
		wg.Add(1)

		go func(s *session) {
			defer wg.Done()
			m.stop(s)
		}(s)
	}

	wg.Wait()
}

// stop ends a subscription gracefully, so the device stops streaming before
// the connection closes: the gateway half-closes the Subscribe stream and
// gives the device StopGrace to end the subscription, then cancels the RPC,
// which every gNMI target takes as the end of the subscription, and only
// then closes the connection.
func (m *Manager) stop(s *session) {
	s.stopping.Store(true)

	s.mu.Lock()
	closed := s.stream != nil
	if closed {
		_ = s.stream.CloseSend()
	}
	s.mu.Unlock()

	if closed {
		select {
		case <-s.done:
		case <-time.After(m.opts.StopGrace):
		}
	}

	s.cancel()

	select {
	case <-s.done:
	case <-time.After(m.opts.StopTimeout):
		m.opts.Logger.Warn("subscription did not end in time", "device", s.target.Name)
	}

	m.opts.Logger.Info("stopped streaming from device", "device", s.target.Name, "id", s.target.ID)
}

// run keeps a device subscribed, reconnecting with a growing, jittered
// backoff.
func (m *Manager) run(ctx context.Context, s *session) {
	defer close(s.done)

	backoff := m.opts.MinBackoff

	for {
		started := time.Now()
		streamed, err := m.subscribe(ctx, s)

		if ctx.Err() != nil || s.stopping.Load() {
			return
		}

		// One update is not enough: a device that drops every stream after it would be dialed without pause
		if streamed && time.Since(started) >= m.opts.StableAfter {
			backoff = m.opts.MinBackoff
		}

		msg := "the subscription ended"
		if err != nil {
			msg = err.Error()
		}

		pause := jitter(backoff)

		m.opts.Logger.Warn("device subscription failed", "device", s.target.Name, "error", msg, "retry", pause)
		m.setStatus(s.target.ID, func(st *Status) {
			st.Status = StatusError
			st.Message = text.Truncate(msg, 250)
		})

		select {
		case <-ctx.Done():
			return
		case <-time.After(pause):
		}

		backoff *= 2
		if backoff > m.opts.MaxBackoff {
			backoff = m.opts.MaxBackoff
		}
	}
}

// SubscribeRequest builds the Subscribe request for a device.
func SubscribeRequest(t Target) (*gpb.SubscribeRequest, error) {
	if len(t.Classes) == 0 {
		return nil, errors.New("no classes are configured for this device")
	}

	mode := gpb.SubscriptionMode_SAMPLE
	switch t.Mode {
	case "on_change":
		mode = gpb.SubscriptionMode_ON_CHANGE
	case "target_defined":
		mode = gpb.SubscriptionMode_TARGET_DEFINED
	}

	encoding := gpb.Encoding_PROTO
	switch t.Encoding {
	case "json_ietf":
		encoding = gpb.Encoding_JSON_IETF
	case "json":
		encoding = gpb.Encoding_JSON
	}

	list := &gpb.SubscriptionList{Mode: gpb.SubscriptionList_STREAM, Encoding: encoding}

	if t.Origin != "" {
		list.Prefix = &gpb.Path{Origin: t.Origin}
	}

	for _, c := range t.Classes {
		p, err := ParsePath(c.Path)
		if err != nil {
			return nil, fmt.Errorf("class %s: %w", c.Class, err)
		}

		sub := &gpb.Subscription{Path: p, Mode: mode}
		if mode != gpb.SubscriptionMode_ON_CHANGE && t.SampleInterval > 0 {
			sub.SampleInterval = uint64(time.Duration(t.SampleInterval) * time.Second)
		}

		list.Subscription = append(list.Subscription, sub)
	}

	return &gpb.SubscribeRequest{Request: &gpb.SubscribeRequest_Subscribe{Subscribe: list}}, nil
}

// transport builds the transport credentials a device is dialed with.
func (m *Manager) transport(t Target) credentials.TransportCredentials {
	switch t.TLS {
	case "insecure":
		return insecure.NewCredentials()
	case "tls_skip_verify":
		return credentials.NewTLS(&tls.Config{MinVersion: tls.VersionTLS12, InsecureSkipVerify: true}) //nolint:gosec // the administrator chose not to verify
	}

	return credentials.NewTLS(&tls.Config{MinVersion: tls.VersionTLS12, RootCAs: m.opts.RootCAs, ServerName: t.TLSServerName})
}

// subscribe dials a device and streams from it until the stream fails or
// the session is stopped.  It reports whether any update arrived.
func (m *Manager) subscribe(ctx context.Context, s *session) (bool, error) {
	t := s.target

	req, err := SubscribeRequest(t)
	if err != nil {
		return false, err
	}

	conv, err := NewConverter(t.Name, t.Classes)
	if err != nil {
		return false, err
	}

	m.setStatus(t.ID, func(st *Status) {
		st.Status = StatusConnecting
	})

	// A device that vanishes closes nothing: pinging it after a silence is what ends the subscription
	opts := append([]grpc.DialOption{
		grpc.WithTransportCredentials(m.transport(t)),
		grpc.WithKeepaliveParams(keepalive.ClientParameters{Time: m.opts.KeepaliveTime, Timeout: m.opts.KeepaliveTimeout}),
	}, m.opts.DialOptions...)

	conn, err := grpc.NewClient(net.JoinHostPort(t.Address, strconv.Itoa(t.Port)), opts...)
	if err != nil {
		return false, err
	}
	defer conn.Close()

	if t.Username != "" {
		ctx = metadata.AppendToOutgoingContext(ctx, "username", t.Username, "password", t.Password)
	}

	stream, err := gpb.NewGNMIClient(conn).Subscribe(ctx)
	if err != nil {
		return false, err
	}

	if err := stream.Send(req); err != nil {
		return false, err
	}

	s.mu.Lock()
	s.stream = stream
	s.mu.Unlock()

	defer func() {
		s.mu.Lock()
		s.stream = nil
		s.mu.Unlock()
	}()

	m.opts.Logger.Info("subscribed to device", "device", t.Name, "address", t.Address, "classes", len(t.Classes))

	streamed := false

	for {
		resp, err := stream.Recv()
		if err != nil {
			if ctx.Err() != nil || s.stopping.Load() {
				return streamed, nil
			}

			return streamed, err
		}

		switch r := resp.GetResponse().(type) {
		case *gpb.SubscribeResponse_Update:
			metrics := conv.Convert(r.Update, time.Now())
			m.reportDropped(s, conv.Dropped(), time.Now())
			streamed = true

			m.setStatus(t.ID, func(st *Status) {
				st.Status = StatusStreaming
				st.Message = ""
				st.LastUpdate = time.Now().Unix()
				st.Updates++
			})

			for _, mt := range metrics {
				select {
				case m.out <- mt:
				case <-ctx.Done():
					return streamed, nil
				}
			}
		case *gpb.SubscribeResponse_SyncResponse:
			m.setStatus(t.ID, func(st *Status) {
				st.Status = StatusStreaming
				st.Message = ""
			})
		}
	}
}

// reportDropped logs what the converter left out of a device's notifications,
// once in dropLogInterval at most.
func (m *Manager) reportDropped(s *session, dropped uint64, now time.Time) {
	s.dropped += dropped

	if s.dropped == 0 || now.Sub(s.dropLogged) < dropLogInterval {
		return
	}

	m.opts.Logger.Warn("dropped values nested too deep or too large for one notification", "device", s.target.Name, "dropped", s.dropped)

	s.dropped, s.dropLogged = 0, now
}

// jitter shortens a wait by up to half, so devices that failed together do
// not all reconnect together.
func jitter(d time.Duration) time.Duration {
	return d - rand.N(d/2+1)
}
