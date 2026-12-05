// Package agent implements the remote agent's runtime: an outbound WebSocket to the central
// app that it keeps alive (reconnecting with exponential backoff), over which it receives
// poll/scan jobs, executes them locally (ICMP/SNMP), and returns results.
package agent

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"sync"
	"sync/atomic"
	"time"

	"github.com/AthenaNetworks/mymate/agent/internal/config"
	"github.com/AthenaNetworks/mymate/agent/internal/poll"
	"github.com/AthenaNetworks/mymate/agent/internal/proto"
	"github.com/AthenaNetworks/mymate/agent/internal/upgrade"
	"github.com/gorilla/websocket"
)

const (
	handshakeTimeout = 15 * time.Second
	pingPeriod       = 30 * time.Second // how often we send a keepalive ping
	pongWait         = 45 * time.Second // no traffic within this -> treat the link as dead
	writeWait        = 10 * time.Second
	// After the hub says another copy of this agent connected with the same token, wait this long
	// before trying again, so two copies don't knock each other off every second.
	replacedWait = 5 * time.Minute
)

// errReplaced: the hub dropped us because another connection with our token took over.
var errReplaced = errors.New("another agent connected with this token, so the hub dropped this one")

// Options are the optional extras a run can have. The zero value is a plain agent.
type Options struct {
	// Upgrader is set when this agent can upgrade itself remotely: it then advertises the
	// capability, handles "upgrade", and reports upgrade outcomes when it connects.
	Upgrader *upgrade.Manager
	// OnHealthy runs once, the first time a hub connection has stayed up for
	// upgrade.HealthyAfter (a staged version proving it works).
	OnHealthy func()

	healthy   sync.Once
	upgrading atomic.Bool
}

// Run connects to the hub and stays connected, reconnecting forever until ctx is cancelled.
// The poller (with its per-interface counter state for bps deltas) outlives reconnects.
func Run(ctx context.Context, cfg *config.Config) error {
	return RunWith(ctx, cfg, &Options{})
}

// RunWith is Run with Options. It returns upgrade.ErrRestart once an upgrade has been staged,
// so the caller can restart into the new version.
func RunWith(ctx context.Context, cfg *config.Config, opts *Options) error {
	b := &backoff{min: time.Second, max: 60 * time.Second}
	poller := poll.New()
	if opts.Upgrader != nil {
		if why := cfg.UnverifiedTransport(); why != "" {
			slog.Warn("remote upgrades are off for this agent: " + why)
		}
	}

	for {
		if err := ctx.Err(); err != nil {
			return err
		}

		err := serve(ctx, cfg, b, poller, opts)
		if ctxErr := ctx.Err(); ctxErr != nil {
			return ctxErr
		}
		if errors.Is(err, upgrade.ErrRestart) {
			return err
		}

		wait := b.next()
		if errors.Is(err, errReplaced) {
			wait = replacedWait
			slog.Error("another copy of this agent is using the same token; each agent needs its own token", "retry_in", wait)
		}
		slog.Warn("disconnected from hub; reconnecting", "error", err, "retry_in", wait.Round(time.Millisecond))
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(wait):
		}
	}
}

// serve runs a single connection lifecycle: dial, hello, then read + keepalive until the
// link drops or ctx is cancelled. A single writer goroutine serialises all data writes
// (gorilla requires one concurrent writer), so poll goroutines can safely queue results.
func serve(ctx context.Context, cfg *config.Config, b *backoff, poller *poll.Poller, opts *Options) error {
	dialer := websocket.Dialer{
		HandshakeTimeout: handshakeTimeout,
		TLSClientConfig:  &tls.Config{InsecureSkipVerify: cfg.InsecureTLS}, //nolint:gosec // opt-in for self-signed dev
	}
	header := http.Header{}
	header.Set("Authorization", "Bearer "+cfg.Token)
	header.Set("User-Agent", "mymate-agent/"+Version)

	conn, resp, err := dialer.DialContext(ctx, cfg.ServerURL, header)
	if err != nil {
		return dialError(err, resp)
	}
	defer conn.Close()

	b.reset()
	slog.Info("connected to hub", "server", cfg.RedactedURL())

	ctx, cancel := context.WithCancelCause(ctx)
	defer cancel(nil)
	// Cancelling (an upgrade restart) must also unblock the read below.
	go func() { <-ctx.Done(); _ = conn.Close() }()

	send := make(chan []byte, 64)
	go writer(ctx, conn, send)
	go keepalive(ctx, conn)

	// Announce ourselves, with what we can do.
	send <- mustJSON(hello(cfg, opts))
	sendUpgradeReport(opts, send) // e.g. "rolled back" from before a restart

	// A connection that stays up proves this version works (see upgrade.HealthyAfter).
	go func() {
		select {
		case <-time.After(upgrade.HealthyAfter):
			opts.healthy.Do(func() {
				if opts.OnHealthy != nil {
					opts.OnHealthy()
				}
				sendUpgradeReport(opts, send)
			})
		case <-ctx.Done():
		}
	}()

	// Keepalive read deadline, advanced on every pong.
	conn.SetReadLimit(4 << 20)
	_ = conn.SetReadDeadline(time.Now().Add(pongWait))
	conn.SetPongHandler(func(string) error { return conn.SetReadDeadline(time.Now().Add(pongWait)) })

	for {
		_, data, err := conn.ReadMessage()
		if err != nil {
			if cause := context.Cause(ctx); errors.Is(cause, upgrade.ErrRestart) {
				return cause
			}
			return err
		}
		var msg proto.Inbound
		if err := json.Unmarshal(data, &msg); err != nil {
			slog.Warn("ignoring malformed message from hub", "error", err)
			continue
		}
		if msg.Type == "bye" {
			return byeError(msg.Payload)
		}
		if msg.Type == "upgrade" {
			startUpgrade(ctx, cfg, opts, send, msg.Payload, func() { cancel(upgrade.ErrRestart) })
			continue
		}
		handle(ctx, poller, send, msg)
	}
}

