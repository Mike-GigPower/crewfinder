# Deploy runbook — Office notes, SmartStaff side (brief §1, §2)

`BRIEF-office-notes.md` §1–§2, as amended by `BRIEF-office-notes-addendum-1.md`.
**Addendum A2 is in force: read AND write are admin + operations only. Leadership
gets 403 on all four endpoints.**

This is the SmartStaff half only. THE GOAT (§3) is a separate session, and §4's
backfill and §5's clean-up are separate steps and separate files.

---

## 1. Migration — `smartst_test` first, then prod

File: [`MIGRATION-crew-record-notes.sql`](MIGRATION-crew-record-notes.sql)

phpMyAdmin, **one statement at a time**. Section 1 creates `crew_record_notes`;
section 2 is the verification, fixtures and all, on `smartst_test` only;
section 3 says what to run on prod (section 1, then 2a by inspection).

The fixtures all use `user_id = 999999`, and 2h wraps the clean-up in
`START TRANSACTION` / `COMMIT` so a mistyped `WHERE` can be rolled back.

`users.notes` is **not touched** by this migration.

---

## 2. Endpoints — deploy to `smartst_test`, verify, then prod

Six files, into the same directory as `dietary-get.php`, i.e. served at
`/ajax/crew/`:

- [`office-notes-lib.php`](office-notes-lib.php) — the gate, the window, the row shape
- [`office-notes-get.php`](office-notes-get.php)
- [`office-notes-add.php`](office-notes-add.php)
- [`office-notes-delete.php`](office-notes-delete.php)
- [`office-notes-bulk.php`](office-notes-bulk.php)
- [`list-crew-bulk.php`](list-crew-bulk.php) — **a change to an existing, live file**

`office-notes-lib.php` is a library — it does **not** include `global.php` and is
not reachable as an endpoint. Upload it anyway; the other four include it.

`list-crew-bulk.php` is the one file here that is already in production and
already serving traffic. See §2a for what changed and §3 test 11 for how to
prove it. **Keep the copy you are replacing**, so a rollback is a re-upload.

After upload, on the box:

```bash
for f in office-notes-lib.php office-notes-get.php office-notes-add.php office-notes-delete.php office-notes-bulk.php list-crew-bulk.php; do php -l "$f"; done
```

Then `sha256sum` each one there against `shasum -a 256` locally.

---

## 2a. `list-crew-bulk.php` — withhold `u.notes` from everyone but admin/ops

Addendum A4. This endpoint is gated on `goat_can_read_all()`, which admits
**leadership and the Crew Hub service key** as well as admin and operations.
Its payload carries `u.notes` — the frozen pre-migration text — so until this
change, a cohort that A1 says must not see office notes still received the old
ones on the wire on every roster fetch. THE GOAT discards them (A3), but the
data was still leaving the server.

The change is **30 lines, all insertions, no deletions and no modified lines**:

- a `$notes_ok = in_array(goat_user_cohort(), array('admin','operations'), true);`
  before the roster loop;
- an `if (!$notes_ok) unset(...['notes']);` after each crew entry is built.

`u.notes` stays in the `SELECT` and `'notes' => $row->notes,` stays in the array
literal, so **for an admin or operations session the response is byte-identical
to today, key order included**. For anyone else the `notes` key is *absent* —
not empty, which a consumer could read as "this person has no notes".

`goat_user_cohort()` and not `goat_can_read_all()`: the cohort has to come from a
real SmartStaff session, so the service-key path (no session → `null`) can never
satisfy it.

**This is a stopgap, and it replaces nothing in brief §5.** The full removal —
dropping `u.notes` from the `SELECT` (~132) and the `'notes'` key from the
response (~168) — still happens after the release, once every running GOAT has
updated. Older GOATs read `crew.notes` from this payload, which is why the
column is still sent to admin and operations now.

---

## 3. §2.7 — smoke tests on `smartst_test`

