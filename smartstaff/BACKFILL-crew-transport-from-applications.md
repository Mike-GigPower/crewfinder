# Backfill crew transport from application answers — §6b

`BRIEF-crew-transport-addendum-1.md` **B2**, which puts this in scope and
removes the "not decided; ask Mike" line from brief §10 (B6).

**Mike runs this. After [`BACKFILL-crew-transport-from-groups.sql`](BACKFILL-crew-transport-from-groups.sql)
(§6), and before the DMG is published** — §0.1 step 6.

The two databases cannot be joined, so this is a **two-step**: a read-only
query in the **Supabase SQL Editor** that *generates* one `INSERT IGNORE`
statement, and a paste of that statement into **phpMyAdmin on prod**.

**Expected (read-only counts, 1 Dec):** 212 non-test candidates have a
`smartstaff_user_id`, all 212 with a non-blank `transport`, mapping to 119
`car`, 86 `pt`, 3 `other` with no note, 4 `other` carrying the applicant's own
words. `active_crew` with no `smartstaff_user_id`: 0.

**This is the bigger source of `pt`.** The PT Only group had **2** people;
applications add up to **86**. That is what finally makes *Exclude
public-transport-only crew* mean something, and it is why addendum B4's ops
note exists — tell Monty and Rich the tick will remove more people than it
used to.

**Precedence — Crew Hub answer > group pre-fill > application.** Everything
below is `INSERT IGNORE`, so anyone already in `crew_transport` is untouched.
The group data is older but ops set it *about the person as crew*; the
application is what they said before they started.

---

## Step 0 — two pre-checks, in Supabase. Read-only.

Both of these exist because the output of step 1 is **SQL that gets pasted into
another database**. Anything odd in the data becomes a syntax error, or worse,
in phpMyAdmin.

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

### 0b. No note contains a backslash

**This is the one real trap in B2, and it is not quite the trap the addendum
describes.** The addendum asks CC to confirm `quote_literal` output is safe for
MariaDB with `NO_BACKSLASH_ESCAPES` off, and suggests pre-doubling any
backslash. Neither is right:

- PostgreSQL's `quote_literal` **doubles** single quotes *and* backslashes, and
  when the input contains a backslash it emits an **escape-string literal** —
  `E'a\\b'`, with the `E` prefix. MariaDB has no `E'...'` syntax, so that is a
  **syntax error** on paste, not a silently mangled note. Loud, at least.
- Pre-doubling the backslashes first makes it worse, not better:
  `quote_literal` still sees backslashes, still adds the `E`, and now the
  backslashes are quadrupled.

So **step 1 below does not use `quote_literal`.** It builds the literal by hand
with `replace()`, which gives a plain `'...'` MariaDB reads correctly with
`NO_BACKSLASH_ESCAPES` off (the default): single quotes doubled, backslashes
doubled, no prefix. Run this anyway so you know what is in there:

```sql
select smartstaff_user_id, transport
from candidates
where smartstaff_user_id is not null
  and coalesce(is_test,false) = false
  and (transport like '%\\%' or transport ~ '[\r\n\t]');
```

**Expect 0 rows.** If any come back, the generator still handles them —
backslashes and quotes are escaped, and CR/LF/tab are folded to single spaces
so the generated statement stays on one line — but **eyeball them first**, and
check the stored note afterwards in phpMyAdmin rather than trusting the count.

---

## Step 1 — generate the statement, in Supabase. Read-only.

Run **both** queries. The second is the count check B2 asks for, and it must
agree with step 0a before the first one's output is pasted anywhere.

```sql
select 'INSERT IGNORE INTO crew_transport (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source) VALUES '
  || string_agg(
       format('(%s,%L,%s,NULL,NOW(),0,''apply'')',
              c.smartstaff_user_id,
              m.mode,
              case when m.note is null then 'NULL'
                   else '''' || replace(
                                  replace(
                                    regexp_replace(left(m.note, 255), '[\r\n\t]+', ' ', 'g'),
                                    '\', '\\'),
                                  '''', '''''') || ''''
              end),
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
           when lower(trim(c.transport)) = 'car'              then 'car'
           when lower(trim(c.transport)) = 'public transport' then 'pt'
           when lower(trim(c.transport)) like 'lift%'         then 'lift'
           else 'other' end as mode,
         case
           when lower(trim(c.transport)) in ('car','public transport','other')
             or lower(trim(c.transport)) like 'lift%' then null
           else trim(c.transport) end as note
) m;
```

```sql
select count(*) as rows_to_insert,
       count(*) filter (where m.mode = 'car')  as will_be_car,
       count(*) filter (where m.mode = 'pt')   as will_be_pt,
       count(*) filter (where m.mode = 'lift') as will_be_lift,
       count(*) filter (where m.mode = 'other' and m.note is null) as other_no_note,
       count(*) filter (where m.mode = 'other' and m.note is not null) as other_with_note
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
           when lower(trim(c.transport)) = 'car'              then 'car'
           when lower(trim(c.transport)) = 'public transport' then 'pt'
           when lower(trim(c.transport)) like 'lift%'         then 'lift'
           else 'other' end as mode,
         case
           when lower(trim(c.transport)) in ('car','public transport','other')
             or lower(trim(c.transport)) like 'lift%' then null
           else trim(c.transport) end as note
) m;
```

**Expect `rows_to_insert` = 212**, and the breakdown to match B2: `car` 119,
`pt` 86, `other_no_note` 3, `other_with_note` 4 — i.e. `will_be_lift` **0**,
because nothing on the old form offered a lift (brief §4 adds that option, so
it will be non-zero next time this is run).

