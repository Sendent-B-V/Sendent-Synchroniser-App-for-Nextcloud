# Connector ↔ sendent-sync change-feed contract (v1)

## Authentication
Basic auth with the bot user and its app password on every HTTP endpoint.
The same credentials authenticate the notify_push websocket (username frame,
then app-password frame, expect the literal text frame `authenticated`).

## Endpoints
Base: <nextcloud>/index.php/apps/sendentsynchroniser/api/1.0

| Method | Path | Meaning |
|---|---|---|
| GET | /notify/config | Transport negotiation. Call at startup and on reconnect. |
| GET | /notify/changes?since=<cursor>&limit=<n> | One ledger page. limit is clamped to 1000. |
| POST | /notify/ack (body: cursor=<n>) | Optional. Feeds the admin lag display. |
| GET | /notify/health | Monitoring. |
| PUT | /notify/allowlist (JSON body: {"principals": [...]}) | Optional privacy hardening; see below. |

## /notify/config response
{ "transport": "notify_push" | "polling",
  "ws_url": "wss://host/push/ws" | null,
  "message_name": "sendent_sync",
  "poll_interval": 30, "batch_window": 2, "reread_overlap": 100,
  "cursor": 1849233, "bot_user": "sendent-sync",
  "instance": "<instanceid>", "app_version": "2.1.0" }

## Signal payload (websocket body, webhook body)
{ "v": 1, "instance": "...", "prev": 1849200, "cursor": 1849233,
  "truncated": false,
  "refs": [ { "p": "principals/users/alice", "t": "caldav", "u": "personal",
              "s": 9651, "c": false } ] }
The /changes response has the same shape minus "prev", plus "has_more": bool.
Websocket frames are the text `sendent_sync {json}` — split on the first space.

Custom messages are exempt from notify_push's debounce (sent immediately),
and each websocket connection buffers only 4 outbound messages (oldest
dropped when a reader lags) — a dropped frame surfaces as a prev-gap on the
next one.

Field meanings: prev = the feed position BEFORE this signal (the watermark the
flush started from — your gap detector), cursor = the feed position after it,
p = principal URI (owner of the collection), t = caldav|carddav,
u = collection URI, s = latest sync token seen (informational — always sync
with the token YOU last stored), c = collection itself changed
(created/deleted/share updated) since your `since`.

Sequence numbers count EVENTS while refs are deduped per COLLECTION, so
cursor - prev routinely exceeds len(refs). That is normal, not loss.

## Per-event rows in /notify/changes
A change of one calendar event gives two rows in /changes: a per-event row
that names the event, and the per-calendar row as before. Per-event rows are
in the /changes response only. "v" stays 1. A reader that ignores unknown
fields and does nothing with these rows still works.

Example: alice saved a contact, then changed the event `one.ics` in her
calendar `personal`. GET /notify/changes?since=1000 gives:

```json
{
  "v": 1,
  "instance": "oc1a2b3c4d5e",
  "cursor": 1052,
  "refs": [
    { "p": "principals/users/alice", "t": "carddav", "u": "contacts", "c": false, "q": 1049 },
    { "p": "principals/users/alice", "t": "caldav", "u": "personal", "c": false, "q": 1051, "o": "one.ics", "k": "updated", "i": "5f2c9a1e-7b3d-4c60-9a41-2d8e6f0b1c77" },
    { "p": "principals/users/alice", "t": "caldav", "u": "personal", "c": false, "q": 1052 }
  ],
  "has_more": false
}
```

The first row is an address-book row. The second row is the per-event row.
The third row is the per-calendar row of the same change.

### Fields
Each row in /changes has p, t, u, c and q. q = the sequence number of the
row. No two rows have the same q.

A per-event row also has:

| Field | Meaning |
|---|---|
| o | The file name of the event in the calendar, for example `one.ics`. A file name, not a path. |
| k | The kind of change: `created`, `updated` or `deleted`. |
| i | The UID of the event, as it is in the data of the event. Optional. |

A row is a per-event row when it has both o and k. There is no other marker.
On a per-event row, t is always `caldav` and c is always false. The order of
the keys in a row has no meaning.

i is left out when the app does not know the UID. It is never null and never
an empty string. A reader must accept a per-event row without i. A row holds
no event content, no etag and no sync token: fetch the event to get its state.

### Which change gives which row

| Change | Per-event row |
|---|---|
| Event created | `created` |
| Event updated | `updated` |
| One occurrence of a series changed | `updated`, with the file name of the series |
| Event moved to the trash bin | `deleted`, with the file name the event had in the calendar |
| Event deleted with the trash bin off | `deleted` |
| Event restored from the trash bin | `created`, with the file name the event has in the calendar again |
| Event removed from the trash bin for good | none |
| Event moved to another calendar | `deleted` in the calendar it left and `created` in the calendar it entered, both with the file name after the move |
| Calendar created, changed, deleted, moved to the trash bin or restored | none; the per-calendar row has c = true |
| Subscriptions and federated calendars | none |
| Contacts | none; the address-book row stays as it is |