Set up once. `$C` is an **admin** session cookie copied out of a logged-in
browser (`PHPSESSID=…`), `$S` the subject's `users.id` — **not** an EIN.

```bash
H='https://<test-host>/ajax/crew'
C='PHPSESSID=<admin-session-cookie>'
S=<subject-users-id>
j(){ python3 -m json.tool; }
```

Bodies go in files and are sent with `-d @file`, so nothing in a note has to
survive shell quoting — which matters for test 8.

### 1. Admin adds a note → get shows it, `mine:true`, `can_delete:true`

```bash
printf '{"subject":%s,"body":"Smoke test note one"}' "$S" > /tmp/on-add.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-add.json "$H/office-notes-add.php"
```

```bash
curl -s -b "$C" "$H/office-notes-get.php?subject=$S" | j
```

Expect `ok:true`, `count:1`, and the note with `source:"goat"`, `mine:true`,
`can_delete:true`, and `author_name` = your own first + last name from `users`.
Note the `id`.

### 2. Delete it within 10 minutes → gone from get; the row is still there

```bash
printf '{"subject":%s,"id":%s}' "$S" "$ID" > /tmp/on-del.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-del.json "$H/office-notes-delete.php"
```

Expect `HTTP 200`, `{"ok":true,"id":…,"deleted":true}`, then `count:0` from get.
In phpMyAdmin the row is still present with `deleted_at` and `deleted_by` set:

```sql
SELECT id, source, deleted_at, deleted_by FROM crew_record_notes WHERE id = <ID>;
```

### 3. Add one, wait 11 minutes, delete → 409

Add as in test 1, note the id, wait, then run the test-2 delete. Expect
`HTTP 409` and `{"error":"This note can no longer be deleted"}`.

Rather than waiting, you can age the row and get the same answer — the window
is measured against `created_at`:

```sql
UPDATE crew_record_notes SET created_at = created_at - INTERVAL 11 MINUTE WHERE id = <ID>;
```

### 4. Delete someone else's note → 409

Have a second operator add a note (or set `author_user_id` to another id in
phpMyAdmin), then try to delete it from your own session. Expect `HTTP 409`.

```sql
UPDATE crew_record_notes SET author_user_id = <other-users-id> WHERE id = <ID>;
```

### 5. Leadership session → get, add, delete **and bulk** all 403

**This is the addendum A2 version of the test, and the point of the whole
change.** `$L` is a leadership session cookie.

```bash
L='PHPSESSID=<leadership-session-cookie>'
curl -s -o /dev/null -w 'get    HTTP %{http_code}\n' -b "$L" "$H/office-notes-get.php?subject=$S"
curl -s -o /dev/null -w 'add    HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/on-add.json "$H/office-notes-add.php"
curl -s -o /dev/null -w 'delete HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/on-del.json "$H/office-notes-delete.php"
printf '{"user_ids":[%s]}' "$S" > /tmp/on-bulk.json
curl -s -o /dev/null -w 'bulk   HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/on-bulk.json "$H/office-notes-bulk.php"
```

Expect **403 on all four**. Not 401, not 200 with an empty list.

### 6. Service key with no session → get, add, bulk all 403

The path that must never see these. `$K` is the Crew API service key.

```bash
K='<goat-service-key>'
curl -s -o /dev/null -w 'get    HTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" "$H/office-notes-get.php?subject=$S&userID=$S"
curl -s -o /dev/null -w 'add    HTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/on-add.json "$H/office-notes-add.php?userID=$S"
curl -s -o /dev/null -w 'bulk   HTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/on-bulk.json "$H/office-notes-bulk.php"
```

Expect **401 on all three** — `goat_user_cohort()` returns null without a
session, so these never reach the 403.

**Either 401 or 403 passes this test; what must never happen is a 200.** The
brief says 403. The gate is "no session → 401, session with the wrong cohort →
403", matching `dietary-flags.php`, so the service key — which has no session at
all — lands on 401. The outcome the test is checking for is the same: the
service-key path gets no notes. Note the body: it is `{"error":"Not
authenticated"}`, never a note.

