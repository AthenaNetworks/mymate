package agent

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"runtime"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/AthenaNetworks/mymate/agent/internal/config"
	"github.com/AthenaNetworks/mymate/agent/internal/proto"
	"github.com/AthenaNetworks/mymate/agent/internal/upgrade"
)

// upgrader is a working upgrade manager on a throwaway state directory.
func upgrader(t *testing.T) *upgrade.Manager {
	t.Helper()
	t.Setenv(upgrade.EnvDisable, "")
	t.Setenv(upgrade.EnvDir, t.TempDir())
	m := upgrade.New(Version)
	if m == nil {
		t.Fatal("expected a manager for a writable state dir")
	}
	return m
}

// nextStatus is the next upgrade_status the agent queued for the hub.
func nextStatus(t *testing.T, send <-chan []byte) proto.UpgradeStatus {
	t.Helper()
	select {
	case b := <-send:
		var s proto.UpgradeStatus
		if err := json.Unmarshal(b, &s); err != nil || s.Type != "upgrade_status" {
			t.Fatalf("expected an upgrade_status, got %s (%v)", b, err)
		}
		return s
	case <-time.After(10 * time.Second):
		t.Fatal("no upgrade_status was sent")
		return proto.UpgradeStatus{}
	}
}

// A remote upgrade downloads a binary and runs it, so the agent only offers it when it can be
// sure it's talking to its own server: TLS, with the certificate checked.
func TestHelloOffersUpgradeOnlyOverAVerifiedConnection(t *testing.T) {
	mgr := upgrader(t)
	cases := []struct {
		name     string
		url      string
		insecure bool
		mgr      *upgrade.Manager
		want     bool
	}{
		{"https, certificate checked", "wss://app.example.com/agent", false, mgr, true},
		{"plain http", "ws://app.example.com/agent", false, mgr, false},
		{"plain http to a private address", "ws://10.0.0.5:8080/agent", false, mgr, false},
		{"https, certificate not checked", "wss://app.example.com/agent", true, mgr, false},
		{"plain http and certificate not checked", "ws://app.example.com/agent", true, mgr, false},
		{"a server on this machine's loopback", "ws://127.0.0.1:9091/agent", false, mgr, true},
		{"https, but it can't upgrade itself anyway", "wss://app.example.com/agent", false, nil, false},
	}
	for _, c := range cases {
		cfg := &config.Config{ServerURL: c.url, Token: "tok", Name: "site-a", InsecureTLS: c.insecure}
		h := hello(cfg, &Options{Upgrader: c.mgr})
		if got := slices.Contains(h.Capabilities, proto.CapUpgrade); got != c.want {
			t.Errorf("%s: offers upgrade = %v, want %v (capabilities %v)", c.name, got, c.want, h.Capabilities)
		}
		// Everything else in the hello is the same either way.
		if h.Type != "hello" || h.Version != Version || h.Name != "site-a" || !slices.Contains(h.Capabilities, proto.CapNeighbors) {
			t.Errorf("%s: hello = %+v", c.name, h)
		}
	}
}

// Not offering it isn't enough: whoever is on the other end of an unverified connection can send
// an "upgrade" anyway. It must be refused before anything is downloaded.
func TestUpgradeIsRefusedOverAnUnverifiedConnection(t *testing.T) {
	payload := json.RawMessage(`{"version":"v9.9.9","path":"/agent/binary/v9.9.9/linux_amd64","sha256":"` + strings.Repeat("ab", 32) + `","size":10}`)
	cases := []struct {
		name string
		cfg  config.Config
		why  string
	}{
		{"plain http", config.Config{ServerURL: "ws://hub.invalid/agent", Token: "tok"}, "isn't encrypted"},
		{"certificate not checked", config.Config{ServerURL: "wss://hub.invalid/agent", Token: "tok", InsecureTLS: true}, "MYMATE_AGENT_INSECURE"},
	}
	for _, c := range cases {
		opts := &Options{Upgrader: upgrader(t)}
		send := make(chan []byte, 8)
		restarted := false

		startUpgrade(context.Background(), &c.cfg, opts, send, payload, func() { restarted = true })

		s := nextStatus(t, send)
		if s.Stage != upgrade.StageFailed || s.Version != "v9.9.9" || !strings.Contains(s.Message, c.why) {
			t.Errorf("%s: status = %+v, want a refusal that says why", c.name, s)
		}
		if opts.upgrading.Load() || len(send) != 0 || restarted {
			t.Errorf("%s: an upgrade was started (upgrading=%v, queued=%d, restarted=%v)", c.name, opts.upgrading.Load(), len(send), restarted)
		}
		if st := opts.Upgrader.Load(); st.Pending != "" {
			t.Errorf("%s: %s was staged", c.name, st.Pending)
		}
	}
}

// Over a verified connection nothing changes: the request is taken up as before.
func TestUpgradeIsStillAcceptedOverAVerifiedConnection(t *testing.T) {
	cfg := &config.Config{ServerURL: "wss://hub.invalid/agent", Token: "tok"}
	opts := &Options{Upgrader: upgrader(t)}
	send := make(chan []byte, 8)

	// Asked for the version it already runs: the shortest path through an accepted request.
	startUpgrade(context.Background(), cfg, opts, send, json.RawMessage(`{"version":"`+Version+`"}`), func() {})

	if s := nextStatus(t, send); s.Stage != upgrade.StageDone {
		t.Errorf("status = %+v, want done", s)
	}
}

// The whole thing against a server on loopback, which is how agent/test/upgrade.sh runs it.
func TestUpgradeFromALoopbackServerStillStages(t *testing.T) {
	if runtime.GOOS == "windows" {
		t.Skip("uses a shell script as the fake binary")
	}
	bin := []byte("#!/bin/sh\necho 'mymate-agent v2.0.0 (test)'\n")
	sum := sha256.Sum256(bin)
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/agent/binary/v2.0.0/linux_amd64" || r.Header.Get("Authorization") != "Bearer tok" {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		_, _ = w.Write(bin)
	}))
	defer srv.Close()

	cfg := &config.Config{ServerURL: "ws://" + srv.Listener.Addr().String() + "/agent", Token: "tok"}
	opts := &Options{Upgrader: upgrader(t)}
	send := make(chan []byte, 8)
	restart := make(chan struct{})
	job, _ := json.Marshal(proto.Upgrade{Version: "v2.0.0", Path: "/agent/binary/v2.0.0/linux_amd64", SHA256: hex.EncodeToString(sum[:]), Size: int64(len(bin))})

	startUpgrade(context.Background(), cfg, opts, send, job, func() { close(restart) })

	if s := nextStatus(t, send); s.Stage != upgrade.StageDownloading {
		t.Fatalf("first status = %+v, want downloading", s)
	}
	if s := nextStatus(t, send); s.Stage != upgrade.StageRestarting {
		t.Fatalf("second status = %+v, want restarting", s)
	}
	select {
	case <-restart:
	case <-time.After(10 * time.Second):
		t.Fatal("the agent never restarted into the staged version")
	}
	if st := opts.Upgrader.Load(); st.Pending != "v2.0.0" {
		t.Errorf("state = %+v, want v2.0.0 pending", st)
	}
}
