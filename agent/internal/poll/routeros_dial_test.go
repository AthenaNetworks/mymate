package poll

import (
	"errors"
	"io"
	"net"
	"os"
	"sync"
	"testing"
	"time"

	"github.com/AthenaNetworks/mymate/agent/internal/proto"
	rosproto "github.com/go-routeros/routeros/v3/proto"
)

// shortRouterOSLimits shortens the RouterOS time limits for one test, so a test that waits for
// one to pass stays fast.
func shortRouterOSLimits(t *testing.T, login, budget time.Duration) {
	t.Helper()
	l, s, b := routerOSLoginTimeout, routerOSScanLoginTimeout, routerOSBudget
	routerOSLoginTimeout, routerOSScanLoginTimeout, routerOSBudget = login, login, budget
	t.Cleanup(func() { routerOSLoginTimeout, routerOSScanLoginTimeout, routerOSBudget = l, s, b })
}

// silentListener accepts TCP connections and then never says a word - a hung API service, or a
// host that just happens to listen on the API port. hungUp gets a value each time a client
// closes its end.
func silentListener(t *testing.T) (ip string, port int, hungUp <-chan struct{}) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { ln.Close() })
	closed := make(chan struct{}, 16)
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go func() {
				_, _ = io.Copy(io.Discard, c) // returns once the client hangs up
				c.Close()
				closed <- struct{}{}
			}()
		}
	}()
	addr := ln.Addr().(*net.TCPAddr)
	return addr.IP.String(), addr.Port, closed
}

// fakeRouterOSAPI is a tiny RouterOS API: it accepts any login, then answers each command with the
// rows reply gives for it. A command reply says ok=false for is never answered: the connection
// just goes quiet, like a router that hangs part way through. logins gets the /login words.
func fakeRouterOSAPI(t *testing.T, reply func(cmd string) (rows []map[string]string, ok bool)) (ip string, port int, logins <-chan map[string]string) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	seen := make(chan map[string]string, 16)
	var mu sync.Mutex
	var conns []net.Conn
	t.Cleanup(func() {
		ln.Close()
		mu.Lock()
		defer mu.Unlock()
		for _, c := range conns {
			c.Close()
		}
	})
	serve := func(c net.Conn) {
		r, w := rosproto.NewReader(c), rosproto.NewWriter(c)
		send := func(word string, m map[string]string) {
			w.BeginSentence()
			w.WriteWord(word)
			for k, v := range m {
				w.WriteWord("=" + k + "=" + v)
			}
			_ = w.EndSentence()
		}
		for {
			sen, err := r.ReadSentence()
			if err != nil {
				return
			}
			if sen.Word == "/login" {
				seen <- sen.Map
				send("!done", nil)
				continue
			}
			rows, ok := reply(sen.Word)
			if !ok {
				continue // say nothing, keep the connection open
			}
			for _, row := range rows {
				send("!re", row)
			}
			send("!done", nil)
		}
	}
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			mu.Lock()
			conns = append(conns, c)
			mu.Unlock()
			go serve(c)
		}
	}()
	addr := ln.Addr().(*net.TCPAddr)
	return addr.IP.String(), addr.Port, seen
}

// returnsWithin fails the test when f is still running after d.
func returnsWithin(t *testing.T, name string, d time.Duration, f func()) {
	t.Helper()
	done := make(chan struct{})
	go func() { f(); close(done) }()
	select {
	case <-done:
	case <-time.After(d):
		t.Fatalf("%s was still blocked after %s", name, d)
	}
}

// An endpoint that accepts the connection and never answers the login used to block every one of
// these for good (routeros.DialTimeout only limits the connect), and with them the whole poll.
func TestRouterOSCallsGiveUpOnASilentEndpoint(t *testing.T) {
	shortRouterOSLimits(t, 200*time.Millisecond, 200*time.Millisecond)
	ip, port, hungUp := silentListener(t)
	p := New()
	target := proto.RouterOSTarget{
		DeviceID: 1, IP: ip, APIPort: port, Username: "u", Password: "p", Optical: true, Discover: true,
		Interfaces: []proto.IfaceTarget{{InterfaceID: 1, Name: "ether1"}},
	}
	limit := 3 * time.Second // far above the 200ms limit, far below "hangs"

	returnsWithin(t, "pollRouterOS", limit, func() {
		if got := p.pollRouterOS(target); got != nil {
			t.Errorf("pollRouterOS = %+v, want nil", got)
		}
	})
	returnsWithin(t, "pollRouterOSMetrics", limit, func() {
		if got := p.pollRouterOSMetrics(target); got != nil {
			t.Errorf("pollRouterOSMetrics = %+v, want nil", got)
		}
	})
	returnsWithin(t, "pollRouterOSOptical", limit, func() {
		if got := p.pollRouterOSOptical(target); got != nil {
			t.Errorf("pollRouterOSOptical = %+v, want nil", got)
		}
	})
	returnsWithin(t, "discoverRouterOS", limit, func() {
		if got := p.discoverRouterOS(target); got != nil {
			t.Errorf("discoverRouterOS = %+v, want nil", got)
		}
	})
	returnsWithin(t, "routerosLoginOK", limit, func() {
		if routerosLoginOK(ip, proto.RouterOSCred{CredentialID: 1, Username: "u", Password: "p", APIPort: port}) {
			t.Error("routerosLoginOK = true for an endpoint that never answered")
		}
	})

	// And none of them leaves its socket behind.
	for i := 0; i < 5; i++ {
		select {
		case <-hungUp:
		case <-time.After(limit):
			t.Fatalf("only %d of 5 connections were closed", i)
		}
	}
}

