# Deploy runbook — Crew transport **v2**, SmartStaff side (addendum 3 §F1, §F2)

`BRIEF-crew-transport-addendum-3.md` **§F1 and §F2**. Addendum 3 **supersedes
the brief and addenda 1–2 wherever they differ**, and this runbook is cut for
it: the four modes (`car` / `pt` / `lift` / `other`) and the note are **gone**,
replaced by one Yes/No question —

> **For transport to events outside the metropolitan area, do you own or have
> access to a vehicle you can use?**  Yes / No

**This is the SmartStaff half only.** THE GOAT (§F5), Crew Hub (§F0, §F6) and
the Apply form (§F4) are separate sessions and separate repos.

**The access rule, in one line:** read others = admin, operations **and
leadership**; write others = admin, operations. Leadership reads transport and
does not write it — the deliberate difference from office notes, whose addendum
A2 cut leadership out. Crew Hub's service key reaches **its own record only**,
read and write, and never a roster. **Unchanged by addendum 3** (§E preamble:
"Everything not mentioned here stays as built").

**What changed from v1, in the shapes:**

| | v1 | v2 |
|---|---|---|
| column | `mode` ENUM + `note` VARCHAR(255) | `has_vehicle` TINYINT(1), no note |
| get | `mode`, `label`, `note` | `has_vehicle` (bool), `label` |
| set body | `{subject, mode, note}` | `{subject, has_vehicle}` — **JSON boolean** |
| flags | `{mode, confirmed}` | `{has_vehicle, confirmed}` |
| Finder | "Own car only" + "Exclude PT-only" | **one** tick, "Has a vehicle" |

**§F8's order:** F0 (hide Crew Hub) is already done and is not in this file.
This runbook is **step 2** — F1 + F2 on test, test them, then prod. The
backfills, the GOAT release and the unhide are **release day** and come after.

---

## Results, 1 Dec 2026 — §F8 step 2 is **done on both boxes**

| | |
|---|---|
| `smartst_test` | migration run; **§3 tests 0–11 all pass** |
| prod | migration run (found already on v2 — see §0); **smoke pass** |

Both boxes are on these four files, `sha256` short:

| File | |
|---|---|
| `transport-lib.php` | `e283cfec` |
| `transport-get.php` | `eea52c30` |
| `transport-set.php` | `5ec73ddb` |
| `transport-flags.php` | `e21460df` |

Full hashes are in the 02a1367 commit message's hand-back; `shasum -a 256` on
each box must match these before anything is called live.

**So the steps below are now a re-run and a rollback reference, not a to-do.**
Read §0 before touching either box again — its `SHOW COLUMNS` check exists
because of what was found on prod that day. The remaining §F work (the
backfills §F3, THE GOAT §F5, Crew Hub §F6, the Apply form §F4) is release day
and belongs to other sessions.

---

## 0. The prod gate — run this **before** anything else

The v2 migration **drops** `crew_transport`. That is only safe while the table
holds nothing but test rows. §F1: "The table holds only test rows on test, and
one test row (EIN 5925) on prod."

**In phpMyAdmin, on prod (`smartst_smartstaff`), run BOTH:**

```sql
SELECT COUNT(*) AS rows_now FROM crew_transport;
```

```sql
SHOW COLUMNS FROM crew_transport;
```

**The count alone is not enough, and 1 Dec proved it.** Prod was found with
`COUNT(*) = 0` — which this runbook originally read as "you are on the wrong
database" — when in fact **section 1 had already been run there earlier that
day** and the table was already on v2, empty and correct. Reading the count on
its own would have had somebody hunting a connection problem that did not
exist, or re-running a `DROP` against the right table for the wrong reason.

`SHOW COLUMNS` is what tells the two apart. **Read it first:**

| `SHOW COLUMNS` shows | You are on | Then |
|---|---|---|
| `has_vehicle`, no `mode`, no `note` | **v2 already** | Section 1 has run here. **Skip it** — do not re-`DROP`. Go to §2. |
| `mode` + `note`, no `has_vehicle` | **v1 still** | Read the count below. |
| the table does not exist | **neither** | Wrong database, or someone dropped it. Check before creating anything. |

