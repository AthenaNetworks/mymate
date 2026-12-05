# My Mate remote agent

A lightweight **probe** you run inside a management network. It dials an outbound encrypted
WebSocket to the central My Mate app and polls/discovers devices locally - so an out-of-band
(SaaS) install never needs the management network exposed to the internet.

A single **static Go binary** (no runtime dependencies) - the same build runs on a VM, a
container, or a Raspberry Pi.

## Platforms

| OS | Arch | Target |
|----|------|--------|
| Linux  | amd64 | servers / VMs / containers |
| Linux  | arm64 | Raspberry Pi 4/5 (64-bit), ARM servers |
| Linux  | arm (v7) | older 32-bit Raspberry Pi |
| macOS  | arm64 | Apple Silicon |
| macOS  | amd64 | Intel Mac |
| Windows | amd64 | Windows servers / workstations (install as a service) |
| Windows | arm64 | Windows on ARM |

On Windows the agent installs itself as a service - see
[packaging/windows-install.md](packaging/windows-install.md).

## Install

First, on the app, enrol the agent and copy its token:

```sh
php artisan mymate:agent:create "Site A"
```

### Debian / Ubuntu (.deb) - recommended

Download the `.deb` for your architecture (`amd64`, `arm64`, `armhf`) from the release and:

```sh
sudo apt install ./mymate-agent_1.2.0_amd64.deb
```

It asks for the **server URL** and **agent token** during install, writes
`/etc/mymate-agent/agent.env` (root-only), and enables the systemd service. To change the
settings later: `sudo dpkg-reconfigure mymate-agent`. Preseed a non-interactive install with
`debconf-set-selections` (keys `mymate-agent/url` and `mymate-agent/token`).

### Any Linux / macOS (archive)

Download the archive for your platform, unpack it, and:

```sh
sudo ./install.sh --url https://mymate.example.com --token mma_xxxxx
```

That installs the binary to `/usr/local/bin/mymate-agent` and registers a service that
starts at boot and restarts on failure - **systemd** on Linux, **launchd** on macOS.

- Linux logs: `journalctl -u mymate-agent -f`
- macOS logs: `tail -f /var/log/mymate-agent.log`

The URL and token are kept where only root can read them: `/etc/mymate-agent/agent.env` on Linux,
`/Library/LaunchDaemons/com.athenanetworks.mymate-agent.plist` on macOS (both mode 600). Older
macOS installs left that plist readable by every local user. Re-run `install.sh` to tighten it, or
`sudo chmod 600` the file, and if other people have accounts on that Mac, enrol the agent again so
it gets a fresh token.

### MikroTik RouterOS container (or any Docker host)

Each release also ships a small agent-only container image (~7 MB) as a `docker save`
tarball per arch: `mymate-agent-image_<version>_linux_{amd64,arm64,armv7}.tar`. That lets
a site's own RouterOS 7 router run the agent in its container feature, Dude style, with no
extra box. Step by step setup is in [ROUTEROS.md](ROUTEROS.md) (not yet tested on real
RouterOS hardware, feedback welcome). Configure it with the same env vars as below.

## Configuration

Environment variables (see `packaging/agent.env.example`):

| Var | Required | Notes |
|-----|----------|-------|
| `MYMATE_URL` | yes | app URL; `http(s)://` is rewritten to `ws(s)://` + `/agent` |
| `MYMATE_AGENT_TOKEN` | yes | from `mymate:agent:create` |
| `MYMATE_AGENT_NAME` | no | label reported to the server (default: hostname) |
| `MYMATE_AGENT_LOG` | no | `info` (default) or `debug` |
| `MYMATE_AGENT_INSECURE` | no | `1` skips TLS verification (self-signed dev only); also turns [remote upgrades](#remote-upgrades) off |

## Recovery

Two layers: the agent **reconnects in-process** with exponential backoff + jitter if the
link drops, and the **service manager** (systemd `Restart=always` / launchd `KeepAlive`)
restarts the process if it ever exits.

## Remote upgrades

An admin can upgrade an agent from the console (Settings -> Agents -> Upgrade) to the version that
matches the server. It's built so a bad upgrade can't strand an agent:

- The new binary comes from your own server, over the same connection details and token. The agent
  checks its size and SHA-256 and runs `version` on it before trusting it.
- Only over a connection the agent can trust. The download and its checksum arrive the same way, so
  the agent has to be sure it's really talking to your server: `MYMATE_URL` must be `https://` and
  the certificate must check out. With an `http://` URL, or with `MYMATE_AGENT_INSECURE=1`, the agent
  doesn't offer remote upgrades and refuses one if it's asked anyway (it logs why at start, and the
  console shows "upgrade it by hand"). Everything else works as before. The one exception is a
  server on the agent's own loopback address (`http://127.0.0.1:...`), which never crosses a network.
- It's kept in the agent's state folder (`/var/lib/mymate-agent`, `%ProgramData%\mymate-agent\state`,
  or `MYMATE_AGENT_STATE_DIR`). The installed binary is never touched, so your package manager still
  owns it and it's always there to fall back to.
- The installed binary starts the new version and watches it. If the new version doesn't get a
  stable connection to the hub (60 seconds connected) within 3 starts, it's marked bad, the agent
  goes back to the last version that worked, and the console shows "Rolled back" with the reason.
- Installing a newer package later always wins over an older staged upgrade.

Agents in a container don't offer it (`MYMATE_AGENT_NO_SELF_UPGRADE=1` is set in the image): pull a
new image instead. Agents from before this feature, or a systemd unit without `StateDirectory=`,
show "upgrade it by hand" once, and can be upgraded remotely after that. An agent on `http://` or
with `MYMATE_AGENT_INSECURE=1` shows it until it's moved to `https://` with a certificate it can
check.

The server fetches the agent build for its own version from the GitHub release and checks it
against the release's SHA256SUMS. Without internet access, put the binaries in
`storage/app/agent-releases/<version>/<os>_<arch>/` (or set `MYMATE_AGENT_RELEASE_URL` to a mirror).

## Compatibility

Any agent keeps working with a newer My Mate server, and a newer agent with an older server: the
protocol only ever grows, and new features are offered only to agents that say they support them.
If you're changing the protocol, read [COMPATIBILITY.md](COMPATIBILITY.md) first.

## Build from source

```sh
./build.sh host        # this machine -> bin/mymate-agent
VERSION=v1.0.0 ./build.sh   # all platforms -> dist/*.tar.gz (+ SHA256SUMS)

# Debian packages (needs dpkg-deb):
VERSION=1.0.0 ARCH=amd64 packaging/build-deb.sh   # -> dist/mymate-agent_1.0.0_amd64.deb
```

Needs Go 1.25+. CI builds the archives and the `.deb`s on every release tag.

## Discovery

The agent also **discovers** devices on its own network. In the console, add a scan range
(Settings -> discovery) and choose *Scan via agent: <name>*; the agent ping-sweeps that CIDR,
probes responders with the credential pool (SNMP, then RouterOS), and the results land in the
usual review queue - so devices behind the agent are found from the inside, never scanned
across the internet.
