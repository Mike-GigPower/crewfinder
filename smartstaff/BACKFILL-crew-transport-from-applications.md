# Backfill crew transport from application answers — §F3

`BRIEF-crew-transport-addendum-3.md` **§F3**, which **re-cuts this file for the
Yes/No table**. It supersedes the four-mode version (addendum 1 **B2**): there
is no `mode` and no `note` any more, only `has_vehicle` 1/0.

## When and where

**Release day, prod only** (`smartst_smartstaff` in phpMyAdmin; the Supabase
half is read-only against the live project). Addendum 3 **§F8 step 4**, in this
order and no other:

1. [`BACKFILL-crew-transport-from-groups.sql`](BACKFILL-crew-transport-from-groups.sql) — groups
2. **this file** — applications
3. the GOAT release, unhide Crew Hub with v2, the §F7 notice
4. retire the Own Car / PT Only groups

**Before either backfill runs, `crew_transport` must be empty, or hold nothing
but real Crew Hub answers** given since the v2 section went live. The 1 Dec test
rows were deleted on both boxes and prod's table was left empty (addendum 3,
Results). The groups file's step 0d checks it; by the time you reach this file
the only non-`crewhub`/`goat` rows in there should be the `migrated` ones that
file just wrote.

**This file must run AFTER the groups file**, not before. Both are
`INSERT IGNORE`, so order *is* the precedence rule — see below.

## Two databases, two steps

The two databases cannot be joined, so this is a **two-step**: a read-only
query in the **Supabase SQL Editor** that *generates* one `INSERT IGNORE`
statement, and a paste of that statement into **phpMyAdmin on prod**.

## Expected scale — all of these are UPPER BOUNDS

From the 1 Dec Supabase read: **212** non-test candidates have a
`smartstaff_user_id`, all 212 with a non-blank `transport`. Under §F3's mapping
they come out at roughly:

| | |
|---|---|
| **Yes** (`has_vehicle` 1) | ~119 |
| **No** (`has_vehicle` 0) | ~86 |
| **no row** (free text / `other` / blank) | ~7 |

**These are upper bounds on what this file will actually insert, not
predictions of it.** `INSERT IGNORE` skips anyone already in `crew_transport`,
and by the time this runs that is every one of these people who was also in Own
Car or PT Only, plus anyone who has answered on Crew Hub since the v2 section
went live. The inserted count will be **well below** 205 and that is correct.
The number to be suspicious of is one *above* it.

**This is the bigger source of No.** The PT Only group had **2** people;
applications add up to **86**. That is what makes the **Has a vehicle** tick
(§F5, `require_vehicle`) mean something, and it is why ops need telling — the
tick leaves out more people than the old *Own car only* one did, and the crew
it leaves out now come back with a reason: *No vehicle*, or *Vehicle not
answered*.

**Precedence — Crew Hub answer > group pre-fill > application.** Everything
below is `INSERT IGNORE`, so anyone already in `crew_transport` is untouched.
The group data is older but ops set it *about the person as crew*; the
application is what they said before they started.

---

## Step 0 — one pre-check, in Supabase. Read-only.

### 0a. Every `smartstaff_user_id` is a plain positive integer

It is interpolated with `%s` — unquoted — straight into an `INT UNSIGNED`
column. If the column is text and one row holds `"5925 "`, `"EIN5925"` or an
empty string, step 1 emits a statement that either fails to parse or writes a
row against the wrong id.

```sql
select count(*) as total,
       count(*) filter (where smartstaff_user_id::text !~ '^[0-9]+$') as not_an_integer,
       count(*) filter (where coalesce(smartstaff_user_id::text,'') = '')  as blank
from candidates
where smartstaff_user_id is not null
  and nullif(trim(transport),'') is not null
  and coalesce(is_test,false) = false;
```

**Expect `total` = 212, `not_an_integer` = 0, `blank` = 0.** Anything else:
stop and tell CC.