**On v1, then, the count:**

| `COUNT(*)` | Means | Then |
|---|---|---|
| exactly **1** | the EIN 5925 test row, `users.id` 9734, from the 1 Dec prod test | **Go ahead.** Record it (below), then section 1. |
| **more than 1** | crew have answered the live v1 form between the §F0 hide and now | **STOP.** Those answers must be **mapped** to `has_vehicle` (§E2: `car` → 1, `pt` / `lift` → 0, `other` and free text → no row) and re-inserted, not dropped. Mike decides; this runbook does not cover it. |
| **0** | the v1 table exists but is empty — the 1 Dec test row was cleaned up | Nothing to lose. Go ahead. |

Record the row before it goes (v1 only — these columns do not exist on v2):

```sql
SELECT user_id, mode, note, confirmed_at, updated_at, updated_source
FROM crew_transport;
```

The count and this row dump are **section 0** of the migration file and can be
run from there. **`SHOW COLUMNS` is not in that file** — it was added here after
the 1 Dec finding; run it from this page.

---

## 1. Migration — `smartst_test` first, then prod

File: [`MIGRATION-crew-transport-v2.sql`](MIGRATION-crew-transport-v2.sql)

The v1 file, [`MIGRATION-crew-transport.sql`](MIGRATION-crew-transport.sql), is
now headed **SUPERSEDED — DO NOT RUN**. It is kept for the reasoning in it, not
to be run.

phpMyAdmin, **one statement at a time**. Section 0 is the gate above; section 1
is the `DROP` + `CREATE`; section 2 is the verification, fixtures and all, on
`smartst_test` only; section 3 says what to run on prod (0, then 1, then 2a by
inspection).

**`DROP TABLE IF EXISTS` then a plain `CREATE`**, not `CREATE IF NOT EXISTS`.
v1's `IF NOT EXISTS` is exactly how `smartst_test` ended up without
`chk_ct_mode` and needing an `ALTER` by hand. An unconditional drop puts both
constraints on every box, every time, and there is no `ALTER` path to remember.

### Watch 2b, 2c and 2d

- **2b** inserts `has_vehicle = 2` and must **fail with error 4025,
  `CONSTRAINT chk_ct_vehicle failed`**. A warning with no error means
  `chk_ct_vehicle` is not on the table — go back to 2a.
- **2c** inserts `updated_source = 'phone'` and must **fail with 4025,
  `CONSTRAINT chk_ct_source failed`**.
- **2d is the one that must NOT fail**, and that is the point of it. It inserts
  the **string** `'yes'` and on this box the row **lands**, with warning 1366
  and `has_vehicle = 0`.

**Why 2d matters.** This box is **not in strict mode** — proved on
`smartst_test` on 1 Dec against the v1 table, where `mode = 'bicycle'` was
*accepted* with warning 1265 and stored the ENUM's `''` sentinel. Restated for a
TINYINT: `'yes'` is coerced to `0` **before** `chk_ct_vehicle` sees it, and `0`
is a legal value. So the constraint stops `2` and `-1` and **cannot** stop
`'yes'` — and `'yes'` stored as `0` records **No** for somebody who said
**Yes**. There is no CHECK that catches it.

**`transport-set.php` is therefore the only guard**, and it answers 400 unless
`has_vehicle` is a real JSON boolean (`is_bool()` on the decoded body). The §3
validation tests below are that guard's regression test and **are not
optional**.

The crew groups `Own Car` (1) and `PT Only` (20) are **not touched** by this
migration, or by §F3's backfill. §F8 step 4 retires them, after the release.

---

## 2. Endpoints — deploy to `smartst_test`, verify, then prod

**Same four files, same paths as v1** — this is an edit, not a new deployment:

- [`transport-lib.php`](transport-lib.php) — the question, the two labels, the two gates, the crew test, the row shape
- [`transport-get.php`](transport-get.php)
- [`transport-set.php`](transport-set.php)
- [`transport-flags.php`](transport-flags.php)

Into the same directory as `dietary-get.php` and `office-notes-get.php`, i.e.
served at `/ajax/crew/`.