If `rows_to_insert` is not 212, **stop**. Either the counts have moved since
1 Dec (new converts — fine, and the number should be slightly *higher*) or a
filter is not matching what B2 counted. Do not paste a statement whose row
count you cannot explain.

### Notes on the mapping

It is **the §5.5 mapping, deliberately letter for letter** — the same four
rules `_push_candidate_transport()` applies in `app.py`, so a crew member
converted tomorrow by THE GOAT and one backfilled by this file land on the same
mode. If §5.5 changes, this changes with it.

| Stored (trim, case-insensitive) | Writes |
|---|---|
| empty / null | nothing — filtered out before the mapping |
| `car` | `car` |
| `public transport` | `pt` (so `Public Transport`'s 84 rows land here too) |
| starts with `lift` | `lift` |
| `other` | `other`, note NULL |
| **anything else** | `other`, note = the raw text, cut to 255 |

**No mode is ever guessed from free text.** "Car will PT if feasible…" stays
`other` with the words in the note, because "will" and "if feasible" are not a
transport answer an operator can roster against.

`confirmed_at` is `NULL` and `updated_by` is `0`: this is what somebody wrote on
an application form, not what they have told us as crew, so Crew Hub shows it
with **"From our records — is this right?"** and a **Yes, that's right** button
(addendum B3 — §3's wording already covers `apply` rows, no change needed), and
THE GOAT's record footer reads **"Application form"** and
**"(not yet confirmed by them)"** per §5.2.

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

**Read the row count phpMyAdmin reports before you `COMMIT`.** `INSERT IGNORE`
reports only the rows it actually inserted, so it will be 212 **minus** anyone
already in `crew_transport` — which after §6 means minus every one of these
people who was also in Own Car or PT Only, plus anyone who has answered on Crew
Hub. A number well below 212 is **expected and correct**; a number *above* 212
is not, and is reason to `ROLLBACK`.

---

## Verify, in phpMyAdmin

### V1. The breakdown, against the §6 number you wrote down

```sql
SELECT updated_source, mode, COUNT(*) AS n
FROM crew_transport
GROUP BY 1, 2
ORDER BY 1, 2;
```

- `apply` rows now present, and `apply` + `migrated` ≈ 212 + 482 − the overlap.
- **Nothing in `migrated` changed.** Compare the `migrated/car` and
  `migrated/pt` lines against §6's section 2a output. If either moved, this run
  overwrote group rows, which `INSERT IGNORE` cannot do — so something other
  than this file wrote them, and that is worth understanding before the DMG.

### V2. `apply` rows are unconfirmed and attributed to nobody

```sql
SELECT COUNT(*) AS apply_rows,
       SUM(confirmed_at IS NOT NULL) AS wrongly_confirmed,
       SUM(updated_by <> 0)          AS wrongly_attributed
FROM crew_transport
WHERE updated_source = 'apply';
```

Expect both `SUM`s **0**.

### V3. Users that do not exist, or are not crew

A `smartstaff_user_id` that was never a real crew row would sit unused and
harmless, but it should be found — this file's `INSERT` has no `users` join to
prevent it, unlike §6's.

```sql
SELECT t.user_id, t.mode, u.usergroupID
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

### V4. The notes survived the trip

The four `other` rows carrying the applicant's words are the only free text
this backfill writes, and they are the only thing the hand-built quoting in
step 1 could have damaged.

```sql
SELECT user_id, mode, note, CHAR_LENGTH(note) AS chars
FROM crew_transport
WHERE updated_source = 'apply' AND note IS NOT NULL
ORDER BY user_id;
```

Expect **4 rows** (1 Dec counts), each reading as plain prose: no `\'`, no
doubled `''`, no stray `\`, nothing over 255 characters. Compare them against
step 0b's output if it returned anything.

---

## Re-runnable

`INSERT IGNORE`, so running the whole thing again adds only crew converted
since. Re-generate in step 1 rather than re-pasting an old statement — a stale
statement misses the new converts, which is the only reason to re-run at all.

It will **never** update somebody who already has a row, which is the
precedence rule working as intended, not a limitation to work around.

---

## §9 test 11 (addendum B5) — the precedence check

> Pick one person in the old Own Car group whose application said Public
> transport (if any). They stay `car` / `migrated`.

The databases cannot be joined, so this is two halves.

**Half 1 — phpMyAdmin on prod.** The Own Car ids, as a Postgres list:

```sql
SELECT GROUP_CONCAT(DISTINCT m.userID ORDER BY m.userID) AS own_car_ids
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 1 AND u.usergroupID = 3;
```

`GROUP_CONCAT` has a default `group_concat_max_len` of 1024 bytes, which ~480
ids will exceed and be **silently truncated**. Raise it first, in the same
session:

```sql
SET SESSION group_concat_max_len = 1000000;
```

**Half 2 — Supabase.** Paste that comma-separated list into `in (…)`:

```sql
select smartstaff_user_id, transport, created_at
from candidates
where smartstaff_user_id in ( <paste the own_car_ids list here> )
  and lower(trim(transport)) in ('public transport')
  and coalesce(is_test,false) = false
order by smartstaff_user_id;
```

Any row here is a test subject: the group said `car`, the application said
`pt`, and §6 ran first. **In THE GOAT their record must read "Own car · From
crew groups"**, and a search with *Exclude public-transport-only crew* must
**not** remove them.

If this returns no rows, the test is **vacuous, not passed** — say so rather
than ticking it. The precedence is still proved by V1 (nothing in `migrated`
changed).