Step 1 casts the id to `bigint` as well, so a value that slips past this check
raises a Postgres cast error in the SQL Editor — loud, read-only, and before
anything is pasted anywhere — rather than reaching MariaDB. The check stays
because the cast tells you *that* something is wrong, and this tells you *how
many* and *which*.

### There is no second pre-check any more

The old **0b** looked for backslashes, CR/LF and tabs in the free text, because
the generator emitted a string literal into MariaDB and PostgreSQL's
`quote_literal` would have emitted an `E'...'` escape-string literal MariaDB
cannot parse.

**None of that applies now.** §E4 removed the note, so **the only values this
file sends to MariaDB are integers**: a `user_id`, a literal `1` or `0`, a
literal `0` for `updated_by`, and the one fixed string `'apply'` written by this
file and not read from anywhere. The whole escaping apparatus — the hand-built
`replace()` quoting, the `regexp_replace` whitespace fold, the 255-character
cut — is **gone**, along with the only trap in it. The numeric guard above is
kept, because an unquoted `%s` is still an unquoted `%s`.

---

## Step 1 — generate the statement, in Supabase. Read-only.

Run **both** queries. The second is the count check, and it must agree with
step 0a before the first one's output is pasted anywhere.

```sql
select 'INSERT IGNORE INTO crew_transport (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source) VALUES '
  || string_agg(
       format('(%s,%s,NULL,NOW(),0,''apply'')',
              c.smartstaff_user_id::bigint,
              m.has_vehicle),
       ',' order by c.smartstaff_user_id)
  || ';' as sql
from (
  select distinct on (smartstaff_user_id) smartstaff_user_id, created_at, transport
  from candidates
  where smartstaff_user_id is not null
    and nullif(trim(transport),'') is not null
    and coalesce(is_test,false) = false
  order by smartstaff_user_id, created_at desc       -- latest application wins
) c
cross join lateral (
  select case
           when lower(trim(c.transport)) in ('car', 'yes')              then 1
           when lower(trim(c.transport)) in ('public transport', 'no')  then 0
           when lower(trim(c.transport)) like 'lift%'                   then 0
         end as has_vehicle
) m
where m.has_vehicle is not null;
```

`m.has_vehicle` is a Postgres **integer**, so `%s` renders it as a bare `1` or
`0` — never `'1'`, never a label. That matters more than it looks: the prod box
is **not in strict mode**, so a quoted `'yes'` arriving in a `TINYINT(1)` column
is coerced to **0** with a warning nobody reads, and `chk_ct_vehicle` cannot
catch it because 0 is a legal value by the time the constraint sees it
(MIGRATION-crew-transport-v2.sql's header, and §F1's third verification note).
**If you edit this generator, keep `has_vehicle` an integer in Postgres.**

The `where m.has_vehicle is not null` is what implements "no row" for free text:
the mapping returns `null` for anything unrecognised and the row is dropped
before `string_agg` sees it. **If every row were dropped, `string_agg` returns
`null` and the whole `sql` column comes back NULL, not an empty statement** —
that would mean the filters are wrong, not that there is nothing to do.

```sql
select count(*) as candidates_considered,
       count(*) filter (where m.has_vehicle is not null) as rows_to_insert,
       count(*) filter (where m.has_vehicle = 1)         as will_be_yes,
       count(*) filter (where m.has_vehicle = 0)         as will_be_no,
       count(*) filter (where m.has_vehicle is null)     as no_row
from (
  select distinct on (smartstaff_user_id) smartstaff_user_id, created_at, transport
  from candidates
  where smartstaff_user_id is not null
    and nullif(trim(transport),'') is not null
    and coalesce(is_test,false) = false
  order by smartstaff_user_id, created_at desc
) c
cross join lateral (
  select case
           when lower(trim(c.transport)) in ('car', 'yes')              then 1
           when lower(trim(c.transport)) in ('public transport', 'no')  then 0
           when lower(trim(c.transport)) like 'lift%'                   then 0
         end as has_vehicle
) m;
```

Note this one has **no** `where` — `no_row` is the point of it.

