# Deploy runbook — Crew transport, SmartStaff side (brief §1, §2, §6, §6b)

`BRIEF-crew-transport.md` §1–§2, §6 and `BRIEF-crew-transport-addendum-1.md`
B2 (§6b). **This is the SmartStaff half only.** THE GOAT (§5), Crew Hub (§3)
and the Apply form (§4) are separate sessions and separate repos.

**The access rule, in one line:** read others = admin, operations **and
leadership**; write others = admin, operations. Leadership reads transport and
does not write it — that is the deliberate difference from office notes, whose
addendum A2 cut leadership out entirely. Crew Hub's service key reaches **its
own record only**, read and write, and never a roster.

Ships independently of `BRIEF-office-notes.md`. If both DMGs are pending they
can share a release, but neither waits for the other.

---

## 1. Migration — `smartst_test` first, then prod

File: [`MIGRATION-crew-transport.sql`](MIGRATION-crew-transport.sql)

phpMyAdmin, **one statement at a time**. Section 1 creates `crew_transport`;
section 2 is the verification, fixtures and all, on `smartst_test` only;
section 3 says what to run on prod (section 1, then 2a by inspection).

The fixtures all use `user_id = 999999`, and 2f wraps the clean-up in
`START TRANSACTION` / `COMMIT` so a mistyped `WHERE` can be rolled back.

**Watch 2b.** It inserts `mode = 'bicycle'` and must **fail with error 4025,
`CONSTRAINT chk_ct_mode failed`**. A warning with no error means `chk_ct_mode`
is not on the table — go back to 2a.

**Why there is a CHECK on `mode` as well as an ENUM:** this box is **not in
strict mode**. Proved on `smartst_test` on 1 Dec — before the constraint
existed, that same insert was *accepted* with warning 1265 and stored
`mode = ''`, the ENUM's invalid-value sentinel. An ENUM is not a guard here. A
CHECK is enforced whatever the `sql_mode` is, so `chk_ct_mode` is what actually
makes a bad mode impossible, and 2b is now its regression test.

`smartst_test` was created before the finding, so the `CREATE TABLE IF NOT
EXISTS` is a no-op there and the constraint went on by hand — section 1 carries
the `ALTER TABLE`, and the warning that MariaDB validates existing rows, so any
leftover `mode = ''` fixture has to go first. **On prod the table does not exist
yet, so the `CREATE` carries both constraints and no `ALTER` is needed.**

The crew groups `Own Car` (1) and `PT Only` (20) are **not touched** by this
migration, or by §6's backfill. §8 retires them, after the DMG.

---

## 2. Endpoints — deploy to `smartst_test`, verify, then prod

Four files, into the same directory as `dietary-get.php` and
`office-notes-get.php`, i.e. served at `/ajax/crew/`:

- [`transport-lib.php`](transport-lib.php) — the vocabulary, the two gates, the crew test, the row shape
- [`transport-get.php`](transport-get.php)
- [`transport-set.php`](transport-set.php)
- [`transport-flags.php`](transport-flags.php)

**All four are new files. Nothing existing is modified**, so there is nothing
to keep for a rollback and nothing live to regress — unlike office notes,
which had to change `list-crew-bulk.php`. A rollback is deleting the four
files.

`transport-lib.php` is a library — it does **not** include `global.php` and is
not reachable as an endpoint. Upload it anyway; the other three include it.

All four are **inert until a GOAT that calls them is running**, so they can sit
on prod ahead of the DMG. That is the order §0.1 wants (step 2 before step 3,
and well before step 7).

After upload, on the box:

```bash
for f in transport-lib.php transport-get.php transport-set.php transport-flags.php; do php -l "$f"; done
```

Then `sha256sum` each one there against `shasum -a 256` locally:

```bash
sha256sum transport-lib.php transport-get.php transport-set.php transport-flags.php
```

The house rules, so they can be checked rather than taken on trust:

```bash
for f in transport-get.php transport-set.php transport-flags.php; do printf '%s global.php=%s\n' "$f" "$(grep -c "include('../../global.php')" "$f")"; done
```

Expect **1** for each — `SS_NO_SMARTY` is defined on the line directly above
that single include in all three.

---

## 3. §2.6 — smoke tests on `smartst_test`

Set up once. `$C` is an **admin** session cookie copied out of a logged-in
browser, `$S` the subject's `users.id` — **not** an EIN, and it must be a
**crew** record (`usergroupID = 3`).

```bash
H='https://<test-host>/ajax/crew'
C='PHPSESSID=<admin-session-cookie>'
L='PHPSESSID=<leadership-session-cookie>'
K='<goat-service-key>'
S=<subject-users-id>
j(){ python3 -m json.tool; }
```

