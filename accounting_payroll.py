"""Pay runs, workslips and the wages file — the arithmetic behind Accounting › Payroll.

BRIEF-accounting-slice-c1.md §4.1, DESIGN-accounting-payroll-v0_2.md §3.

PURE. No I/O, no network, no Flask, and no clock except the time zone used to
label a timestamp that was handed in. `rows` are get-pay-run.php's raw rows,
exactly as they come off the wire: floats as strings, `calculated` as the raw
stored text, names still HTML-encoded. That is what makes every number here
testable without a server (the accounting_invoices.py shape).

WHAT THIS IS FOR. SmartStaff's workslip PDF and its Employment Hero wages file
are the records (design D2) — THE GOAT re-renders neither. But Mike needs the
pay run dialog to agree with them TO THE CENT and LINE FOR LINE, or it is worse
than nothing. So the rules below are SmartStaff's rules, not a tidier version of
them, and where SmartStaff contradicts itself this module SHOWS the
contradiction rather than resolving it.

────────────────────────────────────────────────────────────────────────────────
THE ONE THING MOST EASILY GOT WRONG: `calculated` IS READ BY TWO DIFFERENT
RULES, AND THEY DISAGREE (F1, brief rev. 3)
────────────────────────────────────────────────────────────────────────────────

Each `accounting` row may carry a JSON array of pay buckets in `calculated`.
Two pieces of SmartStaff read it, and they do NOT ask the same question:

  workslips.php l. 83      the WAGES FILE      `if ( ! is_null($decoded) )`
  workslips.tpl l. 58      the WORKSLIP PDF    `{if $row->calculated}`  (truthy)

`is_null` and "truthy" agree on almost everything and part company on four
stored values. Decoded with PHP's json_decode (no assoc flag, so a JSON object
becomes a stdClass):

  stored      decodes to      wages file          workslip PDF        fork?
  ──────────  ──────────────  ──────────────────  ──────────────────  ─────
  (NULL)      null            day/night fallback  day/night fallback  no
  ""          null            day/night fallback  day/night fallback  no
  garbage     null            day/night fallback  day/night fallback  no
  "null"      null            day/night fallback  day/night fallback  no
  "[]"        empty array     buckets → NOTHING   day/night fallback  YES
  "0"         int 0           buckets → NOTHING   day/night fallback  YES
  "false"     false           buckets → NOTHING   day/night fallback  YES
  '""'        empty string    buckets → NOTHING   day/night fallback  YES
  "{}"        stdClass        buckets → NOTHING   buckets → NOTHING   no
  "[{...}]"   array of 1      the bucket          the bucket          no

`{}` IS NOT A FORK: an object is true in PHP however empty it is, so the PDF
iterates its (nonexistent) properties and prints nothing, which is what the
wages file does too. An empty ARRAY is false, and that is where they split.

So a row storing `[]`, `0`, `false` or `""` PRINTS HOURS ON THE WORKSLIP THE
WAGES FILE DOES NOT SEND. The crew member sees hours on their workslip that
never reached Employment Hero. That is possibly-unpaid work, which is why it is
the FIRST flag the dialog shows and not a footnote.

php_truthy() below is PHP's truthiness, not Python's, because the two differ on
exactly the value that matters: `{}` is falsy in Python and true in PHP.

────────────────────────────────────────────────────────────────────────────────
AND THE THREE AFTER THAT
────────────────────────────────────────────────────────────────────────────────

1. ROUNDING IS PER LINE, HALF UP. The PDF formats each line on its own
   (`number_format:2` on `timeTotal*rate`), so a person's gross is the SUM OF
   THEIR ROUNDED LINES and not the rounded sum of their lines. The two differ
   by cents on a long workslip, and the PDF is the one the crew member holds.
   Evidence it is half up, not half even (P2's prod PDF, 3 Dec): $52.41 × 1.5 h
   prints $78.62, where the exact value is 78.615 and half-even would give
   78.61.

2. THE PDF AND THE FILE USE DIFFERENT THRESHOLDS. A bucket reaches the PDF when
   `timeTotal > 0` and the wages file when `timeTotal != 0`. For every ordinary
   row they select the same buckets; on a NEGATIVE timeTotal the file sends a
   line the workslip does not show. Flagged, never hidden.

3. A PERSON IS A `userID`, BUT THE PDF PAGINATES ON `ein` (F2). The template
   starts a new page and a new name header when the EIN CHANGES
   (`{if $ein != $row->ein}`), so two people who share an EIN — in practice two
   with a blank one — print on ONE page under the first one's name. THE GOAT
   keeps keying people on userID, which is the correct per-person view, and
   flags the shared EIN so the disagreement with the PDF is visible.
"""