**All four are MODIFIED, not new.** That is the difference from v1's deploy:
there are v1 copies live on test and on prod, so **keep them** — a rollback is
putting the v1 four back, not deleting four files.

**Back them up OUTSIDE THE DOCROOT**, into a per-box directory in the home
directory:

```bash
mkdir -p ~/backups/transport-v1-test
```

```bash
for f in transport-lib.php transport-get.php transport-set.php transport-flags.php; do cp "$f" ~/backups/transport-v1-test/; done
```

On prod, `transport-v1-prod` instead — one directory per box, never a shared
one. The two sets of four files are not interchangeable and a rollback that
restored test's copies onto prod would be silent.

```bash
ls -l ~/backups/transport-v1-test/
```

Expect the four files. **Then** overwrite the live ones.

> **Never `cp "$f" "$f.v1"` in place.** Apache here serves `*.php.v1` as
> **plain text** — the handler is matched on the `.php` suffix, which
> `.php.v1` does not have — so a backup sitting beside the live file publishes
> the full source of all four endpoints to anyone who guesses the name,
> `transport-lib.php.v1` included. That is the file carrying the service-key
> and cohort reasoning. The same applies to `.bak`, `.old`, `.orig` and a
> dated suffix: **anything after `.php` takes the handler off.** This is why
> the `.pre-slice2` copies elsewhere in this repo are a problem wherever they
> are on a live box, not a pattern to follow.

**The v1 endpoints and the v2 table are incompatible in both directions**, so
the migration and the PHP go together: v1 PHP against the v2 table fails on
`Unknown column 'mode'`, and v2 PHP against the v1 table fails on `has_vehicle`.
Do not leave a box half-done. **Nothing calls either until a GOAT that does is
running** (§F5 is a separate session), so the window is harmless as long as it
is short.

`transport-lib.php` is a library — it does **not** include `global.php` and is
not reachable as an endpoint. Upload it anyway; the other three include it. It
carries the **authoritative** copy of the question text and the two labels
(§F2); the other three copies are THE GOAT's `TRANSPORT_LABELS` (app.py +
index.html), Crew Hub's `lib/transport.ts` and the Apply form's legend.

### After upload, on the box

**`sha256sum` before `php -l`** — check you are linting the file you meant to
send, not the one that was already there:

```bash
sha256sum transport-lib.php transport-get.php transport-set.php transport-flags.php
```

Against `shasum -a 256` locally. Then:

```bash
for f in transport-lib.php transport-get.php transport-set.php transport-flags.php; do php -l "$f"; done
```

The house rules, so they can be checked rather than taken on trust:

```bash
for f in transport-get.php transport-set.php transport-flags.php; do printf '%s global.php=%s\n' "$f" "$(grep -c "include('../../global.php')" "$f")"; done
```

Expect **1** for each — `SS_NO_SMARTY` is defined on the line directly above
that single include in all three.

And confirm the v1 vocabulary is really gone from the **code** of what you
uploaded. The comments still discuss `mode` and the note — deliberately, so the
removal is documented where somebody would look to put them back — so the gate
skips comment lines:

```bash
for f in transport-*.php; do printf '%s v1-leftovers=%s\n' "$f" "$(grep -v '^[[:space:]]*/\*' "$f" | grep -c "goat_transport_modes\|goat_transport_max_note\|goat_transport_len\|\['mode'\]\|\['note'\]")"; done
```

Expect **0** for all four. A non-zero count means a v1 file went up, or a merge
put part of one back.

---

## 3. Smoke tests on `smartst_test`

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

Bodies go in files and are sent with `-d @file`, so nothing has to survive
shell quoting.

> **Before you start:** the test box has been mid-upgrade to `mysqli` before
> now, which breaks these endpoints there with a 403 or an empty body and looks
> exactly like a permissions bug. If test 0 answers oddly, check the box is
> alive on a known-good endpoint (`dietary-get.php`) before debugging anything
> here.

**Start from a clean row**, in phpMyAdmin — test 5 depends on it:

```sql
DELETE FROM crew_transport WHERE user_id = <S>;
```

### 0. Not answered reads as 200, not 404

The state of **every crew member** the moment the v2 table is created, and
Crew Hub and THE GOAT both draw their empty state from it.