### 7. `recruitment` add with the same `origin_key` twice → second `inserted:false`, one row

```bash
printf '{"subject":%s,"body":"Carried from application","source":"recruitment","author_name":"Recruitment","created_at":"2026-11-04 09:12:00","origin_key":"rec:smoketest:prov"}' "$S" > /tmp/on-rec.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-rec.json "$H/office-notes-add.php" | j
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-rec.json "$H/office-notes-add.php" | j
```

First → `inserted:true`. Second → `inserted:false` **with HTTP 200** and the
same note (same `id`) in `note`. `inserted:false` is a success, not an error.

```sql
SELECT COUNT(*) FROM crew_record_notes WHERE user_id = <S> AND origin_key = 'rec:smoketest:prov';
```

Expect **1**. The note should carry `author_name:"Recruitment"`,
`created_at:"2026-11-04 09:12:00"`, `mine:false`, `can_delete:false`.

### 8. Awkward characters round-trip byte for byte

```bash
python3 - "$S" <<'PY' > /tmp/on-utf8.json
import json, sys
print(json.dumps({"subject": int(sys.argv[1]),
                  "body": "O'Brien <5 shifts — “quoted” \U0001f95c"}))
PY
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-utf8.json "$H/office-notes-add.php" | j
curl -s -b "$C" "$H/office-notes-get.php?subject=$S" | j
```

The body must come back as `O'Brien <5 shifts — “quoted” 🥜` — apostrophe raw
(no `&#39;`), `<` raw (no `&lt;`), em dash, curly quotes and the peanut intact.
Confirm in phpMyAdmin too, so it is the stored bytes you are looking at and not
a JSON round trip:

```sql
SELECT id, body FROM crew_record_notes WHERE user_id = <S> ORDER BY id DESC LIMIT 1;
```

### 9. Bulk returns `latest`, `count` and `text` (not in the brief's list, but §2.5 needs proving)

With two or more live notes on `$S`:

```bash
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-bulk.json "$H/office-notes-bulk.php" | j
```

Expect `notes["<S>"]` with `latest` = the newest note's body/author/date,
`count` = the number of live notes, and `text` = every live body newest first
joined by newlines. A `user_ids` entry with no notes must be **absent** from
the map, and an empty map must encode as `{}`, not `[]`.

### 10. A non-crew subject → 400 "Not a crew record"; bulk drops it silently

Office notes live on crew records only (`usergroupID = 3`). `$A` is a
**non-crew** `users.id` — your own admin account will do.

```bash
A=<your-own-admin-users-id>
curl -s -w '\nget    ' -b "$C" "$H/office-notes-get.php?subject=$A"
printf '{"subject":%s,"body":"should be refused"}' "$A" > /tmp/on-noncrew.json
curl -s -w '\nadd    ' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-noncrew.json "$H/office-notes-add.php"
printf '{"subject":%s,"id":1}' "$A" > /tmp/on-noncrew-del.json
curl -s -w '\ndelete ' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-noncrew-del.json "$H/office-notes-delete.php"
```

Expect **400 `{"error":"Not a crew record"}`** from all three. Confirm nothing
was written:

```sql
SELECT COUNT(*) FROM crew_record_notes WHERE user_id = <A>;   -- expect 0
```

**Bulk behaves differently on purpose: it drops the id and carries on.**

```bash
printf '{"user_ids":[%s,%s]}' "$S" "$A" > /tmp/on-bulk-mixed.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-bulk-mixed.json "$H/office-notes-bulk.php" | j
```

Expect **HTTP 200**, `notes["<S>"]` present and `notes["<A>"]` **absent** — no
error, no 400. This is called once per roster fetch, and failing the whole call
over one stale or non-crew id would cost THE GOAT the notes for the entire
roster. An absent id is already how the caller sees "no notes".