import json
from datetime import datetime
from decimal import Decimal, ROUND_HALF_UP
from zoneinfo import ZoneInfo


MELBOURNE = ZoneInfo("Australia/Melbourne")

_CENT = Decimal("0.01")

# The header line workslips.php writes, byte for byte (l. 63-76). The commented
# out columns in that file are NOT emitted and are not here either.
WAGES_HEADER = "Pay category external ID,Date,Units,Employee External ID"

# workslips.php joins its lines with implode("\r\n", ...) — so CRLF BETWEEN
# lines and NO trailing newline at the end of the file.
WAGES_EOL = "\r\n"

# Fixed English abbreviations, so a label never changes with the machine's
# locale. A pay run label goes in a dialog title and into Mike's notes.
_DAYS = ("Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun")
_MONTHS = ("Jan", "Feb", "Mar", "Apr", "May", "Jun",
           "Jul", "Aug", "Sep", "Oct", "Nov", "Dec")


def _dec(v):
    """A Decimal from whatever MySQL and json gave us, via str().

    str() and not Decimal(float): Decimal(0.1) is 0.1000000000000000055511…,
    and the point of doing this in Decimal is not to carry that into a total.
    None and "" are 0 — a NULL rate is no money, not a crash. Anything that is
    not a number at all is also 0, because SmartStaff's own arithmetic treats it
    that way (PHP casts a non-numeric string to 0 in a multiplication).
    """
    if v is None or v == "":
        return Decimal("0")
    if isinstance(v, Decimal):
        return v
    if isinstance(v, bool):
        return Decimal("1") if v else Decimal("0")
    try:
        return Decimal(str(v))
    except Exception:
        return Decimal("0")


def _money(d):
    """Cents, ROUND_HALF_UP. See note 1 — this is applied PER LINE, never to a
    sum of lines that were rounded already."""
    return _dec(d).quantize(_CENT, rounding=ROUND_HALF_UP)


def _f(d):
    """A Decimal as a JSON number, without going through binary float.

    json.dumps cannot serialise a Decimal, and float(Decimal("0.1")) is the
    thing this module exists to avoid — but a value already quantised to cents
    survives the trip exactly, and the browser only ever draws it.
    """
    return float(d)


def _text(v):
    """A string field as PHP would print it: None is an empty string."""
    if v is None:
        return ""
    return str(v)


def _php_num_text(v):
    """A number as PHP's own string conversion prints it.

    workslips.php puts `$calculated->timeTotal` straight into the wages file and
    workslips.tpl prints it straight into the Hours column, so the digits that
    appear are PHP's float-to-string: trailing zeros dropped, an integral value
    with no decimal point. json_decode gave 8.0 and PHP echoes "8"; it gave 7.50
    and PHP echoes "7.5".

    This only decides what the hand-written wages FIXTURE must contain — the
    live wages file is SmartStaff's own bytes, streamed (§4.2). It is here so
    that fixture is a real comparison and not a restatement of this code.
    """
    if v is None:
        return ""
    if isinstance(v, bool):
        return "1" if v else ""
    if isinstance(v, int):
        return str(v)
    if isinstance(v, str):
        return v
    d = _dec(v).normalize()
    if d == d.to_integral_value():
        d = d.to_integral_value()
    # format(…, "f") rather than str(): normalize() turns 100 into 1E+2.
    return format(d, "f")


def _reject_json_constant(name):
    """PHP's json_decode REJECTS NaN and Infinity (they are not JSON), so a
    stored "NaN" decodes to null there and must parse as invalid here. Python's
    json accepts them by default, and the value it would hand back is a float —
    the one type this module keeps out of the path."""
    raise ValueError("json_decode rejects %s" % name)