Each change in this table also writes the per-calendar row, as before.

Per-event rows are written for each calendar of a sync user. The app does not
know which calendars you sync. Filter on u (together with p).

### Order and pages
- /changes gives the two kinds of row in one list, sorted by q. There is one
  cursor for the two kinds.
- limit counts the two kinds of row together.
- The per-event row usually has a lower q than the per-calendar row of the
  same change. This is not guaranteed. Do not use one of the two rows as
  proof that you already have the other.
- A page can end between the two rows of one change.

### The same change two times
The same change can come as two per-event rows. When a read passed a row
before the save of that row was complete, the app adds a second row for the
same change, with a higher q. The first row is not changed, and you can get
the two rows. The overlap of rule 1 and a second page of the same read can
also give a row again, with the same q. Rows are never skipped. Make it safe
to process a per-event row two times.

### Retention
- Per-event rows are removed 3 days after they were written. Per-calendar and
  address-book rows are never removed.
- A request with a cursor older than 3 days gets a normal response: the
  per-event rows that are still there, no error and no warning. The
  per-calendar rows still tell you which calendars changed.
- Your sync-collection on a timer (rule 5) must stay on. It gets the changes
  whose per-event rows were removed.
- The per-event rows of a user are removed when the user is deleted, is no
  longer a sync user, or is invalidated.

### Known limits
- A move to another calendar with a new file name: the `deleted` row has the
  new file name, not the name the event had in the calendar it left. The app
  does not get the old name.
- A change made by a person the calendar is shared with: p is the principal
  of the owner and u is the calendar name of the owner.
- A Nextcloud with no distributed cache adds no second row (see "The same
  change two times"). There, only the overlap of rule 1 protects against a
  row that was saved late.

## Required client behaviour
1. Maintain last_cursor per instance. EVERY /changes request — startup
   catch-up, steady-state polling, and gap recovery alike — uses
   since = max(0, last_cursor - reread_overlap) (reread_overlap from /config).
   The overlap absorbs rows whose DB transaction committed after a
   higher-numbered row was already read; you WILL see duplicate refs — dedup
   on (instance, p, t, u), fetches are idempotent. This dedup applies to
   per-calendar and address-book rows only. Per-event rows follow rule 7.
2. Websocket gap detection is exact via prev: if a frame's prev > last_cursor,
   frames were missed — page /changes per rule 1 before processing further
   frames. Also page /changes on truncated=true (such frames carry no refs).
   A frame carrying no JSON body at all (very old notify_push versions) is a
   bare hint: page /changes as in rule 1.
3. While on the websocket, additionally run one overlap catch-up page on a
   slow timer (recommended every 5 min): a row that committed late lands
   BELOW the server's watermark and never appears in any later frame — only
   an overlap read surfaces it.
4. Persist last_cursor after each fully processed page/frame.
5. Signals are hints. Reconcile every collection via sync-collection on a
   slow cadence (recommended 6 h, spread) regardless of transport.
6. Sequence numbers are monotonic but NOT gapless or contiguous. Only ever
   compare with `>`. Never infer loss from arithmetic on cursor values;
   prev (rule 2) is the only gap signal.
7. Per-event rows (a row with both o and k): do not dedup them on
   (instance, p, t, u). Two per-event rows of one calendar can be two
   different events. A re-read of the same row has the same q. Filter on u,
   and make it safe to process a row two times. Do not rely on i.

## Known limitation — shared collections
A change signals the OWNER's principal only. The Connector must expand
owner principal → all mailboxes it syncs that map to that collection
(sharees included) using its own mapping. Sharee-side signals are an open
item; do not assume they exist.

## Allow-list semantics
PUT /notify/allowlist replaces the stored list. It filters /changes only
after the admin enables it (`occ sendentsynchroniser:cn-setup --allowlist=on`).
Enabled + empty list = empty feed (fail closed). Upload before enabling.

## Reference implementation

A single-file, dependency-free C# reference client implementing every rule above
(config negotiation, overlapped catch-up, websocket auth + prev-gap detection,
polling fallback, ack) lives at `docs/connector-reference/SendentChangeFeedClient.cs`.
It also shows how to tell a per-event row from a per-calendar row
(`ChangeRef.IsEventRow`) and where to filter on the calendar (`SyncsCalendar`).
It is a starting point, not a library: the per-mailbox scheduler, secret store,
cursor persistence and the 6-hourly reconcile stay the Connector's own.