Bodies go in files and are sent with `-d @file`, so nothing in a note has to
survive shell quoting.

**Start from a clean row**, in phpMyAdmin — test 5 depends on it:

```sql
DELETE FROM crew_transport WHERE user_id = <S>;
```

### 0. Not answered reads as 200, not 404

The commonest state on the day this ships, and both Crew Hub and THE GOAT draw
their empty state from it.

```bash
curl -s -w '\nHTTP %{http_code}\n' -b "$C" "$H/transport-get.php?subject=$S" | j
```

Expect `HTTP 200` and `state:"not_answered"`, with `mode`, `label`, `note`,
`updated_at` and `updated_source` all `null` and `confirmed:false`.

### 1. OPS set `car` → get shows `car`, `confirmed:false`, source `goat`

```bash
printf '{"subject":%s,"mode":"car"}' "$S" > /tmp/ct-car.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-car.json "$H/transport-set.php" | j
curl -s -b "$C" "$H/transport-get.php?subject=$S" | j
```

Expect `state:"answered"`, `mode:"car"`, `label:"Own car"`,
**`confirmed:false`**, `updated_source:"goat"`. `confirmed:false` is the point:
an operator typing it is not the crew member confirming it.

### 2. OPS set `other` with no note → 400 with the message

```bash
printf '{"subject":%s,"mode":"other"}' "$S" > /tmp/ct-other-bare.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-other-bare.json "$H/transport-set.php"
```

Expect `HTTP 400` and exactly
`{"error":"Please say how you get to gigs."}`.

With a note it saves:

```bash
printf '{"subject":%s,"mode":"other","note":"Car to Sunshine, train in"}' "$S" > /tmp/ct-other.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-other.json "$H/transport-set.php" | j
```

And the same `other` **is** accepted with no note when convert sends it,
because the apply form has no note box (§2.3, §5.5):

```bash
printf '{"subject":%s,"mode":"other","source":"apply"}' "$S" > /tmp/ct-apply.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-apply.json "$H/transport-set.php" | j
```

Expect `HTTP 200`, `updated_source:"apply"`, `note:null`.

### 3. SELF (service key, own id) set `pt` → `confirmed:true`, source `crewhub`

The asserted `userID` goes on the **query string**. `$_POST` is empty when the
body is JSON, so `goat_acting_user_id()` cannot read it from there — this is
the same constraint Crew Hub's `lib/transport-data.ts` works to (§3).

```bash
printf '{"subject":%s,"mode":"pt"}' "$S" > /tmp/ct-pt.json
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-pt.json "$H/transport-set.php?userID=$S" | j
```

Expect `mode:"pt"`, **`confirmed:true`**, `updated_source:"crewhub"`.

### 4. SELF with a different subject → 403

```bash
printf '{"subject":%s,"mode":"car"}' "$((S + 1))" > /tmp/ct-other-subject.json
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-other-subject.json "$H/transport-set.php?userID=$S"
```

Expect `HTTP 403`. The subject in the body and the asserted id on the query
string must agree, or Crew Hub could write anybody's answer.

Also confirm the reverse — a SELF **read** of somebody else is refused:

```bash
curl -s -o /dev/null -w 'self get other HTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" "$H/transport-get.php?subject=$((S + 1))&userID=$S"
```

Expect **403**.

### 5. SELF `{confirm:true}` on an OPS-set row → mode and note unchanged; `confirmed_at`, `updated_at`, `updated_by` and `updated_source` all moved

**Reset first.** Test 3 left `confirmed_at` set, and an ops edit deliberately
**keeps** an existing `confirmed_at` (§2.3) — so without this the confirm would
be a no-op and the test would pass without proving anything:

```sql
DELETE FROM crew_transport WHERE user_id = <S>;
```

Then OPS sets `lift`, and the crew member agrees with it:

```bash
printf '{"subject":%s,"mode":"lift"}' "$S" > /tmp/ct-lift.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-lift.json "$H/transport-set.php" | j
```

Expect `mode:"lift"`, `confirmed:false`, source `goat`.

```bash
printf '{"subject":%s,"confirm":true}' "$S" > /tmp/ct-confirm.json
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php?userID=$S" | j
```

Expect `mode:"lift"` **unchanged**, `confirmed:true`,
`updated_source:"crewhub"`.

**Then assert all four columns in phpMyAdmin.** The JSON payload does not carry
`updated_by`, and it reports `confirmed` as a boolean rather than the
timestamp, so the table is the only place three of these four can be checked:

```sql
SELECT mode, note, confirmed_at, updated_at, updated_by, updated_source
FROM crew_transport WHERE user_id = <S>;
```

| Column | Expect |
|---|---|
| `mode` | `lift` — **unchanged** by the confirm |
| `note` | `NULL` — **unchanged** by the confirm |
| `confirmed_at` | set, within a minute of now |
| `updated_at` | set, **the same instant as `confirmed_at`** — not the earlier OPS write |
| `updated_by` | **`<S>`, the crew member's own id** — not the admin's |
| `updated_source` | `crewhub` |

`updated_at` and `updated_by` moving is **Mike's decision of 1 Dec**, taken
against §2.3's literal "changes nothing else": leaving them alone made the
record footer read "Crew Hub · \<the day the office edited it>" (§5.2 prints
`{source} · {date}`) — a true source against a stale date. It now reads
**"Crew Hub · \<the day they confirmed>"**.

So the two things to watch here are that `updated_at` **equals**
`confirmed_at`, and that `updated_by` is the **subject's** id and not the
admin's whose session did the test-5 OPS write. If `updated_by` is the admin's,
the confirm wrote `$actorID` from the wrong path.

A confirm with **no row at all** is a 409, not a 500:

```bash
# in phpMyAdmin: DELETE FROM crew_transport WHERE user_id = <S>;
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php?userID=$S"
```

Expect `HTTP 409` `{"error":"There is nothing to confirm yet"}`. Then redo the
test-5 OPS write so there is a row for the tests below.

An OPS session cannot confirm on somebody's behalf:

```bash
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php"
```

Expect `HTTP 400` — `"Only the crew member can confirm their own transport
answer"`. Confirmation is the crew member's word, and nothing else may claim it.

### 6. Leadership session → get and flags **work**, set → 403

**This is the test that distinguishes transport from office notes.** Leadership
must get **200** on the two reads, because Crew Finder runs for them.

```bash
printf '{"user_ids":[%s]}' "$S" > /tmp/ct-flags.json
curl -s -o /dev/null -w 'get   HTTP %{http_code}\n' -b "$L" "$H/transport-get.php?subject=$S"
curl -s -o /dev/null -w 'flags HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php"
curl -s -o /dev/null -w 'set   HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/ct-car.json "$H/transport-set.php"
```

Expect **200, 200, 403**. A 403 on `get` or `flags` would leave leadership with
a Crew Finder that refuses to search whenever either transport tick is on
(§5.3), so this is a functional test, not a permissions formality.

Eyeball the flags body too:

```bash
curl -s -b "$L" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php" | j
```

Expect `{"ok":true,"flags":{"<S>":{"mode":"lift","confirmed":true}}}` — `mode`
and `confirmed` and **nothing else**. The note is deliberately not here: the
Finder never prints it, and up to 3,000 notes per search would be the whole
response.

### 7. Service key, no session → flags refused

```bash
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php"
```

Expect **401**. **Either 401 or 403 passes this test; what must never happen
is a 200.** The brief says 403. The gate is "no session → 401, session with the
wrong cohort → 403", matching `dietary-flags.php` and `office-notes-bulk.php`,
so the service key — which has no session at all — lands on 401. The outcome
the test is checking is the same: the Crew Hub path gets no roster of other
people's answers. Note the body: `{"error":"Not authenticated"}`, never flags.

### 8. A non-crew subject → 400 "Not a crew record"

Transport answers live on crew records only (`usergroupID = 3`). `$A` is a
**non-crew** `users.id` — your own admin account will do.

```bash
A=<your-own-admin-users-id>
curl -s -w '\nget HTTP %{http_code}\n' -b "$C" "$H/transport-get.php?subject=$A"
printf '{"subject":%s,"mode":"car"}' "$A" > /tmp/ct-noncrew.json
curl -s -w '\nset HTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-noncrew.json "$H/transport-set.php"
```

Expect **400 `{"error":"Not a crew record"}`** from both. Confirm nothing was
written:

```sql
SELECT COUNT(*) FROM crew_transport WHERE user_id = <A>;   -- expect 0
```

**This means an operator or a leader cannot record their own transport answer**
— their own `users.id` is not `usergroupID 3`. `dietary-set.php` deliberately
allows that case; transport follows office notes instead. If ops want their own
answers on file, say so and it is a one-line change in
`goat_transport_is_crew()`'s callers.

**Flags behaves differently on purpose:** a non-crew id simply has no row and
is **absent** from the map — no error, no 400.

```bash
printf '{"user_ids":[%s,%s]}' "$S" "$A" > /tmp/ct-flags-mixed.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-flags-mixed.json "$H/transport-flags.php" | j
```