# ── `calculated` ────────────────────────────────────────────────────────────

def parse_calculated(raw):
    """What PHP's json_decode() would make of the stored `calculated` text.

    None for everything PHP decodes to null — the column NULL, an empty or
    blank string, invalid JSON, and the literal `null` — and otherwise the
    decoded value, with every JSON float read as a Decimal.

    IT DOES NOT COLLAPSE `[]`, `0`, `false` OR `""` TO None, however much it
    would simplify the callers: those four are precisely where the wages file
    and the PDF disagree (F1), and a caller that cannot tell them from NULL
    cannot report the disagreement. row_lines() and wages_lines() each apply
    their own rule to what comes back.
    """
    if raw is None:
        return None

    if not isinstance(raw, str):
        # Already decoded — a fixture, or a caller that parsed it once already.
        return raw

    if raw.strip() == "":
        return None

    try:
        return json.loads(raw, parse_float=Decimal,
                          parse_constant=_reject_json_constant)
    except Exception:
        return None


def php_truthy(v):
    """PHP's truthiness, applied to a json_decode() result.

    THE ONE THAT MATTERS IS `{}`. A JSON object decodes to a stdClass, and an
    object is true in PHP no matter how empty it is — while an empty dict is
    falsy in Python. Getting this backwards would have the PDF fall back to
    day/night hours on a `{}` row, which it does not do (brief rev. 3).

    `[]` is false (an empty PHP array), and so are 0, 0.0, false, "" and the
    string "0" — PHP's own odd one, which this follows because the template
    does.
    """
    if isinstance(v, dict):
        return True
    if v is None:
        return False
    if isinstance(v, bool):
        return v
    if isinstance(v, (int, Decimal, float)):
        return v != 0
    if isinstance(v, str):
        return v not in ("", "0")
    if isinstance(v, (list, tuple)):
        return len(v) > 0
    return True


def _buckets(cal):
    """The buckets a PHP `foreach` would walk over the decoded value.

    An array yields its values; a stdClass yields its property values (which is
    why a dict is walked by value, not by key); anything else yields nothing,
    because `foreach` over a scalar iterates zero times in Smarty and raises a
    warning and iterates zero times in PHP.
    """
    if isinstance(cal, dict):
        return list(cal.values())
    if isinstance(cal, (list, tuple)):
        return list(cal)
    return []


def _bucket_get(b, key):
    """`$bucket->key` as PHP would read it: None when the bucket is not an
    object at all, which makes every later comparison false."""
    if isinstance(b, dict):
        return b.get(key)
    return None


# ── one row's lines ─────────────────────────────────────────────────────────

def _line(row, description, rate, hours, myob):
    """One printed workslip line. `gross` is rounded HERE, per line (note 1)."""
    h = _dec(hours)
    r = _dec(rate)
    return {
        "date": (None if row.get("start_date") in (None, 0, "0")
                 else int(row["start_date"])),
        "call": row.get("call_name"),
        "booking": row.get("booking_name"),
        "booking_id": int(row.get("bookingID") or 0),
        "call_id": int(row.get("callID") or 0),
        "description": description,
        "rate": r,
        "hours": h,
        "hours_text": _php_num_text(hours),
        "myob": myob,
        "gross": _money(h * r),
    }


def row_lines(row):
    """The lines SmartStaff's WORKSLIP PDF prints for one `accounting` row.

    The template's order and the template's thresholds: each `calculated`
    bucket with `timeTotal > 0`, or — when the decoded value is null OR FALSY
    (F1) — the day line if `day_hours > 0` and then the night line if
    `night_hours > 0`.
    """
    cal = parse_calculated(row.get("calculated"))

    if cal is not None and php_truthy(cal):
        out = []
        for b in _buckets(cal):
            if _dec(_bucket_get(b, "timeTotal")) > 0:
                out.append(_line(row,
                                 _bucket_get(b, "description"),
                                 _bucket_get(b, "rate"),
                                 _bucket_get(b, "timeTotal"),
                                 _bucket_get(b, "myobCode")))
        return out

    out = []
    if _dec(row.get("day_hours")) > 0:
        out.append(_line(row, row.get("day_desc"), row.get("day_rate"),
                         row.get("day_hours"), row.get("day_myob")))
    if _dec(row.get("night_hours")) > 0:
        out.append(_line(row, row.get("night_desc"), row.get("night_rate"),
                         row.get("night_hours"), row.get("night_myob")))
    return out


