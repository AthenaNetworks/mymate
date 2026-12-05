package poll

import (
	"fmt"
	"net"
	"strconv"
	"time"

	"github.com/go-routeros/routeros/v3"
)

// Time limits for talking to a RouterOS API. Variables, not constants, so tests can shorten them.
var (
	// Connecting and logging in must both be done within this. 3s is the connect timeout the
	// agent and the central driver (mymate.routeros.timeout) already used; a discovery scan
	// tries a whole credential pool against every responder, so its login probe gets less.
	routerOSLoginTimeout     = 3 * time.Second
	routerOSScanLoginTimeout = 2 * time.Second
	// Once logged in, everything read over that one connection must be done within this. A
	// healthy router answers a poll's handful of prints in well under a second; this is only the
	// backstop for one that stops answering part way, kept generous so a big, slow, busy router
	// (thousands of interfaces or ARP entries) isn't cut off while it's still working.
	routerOSBudget = 30 * time.Second
)

// dialRouterOS connects and logs in to a device's RouterOS API (port 0 = the default 8728), with
// a real time limit on all of it. Every RouterOS call the agent makes goes through here.
//
// routeros.DialTimeout only limits the TCP connect: the login and every command after it read
// with no deadline at all. An endpoint that accepts the connection and then says nothing (a hung
// API service, or some other host that happens to listen there) blocked the caller for good, and
// since a poll works through its devices one after another, no result was sent for any of them.
//
// So the deadline goes on the socket itself, where the client library can't ignore it: connect
// and login within loginTimeout, then one overall deadline of routerOSBudget for whatever the
// caller reads. It's an absolute deadline, not an idle one, so a peer that trickles bytes can't
// stretch it. Once it passes, Run returns an error like any other failed read, and the callers
// already treat that as "skip this device this time".
func dialRouterOS(ip string, port int, username, password string, loginTimeout time.Duration) (*routeros.Client, error) {
	if port == 0 {
		port = 8728
	}
	deadline := time.Now().Add(loginTimeout)
	conn, err := (&net.Dialer{Deadline: deadline}).Dial("tcp", net.JoinHostPort(ip, strconv.Itoa(port)))
	if err != nil {
		return nil, fmt.Errorf("could not connect to router os: %w", err)
	}
	if err := conn.SetDeadline(deadline); err != nil {
		_ = conn.Close()
		return nil, err
	}
	c, err := routeros.NewClient(conn)
	if err != nil {
		_ = conn.Close()
		return nil, err
	}
	if err := c.Login(username, password); err != nil {
		_ = c.Close()
		return nil, fmt.Errorf("could not login: %w", err)
	}
	if err := conn.SetDeadline(time.Now().Add(routerOSBudget)); err != nil {
		_ = c.Close()
		return nil, err
	}
	return c, nil
}
