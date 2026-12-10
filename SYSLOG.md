# Syslog

My Mate has its own syslog receiver. Point your routers, switches and servers at the My Mate host
and their messages show up on the **Syslog** page and on each device's **Syslog** tab. Nothing
else needs to be installed: there is no rsyslog or syslog-ng to configure.

**Adding a device doesn't make it send syslog.** Polling is My Mate reaching out to a device; syslog
is the device pushing its own logs, so each device needs its logging pointed at My Mate once (see
[Sending from MikroTik RouterOS](#sending-from-mikrotik-routeros) below). Doing that automatically for
MikroTik devices over the RouterOS API is planned.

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
