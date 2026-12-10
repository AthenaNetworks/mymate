# My Mate

A modern, web based replacement for MikroTik's The Dude. It pings every device for
up/down, polls interface throughput, lets you link devices interface to interface, and
draws a live map where the links change colour from green through to red as they get busy.

The Dude only has a Windows client and it hasn't moved in years. My Mate keeps the good
parts (the interactive map, fast up/down, live link colouring) and delivers them as a clean
web app you can run anywhere.

**Free and open source, MIT licensed.** No device limits, no license keys, nothing to unlock.

**Join the community:** come and say hi in the [My Mate Facebook group](https://www.facebook.com/groups/1469496181701680)
to ask questions, share your maps and setups, and hear about new releases first.

## What it does

- Up/down monitoring with a batched fping sweep every few seconds, pushed live to the map.
- Interactive topology map. Devices are draggable nodes and the layout sticks.
- Per interface throughput over SNMP (64 bit counters) or the RouterOS API, picked per device.
- Link colouring: draw a link, bind each end to an interface, and the edge colours by
  utilisation in real time (grey when down).
- Real time updates over WebSockets, no client side polling.
- Scales from a handful of devices to thousands: sharded dispatch, batched polling, bulk
  writes, per device failure isolation.
- Subnet auto discovery with a review queue, so nothing gets added without you approving it.
- Recent history charts per link, kept in time partitioned tables.
- Device health at a glance: CPU, memory and temperature per device (SNMP or the RouterOS
  API), shown right on the map tiles and charted in the inspector.
- Ordered firmware upgrades: pick the devices and it works out the safe order (furthest out
  first) and waits for each one to come back online before it touches the next, so a reboot
  never cuts the path to gear that's still pending.
- Config backups over SSH, driven by the bundled Rusted engine which sets itself up on
  install. Back up on a schedule you choose, then browse every stored version and diff them
  from the Backups page. For MikroTik (which won't hand its config over the API) it can
  install an SSH key over the API so key based backups just work.
- A MikroTik CMR controller built in: point devices in controller-managed mode at My Mate, they
  pair and wait in Discovery for you to add them. See [deploy/cmr/README.md](deploy/cmr/README.md).
- A heads up in Settings when a newer release is out.
- Login with an in app operator list and a read only viewer tier.
- Alerting (email, Slack, Teams, Messenger), outage history, multiple maps, and a
  wallboard/dashboard mode for the NOC screen - which you can also share as a read-only,
  no-login link for a status screen.
- A full REST API behind personal API keys, so you can script anything the UI does. A key
  carries your own access, so a read-only login only mints read-only keys. Browse it in the
  [interactive API reference](https://mymate.network/api-docs) on the demo.

## Install

Pick whichever fits how you run things. All three give you the same app. Grab the packages
and templates from [Releases](../../releases). For CPU/RAM/disk guidance and how history
retention affects disk, see [REQUIREMENTS.md](REQUIREMENTS.md).

### Debian / Ubuntu package

The easy path. One package pulls in PostgreSQL, Redis, nginx and php-fpm, provisions the
database, sets up the background services, and leaves you a working install. Debian 13 or
Ubuntu 22.04 and newer.

```sh
sudo apt install ./mymate_<version>_amd64.deb
sudo -u mymate php /opt/mymate/artisan mymate:user:create --admin
```

It comes up on HTTPS straight away with a self signed certificate, so your browser will warn
once (that's expected, click through). When you're ready for a real certificate, run
`sudo mymate-ssl setup` and it will walk you through it.

### Proxmox LXC

Import the LXC template and start the container. It gives itself a fresh identity and
configures everything on first boot, then serves the console. Nothing else to do.

### Docker Compose

The image is on Docker Hub as `athenanetworks/mymate`. The compose file in this repo brings
up the app together with Postgres and Redis:

```sh
docker compose up -d
docker compose exec -u mymate app php artisan mymate:user:create --admin
# open https://localhost:9443   (self-signed cert, so the browser warns once)
```

It serves HTTPS on port 9443 by default with a self-signed certificate, on all interfaces.
Change the port with `MYMATE_HTTPS_PORT`. If you'd rather terminate TLS at a reverse proxy or
a Cloudflare Tunnel, uncomment the HTTP port in `docker-compose.yml` and expose that instead
(the app reads `X-Forwarded-Proto`). Point `APP_URL` at the address you actually browse to
before you rely on it. `APP_KEY` and `REVERB_APP_SECRET` are generated on first start and kept in
the `mymate-state` volume (or set your own). Don't lose that volume: `APP_KEY` encrypts the
stored device credentials.

## Upgrading

Your data, `.env` and configuration are preserved across upgrades. Every method runs the
database migrations and restarts the background services for you - there are no manual steps.

### Debian / Ubuntu package

Install the newer `.deb` over the existing install. It briefly holds the console in
maintenance mode while it clears stale caches, migrates and restarts every service:

```sh
sudo apt install ./mymate_<new-version>_amd64.deb
```

### Proxmox LXC

An LXC runs the Debian package inside the container, so you upgrade it exactly like the
package - copy the new `.deb` into the container and install it. Don't import a fresh
template; that would be a new, empty instance.

```sh
# from the Proxmox host (replace <vmid>)
pct push <vmid> mymate_<new-version>_amd64.deb /tmp/mymate.deb
pct exec <vmid> -- apt install -y /tmp/mymate.deb
```

Or `pct enter <vmid>` and run the package step inside the container.

### Docker Compose

Pull the new image and recreate the container. The entrypoint waits for the database, runs
migrations, clears stale caches, then starts the services:

```sh
docker compose pull
docker compose up -d
```

Pin the image tag you want in `docker-compose.yml` (or track `:latest`) before pulling. The
compose file keeps everything that has to survive a recreate in named volumes (the generated
`APP_KEY`, uploads, config backups and the TLS certificate), so keep those. If you set up an
older compose file without them, copy the new `volumes:` sections across before you upgrade.

## First login

There is no public sign up. The first account you create is always an admin:

```sh
mymate:user:create --admin
```

After that, admins manage accounts inside the app under Settings. Admins can change anything,
everyone else is read only.

People can also sign in with their company account through single sign-on (Microsoft Entra ID, or
any OpenID Connect provider), with their role set at the provider. See [SSO.md](SSO.md).

## Resetting a password

An admin can reset anyone's password under Settings > Operators. If you're locked out yourself (the
only admin, say), reset it from the server with `mymate:user:password`. It asks for the new password
twice, so it never ends up in your shell history. The same rules apply as in the app: at least 10
characters, upper and lower case letters, and a number. It also signs out any "remember me"
logins made with the old password.

Run it as the `mymate` user, the same as the services, however you installed:

| Install | Command |
|---|---|
| Debian / Ubuntu package | `sudo -u mymate php /opt/mymate/artisan mymate:user:password you@example.com` |
| Proxmox LXC | `pct enter <vmid>` on the Proxmox host, then the package command above |
| Docker Compose | `docker compose exec -u mymate app php artisan mymate:user:password you@example.com` |
| Plain `docker run` | `docker exec -it -u mymate <container> php artisan mymate:user:password you@example.com` |
| From source | `sudo -u mymate php artisan mymate:user:password you@example.com`, in the checkout |

If you can sign in with your password but have lost your passkey and recovery codes, clear them the
same way with `mymate:user:reset-passkeys you@example.com` in place of `mymate:user:password`.

## Alert sounds

My Mate can play a sound in the browser when a device goes down or comes back, or when an
alert fires or resolves. Sound is off until you turn it on with the speaker button in the top
bar, which also mutes it for 15 minutes, an hour or four hours. Everything else is under
**Settings > Sounds**:

- **What plays a sound:** any device going down or coming back (the default), or alerts from
  your alert policies, of the types you tick (by default only "Device down / recovered").
- **Sounds and volume:** a sound for each direction, picked from the same list (or no sound),
  and a volume slider.
- **Read alerts out loud**, with its own volume.
- **Desktop notifications**, off by default. These pop up even when the tab is in the background.
  They need My Mate on **HTTPS** (see below), because browsers only allow notifications on a
  secure site. On an iPad they also need My Mate added to the Home Screen.

The sound plays as soon as a device goes down or comes back. If more go the same way in the
next 3 seconds, they don't sound again: they're counted into the spoken line, read at the end of
those 3 seconds, and into the desktop notification, which appears at once and is updated with
the count. A down and an up close together never play over each other.

These settings are saved per browser, so muting one desk doesn't mute anyone else's. Browsers
won't play sound until you've clicked or tapped the page once; until then the speaker button
shows an amber dot. With several My Mate tabs open, only one of them plays. Sounds keep playing
in wallboard mode. A shared wallboard link starts silent; its speaker button can turn sound on
for that screen.

## HTTPS

The packaged and LXC installs are HTTPS on day one with a self signed certificate. To move to
something trusted, `sudo mymate-ssl setup` covers a Cloudflare Tunnel (no open ports), your
own reverse proxy, Let's Encrypt, or a certificate you already have. It sorts out the console
and both WebSocket endpoints in one go. See [deploy/ssl/README.md](deploy/ssl/README.md).

## Remote agents

If the network you want to watch is out of band, you don't have to expose it. Run a small
[agent](agent/README.md) inside it (a single Go binary that runs on a VM, a container or a
Raspberry Pi). It dials an outbound WebSocket back to the app and polls and discovers devices
locally. Enrol one with `php artisan mymate:agent:create "<name>"` and assign devices or scan
ranges to it in the console. There's also a tiny agent-only container image, so a MikroTik
running RouterOS 7 can host the agent itself, see [agent/ROUTEROS.md](agent/ROUTEROS.md).

## Documentation

| Doc | What |
|---|---|
| [API reference](https://mymate.network/api-docs) | Interactive REST API docs (OpenAPI 3.1, rendered with Scalar) - live on the demo |
| [BUILD.md](BUILD.md) | Running from source and building the packages/image yourself |
| [SYSLOG.md](SYSLOG.md) | Receiving syslog: ports, sending from RouterOS and Linux, troubleshooting |
| [SSO.md](SSO.md) | Single sign-on with Microsoft Entra ID or another OpenID Connect provider |
| [deploy/ssl/README.md](deploy/ssl/README.md) | HTTPS: Cloudflare Tunnel, reverse proxy, Let's Encrypt, own cert |
| [deploy/rusted/README.md](deploy/rusted/README.md) | Config backups: the Rusted engine, how it's provisioned, and credentials |
| [deploy/cmr/README.md](deploy/cmr/README.md) | The MikroTik CMR controller: setup, the port to open, pairing devices |
| [agent/README.md](agent/README.md) | The remote agent: deploy, configure, discover |
| [agent/ROUTEROS.md](agent/ROUTEROS.md) | Running the agent in a MikroTik RouterOS 7 container |
| [deploy/demo/README.md](deploy/demo/README.md) | The public sales demo: synthetic topology, simulator, deploy/troubleshooting |

## Community

The [My Mate Facebook group](https://www.facebook.com/groups/1469496181701680) is the place to get
help, swap tips with other operators, show off your maps and suggest what comes next. If My Mate is
useful to you, join up and share it with anyone still running The Dude. Bugs and feature requests
are best raised as [GitHub issues](../../issues) so they don't get lost.

## Contributing

Issues and pull requests are welcome. Run `php artisan test` and `npx tsc --noEmit` before
opening a PR. CI runs both plus a package build on every push. If you want to hack on it, start
with [BUILD.md](BUILD.md).

## Contributors

- [@JoshFinlayAU](https://github.com/JoshFinlayAU) - Josh
- [@genuwin14](https://github.com/genuwin14) - Kristian
- [@kram994](https://github.com/kram994) - Mark

## License

[MIT](LICENSE), Athena Networks. Free to use, modify and distribute.
