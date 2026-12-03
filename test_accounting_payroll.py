#!/usr/bin/env python3
"""Workslip lines, wages-file lines and pay run figures — the pure half.

BRIEF-accounting-slice-c1.md §6, in the style of test_accounting_invoices.py.

EVERY NAME, EIN AND AMOUNT HERE IS MADE UP. Nothing in this file is a real
crew member, a real employee number or a real pay rate, and nothing is read off
prod — the figures are chosen to exercise a rule, not to match a run.

WHAT THIS FILE IS REALLY FOR: F1. SmartStaff reads the `calculated` column by
two different rules and they disagree on four stored values, which means a
workslip can show hours the wages file never sends — possibly-unpaid work. The
F1 table below is executable: every row of the table in accounting_payroll's
docstring is a case here, and if either rule is ever "simplified" into the
other, the table fails rather than the payroll going quietly wrong.

Run:  python3 test_accounting_payroll.py
"""
import json
import unittest
from decimal import Decimal

import accounting_payroll as P


# One pay run, generated 27 Oct 2026 14:42 Melbourne. Used throughout so the
# wages-file dates and the filename are all the same day.
WE = 1793072538


def row(**kw):
    """One get-pay-run.php row. Floats arrive AS STRINGS, which is what PDO
    sends, and `calculated` arrives as the raw stored text or None."""
    base = {
        "id": 1, "userID": 900, "callID": 500, "bookingID": 300,
        "paygradeID": 7, "week_ending": WE,
        "calculated": None,
        "day_hours": "0", "night_hours": "0",
        "day_rate": "0", "night_rate": "0",
        "start_date": 1792800000,
        "call_name": "Bump In", "booking_name": "Civic Hall",
        "ein": "7001", "firstname": "Dana", "lastname": "Abel",
        "day_desc": "Ordinary", "night_desc": "Night",
        "day_myob": "ORD", "night_myob": "NGT", "specialrate": "0",
    }
    base.update(kw)
    return base


def buckets(*specs):
    """`calculated` as SmartStaff stores it: a JSON array of pay buckets.

    Built as TEXT rather than through json.dumps, so hours and rates land in
    the string as bare JSON numbers however they were written here — a Decimal
    passed in stays 52.41 in the JSON and does not become the string "52.41",
    which would test a value SmartStaff never stores.
    """
    def num(v):
        return format(Decimal(str(v)), "f")
    return "[" + ",".join(
        '{"timeTotal": %s, "rate": %s, "description": %s, "myobCode": %s}'
        % (num(tt), num(rate), json.dumps(desc), json.dumps(code))
        for (tt, rate, desc, code) in specs) + "]"


def has_float(v):
    """True if a binary float is anywhere in the structure. Decimal(0.1) is
    0.1000000000000000055511…, and keeping float out of the path is the whole
    reason parse_calculated passes parse_float=Decimal."""
    if isinstance(v, float):
        return True
    if isinstance(v, dict):
        return any(has_float(x) for x in v.values())
    if isinstance(v, (list, tuple)):
        return any(has_float(x) for x in v)
    return False


class ParseCalculated(unittest.TestCase):

    def test_everything_php_decodes_to_null_comes_back_as_none(self):
        for raw in (None, "", "   ", "not json at all", "{oops", "null"):
            self.assertIsNone(P.parse_calculated(raw), repr(raw))

    def test_the_four_forking_values_are_NOT_collapsed_to_none(self):
        """THE POINT OF THE FUNCTION. A caller that cannot tell `[]` from NULL
        cannot report F1, so these must survive parsing distinct from None."""
        self.assertEqual(P.parse_calculated("[]"), [])
        self.assertEqual(P.parse_calculated("0"), 0)
        self.assertEqual(P.parse_calculated("false"), False)
        self.assertEqual(P.parse_calculated('""'), "")
        for raw in ("[]", "0", "false", '""'):
            self.assertIsNotNone(P.parse_calculated(raw), raw)

    def test_an_empty_object_parses_to_an_empty_dict(self):
        self.assertEqual(P.parse_calculated("{}"), {})

    def test_valid_buckets_parse_with_decimals_and_no_float(self):
        out = P.parse_calculated(buckets((Decimal("1.5"), 52.41, "Ordinary", "ORD")))
        self.assertEqual(out[0]["rate"], Decimal("52.41"))
        self.assertIsInstance(out[0]["rate"], Decimal)
        self.assertFalse(has_float(out))

    def test_nan_and_infinity_are_invalid_json_as_php_sees_them(self):
        """PHP's json_decode rejects both (they are not JSON), so they decode
        to null there — and Python's json would hand back a FLOAT nan."""
        for raw in ("NaN", "Infinity", "-Infinity", "[NaN]"):
            self.assertIsNone(P.parse_calculated(raw), raw)

    def test_an_already_decoded_value_passes_through(self):
        self.assertEqual(P.parse_calculated([{"timeTotal": 1}]), [{"timeTotal": 1}])