**Expect (1 Dec):** `candidates_considered` 212, `rows_to_insert` **205**,
`will_be_yes` 119, `will_be_no` 86, `no_row` 7. `will_be_no` includes **0**
`lift` answers, because nothing on the old form offered a lift — the Apply form
only ever stored `Car`, `Public transport`, `Lift from someone…` and `Other`,
and the lift option went in with the four-mode build. The §F4 form stores
`"Yes"` / `"No"` from now on, which is why those two strings are in the mapping.

If `rows_to_insert` is wildly off 205, **stop**. Either the counts have moved
since 1 Dec (new converts — fine, and the number should be slightly *higher*) or
a filter is not matching what was counted. Do not paste a statement whose row
count you cannot explain.

### The mapping

`lower(trim(transport))`, and nothing is ever guessed from free text:

| Stored (trim, case-insensitive) | Writes |
|---|---|
| empty / null | nothing — filtered out before the mapping |
| `car` | `has_vehicle` **1** |
| `yes` | `has_vehicle` **1** — the §F4 form |
| `public transport` | `has_vehicle` **0** (so `Public Transport`'s 84 rows land here too) |
| `no` | `has_vehicle` **0** — the §F4 form |
| starts with `lift` | `has_vehicle` **0** — a lift from someone is not a vehicle you have access to |
| `other` | **no row** |
| **anything else** (free text) | **no row** |

"Car will PT if feasible…" writes **nothing**, and the person shows as *not
answered* until they answer the Yes/No question themselves. Under the four-mode
build those words were kept in a note; §E4 removed the note, and guessing a
boolean out of a sentence that contains both "Car" and "PT" is not something a
backfill gets to do. ~7 people land here.

It is **the §F5 convert mapping, deliberately letter for letter** — the same
rules `_has_vehicle_from_application()` applies in `app.py`, so a crew member
converted tomorrow by THE GOAT and one backfilled by this file land on the same
answer. If one changes, the other changes with it.

`confirmed_at` is `NULL` and `updated_by` is `0`: this is what somebody wrote on
an application form, not what they have told us as crew, so Crew Hub shows it
with **"From our records — is this right?"** and a **Yes, that's right** button,
and THE GOAT's record footer reads **"Application form"** and **"(not yet
confirmed by them)"**.

`'apply'` passes `chk_ct_source`, and it is a source `transport-set.php` *does*
accept — but only on the OPS path, from convert, where the brief wants it.

---

## Step 2 — run it, in phpMyAdmin on **prod**

Copy the single statement out of step 1's `sql` column. Wrap it:

```sql
START TRANSACTION;
```

Then paste the generated `INSERT IGNORE … ;` as its own statement, then:

```sql
COMMIT;
```

Paste it **in its own box**, not appended to the `START TRANSACTION;` one — a
multi-statement box aborts at the first failure and leaves you unsure how far
it got, which is how test 2d was lost on 1 Dec.

**Read the row count phpMyAdmin reports before you `COMMIT`.** `INSERT IGNORE`
reports only the rows it actually inserted, so it will be 205 **minus** anyone
already in `crew_transport` — which after the groups file means minus every one
of these people who was also in Own Car or PT Only, plus anyone who has answered
on Crew Hub. A number well below 205 is **expected and correct**; a number
*above* it is not, and is reason to `ROLLBACK`.

---

## Verify, in phpMyAdmin

### V1. The breakdown, against the number you wrote down

```sql
SELECT updated_source, has_vehicle, COUNT(*) AS n
FROM crew_transport
GROUP BY 1, 2
ORDER BY 1, 2;
```

- `apply` rows now present, and `apply` + `migrated` ≈ 205 + 482 − the overlap.
- **Nothing in `migrated` changed.** Compare the `migrated / 1` and
  `migrated / 0` lines against the groups file's section 2a output. If either
  moved, this run overwrote group rows, which `INSERT IGNORE` cannot do — so
  something other than this file wrote them, and that is worth understanding
  before the DMG.

### V2. `apply` rows are unconfirmed, attributed to nobody, and hold a real boolean