def wages_lines(row):
    """The lines SmartStaff's WAGES FILE sends for one `accounting` row.

    `workslips.php`'s rule, which is not the template's (F1): the buckets
    whenever the decoded value is NOT null, falling back to day/night ONLY on
    null. The threshold is `timeTotal != 0`, not `> 0` (note 2).

    A decoded value that is not a list yields NO lines. In practice the only
    such value reachable is `{}`, where PHP walks an object with no properties
    and also emits nothing; a non-empty object would have PHP iterate its
    properties, and such a row is reported by pay_run_flags() as a row where
    the workslip and the file disagree rather than being quietly resolved here.

    Each line is a dict so a caller can inspect it; wages_file_text() renders
    them.
    """
    cal = parse_calculated(row.get("calculated"))
    we = int(row.get("week_ending") or 0)
    ein = row.get("ein")

    if cal is None:
        out = []
        if _dec(row.get("day_hours")) > 0:
            out.append({"myob": row.get("day_myob"), "week_ending": we,
                        "hours": _dec(row.get("day_hours")),
                        "hours_text": _php_num_text(row.get("day_hours")),
                        "ein": ein})
        if _dec(row.get("night_hours")) > 0:
            out.append({"myob": row.get("night_myob"), "week_ending": we,
                        "hours": _dec(row.get("night_hours")),
                        "hours_text": _php_num_text(row.get("night_hours")),
                        "ein": ein})
        return out

    if not isinstance(cal, (list, tuple)):
        return []

    out = []
    for b in cal:
        tt = _bucket_get(b, "timeTotal")
        if _dec(tt) != 0:
            out.append({"myob": _bucket_get(b, "myobCode"), "week_ending": we,
                        "hours": _dec(tt), "hours_text": _php_num_text(tt),
                        "ein": ein})
    return out


def wages_date(week_ending):
    """`date('d/m/y', $week_ending)`, in Melbourne.

    THE TIME ZONE IS AN ASSUMPTION, and it is the one step 7's byte-identical
    check tests: workslips.php calls PHP's date(), which uses the SmartStaff
    server's own default zone. Everything else in this feature is Melbourne, so
    this is Melbourne; if the server were set to UTC, a run generated after 10am
    Melbourne would date one day earlier in SmartStaff's file than in this
    fixture, and the comparison would say so.
    """
    dt = datetime.fromtimestamp(int(week_ending), MELBOURNE)
    return "%02d/%02d/%02d" % (dt.day, dt.month, dt.year % 100)


def wages_file_text(rows):
    """The whole wages file for a run, as workslips.php would write it.

    FOR THE FIXTURE TEST ONLY. The file THE GOAT hands Mike is SmartStaff's own
    bytes, streamed through the operator's session (§4.2) — nothing here is ever
    served. This exists so the test can compare against a hand-written expected
    file and catch a change in the rules, which is a comparison that means
    something; serving this instead would make the test circular.

    Header, then one line per bucket in row order. CRLF between lines and none
    at the end, as implode() gives.
    """
    out = [WAGES_HEADER]
    for row in rows:
        for ln in wages_lines(row):
            out.append(",".join([
                _text(ln["myob"]),
                wages_date(ln["week_ending"]),
                ln["hours_text"],
                _text(ln["ein"]),
            ]))
    return WAGES_EOL.join(out)


# ── labels and names ───────────────────────────────────────────────────────

