# Syslog

My Mate has its own syslog receiver. Point your routers, switches and servers at the My Mate host
and their messages show up on the **Syslog** page and on each device's **Syslog** tab. Nothing
else needs to be installed: there is no rsyslog or syslog-ng to configure.

**Adding a device doesn't make it send syslog.** Polling is My Mate reaching out to a device; syslog
is the device pushing its own logs, so each device needs its logging pointed at My Mate once. For
MikroTik devices My Mate can do that itself ([automatic setup](#automatic-setup-for-mikrotik-devices));
anything else is set up by hand ([RouterOS](#sending-from-mikrotik-routeros), [Linux](#sending-from-linux-rsyslog)).

## How it works

- The `mymate:syslog` daemon listens on **UDP and TCP**. It accepts RFC 3164 (BSD, which is what
  RouterOS, most switches and Linux send) and RFC 5424. Over TCP it accepts newline-framed and
  octet-counted streams.
- Each message is matched to a device by the **sender's IP address**:
  1. A sender you've **assigned** to a device on the Syslog page's Senders tab, otherwise
  2. the device whose **management IP** it is.
- Messages from senders that don't match a device are still kept and marked **unmatched**. You can
  see them on the Senders tab and assign them to a device. Set
  `MYMATE_SYSLOG_STORE_UNMATCHED=false` to drop them instead.
- Messages are kept for **30 days** by default. Change it under Settings → Engine → *Syslog
  retention (days)*. Old days are dropped whole, so pruning is cheap.

## The port

Devices send to UDP 514 by default. The daemon itself listens on **5514**, so it never needs root.
How 514 reaches it depends on how you installed My Mate:

| Install | What to do |
|---|---|
| Docker (`docker-compose.yml`) | Nothing: the compose file publishes host 514 (UDP and TCP) to the container's 5514. Change the host port with `MYMATE_SYSLOG_PUBLISH_PORT`. |
| .deb package / LXC appliance | Nothing: the `mymate-syslog` systemd unit binds 514 directly (it gets `CAP_NET_BIND_SERVICE` and still runs as `mymate`). |
| Manual (supervisor) | Either point devices at 5514, or redirect 514 to it (below). |

Redirect 514 to 5514 with nftables (manual installs):

```sh
nft add table ip mymate
nft 'add chain ip mymate prerouting { type nat hook prerouting priority dstnat; }'
nft add rule ip mymate prerouting udp dport 514 redirect to :5514
nft add rule ip mymate prerouting tcp dport 514 redirect to :5514
```

Remember to allow UDP/TCP 514 (or 5514) through any firewall in front of the host.

### Settings (`.env`)

| Variable | Default | What |
|---|---|---|
| `MYMATE_SYSLOG_HOST` | `0.0.0.0` | Address to listen on (`::` for IPv4 and IPv6) |
| `MYMATE_SYSLOG_PORT` | `5514` | UDP and TCP port |
| `MYMATE_SYSLOG_TCP` | `true` | Also listen on TCP |
| `MYMATE_SYSLOG_STORE_UNMATCHED` | `true` | Keep messages from senders that aren't a device |
| `MYMATE_SYSLOG_MAX_RATE` | `2000` | Messages per second to accept; the excess is dropped and counted |

The daemon reads these at start, so restart it after changing one.

## Automatic setup for MikroTik devices

My Mate can point a MikroTik's logging at itself over the RouterOS API:

1. On the Syslog page's **Setup** tab, enter the **address devices send to**: an IP of this
   server that the routers can reach (its LAN, VPN or public address). My Mate can't work out
   which one that is. Leave the port at 514 unless you've changed it.
2. Then either:
   - press **Enable syslog** on a device's **Syslog** tab,
   - select devices on the **Devices** page and press **Enable syslog**, or
   - tick **Set up syslog on new RouterOS devices** so every RouterOS device is set up as it's
     added (by hand or approved from discovery).

It adds one logging action named `mymate` and logging rules for the info, warning, error and
critical topics. Running it again updates that action instead of adding another, and **Disable**
removes only those, never your own logging. `src-address` is set to the device's management IP
when that IP is on the router; behind NAT it's left out, and you assign the sender to the device on
the Senders tab instead.

It needs:
- a **RouterOS API login** on the device (its poll credential, or its separate RouterOS
  credential) in a group with the **write** policy,
- the **API port** (8728, or 8729 for API-SSL) reachable from the My Mate server,
- the device polled by the server itself: devices behind a **remote agent** are skipped.

The device's Syslog tab shows the result: what was set, or why it couldn't be (API unreachable,
read-only login, and so on), and when its last message arrived. Anything that can't be set up
automatically uses the commands below.

## Alerting on syslog messages

A syslog rule is an ordinary alert policy (Alerts → Policies → Add) with the condition **Syslog
message matches**, so it is scoped, delivered, silenced by maintenance windows and shown in the
alert history like any other alert.

- **Pattern.** *Contains text* (case-insensitive) or a *regular expression* (PCRE, written
  without delimiters, case-insensitive), e.g. `login failure`, `(ospf|bgp).*(down|lost)`,
  `duplicate (ip|mac)`. **Test pattern** runs it over the latest 5000 stored messages and shows
  what it would have caught.
- **Severity.** The rule only looks at messages at this severity *or worse* (e.g. *warning*
  matches warning, error, critical, alert and emergency).
- **Program** (optional). Only messages whose program contains this, e.g. `account` for
  RouterOS login messages (topics `system,error,account`).
- **Matches before alerting.** E.g. 5 to catch a password-guessing run but not one mistyped
  password. Default 1.
- **Quiet period** (default 10 min). Matches from the same device less than this far apart count
  as one burst, which sends **one** alert, however many lines arrive. The alert resolves once the
  device has been quiet for this long. Recovery notifications are off for syslog rules unless you
  turn them on.

A rule scoped to devices (types, maps, chosen devices) only sees messages matched to those
devices. Messages from unmatched senders only reach rules that apply to all devices; they alert
per sender IP. Matching happens in the receiver as each batch is stored, so a rule takes effect
within about 10 seconds of saving, and a slow regular expression fails to match rather than
holding up the receiver.

## Sending from MikroTik RouterOS

The Syslog page's **Setup** panel shows this with your server's address filled in. Set
`src-address` to the router's management IP, so the messages match the device in My Mate even when
they leave by another interface:

```routeros
/system logging action
add name=mymate target=remote remote=192.0.2.10 remote-port=514 src-address=192.0.2.1 bsd-syslog=yes syslog-facility=daemon
/system logging
add action=mymate topics=info
add action=mymate topics=warning
add action=mymate topics=error
add action=mymate topics=critical
```

On RouterOS 7.18 and later, `bsd-syslog=yes` is replaced by `remote-log-format=syslog`.

## Sending from Linux (rsyslog)

```sh
echo '*.* @192.0.2.10:514' > /etc/rsyslog.d/90-mymate.conf   # @@ for TCP
systemctl restart rsyslog
```

## Troubleshooting

- **The Setup panel says the receiver isn't running.** Check the process: `supervisorctl status
  mymate:mymate-syslog`, `systemctl status mymate-syslog`, or `docker logs` for the container.
  Another syslog server already holding the port shows up there as "address in use".
- **Messages arrive but show as unmatched.** The sender's IP isn't a device's management IP.
  That usually means NAT, or a router sending from another interface. Assign it on the Senders
  tab, or set `src-address` on the device.
- **Nothing arrives at all.** Run `tcpdump -ni any udp port 514 or udp port 5514` on the My Mate
  host to see whether packets get there.