// hello is what the agent says about itself when it connects, with what it can do.
func hello(cfg *config.Config, opts *Options) proto.Hello {
	h := proto.Hello{Type: "hello", Version: Version, Platform: Platform(), Name: cfg.Name, Capabilities: []string{proto.CapNeighbors}}
	if upgradeBlocker(cfg, opts) == "" {
		h.Capabilities = append(h.Capabilities, proto.CapUpgrade)
	}
	return h
}

// upgradeBlocker says why this agent won't upgrade itself remotely, or "" when it will. The same
// answer decides whether the capability is advertised and whether an "upgrade" is acted on, so
// the two can't drift apart.
//
// An upgrade downloads a binary and runs it, and all that vouches for the binary is the
// connection it came over (the checksum arrives the same way). So it's only allowed when the
// agent can be sure the other end is its own server; otherwise anyone on the network path could
// send an "upgrade" and serve the binary, and run code on this host.
func upgradeBlocker(cfg *config.Config, opts *Options) string {
	if opts.Upgrader == nil {
		return "this agent can't upgrade itself (no writable state directory, or self-upgrade is turned off)"
	}
	if why := cfg.UnverifiedTransport(); why != "" {
		return "this agent won't upgrade itself because " + why + ", so it can't be sure a download really comes from the server. Upgrade it by hand, or connect it over https:// with a certificate it can check"
	}
	return ""
}

// handle dispatches an inbound message. Polling runs in its own goroutine so a slow SNMP
// device can't stall the read loop / keepalive; the result is queued on the send channel.
func handle(ctx context.Context, poller *poll.Poller, send chan<- []byte, msg proto.Inbound) {
	switch msg.Type {
	case "poll":
		var job proto.PollJob
		if err := json.Unmarshal(msg.Payload, &job); err != nil {
			slog.Warn("bad poll job", "error", err)
			return
		}
		go func() {
			result := poller.Run(ctx, job)
			select {
			case send <- mustJSON(proto.Result{Type: "result", Payload: mustJSON(result)}):
			case <-ctx.Done():
			}
		}()
	case "scan":
		var job proto.ScanJob
		if err := json.Unmarshal(msg.Payload, &job); err != nil {
			slog.Warn("bad scan job", "error", err)
			return
		}
		go func() {
			// Stream live scan feedback (scan_start / scan_progress) as it runs; drop a progress
			// tick if the send buffer is momentarily full rather than stalling the sweep.
			emit := func(v any) {
				select {
				case send <- mustJSON(v):
				default:
				}
			}
			result := poller.Scan(ctx, job, emit)
			select {
			case send <- mustJSON(proto.Result{Type: "discovery", Payload: mustJSON(result)}):
			case <-ctx.Done():
			}
		}()
	case "snmp_test":
		var t proto.SNMPTest
		if err := json.Unmarshal(msg.Payload, &t); err != nil {
			slog.Warn("bad snmp test", "error", err)
			return
		}
		go func() {
			select {
			case send <- mustJSON(poller.TestSNMP(t)):
			case <-ctx.Done():
			}
		}()
	default:
		slog.Debug("ignoring unknown message type", "type", msg.Type)
	}
}

