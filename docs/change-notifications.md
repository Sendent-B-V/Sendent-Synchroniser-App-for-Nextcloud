# Change notifications

This document explains how the Sendent Synchroniser app tells the Sendent
Exchange Connector that a calendar or address book changed, how to set it
up on Nextcloud AIO, Helm, Docker or bare metal, what every admin setting
does, and how to monitor and troubleshoot it in production.

It assumes you already run the Sendent Synchroniser app and are configuring
it for use with the Exchange Connector. It does not cover the Connector's
own configuration — see `docs/connector-change-feed-contract.md` for the
wire contract the Connector implements against.

**Requires Nextcloud 32 or later.** Change notifications listen to the
`OCP\Calendar\Events` object-level calendar events. Both the settings
page's "Run test" and `occ sendentsynchroniser:cn-check` tell you if the
server has them.

## 1. What it is

The Exchange Connector needs to know when a Nextcloud calendar or address
book changed so it can pull the delta and mirror it into Exchange. Rather
than push the changed data itself, the app follows the same "signal, then
pull" model EWS streaming subscriptions and Microsoft Graph change
notifications use: the app only ever says *something changed here*, never
what the data is now. The Connector always fetches the authoritative state
itself over CalDAV/CardDAV. The app keeps a change feed that names each
collection that changed: a principal, a collection type and a collection
URI — never an iCalendar or vCard body, never a subject line, never a
contact's details.

For a change of a calendar event, the change feed also names the event: its
file name and, when known, its UID. It still holds no event content. Section 8
explains these per-event rows.

