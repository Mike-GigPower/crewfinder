# DEPLOY — Crew boss marks someone Declined: `boss-decline.php` (21 Dec 2026)

Design: `claude/DESIGN-checkin-action-log.md` Part B. Crew Hub side: `claude/CHANGELOG-checkin-decline.md`.

**PHP shipped:** one new file. No other PHP changes and no MySQL migration.

| File | Change | Before | After |
|---|---|---|---|
| `boss-decline.php` | **new**, service key (Crew Hub) | (absent) | `90c840dd4361c203680de1e2334e538a9fe622862490302172c4f0e188ec0b16` (8824 bytes) |

**It includes these files unchanged. They must already be on each server at these hashes** (the iMac's copies, 21 Dec 2026). If a server's hash differs, stop and tell Claude: the server copy may be newer than the repo.

| File | Hash |
|---|---|
| `cohort.php` | `b7d463a5dcbaeb989f37791f3bd6f9f43754419fe22ac77e0b7da5ebce88d3b7` (GitHub `fd22b56`, 17 Dec named service keys; the iMac checkout was behind at `89e0222`/`2d9f9ea7…`. Read 21 Dec: `goat_acting_user_id()` still accepts only the full `GOAT_SERVICE_KEY`, so the new scoped keys can't reach this endpoint) |
| `call-graph.php` | `c0e88967e077e01456a9cc6131e5f44c840229baedde94385661f2fb6c080c6c` |
| `supervision-graph.php` | `892c49726f2057bd50b1970fc61969faaa79be73a63ad1c868d91d4ab60e05a9` |

**Order:** A baseline (test, then prod) → B upload to test → C verify on test with a dry run → D one real decline on test, then restore → E upload to prod → F verify on prod with a **dry run only**. One step at a time; paste each step's output back to Claude.

Crew Hub must NOT go live before E passes: until then its Declined button would get a 404 from SmartStaff. It fails safely ("We couldn't reach SmartStaff just now. Nothing was changed"), but don't ship it that way.

---

## A1. Baseline — TEST (cPanel Terminal)

```bash
date
D=/home/smartst/test.smartstaffsolutions.com/ajax/crew
H=https://test.smartstaffsolutions.com/ajax/crew
cd $D
ls -l boss-decline*.php 2>&1
sha256sum cohort.php call-graph.php supervision-graph.php
curl -s -o /dev/null -w 'boss-decline.php before upload: HTTP %{http_code}\n' -X POST "$H/boss-decline.php"
```

Expect:
- `ls` says **No such file or directory**.
- The three hashes match the table above.
- `HTTP 404`.

## A2. Baseline — PROD (cPanel Terminal)

```bash
date
cd /home/smartst/public_html/ajax/crew
ls -l boss-decline*.php 2>&1
sha256sum cohort.php call-graph.php supervision-graph.php
curl -s -o /dev/null -w 'boss-decline.php before upload: HTTP %{http_code}\n' -X POST "https://smartstaffsolutions.com/ajax/crew/boss-decline.php"
```

Expect the same: absent file, matching hashes, `HTTP 404`.

## B. Upload to TEST — cPanel File Manager, then Terminal

Upload `~/dev/gigpower/smartstaff/boss-decline.php` from the iMac to `test.smartstaffsolutions.com/ajax/crew/`. Then:

```bash
cd /home/smartst/test.smartstaffsolutions.com/ajax/crew
ls -l boss-decline.php
sha256sum boss-decline.php
php -l boss-decline.php
```

Expect 8824 bytes, the hash `90c840dd…0b16`, and **No syntax errors detected**.

## C. Verify on TEST — refusals and a dry run (writes nothing)

On **smartst_test** in phpMyAdmin (the breadcrumb must read `smartst_test`), pick a fixture: a call on the test booking with someone at status 5 who isn't you. Write down `callID` and `userID`:

```sql
SELECT ccm.callID, ccm.userID, ccm.status, c.call_name, FROM_UNIXTIME(c.start_date) AS day, c.start_time
  FROM call_crew_map ccm JOIN calls c ON c.id = ccm.callID
 WHERE c.id >= 900000 AND ccm.status = 5 AND ccm.userID <> 9734
 ORDER BY c.start_date DESC LIMIT 10;
```

Then in the Terminal (replace `CALL` and `PERSON`; 9734 is you, acting as Ops):

```bash
H=https://test.smartstaffsolutions.com/ajax/crew
GOAT_KEY=$(php -r "include '/home/smartst/test.smartstaffsolutions.com/ajax/crew/goat-service-key.php'; echo GOAT_SERVICE_KEY;")
CALL=900000; PERSON=298
bd(){ curl -s -w ' HTTP %{http_code}\n' -X POST -H "X-Goat-Service-Key: $GOAT_KEY" "$H/boss-decline.php" --data-urlencode "userID=9734" --data-urlencode "personID=$1" --data-urlencode "calls=$2" --data-urlencode "dry_run=$3"; }

echo '1 no key:';            curl -s -w ' HTTP %{http_code}\n' -X POST "$H/boss-decline.php" -d "userID=9734&personID=$PERSON&calls=$CALL&dry_run=1"
echo '2 GET:';               curl -s -w ' HTTP %{http_code}\n' -H "X-Goat-Service-Key: $GOAT_KEY" "$H/boss-decline.php?userID=9734"
echo '3 no calls:';          bd $PERSON "" 1
echo '4 yourself:';          bd 9734 $CALL 1
echo '5 not confirmed:';     bd 1 $CALL 1
echo '6 DRY RUN:';           bd $PERSON $CALL 1
```

Expect:
1. `401` Not authorised.
2. `405` POST only.
3. `400` calls must list 1 to 20 call ids.
4. `400` cannot decline themselves.
5. `409` with `refused:[{call_id:…, why:"not_confirmed"}]`.
6. `200`, `ok:true, dry_run:true`, and `calls` lists the fixture call with `why:"chosen", change:true`, plus any locked upstream calls.

Then check in phpMyAdmin that **nothing changed**: the fixture row is still status 5.

## D. One real decline on TEST, then restore

```bash
echo '7 APPLY:'; bd $PERSON $CALL 0
echo '8 again:'; bd $PERSON $CALL 0
```

Expect:
- **7:** `200`, `changed:[<CALL>]` (plus any locked upstream calls it listed).
- **8:** `409`, `why:"not_confirmed"`. They're now at 6, and a second decline changes nothing.

In phpMyAdmin (`smartst_test`), check the row is now **6** and the calendar entry is gone:

```sql
SELECT callID, userID, status FROM call_crew_map WHERE userID = 298 AND callID = 900000;
SELECT * FROM calendars WHERE `call` = 900000 AND `user` = 298;  -- calendars' columns are `call` and `user`
```

**Restore the fixture.** Set it back to 5 through THE GOAT run from source against test, so the calendar row comes back the normal way. Or run this, and accept that the calendar row stays missing on test:

```sql
UPDATE call_crew_map SET status = 5 WHERE userID = 298 AND callID = 900000 AND status = 6;
```

## E. Upload to PROD — cPanel File Manager, then Terminal

Upload the same file to `public_html/ajax/crew/`. Then:

```bash
cd /home/smartst/public_html/ajax/crew
ls -l boss-decline.php
sha256sum boss-decline.php
php -l boss-decline.php
```

Expect 8824 bytes, `90c840dd…0b16`, and No syntax errors.

## F. Verify on PROD — refusals and a dry run only (writes nothing)

```bash
H=https://smartstaffsolutions.com/ajax/crew
GOAT_KEY=$(php -r "include '/home/smartst/public_html/ajax/crew/goat-service-key.php'; echo GOAT_SERVICE_KEY;")
bd(){ curl -s -w ' HTTP %{http_code}\n' -X POST -H "X-Goat-Service-Key: $GOAT_KEY" "$H/boss-decline.php" --data-urlencode "userID=9734" --data-urlencode "personID=$1" --data-urlencode "calls=$2" --data-urlencode "dry_run=$3"; }
echo '1 no key:'; curl -s -w ' HTTP %{http_code}\n' -X POST "$H/boss-decline.php" -d "userID=9734&personID=1&calls=1&dry_run=1"
echo '3 no calls:'; bd 1 "" 1
```

Expect `401`, then `400`. **Do not run an apply (`dry_run=0`) on production by hand.** The first real decline should come from the Check In sheet.

## Results

**A1 TEST, 21 Dec 13:57:** `boss-decline.php` absent; `call-graph.php` `c0e88967…` and `supervision-graph.php` `892c4972…` match; `cohort.php` `b7d463a5…` matched GitHub main and PROD byte for byte (13:58) — the iMac's local copy was stale, not the server. 404 before upload. **A1 PASS.** PROD `cohort.php` = `b7d463a5…` (checked in the same step).

**B TEST, 21 Dec 14:01:** 8824 bytes, `90c840dd…0b16`, `php -l` clean. **B PASS.**

**C TEST, 21 Dec 14:04–14:06** (call 900000, person 298, actor 9734 as Ops): 1 → 401, 2 → 405, 3 → 400, 4 → 400, 5 → 409 `not_confirmed` (status null), 6 → 409 `too_old` (the fixture call was 4 Nov). The call was then moved to 22 Dec (`start_date` was `1793710800`): 6b → 200 dry run listing Load In 2026-12-22 08:00, `chosen`, `change:true`; row still 5. **C PASS.**

**D TEST, 21 Dec 14:07–14:09:** calendar row backed up to `zz_bd_cal_backup`; 7 APPLY → 200 `changed:[900000]`; 8 again → 409 `not_confirmed` status 6; row = 6, calendar rows = 0. Restored: status 5, calendar row re-inserted (1), backup table dropped, `start_date` back to `1793710800`. **D PASS.**

**A2 PROD, 21 Dec 14:30:** `boss-decline.php` absent; `call-graph.php` `c0e88967…`, `supervision-graph.php` `892c4972…` match (`cohort.php` `b7d463a5…` checked at 13:58); 404 before upload. **A2 PASS.**

**E PROD, 21 Dec 14:30:** 8824 bytes, `90c840dd…0b16`, `php -l` clean. **E PASS.**

**F PROD, 21 Dec 14:33:** no key → 401 Not authorised; no calls → 400. No apply run by hand. **F PASS — live on test and production.**