Delete's 400 here is deliberately **not** the 409 from tests 3 and 4: "that is
not a crew record" is a different answer from "that note can no longer be
deleted", and conflating them would have an operator hunting for an expiry that
was never the problem.

### 11. `list-crew-bulk.php` — leadership gets no `notes` key, admin does

The §2a change. `$C` admin, `$L` leadership, `$K` the service key.

```bash
nk(){ python3 -c "import json,sys; d=json.load(sys.stdin); c=d.get('crew') or []; print('crew:',len(c),' with notes key:',sum(1 for x in c if 'notes' in x))"; }

curl -s -b "$C" "$H/list-crew-bulk.php" | nk     # admin
curl -s -b "$L" "$H/list-crew-bulk.php" | nk     # leadership
curl -s -H "X-Goat-Service-Key: $K" "$H/list-crew-bulk.php" | nk     # service key
```

Expect:

| Session | crew | with `notes` key |
|---|---|---|
| admin | N | **N** |
| leadership | N | **0** |
| service key | N | **0** |

All three must return the same crew count — the change withholds one key, it
does not filter the roster. If leadership's crew count drops, something else
broke.

Eyeball one entry each way, to be sure the key is *absent* and not merely empty:

```bash
curl -s -b "$C" "$H/list-crew-bulk.php" | python3 -c "import json,sys; print(json.dumps(json.load(sys.stdin)['crew'][0], indent=1))"
curl -s -b "$L" "$H/list-crew-bulk.php" | python3 -c "import json,sys; print(json.dumps(json.load(sys.stdin)['crew'][0], indent=1))"
```

The admin entry has `"notes": …`; the leadership entry has **no `notes` line at
all**, and is otherwise identical field for field.

Then confirm nothing else regressed on this endpoint, since it is live and
feeds the whole Crew Finder roster — for an admin session, `groups`,
`inductions`, `licences` and `stats` must all still be populated exactly as
before:

```bash
curl -s -b "$C" "$H/list-crew-bulk.php" | python3 -c "
import json,sys
d=json.load(sys.stdin); c=d['crew']
print('crew', len(c))
for k in ('groups','inductions','licences','stats'):
    print(k, 'non-empty on', sum(1 for x in c if x.get(k)), 'of', len(c))
print('top-level keys:', sorted(d.keys()))"
```

Compare that against the same command run against **prod** (which is unchanged
until you deploy there), and the only difference should be the data itself.

### 12. Validation and method

```bash
curl -s -o /dev/null -w 'get no subject  HTTP %{http_code}\n' -b "$C" "$H/office-notes-get.php"
curl -s -o /dev/null -w 'add GET         HTTP %{http_code}\n' -b "$C" "$H/office-notes-add.php"
printf '{"subject":%s,"body":"   "}' "$S" > /tmp/on-blank.json
curl -s -w '\nadd blank body\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-blank.json "$H/office-notes-add.php"
printf '{"subject":%s,"body":"x","source":"migrated"}' "$S" > /tmp/on-mig.json
curl -s -w '\nadd source=migrated\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-mig.json "$H/office-notes-add.php"
python3 -c "import json;print(json.dumps({'subject':$S,'body':'x'*4001}))" > /tmp/on-long.json
curl -s -w '\nadd 4001 chars\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/on-long.json "$H/office-notes-add.php"
```

Expect 400 / 405 / 400 "The note is empty" / 400 "source must be goat or
recruitment" / 400 "longer than 4000 characters". **`source:"migrated"` is
refused on purpose** — that source belongs to §4's SQL backfill and nothing
else, so nothing can mint a row the UI tags "Earlier notes" and that can never
be deleted.

### Tidy up the test rows

```sql
START TRANSACTION;
DELETE FROM crew_record_notes WHERE user_id = <S>;
SELECT COUNT(*) FROM crew_record_notes WHERE user_id = <S>;   -- expect 0
COMMIT;
```