```bash
curl -s -w '\nHTTP %{http_code}\n' -b "$C" "$H/transport-get.php?subject=$S" | j
```

Expect `HTTP 200`, `state:"not_answered"`, `has_vehicle:null`, `label:null`,
`updated_at:null`, `updated_source:null`, `confirmed:false`. **No `mode` key and
no `note` key anywhere in the body.**

### 1. OPS set `true` → Yes, `confirmed:false`, source `goat`

```bash
printf '{"subject":%s,"has_vehicle":true}' "$S" > /tmp/ct-yes.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-yes.json "$H/transport-set.php" | j
curl -s -b "$C" "$H/transport-get.php?subject=$S" | j
```

Expect `state:"answered"`, **`has_vehicle:true`** — the JSON literal `true`, not
`1` and not `"1"` — `label:"Yes"`, **`confirmed:false`**,
`updated_source:"goat"`. `confirmed:false` is the point: an operator typing it
is not the crew member confirming it.

The literal type matters. PDO hands the TINYINT back as a string, and a client
doing `if (r.has_vehicle)` on `"0"` would read No as Yes — i.e. offer a regional
call to somebody with no vehicle. If this prints `1` or `"1"`, the cast in
`goat_transport_payload()` has gone.

### 2. OPS set `false` → No

```bash
printf '{"subject":%s,"has_vehicle":false}' "$S" > /tmp/ct-no.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-no.json "$H/transport-set.php" | j
```

Expect `HTTP 200`, **`has_vehicle:false`** (the literal `false`, not `0`),
`label:"No"`, `state:"answered"`.

**`false` must not read as "not answered".** `state` is `"answered"` and the row
exists — that distinction is the whole of §F5's "No vehicle" vs "Vehicle not
answered" exclusion reasons.

And `source:"apply"` still works, for convert (§F5):

```bash
printf '{"subject":%s,"has_vehicle":true,"source":"apply"}' "$S" > /tmp/ct-apply.json
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-apply.json "$H/transport-set.php" | j
```

Expect `HTTP 200`, `updated_source:"apply"`, `has_vehicle:true`.

### 3. **The four refused values** — the test that protects the answer

**This is the most important test in the file.** The database cannot catch any
of these (migration 2d proves it), so the PHP is the only guard. All four must
be **400 `{"error":"has_vehicle must be true or false"}`**:

```bash
printf '{"subject":%s}' "$S"                      > /tmp/ct-v-missing.json
printf '{"subject":%s,"has_vehicle":"yes"}' "$S"  > /tmp/ct-v-yes.json
printf '{"subject":%s,"has_vehicle":1}' "$S"      > /tmp/ct-v-1.json
printf '{"subject":%s,"has_vehicle":null}' "$S"   > /tmp/ct-v-null.json
for f in missing yes 1 null; do
  printf '%-8s ' "$f"
  curl -s -w ' HTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @"/tmp/ct-v-$f.json" "$H/transport-set.php"
done
```

Expect **400** four times, each with exactly
`{"error":"has_vehicle must be true or false"}`.

`"yes"` is the one that matters most: it is what a v1-shaped or hand-rolled
client sends, and the column would store it as **0** — **No for somebody who
said Yes** — with no error anywhere. `1` and `0` are refused too, deliberately:
a two-valued answer that decides whether somebody is offered a regional call
does not get loose casting, where `(bool)"false"` is `true` and `intval("yes")`
is `0`.

Also worth a look — `0`, and a v1 body:

```bash
printf '{"subject":%s,"has_vehicle":0}' "$S"          > /tmp/ct-v-zero.json
printf '{"subject":%s,"mode":"car"}' "$S"             > /tmp/ct-v1body.json
curl -s -w '\n0        HTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-v-zero.json "$H/transport-set.php"
curl -s -w '\nv1 mode  HTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-v1body.json "$H/transport-set.php"
```

Both **400**, same message. A v1 client is told it is wrong rather than quietly
translated.

Confirm none of the six wrote anything — the row is still test 2's `apply` row:

```sql
SELECT has_vehicle, updated_source FROM crew_transport WHERE user_id = <S>;
-- expect 1, apply
```

