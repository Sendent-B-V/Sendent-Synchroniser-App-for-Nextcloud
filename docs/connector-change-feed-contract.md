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
| GET | /notify/changes?since=<cursor>&limit=<n> | One page of the feed. limit defaults to 500 and is clamped to 1000. |

An account that is not the bot user and not an administrator gets 403.

## /notify/config response
{ "transport": "notify_push" | "polling",
  "ws_url": "wss://host/push/ws" | null,
  "message_name": "sendent_sync",
  "poll_interval": 30, "reread_overlap": 100,
  "instance": "<instanceid>" }

## The hint (websocket)
A hint is the text frame `sendent_sync` (the message_name from /config). It
has no body. It says only "check now": read /notify/changes from your own
cursor. Ignore each other frame on the socket.

A hint can be lost. Then the read waits for the next hint or for your timer
(rule 3). Many hints can arrive in a short time. Join them into one check; do
not start one check per hint.

## /notify/changes response
{ "v": 1, "instance": "...", "cursor": 1849233,
  "refs": [ { "p": "principals/users/alice", "t": "caldav", "u": "personal",
              "c": false, "q": 1849233 } ],
  "has_more": false }

Field meanings: cursor = the feed position after this page (store it, and
send it as since for the next page), has_more = more rows are above this page,
instance = the id of this Nextcloud (a stored cursor is valid for one instance
only), p = principal URI (owner of the collection), t = caldav|carddav,
u = collection URI, c = collection itself changed (created/deleted/share
updated) since your `since`, q = the sequence number of the row. A row holds
no sync token: always sync with the token YOU last stored.

The cursor can be lower than the highest q in the page while a row with a
lower number is not saved yet. The rows above the cursor then come again in
the next page.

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
also give a row again, with the same q. With a distributed cache, a row that
commits late is not skipped: it comes again as a second row. Make it safe to
process a per-event row two times.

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
1. Maintain last_cursor per instance. A check is one read of the feed: one
   /changes page, and more pages while has_more is true. EACH check starts
   with the overlap: its first request uses
   since = max(0, last_cursor - reread_overlap) (reread_overlap from /config).
   The later pages of the same check use the cursor of the page before as
   since. Never leave the overlap out of the first request.
   The overlap absorbs rows whose DB transaction committed after a
   higher-numbered row was already read; you WILL see duplicate refs — dedup
   on (instance, p, t, u), fetches are idempotent. This dedup applies to
   per-calendar and address-book rows only. Per-event rows follow rule 7.
2. Do a check at startup, after each websocket connect or reconnect, and on
   each hint. Let at most one check run at a time. Hints that arrive during
   a check cause exactly one more check after it.
3. Also with a live websocket, do one check on a slow timer (recommended
   every 5 min): a hint can be lost, and the periodic hint of the server
   depends on its cron. With no live websocket, do a check every
   poll_interval seconds and read /config again from time to time, to see
   notify_push come back.
4. Persist last_cursor after each fully processed page.
5. Hints and feed rows are hints. Reconcile every collection via
   sync-collection on a slow cadence (recommended 6 h, spread) regardless of
   transport.
6. Sequence numbers are monotonic but NOT gapless or contiguous. Only ever
   compare with `>`. Never infer loss from arithmetic on cursor values.
7. Per-event rows (a row with both o and k): do not dedup them on
   (instance, p, t, u). Two per-event rows of one calendar can be two
   different events. A re-read of the same row has the same q. Filter on u,
   and make it safe to process a row two times. Do not rely on i.

## Known limitation — shared collections
A change signals the OWNER's principal only. The Connector must expand
owner principal → all mailboxes it syncs that map to that collection
(sharees included) using its own mapping. Sharee-side signals are an open
item; do not assume they exist.

## Reference implementation

A single-file, dependency-free C# reference client implementing every rule above
(config negotiation, checks that start with the overlap, websocket auth,
joined hints, the timer check, polling fallback) lives at
`docs/connector-reference/SendentChangeFeedClient.cs`.
It also shows how to tell a per-event row from a per-calendar row
(`ChangeRef.IsEventRow`) and where to filter on the calendar (`SyncsCalendar`).
It is a starting point, not a library: the per-mailbox scheduler, secret store,
cursor persistence and the 6-hourly reconcile stay the Connector's own.