class PhpTruthiness(unittest.TestCase):
    """PHP's rules, not Python's. The one that matters is the empty object."""

    def test_an_empty_object_is_TRUE_because_php_decodes_it_to_a_stdclass(self):
        """Brief rev. 3's correction. An empty dict is falsy in Python and an
        empty stdClass is true in PHP; getting this backwards would have the
        PDF fall back to day/night hours on a `{}` row, which it does not."""
        self.assertTrue(P.php_truthy({}))
        self.assertTrue(P.php_truthy({"a": 1}))

    def test_an_empty_array_is_false(self):
        self.assertFalse(P.php_truthy([]))
        self.assertTrue(P.php_truthy([1]))

    def test_phps_other_falsy_values(self):
        for v in (None, False, 0, Decimal("0"), "", "0"):
            self.assertFalse(P.php_truthy(v), repr(v))
        for v in (True, 1, Decimal("0.5"), "0.0", "no"):
            self.assertTrue(P.php_truthy(v), repr(v))


# ── F1: the table, executable ───────────────────────────────────────────────

# stored `calculated`        PDF lines   wages lines   is it a fork?
F1_TABLE = (
    (None,              1, 1, False),
    ("",                1, 1, False),
    ("garbage",         1, 1, False),
    ("null",            1, 1, False),
    ("[]",              1, 0, True),
    ("0",               1, 0, True),
    ("false",           1, 0, True),
    ('""',              1, 0, True),
    ("{}",              0, 0, False),
)


class F1TheTwoRulesDisagree(unittest.TestCase):
    """workslips.php asks `! is_null()`; workslips.tpl asks "is it truthy".

    The row used below has day hours, so "fall back to day/night" and "use the
    (empty) buckets" give visibly different answers: one printed line, or none.
    """

    def forked_row(self, raw):
        return row(calculated=raw, day_hours="8", day_rate="40.00", day_myob="ORD")

    def test_the_f1_table(self):
        for raw, n_pdf, n_wages, _fork in F1_TABLE:
            r = self.forked_row(raw)
            self.assertEqual(len(P.row_lines(r)), n_pdf,
                             "PDF lines for %r" % (raw,))
            self.assertEqual(len(P.wages_lines(r)), n_wages,
                             "wages lines for %r" % (raw,))

    def test_an_empty_object_is_the_one_that_is_NOT_a_fork(self):
        """It prints nothing and sends nothing — agreement, not a hole."""
        r = self.forked_row("{}")
        self.assertEqual(P.row_lines(r), [])
        self.assertEqual(P.wages_lines(r), [])

    def test_the_flag_counts_exactly_the_forked_rows(self):
        rows = [self.forked_row(raw) for raw, _p, _w, _f in F1_TABLE]
        expected = sum(1 for _r, _p, _w, fork in F1_TABLE if fork)
        self.assertEqual(expected, 4)          # [] 0 false ""
        flags = P.pay_run_flags(rows)
        hit = [f for f in flags if f["kind"] == "workslip_not_in_wages_file"]
        self.assertEqual(len(hit), 1)
        self.assertEqual(hit[0]["count"], 4)
        self.assertIn("4 rows show hours on the workslip", hit[0]["text"])

    def test_f1_is_the_first_flag_shown(self):
        """It is money a crew member may not have been paid. It outranks every
        presentation flag below it (§4.1)."""
        rows = [self.forked_row("[]"), row(ein="", userID=901),
                row(ein="", userID=902)]
        flags = P.pay_run_flags(rows)
        self.assertTrue(flags)
        self.assertEqual(flags[0]["kind"], "workslip_not_in_wages_file")

    def test_a_clean_run_raises_no_f1_flag(self):
        rows = [row(calculated=buckets((8, "40.00", "Ordinary", "ORD")))]
        kinds = [f["kind"] for f in P.pay_run_flags(rows)]
        self.assertNotIn("workslip_not_in_wages_file", kinds)