// The whole poll job comes back too, with nothing for the device that didn't answer.
func TestPollRunFinishesWhenARouterOSDeviceIsSilent(t *testing.T) {
	shortRouterOSLimits(t, 200*time.Millisecond, 200*time.Millisecond)
	ip, port, _ := silentListener(t)
	job := proto.PollJob{RouterOS: []proto.RouterOSTarget{{
		DeviceID: 1, IP: ip, APIPort: port, Username: "u", Password: "p", Optical: true, Discover: true,
		Interfaces: []proto.IfaceTarget{{InterfaceID: 1, Name: "ether1"}},
	}}}

	returnsWithin(t, "Run", 5*time.Second, func() {
		res := New().Run(t.Context(), job)
		if len(res.Throughput) != 0 || len(res.Metrics) != 0 || len(res.Optical) != 0 || len(res.Discovery) != 0 {
			t.Errorf("result = %+v, want nothing for a silent device", res)
		}
	})
}

// The error is the deadline itself, not something else that happened to end the wait.
func TestDialRouterOSFailsWithTheDeadline(t *testing.T) {
	ip, port, _ := silentListener(t)

	returnsWithin(t, "dialRouterOS", 3*time.Second, func() {
		c, err := dialRouterOS(ip, port, "u", "p", 200*time.Millisecond)
		if err == nil {
			c.Close()
			t.Error("expected an error from an endpoint that never answers the login")
			return
		}
		if !errors.Is(err, os.ErrDeadlineExceeded) {
			t.Errorf("error = %v, want the deadline", err)
		}
	})
}

// A router that logs us in and then stops answering is cut off by the overall budget.
func TestRouterOSReadIsCutOffByTheBudget(t *testing.T) {
	shortRouterOSLimits(t, 5*time.Second, 300*time.Millisecond)
	ip, port, logins := fakeRouterOSAPI(t, func(string) ([]map[string]string, bool) { return nil, false })
	target := proto.RouterOSTarget{
		DeviceID: 1, IP: ip, APIPort: port, Username: "u", Password: "p",
		Interfaces: []proto.IfaceTarget{{InterfaceID: 1, Name: "ether1"}},
	}

	returnsWithin(t, "pollRouterOS", 4*time.Second, func() {
		if got := New().pollRouterOS(target); got != nil {
			t.Errorf("pollRouterOS = %+v, want nil", got)
		}
	})
	select {
	case <-logins:
	default:
		t.Error("the fake router never saw a login, so this didn't test the budget")
	}
}

// And a router that does answer is read exactly as before.
func TestRouterOSPollStillReadsAHealthyRouter(t *testing.T) {
	ip, port, logins := fakeRouterOSAPI(t, func(cmd string) ([]map[string]string, bool) {
		switch cmd {
		case "/interface/print":
			return []map[string]string{{"name": "ether1", "running": "true"}, {"name": "ether2", "running": "false"}}, true
		case "/interface/monitor-traffic":
			return []map[string]string{{"name": "ether1", "rx-bits-per-second": "1000", "tx-bits-per-second": "2000"}}, true
		}
		return nil, true
	})
	target := proto.RouterOSTarget{
		DeviceID: 1, IP: ip, APIPort: port, Username: "admin", Password: "secret",
		Interfaces: []proto.IfaceTarget{{InterfaceID: 7, Name: "ether1"}, {InterfaceID: 8, Name: "ether2"}},
	}

	flows := New().pollRouterOS(target)
	if len(flows) != 2 {
		t.Fatalf("flows = %+v, want ether1 and the down ether2", flows)
	}
	if f := flows[0]; f.InterfaceID != 7 || f.InBps != 1000 || f.OutBps != 2000 || f.OperUp == nil || !*f.OperUp {
		t.Errorf("ether1 = %+v", f)
	}
	if f := flows[1]; f.InterfaceID != 8 || f.OperUp == nil || *f.OperUp {
		t.Errorf("ether2 = %+v", f)
	}
	if l := <-logins; l["name"] != "admin" || l["password"] != "secret" {
		t.Errorf("login = %v", l)
	}
}