```sql
SELECT COUNT(*) AS apply_rows,
       SUM(confirmed_at IS NOT NULL)  AS wrongly_confirmed,
       SUM(updated_by <> 0)           AS wrongly_attributed,
       SUM(has_vehicle NOT IN (0, 1)) AS not_a_boolean
FROM crew_transport
WHERE updated_source = 'apply';
```

Expect all three `SUM`s **0**.

`not_a_boolean` should be impossible — `chk_ct_vehicle` refuses 2 and −1, and
the generator emits literals. It is checked because the non-strict box turns a
type mistake into a *legal* value, so the only thing worth proving is that the
column holds what we meant to put in it.

### V3. Users that do not exist, or are not crew

A `smartstaff_user_id` that was never a real crew row would sit unused and
harmless, but it should be found — this file's `INSERT` has no `users` join to
prevent it, unlike the groups file's.

```sql
SELECT t.user_id, t.has_vehicle, u.usergroupID
FROM crew_transport t
LEFT JOIN users u ON u.id = t.user_id
WHERE t.updated_source = 'apply'
  AND (u.id IS NULL OR u.usergroupID <> 3);
```

**Mike: delete any listed, in a transaction.**

```sql
START TRANSACTION;
DELETE FROM crew_transport WHERE updated_source = 'apply' AND user_id IN (<ids>);
SELECT COUNT(*) FROM crew_transport WHERE user_id IN (<ids>);   -- expect 0
COMMIT;
```

### V4. The Yes/No split landed

```sql
SELECT has_vehicle, COUNT(*) AS n
FROM crew_transport
WHERE updated_source = 'apply'
GROUP BY 1
ORDER BY 1;
```

Two lines, `0` and `1`, and both well under step 1's `will_be_no` / `will_be_yes`
by the overlap with the groups file. **One line only is wrong** — a missing `1`
line, in particular, is the signature of every value having been coerced to 0,
which is the exact failure the integer `%s` above exists to prevent.

There is no note check any more. There are no notes.

---

## Re-runnable

`INSERT IGNORE`, so running the whole thing again adds only crew converted
since. Re-generate in step 1 rather than re-pasting an old statement — a stale
statement misses the new converts, which is the only reason to re-run at all.

It will **never** update somebody who already has a row, which is the
precedence rule working as intended, not a limitation to work around.

That also means the ~7 free-text people are **not** picked up by a re-run. They
have no row, and nothing in this file will ever give them one; the Yes/No
question on Crew Hub is the only thing that will.

---

## The precedence check

> Pick one person in the old Own Car group whose application said Public
> transport (if any). They stay `has_vehicle` 1 / `migrated`.

The databases cannot be joined, so this is two halves.

**Half 1 — phpMyAdmin on prod.** The Own Car ids, as a Postgres list:

```sql
SET SESSION group_concat_max_len = 1000000;
```

```sql
SELECT GROUP_CONCAT(DISTINCT m.userID ORDER BY m.userID) AS own_car_ids
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 1 AND u.usergroupID = 3;
```

`group_concat_max_len` defaults to 1024 bytes, which ~480 ids will exceed and be
**silently truncated** — hence the `SET SESSION` first, in the same session.

**Half 2 — Supabase.** Paste that comma-separated list into `in (…)`:

```sql
select smartstaff_user_id, transport, created_at
from candidates
where smartstaff_user_id in ( <paste the own_car_ids list here> )
  and ( lower(trim(transport)) in ('public transport', 'no')
        or lower(trim(transport)) like 'lift%' )
  and coalesce(is_test,false) = false
order by smartstaff_user_id;
```

Any row here is a test subject: the group said Yes, the application said No, and
the groups file ran first. **In THE GOAT their record must read "Vehicle for
regional events: Yes · From crew groups"**, and a search with **Has a vehicle**
ticked must **still include** them.

If this returns no rows, the test is **vacuous, not passed** — say so rather
than ticking it. The precedence is still proved by V1 (nothing in `migrated`
changed).