# ── F2: the PDF paginates on EIN, not userID ────────────────────────────────

class F2SharedEin(unittest.TestCase):

    def two_people(self, ein_a, ein_b):
        return [
            row(userID=900, lastname="Abel",   firstname="Dana", ein=ein_a,
                calculated=buckets((4, "40.00", "Ordinary", "ORD"))),
            row(userID=901, lastname="Brandt", firstname="Kim",  ein=ein_b,
                calculated=buckets((4, "40.00", "Ordinary", "ORD"))),
        ]

    def test_two_people_sharing_an_ein_stay_two_people_and_are_flagged_once(self):
        rows = self.two_people("7001", "7001")
        out = P.pay_run_summary(rows)
        self.assertEqual(len(out["people"]), 2)
        self.assertEqual(out["totals"]["crew"], 2)
        hit = [f for f in out["flags"] if f["kind"] == "shared_ein"]
        self.assertEqual(len(hit), 1)
        self.assertEqual(hit[0]["count"], 2)
        self.assertIn("shared EIN 7001", hit[0]["text"])
        self.assertIn("one page in the all-crew PDF", hit[0]["text"])

    def test_two_people_with_BLANK_eins_are_flagged_the_same_way(self):
        """A blank EIN counts as an EIN for this: `"" != ""` is false, so the
        template never starts a new page between them."""
        rows = self.two_people("", "")
        out = P.pay_run_summary(rows)
        self.assertEqual(len(out["people"]), 2)
        hit = [f for f in out["flags"] if f["kind"] == "shared_ein"]
        self.assertEqual(len(hit), 1)
        self.assertIn("no EIN", hit[0]["text"])

    def test_different_eins_are_not_flagged(self):
        out = P.pay_run_summary(self.two_people("7001", "7002"))
        self.assertEqual([f for f in out["flags"] if f["kind"] == "shared_ein"], [])

    def test_a_blank_ein_on_the_very_first_row_gets_no_header_at_all(self):
        """`$ein` starts UNSET and an unset variable equals "" in PHP, so the
        first row's blank EIN never trips `{if $ein != $row->ein}` (F2)."""
        rows = [row(userID=900, ein="", lastname="Abel",
                    calculated=buckets((4, "40.00", "Ordinary", "ORD"))),
                row(userID=901, ein="7002", lastname="Brandt",
                    calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        kinds = [f["kind"] for f in P.pay_run_flags(rows)]
        self.assertIn("first_row_no_ein", kinds)

    def test_a_filled_ein_on_the_first_row_raises_nothing(self):
        rows = [row(ein="7001", calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        kinds = [f["kind"] for f in P.pay_run_flags(rows)]
        self.assertNotIn("first_row_no_ein", kinds)


# ── row_lines: the workslip PDF's lines ─────────────────────────────────────

class RowLines(unittest.TestCase):

    def test_a_bucket_with_no_hours_is_skipped(self):
        """`{if $calculated->timeTotal gt 0}` — the PDF's threshold."""
        r = row(calculated=buckets((0, "40.00", "Ordinary", "ORD"),
                                   (3, "40.00", "Ordinary", "ORD")))
        lines = P.row_lines(r)
        self.assertEqual(len(lines), 1)
        self.assertEqual(lines[0]["hours"], Decimal("3"))

    def test_a_negative_bucket_is_skipped_too(self):
        r = row(calculated=buckets((Decimal("-2"), "40.00", "Ordinary", "ORD")))
        self.assertEqual(P.row_lines(r), [])

    def test_null_calculated_falls_back_to_day_then_night(self):
        r = row(calculated=None,
                day_hours="8", day_rate="40.00", day_desc="Ordinary", day_myob="ORD",
                night_hours="2", night_rate="60.00", night_desc="Night", night_myob="NGT")
        lines = P.row_lines(r)
        self.assertEqual([l["description"] for l in lines], ["Ordinary", "Night"])
        self.assertEqual([l["myob"] for l in lines], ["ORD", "NGT"])
        self.assertEqual(lines[0]["gross"], Decimal("320.00"))
        self.assertEqual(lines[1]["gross"], Decimal("120.00"))

    def test_the_fallback_skips_a_zero_half(self):
        r = row(day_hours="0", night_hours="2", night_rate="60.00",
                night_desc="Night", night_myob="NGT")
        lines = P.row_lines(r)
        self.assertEqual(len(lines), 1)
        self.assertEqual(lines[0]["description"], "Night")

    def test_gross_is_rounded_per_line_half_up(self):
        """P2's prod PDF: $52.41 × 1.5 h prints $78.62, where the exact value
        is 78.615. Half-even would give 78.61."""
        for hours, rate, expected in (("2", "66.45", "132.90"),
                                      ("3", "52.41", "157.23"),
                                      ("8", "38.71", "309.68"),
                                      ("1.5", "52.41", "78.62")):
            r = row(calculated=buckets((Decimal(hours), rate, "Ordinary", "ORD")))
            self.assertEqual(P.row_lines(r)[0]["gross"], Decimal(expected),
                             "%s x %s" % (hours, rate))

    def test_an_exact_half_cent_goes_up(self):
        r = row(calculated=buckets((1, "10.005", "Ordinary", "ORD")))
        self.assertEqual(P.row_lines(r)[0]["gross"], Decimal("10.01"))

    def test_a_persons_gross_is_the_sum_of_ROUNDED_lines(self):
        """Not the rounded sum. The PDF formats each line on its own, so three
        78.615 lines print as three 78.62s and add to 235.86 on the page —
        while the rounded exact sum would be 235.85."""
        r = row(calculated=buckets((Decimal("1.5"), "52.41", "Ordinary", "ORD"),
                                   (Decimal("1.5"), "52.41", "Ordinary", "ORD"),
                                   (Decimal("1.5"), "52.41", "Ordinary", "ORD")))
        out = P.pay_run_summary([r])
        self.assertEqual(out["people"][0]["gross"], 235.86)
        exact = Decimal("1.5") * Decimal("52.41") * 3
        self.assertEqual(P._money(exact), Decimal("235.85"))

    def test_a_row_with_no_call_has_no_date_and_no_link_ids(self):
        r = row(start_date=None, call_name=None, booking_name=None,
                callID=0, bookingID=0, day_hours="4", day_rate="40.00")
        ln = P.row_lines(r)[0]
        self.assertIsNone(ln["date"])
        self.assertIsNone(ln["call"])
        self.assertEqual(ln["call_id"], 0)
        self.assertEqual(ln["booking_id"], 0)

    def test_buckets_of_an_object_are_walked_by_value_as_php_foreach_does(self):
        r = row(calculated=json.dumps({"a": {"timeTotal": 2, "rate": 40,
                                             "description": "Ordinary",
                                             "myobCode": "ORD"}}))
        self.assertEqual(len(P.row_lines(r)), 1)

    def test_a_truthy_scalar_prints_nothing(self):
        """`{foreach from=5}` iterates zero times."""
        r = row(calculated="5", day_hours="8", day_rate="40.00")
        self.assertEqual(P.row_lines(r), [])


# ── wages_lines and the file ───────────────────────────────────────────────

class WagesLines(unittest.TestCase):

    def test_the_threshold_is_not_zero_NOT_greater_than_zero(self):
        """workslips.php uses `timeTotal == 0 → continue`, so a NEGATIVE
        bucket reaches the wages file while the PDF skips it (note 2)."""
        r = row(calculated=buckets((Decimal("-1.5"), "52.41", "Ordinary", "ORD")))
        self.assertEqual(P.row_lines(r), [])
        self.assertEqual(len(P.wages_lines(r)), 1)
        self.assertEqual(P.wages_lines(r)[0]["hours"], Decimal("-1.5"))

    def test_a_negative_row_is_flagged(self):
        rows = [row(calculated=buckets((Decimal("-1.5"), "52.41", "Ordinary", "ORD")))]
        hit = [f for f in P.pay_run_flags(rows) if f["kind"] == "negative_hours"]
        self.assertEqual(len(hit), 1)
        self.assertIn("the PDF and the wages file disagree", hit[0]["text"])

    def test_a_zero_bucket_reaches_neither(self):
        r = row(calculated=buckets((0, "52.41", "Ordinary", "ORD")))
        self.assertEqual(P.row_lines(r), [])
        self.assertEqual(P.wages_lines(r), [])

    def test_null_calculated_falls_back_to_day_and_night_myob_codes(self):
        r = row(calculated=None, day_hours="8", day_myob="ORD",
                night_hours="2", night_myob="NGT")
        self.assertEqual([l["myob"] for l in P.wages_lines(r)], ["ORD", "NGT"])

    def test_the_date_is_the_runs_melbourne_day_as_d_m_y(self):
        self.assertEqual(P.wages_date(WE), "27/10/26")

    def test_the_header_is_byte_for_byte_workslips_phps_own(self):
        self.assertEqual(
            P.WAGES_HEADER,
            "Pay category external ID,Date,Units,Employee External ID")

    def test_the_file_is_crlf_separated_with_no_trailing_newline(self):
        """implode("\\r\\n", ...) — nothing after the last line."""
        text = P.wages_file_text([row(calculated=buckets((8, "40.00", "Ordinary", "ORD")))])
        self.assertIn("\r\n", text)
        self.assertFalse(text.endswith("\r\n"))
        self.assertFalse(text.endswith("\n"))

    def test_an_empty_run_is_the_header_alone(self):
        self.assertEqual(P.wages_file_text([]), P.WAGES_HEADER)


# The three-person fixture, written out by hand. THE ROWS ARE IN SmartStaff's
# OWN ORDER (users.lastname, accounting.userID, calls.start_date) and not in
# get-pay-run.php's, which adds users.firstname and accounting.id (N3): the
# display order is THE GOAT's choice, but a wages file is SmartStaff's
# document, so a fixture claiming to be one follows its order. With three
# distinct surnames the two orders coincide, which is why this fixture can be
# written once and mean both.
WAGES_FIXTURE = [
    # Abel: two buckets, both printed and both sent.
    row(id=11, userID=900, lastname="Abel", firstname="Dana", ein="7001",
        calculated=buckets((8, "40.00", "Ordinary", "ORD"),
                           (2, "60.00", "Night", "NGT"))),
    # Brandt: NULL calculated, day hours only — the fallback path.
    row(id=12, userID=901, lastname="Brandt", firstname="Kim", ein="7002",
        calculated=None, day_hours="6", day_rate="44.00",
        day_desc="Ordinary", day_myob="ORD"),
    # Calder: one zero bucket (neither) and one negative (wages file only).
    row(id=13, userID=902, lastname="Calder", firstname="Lee", ein="7003",
        calculated=buckets((0, "44.00", "Ordinary", "ORD"),
                           (Decimal("-1.5"), "44.00", "Load out", "LOAD"))),
]

WAGES_EXPECTED = (
    "Pay category external ID,Date,Units,Employee External ID\r\n"
    "ORD,27/10/26,8,7001\r\n"
    "NGT,27/10/26,2,7001\r\n"
    "ORD,27/10/26,6,7002\r\n"
    "LOAD,27/10/26,-1.5,7003"
)


class WagesFileFixture(unittest.TestCase):

    def test_byte_for_byte(self):
        self.assertEqual(P.wages_file_text(WAGES_FIXTURE), WAGES_EXPECTED)

    def test_the_fixture_exercises_both_rules_and_the_fork(self):
        """A fixture that only had ordinary rows would pass whatever the rules
        were. This one has a fallback row, a skipped zero and a negative."""
        self.assertEqual(len(P.row_lines(WAGES_FIXTURE[2])), 0)
        self.assertEqual(len(P.wages_lines(WAGES_FIXTURE[2])), 1)


class PhpNumberText(unittest.TestCase):
    """What PHP's own float-to-string puts in the Units column."""

    def test_trailing_zeros_go_and_an_integral_value_loses_its_point(self):
        self.assertEqual(P._php_num_text(Decimal("8.0")), "8")
        self.assertEqual(P._php_num_text(Decimal("7.50")), "7.5")
        self.assertEqual(P._php_num_text(Decimal("0.25")), "0.25")
        self.assertEqual(P._php_num_text(8), "8")
        self.assertEqual(P._php_num_text(Decimal("-1.5")), "-1.5")

    def test_a_hundred_is_not_scientific_notation(self):
        """Decimal.normalize() turns 100 into 1E+2."""
        self.assertEqual(P._php_num_text(Decimal("100.00")), "100")


# ── pay_run_summary ────────────────────────────────────────────────────────

class PayRunSummary(unittest.TestCase):

    def three_people(self):
        return P.pay_run_summary(WAGES_FIXTURE)

    def test_people_keep_the_surname_order_the_rows_arrived_in(self):
        out = self.three_people()
        self.assertEqual([p["name"] for p in out["people"]],
                         ["Abel, Dana", "Brandt, Kim", "Calder, Lee"])

    def test_a_person_is_a_userid_not_a_row(self):
        rows = [row(id=1, userID=900, callID=500),
                row(id=2, userID=900, callID=501)]
        for r in rows:
            r["calculated"] = buckets((4, "40.00", "Ordinary", "ORD"))
        out = P.pay_run_summary(rows)
        self.assertEqual(len(out["people"]), 1)
        self.assertEqual(out["people"][0]["calls"], 2)
        self.assertEqual(out["totals"]["rows"], 2)
        self.assertEqual(out["totals"]["crew"], 1)

    def test_the_category_totals_equal_the_people_totals(self):
        """THE PROMISE §5.3 MAKES: the two tables are the same addition done
        two ways (by person, by pay category), so they must agree."""
        out = self.three_people()
        cat_hours = sum(Decimal(str(c["hours"])) for c in out["categories"])
        cat_gross = sum(Decimal(str(c["gross"])) for c in out["categories"])
        ppl_hours = sum(Decimal(str(p["hours"])) for p in out["people"])
        ppl_gross = sum(Decimal(str(p["gross"])) for p in out["people"])
        self.assertEqual(cat_hours, ppl_hours)
        self.assertEqual(cat_gross, ppl_gross)
        self.assertEqual(cat_hours, Decimal(str(out["totals"]["hours"])))
        self.assertEqual(cat_gross, Decimal(str(out["totals"]["gross"])))

    def test_the_categories_are_ordered_by_code(self):
        out = self.three_people()
        codes = [c["code"] for c in out["categories"]]
        self.assertEqual(codes, sorted(codes))
        self.assertEqual(codes, ["NGT", "ORD"])

    def test_the_figures_are_the_pdfs(self):
        out = self.three_people()
        # Abel 8 × 40 + 2 × 60 = 440; Brandt 6 × 44 = 264; Calder prints nothing.
        self.assertEqual(out["people"][0]["gross"], 440.00)
        self.assertEqual(out["people"][1]["gross"], 264.00)
        self.assertEqual(out["people"][2]["gross"], 0)
        self.assertEqual(out["totals"]["gross"], 704.00)
        self.assertEqual(out["totals"]["hours"], 16.0)

    def test_a_row_with_no_hours_at_all_is_flagged(self):
        rows = [row(calculated=None, day_hours="0", night_hours="0")]
        hit = [f for f in P.pay_run_flags(rows) if f["kind"] == "no_hours_data"]
        self.assertEqual(len(hit), 1)
        self.assertIn("1 row has no hours data", hit[0]["text"])

    def test_a_row_whose_user_join_matched_nothing_is_flagged(self):
        rows = [row(userID=0, lastname=None, firstname=None, ein=None,
                    day_hours="4", day_rate="40.00")]
        kinds = [f["kind"] for f in P.pay_run_flags(rows)]
        self.assertIn("no_crew_record", kinds)

    def test_a_person_with_no_ein_is_flagged_for_employment_hero(self):
        rows = [row(ein="", calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        hit = [f for f in P.pay_run_flags(rows) if f["kind"] == "no_ein"]
        self.assertEqual(len(hit), 1)
        self.assertIn("blank employee ID", hit[0]["text"])

    def test_a_row_with_no_call_or_booking_is_flagged(self):
        rows = [row(call_name=None, booking_name=None, callID=0, bookingID=0,
                    day_hours="4", day_rate="40.00")]
        hit = [f for f in P.pay_run_flags(rows) if f["kind"] == "no_call_record"]
        self.assertEqual(len(hit), 1)
        self.assertIn("no date", hit[0]["text"])

    def test_a_clean_run_has_no_flags_at_all(self):
        rows = [row(calculated=buckets((8, "40.00", "Ordinary", "ORD")))]
        self.assertEqual(P.pay_run_flags(rows), [])

    def test_nothing_in_the_response_is_a_decimal(self):
        """It has to survive jsonify, which cannot serialise a Decimal. The
        arithmetic was all done in Decimal before this point."""
        out = self.three_people()
        self.assertFalse(any(isinstance(v, Decimal) for v in out["totals"].values()))
        for p in out["people"]:
            self.assertNotIsInstance(p["gross"], Decimal)
            for ln in p["lines"]:
                self.assertNotIsInstance(ln["gross"], Decimal)


class NextRunOnly(unittest.TestCase):
    """N4 — generateWorkslips() has no `week_ending = 0` guard, so a locked
    call with payslips_generated = 0 whose rows already carry a week_ending
    would be MOVED out of its earlier run into the new one."""

    def test_rows_already_in_a_run_are_flagged_in_next_mode(self):
        rows = [row(week_ending=WE, calculated=buckets((4, "40.00", "Ordinary", "ORD"))),
                row(week_ending=0, userID=901,
                    calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        hit = [f for f in P.pay_run_flags(rows, mode="next")
               if f["kind"] == "already_in_a_run"]
        self.assertEqual(len(hit), 1)
        self.assertEqual(hit[0]["count"], 1)
        self.assertIn("Generate would move", hit[0]["text"])

    def test_the_same_rows_raise_nothing_in_run_mode(self):
        """In a run every row has a week_ending by definition — the flag would
        fire on every pay run ever opened."""
        rows = [row(week_ending=WE, calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        kinds = [f["kind"] for f in P.pay_run_flags(rows, mode="run")]
        self.assertNotIn("already_in_a_run", kinds)


# ── labels and filenames ───────────────────────────────────────────────────

class LabelsAndNames(unittest.TestCase):

    def test_the_label_is_the_moment_generate_was_clicked_in_melbourne(self):
        """The 27 Oct 2026 run from brief §7 step 10."""
        self.assertEqual(P.pay_run_label(WE), "Tue 27 Oct 2026, 14:42")

    def test_the_filename_is_the_runs_date_not_todays(self):
        """workslips.php names its download from date("Ymd") — TODAY — so two
        runs downloaded the same afternoon collide. This one names the run."""
        self.assertEqual(P.wages_filename(WE), "20261027 Wages.txt")

    def test_a_run_at_2330_utc_lands_on_the_NEXT_melbourne_day(self):
        # 2026-10-27 23:30 UTC is 2026-10-28 10:30 in Melbourne (AEDT, +11).
        ts = 1793143800
        self.assertEqual(P.pay_run_label(ts), "Wed 28 Oct 2026, 10:30")
        self.assertEqual(P.wages_filename(ts), "20261028 Wages.txt")
        self.assertEqual(P.wages_date(ts), "28/10/26")

    def test_either_side_of_the_dst_boundary(self):
        """Melbourne goes to AEDT at 2am on the first Sunday in October 2026
        (4 Oct). 15:59 UTC on the 3rd is 02:59 AEST; one hour later is 04:00
        AEDT, not 03:00 — and the labels have to say so."""
        before = 1791043140          # 2026-10-03 15:59 UTC
        jump   = 1791043200          # one minute later
        after  = 1791046800          # 2026-10-03 17:00 UTC
        self.assertEqual(P.pay_run_label(before), "Sun 4 Oct 2026, 01:59")
        # 02:00 does not exist that morning: the next minute is 03:00.
        self.assertEqual(P.pay_run_label(jump),   "Sun 4 Oct 2026, 03:00")
        self.assertEqual(P.pay_run_label(after),  "Sun 4 Oct 2026, 04:00")
        self.assertEqual(P.wages_filename(before), "20261004 Wages.txt")

    def test_the_label_never_reconstructs_the_timestamp(self):
        """The rule on fetch_crew_workslips: the per-person PDF route matches
        on this exact int, so a value rebuilt from a formatted date would miss
        by seconds and 404. Labelling must not round-trip it."""
        for ts in (WE, WE + 1, WE + 59):
            self.assertEqual(P.pay_run_label(ts)[:17], P.pay_run_label(WE)[:17])


class PersonName(unittest.TestCase):

    def test_last_comma_first(self):
        self.assertEqual(P.person_name(row(lastname="Abel", firstname="Dana")),
                         "Abel, Dana")

    def test_a_missing_half_does_not_leave_a_dangling_comma(self):
        self.assertEqual(P.person_name(row(lastname="Abel", firstname="")), "Abel")
        self.assertEqual(P.person_name(row(lastname=None, firstname="Dana")), "Dana")
        self.assertEqual(P.person_name(row(lastname=None, firstname=None)), "")

    def test_a_name_comes_back_still_encoded_for_the_page_to_decode_once(self):
        """SmartStaff stores them HTML-encoded and the page runs
        decodeEntities() then escapeHtml(); decoding here would decode twice."""
        self.assertEqual(
            P.person_name(row(lastname="O&#39;Lack", firstname="Dana")),
            "O&#39;Lack, Dana")


if __name__ == "__main__":
    unittest.main(verbosity=2)