Expect `HTTP 200`, `flags["<S>"]` present, `flags["<A>"]` **absent**. Failing a
whole search over one stale id would cost the Finder every candidate's icon.

### 9. Validation, method and shape

```bash
curl -s -o /dev/null -w 'get no subject    HTTP %{http_code}\n' -b "$C" "$H/transport-get.php"
curl -s -o /dev/null -w 'set GET           HTTP %{http_code}\n' -b "$C" "$H/transport-set.php"
curl -s -o /dev/null -w 'flags GET         HTTP %{http_code}\n' -b "$C" "$H/transport-flags.php"
printf '{"subject":%s,"mode":"bicycle"}' "$S" > /tmp/ct-badmode.json
curl -s -w '\nbad mode\n'        -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-badmode.json  "$H/transport-set.php"
printf '{"subject":%s}' "$S" > /tmp/ct-nomode.json
curl -s -w '\nno mode\n'         -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-nomode.json   "$H/transport-set.php"
printf '{"subject":%s,"mode":"car","source":"migrated"}' "$S" > /tmp/ct-mig.json
curl -s -w '\nsource=migrated\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-mig.json      "$H/transport-set.php"
printf '{"subject":%s,"mode":"car","source":"crewhub"}' "$S" > /tmp/ct-claimhub.json
curl -s -w '\nsource=crewhub\n'  -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-claimhub.json "$H/transport-set.php"
python3 -c "import json;print(json.dumps({'subject':$S,'mode':'other','note':'x'*256}))" > /tmp/ct-longnote.json
curl -s -w '\n256-char note\n'   -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-longnote.json "$H/transport-set.php"
```

Expect, in order: **400** / **405** / **405** / 400 `"mode must be one of car,
pt, lift, other"` / the same 400 / 400 `"source must be goat or apply"` / the
same 400 / 400 `"The note is longer than 255 characters"`.

**`source:"migrated"` and `source:"crewhub"` are both refused on purpose.**
`migrated` belongs to §6's SQL pre-fill and nothing else; `crewhub` is the self
path's to stamp, and nothing may claim a crew member confirmed something they
did not. The CHECK still permits both, so both backfills are unaffected.

Empty flags must encode as `{}`, not `[]`:

```bash
printf '{"user_ids":[]}' > /tmp/ct-flags-empty.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-flags-empty.json "$H/transport-flags.php"
```

Expect exactly `{"ok":true,"flags":{}}`.

### 10. Awkward characters round-trip byte for byte

```bash
python3 - "$S" <<'PY' > /tmp/ct-utf8.json
import json, sys
print(json.dumps({"subject": int(sys.argv[1]), "mode": "other",
                  "note": "O'Brien drives — “sometimes” \U0001f697"}))
PY
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-utf8.json "$H/transport-set.php" | j
```

The note must come back as `O'Brien drives — “sometimes” 🚗` — apostrophe raw
(no `&#39;`), em dash, curly quotes and the car intact. Confirm in phpMyAdmin
too, so it is the stored bytes you are looking at and not a JSON round trip:

```sql
SELECT note FROM crew_transport WHERE user_id = <S>;
```

### Tidy up the test rows

```sql
START TRANSACTION;
DELETE FROM crew_transport WHERE user_id = <S>;
SELECT COUNT(*) FROM crew_transport WHERE user_id = <S>;   -- expect 0
COMMIT;
```

```bash
rm -f /tmp/ct-*.json
```

---

## 4. Then prod

The same four files to prod `ajax/crew/`, `php -l` each, `sha256sum` against
local. **No fixtures on prod**, and no test rows — the §6 and §6b verification
counts are read straight off this table and a stray `999999` row would show up
in them.

All four are inert until a GOAT that calls them is running, so they can sit
live on prod ahead of the DMG. Nothing existing changes, so unlike office
notes' `list-crew-bulk.php` there is no cohort that loses anything the moment
this lands.

---

## 5. Backfills — prod only, in this order, immediately before the DMG

1. [`BACKFILL-crew-transport-from-groups.sql`](BACKFILL-crew-transport-from-groups.sql)
   — §6. Own Car (1) → `car`, PT Only (20) → `pt`. **Step 0 gates the file:**
   confirm the two group names, and `both_groups` must be **0**. Expect ~482
   rows. Write section 2a's breakdown down.
2. [`BACKFILL-crew-transport-from-applications.md`](BACKFILL-crew-transport-from-applications.md)
   — §6b (addendum B2). Generate in Supabase, run in phpMyAdmin. Expect 212
   candidate rows, of which only the non-overlapping ones insert. Verify
   against step 1's breakdown that **nothing in `migrated` changed**.