### 4. SELF (service key, own id) set → `confirmed:true`, source `crewhub`

The asserted `userID` goes on the **query string**. `$_POST` is empty when the
body is JSON, so `goat_acting_user_id()` cannot read it from there — the same
constraint Crew Hub's `lib/transport-data.ts` works to (§F6).

```bash
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-no.json "$H/transport-set.php?userID=$S" | j
```

Expect `has_vehicle:false`, `label:"No"`, **`confirmed:true`**,
`updated_source:"crewhub"`.

### 5. SELF with a different subject → 403

```bash
printf '{"subject":%s,"has_vehicle":true}' "$((S + 1))" > /tmp/ct-other-subject.json
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-other-subject.json "$H/transport-set.php?userID=$S"
```

Expect `HTTP 403`. The subject in the body and the asserted id on the query
string must agree, or Crew Hub could write anybody's answer.

Also confirm the reverse — a SELF **read** of somebody else is refused:

```bash
curl -s -o /dev/null -w 'self get other HTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" "$H/transport-get.php?subject=$((S + 1))&userID=$S"
```

Expect **403**.

### 6. SELF `{confirm:true}` on an OPS-set row → answer unchanged; `confirmed_at`, `updated_at`, `updated_by` and `updated_source` all moved

**Reset first.** Test 4 left `confirmed_at` set, and an ops edit deliberately
**keeps** an existing `confirmed_at` — so without this the confirm would be a
no-op and the test would pass without proving anything:

```sql
DELETE FROM crew_transport WHERE user_id = <S>;
```

Then OPS sets Yes, and the crew member agrees with it:

```bash
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-yes.json "$H/transport-set.php" | j
```

Expect `has_vehicle:true`, `confirmed:false`, source `goat`.

```bash
printf '{"subject":%s,"confirm":true}' "$S" > /tmp/ct-confirm.json
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php?userID=$S" | j
```

Expect `has_vehicle:true` **unchanged**, `confirmed:true`,
`updated_source:"crewhub"`.

**Then assert all four columns in phpMyAdmin.** The payload does not carry
`updated_by`, and it reports `confirmed` as a boolean rather than the timestamp,
so the table is the only place three of these four can be checked:

```sql
SELECT has_vehicle, confirmed_at, updated_at, updated_by, updated_source
FROM crew_transport WHERE user_id = <S>;
```

| Column | Expect |
|---|---|
| `has_vehicle` | `1` — **unchanged** by the confirm |
| `confirmed_at` | set, within a minute of now |
| `updated_at` | set, **the same instant as `confirmed_at`** — not the earlier OPS write |
| `updated_by` | **`<S>`, the crew member's own id** — not the admin's |
| `updated_source` | `crewhub` |

`updated_at` and `updated_by` moving is **Mike's decision of 1 Dec**, taken
against §2.3's literal "changes nothing else": leaving them alone made the
record footer read "Crew Hub · \<the day the office edited it>" (§F5 prints
`{source} · {date}`) — a true source against a stale date. It now reads
**"Crew Hub · \<the day they confirmed>"**.

So the two things to watch are that `updated_at` **equals** `confirmed_at`, and
that `updated_by` is the **subject's** id and not the admin's whose session did
the OPS write. If `updated_by` is the admin's, the confirm wrote `$actorID` from
the wrong path.

A confirm with **no row at all** is a 409, not a 500:

```bash
# in phpMyAdmin: DELETE FROM crew_transport WHERE user_id = <S>;
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php?userID=$S"
```

Expect `HTTP 409` `{"error":"There is nothing to confirm yet"}`. Then redo the
OPS write above so there is a row for the tests below.

An OPS session cannot confirm on somebody's behalf:

```bash
curl -s -w '\nHTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-confirm.json "$H/transport-set.php"
```

Expect `HTTP 400` — `"Only the crew member can confirm their own transport
answer"`. Confirmation is the crew member's word, and nothing else may claim it.

### 7. Flags

```bash
printf '{"user_ids":[%s]}' "$S" > /tmp/ct-flags.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php" | j
```

Expect `{"ok":true,"flags":{"<S>":{"has_vehicle":true,"confirmed":true}}}` —
`has_vehicle` and `confirmed` and **nothing else**, and `has_vehicle` as a JSON
boolean, not `"1"`.