// writer is the sole data-frame writer for a connection.
func writer(ctx context.Context, conn *websocket.Conn, send <-chan []byte) {
	for {
		select {
		case <-ctx.Done():
			return
		case b := <-send:
			_ = conn.SetWriteDeadline(time.Now().Add(writeWait))
			if err := conn.WriteMessage(websocket.TextMessage, b); err != nil {
				return
			}
		}
	}
}

func keepalive(ctx context.Context, conn *websocket.Conn) {
	t := time.NewTicker(pingPeriod)
	defer t.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			// WriteControl is safe concurrently with the data writer.
			if err := conn.WriteControl(websocket.PingMessage, nil, time.Now().Add(writeWait)); err != nil {
				return
			}
		}
	}
}

func mustJSON(v any) []byte {
	b, _ := json.Marshal(v)
	return b
}

// startUpgrade stages the version the hub asked for, in the background, reporting progress. Once
// it's staged and verified, restart() ends the session so the supervisor starts the new version.
// One at a time; an agent that can't or won't upgrade itself (upgradeBlocker) says so.
func startUpgrade(ctx context.Context, cfg *config.Config, opts *Options, send chan<- []byte, payload json.RawMessage, restart func()) {
	var job proto.Upgrade
	if err := json.Unmarshal(payload, &job); err != nil {
		slog.Warn("bad upgrade request", "error", err)
		return
	}
	status := func(stage, msg string) {
		select {
		case send <- mustJSON(proto.UpgradeStatus{Type: "upgrade_status", Stage: stage, Version: job.Version, Message: msg}):
		case <-ctx.Done():
		}
	}
	if why := upgradeBlocker(cfg, opts); why != "" {
		slog.Warn("refusing an upgrade request: " + why)
		status(upgrade.StageFailed, why)
		return
	}
	if job.Version == Version {
		status(upgrade.StageDone, "")
		return
	}
	if !opts.upgrading.CompareAndSwap(false, true) {
		return // one already running
	}
	go func() {
		defer opts.upgrading.Store(false)
		slog.Info("upgrading", "from", Version, "to", job.Version)
		status(upgrade.StageDownloading, "")
		t := upgrade.Target{Version: job.Version, Path: job.Path, SHA256: job.SHA256, Size: job.Size}
		if err := opts.Upgrader.Stage(ctx, t, cfg.ServerURL, cfg.Token, cfg.InsecureTLS); err != nil {
			slog.Error("upgrade failed, staying on this version", "to", job.Version, "error", err)
			status(upgrade.StageFailed, err.Error())
			return
		}
		slog.Info("upgrade staged, restarting into it", "version", job.Version)
		status(upgrade.StageRestarting, "")
		time.Sleep(time.Second) // let the status go out before the session ends
		restart()
	}()
}

// sendUpgradeReport sends a saved upgrade outcome to the hub, once.
func sendUpgradeReport(opts *Options, send chan<- []byte) {
	if opts.Upgrader == nil {
		return
	}
	if r := opts.Upgrader.TakeReport(); r != nil {
		send <- mustJSON(proto.UpgradeStatus{Type: "upgrade_status", Stage: r.Stage, Version: r.Version, Message: r.Message})
	}
}

// byeError is why the hub ended the session. Payload is optional (older hubs send none).
func byeError(payload json.RawMessage) error {
	var bye proto.Bye
	_ = json.Unmarshal(payload, &bye)
	if bye.Reason == "replaced" {
		return errReplaced
	}
	return errors.New("hub closed the session")
}

func dialError(err error, resp *http.Response) error {
	if resp != nil {
		switch resp.StatusCode {
		case http.StatusUnauthorized, http.StatusForbidden:
			return fmt.Errorf("hub rejected the token (HTTP %d) - check MYMATE_AGENT_TOKEN", resp.StatusCode)
		case http.StatusNotFound:
			return fmt.Errorf("hub endpoint not found (HTTP 404) - check MYMATE_URL")
		}
		return fmt.Errorf("handshake failed (HTTP %d): %w", resp.StatusCode, err)
	}
	return fmt.Errorf("connect: %w", err)
}

// backoff is exponential with full jitter, capped.
type backoff struct {
	min, max time.Duration
	cur      time.Duration
}

func (b *backoff) next() time.Duration {
	if b.cur == 0 {
		b.cur = b.min
	} else {
		b.cur *= 2
		if b.cur > b.max {
			b.cur = b.max
		}
	}
	return b.min + time.Duration(rand.Int64N(int64(b.cur-b.min)+1))
}

func (b *backoff) reset() { b.cur = 0 }