def pay_run_label(week_ending):
    """"Tue 27 Oct 2026, 14:42" — the run, in Melbourne.

    A pay run is dated when Generate was CLICKED (generateWorkslips() stamps
    strtotime('now')), not by a week-ending day, so the label carries the time
    and the UI says so in as many words.

    The int is passed through untouched and never reconstructed or rounded —
    the rule fetch_crew_workslips() documents, because the per-person PDF route
    matches on this exact number and a value rebuilt from a formatted date
    would miss by seconds and 404.
    """
    ts = int(week_ending)
    dt = datetime.fromtimestamp(ts, MELBOURNE)
    return "%s %d %s %d, %02d:%02d" % (
        _DAYS[dt.weekday()], dt.day, _MONTHS[dt.month - 1], dt.year,
        dt.hour, dt.minute)


def wages_filename(week_ending):
    """"20261027 Wages.txt" — from the RUN's Melbourne date.

    DELIBERATELY NOT SmartStaff's filename. workslips.php names the download
    date("Ymd") . " Wages.txt" using TODAY, so two runs downloaded on the same
    afternoon arrive as the same filename and the second overwrites the first in
    Mike's Downloads folder. The bytes are SmartStaff's; only the name is ours
    (§1 point 4).
    """
    dt = datetime.fromtimestamp(int(week_ending), MELBOURNE)
    return "%04d%02d%02d Wages.txt" % (dt.year, dt.month, dt.day)


def person_name(row):
    """"Last, First", as the people table sorts and shows it. Still
    HTML-encoded, as SmartStaff stored it — the page decodes once and escapes."""
    last = _text(row.get("lastname")).strip()
    first = _text(row.get("firstname")).strip()
    if last and first:
        return last + ", " + first
    return last or first or ""


def _rows_have(n):
    """"1 row has" / "4 rows have". A flag Mike reads at a glance should not
    make him parse "1 rows have"."""
    return "1 row has" if n == 1 else "%d rows have" % n


def _has_user(row):
    """False when the `users` LEFT JOIN matched nothing — every column it
    contributes came back null."""
    return not (row.get("lastname") is None
                and row.get("firstname") is None
                and row.get("ein") is None)


# ── the summary ────────────────────────────────────────────────────────────

def pay_run_flags(rows, mode="run"):
    """Everything about this run that Mike should be told, worst first.

    Each flag is {kind, count, text}. The order is not cosmetic: F1 is money a
    crew member may not have been paid, so it comes before anything about
    presentation.
    """
    flags = []

    fork = 0            # F1: the workslip shows hours the wages file leaves out
    negative = 0        # note 2: the file sends a line the workslip does not
    no_hours = 0        # nothing to print and nothing to send
    no_user = 0         # the users join matched nothing
    no_call = 0         # the calls/bookings join matched nothing

    for row in rows:
        pdf = row_lines(row)
        wages = wages_lines(row)

        if pdf and not wages:
            fork += 1
        if not pdf and not wages:
            no_hours += 1
        if any(ln["hours"] < 0 for ln in wages):
            negative += 1
        if not _has_user(row):
            no_user += 1
        if row.get("call_name") is None and row.get("booking_name") is None:
            no_call += 1

    if fork:
        flags.append({
            "kind": "workslip_not_in_wages_file",
            "count": fork,
            "text": ("%d row%s show hours on the workslip that the wages file "
                     "leaves out" % (fork, "" if fork == 1 else "s")),
        })

    if negative:
        flags.append({
            "kind": "negative_hours",
            "count": negative,
            "text": ("Negative hours on %d row%s: the PDF and the wages file "
                     "disagree" % (negative, "" if negative == 1 else "s")),
        })

    # F2 — the PDF paginates on EIN, so a shared one merges people onto one page.
    by_ein = {}
    for row in rows:
        key = _text(row.get("ein")).strip()
        by_ein.setdefault(key, set()).add(int(row.get("userID") or 0))

    for key in sorted(by_ein):
        users = by_ein[key]
        if len(users) < 2:
            continue
        flags.append({
            "kind": "shared_ein",
            "count": len(users),
            "text": ("Rows of %d people print on one page in the all-crew PDF "
                     "(%s)" % (len(users),
                               ("shared EIN " + key) if key else "no EIN")),
        })

    # F2, the other half: `$ein` starts UNSET in the template, and an unset
    # variable equals "" in PHP, so a blank EIN on the very FIRST row never
    # trips `{if $ein != $row->ein}` and prints with no name header at all.
    if rows and _text(rows[0].get("ein")).strip() == "":
        flags.append({
            "kind": "first_row_no_ein",
            "count": 1,
            "text": ("The first person in the all-crew PDF has no EIN, so "
                     "their rows print with no name header"),
        })

    if no_hours:
        flags.append({
            "kind": "no_hours_data",
            "count": no_hours,
            "text": "%s no hours data" % _rows_have(no_hours),
        })

    # Someone with no EIN is a blank Employee External ID in the file, which
    # Employment Hero cannot match to anybody.
    no_ein_people = sorted({int(row.get("userID") or 0) for row in rows
                            if _text(row.get("ein")).strip() == ""})
    if no_ein_people:
        n = len(no_ein_people)
        flags.append({
            "kind": "no_ein",
            "count": n,
            "text": ("%s no EIN, so their lines go to Employment Hero with a "
                     "blank employee ID" % (
                         "1 person has" if n == 1 else "%d people have" % n)),
        })

    if no_user:
        flags.append({
            "kind": "no_crew_record",
            "count": no_user,
            "text": "%s no crew record" % _rows_have(no_user),
        })

    if no_call:
        flags.append({
            "kind": "no_call_record",
            "count": no_call,
            "text": ("%s no call or booking, so the workslip line has no date"
                     % _rows_have(no_call)),
        })

    # N4 — generateWorkslips() stamps `callID IN (...)` with NO week_ending = 0
    # guard, so a locked call with payslips_generated = 0 whose rows already
    # carry a week_ending would be MOVED out of its earlier run into this one.
    # Nothing in the repo sets payslips_generated back to 0, so it should be
    # rare; C2 has to decide what to do about it before it calls Generate.
    if mode == "next":
        moved = sum(1 for row in rows if int(row.get("week_ending") or 0) > 0)
        if moved:
            flags.append({
                "kind": "already_in_a_run",
                "count": moved,
                "text": ("%d row%s already in an earlier pay run, which "
                         "Generate would move" % (
                             moved, " is" if moved == 1 else "s are")),
            })

    return flags