Empty flags must encode as `{}`, not `[]`:

```bash
printf '{"user_ids":[]}' > /tmp/ct-flags-empty.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-flags-empty.json "$H/transport-flags.php"
```

Expect exactly `{"ok":true,"flags":{}}`.

An id with **no row is absent**, not `false` — that is what makes "crew who
haven't answered are left out" (§F5) fall out of the data:

```bash
printf '{"user_ids":[%s,%s]}' "$S" "$((S + 99999))" > /tmp/ct-flags-mixed.json
curl -s -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-flags-mixed.json "$H/transport-flags.php" | j
```

Expect `flags["<S>"]` present and the other id **absent** — not present with
`has_vehicle:false`. A caller that cannot tell absent from `false` would show
"No vehicle" for somebody who was never asked, and §F5 has two distinct
exclusion reasons for exactly that difference.

### 8. Leadership session → get and flags **work**, set → 403

**This is the test that distinguishes transport from office notes.** Leadership
must get **200** on the two reads, because Crew Finder runs for them.

```bash
curl -s -o /dev/null -w 'get   HTTP %{http_code}\n' -b "$L" "$H/transport-get.php?subject=$S"
curl -s -o /dev/null -w 'flags HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php"
curl -s -o /dev/null -w 'set   HTTP %{http_code}\n' -b "$L" -H 'Content-Type: application/json' -d @/tmp/ct-yes.json "$H/transport-set.php"
```

Expect **200, 200, 403**. A 403 on `get` or `flags` would leave leadership with
a Crew Finder that refuses to search whenever the vehicle tick is on (§F5), so
this is a functional test, not a permissions formality.

### 9. Service key, no session → flags refused

```bash
curl -s -w '\nHTTP %{http_code}\n' -H "X-Goat-Service-Key: $K" -H 'Content-Type: application/json' -d @/tmp/ct-flags.json "$H/transport-flags.php"
```

Expect **401**. **Either 401 or 403 passes this test; what must never happen is
a 200.** The brief says 403. The gate is "no session → 401, session with the
wrong cohort → 403", matching `dietary-flags.php` and `office-notes-bulk.php`,
so the service key — which has no session at all — lands on 401. The outcome
being checked is the same: the Crew Hub path gets no roster of other people's
answers. Note the body: `{"error":"Not authenticated"}`, never flags.

### 10. A non-crew subject → 400 "Not a crew record"

Answers live on crew records only (`usergroupID = 3`). `$A` is a **non-crew**
`users.id` — your own admin account will do.

```bash
A=<your-own-admin-users-id>
curl -s -w '\nget HTTP %{http_code}\n' -b "$C" "$H/transport-get.php?subject=$A"
printf '{"subject":%s,"has_vehicle":true}' "$A" > /tmp/ct-noncrew.json
curl -s -w '\nset HTTP %{http_code}\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-noncrew.json "$H/transport-set.php"
```

Expect **400 `{"error":"Not a crew record"}`** from both. Confirm nothing was
written:

```sql
SELECT COUNT(*) FROM crew_transport WHERE user_id = <A>;   -- expect 0
```

**This means an operator or a leader cannot record their own answer** — their
own `users.id` is not `usergroupID 3`. `dietary-set.php` deliberately allows
that case; transport follows office notes instead.

**Flags behaves differently on purpose:** a non-crew id simply has no row and is
**absent** from the map — no error, no 400 (test 7).

### 11. Method, shape and source

```bash
curl -s -o /dev/null -w 'get no subject    HTTP %{http_code}\n' -b "$C" "$H/transport-get.php"
curl -s -o /dev/null -w 'set GET           HTTP %{http_code}\n' -b "$C" "$H/transport-set.php"
curl -s -o /dev/null -w 'flags GET         HTTP %{http_code}\n' -b "$C" "$H/transport-flags.php"
printf '{"subject":%s,"has_vehicle":true,"source":"migrated"}' "$S" > /tmp/ct-mig.json
curl -s -w '\nsource=migrated\n' -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-mig.json      "$H/transport-set.php"
printf '{"subject":%s,"has_vehicle":true,"source":"crewhub"}' "$S" > /tmp/ct-claimhub.json
curl -s -w '\nsource=crewhub\n'  -b "$C" -H 'Content-Type: application/json' -d @/tmp/ct-claimhub.json "$H/transport-set.php"
```