Both are `INSERT IGNORE` and both are re-runnable. The precedence they
implement is **Crew Hub answer > group pre-fill > application**, and it falls
out of the order plus `INSERT IGNORE` rather than being enforced anywhere.

**Neither writes `confirmed_at`.** Every backfilled row shows as "From our
records — is this right?" on Crew Hub and "(not yet confirmed by them)" in THE
GOAT, which is the whole point of the §7 notice.

---

## Notes

- **The gate is the SESSION cohort**, via `goat_transport_can_read_others()` /
  `goat_transport_can_write_others()` → `goat_user_cohort()`. Never
  `goat_can_read_all()`, which also admits the Crew Hub service key, and never
  a cohort derived from an asserted acting id. The reasoning is written out at
  length in `transport-lib.php`.
- **Read is wider than write, and that is deliberate.** Leadership reads
  (Crew Finder) and does not write (no Edit link, and a 403 behind it). This is
  the only place in the three crew-record features where the two sets differ.
- **No row means not answered.** There is no `not_answered` mode in the ENUM
  and no 404 anywhere — `transport-get.php` answers 200 with
  `state:"not_answered"`, and `transport-flags.php` leaves the id out of the
  map. Both surfaces draw their empty state from that, which is what makes
  "crew who haven't answered are left out of Own car only" (§5.3) fall out of
  the data rather than needing a rule.
- **Five copies of the vocabulary**, not the brief's four — addendum B1 adds
  `app.py`'s `TRANSPORT_LABELS`. `transport-lib.php`'s
  `goat_transport_modes()` is authoritative, and its comment names all five
  plus the ENUM. **Adding a code is a change in six places**, and the ENUM
  would refuse the new value until altered.
- **A note is required for `other` from `goat` and `crewhub`, and not from
  `apply`.** The apply form has no note box; convert passes the applicant's raw
  words instead (§5.5). That is why `MIGRATION-crew-transport.sql` has no CHECK
  tying `other` to a non-null note — it would refuse good convert writes.
- **`confirmed_at` survives an ops edit.** An operator correcting a typo must
  not silently un-confirm an answer the crew member gave. The read is
  `FOR UPDATE` so the value kept is the one this write is actually replacing
  and not one a concurrent Crew Hub confirm has just set — same reasoning as
  `dietary-set.php`.
- **`transport-flags.php` must answer with an error status when it fails**, not
  an empty map. §5.3 has the Finder **refuse to search** when either transport
  tick is on and the flags read failed — the licence filter's principle, that a
  filter does not run on absent data. THE GOAT can only tell "nobody matched"
  from "I could not check" if this returns a 500. §9 test 5 proves it by
  renaming the file on test.
- **This MariaDB is not in strict mode, so the application layer is the length
  check.** An over-long `VARCHAR` truncates silently here rather than being
  refused, so a 256-character note would be stored cut to 255 with a warning
  nobody reads. `transport-set.php` enforces the 255 limit itself in PHP
  (`goat_transport_len()` against `goat_transport_max_note()`) and answers 400
  — **it must keep doing so**, and the same applies to `dietary-set.php`'s 300
  and `office-notes-add.php`'s 4,000, which were written against the same box
  for the same reason. The §9 validation test sends a 256-character note
  precisely to prove the PHP check is still there. `mode` and `updated_source`
  are covered at the database by `chk_ct_mode` and `chk_ct_source`, which hold
  whatever the `sql_mode` is; the lengths are not, and cannot be.
- **Which timezone the clock is in is still open**, exactly as it is for
  dietary and office notes. `updated_at` and `confirmed_at` are written with
  PHP's `date('Y-m-d H:i:s')`; nothing in `ajax/crew/` calls
  `date_default_timezone_set()`. The §6 backfill uses the **database's**
  `NOW()` instead, which is the one place the two clocks meet — harmless, since
  nothing compares them, but it is why a `migrated` row's date is "the day of
  the backfill". To settle it, on the box:
  ```bash
  php -r 'echo date_default_timezone_get(), " ", date("Y-m-d H:i:s T"), "\n";'
  ```
  and compare with `SELECT NOW(), @@session.time_zone;`. If it is not
  Melbourne, that is one decision taken across dietary, office notes and
  transport together, not a change to make here alone.
- **Nothing is soft-deleted and there is no history.** One row per crew member,
  overwritten in place by `ON DUPLICATE KEY UPDATE`. An answer changed by
  mistake is not recoverable from this table — the brief asks for one answer
  per person (§0), so that is the design, but it is worth knowing before
  somebody asks "what did they say last month".