Two transports exist and share one change feed. When `notify_push`
(Nextcloud's push/websocket app) is installed and configured, the app sends
the Connector a hint over a websocket right after a change is saved. The
hint has no content: it only says "check now", and the Connector then reads
the change feed over HTTP. When `notify_push` is not available, or is not
installed at all, the Connector reads the same feed on a timer (polling).
In both cases the feed is what makes the whole thing durable: a client that
reconnects after any gap — a restart, a dropped websocket, a missed poll —
can always catch up by reading forward from its last known position.
Nothing is ever only in a transport; the feed is the source of truth and a
hint is just a way of hearing about it sooner.

A handful of design decisions shape everything that follows, and it is
worth stating them plainly:

**Hints are hints, never truth.** The Connector always reads the feed and
fetches the data itself, so a hint that is lost, duplicated or even forged
costs nothing worse than one extra read, or a delay until the next hint or
the Connector's own timer. Nothing in this design tries to guarantee
exactly-once delivery of hints, because the Connector was never meant to
trust them — only to be told to go look.

**References, not contents.** A feed row is a `(principal, collection type,
collection URI)` reference with a sequence number, and for an event change
the per-event row of section 8. No event or contact content is in a row or
in a hint, so an admin worried about sensitive information in the feed can
be reassured on that point.

**A durable feed underneath every transport.** Every change is first
written to a database table, in the same transaction as the user's own
write, stamped with a monotonically increasing sequence number. That table
is what a Connector reads from `/notify/changes`, it is what a Connector
reads to catch up after any gap, and it is what makes hints genuinely
disposable — nothing is lost even if every hint in flight is.

**Degrade gracefully.** `notify_push` is the preferred transport because it
is faster, but it depends on the `notify_push` app being installed, its
endpoint being set up, and Redis being configured as its queue. None of
that is guaranteed on every deployment. When any part of it is missing, the
app tells the Connector to poll the same feed. The Connector does not need
separate code paths for the two transports; it reads the feed the same way
in both.

## 2. Setup on Nextcloud AIO

Nextcloud's All-in-One (AIO) distribution ships `notify_push` preinstalled
and already wired up — its websocket endpoint at `/push/ws` is routed for
you, and there is nothing to enable. On AIO you only need to do two things:
create the bot account the Connector will authenticate as, and tell the
app about it.

Create a dedicated Nextcloud user for the Connector — `sendent-sync` is a
reasonable name, but any username works as long as you tell the app what
you chose. This account only ever receives hints and reads the change
feed; it needs no group memberships, no quota, and no calendars or
address books of its own. You can create it through Users administration
in the web UI or through `occ user:add`.

Once the account exists, generate an app password for it — this is the
credential the Connector authenticates with, both for the HTTP endpoints
and for the `notify_push` websocket. Use `occ user:auth-tokens:add
sendent-sync`, or log in as the bot once, go to Settings → Security, and
create a new app password under "Devices & sessions". Note it down; it is
shown only once. There is no "generate app password" button in the admin
settings page.

With the account and its app password in hand, configure the app from the
command line:

```bash
occ sendentsynchroniser:cn-setup --bot-user=sendent-sync --transport=auto
```

The command does not create the account. If the user does not exist, it
stops and shows the two occ commands above.

`--transport=auto` is the recommended setting almost everywhere: the app
offers `notify_push` when it is configured and tells the Connector to poll
when it is not, without you having to intervene. You can also set
`--transport=polling` to pin polling if you have a reason to.

If your Nextcloud instance sits behind an external reverse proxy — common
in AIO setups that terminate TLS at a separate load balancer or gateway in
front of the AIO stack — make sure that proxy forwards WebSocket upgrade
requests for the `/push/ws` path (the `Upgrade` and `Connection` headers,
and enough idle timeout to hold the connection open). A proxy that does
not forward the upgrade makes the websocket unusable for the Connector even
though AIO's own routing is correct. The Connector then polls — which
works, but at poll-interval latency instead of near-real-time.

## 3. Setup on Helm/Docker/bare-metal

Outside of AIO, `notify_push` is not installed by default. If you want the
faster transport, install the "Client Push" app from the Nextcloud app
store, enable it, and run its own setup command once as an administrator:

```bash
occ notify_push:setup
```

This registers `notify_push`'s daemon and websocket endpoint with your
Nextcloud instance; consult `notify_push`'s own documentation for the
daemon deployment itself (a small Rust binary that needs to be reachable
both from Nextcloud's PHP process and from the outside, over the same
domain or a routed sub-path). Once that is done, the same
`cn-setup --transport=auto` flow described above applies.

Nothing about this app requires `notify_push`, though. If you run without
Redis — or without any distributed cache at all, which is common on
smaller bare-metal or single-node Docker installs using only APCu — the
app tells the Connector to poll the change feed, and the Connector
never needs to know the difference. The one thing to be aware of on this
path: the monotonic sequence counter that stamps every feed row prefers
a distributed cache (`IMemcache::inc`) for speed, but that only works when
`memcache.distributed` is explicitly configured in `config.php` — an
APCu-only install does not count, because APCu's cache is local to each
PHP-FPM worker and the cron process, so a counter kept there would not
actually be shared. Without an explicit `memcache.distributed` setting the
app uses a portable database sequence table instead (insert-and-read the
autoincrement id), which is slightly slower per event but exactly as
correct, and requires no configuration at all. In practice: if you have
not configured Redis (or another `IMemcache` implementation) as
`memcache.distributed`, you are on the DB sequence path automatically, and
that is a supported, tested configuration — not a degraded one.

## 4. The admin settings page

The change-notification settings live in Settings → Administration →
Sendent Sync, under the Synchronization Management tab, in a "Change
notifications" section. Every field there maps directly onto an app config
value with the following bounds and defaults.

**Transport** is a dropdown with two choices: *notify_push when available,
otherwise polling* and *Polling only*. The first is the default and the
recommended setting for almost every deployment — the app offers
`notify_push` to the Connector when it is configured and tells it to poll
when it is not. With *Polling only* the app sends no hints at all, and the
Connector reads the feed on its poll interval.

**Setup check** is not a setting but a diagnostic panel with a "Run test"
button. The page runs it once when it opens, if the `notify_push` app is
installed. It shows whether the `notify_push` app is enabled, whether a
real (non-null) message queue is available — this is what tells you
whether Redis is actually configured and working, not just installed — and
whether the `notify_push` daemon answered a reachability probe at its
`{base_endpoint}/test/cookie` URL. A last line gives the result in words,
for example that the Connector will poll. On a server older than Nextcloud
32 the panel says that change notifications are not available. This is the
same check as `occ sendentsynchroniser:cn-check`. It is not an end-to-end
delivery check: it does not show whether a hint reaches a connected
Connector.

**Service account (bot user)** is the username the Connector authenticates
as — the same one you set up in section 2 or 3 above. The user must exist.
Changing it here takes effect immediately for future hints and for the
change-feed endpoints' authorization check. If you leave the field empty,
no account receives hints, and only an administrator can read the feed.

**Poll interval** is how often the Connector reads the feed while
`notify_push` is unavailable. The app gives this value to the Connector
through `/notify/config`. It ranges from 5 to 300 seconds and defaults
to 30. A value outside the range is changed to the nearest limit.

## 5. occ commands

Three commands are available under the `sendentsynchroniser:cn-*` prefix.

**`occ sendentsynchroniser:cn-status`** prints the configuration and the
state of the feed as plain `key: value` lines, for support or a monitoring
script. A representative run looks like this:

```
transport_mode: auto
effective_transport: notify_push
ws_url: wss://cloud.example.com/push/ws
bot_user: sendent-sync
poll_interval_s: 30
feed_collections: 1240118
cursor: 1849233
```

Reading it top to bottom: `transport_mode` is what the admin configured
(`auto` or `polling`); `effective_transport` is what the app offers to the
Connector right now, which is `polling` in `auto` mode when `notify_push`
has no queue or no endpoint. `ws_url` is the websocket address the
Connector gets, or `(none)`. `bot_user` is the configured service account,
or `(unset)`. `poll_interval_s` is the poll interval setting.
`feed_collections` is the number of distinct collections tracked in the
feed table — bounded by roughly two to three times your user count, since
it is one row per calendar or address book, not per event, and never grows
with change volume. `cursor` is the server's current sequence position.
This command does not probe the `notify_push` daemon; `cn-check` does.

**`occ sendentsynchroniser:cn-setup`** is the unattended-install command
already covered in sections 2 and 3. It has two options. `--bot-user` sets
the service account; the user must exist. `--transport` sets the transport
mode, `auto` or `polling`. With no option it changes nothing and lists the
options.

**`occ sendentsynchroniser:cn-check`** runs the same check as the "Run
test" button. The first line says whether the server has the calendar and
contact change events (OK or FAIL). The next lines are about `notify_push`:
one result line (OK or WARN), then the app, the queue, the daemon probe,
the websocket address with a note if it is not `wss://`, and the effective
transport. The command exits 0 when the server has the change events and 1
when it does not. A `notify_push` that is not usable gives WARN and does not
change the exit code, because the Connector then polls and the feed still
works. This makes the command suitable for a post-deploy gate; read the
`notify_push` line if you also want to know about push.

## 6. Monitoring

The app has no HTTP endpoint for monitoring. Use the occ commands:

- `occ sendentsynchroniser:cn-check` — the exit code tells you if the
  feed can work on this server, and the output shows the state of
  `notify_push` and its daemon.
- `occ sendentsynchroniser:cn-status` — `effective_transport` shows if the
  app offers push or polling, and `cursor` increases with each recorded
  change.
- `occ user:auth-tokens:list <bot user>` — the last activity of the bot
  account's app password shows when the Connector last connected.

On the `notify_push` side, its own `occ notify_push:metrics` command
reports the daemon's own view of activity, including a "Messages sent
(custom)" counter — that number tracks all `notify_custom` messages the
daemon has relayed, which includes this app's hints alongside anything
else on the instance using the same mechanism. It is a useful
cross-check that the daemon is actually seeing and forwarding what this
app publishes, independent of anything this app reports about itself.

## 7. Failure modes

**The `notify_push` daemon goes down.** The app does not watch the daemon.
It offers `notify_push` to the Connector when it is configured: the app is
enabled, it has a real queue, and its endpoint is set. A Connector that
cannot connect to the websocket polls the feed until it can connect again.
No change is lost in the meantime — every change is in the feed, whatever
the transport. The "Run test" button and `cn-check` probe the daemon when
you ask, so that you can see the fault.

**Redis is flushed, restarted, or evicts the sequence counter.** The
app's cursor is meant to be monotonic, and it defends that property
actively: if the distributed cache's counter comes back at a value lower
than the feed's own high-water mark — which is exactly what happens
after a flush, since `INCR` on a missing key restarts at 1 — the app
detects that on the next request and reseeds the counter above the
feed's watermark before handing out the next value, retrying under
contention if necessary. In the worst case, where the cache genuinely
cannot be repaired within a bounded number of attempts, it falls back to
lifting the database sequence table instead and continues from there. In
no case does a reader ever see the cursor go backwards or hand out a
sequence number a Connector might have already seen.

**Hints are lost or never delivered.** This is expected to happen
occasionally and is designed around rather than prevented: `notify_push`
delivery is fire-and-forget, proxies cut idle sockets, and none of that is
guaranteed reliable. Four mechanisms bound the damage. First, every read of
the Connector starts a bounded overlap below its last position (see the
wire contract), which surfaces rows that were saved too late for the read
before. Second, the Connector is required to read the feed on a slow timer
— every five minutes — even while it lives on the websocket. Third, the
app's maintenance job sends one more hint on every cron run. Fourth,
independent of transport health entirely, the Connector is required to
reconcile every collection via its own `sync-collection` on a slow cadence
— six hours, spread out — so a change that arrived by no other path is
still bounded by that reconcile interval, not unbounded.

**When a hint is sent.** A web or DAV request sends its hint right after
the user's write is committed, so the Connector normally reads the change
within a second or two. A long-running process that writes calendars (a
cron job, a background-job worker, an occ command) sends its hints when it
exits; its rows are in the feed long before. The hint that the maintenance
job sends on every cron run covers this case and a lost hint. With
Nextcloud's recommended system cron that bound is commonly around five
minutes. If cron does not run, this periodic hint does not come, and the
Connector's own timer is the bound.

**A DAV event fired twice.** Some Nextcloud versions are known to
occasionally dispatch the same underlying DAV event more than once. This
is harmless here: every collection reference is written into the feed as
an upsert keyed on the collection's identity (principal, type, URI), so a
duplicate event simply upserts the same row again — at worst advancing its
sequence number redundantly, never creating a second row. For a calendar
event, the duplicate adds a second per-event row (section 8), which the
Connector processes safely a second time. The Connector's own fetch is
idempotent regardless, so a duplicate event costs nothing beyond a
sequence number that gets consumed slightly faster than the raw event
count would suggest.

## 8. Per-event rows

For each change of a calendar event, the app writes one more row to the
change feed. This per-event row tells the Connector which event changed, so
the Connector can fetch that one event and does not have to wait for its
next sync of the full calendar. The row per calendar is written as before.

**What a row holds.** The owner of the calendar, the calendar, the file name
of the event (for example `one.ics`), the kind of change (created, updated
or deleted) and, when the app knows it, the UID of the event. It holds no
event content: no title, no time, no attendees. Only the bot account and an
administrator can read the feed, as before.

**Which changes get a row.** Events in each calendar of a user the Connector
syncs. The app does not know which calendars the Connector syncs, so the
Connector filters. There are no per-event rows for subscriptions, federated
calendars or contacts.

**Storage.** The rows are in their own table, `oc_sndntsync_evt_changes`.
This table is not the same as the table with one row per collection, which
does not grow with the number of changes. The new table gets one row for
each event change of each sync user. The same maintenance background job
that the feed already uses removes the rows that are older than 3 days. It
does this on each cron run. The 3 days are a fixed value, not a setting. As
an example, 1,000 users with 30 event changes each per day give about
90,000 small rows in the table (1,000 × 30 × 3 days). The events that the
Connector itself writes to a calendar also make rows, so the real number is
higher. The number of collections that `cn-status` shows does not
include these rows.

The table is cleaned only if Nextcloud background jobs run. If cron does not
run, the table continues to grow.

The rows of one user are removed at once when the user is deleted, when the
user is no longer a sync user, or when the user is invalidated.

**After 3 days.** A Connector that was off for more than 3 days gets the
per-event rows that are still there, and nothing tells it that older rows
were removed. No change is lost: the row per calendar is never removed, and
the Connector's own sync on a timer gets the changes. That timer sync must
stay on.

**Upgrade.** The upgrade to this version adds database migrations for the
new table. The normal Nextcloud upgrade runs them. There is no new setting
and no new occ command.

**If a row cannot be written.** The save of the user is never stopped. The
app writes "Failed to record a DAV change for the Connector" to the
Nextcloud log, and the Connector gets the change with its timer sync. If the
removal of old rows fails, the log shows "Event-row prune failed" and the
next cron run tries again.

**Without a distributed cache.** With Redis (or another distributed cache),
the app sends a row a second time when a read of the feed could have missed
it. Without one, the app cannot know this, and the Connector's re-read of
the last part of the feed is the only protection. This is the same as for
the rows per calendar.