Expect, in order: **400** / **405** / **405** / 400 `"source must be goat or
apply"` / the same 400.

**`source:"migrated"` and `source:"crewhub"` are both refused on purpose.**
`migrated` belongs to §F3's SQL pre-fill and nothing else; `crewhub` is the self
path's to stamp, and nothing may claim a crew member confirmed something they
did not. `chk_ct_source` still permits both, so both backfills are unaffected.

### 12. SQL-level constraints

Run migration section **2b** (`has_vehicle = 2` → error 4025,
`chk_ct_vehicle`), **2c** (`updated_source = 'phone'` → error 4025,
`chk_ct_source`) and **2d** (`'yes'` → **inserts** as 0, warning 1366) if you
have not already. 2d has no SQL fix — §3 test 3 is its guard, in PHP.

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

1. **Section 0's gate** — `COUNT(*)` must be exactly **1**. Stop if it is not.
2. Migration section 1 (`DROP` + `CREATE`), then 2a by inspection. **No
   fixtures on prod**, and no test rows — the §F3 verification counts are read
   straight off this table and a stray `999999` row would show up in them.
3. The same four PHP files to prod `ajax/crew/`, `sha256sum` against local
   **then** `php -l` each. Back the v1 four up to
   `~/backups/transport-v1-prod/` first — **outside the docroot**, for the
   reason in §2.

**The table and the PHP go together on each box**, for the reason in §2: the v1
and v2 shapes are incompatible in both directions. Nothing calls either until
the §F5 GOAT ships, so both can sit live on prod ahead of the release — which is
the order §F8 wants (step 2 before step 3).

**Rollback, both halves — the PHP alone is not a rollback.** The v1 endpoints
against the v2 table fail on `Unknown column 'mode'`, so restoring the files
without restoring the table leaves the box broken in the other direction:

1. **The files:** copy the four back out of `~/backups/transport-v1-<box>/`
   into `ajax/crew/`, then `php -l` each and `sha256sum` them against that
   backup directory.
2. **The table:** `DROP TABLE crew_transport`, then
   [`MIGRATION-crew-transport.sql`](MIGRATION-crew-transport.sql) section 1
   (the v1 `CREATE`) — the one case where running that superseded file is
   correct. On a box where it lands as a no-op because the table is still
   there, check `SHOW COLUMNS` shows `mode` and `note` before trusting it.

**It loses every v2 answer**, because the shapes do not map back — `false`
could have been `pt` or `lift`, and v1 has no "no vehicle" value to put it in.
Before release day there is nothing to lose; after the §F3 backfills there is.

---

## 5. Backfills — release day, prod only, **not now**

§F8 step 4, immediately before the GOAT release and the Crew Hub unhide. They
are **not** part of this runbook's deploy; they are re-cut against the Yes/No
mapping (§F3) and listed here only so the order is visible:

1. `BACKFILL-crew-transport-from-groups.sql` — Own Car (1) → `has_vehicle = 1`,
   PT Only (20) → `has_vehicle = 0`, in both groups → **stop**.
2. `BACKFILL-crew-transport-from-applications.md` — Supabase generator, run in
   phpMyAdmin. `lower(trim(transport))`: `car` / `yes` → **1**;
   `public transport` / `no` / `lift…` → **0**; `other`, free text, blank →
   **no row**.

**Both files are still v1** (they write `mode`) and will not run against the v2
table. Re-cutting them is §F3's own job, in another session.

Precedence is **Crew Hub answer > group pre-fill > application**, all
`INSERT IGNORE`, and it falls out of the order rather than being enforced
anywhere. **Neither writes `confirmed_at`** — every backfilled row shows as
"From our records — is this right?" on Crew Hub and "Not answered"/unconfirmed
in THE GOAT, which is the whole point of the §F7 notice.

---

## Notes

