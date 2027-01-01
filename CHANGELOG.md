# Changelog

All notable changes to My Mate are recorded here. The format is based on
[Keep a Changelog](https://keepachangelog.com/), and the project follows
[semantic versioning](https://semver.org/).

**Maintaining this file** (see [BUILD.md](BUILD.md#cutting-a-release)): keep an
`Unreleased` section at the top and add entries there as you go, grouped under
Added / Changed / Fixed / Removed / Security. When you cut a release, rename `Unreleased` to
the new `vX.Y.Z` with the date, bump the root `VERSION` file to match, then tag.
Write it for a human deciding whether to upgrade - one line per change, not a dump
of commit subjects.

## [Unreleased]

### Added
- **Availability and Outages can look at one site, map or device.** A picker beside each page's name
  chooses what it shows: Everything, or a site, map or device found by name or address (recent ones
  are kept per browser). A device brings everything below it, in Smokeshow's topology order, or can be
  viewed on its own. The rest
  of the page works as before on just those devices, and links take the same place to the
  other page, Smokeshow, Topologies or the site's own page, which links back. It's in the address (`/outages?view=site:12`, `map:4`, `device:34`, with `&only=1` for a
  device alone), so it can be bookmarked or sent.
- The Availability page lists **Sites** as well as maps: each site's uptime, downtime and outages,
  worst first, with the devices at no site last. **Group by kind** puts them under their kind of
  site by name, each kind saying how many of its sites had downtime.
- New API endpoints: `availability/report`, `places`, `places/search` and `places/show`;
  `GET /api/availability` takes `list=sites`, and every outages endpoint takes `view` and `only`.
- Topologies (new menu entry, and a button on each site's page): checks recorded parents and links
  against what the network itself reports, from the MAC tables and LLDP neighbours My Mate already
  collects. Pick a site, a map, or everything below a device to see it as a tree, a diagram or a list of
  problems, with what's recorded beside what was found: verified, wrong, incomplete (a port, link
  or parent missing) or can't be verified, each with the evidence behind it. The recorded parent and the
  recorded link have a column each. A link doesn't stand in for a parent: a device with the right link
  and no parent is incomplete ("No parent"). Something is only called
  wrong once two reads in a row agree, and never because a device is down or behind a switch My Mate
  can't read. Checking changes nothing. New command `mymate:topology:check`, run
  every 10 minutes by the scheduler, and a new migration: `topology_reads`.
  The diagram works like the maps (wheel, drag, double-click and pinch, a minimap, the same keys, `/`
  to find a device) and shows each device's management IP. Pointing at a device or a line shows a card
  with the details, readable at any zoom. Right-click a device to open it or its map in a new tab,
  reach it with Winbox, SSH, HTTP, HTTPS or Trace, or show only it and what's behind it, with a trail
  back to where you were. The tree and the problems list have the same menu, from a right-click or a
  button on the row, and can show a device on the diagram. A map's address can now name a device to
  select: `/maps/{id}?device={id}`.
  A device with a link that matches and another to the same switch without a port, as an import can
  leave behind, is still verified but tagged "Extra link", with a button to a map to delete it.
  The lists of sites and maps count them in a column of their own, which can be sorted.
  A trunk and its member ports count as one place: a link belongs on the trunk, and one recorded on a
  member port is incomplete. A device on an MLAG pair is on both switches: either can be its parent,
  and it should have a link to each. The pair is read from RouterOS, or worked out from LLDP and MAC
  tables where there's no login (which never makes anything wrong). Trunks show how many of their ports are up,
  and an MLAG leg that's down is tagged. Where My Mate can't see all of a trunk's members it says so instead of
  calling a port wrong.
- Topologies: accept what the check found. Tick devices under Problems (the ones with strong evidence, LLDP
  or the only MAC on a port, are ticked for you), review every link and parent that would change, and save them
  together, or accept one device from the panel beside it. Accepting a link also fills in a blank parent,
  so the two always agree. A corrected link keeps its place and look on
  maps. Virtual machines found on one port get their host or cluster in one go, and extra links without a
  port are removed. The review says whose down alerts the new parents hold back. A device that changed
  while you were looking is skipped, not guessed at. Everything accepted is listed under a new Changes
  tab and can be undone, per device or all together, until something else changes the same link or parent.
  Admins only. New migration: `topology_changes`.
- Topologies: every device named under Problems, in the side panel, the review and Changes comes with its
  management IP, to match it up with other platforms, and the tree shows each device's own. Device names and
  "Open device" are links: click one for the device's page, or Ctrl+click or middle-click for a new tab.
  Clicking the rest of a row opens the side panel. Coming Back finds the page as it was left, ticks included.
- Topologies: Problems sorts by any column, and can show only some kinds of evidence, such as LLDP. The review
  then takes only the ticked devices that are shown; the others stay ticked.
- Topologies: a virtual machine's recorded parent is taken as what it runs on unless it's a router, switch,
  access point or Internet node, so a cluster's address or a host of unknown type no longer leaves it asking
  for a host. A router or switch counts too when it has the device on a container port (`veth...`). Virtual
  machines that run router software are recognized without being polled, and a device that shares its MAC with
  another, as a cluster's address does, says so. The machine that answers for a cluster's address is still
  placed, once other virtual machines are recorded on the cluster.
- Topologies: a search beside the tabs, for the tree, the problems and the changes. Find a device by name, IP
  or MAC, or everything on a switch or port, with the matches marked. Under Changes it looks through all of
  them, old and new values and who made them. Press `/` to go to it and Esc to clear it. The diagram keeps its own.
- Topologies: settle by hand what the check can't. Confirm a record the network can't show, one device or many
  at once, or say where a device is, which sets its parent (and a link, if you want one) and can be undone
  under Changes. Mark a wrong or incomplete record as intended when it's meant to differ, or dismiss a device
  for now, with a note if you like. They move to a new Settled list under Problems, with who did it and a
  Reopen button, and are counted apart. One comes back when the network shows it somewhere else (two reads in
  a row) or its record changes. Devices that are down or paused are folded away under "Can't verify", and
  no longer add to the number on the Problems tab. Admins only. New migration: `topology_marks`.
- Topologies: the diagram's cards and the side panel show a device's own MAC.
- Topologies: a port with more than one MAC says whose the others are. The diagram's cards name the first
  five, and the side panel lists them all, with names, IPs and MACs, split into devices in My Mate and the
  rest. Copy one MAC, or the whole list ready to paste into a spreadsheet.
- Paused devices now look paused. A device whose polling is turned off isn't pinged, so the
  up or down it shows is only the last one seen; until now everywhere but the Devices list drew
  it as if it were live, so a router paused while down stayed red for good. It now gets a
  struck-through grey dot wherever a status dot appears, and on maps a dimmed card with no red
  ring, reading "PAUSED · since 4 Nov · last seen down" in place of its load bar. Hovering the
  dot says when it was paused and what it last showed; the device panel and page say Paused.
  My Mate starts recording when a device is paused with this release, so devices paused earlier
  show no date.
- The Sites pages show paused devices as paused: a site's device list says Paused with the
  struck-through dot, and a paused device no longer counts towards a site's down count (on the
  Sites list, a site's page and the suggested sites). The Sites list shows "+1 paused" beside it.
- Settings > Geo map has a Paused devices section: show paused devices on the Geo map (off, as
  before) and on shared wallboards (on, as before, now drawn as paused).
- Sites page (new menu entry): list, create, edit and delete sites, and put devices at them,
  which until now only a CSV import could do. Each site has its own page with its details, what
  it's used for (the geo map, discovery ranges) and its devices, and devices can be added by search,
  everything behind a device, or an address range. Devices added or taken off by hand are never
  moved by a later CSV import, nearest-site pass or suggestion. Admins can tick several sites in
  the list and change their kind at once.
- The Sites list can be sorted by any of its columns: click a heading, and again to reverse it.
  Devices and Down start with the most.
- A site's device list can be searched by name or address and sorted by any of its columns, and
  admins can tick several devices there to move them to another site, make a new site from them, or
  take them off the site.
- Discovery ranges can put devices at a site: choose a site on a scan range (beside its map) and
  devices added from that range's results are put there. The most specific range with a site
  wins, so a tower's /24 inside a region's /16 goes to the tower. The Add dialog can pick another
  site, or none. A range's editor also counts the devices already in it that are at no site and
  puts them there in one click; devices at another site, or taken off one by hand, stay put. The
  Sites list and each site's page show the ranges that feed it. A later CSV import can still move
  a device placed this way. New migration: `subnets.site_id`.
- Devices without a site: a new tab on the Sites page lists every device at no site, with the
  router it's behind (or else the address range it's in) and the maps it's on, sortable by any column.
  Tick devices, or a whole group at once, and put them at a site or make a new site from them. A
  device whose group is mostly at a site already can be moved there in one click. Devices taken
  off a site by hand are hidden unless you ask for them.
- Suggested sites: the Sites page offers groupings My Mate finds on its own (the devices
  behind each router, then the address range they share) as sites to create, named from the
  router. Several can be merged into one site, and devices that lean towards an existing site are
  offered to it. Nothing changes until you create them.
- Site kinds are now defined in Settings > Sites: add, rename, reorder and remove them (Other, and
  any kind a site still is, can't be removed). They start as Tower, Cabinet, POP, Office, Data
  center and Other; existing sites keep their kind. The CSV import accepts a kind's name or key.
- **Polling load** in Settings > Engine (read-only): the poll and discovery workers running against
  their limit, jobs waiting and the estimated wait; the shards and how many devices each holds;
  and, for interface and device-metric polls, recent batch times against the poll interval and how
  many batches were skipped in the last hour because their shard was still busy. It recommends
  values for `MYMATE_POLL_SHARDS`, `MYMATE_POLL_PROCESSES` and `MYMATE_DISCOVER_PROCESSES` when they
  need raising, worked out from the last 15 minutes' polling and the database connections free.
- `MYMATE_POLL_PROCESSES` and `MYMATE_DISCOVER_PROCESSES` set how many Horizon workers polling and
  discovery may use (20 and 4 in production). The poll worker limit was fixed at 20 before.
- Smokeshow shows a paused device as paused: its graph says when it was paused and hatches
  the time since (nothing was pinged), "worst first" and the other rankings put it last, and the
  live "now" figure reads paused rather than no reply.
- Smokeshow has a menu, so there's something to open without setting up a filter: your custom views,
  quick views (worst right now, internet connections, all routers), every map under its parent, and
  every site by kind, with a search that also finds devices. Sites and maps list their devices in
  topology order, each under the one it connects through (from the topology check, else the recorded
  parent or link), so you can see where trouble starts; devices nothing places come last. Four or more
  alike devices fold into one graph with their typical latency and the worst loss any of them had,
  and the arrow beside a device shows only it and what's behind it. Graphs are now thin strips by
  default, so a whole site nearly fits on a screen: click a name for its full graph, and point at any
  strip to read every device at that moment. Full graphs and Compact are still there. The map's
  Smokeshow button opens that map here. Ctrl+click (or middle-click) a device or anything in the
  menu to open it in a new tab. Worst right now is five lists of up to 30 devices: infrastructure
  (internet, routers, switches and access points), internet and routers, switches and access points,
  everything else, and all devices. Smokeshow opens on the one you looked at last.
- Smokeshow, a new page between Graphs and Tools with Smokeping-style latency graphs. Pick devices
  by type, map or name (the same filter alert policies use) and each gets a graph of its median
  latency, coloured by packet loss, over smoke showing how far the readings spread; a moment of
  loss also gets a faint column and a block on the zero line in its colour, so it's easy to spot
  (Loss columns turns the columns off). Sort worst
  first or by latency, jitter or name; look back 6 hours to 90 days; drag across one graph to
  zoom them all. It's drawn from the ping history My Mate already keeps. Smokeshows are saved in
  each browser, and a copied link opens the same graphs for someone else. Smokeshow in
  the map's toolbar (or L, or the map's right-click menu) opens the graphs for that map's devices.
- The dashboard's Edit selection now picks devices the way alert policies do: by device type,
  by map (optionally with its sub-maps) and by name, with an Except section to leave some out.
  New devices that match appear on their own, and a selection is no longer limited to 500
  devices. It opens as a dialog (a sheet along the bottom on a phone), and the header says what
  the grid is narrowed to. A saved pick of devices carries over; the selection is still kept in
  each browser. The device list API (`GET /api/devices`) accepts the same `scope`, as JSON.
- Trunks (LACP groups, bonds) and their member ports. Discovery now learns which ports belong to
  which trunk, and a device's Ports tab lists them under it, with how many are up. A trunk that has
  lost a member shows as degraded, with its speed against what it should be, instead of plain "up".
  Read over SNMP from ifStackTable or the LAG MIB. A MikroTik only names its trunk members over SNMP
  while they're up, so add a RouterOS login (a user group with the `api` policy) to see all of them;
  without one the trunk says "maybe more". Devices polled by a remote agent don't show trunks yet.
  Trunks that are down and have never been seen up (empty slots a UniFi switch always lists, bonds set
  up ahead of time) are folded into one "not in use" row; one moves to the list the first time it comes
  up, and stays there. An "Expand all" / "Collapse all" button opens or closes every trunk at once.
  With a RouterOS login, a trunk's MLAG id and the port to the pair's other switch are read too.
  Three new migrations, on `interfaces`.
- The device form's "RouterOS API credential (for OSPF)" is now "(alongside SNMP)" and says what it's
  used for: OSPF, trunk members, the looking glass and syslog setup.
- A Neighbors tab on the device page lists every LLDP / CDP / MNDP neighbour the device reports,
  including phones, printers and other things that aren't My Mate devices, with our port, their
  name, address and port, the My Mate device at the far end and whether that cable is already a
  link or a suggestion. Neighbours keep a first and last seen time, and "Include neighbors no longer
  seen" shows ones that have gone or moved port, for `MYMATE_NEIGHBOR_HISTORY_DAYS` (30 by default).
  The tab also lists the MACs each port has learned, with an IP and device where one is known, and
  the device's ARP cache. It shows when the tables were last read and, when part of a read fails
  (eg a RouterOS user without permission for the bridge host table), which part and why. Restricted
  operators don't get the tab.
- `php artisan mymate:neighbors:report` lists every device whose neighbours are read (SNMP or the
  RouterOS API, by this server or an agent) with its ping and polling state, when it was last read
  cleanly, its neighbour, MAC table and ARP counts, any error, and a state (`ok`, `stale`,
  `failing`, `down`, `never`), then a summary with the errors grouped. `--state` and `--method`
  filter it, `--json` prints JSON, and `--fail-on=failing` exits 1 for monitoring. `--device`
  shows one device in full; add `--read-now` to read it on the spot and see each table's result,
  and `--save` to record that read as the loop would.
- Availability and Outages treat paused devices as paused. A device paused while it was down
  used to stay "down now" for good, its open outage growing every day. Now its strip is measured
  up to the pause and hatched after it, its uptime reads "until paused", it isn't counted as
  down now (the Down now tiles say how many are paused instead), its outage stops counting at
  the pause, and it gets the struck-through paused dot.
- The availability bar on a device's Events tab shows a paused device as paused: green only up
  to the pause and hatched after it, "up until paused", and "Paused since 4 Nov" in place of
  "Down now"; an outage running when it was paused stops there.
- **Outages page, next steps.** Summary tiles above the chart: outages (and how many devices),
  devices down now, time to recover (median and p90), downtime (with reboots, flagging those never
  seen down) and the device with the most outages; click one to jump to the matching list. The
  list now has three views: **Outages** (every column sorts, 100 at a time with Load more; the
  old 500-row cap is gone), **By device** (one row per device with its uptime strip, outages,
  downtime, longest, last down and uptime, all sortable) and **Incidents** (a device's outage with
  the devices under it that went down while it was down, folded together; a device flapping
  through many lone outages becomes one row). A search box narrows the list views by device name,
  alias, management address or cause. **CSV** downloads every outage that matches, in the order
  shown. Clicking a row opens a device panel (a sheet on a phone): the device's uptime, outages
  and strip over the range, its parent, its outages and reboots, and links to the map, its Events
  tab and its page. Devices with 5 or more outages in the range are marked as flapping; the
  threshold is in the settings gear (3, 5, 10 or 20). The list view is remembered and in the URL.
  New API endpoints: `outages/summary`, `outages/devices`, `outages/incidents` and
  `outages/export`; `GET /api/outages` takes `per_page`, `offset`, `sort`, `dir` and `q`, returning
  `meta.total` when paged (without `per_page` it behaves as before).
- An **Availability** page (`/availability`, in the menu above Outages): every map's uptime at a
  glance. One lane per map shows the share of its devices down at once over the range (red down,
  amber parent down), with the map's uptime, downtime, outage count and a dot for devices down now;
  hover a stretch for who was down. Reboots are dots along the top of each lane, one for each
  stretch in which any of the map's devices rebooted (as on the map report: only devices polled
  over SNMP report them); hover one for how many, what they likely were and who. A Reboots switch
  hides them, remembered per browser. Summary boxes show the network's uptime, maps with downtime,
  outages (with the reboot count) and devices down now. Sub-maps are either rolled up into the maps above them (open a map
  to see its sub-maps, then its own devices as the map report's strips) or listed as lanes of their
  own. A device filter decides which devices count: device-type chips (all on; click to leave one
  out, "only" to keep just one) and More filters, the alert include / except editor for maps and
  single devices. Ranges 12h to 90d; sort by worst first, most outages, name or map order; hide maps
  at 100%. The range, sub-maps view and filter are in the URL and kept per browser. On a phone the
  lanes are cards and the options move into a Filters sheet. It shows Outages data, so restricted
  operators need the Outages grant, and see only their own maps and devices.
- An availability report for every device on a map: **Availability** in the map's toolbar (or
  A, or the map's right-click menu) opens `/maps/{id}-{name}/availability`. Each device gets a
  strip on one shared time axis (up, down, parent down, maintenance), with its uptime, downtime
  and outage count; hover a down stretch for the outage, click to open that device's Events tab
  at the same range. Summary boxes show the map's uptime (the average of its devices, and the
  share of time when every device was up), devices with downtime, outages and devices down now.
  Ranges 12h to 90d; include sub-maps (off by default); filter by type; hide devices at 100%;
  sort by worst uptime, most outages, name, management address (numerically), type, or by
  sub-map. "Parent down" is worked out from the device's parent chain; maintenance windows are
  left out of the uptime; devices that aren't monitored are greyed out. On a phone the devices
  are cards, a tap opens their outages, and the filters move into a sheet. It shows Outages data,
  so restricted operators need the Outages grant as well as the map. Reboots show as dots on
  each strip, with a hint on hover (during maintenance, during or just after an outage so likely
  power, or no outage recorded); when the poller missed a reboot, a hollow "last boot" dot is
  worked out from the device's uptime. A "Most reboots" sort puts the busiest rebooters first.
- The device page's Events tab has an availability strip: one bar across the chosen range, green
  while the device was up and red while it was down, with markers above it for alerts firing,
  config changes, upgrades and reboots, and the uptime for the range ("98.62% up, 2 outages, 2h
  19m down"). Hover a marker or an outage for its details (tap on a phone). Ranges are 12h, 24h,
  7d (the default), 30d and 90d, and the event list below now covers the same range. Uptime counts
  from when the device was added if that's inside the range. On phones the uptime sits under the
  legend instead of beside the bar. Icons in the event list now wear their marker's colour
  (alerts amber, config changes blue, upgrades pink, reboots green). A Strip / Lanes toggle
  redraws the chart as one lane per event type, with outages and alerts as bars from start to
  end; a type switched off in the list's filters keeps its lane, hatched. New endpoint
  `GET /api/devices/{device}/availability`, and `GET /api/devices/{device}/events` takes an
  optional `range`.
- The Outages page's chart has a Lanes view (View: Histogram / Lanes, remembered per browser). Each
  map branch or device type (whichever Colour by picks) gets a lane showing how many of its devices
  were down at each moment, in slices of a quarter of a histogram bar (15 minutes over 24 hours),
  so long outages stand apart from blips and a cascade reads across the lanes at once. Each lane is
  scaled to its own peak ("peak 14 of 140"). Hover a slice for how many were down and which; click a
  stretch, or drag across a lane, to list that group's outages that were down during it. New
  endpoint `GET /api/outages/lanes`, and `GET /api/outages` takes `overlap=1` with `from` / `to` to
  list outages down at any point in the window rather than only those that started in it.
  In Lanes, Colour by has a third choice, **Kind**: Down, Parent down (a device up its parent
  chain was down too, worked out as on the map availability report) and Maintenance (inside a
  maintenance window covering the device), so a cascade reads as a few devices down and then many
  parent down. The map and type lanes' tooltips say how many of those down were parent down.
  `GET /api/outages/lanes` takes `group_by=kind`.
  Click a lane's name to open it into its devices: the 8 with the most downtime, each a thin bar on
  the same time axis split into down, parent down and maintenance, with its total downtime. A
  device's name opens its Events tab at the nearest range, and "and N more" lists the whole lane.
  New endpoint `GET /api/outages/lanes/devices` (`lane` = a lane's key).
- Reboots on the Outages chart (a **Reboots** toggle in its header, on by default, remembered per
  browser). The header counts them ("14 reboots, 4 not seen down"); the histogram gets a strip
  under the bars with each bar's reboots; each lane gets a row of dots along its top, amber when
  no outage explains the reboot (it came back within the ping interval). Hover for which devices;
  click a dot to open the device's Events tab, or to list that slice when several rebooted. An
  opened lane's devices show each reboot above their bar, with a hollow dot for the last boot
  worked out from uptime. In Kind, a reboot sits over the lane of what the device was doing then,
  and a "Rebooted, not seen down" lane collects the rest. Only devices polled over SNMP report
  reboots. The histogram, lanes and lane devices responses gain `reboots` fields.
- **Hide long-term down** on the Outages page (on by default): devices that were down for the
  whole range and went down more than a day ago leave the list and the chart, so weeks-dead
  devices stop crowding out what's happening now and the lanes scale to real changes. A line above
  the list says how many were hidden, with "show them" to list only those. How long counts as
  long-term (2 hours to a week) is in the gear, and Clear's defaults can include it. The nav
  badge is unchanged. `GET /api/outages` (and the histogram and lanes) take `long_down=hide|only`
  and `long_down_after` seconds; new `GET /api/outages/long-down` counts the hidden devices.
- Coloured by type, the Outages chart lists device types in network order: Internet, Router,
  Switch, Access point, Server, Unknown (it was biggest first), in the legend, the stacks and the
  lanes. Maps are still listed biggest first.

### Changed
- A map's availability report is now the Availability page looking at that map. Its old address
  (`/maps/12-name/availability`) still opens it. The Outages list view in the address is now `list`
  (`?list=incidents`); links with the old `?view=incidents` still work.
- Looking at one map no longer starts with the device filter you last used: it shows the whole map,
  with "Use it here" to turn your usual filter on. Opening a link that carries a filter no longer
  replaces your own saved one.
- Interface re-discovery is spread across the discover interval instead of running for every
  device at once, and it runs, with the neighbour and MAC table reads that follow it, on its own
  `discover` queue and workers. Before, every 10 minutes the whole fleet's discovery held the poll
  queue up for a minute or two, and every device missed its polls: the regular gaps in short-range
  graphs. **Restart Horizon after upgrading** so the new discovery workers start; until then
  discovery jobs wait in their queue.
- Port, device metric, CPU, storage and sensor samples are stamped with when each device was read,
  not when its batch started, so a device's samples are evenly spaced and a gap on a graph is a
  poll that really was missed.
- Devices that are slow to list their MAC addresses (over 5 seconds for the bridge table and ARP
  cache, e.g. larger UniFi switches) have those tables read once an hour instead of at every
  discovery, so their SNMP agent is free to answer polls. LLDP and CDP neighbours are still read
  every time, and "Discover now" always reads everything. `MYMATE_NEIGHBORS_SLOW_SECONDS` and
  `MYMATE_NEIGHBORS_SLOW_INTERVAL` change the limits. Link suggestions accept MAC entries up to 90
  minutes old by default, up from an hour, to allow for it. Devices behind a remote agent are
  read as before.
- The Availability page and a map's availability report now fill the window, like Outages, rather than
  stopping at 1400px. Their name column has a fixed width, so long map or device names (a sub-map's
  full path in the Separate view) are cut off with "…" (hover for the whole name) instead of
  squeezing the charts.
- The Availability page and a map's availability report now share one set of controls, laid out
  the same way: range and a Clear button in the header; device-type chips and More filters, then
  Sub-maps, Reboots, Hide 100% uptime and Sort in one row; the legend and notes above the table.
  The range, device filter, Reboots and Hide 100% uptime carry between the two pages (opening a
  map's report from the Availability page takes them along), and the report remembers its range.
  The report gains the full device filter (in place of its type dropdown), a Reboots switch and a
  breadcrumb back to the Availability page; its sub-maps are Off, Included (now the default) or
  Grouped, which replaces the "By sub-map" sort. The Availability page can sort by most reboots,
  and an opened map's devices follow the page's sort. Reboot dots sit along the top edge of every
  strip on both pages.
- A **6h** range on the Availability page, map availability reports and a device's Events tab
  (5-minute slices).
- The Outages page now uses the Availability pages' controls and layout: range pills, Clear and the
  settings gear in the header; device-type chips and More filters, then All / Ongoing / Resolved,
  short outages, Hide long-term down and Reboots in one row; the legend and notes above the chart.
  The full device filter replaces the map, Include sub-maps and device-type dropdowns, and is shared
  with the Availability pages (so is the Reboots switch); a saved map or type filter carries over.
  With one map in the filter the chart still groups by its sub-maps. Ranges are 1h, 2h, 4h, 6h,
  12h, 24h, 7d, 30d, 90d and 6mo: 1 week, 1 month and 3 months are now 7d, 30d and 90d, and the
  2-week and 2-month ranges are gone (a saved one moves to the next longer range). The range, state
  and device filter are in the URL. Reboots are green everywhere, as on the Availability pages
  ("not seen down" is still said on hover and in the header), and on the Lanes view the dots sit on
  each lane's top edge instead of in a band above it. On a phone the options move into a Filters
  sheet. The outage API takes the same `scope` filter as the Availability API; the old range names
  still work.

### Fixed
- A device that reports a packet counter too large to be real no longer fails every poll with a
  `TypeError` and goes without port data (seen on UniFi U7-LR access points). The bad counter is
  ignored and the rest of the device polls normally.
- UniFi switches: MAC addresses on some VLANs were missing from the switch's MAC table, so link
  suggestions couldn't place the devices behind them. These switches leave whole VLANs out when
  their per-VLAN table is read; My Mate now reads their plain table, which is complete but doesn't
  say which VLAN a MAC is on. Devices behind a remote agent get this once the agent is upgraded.
- Escape in a dialog closes just the dialog: one opened from a panel (such as the Outages
  settings) used to close the panel behind it too.

## [2.3.0] - 2026-12-10

### Added
- Syslog. My Mate now receives syslog itself, with no rsyslog or syslog-ng to set up: a new
  `mymate:syslog` service listens on UDP and TCP (RFC 3164 and RFC 5424). Each message is matched
  to a device by its management IP, or by a sender you assign to a device. Messages from unknown
  senders are kept and marked unmatched, so you can see who is sending. A new Syslog page filters
  by device, severity, facility, program, text and time and updates live. Its Senders tab lists
  every sender, and its Setup panel shows the receiver's status and a ready-to-paste RouterOS
  snippet. Each device page gets a Syslog tab. Messages are kept 30 days by default (Settings →
  Engine). Docker publishes port 514 and the .deb/LXC service binds it directly; a manual install
  listens on 5514. See [SYSLOG.md](SYSLOG.md). **Upgrading:** a manual (supervisor) install needs
  the new `mymate-syslog` program from `deploy/supervisor/mymate.conf` added.
- Automatic syslog setup for MikroTik devices. Give My Mate the address routers should send to
  (Syslog → Setup) and it points a router's logging at itself over the RouterOS API: from the
  device's Syslog tab, for a selection on the Devices page, or for every RouterOS device as it's
  added (opt-in). It adds one `mymate` logging action plus info/warning/error/critical rules,
  re-applies without duplicating, and Disable removes only what it added. Each device's Syslog tab
  shows the result, or why it couldn't (API port unreachable, read-only login, behind an agent),
  and when its last message arrived. Needs an API login that can write config.
- Syslog alert rules. A new alert condition, **Syslog message matches**, alerts when a message
  contains some text or matches a regular expression, optionally limited by severity ("warning and
  worse") and program, e.g. failed logins, OSPF/BGP neighbours going down or duplicate addresses.
  It uses your existing policies, scopes, maintenance windows and transports. A burst of matching
  lines from one device sends one alert, and you can require several matches before it fires
  (e.g. 5 failed logins). **Test pattern** shows what a rule would have caught in recent messages.
  See [SYSLOG.md](SYSLOG.md#alerting-on-syslog-messages).
- Looking glass. Run ping, traceroute, a route lookup or a BGP summary *from* one of your
  MikroTik routers, on a new Looking glass tab on the Tools page. The route lookup shows the
  best matching route and every path to it, with the AS path, next hop, local preference and
  communities for BGP routes. An admin chooses which routers can be used ("Use as looking
  glass" on the device), none by default; My Mate needs a RouterOS API login for them (a
  read-only one is enough). Route lookup and BGP summary need RouterOS 7. Signed-in operators
  only.
- Three new tools on the Tools page. **DNS** looks a name up (or an IP, as a reverse lookup) on
  this server's resolver or one you name, e.g. a customer's, with TTLs, the response code and
  flags, and an "All" option for the common record types. **WHOIS** looks up a domain, IP, prefix or
  ASN over RDAP (registrar, expiry, name servers, abuse contact, raw record), falling back to
  classic WHOIS for domains whose registry has no RDAP. **NTP** queries a time server and shows its
  stratum, reference, offset from this server's clock and round-trip time, or plainly that it
  didn't answer.
- Map notes can link to more places. `tel:` numbers work everywhere, including the public
  wallboard. Notes can also open `vnc://`, `sftp://` and `scp://` sessions (alongside the
  existing `ssh://`), AnyDesk (`anydesk:`), TeamViewer (`teamviewer10:`, `tvcontrol1:`) and
  Slack (`slack:`), and `microsoft-edge:https://...` opens a page in Microsoft Edge (it must wrap
  a web address). Like the existing Winbox and SSH links, these show as plain text on the public
  wallboard.
- The Graphs page now works on a phone. Below tablet width, the graph list becomes a searchable
  picker naming the current graph, with Export, Edit and Delete beside it, so the chart gets the
  full width (it works from the keyboard too: arrows, Enter, and Esc to clear then close). The
  range buttons scroll sideways, and the back and forward arrows sit on their own row. The chart
  now draws at the screen's real width, so it keeps its height and its labels are readable; a PNG
  or SVG export follows that on-screen width. A tap shows the values at that point, and a second
  tap or a tap elsewhere puts them away. The selected graph, the range and a stepped-back window
  are in the URL (`/graphs?graph=3&range=7d&end=...`, defaults left out), so a link or a reload
  opens the same view. Deleting a graph now asks first.
- Each discovery scan range can name the map its devices go on and where on it: down the right-
  or left-hand column, or along the bottom or top row of the cards already there, either filling
  gaps in that column/row or starting a new one beyond everything on the map. Add now opens a
  small dialog starting from those settings (map, edge, fill), which can be changed for that Add;
  the review queue can also tick several hosts and add them in one go, with one dialog for the
  batch (a new column is started once and the rest fill down it). Each device goes on that map
  only, in the next free spot on the 16px default snap grid, clear of the cards, child maps,
  notes, images and moved portals already there, so a batch no longer piles up on one spot. A
  device with a stored position keeps it when that spot is free. With overlapping ranges the most
  specific one decides; a range with no map uses the default map, as before. The review queue
  shows where each host will go. If the chosen map is deleted mid-Add, nothing is added and the
  Add says so instead of failing with a server error.
- Alert policies, maintenance windows and custom sensors can target several device types and maps
  at once, with exceptions. Applies to now takes any of the chosen device types, on any of the
  chosen maps (both together means a device must match each), plus devices added by name; a map can
  include the maps under it. Except leaves out anything matching its own device types, maps or
  devices, and wins over the rest - eg "routers and switches on Site and its sub-maps, except the
  Lab map and two devices". The editor shows how many devices the choice matches, with a few of
  their names, and policy, window and sensor lists describe it in a line. Existing single-type,
  single-map and device-list scopes keep working unchanged (a map still means just that map), and
  are saved in the new form the next time they're edited. Downgrading below this release treats
  every scope saved in the new form as fleet-wide, so put those back by hand if you roll back.
- Alert policies have a "With a fleet-wide policy" setting. A narrower policy has always taken its
  devices over from a fleet-wide policy for the same condition, so one outage isn't sent twice
  (#32); on Automatic (the default) that now happens only when the policy picks devices in by type,
  map or name. A policy that only has exceptions, like "everything except access points", alerts
  alongside the fleet-wide one instead of silently taking nearly every device from it. "Only this
  policy alerts" and "Both policies alert" force it either way. Existing policies behave as before.
- The Alerts page's policy list shows each policy in full instead of one line cut off at the edge.
  Under the name and condition, Applies to lists the device types, maps (with "+ sub-maps") and
  devices by name, and Except lists what's left out, in rose so an exclusion stands out. A last
  line gives how many devices the policy matches right now (hover for some of their names), what
  makes it fire (eg "Over 90%", "For 10 min", "Suppresses dependents") and where it sends. Badges
  show how many alerts it has firing, and warn when an enabled policy matches no devices or has no
  enabled transport to send to. The Details button beside Add hides all but the first line, and
  is remembered in the browser.
- The Outages page shows each device's IP address, and can be limited to the devices on one map,
  with its sub-maps included unless you untick Include sub-maps. The filters are remembered.
- The Outages page has a time range (last hour up to 6 months, 24 hours by default) and a
  histogram above the list of how many devices went down in each slice of it. The bars stack by
  map - the top-level maps, or the sub-maps of the map you've picked - or by device type, and a
  flapping device counts once per bar. Hover a bar for its breakdown, click it to list just
  those outages, and click a legend entry to filter to that map or type. The histogram can be
  collapsed. The list follows the range too (plus anything still down), and can now also be
  filtered to device types and set to hide outages shorter than 1, 5, 10, 15 or 30 minutes.
  A Clear button, like the Devices page's, puts the filters back to last 24 hours, any map, any
  type, short outages shown and all outages. Each device in the list has its icon beside its name,
  drawn as on the map: its custom icon, product photo, vendor mark or type. A settings button (the
  gear) chooses what Clear resets to - set each filter, or take the ones on screen - and which
  columns the list shows, in what order: Started and a new Ended column as "4m ago" or as a date
  and time in your time zone (hover for the other), plus optional Cause and Maps columns, and the
  State column as dot and word or as just the dot, a narrow column (hover a dot for Down or
  Recovered), and the Device column with the device's icon, its type label (RTR, SW...) as on the
  Devices page, or neither. On a computer you can also drag a column's header to move it.
  Settings are kept in this browser; a first visit starts from your Clear defaults.
  The list shows up to 500 outages, anything still down first, so a busy range can't push a
  device that's still down off it. Rows and histogram bars can be reached with Tab and opened
  with Enter or Space. Run migrations after upgrading: it adds two indexes to outages (by start
  time, and the ones still open, which the menu's count reads every 15 seconds), built without
  locking the table.
- Restricted operators can be given extra features one at a time, per operator or per group:
  editing an operator, or a restricted group, under Settings now has a list of what else they may
  use beyond their maps. The first is Outages, showing only outages for the devices on their
  maps. Nobody has it until an admin grants it, as before, and the Outages menu item and count are
  now hidden from those without it (the page used to be listed but fail to load). Run migrations
  after upgrading: it adds the permissions to operators and groups.
- Alert sounds. My Mate can play a sound when a device goes down or comes back, or, if you'd
  rather, when alerts of the types you pick fire and resolve. It plays on every page and in
  wallboard mode. A speaker button next to the wallboard button turns it on or off and mutes it
  for 15 minutes, an hour or four hours. Settings > Sounds holds the rest:
  - which sound plays each way, picked from one list ("Soft chime down" and "Soft chime up"
    by default, or no sound);
  - a volume slider;
  - reading alerts out loud, with its own volume;
  - desktop notifications, which need HTTPS (clicking one brings My Mate's tab forward).

  Settings are per browser, and sound is off until you turn it on. The first change plays its
  sound straight away; more in the same direction over the next 3 seconds don't sound again, and
  are counted into the spoken line (read at the end of those 3 seconds, after the sound) and the
  desktop notification (shown at once, then updated with the count). Browsers only allow sound
  after a click on the page, so until then a tab stays quiet rather than saving the sounds up.
  With several tabs open only one plays. A shared wallboard link starts silent; its own speaker
  button turns sound on for that screen.
- On a phone, everything right of the menu button in the top bar (the logo included) now slides
  sideways instead of running off the screen, so the sound, wallboard and sign-out buttons and
  your name can always be reached.
- The Geo page gets a set of everyday tools: search for a device, an address or coordinates
  (bottom-left, or press /); a device menu on right-click or long press (open its page, show it on
  a map, copy its management address, view it on external maps, and for admins move its pin, the
  way to move one on a touch screen, where pins no longer drag); a cluster menu listing the
  devices in a cluster; a Filter by device status and type; the Map page's zoom pill with Fit to
  view; and a Place devices panel that collapses and can be searched.
- The Geo map updates live: a device going down or recovering changes its pin and cluster at once,
  with a short pulse (`MYMATE_GEOMAP_ALERT_PULSE_MS`, `0` turns pulses off). The whole device list
  is re-read only as a backup, every 3 minutes by default (Settings > Geo map, or
  `MYMATE_GEOMAP_REFRESH_INTERVAL`; `0` turns it off). Zooms the map makes by itself stop at street
  level (`MYMATE_GEOMAP_AUTO_ZOOM_MAX`, 16 by default), fanning out devices still grouped there.
- A device that answers ping but whose SNMP or RouterOS API polling has stopped working (a
  credential that changed, say) now says so: the device panel and its Ports tab show why the
  last poll failed, and a new "Polling failing (SNMP / API) while up" alert condition fires after
  10 minutes without a good poll. Agent devices are covered by the age of their last poll (#106).
- Suggested links for hosts that don't speak LLDP (PCs, PLCs, printers, servers): discovery now
  also reads each switch's MAC forwarding table and each router's ARP cache (SNMP BRIDGE-MIB and
  Q-BRIDGE-MIB, or the RouterOS bridge hosts and ARP list), and a device whose address resolves
  to a MAC learned on a switch access port is suggested on that port, marked "MAC table". Ports
  that lead to another known device are never used, and when two ports are equally likely nothing
  is suggested. Agents send the same tables once upgraded; older agents and servers are unaffected
  (#106).
- Each map has its own address, like /maps/12-core-network, so a map can be bookmarked or its link
  shared. The address follows the map you're on, and Back and Forward step between the maps you've
  opened. Only the number matters, so links keep working after a map is renamed. A link to a map
  that's been deleted, or that you can't see, opens the default map and says so.
- Search the map list: the map selector opens with a search box at the top that filters maps by
  name as you type (every word has to match, in any order). Arrow keys move through the matches,
  Enter opens one, and Esc clears the search, then closes the list.
- Hovering a link between two devices on the map (the line or its label) shows the two devices
  and the port the link uses on each end, with each port's state, speed, description, optical
  levels and OSPF cost, plus the link's medium, capacity and live load each way.
- Show or hide portals on the map page. A new door toggle on the map toolbar
  (and in the tools menu on narrow screens) shows or hides the portal cards for links that lead
  to devices on other maps, along with their dashed lines. Two environment variables control it:
  `MYMATE_MAP_PORTALS_DEFAULT=hidden` (or `false`) opens every map without portals, and
  `MYMATE_MAP_PORTALS_TOGGLE=false` removes the toggle so everyone gets the default. Each
  browser remembers its own choice; until someone clicks the toggle they follow the default.
  Hidden portals keep their saved positions.
- Map notes can be copied, pasted and duplicated, including from one map to another.
  Right-click a note to Copy, Duplicate, Edit or Delete it. Edit is handy for a note that is all
  link, which leaves nowhere to double-click. With several notes selected, the menu acts on all of
  them (Edit is for one note at a time). Right-click an empty part of the map to paste where you clicked, or to add a
  new note there. Ctrl+C, Ctrl+V and Ctrl+D (⌘ on a Mac) do the same when the map has focus.
  Pasted notes keep their text, colours, size and arrangement, and arrive selected so they can be
  moved straight away. A copy is kept in the browser, so it survives a reload and can be pasted
  in another tab. Right-clicking in a note being edited, or on a link in a note, still gives the
  browser's own menu. Admin only, and not during history playback.
- Right-click an inter-map portal (the purple card a link to another map ends on) for Go to that
  map and Reset position. A portal you've never moved sits next to its device and follows it, but
  one that's been dragged, even as part of a group selection, stays where it was put. Reset
  position puts it back next to its device so it follows again. Admin only.
- Tidy layout > **Arrange in grid…** lays the selected device cards out in rows and columns. Choose
  the columns and rows (they start near-square for the number selected), the horizontal and
  vertical gaps in snap points, sort by name or by IP address (numerically, octet by octet, so
  10.1.1.9 comes before 10.1.1.11), and whether to fill across or down. Then click the map where the
  grid's top-left corner should go: it lands on the nearest snap point, an outline previews it, and
  every card ends up on the snap grid. A card with an unmoved portal beside it gets a cell wide
  enough for the portal too, so the portal doesn't land on the next card. Esc cancels, and Undo
  tidy reverts it.
- Remove from this map works on a multi-selection too: right-click one of the selected cards and
  choose Remove N devices from this map. It asks first, since their arrangement on the map is lost.
  They stay monitored and on any other maps.
- Right-click a device on the map and choose Add to another map to show it on a second map as
  well. It stays on the current map. With several devices selected, they're all added and keep
  their arrangement. Any already on the chosen map are left where they are there.
- Right-click a device on the map and choose New device from this to open Add device with its
  settings already filled in: poll method, credential, device type and agent. The name and
  management IP are pre-filled for you to change, and the new card lands next to the original.
- Copy a device's icon, location, poll method or parent onto other devices: right-click a device
  on the map and pick Copy attribute, then select the devices to change, right-click one of them
  and choose Paste (pasting onto two or more devices asks first). The paste is all or nothing - if any device can't take it (no IP to poll, or
  a parent that would sit below itself), nothing changes and the problems are listed. A pasted
  location becomes each device's own pin; a pasted poll method brings its credential with it;
  copying a device with no parent and pasting it clears the parent. "Clear copied ..." empties
  the clipboard when you're done, so nothing gets pasted by accident. Copied attributes and copied
  map notes are forgotten on sign-out, or when someone else signs in on the same browser. Admin
  only, and not during history playback.

### Changed
- Deleting a note on the map now asks first, the way deleting a device does - from the note's
  right-click menu (one note or a selection) and from the delete button on the note itself.
- The Geo page's unplaced devices list shows each device's status, and clicking a cluster zooms in
  a little less, centred on its devices, so they land clear of the window edges and map controls.
- Site-to-site backhauls can be bound to the interfaces that carry them (either end on its own)
  and given an intended role (primary/backup) and per-direction capacity, through
  `PATCH /api/site-links/{id}`. The geo map's backhaul feed now also reports each link's live state
  (up, degraded, down or unknown), throughput each way and effective capacity, and
  `GET /api/site-links/{id}/throughput` returns its two-direction throughput history. A binding,
  role, capacity or media type set by hand survives the OSS re-import. Restricted operators only
  get a backhaul's live fields when they can see the devices at both bound ends (#94).

### Fixed
- Clicking an outage, or a device's Show on map arrow on the Devices page, now opens a map the
  device is actually on and pans to its card. The map already open is kept when the device is on it,
  a device on several maps asks which, and one on no map opens its device page. The device page's
  Show on map button pans to the card too.
- The Outages page shows device aliases, like the rest of the app.
- On the Geo page the menu from the top-left button opened underneath the map's controls.
- On the Backups page a config with a long line widened the viewer past the window, hiding the
  Changes, Compare and Full config buttons until the window was resized. The viewer now keeps to
  the window and scrolls the long line instead (#100).
- Ports a device no longer has are removed on its next discovery (#106). A switch that
  renumbered its ports (an Aruba 1930 moving them to ifIndex 100000 and up) kept both sets, each
  with the same names, and the link editor offered the dead ones. A link drawn on a removed port
  moves to the live port with the same name; one with no such port keeps it.
- Port names and descriptions with accented or other non-ASCII letters were stored as hex
  ("41 50 20 49 6E ...") when read over SNMP; they now read as typed (#106).
- A centrally polled SNMP device never stored its own LLDP chassis id, so neighbour suggestions
  couldn't match other devices to it by chassis id, only by address or name (#106).
- Docker: after `docker compose restart app` every page was a 500 error until the container was
  recreated (#107). The compose file passes an empty `APP_KEY`, which outranks the key the first
  start wrote to `.env`; the entrypoint now passes that key on when the variable is empty.
- Docker: PHP's session upload progress is turned off (unused, and flagged by scanners as
  CVE-2026-115560), and the image installs Debian's pending security updates when it's built
  (#114).
- In the Docker image nothing updated live - status dots, toasts, link colours - until the page was
  reloaded: the browser connected with a Reverb key fixed when the image was built, which didn't
  match the one the server ran with, and Reverb refused it. The page now tells the browser the
  server's key, so they always match, whatever `REVERB_APP_KEY` is set to.
- The latency readout and loss badge on internet cards didn't update live on a fleet of any size:
  each ping sweep sent every device's latency in one message, which Reverb refused as too large.
  It's now split into messages under the limit, from central pings and from agents alike.
- On the device page's graphs and a port's graphs, the hover line and its tooltip sat about 66px
  left of the mouse, the first and last bit of each graph couldn't be hovered, and dragging to zoom
  picked a range a little earlier than the one dragged over. They now line up with the mouse.
- The traffic and health charts that open from the map could show the line, and the values in the
  tooltip, for a time beside the one under the mouse when the window was short and wide. They now
  follow the mouse whatever the window's shape.
- Non-admins can collapse the map's side panel when no device is selected ("Select a device on
  the map."), as they already could with a device selected.
- The Geo page is no longer empty for operators restricted to certain maps, directly or through a
  group. They see their own devices, including ones placed through an uplink on a map they can't
  see (the uplink itself stays hidden), and only the backhaul lines between sites holding their
  devices. They can also look up addresses from the Geo page.
- A public wallboard keeps its /wall/... address. The page used to change it to / as it loaded, so
  a screen that reloaded showed the login page instead of the wallboard.
- MikroTik CCR2004 and RB5009 routers (and other slow devices) never gave a MAC table or ARP
  cache, so hosts behind them were never placed (#121). They take about 9 seconds to start
  answering the bridge table and polling's 1 second SNMP timeout gave up. The bridge table and ARP
  walks now get their own timeout, 15 seconds with 1 retry (`MYMATE_NEIGHBORS_MAC_TIMEOUT`,
  `MYMATE_NEIGHBORS_MAC_RETRIES`), on the server and in the agent. Polling is unchanged. The read
  runs as its own job after discovery, and starts no new walk after 45 seconds
  (`MYMATE_NEIGHBORS_BUDGET`), so a slow device can't overrun the discovery job.
- One table that timed out no longer stops the rest: a failed bridge table still reads the ARP
  cache. A device that stops answering altogether is given up on after its first failure, not
  waited out once per table. A table that couldn't be read keeps the entries from its last good
  read instead of being emptied (#121).
- The ARP cache dropped no entries, so a MikroTik's thousands of invalid ones were stored and used
  to place hosts. Only dynamic and static entries are kept now (`ipNetToMediaType`); devices and
  older agents that don't give the type keep every entry, as before (#121).
- Neighbour and MAC table reads failed silently. A device now records which tables it couldn't
  read and why (`neighbor_error`, shown on its Ports tab and in the engine log), cleared on the next
  full read; a newer agent reports the same for its devices (#121).
- Let's Encrypt (`mymate-ssl letsencrypt`) could not pass its challenge on an install already on the
  HTTPS site, which is every fresh install: certbot wrote the challenge file to one directory and
  nginx looked for it in another. Renewals were affected the same way. To pick the fix up on an
  existing install, run `mymate-ssl letsencrypt <domain> <email>` again.

### Security
- A passkey tapped by one account no longer counts for a different account that signs in afterwards
  in the same browser session. Until now the second sign-in was treated as already verified, so
  someone with an account of their own and another operator's password could get in without that
  operator's passkey. Anyone signed in during the upgrade is asked for their passkey once more.
- The passkey library's built-in sign-in and passkey-management addresses (`/passkeys/login`,
  `/passkeys/confirm`, `/user/passkeys`) are switched off. My Mate never used them, but they were
  live, and the sign-in one accepted a passkey on its own, with no password and without going
  through SSO, so an operator removed at the identity provider could still get in with a passkey
  enrolled earlier.
- The live map feed now needs the passkey step like everything else. A session that had only got as
  far as the password could still subscribe to live device status, alerts and traffic.
- A restricted operator can no longer read the traffic history of interfaces, or the up/down history
  of probes, on devices outside the maps they were given. Both now answer 404 like the rest of a
  hidden device.
- The output of a command run on devices can only be read through the command-run endpoint, which
  checks you're an admin or the operator who started it. The general tool-run endpoint used to
  return it to any signed-in operator who had the run's id.
- The sign-in rate limit could be side-stepped, and the address in the audit log forged, by sending
  a made-up `X-Forwarded-For` header. The app now only takes the client address from a proxy it has
  been told about: `MYMATE_TRUSTED_PROXIES`, which defaults to this box itself (a Cloudflare Tunnel
  or proxy running on it). **If your reverse proxy runs on another host, or the proxy or
  `cloudflared` is in a separate container, add its address** with `mymate-ssl reverse-proxy
  <domain> <proxy-address>` or in `.env`. Until you do, everything keeps working but every operator
  appears to come from the proxy's address and shares one sign-in limit; the engine log points it
  out. See deploy/ssl/README.md.
- Updated the libraries behind passkey sign-in (`web-auth/webauthn-lib`, `web-auth/cose-lib`,
  `spomky-labs/cbor-php`, `spomky-labs/pki-framework`) to versions that fix 40 published advisories,
  mostly crashes or runaway CPU and memory from a crafted passkey response.
- The LibreNMS import no longer puts the SNMP community in the name of the credentials it creates,
  where every operator could read it. They are now named "LibreNMS SNMP 1", "LibreNMS SNMP 2" and so
  on, and existing credentials still carrying their community as a name are renamed on upgrade. If
  operators you don't fully trust could see the credentials list, consider changing those
  communities.
- An uploaded Dude database and the files extracted from it, which include every device login and
  SNMP community in plain text, are now removed however the import ends. A failed or timed-out
  import, or one cancelled while queued, used to leave them on disk for good. A new hourly
  `mymate:imports:prune` clears anything left behind, including leftovers from older versions. A
  failed import now shows a short reason on the import screen; the full error is in the server log.
- The "contact sales" form endpoint (`POST /api/contact`) now only exists on a demo instance. On a
  real install anyone who could reach it could make it send mail through your mail server.
- Docker: a container started without `APP_ENV` / `APP_DEBUG` (plain `docker run`, or your own
  compose or Kubernetes definition) now runs in production mode with debug off. It used to inherit
  the development defaults, which left the Horizon queue dashboard open without a login and returned
  full error traces. The session cookie is also marked Secure whenever the site is served over HTTPS.
- Agent: a RouterOS device that accepted the API connection and then stopped answering could hang
  the agent's whole poll, so nothing was reported for any device behind that agent until it was
  restarted. Every RouterOS call now has a time limit. Agent-only fix; older and newer servers work
  with it unchanged.
- Agent: remote upgrades are only offered and accepted over HTTPS with the server's certificate
  checked. **An agent that connects over `http://`, or with `MYMATE_AGENT_INSECURE=1`, can no longer
  be upgraded from the UI once it runs this version**: upgrade it by hand, or move it to `https://`
  with a certificate it can verify. On an unverified connection anyone on the network path could
  have sent the agent an upgrade of their own. The console's "can't upgrade itself" reason now mentions
  this case too.
- Agent: the macOS installer keeps the LaunchDaemon file that holds the agent token readable by root
  only (it was readable by every local user). Re-run `install.sh` on existing Macs, or `sudo chmod
  600` the plist.
- Webhook URLs and the Telegram bot token are no longer written to the engine log when an alert
  can't be delivered. A connection error used to log the full request address, which for a webhook
  is the secret itself. If your log has delivery failures in it and isn't tightly held, consider
  replacing those webhook URLs or the bot token.
- The enable (privileged-mode) password of the default backup login is now encrypted in the database
  like the SSH password beside it, never sent back to the browser, and no longer wiped when the
  backup settings are saved without it. An existing one is encrypted on upgrade.
- One agent sending a malformed message can no longer crash the agent hub and disconnect every other
  agent. The hub now drops only that agent's connection and logs which one it was.
- An install made from source by copying `.env.example` kept its placeholder Reverb secret, which is
  public, so someone who could reach the instance could read the live map feed without signing in. A
  placeholder or empty `REVERB_APP_SECRET` is now replaced by one derived from `APP_KEY`. If yours
  was a placeholder, restart Reverb, Horizon, the loop and PHP-FPM together after upgrading (and
  re-run `config:cache` if you use it). The shipped supervisor config also keeps Reverb on loopback,
  and the nginx configs proxy only the WebSocket path (`/app/`), no longer Reverb's own API. See the
  new checklist in BUILD.md.
- The agent hub now limits how big a single message from an agent can be
  (`MYMATE_AGENT_MAX_MESSAGE_MB`, 32 MiB by default). Without a limit one agent could make the hub
  use memory until the server ran out. Normal results are far smaller; if one agent covers a very
  large site and the engine log shows it being disconnected with code 1009, raise the limit
  (#153).
- A stored token or password is no longer kept when a settings change would send it somewhere else.
  Changing the address of the backup engine, the CMR controller or NOCgenie, the SMTP server, port,
  encryption or username, or the SSO tenant or issuer, now asks for the secret to be entered again
  in the same save. Before, someone with an admin session could point an integration at their own
  server and receive a secret they were never shown (#154).
- nginx: request bodies are limited to 20 MB, and only the Dude database upload keeps the 4 GB
  allowance. The shipped configs used to accept 4 GB on every address, so anyone, signed in or not,
  could fill the server's disk. If you raised `MYMATE_MAP_BACKGROUND_MAX_KB` past about 19 MB, raise
  `client_max_body_size` in your nginx site to match (#155).
- Deleting a device or a credential now also removes it from the backup engine, which used to keep
  the device's stored configs and the SSH login indefinitely. A factory reset clears the backup
  engine too and no longer restarts numbering from 1, so a new device can't be shown an old device's
  config history. A factory reset also now clears sites, saved graphs, the image library, saved
  command templates, cached RouterOS packages and uploaded import files (#156).
- A device reporting a nonsense RouterOS version (a number with far too many digits) could break the
  Devices list's version filter and sort for everyone until the row was fixed by hand. Such a
  version is no longer stored, and one already stored sorts last instead of failing
  (#157).
- The backup engine and CMR controller addresses in Settings must now be a plain address (host,
  optional port and base path), and can't point at link-local or cloud metadata addresses. A crafted
  address used to let an admin session make the server fetch other internal URLs with the stored
  token and read the reply. An address saved with a query string or a user name in it stops working
  until it is saved again as a plain one (#158).
- A router's reported architecture and package names are checked before they're used to build
  package file names for an upgrade. A crafted value could have made an upgrade write or delete a
  file outside the package cache (still inside the app's private storage) (#159).
- Installer: the backup-engine and CMR tokens, the database password and the application key are no
  longer passed on command lines during install and upgrade, where any local user could read them
  from the process list. `.env` is also private from the moment the package creates it (#160).
- Release builds: the build jobs in the release workflow now get a read-only token, and only the
  final publish step can write to the repository. A compromised dependency or build step could
  previously have altered a release's files (#162).
- The check that keeps webhook, NOCgenie, SSO, LibreNMS and mail destinations away from the server
  itself and from cloud metadata addresses could be sidestepped, for example with `localhost` or a
  name that changes its answer between the check and the request. It now resolves names the way the
  request does, connects only to the addresses it checked, and no longer follows redirects on the
  LibreNMS import. **A destination whose name doesn't resolve from the server is now refused with
  its own message** instead of being attempted. If the server reaches the internet only through a
  forward proxy and can't resolve external names itself, hold this change back or give it working
  DNS (#170).

## [2.2.0] - 2026-11-22

### Added
- Suggested links from neighbour discovery (GitHub #85). On each discovery pass My Mate reads LLDP
  and CDP over SNMP, and the RouterOS neighbour list (MNDP, LLDP and CDP) over the API, and works
  out which known devices are cabled to which ports. Suggestions wait under Auto-discovery >
  Suggested links to be added one at a time, all at once, or ignored; nothing is drawn on its own.
  Matching works across vendors: ports by name (not LLDP's port number, which isn't always the
  ifIndex), short names like `Gi1/0/1`, or a bare ifIndex, and devices by chassis id, management
  address or hostname. Each LAG member is its own link, and a far port that can't be matched
  still gets a link with that end open. Remote agents read the tables too once they're on this
  release; older agents keep working and just don't suggest links.
- A Web button beside Winbox and SSH on the device inspector and device page opens the device's
  own web interface (SwOS, WebFig, most switches and APs) in a new tab.
- The generic Webhook alert transport now sends structured fields beside `text`: `event`
  (`alert.firing`, `alert.resolved` or `test`), `alert` (its id, a `dedupe_key` that stays the
  same for the life of the condition, status, times and a link) and `policy` (id, name,
  condition). An on-call tool such as NOCgenie can then pair each recovery with its alert
  without parsing the wording. Slack, Teams, Messenger and Discord still get only the text.
  An alert about one device also carries the device (name, IP, type, vendor, model, site and a
  link to its page), the interface for a port alert, and how long it was sustained.
- NOCgenie alert transport. Paste the token from NOCgenie's My Mate integration (and a URL, only
  for a self-hosted NOCgenie); alerts and their recoveries open and close NOCgenie alerts, with
  the device as the entity and its site and vendor as tags. Alerts go out from the queue and
  keep retrying a NOCgenie outage or rate limit for about 20 minutes, with a recovery always sent
  after its alert. The Test button says when NOCgenie rejects the token or the organisation is
  closed.
- The Workspace menu can be collapsed on a wide screen too: the « button next to its heading folds
  it into the top bar's ☰ menu, giving the page its width. The » button in that menu puts it back.
  The choice is remembered.
- The Devices tab's map filter lists every map (nested maps indented, with a device count), so
  you can show just the devices on one map, as well as "On a map" and "Not on any map".
- The Devices tab remembers its search, filters, sort and page, so opening a device and coming
  back (or reloading) shows the same list. Clear resets the search and filters. This is saved
  per browser.
- The device panel on the right of the map can be collapsed to a slim rail, like the map tools
  panel: the rail keeps the selected device's status and name in view, and selecting another
  device opens the panel again. The setting is remembered across reloads.
- Edit many devices at once: select devices on the Devices tab and press Edit, or right-click a
  card in a multi-selection on the map. You can change the poll method and credentials, type,
  monitoring, agent, parent, ping source, location and icon. Fields you leave alone stay as they
  are on each device. It's all or nothing: if any device can't take a change (no IP for SNMP, an
  IP clash on the new agent, a parent loop), nothing is saved and each problem is listed.
- Single sign-on: people can sign in with their company account through Microsoft Entra ID or any
  OpenID Connect provider, using a new Login with SSO button on the sign-in page. Admins set it up
  under Settings > Security (see SSO.md). Who may sign in, and whether as an administrator or a
  read-only operator, comes from app roles at the provider, checked at every sign-in. Accounts are
  created on first sign-in without a password, or linked to an existing account with the same
  email. Password sign-in keeps working for accounts that have a password. When passkeys are
  required, the provider's MFA counts as the second factor if the sign-in token says it was used.
- SSO-only operator accounts: add someone under Settings > Operators with "SSO only - no password"
  to set up their maps and groups before they first sign in with SSO. Their first sign-in links to
  it by email.
- New accounts that SSO creates (no account had that email) can start restricted, seeing no maps
  until granted, and join a default set of groups. Both are set under Settings > Security > Single
  sign-on; starting restricted is on by default.
- Operator accounts can be disabled without deleting them (Settings > Operators). A disabled account
  can't sign in, its sessions end at once, and its API keys stop working. Losing your My Mate role at
  the single sign-on provider disables your account the same way.
- Graphs can look back in time: arrows next to the range step the window back and forward by its
  own length, so a 6h graph can show any six hours still kept, not only the latest (#59).
- The Devices tab sorts by RouterOS version (newest or oldest first, 7.9 before 7.10) and filters
  to one version, with a count of devices on each (#60). SNMP-polled MikroTiks now record their
  version too, read from sysDescr or MIKROTIK-MIB, so the sort isn't limited to API devices.
  Remote agents already send sysDescr; a newer agent also sends the MIKROTIK-MIB version for
  older builds that leave it out. Older agents keep working unchanged.
- The map toolbar has a dot-grid toggle, next to the link style and attach toggles. Each dot sits
  on a snap point, so it shows exactly where a dragged card lands. A new Settings > Theme tab sets
  the grid size (which is also the snap grid, default 16px) and the dot colour for the dark and
  light themes. These are saved per browser, like the other map toggles.
- The map's Tidy layout menu has an Align and Distribute section. With two or more devices
  selected, you can line them up on their left, horizontal centre, right, top, vertical middle or
  bottom. Cards are aligned by their real size, so a taller or wider card lines up by its own
  edge. With three or more selected, Distribute horizontally or vertically spaces them with equal
  gaps between them, keeping the two outermost cards where they are. Each of these can be undone
  with Undo tidy, the same as a layout.
- The Map tools panel on the map page collapses to a slim rail on the right (the arrows next to
  its title), giving the map the room; click the rail to bring it back. Remembered per browser.
- An "Orphaned only" toggle in Map tools narrows the device list to devices that aren't on any
  map yet, instead of everything missing from the current map. Remembered per browser.
- An ignored discovery candidate can be restored. Under All in the review queue, ignored hosts
  have a Restore button (admins) that puts them back under New, so a mistaken Ignore can be undone
  and the device added after all.
- Map notes support Markdown: bold, italic, strikethrough, code, lists, headings, quotes and
  links, on the topology map, the geo map and the public wallboard. Pasted web addresses and
  email addresses become links on their own, and web links open in a new tab. Notes can also
  link to `winbox://`, `ssh://`, `telnet://` and `rdp://` addresses, which open the tool on your
  computer. On the public wallboard those show as plain text. Raw HTML, images (only their alt
  text shows), tables and any other kind of link aren't shown. Existing notes keep their line
  breaks. The note editor is a little larger and shows a character count.

### Changed
- Placing a device from Map tools, by clicking it or dragging it onto the map, no longer selects
  it, so Map tools stays open for the next one. The new card flashes twice instead. Map tools also
  remembers its search while you go back and forth (until the page is reloaded), and the search
  box has a clear button.
- Ping sweeps pace fping at 1ms between hosts by default (`MYMATE_PING_INTERVAL_MS`, was fping's
  own ~10ms), so a fleet of a thousand-odd devices finishes well inside the process timeout (#61).
- The map switcher's drop-down list widens to fit the longest map name, so names are no longer
  cut off at a fixed 16rem. It stops at 28rem, or at the right edge of the screen on a small
  device; a name that still doesn't fit shows in full on hover.

### Fixed
- Single sign-on hardening before release: an existing account with a password is only linked
  when the provider marks the email verified (`email_verified`, or Entra's `xms_edov`), SSO never
  demotes or disables the last administrator, provider requests don't follow redirects, and
  `mymate:user:admin` re-enables a disabled account as a way back in.
- Clicking the device that's already selected unfolds a collapsed device inspector, and the top
  bar breadcrumb shows a device's alias like the rest of the app. On the map it no longer repeats
  the map's name, which the map toolbar already shows.
- Bulk edit returns a clear error instead of a server error when another edit takes one of the
  management IPs at the same moment, and a map import cuts note text to the 500-character limit.
- A device placed from Map tools gets its full glow even when the map is slow to redraw it.
- A PNG exported from the Graphs page now includes the graph's title, the time window and the
  colour key under the chart, the same as the device page charts.
- Teams alerts arrive again on Workflows webhooks (the Office 365 connectors are retired).
  My Mate now posts an Adaptive Card; the plain text it sent before was accepted and then
  dropped inside the flow, so alerts showed as sent but never appeared.
- A device that was already alerting no longer gets a false "recovered" when its parent (or
  its remote agent) goes down behind it, followed by a second "down" once the parent is back.
  Its alert stays open until the device itself comes back.
- Exporting a map kept only each note's text, position and text colour, so after an import notes
  lost their background colour, size and geo-map position. Exports now include all of them.
  Older export files still import, and a hand-edited file with a bad colour, size or position
  falls back to the default for that value instead of being stored as-is.
- Notes on the public wallboard's map view ignored their background colour and size and always
  showed with the default look. They now match the map.
- Devices and notes inside a multi-selection on the map can be clicked and right-clicked again;
  the selection box no longer sits on top of them. Drag the group by any selected card or the
  space between them, as before.
- On a narrow window the map's ⋮ tools menu opened off the left edge of the screen and could be
  cut off at the bottom. It now opens rightward from the button and scrolls when it's taller than
  the room below it. Its Align and Distribute section is always listed too, as in the desktop Tidy
  menu, with options greyed out until enough devices are selected.
- On a narrow window the map's ⋮ tools button sits at the start of the toolbar's first row, in front
  of the map list, instead of on a row of its own, giving that row back to the map.
- The top bar's breadcrumb shows where you are - the page, plus the map's name on the maps and
  the device's name on a device page - instead of always reading "Topology / Default Map".
- Docker on any port other than 443 (the default 9443 included) showed a blank page: Debian's
  latest nginx passes the Host to PHP without its port, so the asset URLs lost it and the browser
  blocked them. Every shipped nginx config now passes the Host the browser used (#62).
- After a large Dude import every device stayed on unknown: the ping sweep ran past its 30s cap and
  all of its results were thrown away. A sweep that times out now marks the devices that replied as
  up, leaves the rest as they were instead of counting a miss, and logs which settings to raise (#61).
- The Dude import brought devices with no SNMP profile and no login (Dude's no-snmp default) in as
  SNMP v2c with no credential. They now come in ping-only (#61).
- The 1h range on a graph was empty for anything sampled less often than every 15 seconds (latency,
  health, slow SNMP counters): each point stood alone and no line was drawn. Short sampling gaps are
  now bridged, real outages still show as gaps (#59).
- The config backup viewer showed only the first screen of a config or diff and wouldn't scroll (#41).
- Subnet discovery failed on every scan that found a live host when a static map object (a device
  with no management IP) existed, logging "array_flip(): Can only flip string and integer values".
  Static objects are now left out of the already-a-device check.

## [2.1.1] - 2026-11-03

### Added
- High-contrast setting: a contrast button next to the light/dark toggle (top bar and sign-in screen) switches to pure black or white surfaces, solid 2px borders, a secondary-text colour that meets AAA, the Atkinson Hyperlegible font, a larger base size, status shapes (circle, square, hollow ring) and a labelled minimap and zoom readout, in either theme. It is remembered per browser and the standard look is unchanged.
- The sign-in screen has an eye button to show or hide the password as you type it.
- `mymate:user:password <email>` sets a new password for an operator from the server, for when the
  only admin is locked out. It asks twice, applies the app's password rules and signs out
  "remember me" logins. The README shows how to run it for each install method.

### Changed
- Dark and light themes follow the new Topology designs: flat panels and canvas, a toolbar strip with a divider above the map (left-aligned rows), single-border node cards with tinted device tiles, and muted text mapped onto the designs' solid greys. The sidebar rail now scrolls instead of running off short windows.

### Fixed
- Upgrading RouterOS 7 to a specific version rebooted a router with an extra package installed
  (`wifi-qcom-ac`, `wifi-qcom`, `container`, ...) without upgrading it. Only the main `routeros`
  package was staged, so RouterOS logged `missing package wifi-qcom-ac` and booted the old
  version. My Mate now stages every installed package at the target version, and the mirror
  caches them as well. If one can't be downloaded it removes what it staged and doesn't reboot.
- An upgrade is only marked done once the router is confirmed running the new version. One that
  comes back on the old version is marked failed with RouterOS's reason from its log (for example
  `missing package wifi-qcom-ac`) instead of reporting success or a vague failure.
- An upgrade message longer than 255 characters (a long router log line or error) no longer
  fails to save; it's cut to fit.

## [2.1.0] - 2026-11-01

### Added
- MikroTik CMR controller. Point devices in controller-managed mode (RouterOS 7.26+) at My Mate
  on tcp/54321 and they pair, then wait in Discovery for an admin to add them. Settings -> CMR
  shows the address and the fingerprint to put on the device. The .deb, LXC and Docker image
  bundle and set up the `cmr-ctrl` daemon. Config push comes later. See deploy/cmr/README.md.
- SSH command runner under Tools (admins only). Save reviewed commands as templates, pick
  devices, confirm, and each device runs the command over SSH through the Rusted engine in its
  own job, with a timeout and bounded output. Runs execute saved templates only: the command
  can't be edited at run time, and a template that changed since you opened it is refused. Every
  run is recorded with who ran it, the command and each device's result; captured output is
  pruned after 30 days (`MYMATE_COMMAND_OUTPUT_RETENTION_DAYS`). Thanks to Mr-Jerf (#46).

### Changed
- Docker: `docker-compose.yml` publishes port 54321 and adds a `cmr-data` volume for the
  controller's identity. Copy both into your compose file to use CMR.
- The bundled Rusted backup engine is now v0.2.1 (was v0.1.1): telnet transport, an OpenWrt
  driver, Fortinet masking and device name validation. Turning backups off for a device now also
  removes its current config file from the backup repository (older versions stay in its git
  history).
- Rusted's command execution API is switched on (`api_exec = true`) so My Mate can run SSH
  commands on devices. The installers add it to new and existing Rusted configs; an `api_exec`
  line you've already set is left alone. The API stays on loopback behind its token.
- Every install path now runs My Mate as a dedicated `mymate` user, never root or `www-data`.
  The Debian package and LXC template already did; now the Docker image and from-source
  installs do too.
  - Docker: the image creates `mymate` (UID/GID 990). php-fpm, Horizon, Reverb, the loop, the
    scheduler, the agent hub and the Rusted and CMR sidecars all run as it. On every start the
    entrypoint hands it `storage/` and the Rusted and CMR volumes, so volumes from older images
    (owned by `www-data`) are taken over on upgrade. Run one-off artisan commands with
    `docker compose exec -u mymate app php artisan ...`.
  - From source: `deploy/mymate-user.sh` creates the user and gives it `storage/`,
    `bootstrap/cache/` and `.env` (mode 640). It can also add login users to the `mymate`
    group, and it removes world write access from the code. The supervisor templates run every
    program as `mymate`.
  - On a host, Rusted and the CMR controller keep their own `rusted` and `mymate-cmr` users.
    Their provisioning scripts now run artisan as `mymate` when that user exists.
  - Log files are created 0664, so the services and an operator in the `mymate` group can both
    append to the same day's log.

### Fixed
- Settings > Agents went blank with `latency_ms.toFixed is not a function` when an agent was
  online. The cached link latency came back from Redis as a string; it's now sent as a number
  ([#58](https://github.com/AthenaNetworks/mymate/issues/58)).

## [2.0.0] - 2026-10-31

A big one: remote agent upgrades, your own images on the map, an editable geo map, a way back in
when you lose a passkey, and a long list of fixes - including a critical PHP security update.

**Before you upgrade:**
- **PHP 8.4.27 or newer is required** (it fixes two remote code execution bugs in PHP itself). On the
  .deb / LXC, `apt upgrade` first; the package won't install against an older PHP.
- **Docker:** copy the new `volumes:` sections from `docker-compose.yml` into yours before pulling,
  so your generated app key, uploads, backups and certificate survive container recreation.
- **API change:** read-only operators (and their API keys) can no longer list wallboard share links
  or read config backup contents - those are admin-only now.
- **Agents:** they keep working as they are. To use remote upgrades from now on, upgrade each agent
  by hand once to 2.0.0.

### Added
- **A way back in when you lose your passkey.** Settings -> Account can create one-time recovery codes,
  and the passkey prompt now has "Lost your passkey? Use a recovery code". An admin can reset another
  operator's passkeys from Settings -> Operators, and a sole admin can run
  `php artisan mymate:user:reset-passkeys <email>` on the server. The passkeys card also nudges you to add
  a second passkey on another device.
- **Upgrade remote agents from the console.** Settings -> Agents has an Upgrade button for any agent
  that's behind the server. The agent fetches the matching build from your server, checks it, and runs
  it under a supervisor; if the new version doesn't stay connected it rolls itself back to the last
  version that worked and comes back online, and the console says what happened. Agents from before
  this release, and agents in containers, are upgraded by hand as before. See the agent README.
- **Edit the geo map directly (GitHub #52).** On a map in geographic mode an admin can now pin devices
  that have no location yet ("not pinned" at the bottom left drops one in the middle of the view, then
  drag it into place), draw links between devices just like on the regular map, and add text labels at a
  spot on the map. Geo labels stay on the geo view, and a logical-only wallboard link never includes them.
- **Your own images: custom device icons and pictures on the map (GitHub #53).** Upload PNG, JPEG,
  WebP or SVG images to a shared library. Pick one as a device's icon (the new image button in the icon
  picker), or use "Add image" on the map toolbar to place a logo, legend or photo. Placed images drag
  like any card and resize from the corners. Wallboards show them too, and a public wallboard only
  serves the images its map actually uses. SVGs are sanitised the same way as map backgrounds.
- **Tile a map's background image (GitHub #53).** A new "Tile it across the whole map" option in the
  background panel repeats the image like wallpaper, on the map and its wallboard.
- **Device alias (GitHub #53).** Give a device a friendly name and the map card, the geo map, the
  wallboard, map search and the inspector show it instead of the hostname (the hostname stays under it
  in the inspector). Set it in the device's edit dialog.

### Fixed
- **Docker's self-signed certificate works when you browse by IP address.** It listed the IP as a DNS
  name, which never matches, so browsers and agents rejected it. (Thanks @Mr-Jerf.)
- **`docker compose exec app php artisan ...` works on Docker.** Commands run that way (like creating the
  first admin, as the README says) didn't see the settings the container sets up at start, so they used
  the wrong database and had no app key. Those settings are now written where every artisan run finds them.
- **The Docker images build with podman as well as Docker** (base images are named in full).
- **A fresh .deb or LXC install is HTTPS from the start again, and its backups work.** The installer
  called `mymate-ssl` by a path that isn't on the package scripts' PATH, so every fresh install quietly
  fell back to plain HTTP. And the package didn't depend on `git`, which the backup engine needs, so on a
  minimal Debian the backup engine never started. Both found by installing the package in a clean
  Debian 13 machine. (An existing HTTP-only install can switch with `sudo mymate-ssl setup`.)
- **The hint for agents and a self-signed certificate named the wrong setting.** It's
  `MYMATE_AGENT_INSECURE=1`, not `MYMATE_INSECURE=1`.
- **One busy remote site no longer stalls every other agent.** The agent hub wrote each batch of results
  to the database itself, so while it worked through a large site nothing else was sent or received.
  Results now go to a queue (a new `agent` Horizon worker) and the hub stays free. It also retries its
  Redis connection instead of sitting silent if Redis wasn't up yet, drops the connection of an agent
  you delete, and when two copies of an agent share a token the newer one takes over cleanly (an updated
  agent that gets replaced waits five minutes and logs why, instead of flapping).
- **Docker no longer loses your stored device credentials on restart.** With no `APP_KEY` set, the
  container made a new one every start, and everything encrypted with the old one (device passwords,
  SNMP communities, alert transport settings) became unreadable. It now generates the key once and keeps
  it in a `mymate-state` volume, and does the same for the Reverb secret instead of `change-me`. The
  compose file also keeps uploads, config backups and the TLS certificate in named volumes now.
- **The Dude import skips leftovers of deleted maps (GitHub #9).** A Dude database can keep a deleted
  map's elements around, and their link lines came through as links you couldn't see in Dude. Only
  elements on maps that still exist are imported now.
- **Several links between the same two devices are drawn side by side (GitHub #9).** They used to sit
  exactly on top of each other, so only the last one was visible. Each now bows out to its own lane with
  its own label, on the map, the geo map and the wallboard.
- **Long jobs no longer run twice.** Backups, upgrades, traces and Dude imports could be picked up by a
  second worker after 90 seconds while the first was still running them. Those queues now wait for the
  job's full timeout.
- **A big bulk upgrade no longer stops part way and jams later ones.** It had a flat 15 minute limit,
  enough for about three devices, and the lock it left behind silently dropped every bulk upgrade after
  it. The limit now scales with the number of devices and the lock expires with it.
- **SNMP throughput on Cisco IOS-XE no longer swings between 0 and double (GitHub #55).** Those
  routers only refresh their interface counters every 20-30 seconds, so a 12 second poll saw no change
  one tick and two refreshes' worth the next. A read where neither counter has moved is now treated as
  "not refreshed yet" and the rate is worked out over the whole gap, on the server and the agent. An
  idle port still reads 0 after a minute (`MYMATE_COUNTER_STALE_WINDOW`).
- **SNMP rates were up to ~8% low.** The time of the previous counter read was stored to the whole
  second; it's now kept to the microsecond.
- **Custom SNMP sensors work on devices behind a remote agent (GitHub #51).** They were only ever read
  from the central server, so agent devices never got a reading (and graphs of those sensors stayed
  empty). The agent now reads them on the same cadence, and "Test OID" on an agent device runs from
  the agent. Needs the updated agent; older agents just keep skipping sensors.
- **Devices behind a remote agent are only discovered by the agent (GitHub #54).** "Discover now" and
  approving a discovery candidate walked the device from the central server, from the wrong source
  address, instead of asking its agent. Both now hand the walk to the agent on its next poll.
- **Config backups on Docker are versioned again (GitHub #41).** The config was captured but the git
  commit failed with "Author identity unknown", so nothing showed on the Backups page. The backup
  engine now always has a git identity (Rusted v0.1.1, plus the Docker and systemd service setup).
- **Upgrading the package now restarts the backup engine (GitHub #41).** The .deb replaced the Rusted
  binary but left the old one running until a reboot, so an upgraded box kept failing MikroTik backups
  with "captured empty configuration" long after the fix shipped. When a device does return nothing,
  the error now includes what the device said instead of just "empty".

### Security
- **Read-only operators can no longer see wallboard share links or config backup contents.** A share
  link is a no-login view of the map that anyone can pass on, and a device config can carry secrets.
  Both are admin-only now; read-only operators still see backup history and the list of versions.
- **PHP 8.4.27 or newer is now required (GitHub #57).** 8.4.27 fixes two critical remote code
  execution bugs in PHP itself (CVE-2026-109618, CVE-2026-109619). The Docker image is built on
  8.4.27 and the Debian package won't install against an older PHP. If you upgrade PHP yourself
  with apt, restart My Mate's services afterwards
  (`systemctl restart mymate-horizon mymate-loop mymate-reverb mymate-scheduler mymate-agent-hub`): the
  background engine is long-running and keeps the old PHP in memory until it restarts.
- **Dependency security updates.** Laravel 13.39 (incl. a critical token guard authentication
  bypass, CVE-2026-114509), Guzzle 7.16, league/commonmark 2.10.6, Flysystem 3.36 and Symfony
  8.1.10 components, plus axios 1.21 / follow-redirects 1.16.2 in the web UI. `composer audit`
  and `npm audit` are clean.

## [1.9.0] - 2026-09-26

### Added
- **A full page per device, LibreNMS style (GitHub #28).** Open a device from the Devices list or with
  "Open device page" in the map inspector and you get /devices/{id} with Overview, Graphs, Ports, Events
  and Config tabs. The Graphs tab shows every history we keep for the device (traffic for the whole box
  and per port, latency / loss / jitter, CPU, memory, temperature, sensors, wireless, probes, and anything
  new we start recording) over 1h to 1y or a custom window. Every graph shares the range and the hover
  crosshair, drag across any graph to zoom in, Back undoes the zoom, and "compare to previous period"
  lays last week (or whatever the span is) over this one. Each graph has a min / avg / max / last table
  underneath, traffic adds the 95th percentile, and graphs export to CSV or PNG. The range lives in the
  URL, so a link opens the same view. Graphs only load as you scroll to them, so a big switch stays quick.
- **95th percentile billing per port.** Click a port on the Ports tab for its own page: traffic,
  utilisation and whatever else is recorded for it, plus a billing panel for this month, last month or
  any dates you pick. It shows the 95th percentile of the 5 minute rates in, out and max(in, out) with the
  top 5% of intervals dropped, and the data transferred each way, and can draw those lines on the traffic
  graph. Tick other ports to bill them as one (summed per interval, then the percentile). Periods that
  start before the 5 minute rollups are kept fall back to hourly averages and say so, since that reads low.
- **Device events timeline.** Outages, alerts firing and clearing, config changes from backups, the last
  upgrade and the last reboot, merged newest first on the device page's Events tab.
- **Play back the geo map's history (GitHub #22).** A map in geographic mode has a new History button
  next to the map picker. It swaps the live view for a playback bar: pick the last 1h, 6h, 24h or 7 days,
  then scrub, step, or play it at 1x to 8x. Link
  colours and load labels, device up/down and ping latency all show what they were at that moment,
  coloured exactly like the live map, and red marks on the timeline show where devices went down (click
  one to jump there). Down comes from the recorded outages, so even a 30 second drop shows on a 5 minute
  frame. The banner says PLAYBACK and the time while you're in it, live updates can't change what you're
  looking at, and Live takes you back with everything refreshed. Long windows read the 5 minute and hourly
  history rollups, and big maps load in chunks so it can start playing while the rest arrives. Restricted
  operators only get playback for maps they've been given.
- **Playback on the regular map too, with CPU / memory / temperature and the inspector following
  along (GitHub #22).** The non-geo map has the same History button and bar, with links coloured the
  same way as live and cards locked in place while you look back. Device cards now show the CPU, memory
  or temperature they had in each frame instead of going blank, on both maps. Click a device during
  playback and the inspector shows that frame too, status, latency and loss, CPU / memory / temperature
  and the traffic on its linked ports, under a "Viewing <time>" banner with a way back to live. Typing a
  date and time and hitting Go now shows the network at exactly that moment (the few minutes of samples
  up to it, and who was down right then), and "Scrub around it" opens an hour either side in one minute
  frames.
- **Port errors, discards and packets are graphed now.** Every interface keeps in / out errors,
  discards and packets per second as history, rolled up to a year like traffic, plus the port's up /
  down state over time (as % up). Over SNMP the counters are read once a minute by default
  (`MYMATE_PORT_STATS_INTERVAL`), only for the ports we already know, packed into a few GETs; over the
  RouterOS API they come free with every poll. The Counter32 error counters are wrap safe, and a reboot
  resetting them doesn't draw a spike. The latest rates are on each interface in the API too.
- **Disk and memory usage per device.** The HOST-RESOURCES storage table (disks, RAM, swap, flash) is
  read on the metrics cadence, kept as each device's current storage list
  (`GET /api/devices/{device}/storage`) and graphed per entry. RouterOS boxes polled over the API report
  their memory and system disk. Reading it walks the storage table once instead of three times, so memory
  polling got a little cheaper.
- **Load per CPU core.** Each processor's load is kept and graphed alongside the overall CPU figure,
  with the current per-core values at `GET /api/devices/{device}/processors`.
- All of these show up on the device page by themselves (Graphs tab sections for packets, errors and
  discards, port status, storage, per-core CPU, uptime and optical power; the Ports tab gets its errors
  column).
- **Uptime history and every reboot on the Events tab.** Uptime is read on every metrics poll now (not
  only at discovery) and graphed, so a reboot shows as the line dropping to zero. Each reboot the poller
  catches is also kept and listed on the device page's Events tab with how long the box had been up,
  instead of only the latest boot.
- **Optical power history.** SFP Rx / Tx light levels are kept as history per port, not just the latest
  reading, so a slowly dying optic or a dirty patch is easy to spot.
- Remote agents report all of the above for their devices too (update the agent to get it; older agents
  keep working and just don't send the new fields). The demo shows plausible values for all of it.
- **Port alerts show up on the map screen (GitHub #22).** When an alert starts firing or a firing one
  clears, the map now pops it up live the way it does a device outage, so a port going down on a core
  link gets noticed without anyone sitting on the Alerts page. Only port-level alerts toast (device
  down already has its own popup), and it follows your alert policies, so if you only alert on uplinks
  that's all you'll see. The Alerts item in the nav has a red count of what's firing right now, and a
  port that's operationally down is marked "down" in the device panel's interface list. Restricted
  operators only hear about devices on their own maps.
- **Share the geo map on a public wallboard link (GitHub #37).** A wallboard link can now show the map's
  geographic view as well as (or instead of) the logical one - pick Map, Geo or Both when you create the
  link in Share wallboard, and change it later per link. A Both link gets a Map / Geo switcher in the page
  header (and remembers it as #geo / #map in the URL, so a TV reloads onto the same one). It's still no
  login and read only. A geo link hands out each device's drawn position on top of what the wallboard
  already showed, and only for that map's devices; no addresses, credentials or anything else. Existing
  links stay logical-only and show exactly what they did before.
- **OSPF costs and link toggles on the geo map (GitHub #22).** A map in geographic mode now shows the same
  per-end OSPF cost badges as the logical map, using your S/M/L size and colour choice (the OSPF button
  appears on the geo map too). New Links, Bandwidth and OSPF cost toggles in the top right let you strip
  the view back for planning, eg just the costs with no load labels. They're remembered per browser.
- **"Use SNMP location" for a hand-placed device (GitHub #22).** Once a device is dragged on the geo map
  or has coordinates typed in, it's a manual pin and its SNMP / RouterOS location stops moving it. Admins
  now get a "Use SNMP location" action in the device inspector and in both device editors that hands it
  back. We now remember the coordinates the location advertises even while a pin is manual, so if we
  already know them the device moves there straight away; if not, the manual flag is dropped and the
  next discovery pass places it.
- **Embed a public wallboard in an iframe (GitHub #15).** Settings -> Security has a new "Wallboard
  embedding" card where an admin lists the sites allowed to frame a shared wallboard link, eg your
  intranet or a Grafana/dashboard host, one `https://host[:port]` per line (a leading `*.` covers
  subdomains). It's empty by default so nothing changes until you add a site, and it can also be
  preset with `MYMATE_WALL_FRAME_ANCESTORS`. Only the `/wall/...` page itself gets relaxed; the
  console, the API and everything else still refuse to be framed. The list is global rather than per
  link on purpose: the link is already the key, and one list is easier to check and to empty fast.
  The public wallboard also no longer starts a session or sets any cookie, so it behaves the same
  in a third-party iframe and doesn't leave a throwaway session behind on every poll.
- **Custom background image on a map (GitHub #37).** Put a floor plan, site photo or rack diagram
  behind a map's devices: map menu -> "Background image", upload a PNG, JPEG, WebP or SVG (10 MB max
  by default, `MYMATE_MAP_BACKGROUND_MAX_KB`), then set its position, scale and opacity. It pans and
  zooms with the map, stays behind the devices and links, and shows on that map's public wallboard
  too. Replacing the image keeps your placement; Remove deletes it. Admin only to change, and it
  follows map permissions, so an operator who can't see a map can't fetch its image either. Files
  are checked by content, not name, and SVGs are cleaned on upload (script, event handlers, embedded
  HTML and anything pointing outside the file are stripped, DOCTYPEs refused) and always served
  sandboxed.
- **Long-term history, a year of graphs (GitHub #28).** Raw samples still keep full detail for the
  raw retention (14 days by default), but interface traffic, ping, device metrics, custom sensors and
  service probes are now also rolled up into 5 minute and hourly aggregates that are kept much longer:
  30 days of 5 minute and 400 days of hourly by default, each with its own setting in Settings -> Engine.
  Graphs and the inspector charts get 90 day, 180 day and 1 year ranges, and they pick the right source
  on their own - short windows read raw, longer ones the rollups, and a window that runs up to now
  stitches the rollups onto the latest raw samples so nothing goes missing at the join. Long ranges
  are also much quicker because they read one row per 5 minutes or hour instead of every poll. The
  rollups keep sums and counts, so averages stay exact at every zoom level, and they keep the peak too
  (a short burst still shows as the max in the data even on a year long graph). A new
  `mymate:history:rollup` command runs every 5 minutes from the scheduler; `--backfill` runs it until
  it's caught up in one go.

  *Upgrade notes:* the migration adds a BRIN index on `ts` to every raw samples table, built one
  partition at a time with `CREATE INDEX CONCURRENTLY` so polling isn't blocked, it takes about as long
  as reading the history tables once. After that the scheduler starts rolling up the raw history you
  already have, oldest first, a few minutes of work per run, so existing installs get their first
  weeks of long-term history without doing anything. As a guide, 1000 interfaces at a 60s poll backfill
  14 days in a minute or two; a 100k-interface install at 12s polls needs a couple of hours of
  background runs. Run `php artisan mymate:history:rollup --backfill` if you'd rather do it in one go.
  Disk: roughly 1.4 GB per 1000 interfaces for the 5 minute tier and 1.6 GB per 1000 interfaces for
  a full 400 days of hourly, growing to that over the retention period (see REQUIREMENTS.md). The
  scheduler (`schedule:work`, already part of every install) has to be running for rollups to happen;
  without it everything still reads raw like before.
- **Static objects: a device with no IP (GitHub #9, #28, #49).** Add a dumb switch, a patch panel, a
  building or an upstream you can't reach to the map and link real devices to it, like The Dude's static
  elements. It's a ping-only device with the IP left blank - there's a "Static" button next to Internet
  on the map toolbar. It is drawn and linked like any device (so a router port linked to it still shows
  that port's live traffic and status on the link) but it is never pinged, polled, probed, backed up or
  upgraded, and its card shows "static object" instead of a load bar. A device polled over SNMP or
  RouterOS still needs an IP. Static objects and their links survive map export and import.
- **Operator groups (GitHub #28).** Settings -> Operators now has a Groups card. A group has a name and
  is either read-only on all maps or restricted to the maps you tick (sub-maps come along), and you
  add operators to it from either the group or the operator form, so "NOC" or "Field techs - North"
  is set up once instead of per person. Someone's own per-user restriction still applies, and if any
  of their groups is restricted they're restricted too, seeing the maps from all of those combined -
  the most restrictive setting always wins. Admins are never in a group and always see everything.
  It's enforced server side the same way per-user restriction is. Groups are admin only, and a group
  that still has members can't be deleted (that would quietly give them the whole fleet). Nobody is
  in a group after upgrading, so existing access is unchanged.
- **The same IP can exist at more than one site (GitHub #49).** A management IP now only has to be
  unique within its poll scope - one remote agent, or the central server - instead of across the whole
  install, so 192.168.1.10 behind Site A's agent and 192.168.1.10 behind Site B's can both be added.
  This is the Dude-style setup where every site reuses the same private subnet. A genuine clash (same
  IP, same agent, including moving a device onto an agent that already polls that IP) is refused with a
  message naming the device it collides with. Removing an agent whose devices would clash with central
  ones once moved back to central polling is refused up front with the list, instead of failing.
- **Manage a device's parent straight from the map (GitHub #45).** Right-click any device card for a node
  menu: set, change or clear its parent device, take it off this map, or delete it outright. The
  inspector's Parent row is editable too - both open the same searchable picker, so you can re-home a
  device onto its real uplink without leaving the map. Parent is what drives dependency-aware alert
  suppression, downstream-first upgrade ordering, geo coordinate inheritance and the tree layouts, so
  fixing it on the map fixes all of those.
- **Delete a device from the map (GitHub #45).** Previously the map could only *hide* a device ("Remove
  from this map"); actually retiring one meant going to the Devices page. Both actions now sit side by
  side, clearly labelled, in the node menu and the inspector. Delete is admin-only and always confirms
  first - the dialog names the device and counts what goes with it (links, map placements, interfaces and
  history), and warns you when it has child devices, which survive with no parent.
- **Choose which interfaces raise an interface-down alert (GitHub #22).** An interface-down policy used
  to fire for every down port on the devices it covers, so a policy meant for uplinks also paged for
  every access port. The policy now has an Interfaces setting: every port (still the default, existing
  policies behave exactly as before), only ports that are one end of a map link, ports whose name or
  description matches a pattern like `sfp*, *uplink*`, or ports you pick by hand on the devices it's
  scoped to. A narrower policy still wins over a fleet-wide one for its devices, so "all devices, every
  port" plus "core routers, uplinks only" gives the core routers just their uplink alerts.
- **Low-throughput alerts on a single interface, eg a VLAN (GitHub #11).** Low throughput could only
  watch a link, so a VLAN or any port not drawn as a link couldn't be alerted on. A low-throughput policy
  can now watch interfaces instead, picked with the same Interfaces setting (by pattern like `vlan*`, by
  hand, or linked ports). It fires when the interface's busier direction drops under the floor while
  its device is up. It won't let you pick every port, that would alert on every idle port you have.
- **Run the remote agent on a MikroTik router (GitHub #38, #49).** Releases now include a small
  agent-only container image (about 7 MB) for amd64, arm64 and armv7, attached as `docker save`
  tarballs that RouterOS 7 can import with `/container/add file=...`. A site's own router can host the
  agent Dude-style, no extra box needed. It's configured with the usual `MYMATE_*` env vars and keeps
  no state, so there's nothing to mount. Step by step setup is in `agent/ROUTEROS.md`. The RouterOS
  steps follow MikroTik's container docs and haven't been tried on real router hardware yet, so
  feedback is welcome. The same image runs on any Docker or podman host.
- **Ping source address per device (GitHub #11).** v1.4.0 only had the global `MYMATE_PING_SOURCE`, which
  applied to every device - the "per-device" wording there was wrong. Now you can set a ping source
  address on any device in its edit dialog, so eg a customer-facing router is pinged from its customer
  interface to prove that path reaches out. The global env var is still the default for devices that
  dont set one. The central sweep runs one fping per distinct source (still a single fping when nobody
  sets one). Agent-polled devices honour it too, the agent binds its ICMP socket to that address, so
  agents need updating for it to take effect (an older agent just ignores it and pings from its default
  route). A source that isnt a local address on the server/agent makes the ping fail, so it shows down.
- **Fibre optical Tx/Rx power, with an alert (GitHub #11).** SFP ports now show their optical receive and
  transmit power in dBm under the port in the device inspector's interface list. Read on the metrics poll
  from MikroTik, over the RouterOS API (`/interface/ethernet/monitor`) or over SNMP (MIKROTIK-MIB
  optical table). Other vendors can be added through the SNMP metrics profile in config when their optical
  table is keyed by ifIndex; none are wired in yet. New alert condition "Fibre optical power" fires per port
  when Rx or Tx goes below (or above) a dBm threshold you set, default Rx below -25 dBm, with the usual
  scoping and sustained-duration options. Pulling a module clears its reading. Agent-polled devices need
  the agent updated to report optical power; older agents keep working, they just don't send it.
- **The device page is live.** Port state, packet / error / discard rates and optical power update on the
  Ports tab, the port page and the map inspector's port list as they're polled, and a port going down
  flips its chip straight away. Uptime and per-processor load tick on the Overview, which also gets a
  Processors and a Storage card (storage refreshes whenever the metrics poll reads it). Normally only
  ports that are one end of a link are pushed live, to keep the websocket small on a big fleet; while a
  device page or the inspector has a device open, all of that device's ports are sent. When a device
  reboots the map pops "sw1 rebooted (was up 41d 3h)" (a batch of them becomes one "12 devices
  rebooted"), and an open device page adds it to its Events tab. Restricted operators only get their own
  devices, as with everything else live. Graphs on a live range keep refreshing once a minute as before.
- **Firmware upgrade history.** Every RouterOS upgrade attempt is now kept, not just the last one, with
  the version it went from and to, how long it took, who started it and whether it was part of a bulk
  run. The device page Events tab lists each one ("Upgraded 7.14 -> 7.15.2 (took 3m 3s)", "Upgrade
  failed: Did not come back online after reboot") and the Overview shows the last upgrade. The
  outcome each device already had is carried over when you update, so the history doesn't start empty.
  A run that died half way (worker killed mid reboot) gets closed off as interrupted when the next one
  starts.
- **Wireless stats for RouterOS 7 wifi (cAP ax, hAP ax2/ax3, wAP ax and friends).** Signal and client
  count now come from the new wifi registration table (7.13+) or wifiwave2 (7.12 and older) as well as
  the old wireless package, over the RouterOS API both centrally and from a remote agent. A CAPsMAN
  controller reports every client across its CAPs (wifi or legacy CAPsMAN), each station counted once.
  The wifi stack has no CCQ or SNR, so those stay blank rather than being guessed. Which menus a board
  has is worked out once per RouterOS version, so a normal poll doesn't try all of them. Over SNMP the
  MikroTik profile now also walks the wifi registration table (mtxrWifiRegistrationTable), which gives
  signal and clients on newer 7.x; wifiwave2 and wifi CAPsMAN clients still need the API.

### Changed
- **Graph PNG export includes the legend.** Exporting a device page graph as PNG now gives you the
  title, the device and time range, the chart and the min / avg / max / last / 95th table in one image
  at 2x, instead of just the lines.
- **Live port updates are smaller.** Each interface in the per-tick util update no longer repeats its
  device id and status, util is sent to two decimal places and bps as whole bits. A 48 port switch's
  frame is about 40% smaller on an ordinary tick (8.9 KB down to 5.4 KB), and the new port fields are
  only sent when they change.
- **`GET /api/devices` is now paginated (GitHub #22). API change.** It used to return the whole fleet
  in one go, which at ~25,000 devices was a 36 MB response that ran php-fpm out of memory. It now
  returns one page in Laravel's usual `data` / `links` / `meta` shape, 50 per page by default and at
  most 200 (`?per_page=`, `?page=`). You can search with `?q=` (name, IP, vendor, model), filter with
  `?status=`, `?device_type=`, `?poll_method=`, `?monitored=`, `?placed=`, `?map_id=`, `?ids[]=` and a
  few others, and sort with `?sort=name|status|mgmt_ip|last_change|vendor|model` (prefix `-` to
  reverse; `status` puts down first). `?fields=summary` gives a lean row for pickers. **If you have a
  script that reads `/api/devices`, it now only sees the first 50 devices** - walk `meta.last_page` or
  follow `links.next` to get the rest. New alongside it: `GET /api/devices/stats` (up/down/unknown and
  paused counts) and `GET /api/maps/{id}/devices` (every device on one map). `GET /api/devices/{id}`
  was already there and now also resolves coordinates inherited from the uplink chain.
- **The console no longer loads every device up front (GitHub #22).** Each screen asks for what it
  shows: the map pulls only the devices on the open map, the device panel fetches the one you clicked,
  the header counts come from the new stats endpoint, and the Devices page searches, filters, sorts and
  pages on the server (50 at a time), so it stays quick at tens of thousands of devices. The parent,
  far-end-of-link, graph, sensor test and alert "specific devices" pickers are now search-as-you-type,
  as are the map's "add a device" palette and the Upgrades and Backups lists (with "show more"). The
  geo overlay draws from the compact geo feed and lists unplaced devices 200 at a time. Live status,
  latency and CPU/memory updates reach all of these the same as before.
- **Map links show traffic both ways (GitHub #22).** The label on a link used to show only the busier
  direction. It now shows each direction's rate with a small arrow pointing the way that traffic is
  going along the wire (so you can read tx and rx at a glance whichever way the cards are laid out),
  followed by the link speed and utilisation. Same on the geo map and the wallboard.
- **"Sustained for" is on every alert condition it applies to (GitHub #22).** The delay was only in the
  form for device down, high utilisation and high metric, though the engine already honoured it for
  everything. It's now there for interface down, low throughput, service probes and remote agents too.
  Set it to a couple of minutes on an interface-down policy and a flapping port stops sending you
  down/up pairs, it has to stay down that long before you hear about it.

### Fixed
- **Live views clear values that go away.** A port rate that stops (a counter reset) or an SFP that is
  pulled now clears on an open device page or inspector straight away, instead of showing the last
  value until the page is reloaded. The Ports tab's Errors column is also live now (errors plus discards
  per second), rather than the last hour's history.
- **A wired MikroTik polled over the API no longer shows 1 wireless client.** The "no such command"
  reply for a missing wireless menu was being counted as a registration table row.
- **No traffic spike when a switch's 64-bit counters drop out for a poll.** A v2c device that briefly
  stopped answering the 64-bit octet counters fell back to the 32-bit ones, and the tick they came back
  compared a 32-bit reading against a 64-bit one and drew a spike of tens of Gbps. The poller now
  remembers which width it read last and skips the rate for that one tick.
- **Large maps load device photos once per model, not once per device.** A map with 500 of the same
  MikroTik made 500 separate photo requests; they now share one cached image per model (the wallboard
  too). Opening a map with many cross-map links also no longer runs two database queries per link.
- **Large fleets: maps no longer download every link, and the geo map loads fast (GitHub #22).** The
  map, geo map and device panel used to fetch every link in the install with its interface data, which
  at 25k devices is the next payload that falls over after the device list. They now ask only for the
  links on the map being viewed, or touching the device being looked at. `GET /api/links` still returns
  everything when called with no filter, and takes `?map_id=` or `?device_id=`. The geo map's device
  feed went from 2.3s and 270 MB of server memory to about 140ms and 46 MB at 25k devices.
- **Graph axes no longer read "250 undefined" on an empty or near-zero traffic chart.** Rates under
  1 bps picked a unit that doesn't exist. Showed up on every device page graph while it loaded.
- **Asymmetric links show both speeds.** A 500/50 radio link used to label itself "/500M" and then show
  the upload direction at several hundred percent. The label now reads "/500M/50M", in the same order as
  the direction arrows.
- **Demo: devices sit around Brisbane and show as live.** The demo network now has real coordinates
  (so the geo map, geo playback and "Use SNMP location" all have something to show), the header counts
  and geo map include its devices instead of reading 0 up / 0 down, and the simulated traffic on the
  asymmetric radio link stays within its 50M upload.
- **SNMPv1 devices get traffic and packet graphs (airOS and other v1-only gear).** v1 can't carry the
  64-bit counters we read, so a v1 device showed no traffic and no packets at all. It now reads the
  32-bit ifTable counters instead (ifInOctets / ifOutOctets, and unicast + non-unicast packets), with the
  counter wrap handled so a busy port doesn't lose a sample every few minutes. A v2c or v3 port that
  doesn't answer the 64-bit packet counters falls back the same way. Works centrally and from a remote
  agent (update the agent to pick it up).
- **Remote agents collect wireless RF.** Devices polled by an agent now get signal, SNR, CCQ and the
  client count like centrally polled ones: the vendor SNMP OIDs (MikroTik, Ubiquiti airMAX, Cambium ePMP)
  and the RouterOS wireless registration table. They land on the map tile, the device page Wireless
  graphs and the history. Before this an agent-polled radio never showed any RF. Needs the updated agent,
  an older one keeps working and just leaves the RF alone.
- **Live cpu / memory / temperature on bigger fleets.** A metrics poll sent its whole shard as one
  websocket message, which past a few dozen devices was over Reverb's 10 KB limit and was dropped, so the
  map tiles only moved on a refetch. It's now split to fit, the same as the port updates. Agent-polled
  port updates are split the same way.
- **Large fleets: header counts, the map inspector and the Devices page work again (GitHub #22).** On a
  network of ~25,000 devices the header showed "0 up / 0 down", clicking a device on the map did nothing
  and the Devices page hung the tab, all because the one fleet-wide device request never finished. See
  the paginated `/api/devices` change above.
- **A public wallboard link no longer hands out links that leave the shared map.** A link with only one
  end on the map was included in the wallboard's link data even though it was never drawn, which gave an
  anonymous viewer the far device's id and that port's name and traffic. Only links with both ends on the
  shared map are sent now.
- **Saving a device no longer turns its SNMP-placed pin into a manual one (GitHub #22).** The device
  editors send the coordinates back on every save, which marked the location manual even when nothing
  about it changed, so a simple rename stopped the SNMP location from ever moving the device again. Only
  an actual change of coordinates counts as a manual pin now.
- **Device total throughput on 24h and longer charts was inflated.** The inspector's device-wide chart
  summed every sample in a bucket, so once a bucket held several polls per interface (anything past
  about an hour) the total was multiplied by the number of polls in it. It now averages each interface
  over the bucket and then adds them up.
- **Restricted operators no longer receive live updates for devices outside their maps.** The live
  map's websocket channel carried the whole fleet and let any signed-in user subscribe, so a
  map-restricted operator (per-user or through a group) was sent live status, traffic and metrics for
  devices they can't otherwise see - hidden by the UI, but readable off the socket. The shared channel
  is now for unrestricted operators only, and a restricted operator gets their own channel carrying
  just their devices. Nothing to configure; their live map works as before.
- **A device found by an agent's discovery sweep is now polled by that agent.** Discovery candidates
  never recorded which agent found them, so approving one created a *central* device the server usually
  had no route to (it sits on the remote site's network) and it just showed down. Candidates now carry
  their agent, approving one assigns the device to it, and the discovery queue shows "via agent X".
  Existing queued candidates are matched to their agent by subnet on upgrade. Devices already approved
  this way keep their current setting - set the Agent on them if they're showing down.
- **Docker images now bundle the intended backup engine (GitHub #41).** The image cloned rusted's moving
  `main` in a cached build layer, so every 1.7.x Docker image silently shipped an old engine without
  the MikroTik exec-channel fix, and MikroTik backups kept failing with "captured empty configuration"
  on Docker even though the .deb/LXC were fine. The Docker build and `build-rusted.sh` now clone one
  pinned rusted release (`deploy/rusted/VERSION`), so all three packages bundle the same engine and
  bumping the pin always rebuilds it. (1.8.0's image happened to pick up a fresh clone and is unaffected.)
- **Site markers on the geo map no longer time out on a large fleet (GitHub #47).** `devices.site_id`
  was a constrained foreign key with no index, and Postgres does not index those for you, so the
  per-site device and down counts behind `GET /api/sites` scanned the whole devices table once per
  site. On a 25,423-device, 2,722-site fleet that was 61 s per call, tripping a 120 s reverse-proxy
  timeout about two thirds of the time and leaving the map empty after login. A `(site_id, status)`
  index covers both counts and takes the same call to 0.2 s.
- **A burst of status flips no longer hammers the outage timeline (GitHub #47).** Every up/down flip
  invalidated the outage queries the moment it arrived. During weather a large fleet sees several
  hundred flips a minute, which turned each open browser tab into a ~100 req/s client of
  `/api/outages` - around 850k requests an hour from two tabs, starving php-fpm of the requests that
  actually draw the map. The refresh is now coalesced to at most one call per 5 s window, still
  trailing-edge so the last flip in a burst is reflected.
- **A parent loop can no longer be created (GitHub #45).** Setting a device's parent to one of its own
  downstream devices (A under B under A) is now refused with a clear message instead of being saved.
  A loop would quietly break alert suppression, upgrade ordering and inherited map coordinates.
- **Confirmation dialogs opened from the device inspector are no longer squeezed into it.** The
  inspector pane is a blurred, sliding panel, which trapped any dialog rendered inside it - so
  "Delete link" and the RouterOS upgrade confirmation appeared cramped into the 22rem column
  instead of centred on screen. They now centre properly, like every other dialog.
- **The map no longer draws a deleted device's links (GitHub #45).** Deleting a device removes its links
  and map placements in the database, but the map kept its edges and inter-map portals on screen until
  the next refresh. Both caches now refresh with the delete.
- **Remote agents running as root no longer mark down hosts as up.** When the agent can't get an
  unprivileged ping socket (typical as root in a container, or when `ping_group_range` excludes it) it
  falls back to a raw ICMP socket, and a raw socket sees every echo reply on the box. Any reply was
  taken as "mine", so while one host answered, every other ping running at the same time counted as
  up too, which also made discovery sweeps report phantom devices. Replies are now matched on sender,
  id and sequence. If the agent can't open any ICMP socket at all it now says so once in its log
  instead of quietly showing everything down.
- **Services no longer give up after a few fast crashes.** Supervisor's defaults (3 retries, 1s to
  count as started) turned a short startup failure, like the database not being ready yet, into a
  permanent FATAL until someone restarted it by hand. That's how the demo simulator stayed dead for
  five weeks (GitHub #48). The supervisor configs (`deploy/supervisor/` and the Docker image) now use
  `startsecs=10` and `startretries=1000`, so they keep retrying with a growing backoff. The packaged
  systemd units get `StartLimitIntervalSec=0` for the same reason. If you copied
  `deploy/supervisor/mymate.conf` into `/etc/supervisor/conf.d/`, copy it again and run
  `supervisorctl reread && supervisorctl update`.

## [1.8.0] - 2026-09-10

### Added
- **Add a device without putting it on a map (GitHub #43).** Both add-device forms (the Devices page and the
  map toolbar) gain a "Place on … map" checkbox, on by default. Untick it for gear you want
  monitored but not cluttering the canvas - a batch of client CPE, say. Adding from the map
  toolbar now places the device exactly once, on the map you're looking at (it used to also
  land a copy on the default map when that wasn't the active one).
- **Bulk "Remove from maps" on the Devices page (GitHub #43).** Select any devices and take them off every
  map in one go; they stay monitored and keep their links and history, and any of them can be
  re-added from a map's inspector. The list also gains an "Any map / On a map / Not on any map"
  filter and a "Not on any map" tag so hidden devices are easy to find. Note that an operator
  restricted to specific maps cannot see a device that is on no map at all.
- **Expandable health history (GitHub #43).** The inspector's Health section gets the same expand arrow as
  Total throughput: a large chart of one metric at a time - latency, loss, jitter, CPU, memory,
  temperature, signal, SNR, CCQ, wireless clients, OSPF neighbours - with a real labelled axis
  in that metric's unit and 1h to 30d ranges. Works for ping-only devices too.

### Fixed
- **Inspector icon sometimes blank.** Opening a non-MikroTik device (a Grandstream switch, say) straight after a
  MikroTik one left an empty box where the vendor mark or device icon belongs. The glyph now resets when the
  device under it changes, so the mark / icon always shows.
- **Group drags on the map now save every device (GitHub #44).** Selecting several devices and dragging them
  together only persisted the one under the cursor; the rest snapped back to their old spots on the
  next refresh, which looked like the map "forgetting" positions after a big batch of adds. All the
  dragged nodes (devices, portals, child maps and notes) now go up in one request, Tidy saves the
  whole layout in one request too, and a device dropped onto the canvas lands at its drop point in
  the same call that adds it - no follow-up save to race against a refresh. A failed save now shows a
  toast and reverts the nodes instead of silently disagreeing with the server, and a refresh mid-drag
  no longer bounces nodes back. Selection survives a canvas rebuild, so a group stays selected after
  you move it. Same one-node fix for group drags on the Geo map.
- **Dead portal stubs on the map (GitHub #43).** A link to a device that isn't on any map no longer draws a
  greyed-out "other map" portal that leads nowhere - on the canvas or the public wallboard. So
  hiding a client device from the map now actually hides it, link and all.

## [1.7.2] - 2026-08-30

### Added
- **Custom SNMP sensors: test an OID + show readings on the device face (GitHub #40).** The sensor
  form has a "Test OID" button that reads the OID against a chosen device (exactly as the poller
  will) so you can confirm it returns a value before saving. And a sensor can be flagged "Show on
  device face" to draw its current reading as a Dude-style label on the device's map card (e.g.
  "22°C Temp"); multiple face sensors stack on the card.

### Fixed
- **Link editing (GitHub #39).** A link's media type is now editable, not just settable at creation
  (the Edit tab of a link gained the media-type picker). And the link edit / add-link dialogs opened
  from the device inspector now render as a proper centred modal instead of being trapped inside the
  narrow inspector pane (they're portalled out past the pane's transform/blur).

### Changed
- **Backup failures now show why, on the Backups page.** A failed device lists the engine's actual
  message (e.g. "captured empty configuration") inline instead of just a red dot, and the reason is
  surfaced even when the backup engine reports the failure via an HTTP error status rather than in a
  200 body - so a device shows the specific cause rather than a generic failure.

## [1.7.1] - 2026-08-28

### Security
- **Fixed a passkey 2FA bypass (GitHub #42).** The enforcement gate allowlisted `passkeys.*`, which
  matched the register and delete routes as well as the verify ceremony, and registering a passkey
  marked the session verified. Together, someone who knew only an operator's password could log in,
  enrol their own authenticator to satisfy the gate, and delete the victim's passkey - defeating the
  second factor. The gate now only lets an unverified session reach the verify ceremony (always) and
  register a *first* passkey when the operator has none yet; an operator who already has a passkey
  must verify it, never mint a new one or delete one, until verified. Anyone with passkeys enabled
  (fleet-mandatory or opt-in 2FA) should update. Thanks to @appelboom for the report.

### Fixed
- Graph PNG export failed under the app's Content-Security-Policy (it rasterised through a `blob:`
  image, which `img-src` doesn't allow). It now loads through a `data:` URL instead. SVG and CSV
  export were unaffected.

## [1.7.0] - 2026-08-16

### Added
- **Graph styling.** Custom graphs can now be drawn as filled areas or stacked (same-scale series
  pile up to their combined total), each series takes its own line/fill colour and a custom name, and
  a colour mode chooses whether an interface's in + out share a colour (out dashed) or every series
  gets its own. Settings → Graphs sets the house default for fill/stacking/colour-mode plus a
  series-colour palette of any length (assigned in order, wrapping when a graph has more series than
  colours); graphs override those per-graph. Gridlines and the total line now use theme-aware ink,
  so they stay legible in light mode instead of washing out to invisible white.
- **Latency from remote agents.** Agents now measure round-trip time, loss and jitter (not just
  up/down) and the server folds them into the same trend + live tiles central polling uses, so a
  device monitored through an agent shows latency graphs like any other. Agent up/down also gets the
  same flap dampening as the central sweep. (Agents must be updated to the new build to report it.)
- **Agents page shows version + latency.** Settings → Agents now lists each agent's version and its
  current link latency (measured from the hub keepalive), with an "update" badge when an agent is
  behind the server version.
- **Map note styling.** Notes take a text colour, background colour and size (S/M/L) from a toolbar
  on the selected note. Their default colours are now theme-aware, so an unstyled note reads on the
  light theme instead of showing as invisible white-on-white.
- **Export a graph.** Any custom graph can be saved as a PNG or SVG image, or a CSV of its
  time/value points, from an export menu on the graph.

### Security
- Bumped guzzlehttp/guzzle (7.12.3 -> 7.15.3) and league/commonmark (2.8.2 -> 2.10.0) past a run of
  2026 CVEs. Both are transitive via Laravel, not app code; updated within Laravel's constraints.

## [1.6.1] - 2026-08-16

### Added
- **Passkeys (WebAuthn) with an optional mandatory mode.** Operators can register a passkey
  (fingerprint / face / security key) as a phishing-resistant second factor from Settings → Account.
  An admin can flip Settings → Security to require them fleet-wide: everyone without one is forced to
  enrol at their next action, and existing sessions are bounced (with a warning first, and a
  per-operator "exclude from mandatory passkey" for wallboard/kiosk accounts that can't do WebAuthn).
  API keys are never affected. Needs HTTPS (WebAuthn only runs on a secure origin).
- **Agent up/down alerting.** A new "Remote agent offline" alert condition fires when an agent stops
  heart-beating. Because its devices go dark when it does, their individual down alerts roll up into
  the one agent-down alert (gated on the existing suppress-dependent knob) - so you get one clear
  page naming how many devices are behind it, not a storm or a silent gap.
- **Dependency tidy + always-undoable layouts.** A new "Dependency (from selected)" tidy: pick a
  device and only its downstream branch is re-laid-out as a clean tree fanning south, with the
  selected device left exactly where it is and everything north/unrelated untouched - so you can add
  gear under a switch later and re-tidy just that branch. With nothing selected it tidies the whole
  map from the north-most device. Every tidy now snapshots the previous layout **server-side first**,
  so there's an **Undo tidy** button that rolls back from any browser - which is why the old "this
  can't be undone" confirmation is gone.
- **Links tidy themselves up (auto-attach).** A toolbar toggle lets a link's ends float to whichever
  side of each card faces the other, re-picking as you drag cards around, so the map stops looking
  like a plate of spaghetti. On by default. Flip it to "pinned" and you can drag a link's endpoint
  onto any side of a card to fix it there. Works for device links and the device-less overview links.
- **API reference on the demo site.** A full, interactive OpenAPI 3.1 reference (rendered with
  Scalar) covering the integration API - devices, interfaces, maps, links, sites, alerts, backups,
  graphs and more - with the bearer API-key auth documented. Served at `/api-docs`, surfaced only on
  the sales/demo instance and linked from its chrome; a real monitoring instance 404s it.

### Fixed
- **HTTPS setup no longer needs `sudo`.** The self-signed cert step shelled out via `sudo -u`, but
  `sudo` isn't a package dependency and is often absent on a minimal box - so it aborted mid-install
  (behind a generic "serving plain HTTP" warning) and left `APP_URL` on http, which in turn broke
  passkeys and secure cookies. It now drops privileges with `runuser` like the rest of the installer.
- **A dead session bounces to the login screen instead of erroring.** An expired session used to
  spray sticky red toasts from every in-flight request; now it drops cleanly to the login screen with
  a single "your session ended" notice.
- **Big maps stay responsive.** On a large map the device cards were re-rendering on every poll and
  util tick, so the canvas janked and clicks felt dead until stats settled. Only the cards that
  actually changed re-render now.
- **Graphs: latency overlaid on traffic keeps a sensible scale.** Adding a ping/probe latency series
  to an interface-throughput graph used to drop the axis to raw bits and flatten the latency line to
  zero. Traffic now drives the left axis in kbps/Mbps, and latency rides its own right-hand ms axis.
- **RouterOS upgrades: CHR fetches the right package.** A CHR reports its architecture as `x86_64`, so
  the cache tried `routeros-<v>-x86_64.npk`, which doesn't exist on MikroTik and 404'd. RouterOS 7
  serves x86 and CHR from a single arch-less `routeros-<v>.npk`; we now use that for both.
- **Backup engine auto-provisioning no longer fails as root.** The rusted provision script left a
  dangling `-u` when `$SUDO` was empty (running as root), so backup setup bailed with a shell error.
  It now drops to the app user with `runuser`. The engine was installed fine - only the wiring step
  was skipped.
- **Light mode: pale button/toggle text is readable.** The Cache button, the Discovery/Dashboard
  toggles, the icon picker and a few others used a light `-200` tint text that washed out on white;
  it's darkened in light mode now.
- **Sensors: the "walk a table" row no longer collapses.** Choosing the walk aggregation squeezed the
  mode select down to just its caret; the two selects now share the row evenly.

## [1.6.0] - 2026-08-15

### Added
- **Remote agents now do the whole job (GitHub #33).** An agent in a customer or out-of-band
  network no longer just relays pings - interface discovery, fact capture (vendor/model/serial/
  uptime), service probes and RouterOS device discovery all run *from* the agent and stream back
  over its outbound tunnel, so a device reachable only from the far side is monitored exactly like
  a central one. Assign a device to an agent on the device form and every poll type follows it.
- **Personal API keys.** Mint a bearer token from Settings for scripts, dashboards and
  integrations. The key authenticates as you through the same guard the web app uses, so it
  carries your exact access - an admin's key can write, a read-only operator's key stays
  read-only, a map-restricted operator's key only sees their maps. The token is shown once on
  creation; revoke it any time.
- **Light / dark mode toggle (GitHub #34).** A theme switch in the top bar, remembered across
  reloads, applied everywhere including the topology and wallboard canvases. Defaults to the
  dark theme you already had.
- **Sites: place a whole tower at once.** A site (tower, fiber cabinet, POP) carries coordinates
  once and every device at it inherits them on the geo map, so a few thousand devices on a few
  hundred towers no longer means dragging a few thousand pins. The site slots into the same
  coordinate resolution as uplink inheritance: own pin, else site, else uplink ancestor. Sites
  import from a plain CSV (`php artisan mymate:sites:import`) keyed on an `external_ref` from
  whatever inventory owns the truth, so a scheduled re-sync corrects coordinates in place;
  devices are placed either from an authoritative `mgmt_ip,external_ref` mapping or by snapping
  unplaced devices to the nearest site, and neither pass ever overwrites a placement an operator
  made by hand. Manage them at `/api/sites`, or assign one device from the device editor.
- **Geo map: the whole fleet renders smoothly.** Device markers now cluster into count-bubbles
  that split apart as you zoom, and the map has compact purpose-built feeds (`/geo/devices`,
  `/geo/backhauls`) so plotting a dot no longer means pulling the full multi-megabyte device
  payload.
- **Geo map: backhaul lines.** Site-to-site links (imported alongside sites) draw as solid fiber /
  dashed wireless lines under the markers, so the map shows the real backbone instead of leaving
  you to infer it.
- **Geo map: layer toggles.** Devices and backhauls each have a switch on the map, remembered
  across reloads (both start on).

### Changed
- **Settings moved to a tabbed layout.** The page had grown into one long scroll of stacked
  cards; each concern is now its own tab (Account, Engine, Mail, Backups, Credentials, Sensors,
  Operators, Agents, System). Read-only operators see just Account, the rosters and their API
  keys. Nothing was removed, only reorganised.
- **A map can set its own up/down ping interval.** Override the global cadence per map, so a
  latency-sensitive core map can poll faster than a large access map without changing the whole
  fleet.

### Fixed
- **`ping`/`mtr` are Recommends, not hard Depends.** They only power the Tools traceroute/ping,
  so a bare `dpkg -i` no longer fails when they're absent - it installs and those two tools are
  simply unavailable until added. `apt install ./mymate.deb` still pulls them automatically.
- **Interface descriptions show in the device inspector.** The operator-set port description
  (SNMP ifAlias / RouterOS comment) was captured, stored and searchable, but the inspector's
  interface list only ever rendered the port name, so all that context was invisible. It now
  shows under the port name when set.
- **Add/Edit device dialog is reachable on shorter screens.** The dialog had no height cap, so a
  tall device form (SNMP credential + location + icon grid + colours) ran off the bottom of the
  viewport with no way to scroll, leaving the Save button unreachable. It now caps at 85% of the
  screen height and scrolls. The link-history dialog got the same guard.
- **Graphs render in local time, not UTC (GitHub #36).** History timestamps came off the bucketed
  query without a zone marker, so charts plotted an hour axis several hours out from the wall
  clock the rest of the UI showed. They now convert to the browser's local time to match.
- **Light mode: the map and pale chips are readable.** The topology and wallboard canvases stayed
  black in light mode, muted body text was too faint on white, and the pale status chips
  (up/down counters, the Operational badge) washed out. The canvases now follow the theme, muted
  text was firmed up, and the chip text darkens on the light surface.
- **Alerts carry the device IP, and the global policy stops double-notifying.** A device covered
  by both a per-map policy and the catch-all global policy fired two notifications per event; the
  global policy now yields to a more specific one. Alert payloads also include the management IP
  so a notification says which box, not just its name.
- **Map: device up/down toasts no longer pile up.** Down toasts were sticky (meant for error
  messages), so a flapping device stacked a fresh "X is down" notification every cycle and the
  pile grew for as long as the page stayed open. Status toasts now auto-dismiss after 10 seconds,
  a repeat flip from the same device replaces its existing toast instead of adding another, and
  the stack is capped at six with the oldest dropped first. Error toasts still stay until
  dismissed.
- **Outages timeline refreshes the instant a device flips**, instead of waiting for the next
  periodic refetch to show the change.
- **RouterOS reads a port's up/down state before its throughput**, so a port that's down is
  reported down even when the throughput read for it fails.
- **The package pulls in `ping` and `mtr`** so the Tools page (and path trace) work on a clean
  install without a manual apt step.

## [1.5.0] - 2026-08-09

### Added
- **Tools page: standalone network diagnostics.** A new Tools page in the nav with six utilities
  that run from the My Mate server, aimed at a target you type rather than a monitored device:
  ping, traceroute (MTR), an IPv4 subnet scan (a live-host sweep that adds reverse DNS, a NetBIOS
  name/MAC, and an optional port scan per host), a port map (TCP connect scan of a target), an
  IPv4/IPv6 subnet calculator, and a bgp.tools lookup (origin AS, name and covering prefix for an
  IP or ASN). The scanning tools are pure PHP plus the fping already on the box - no nmap or other
  new dependencies - and they stream results live with a Stop button; navigating away cancels the
  run. Available to every operator as read-only diagnostics, and they share the isolated `trace`
  Horizon queue so a scan never delays a ping or poll sweep.
- **Graphs page: custom multi-interface charts (GitHub #28).** A new Graphs page where you build
  and save charts plotting any number of interfaces together - inbound and/or outbound - with an
  optional combined total line, over a selectable time range, as throughput or utilisation. Handy
  for watching several internet links and their combined usage on one chart.
- **Live path trace to a device.** A Trace button on the device inspector runs an MTR-style trace
  from the My Mate server to the device's management IP and fills a live hop table - loss %,
  probes sent, last/avg/best/worst/stdev latency, reverse-DNS names, colour-coded loss and a
  latency bar - updating once a second until it finishes or you stop it. It answers "where does
  it break?", not just "is it down?". Every operator can run one (read-only accounts included):
  the target is always the device's own IP, so there is nothing to point somewhere else. Traces
  run on their own `trace` Horizon queue, so a long one never delays a ping or poll sweep, and
  closing the modal kills the mtr process. Needs the `mtr` binary on the box (Debian:
  `apt-get install mtr-tiny`); the Docker image ships it.
- **Granular access: restrict operators to specific maps (GitHub #28).** On top of the admin /
  read-only split, an operator can now be marked "restricted" and granted specific maps. They then
  see only those maps (and their sub-maps) and the devices and links on them - everything else,
  including the fleet-wide tools, is hidden. Set it per operator under Settings -> Operators. Useful
  for giving a customer or a colleague a limited view without exposing the rest of the network.
  Admins and ordinary viewers are unaffected, and nobody is restricted by default.
- **Service probes: HTTP/TCP checks for non-SNMP devices (GitHub #19).** My Mate's take on The
  Dude's custom probes. Attach an HTTP(S) or TCP check to a device to monitor a service that speaks
  neither SNMP nor the RouterOS API - a web UI, an API endpoint, a port. HTTP probes decide up/down
  from the status code (ranges/lists/`2xx` wildcards) and an optional body keyword, time the round
  trip, and for HTTPS also report the TLS certificate expiry (so a probe doubles as a cert watch).
  TCP probes just open the port. Probes run on the poll loop with the same flap dampening as ping,
  keep a latency/status history, and feed a new "service probe down" alert condition. Managed from
  the device inspector, with a run-now test button.
- **Geo map: devices inherit their uplink's location (GitHub #21).** A device with no coordinates
  of its own now falls back to the nearest ancestor up its uplink (parent) chain, so CPE behind a
  placed tower or AP appear on the geographic map automatically without geocoding every endpoint.
- **Sales demo: charts are full from the first click.** `mymate:demo --seed` now backfills 24 hours
  of per-minute history for every mock device - throughput, CPU/memory/temperature, and ping
  latency/loss/jitter - so the device inspector never shows "No history yet" on the demo. The
  backfill uses the same generators as the live simulator (both keyed on wall-clock time), so the
  simulator's live samples continue the backfilled series without a visible seam.
- **Sales demo: synthetic ping data.** The simulator now records latency/loss/jitter each tick
  (down devices report 100% loss and no RTT, mirroring the real ping loop), so the inspector's
  Latency and Loss sparklines are populated and live-update. See [deploy/demo/README.md](deploy/demo/README.md).

### Fixed
- **Trace now shows the first hop.** mtr's raw output numbers hops from zero, and index 0 is the
  first real hop (the local gateway), not the source - the parser was dropping it, so both the
  device trace and the new Tools traceroute started at the second hop. The first hop is now kept,
  and hops are numbered from 1 like traceroute.
- **Redis no longer grows until it gets OOM-killed on large fleets.** The live map updates
  (interface load, device metrics, up/down, latency) were queued for delivery; on a big fleet the
  per-tick stream out-ran the worker draining it and piled up in Redis until the kernel killed
  `redis-server` and took monitoring down with it. These ephemeral updates now broadcast inline, so
  they never touch the queue - a delayed frame is stale anyway. As a backstop the packaged installs
  now cap Redis memory (`maxmemory` at 40% of RAM, `allkeys-lru`), and Horizon keeps far less
  completed-job history and ignores the routine poll jobs entirely. Nothing here is durable, so the
  cap and the shorter history are safe. Apply the cap to an existing box now with
  `redis-cli CONFIG SET maxmemory <~40% of RAM>` and `redis-cli CONFIG SET maxmemory-policy allkeys-lru`.
- **Ping monitoring survives the sharding upgrade.** After deploying the sharded ping sweep
  (1.4.0), a still-running pre-upgrade dispatcher (`mymate:loop`) kept queueing old-format
  sweep jobs whose payloads lack the new shard fields - deserialisation skips the constructor,
  so every sweep crashed on an uninitialised property and up/down status, live latency, and
  ping history all silently froze until the daemons were restarted. Old-format jobs now fall
  back to a whole-fleet sweep. (As always, restart `mymate-loop`/Horizon after upgrading.)
- **Sharded sweeps record complete latency history.** With `ping.shards` > 1, the latency
  history write-throttle was global, so only the first shard to sweep each interval recorded
  history - devices in other shards got sparse, random samples. The throttle is now per shard.
- **Dropdown options are readable on a light-mode OS.** Every native select popup (Add device's
  poll method/type/agent, list filters, settings, and so on) could render as a white list with
  invisible white text when the browser/OS runs in light mode - the options inherited the app's
  translucent control background, which popup surfaces can't composite. Options now get an
  explicit solid dark surface, app-wide.
- **Geo map no longer opens on an empty world view.** On the first visit, the geographic map
  could show a fully zoomed-out world with no device pins (working only on the second open):
  the Leaflet map is created once the map config loads, but the pin-drawing and
  fit-to-devices steps only reacted to the device list - which was usually already cached -
  so they had run (and done nothing) before the map existed. They now also re-run when the
  map is created, so the first open drops the pins and zooms to them like every later open.
- **Sales demo: history no longer silently goes stale.** The demo simulator created history
  partitions only once at startup, so once the daemon outlived the create-ahead window (a few
  days) every history insert failed silently and the charts froze. History inserts now roll the
  partitions forward and retry when they hit a missing partition, so a long-running simulator
  keeps recording indefinitely.

## [1.4.0] - 2026-07-24

### Added
- **Anonymous wallboard links (GitHub #15).** Share a map's live wallboard as a read-only, no-login
  link for a NOC screen or a status page. On any map, open the map menu and pick "Share wallboard"
  to mint an unguessable link; turn it off or remove it to revoke access at any time. The public
  view is read-only, polls for live status and link load, and never shows management addresses or
  credentials - only what the map draws.
- **Windows remote agent (GitHub #14).** The agent now builds for Windows (amd64 / arm64) and can
  install itself as a Windows service: `mymate-agent.exe install --url ... --token ...` registers
  and starts it (auto-start, restart on failure), with `start` / `stop` / `status` / `uninstall`
  to manage it. Same single static binary, same outbound-only model. Config is read from the
  environment or a file the installer writes, so Linux/macOS behaviour is unchanged.
- **Geographic map mode (GitHub #11).** Toggle a map into geographic mode and your own device
  nodes sit over a real map background, positioned by each device's coordinates - set them from an
  address or by dragging on the map, or auto-filled from an SNMP location. Devices sharing a spot
  collapse into one stack node so a site doesn't turn into a pile of overlapping cards.
- **OSPF neighbours and link cost (GitHub #11).** Device tiles show the OSPF full-neighbour count,
  and links show the OSPF cost out of each end - read over the RouterOS API, including for MikroTiks
  that are otherwise polled over SNMP (attach a RouterOS API credential).
- **Export and import a map (GitHub #11).** Save a map's layout to a JSON file and import it back,
  to move a map between instances or keep a copy.
- **Free-text notes and labels on maps (GitHub #11).** Drop a note anywhere on a map to annotate it;
  colour it and drag it into place.
- **Real device links between child maps on an overview (GitHub #9).** An overview map can now show
  the actual device links that cross between the sub-maps placed on it, aggregated per pair and
  toggleable, so you can see the real wiring without a tangle.
- **More alerting and map detail (GitHub #10, #11).** Per-interface "port down" alerts, a
  low-throughput alert, link port-speed shown on the map, a per-device ping source address, a map
  breadcrumb for nested maps, and a custom sensor that can walk an SNMP table and reduce it to one
  value.

### Changed
- **Redis runs with persistence off (GitHub #16).** My Mate uses Redis only as a transient broker
  (queues, cache, broadcasting), so the packaged installs now disable RDB snapshots and AOF and
  never block writes on a failed save. This avoids the stock-Redis behaviour that, on large fleets,
  filled the disk with the RDB dump and spiked memory via `redis-check-rdb`. Applies to the
  `.deb`, LXC and Docker Compose; nothing of record lives in Redis, so there's no data to lose.
- Added [REQUIREMENTS.md](REQUIREMENTS.md) with CPU/RAM/disk sizing guidance and how history
  retention bounds disk use.

### Fixed
- Overview maps: child-map nodes can be detached from a canvas, and the empty-state and add-map
  flash were cleaned up.
- Geographic mode: dragging a device no longer zooms the map out, and fit-to-bounds no longer
  over-zooms when devices are close together.
- Removed a stray backslash that showed literally in a few UI strings.

## [1.3.0] - 2026-07-16

### Added
- **Overview maps: child-map nodes and manual links (GitHub #9).** Place a map as a node on
  another map (Add map on the toolbar), double-click it to drill in, and draw links between
  those map-nodes to build a top-level topology - no device or interface needed. Nesting is
  cycle-guarded, nodes drag to reposition, and links drag to remove.
- **Links can be tagged by media type.** Fiber / Ethernet / Wireless / Other, styled on the
  map so link types read at a glance - manual overview links colour by medium, and device
  links keep their load colour but pick up the medium's line style (wireless dashes). Set it
  when creating a link, or click an overview link to change it.
- **Remote agents now report CPU / memory / temperature.** A device polled through a remote
  agent previously showed no resource metrics; the agent now reads cpu/mem/temp (SNMP by the
  same per-vendor OID profile the central poller uses, or the RouterOS API) and reports them
  back, so agent-monitored devices get the same tiles and history as centrally-polled ones.
- **Remote agents support SNMPv3.** The agent now authenticates with the full v3 USM parameter
  set (user, auth + privacy protocols/passphrases) for both polling and discovery, not just a
  v1/v2c community - matching the central poller.
- **Internet/upstream card shows latency, not load.** An internet device now displays its
  ping latency (and a packet-loss badge) instead of a load/cpu/mem tile, coloured by a
  per-device quality band you set in the device editor - green at or below the "good"
  threshold, red at or above the "bad" one, amber in between (defaults 30ms / 150ms).
  Latency updates live on the map as sweeps run.
- **Discovery probes SNMP, RouterOS and SSH per host.** A responding host is now tried
  against all three credential types in one pass, so both its poll credential (SNMP or
  RouterOS) and a matching SSH credential (for config backups) are linked when you approve
  it. A host that only matches SSH becomes a ping-only device with backups configured.
- **Credential tags in the review queue.** Each discovered host shows a tag for every
  credential that authenticated against it (SNMP / RouterOS / SSH, named), so you can see
  at a glance what it'll be polled and backed up with before approving it.
- **Live scan-progress on the discovery page.** A sweep in progress now shows a banner with
  an animated progress bar and the subnet(s) being scanned - for scheduled scans too, not
  just ones you kicked off - so it's obvious discovery is working while devices trickle in.
- **Remote-agent scans stream live progress.** The agent now reports a sweep as it runs
  (hosts pinged so far / total, and responders identified so far) instead of only at the end,
  so the discovery page shows a real progress bar and a live "found" count for agent scans -
  and the loop no longer stacks overlapping sweeps of the same subnet.
- **Remote agent as a `.deb`.**
- **Custom device icon and colour.** Edit a device to pick its map glyph from a set of
  role icons (router, switch, AP, dish, server, firewall, camera, NVR, and more) and tint
  it any colour - or leave it on Auto to keep the vendor/type icon. The chosen icon now
  shows identically on the map node and in the inspector header.

### Changed
- **Links with no known speed default to 1 Gbps.** When neither end of a link reports an
  interface speed (e.g. RouterOS returns 0 for ifSpeed over SNMP), the link now assumes a 1G
  circuit so it still colours by load instead of staying neutral grey. A per-link bandwidth
  override always wins, and ping-only links (no interface either end) stay neutral.

### Fixed
- **MikroTik product photos show again (model parsed from modern sysDescr).** Newer RouterOS
  reports its board name with the version appended ("RouterOS RB5009UPr+S+ 7.23.2 (stable)"),
  which the model parser's end-anchored pattern didn't match - so the model came back empty,
  the product-photo lookup had nothing to resolve, and the card fell back to the "MT" monogram.
  The board name is now read regardless of a trailing version, and a modelless build's bare
  version is no longer mistaken for a model. The map glyph also retries a freshly-fetched photo
  a few times so it appears without a page reload. (Modelless CHR virtual routers still show the
  MikroTik monogram - there's no product image for them.)
- **CPU / memory now read over SNMP for wired devices.** A device answering "no such object"
  for an OID it doesn't implement (e.g. a wired router or switch queried for a wireless-only
  signal OID) was treated as a total poll failure, so its cpu/mem/temp came back blank even
  though they were readable. Such an absent OID is now handled per-metric, so each metric is
  read independently as intended. Genuine transport failures (timeout/filtered) still isolate
  the device. Also fixed MikroTik temperature reading 10x too high (it's reported in tenths
  of a degree).
- **Links attach to the sides you drew them from.** Dragging a link now binds each end to
  the exact handle you started and finished on (e.g. bottom-to-top) instead of always
  springing the "from" end to the top of the node. Links drawn the old way, or via the Add
  link dialog, still auto-float to whichever sides face each other.
- **Remote-agent connections stay up, and offline is detected fast.** The hub sends a WebSocket
  keepalive ping to each connected agent every 30s (and the `/agent` proxy read timeout was
  raised to an hour), so a quiet link is no longer dropped by nginx or a stateful firewall.
  Each ping/pong refreshes the agent's heartbeat, and a reaper marks an agent offline if it goes
  silent for 90s - so a blackholed link (no TCP close) flips offline within ~a minute instead of
  looking online until the proxy timeout, and job dispatch/UI never treat a gone agent as live.
- **Discovery scans now find every responder.** Two bugs meant hosts that clearly respond
  (e.g. routers on `.253`/`.254`) were missed: fping was resolved via `PATH`, so a
  web-request context whose `PATH` omitted `/usr/local/sbin` couldn't find it and every
  sweep came back empty (now resolved by absolute path); and a `/24` sweep could exceed the
  scan job's timeout while probing serially, so late addresses were never reached (probing
  now runs within a time budget and defers the rest to the next sweep instead of timing out). The agent now ships as a Debian package (amd64 / arm64 /
  armhf) that asks for the server URL and agent token during install, writes the config,
  and sets up a hardened systemd service - `sudo apt install ./mymate-agent_<ver>_<arch>.deb`.
  Change it later with `dpkg-reconfigure mymate-agent`. Built and attached to releases by CI.

## [1.2.0] - 2026-07-15

### Added
- **SNMPv3.** Credentials can now use SNMPv3 (USM) alongside v1/v2c: pick a security
  level (noAuthNoPriv / authNoPriv / authPriv), an auth protocol (MD5, SHA, SHA-2) and
  a privacy protocol (DES, AES), with the passphrases stored encrypted. Central polling,
  discovery, device facts and custom sensors all authenticate with v3 where configured.
- **Add & edit devices from the map.** An Add device button on the map toolbar creates a
  device and drops it on the current map; the inspector gains an Edit device options
  dialog (name, IP, poll method, credential, type, and a monitoring on/off toggle) - no
  more round-trip to the Devices page.
- **Generic internet / uplink object.** Add a placeholder upstream node from the map
  (ping-only, defaults to pinging 1.1.1.1) and link a device's uplink interface back to
  it - so you can monitor an uplink even when the upstream device or port was never
  discovered.
- **Factory reset.** A clean-slate reset (the `mymate:factory-reset` command and an
  admin-only, password-confirmed Danger zone in Settings) wipes all monitoring data -
  devices, maps, credentials, history, everything - and keeps only admin accounts.
- **Cross-map links.** Link a device to any other device, including one on a different
  map, from the inspector's Add link button - search for the far end by name or IP,
  bind each interface, done. The link shows as a portal on each map where only one end
  is present. Previously links could only be drawn by dragging two devices together on
  the same map.
- **RouterOS upgrades: choose a version + package mirror.** Pick a specific RouterOS
  version (from the release channels or typed in) instead of only "latest", and
  choose where each router pulls the package from - straight from MikroTik, or from a
  local mirror. My Mate downloads the per-arch `.npk` once, caches it (served to
  routers over an unguessable token URL), and keeps it for 90 days (configurable,
  with manual delete). The chosen version is fetched onto the device and verified
  before it reboots. Managed on the Upgrades page.
- **Map restyle + device icons.** The topology map got a visual pass: a selected
  device now clearly stands out (emerald ring, halo, lift) and its links come forward
  while the rest fade back; a "blueprint" grid replaces the stock dot field; and a
  bespoke zoom/fit control cluster replaces the default one. Device tiles now show the
  real MikroTik product photo for the model - fetched from MikroTik and cached locally
  the first time that model is seen - falling back to a clean drawn family icon
  (router / switch / AP / dish / server) for everything else.
- **Latency, jitter and packet-loss monitoring.** The ping sweep now records
  round-trip time and loss per device (live values + history), charted in the
  device inspector's Health section - shown for ping-only devices too. High-metric
  alert rules gained latency and loss thresholds.
- **Maintenance windows.** Schedule a span (with a device scope) during which alerts
  are suppressed for the in-scope devices, so planned work doesn't page anyone - no
  false alarms while it's on, and no false recovery when it ends. Managed on the
  Alerts screen.
- **Alert acknowledgement** and **more notification channels.** Mark a fired alert
  as handled (recording who/when); and deliver via a generic Webhook, Discord,
  Telegram or PagerDuty in addition to email/Slack/Teams/Messenger.
- **Wireless / RF metrics.** Signal strength, SNR, connection quality and client
  count for wireless gear, in the Health section and pushed live to the map. Read
  over the RouterOS API (MikroTik) and over SNMP for **Ubiquiti airMAX** (signal /
  CCQ / client count) and **Cambium ePMP** (RSSI / SNR / connected-SM count) - each
  profile handles both AP mode (averaged across associated stations) and station/CPE
  mode. Vendor SNMP RF profiles are extensible via config.
- **Custom SNMP sensors.** Define your own OIDs to poll and graph (interface errors,
  PoE draw, UPS charge, a probe - anything the gear exposes), scoped to devices,
  with the value shown in the inspector. Managed in Settings.
- **SSH private keys on credentials.** An SSH credential can now authenticate with a
  pasted private key instead of (or alongside) a password. Stored encrypted, never
  returned.
- Alert rules for **failed config backups** and **high device metrics** (CPU,
  memory or temperature over a threshold). Both support the same targeting
  (all / device type / map / specific devices), sustained-duration gate and
  recovery notifications as the existing rules; high-metric ignores stale readings
  so a device that stopped reporting doesn't alert on a frozen value.
- The Dude import screen now has an **extraction time limit** control, so a very
  large `dude.db` (lots of chart history) can be given more time to reverse-engineer
  instead of being cut off. Also available on the CLI as `--extract-timeout`. (#3)
- **System status** panel in Settings: at-a-glance health for the database, Redis,
  background workers, the polling loop, the WebSocket server and the backup engine -
  so "why isn't X working?" is self-diagnosable.
- **Guided upgrade**: when a newer release is out, Settings now shows the release
  notes and the exact upgrade command for each install type (package, Docker, LXC),
  not just a "an update is available" note.
- The import screen shows the maximum upload size and checks the file before it
  uploads - an oversized `dude.db` is caught instantly (with the CLI import
  suggested) instead of failing after a long transfer, and very large files get a
  nudge toward the more reliable CLI import.

### Changed
- **Graceful upgrades.** The Debian package and Docker image now clear stale compiled
  caches (config/views/events) and always run migrations before restarting the
  workers, so new code never meets an old schema. The package also holds the console
  in maintenance mode during the migration and comes back up automatically. Added an
  Upgrading section to the README covering all three installs (LXC = install the new
  `.deb` into the container).
- The default upload size limit for a `dude.db` is now 4 GB (was 512 MB), across the
  app, nginx and PHP, so even the largest databases upload without tuning. Imports
  also get a generous whole-job time budget so a big history import isn't killed
  part-way through. (#3)
- Error notifications now wrap to show the full message and stay until dismissed,
  instead of being truncated to one line and disappearing after a few seconds (you
  couldn't read long errors like the import size message). (#3)
- The installer and first-boot now detect the machine's reachable IP via its default
  route when setting `APP_URL`, rather than the first `hostname -I` entry (which can
  be a secondary interface).
- Mobile: the console feels more app-like on phones and tablets - the page no longer
  rubber-bands or pull-to-refreshes when you drag the map, taps don't flash or
  double-tap-zoom, text doesn't inflate on rotation, and the chrome now respects
  device safe areas (notch / home indicator). Builds on the existing responsive
  layout (drawer navigation, off-canvas device inspector).

### Fixed
- The Dude import now brings in links the operator drew but wasn't bandwidth-monitoring.
  Previously only monitored links were imported; plain topology lines (which have no
  monitored-link object in the Dude DB) were dropped, so maps came in missing links. They
  now import as plain device-to-device links, skipping any pair a monitored link covers.
- The device LOAD tile no longer shows a dash when interface speed is unknown: it now
  falls back to the busiest interface's absolute throughput (e.g. 5.0M, 1.2G). The
  percentage form needs a known link speed, which RouterOS virtual interfaces and any
  port with no negotiated rate don't report.
- Device product photos now show reliably: SNMP model capture no longer stores raw board
  ids (like `0x0002`) that can't map to a product page, the map glyph skips the lookup
  for unresolvable models, and the icon cache is written world-readable so a packaged
  install's web user can serve it.
- The map list scrolls when it's longer than the screen (previously it just ran off the
  bottom with no way to reach the maps below).
- Native dropdowns and number inputs in the credential and device forms no longer render
  white-on-white in dark mode.
- The latest-config viewer opens as a full-window modal instead of being trapped inside
  the inspector sidebar.
- The Settings "System status" panel no longer reports the polling loop as stopped
  right after an upgrade: it falls back to recent polling activity when the loop's
  heartbeat is stale (the long-running loop process may not have restarted yet).
- Login on an LXC/VM would flash the first screen and bounce straight back to the
  login page when the instance was reached by an address that wasn't baked into
  `SANCTUM_STATEFUL_DOMAINS` at first boot (a changed/DHCP IP, a hostname or DNS
  name). The app is served same-origin, so it now trusts the address the browser
  actually uses for cookie auth - no `.env` editing needed. (#4)
- Docker: `dude.db` uploads through the browser were capped at PHP's 2 MB default
  (the image had no upload override). The image now allows the full 4 GB.

## [1.1.1] - 2026-07-13

### Fixed
- RouterOS device metrics (CPU / memory / temperature) and device facts
  (vendor / model / uptime) are captured over the API again. The API calls were
  missing the `/print` action, which real RouterOS rejects with "no such command",
  so every MikroTik silently reported nothing in 1.1.0. SNMP devices were not
  affected.

## [1.1.0] - 2026-07-13

### Added
- Device resource metrics: CPU, memory and temperature per device, over SNMP
  (per-vendor OID profiles) or the RouterOS API. Shown on the map tiles and the
  device list, with history charts in the inspector.
- Rolling firmware upgrades page: pick devices, get a dependency-ordered plan
  (furthest-downstream first, with the topology shown), reorder it by hand, then
  run it one device at a time - each upgrade waits for the previous device to come
  back online so a reboot never cuts the path.
- Backups page: set an automatic backup schedule, browse every stored config
  version from the git-backed store, and diff any two versions.
- The config backup engine (Rusted) is now bundled and auto-provisioned by the
  `.deb`, Proxmox LXC and Docker installs, so device backups work out of the box.
- Per-device SSH credentials, separate from the SNMP / RouterOS polling credential.
- MikroTik key-based SSH bootstrap: install a generated SSH key on a device over
  the RouterOS API, then back it up over SSH (RouterOS won't hand its config back
  over the API).
- A full device edit dialog (name, IP, poll method, credential, type, parent) with
  an enable/disable-monitoring toggle, and a `mymate:user:admin` command to grant
  or revoke admin from the CLI.
- Credential picker on the add-device form and the inspector, so an SNMP/RouterOS
  device actually gets a community/login instead of failing discovery.
- Links to ping-only devices: bind a link from the interface end when the other
  end has none.
- Update check: Settings shows when a newer release is available on GitHub.

### Fixed
- Mangled apostrophes that showed a literal backslash in several dialogs.

## [1.0.0] - 2026-07-12

Initial public release (MIT licensed). A modern, web-based replacement for
MikroTik's The Dude:

- Up/down monitoring via a batched fping sweep, pushed live over WebSockets.
- Interactive topology map with interface-to-interface links coloured by
  utilisation in real time; multiple maps and a wallboard/dashboard mode.
- Per-interface throughput over SNMP (64-bit counters) or the RouterOS API.
- Subnet auto-discovery with a review queue.
- Alerting (email / Slack / Teams / Messenger), outage history, per-link history
  charts.
- Config backups, bulk firmware upgrades, MikroTik dude.db import.
- Operator accounts with a read-only viewer tier.
- Remote agents for out-of-band networks. Ships as a `.deb`, a Proxmox LXC
  template and a Docker image.

[Unreleased]: https://github.com/AthenaNetworks/mymate/compare/v2.3.0...HEAD
[2.3.0]: https://github.com/AthenaNetworks/mymate/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/AthenaNetworks/mymate/compare/v2.1.1...v2.2.0
[2.1.1]: https://github.com/AthenaNetworks/mymate/compare/v2.1.0...v2.1.1
[2.1.0]: https://github.com/AthenaNetworks/mymate/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/AthenaNetworks/mymate/compare/v1.9.0...v2.0.0
[1.9.0]: https://github.com/AthenaNetworks/mymate/compare/v1.8.0...v1.9.0
[1.8.0]: https://github.com/AthenaNetworks/mymate/compare/v1.7.2...v1.8.0
[1.7.2]: https://github.com/AthenaNetworks/mymate/compare/v1.7.1...v1.7.2
[1.7.1]: https://github.com/AthenaNetworks/mymate/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/AthenaNetworks/mymate/compare/v1.6.1...v1.7.0
[1.6.1]: https://github.com/AthenaNetworks/mymate/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/AthenaNetworks/mymate/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/AthenaNetworks/mymate/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/AthenaNetworks/mymate/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/AthenaNetworks/mymate/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/AthenaNetworks/mymate/compare/v1.1.1...v1.2.0
[1.1.1]: https://github.com/AthenaNetworks/mymate/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/AthenaNetworks/mymate/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/AthenaNetworks/mymate/releases/tag/v1.0.0