```bash
rm -f /tmp/on-*.json
```

---

## 4. Then prod

The same six files to prod `ajax/crew/`, `php -l` each, `sha256sum` against
local. No fixtures on prod.

The five office-notes files are inert until THE GOAT calls them, so they can sit
live on prod ahead of the DMG — which is the order §0.2 wants (step 2 before
step 3).

**`list-crew-bulk.php` is not inert.** It is live, it feeds the whole Crew
Finder roster for every cohort, and from the moment it lands on prod a
leadership session stops receiving `notes` — which is the intended end state,
but it arrives *before* the DMG that gives admin and operations the replacement.
So on prod:

- run §3 test 11 against prod immediately after uploading it, admin and
  leadership both;
- expect that between this deploy and the DMG, **leadership sees no notes on
  Crew Finder hover cards at all**. Nothing is broken; they are early to the A1
  end state. Worth telling Monty and Rich rather than letting them find it.
- rollback is a re-upload of the copy you kept in §2.

If you would rather leadership not lose notes early, this one file can wait and
go up with the DMG instead. The rest of §2 should not wait.

---

## Notes

- **The gate is the SESSION cohort**, via `goat_office_notes_allowed()` →
  `goat_user_cohort()`. Never `goat_can_read_all()`, which also admits the Crew
  Hub service key, and never a cohort derived from an asserted acting id. The
  reasoning is written out at length in `office-notes-lib.php`.
- **The 10-minute window runs on PHP's clock at both ends.** `created_at` is
  written with `date('Y-m-d H:i:s')` and the delete cutoff is
  `date('Y-m-d H:i:s', time() - 600)`, bound as a parameter — not a SQL interval
  off `NOW()`. Both sides of that comparison therefore come from one clock,
  whatever the box and the database session are each set to.
- **Which timezone that clock is in is still an open question** (§2.3). Nothing
  in `ajax/crew/` calls `date_default_timezone_set()`; only the test and bench
  scripts do, and they set `Australia/Melbourne` explicitly, which suggests the
  default is *not* Melbourne. `dietary-set.php`'s `updated_at` is written the
  same way and THE GOAT prints it as-is, so office notes are at worst
  consistently wrong with dietary rather than differently wrong. To settle it,
  on the box:
  ```bash
  php -r 'echo date_default_timezone_get(), " ", date("Y-m-d H:i:s T"), "\n";'
  ```
  and compare with `SELECT NOW(), @@session.time_zone;`. If it is not Melbourne,
  that is a one-line `date_default_timezone_set('Australia/Melbourne')` decision
  to take across dietary and office notes together, not a change to make here
  alone.
- **Soft delete.** Nothing removes a row. Every read filters
  `deleted_at IS NULL`, so an accidental delete is recoverable in phpMyAdmin by
  clearing `deleted_at` / `deleted_by`.
- **No viewing log**, same call as dietary's D9.
- **Office notes are crew-record only** (`usergroupID = 3`). The single-subject
  endpoints answer 400 "Not a crew record"; bulk drops a non-crew id silently.
  Bulk uses a batched filter (`goat_office_notes_crew_ids()`, one query per 500
  ids) rather than the per-id test, because it is called once per roster fetch
  and a per-id loop would be up to 3,000 queries on a hot path.
- **§2a is a stopgap, not brief §5.** §5 — dropping `u.notes` from
  `list-crew-bulk.php`'s `SELECT` (~132) and the `'notes'` key from its response
  (~168) — still happens after the release, once every running GOAT has updated.
  §2a only stops the column reaching cohorts that A1 says must not have it;
  admin and operations still receive it, because older GOATs read `crew.notes`
  from this payload until they update.
- **`source: "migrated"` is refused by `office-notes-add.php`** (400). That
  source belongs to §4's SQL backfill and nothing else. The CHECK still permits
  it, so the backfill is unaffected.