- **One Yes/No question, four copies of the wording.** `transport-lib.php`'s
  `goat_transport_question()` and `goat_transport_labels()` are authoritative;
  the others are THE GOAT's `TRANSPORT_LABELS` (app.py **and**
  templates/index.html), Crew Hub's `lib/transport.ts` and the Apply form's
  legend (§F4). **Changing the wording is a change in all four at once.** Unlike
  v1 there is no ENUM to alter as well — which also means the database no longer
  refuses a surface that has drifted. Four places, and nothing to catch you.
- **`has_vehicle` is a JSON boolean in both directions.** In: `is_bool()` or
  400. Out: cast from the TINYINT in `goat_transport_payload()` and in
  `transport-flags.php`, because PDO returns it as `"0"`/`"1"` here and `"0"` is
  truthy in JavaScript.
- **The database cannot validate the type, only the range.** `chk_ct_vehicle`
  stops `2`; it cannot stop `'yes'`, which this non-strict box coerces to `0`
  before the constraint runs. Migration 2d demonstrates it. **The PHP check in
  `transport-set.php` is the only guard against recording No for somebody who
  said Yes**, and §3 test 3 is its regression test.
- **No note, anywhere** (§E4). The column, the 255-character limit,
  `goat_transport_max_note()`, `goat_transport_len()` and the "required for
  other" rule are all gone. v1's length-check reasoning still applies to
  `dietary-set.php`'s 300 and `office-notes-add.php`'s 4,000, which were written
  against the same non-strict box for the same reason — transport simply has no
  string left to check.
- **The gate is the SESSION cohort**, via `goat_transport_can_read_others()` /
  `goat_transport_can_write_others()` → `goat_user_cohort()`. Never
  `goat_can_read_all()`, which also admits the Crew Hub service key, and never a
  cohort derived from an asserted acting id. The reasoning is written out at
  length in `transport-lib.php`.
- **Read is wider than write, and that is deliberate.** Leadership reads (Crew
  Finder) and does not write (no Edit link, and a 403 behind it). The only place
  in the three crew-record features where the two sets differ.
- **No row means not answered, and `false` is not "not answered".** There is no
  third value and no 404 — `transport-get.php` answers 200 with
  `state:"not_answered"`, and `transport-flags.php` leaves the id out of the map.
  §F5 draws two different exclusion reasons off that distinction, "No vehicle"
  and "Vehicle not answered", so a client that conflates them is wrong in a way
  the endpoints are not.
- **`confirmed_at` survives an ops edit.** An operator correcting a mistake must
  not silently un-confirm an answer the crew member gave. The read is
  `FOR UPDATE` so the value kept is the one this write is actually replacing and
  not one a concurrent Crew Hub confirm has just set — same reasoning as
  `dietary-set.php`.
- **`transport-flags.php` must answer with an error status when it fails**, not
  an empty map. §F5 keeps §5.3's rule: the Finder **refuses to search** when the
  vehicle tick is on and the flags read failed — the licence filter's principle,
  that a filter does not run on absent data. THE GOAT can only tell "nobody
  matched" from "I could not check" if this returns a 500. Prove it by renaming
  the file on test.
- **Which timezone the clock is in is still open**, exactly as for dietary and
  office notes. `updated_at` and `confirmed_at` are written with PHP's
  `date('Y-m-d H:i:s')`; nothing in `ajax/crew/` calls
  `date_default_timezone_set()`. The §F3 backfills use the **database's**
  `NOW()`, which is the one place the two clocks meet — harmless, since nothing
  compares them, but it is why a `migrated` row's date is "the day of the
  backfill". To settle it, on the box:
  ```bash
  php -r 'echo date_default_timezone_get(), " ", date("Y-m-d H:i:s T"), "\n";'
  ```
  and compare with `SELECT NOW(), @@session.time_zone;`. If it is not Melbourne,
  that is one decision taken across dietary, office notes and transport
  together, not a change to make here alone.
- **Nothing is soft-deleted and there is no history.** One row per crew member,
  overwritten in place by `ON DUPLICATE KEY UPDATE`. An answer changed by
  mistake is not recoverable from this table, and **neither is a v1 answer** —
  the v2 `DROP` takes them with it, which is why §0's gate exists.