def _paid_elsewhere_map(paid_elsewhere):
    """{user_id(int): company(str)} from whatever the route was given, or None.

    None means "the list could not be read" (or nobody asked), and the summary
    then carries none of the paid-elsewhere fields at all. An EMPTY dict is a
    list that was read and has nobody on it: the fields are there, and every
    paid_elsewhere is null.
    """
    if paid_elsewhere is None:
        return None
    out = {}
    for k, v in (paid_elsewhere or {}).items():
        try:
            uid = int(k)
        except (TypeError, ValueError):
            continue
        name = _text(v).strip()
        if uid > 0 and name:
            out[uid] = name
    return out


def paid_elsewhere_flag(people_listed):
    """D5: the neutral flag for people on the run who are paid by another
    company, or None. `people_listed` is {user_id: company} for the people
    actually IN this run. Listed LAST by pay_run_summary, after every real
    problem: it is expected, not wrong."""
    n = len(people_listed)
    if not n:
        return None
    companies = ", ".join(sorted(set(people_listed.values()), key=str.lower))
    return {
        "kind": "paid_elsewhere",
        "count": n,
        "text": ("%d paid by another company (%s): their wages-file lines are "
                 "expected to be refused by Employment Hero" % (n, companies)),
    }


def pay_run_summary(rows, mode="run", paid_elsewhere=None):
    """One pay run, or the next one: people, pay categories, totals and flags.

    PAID ELSEWHERE (BRIEF-accounting-paid-elsewhere.md D4, D5). `paid_elsewhere`
    is {user_id: "Pro Stage"} from goat_paid_elsewhere, or None. EVERY EXISTING
    FIGURE IS UNCHANGED BY IT: `totals`, `categories` and each person's hours and
    gross still include everyone, so they keep matching SmartStaff's PDF. When
    it is not None the summary ADDS `totals_paid_here` (crew, hours, gross with
    the listed people left out), `paid_elsewhere` on each person (the company,
    or null), and the D5 flag, last. When it is None none of those are added.

    `rows` are get-pay-run.php's rows in its order, which is already
    surname-first; the people list keeps that order rather than re-sorting, so
    THE GOAT's table reads down in the same order as the PDF's pages.

    EVERY FIGURE COMES FROM row_lines(), the PDF's lines. The category totals
    and the people totals are therefore the same addition done two ways, which
    is why §5.3 can promise the two tables agree — and why the test asserts it.
    """
    people = []
    by_user = {}
    cats = {}

    for row in rows:
        uid = int(row.get("userID") or 0)
        lines = row_lines(row)

        if uid not in by_user:
            p = {
                "user_id": uid,
                "name": person_name(row),
                "lastname": row.get("lastname"),
                "firstname": row.get("firstname"),
                "ein": row.get("ein"),
                "calls": 0,
                "hours": Decimal("0"),
                "gross": Decimal("0"),
                "lines": [],
                "_call_ids": set(),
            }
            by_user[uid] = p
            people.append(p)

        p = by_user[uid]

        call_id = int(row.get("callID") or 0)
        if call_id > 0:
            p["_call_ids"].add(call_id)

        for ln in lines:
            p["hours"] += ln["hours"]
            # The sum of ROUNDED lines, which is what the person's PDF adds up
            # to — not the rounded sum (note 1).
            p["gross"] += ln["gross"]
            p["lines"].append(ln)

            code = _text(ln["myob"]).strip()
            c = cats.get(code)
            if c is None:
                c = {"code": code, "crew": set(),
                     "hours": Decimal("0"), "gross": Decimal("0")}
                cats[code] = c
            c["crew"].add(uid)
            c["hours"] += ln["hours"]
            c["gross"] += ln["gross"]

    total_hours = Decimal("0")
    total_gross = Decimal("0")

    out_people = []
    for p in people:
        p["calls"] = len(p["_call_ids"])
        total_hours += p["hours"]
        total_gross += p["gross"]
        out_people.append({
            "user_id": p["user_id"],
            "name": p["name"],
            "lastname": p["lastname"],
            "firstname": p["firstname"],
            "ein": p["ein"],
            "calls": p["calls"],
            "hours": _f(p["hours"]),
            "gross": _f(p["gross"]),
            "lines": [{
                "date": ln["date"],
                "call": ln["call"],
                "booking": ln["booking"],
                "booking_id": ln["booking_id"],
                "call_id": ln["call_id"],
                "description": ln["description"],
                "rate": _f(ln["rate"]),
                "hours": _f(ln["hours"]),
                "hours_text": ln["hours_text"],
                "myob": ln["myob"],
                "gross": _f(ln["gross"]),
            } for ln in p["lines"]],
        })

    # P1b's order: by pay category code.
    out_cats = [{
        "code": cats[k]["code"],
        "crew": len(cats[k]["crew"]),
        "hours": _f(cats[k]["hours"]),
        "gross": _f(cats[k]["gross"]),
    } for k in sorted(cats)]

    out = {
        "people": out_people,
        "categories": out_cats,
        "totals": {
            "crew": len(by_user),
            "rows": len(rows),
            "hours": _f(total_hours),
            "gross": _f(total_gross),
            "calls": len({int(r.get("callID") or 0) for r in rows
                          if int(r.get("callID") or 0) > 0}),
        },
        "flags": pay_run_flags(rows, mode=mode),
    }

    listed = _paid_elsewhere_map(paid_elsewhere)
    if listed is None:
        return out

    # Added from the same Decimal figures as `totals`, so the two can only
    # differ by exactly the listed people's lines.
    here_crew = 0
    here_hours = Decimal("0")
    here_gross = Decimal("0")
    in_run = {}
    for p, op in zip(people, out_people):
        company = listed.get(p["user_id"])
        op["paid_elsewhere"] = company
        if company is not None:
            in_run[p["user_id"]] = company
            continue
        here_crew += 1
        here_hours += p["hours"]
        here_gross += p["gross"]

    out["totals_paid_here"] = {
        "crew": here_crew,
        "hours": _f(here_hours),
        "gross": _f(here_gross),
    }

    flag = paid_elsewhere_flag(in_run)
    if flag:
        out["flags"].append(flag)          # LAST, after every real problem (D5)

    return out
