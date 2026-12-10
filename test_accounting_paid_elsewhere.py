#!/usr/bin/env python3
"""Payroll: crew paid by another company (BRIEF-accounting-paid-elsewhere.md §7).

THREE THINGS ARE CHECKED HERE:

1. pay_run_summary() with and without the list. THE PROMISE THAT MATTERS is
   D4: every figure that already agrees with SmartStaff (people, categories,
   totals, the existing flags) is identical whatever the list says. The list
   only ADDS totals_paid_here, a per-person paid_elsewhere, and one neutral
   flag, last.

2. The pay run routes. The list is read from get-paid-elsewhere.php, and if
   that read fails the pay run STILL comes back, without the additions and with
   one info flag. The pay run never fails because of this list.

3. The list's own routes: Payroll-gated (owners AND Payroll grants, D6), shape
   checks, and an audit row after a confirmed add or remove, never before (D9).

SmartStaff is faked at the HTTP boundary and every call to it is recorded.

Run:  python3 test_accounting_paid_elsewhere.py
"""
import copy
import json
import unittest
from unittest import mock

import accounting_payroll as P
import app as A
from test_accounting_payroll import WAGES_FIXTURE, buckets, row

WE = 1793072538
MIKE = 10261
OTHER = 2973

OWNER_ACCESS = {"owner": True, "areas": ["invoicing", "payroll", "dashboard"]}
PAYROLL_GRANT = {"owner": False, "areas": ["payroll"]}
INVOICING_ONLY = {"owner": False, "areas": ["invoicing"]}
_UNSET = object()

# Abel 440 (8 × 40 + 2 × 60), Brandt 264 (6 × 44), Calder −66 (−1.5 × 44 on
# the wages side only; the PDF prints nothing for Calder, so 0 here).
ABEL, BRANDT, CALDER = 900, 901, 902


def fixture():
    return copy.deepcopy(list(WAGES_FIXTURE))


def without_additions(summary):
    """The summary as it was before this slice: the D4 fields taken out."""
    s = copy.deepcopy(summary)
    s.pop("totals_paid_here", None)
    for p in s["people"]:
        p.pop("paid_elsewhere", None)
    s["flags"] = [f for f in s["flags"] if f["kind"] != "paid_elsewhere"]
    return s


# ── 1. pay_run_summary ─────────────────────────────────────────────────────

class SummaryWithoutTheList(unittest.TestCase):

    def test_none_adds_nothing_at_all(self):
        """None is "the list could not be read": the summary is exactly what
        it was before this slice."""
        before = P.pay_run_summary(fixture(), mode="run")
        after = P.pay_run_summary(fixture(), mode="run", paid_elsewhere=None)
        self.assertEqual(before, after)
        self.assertNotIn("totals_paid_here", after)
        for p in after["people"]:
            self.assertNotIn("paid_elsewhere", p)

    def test_an_empty_list_changes_no_existing_figure(self):
        before = P.pay_run_summary(fixture(), mode="run")
        after = P.pay_run_summary(fixture(), mode="run", paid_elsewhere={})
        self.assertEqual(without_additions(after), before)

    def test_an_empty_list_marks_nobody_and_paid_here_equals_the_totals(self):
        s = P.pay_run_summary(fixture(), paid_elsewhere={})
        self.assertTrue(all(p["paid_elsewhere"] is None for p in s["people"]))
        self.assertEqual(s["totals_paid_here"]["crew"], s["totals"]["crew"])
        self.assertEqual(s["totals_paid_here"]["hours"], s["totals"]["hours"])
        self.assertEqual(s["totals_paid_here"]["gross"], s["totals"]["gross"])
        self.assertNotIn("paid_elsewhere", [f["kind"] for f in s["flags"]])


class SummaryWithTheList(unittest.TestCase):

    def setUp(self):
        self.before = P.pay_run_summary(fixture(), mode="run")
        self.s = P.pay_run_summary(fixture(), mode="run",
                                   paid_elsewhere={ABEL: "Pro Stage"})

    def test_every_existing_figure_is_unchanged(self):
        """D4: the totals stay SmartStaff's totals, so they still match the
        PDF and the P1 checks."""
        self.assertEqual(without_additions(self.s), self.before)
        self.assertEqual(self.s["totals"], self.before["totals"])
        self.assertEqual(self.s["categories"], self.before["categories"])

    def test_paid_here_drops_exactly_that_persons_lines(self):
        abel = [p for p in self.before["people"] if p["user_id"] == ABEL][0]
        t, h = self.before["totals"], self.s["totals_paid_here"]
        self.assertEqual(h["crew"], t["crew"] - 1)
        self.assertAlmostEqual(h["hours"], t["hours"] - abel["hours"], places=6)
        self.assertAlmostEqual(h["gross"], t["gross"] - abel["gross"], places=2)
        # Abel 440 out of 704: Brandt 264 + Calder 0 are left.
        self.assertEqual(h["gross"], 264.00)

    def test_each_person_carries_the_company_or_null(self):
        by = {p["user_id"]: p["paid_elsewhere"] for p in self.s["people"]}
        self.assertEqual(by, {ABEL: "Pro Stage", BRANDT: None, CALDER: None})

    def test_the_person_keeps_their_own_figures(self):
        """Being on the list labels someone; it does not zero them."""
        a0 = [p for p in self.before["people"] if p["user_id"] == ABEL][0]
        a1 = [p for p in self.s["people"] if p["user_id"] == ABEL][0]
        self.assertEqual(a1["gross"], a0["gross"])
        self.assertEqual(a1["hours"], a0["hours"])
        self.assertEqual(a1["lines"], a0["lines"])

    def test_the_flag_is_neutral_and_last(self):
        """D5: expected, not wrong, so it comes after every real problem."""
        flags = self.s["flags"]
        self.assertEqual(flags[-1]["kind"], "paid_elsewhere")
        self.assertEqual(flags[-1]["count"], 1)
        self.assertEqual(
            flags[-1]["text"],
            "1 paid by another company (Pro Stage): their wages-file lines are "
            "expected to be refused by Employment Hero")
        # The real problems before it are the ones that were already there.
        self.assertEqual(flags[:-1], self.before["flags"])
        self.assertTrue(self.before["flags"], "fixture should carry real flags")

    def test_a_listed_user_absent_from_the_run_gives_no_flag(self):
        s = P.pay_run_summary(fixture(), paid_elsewhere={7337: "Pro Stage"})
        self.assertNotIn("paid_elsewhere", [f["kind"] for f in s["flags"]])
        self.assertEqual(s["totals_paid_here"]["gross"], s["totals"]["gross"])
        self.assertEqual(s["totals_paid_here"]["crew"], s["totals"]["crew"])

    def test_two_companies_are_both_named(self):
        s = P.pay_run_summary(fixture(),
                              paid_elsewhere={ABEL: "Pro Stage", BRANDT: "Acme Rigging"})
        f = s["flags"][-1]
        self.assertEqual(f["count"], 2)
        self.assertIn("(Acme Rigging, Pro Stage)", f["text"])

    def test_string_ids_are_accepted(self):
        """JSON object keys are strings; the map is keyed on int user ids."""
        s = P.pay_run_summary(fixture(), paid_elsewhere={str(ABEL): "Pro Stage"})
        by = {p["user_id"]: p["paid_elsewhere"] for p in s["people"]}
        self.assertEqual(by[ABEL], "Pro Stage")

    def test_next_mode_keeps_its_own_flag_ahead_of_this_one(self):
        rows = fixture()          # every row carries a week_ending
        s = P.pay_run_summary(rows, mode="next", paid_elsewhere={ABEL: "Pro Stage"})
        kinds = [f["kind"] for f in s["flags"]]
        self.assertIn("already_in_a_run", kinds)
        self.assertEqual(kinds[-1], "paid_elsewhere")

    def test_per_line_rounding_is_kept_in_paid_here(self):
        """Doyle's three $78.62 lines add to $235.86, not $235.85: totals_paid_here
        adds the same rounded lines as the people table."""
        rows = fixture() + [
            row(id=14, userID=903, lastname="Doyle", firstname="Sam", ein="7004",
                calculated=buckets((1.5, "52.41", "Ordinary", "ORD"),
                                   (1.5, "52.41", "Ordinary", "ORD"),
                                   (1.5, "52.41", "Ordinary", "ORD")))]
        s = P.pay_run_summary(rows, paid_elsewhere={ABEL: "Pro Stage", BRANDT: "X"})
        self.assertEqual(s["totals_paid_here"]["gross"], 235.86)


# ── fakes for the routes ───────────────────────────────────────────────────

class FakeResp:
    def __init__(self, code, body):
        self.status_code = code
        self.content = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.text = self.content.decode("utf-8", "replace")
        self.headers = {}


class FakeSS:
    def __init__(self, t):
        self.t = t

    def _answer(self, url):
        for frag, answer in self.t.answers.items():
            if frag in url:
                if isinstance(answer, Exception):
                    raise answer
                return answer
        return FakeResp(200, {})

    def get(self, url, params=None, timeout=None):
        self.t.calls.append(("GET", url, dict(params or {}), None))
        return self._answer(url)

    def post(self, url, json=None, timeout=None):
        self.t.calls.append(("POST", url, {}, json))
        return self._answer(url)


RUN_ROWS = fixture()
RUN_BODY = {"mode": "run", "week_ending": WE, "rows": RUN_ROWS,
            "calls_without_pay_rows": None}
NEXT_BODY = {"mode": "next", "week_ending": None, "rows": RUN_ROWS,
             "calls_without_pay_rows": []}

ENTRY = {"id": 5, "user_id": ABEL, "firstname": "Dana", "lastname": "Abel",
         "ein": "7001", "paid_by": "Pro Stage", "note": "crew boss",
         "added_by": MIKE, "added_at": "2026-12-10 14:02:11",
         "added_by_firstname": "Mike", "added_by_lastname": "Lack",
         "removed_by": None, "removed_at": None,
         "removed_by_firstname": None, "removed_by_lastname": None,
         "active": True}
REMOVED = dict(ENTRY, removed_by=MIKE, removed_at="2026-12-10 15:00:00", active=False)
LIST_BODY = {"entries": [ENTRY], "all": False}


class Base(unittest.TestCase):
    def setUp(self):
        self.calls = []
        self.audits = []
        self.answers = {
            "get-pay-run.php": FakeResp(200, RUN_BODY),
            "get-paid-elsewhere.php": FakeResp(200, LIST_BODY),
            "set-paid-elsewhere.php": FakeResp(200, {"ok": True, "entry": ENTRY}),
        }
        self.ss = FakeSS(self)

    def call(self, path, method="GET", body=None, user_id=MIKE, access=_UNSET,
             cohort="admin"):
        acc = OWNER_ACCESS if access is _UNSET else access
        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            with mock.patch.multiple(A, get_ss_session=lambda: self.ss,
                                     accounting_access=lambda: acc):
                with mock.patch.object(
                        A, "_write_audit",
                        side_effect=lambda *a, **k: self.audits.append(a)):
                    with mock.patch.dict(A._ss_identity,
                                         {"t": {"cohort": cohort, "usergroupID": 1,
                                                "user_id": user_id}}):
                        if method == "POST":
                            r = c.post(path, json=body)
                        else:
                            r = c.get(path)
        try:
            data = r.get_json()
        except Exception:
            data = None
        return r, data


# ── 2. the pay run routes ──────────────────────────────────────────────────

class PayRunRoutes(Base):

    PATHS = ("/api/accounting/payruns/%d" % WE, "/api/accounting/payruns/next")

    def test_the_list_is_read_and_applied(self):
        for path in self.PATHS:
            if path.endswith("next"):
                self.answers["get-pay-run.php"] = FakeResp(200, NEXT_BODY)
            r, d = self.call(path)
            self.assertEqual(r.status_code, 200, path)
            by = {p["user_id"]: p["paid_elsewhere"] for p in d["people"]}
            self.assertEqual(by[ABEL], "Pro Stage", path)
            self.assertEqual(d["totals_paid_here"]["gross"], 264.00, path)
            self.assertEqual(d["totals"]["gross"], 704.00, path)
            self.assertEqual(d["flags"][-1]["kind"], "paid_elsewhere", path)

    def test_the_pay_run_is_asked_first_and_the_list_second(self):
        self.call(self.PATHS[0])
        self.assertIn("get-pay-run.php", self.calls[0][1])
        self.assertIn("get-paid-elsewhere.php", self.calls[1][1])
        self.assertEqual(len(self.calls), 2)

    def test_a_removed_entry_in_the_answer_is_ignored(self):
        self.answers["get-paid-elsewhere.php"] = FakeResp(
            200, {"entries": [REMOVED], "all": True})
        r, d = self.call(self.PATHS[0])
        self.assertTrue(all(p["paid_elsewhere"] is None for p in d["people"]))

    def _assert_unread(self, path):
        r, d = self.call(path)
        self.assertEqual(r.status_code, 200, path)
        self.assertNotIn("totals_paid_here", d, path)
        for p in d["people"]:
            self.assertNotIn("paid_elsewhere", p, path)
        self.assertEqual(d["flags"][-1]["kind"], "paid_elsewhere_unread", path)
        self.assertEqual(d["flags"][-1]["text"], "Couldn't read the paid-elsewhere list.")
        self.assertEqual(d["totals"]["gross"], 704.00, path)

    def test_a_failing_list_still_returns_the_pay_run(self):
        failures = [
            FakeResp(500, {"error": "The paid-elsewhere read failed", "query": "entries"}),
            FakeResp(403, {"error": "Not enabled for this account"}),
            FakeResp(404, b"<html>Not Found</html>"),        # not deployed yet
            FakeResp(200, b"<!DOCTYPE html><html>login</html>"),
            FakeResp(200, {"entries": "oops"}),
            RuntimeError("connection reset"),
        ]
        for f in failures:
            self.answers["get-paid-elsewhere.php"] = f
            self._assert_unread(self.PATHS[0])
            self.answers["get-pay-run.php"] = FakeResp(200, NEXT_BODY)
            self._assert_unread(self.PATHS[1])
            self.answers["get-pay-run.php"] = FakeResp(200, RUN_BODY)

    def test_a_failing_pay_run_does_not_ask_for_the_list(self):
        self.answers["get-pay-run.php"] = FakeResp(404, {"error": "No pay run with that number"})
        r, d = self.call(self.PATHS[0])
        self.assertEqual(r.status_code, 404)
        self.assertEqual([c for c in self.calls if "paid-elsewhere" in c[1]], [])

    def test_the_wages_and_print_routes_never_ask_for_the_list(self):
        """D2: the wages file is unchanged and byte-identical to SmartStaff's."""
        self.answers["workslips.php"] = FakeResp(200, b"Pay category external ID,Date\r\n")
        self.call("/api/accounting/payruns/%d/wages" % WE)
        self.call("/api/accounting/payruns/%d/print" % WE)
        self.assertEqual([c for c in self.calls if "paid-elsewhere" in c[1]], [])


# ── 3. the list's own routes ───────────────────────────────────────────────

LIST_URL = "/api/accounting/paid-elsewhere"


class ListRouteGates(Base):

    def test_both_routes_need_payroll(self):
        for method, body in (("GET", None), ("POST", {"action": "remove", "id": 5})):
            self.calls = []
            r, d = self.call(LIST_URL, method=method, body=body,
                             user_id=OTHER, access=INVOICING_ONLY)
            self.assertEqual(r.status_code, 403, method)
            self.assertEqual(d["error"], "Not enabled for this account")
            self.assertEqual(self.calls, [], method)
        self.assertEqual(self.audits, [])

    def test_a_payroll_grant_is_enough_not_only_owners(self):
        """D6, Mike 10 Dec: anyone with Payroll can change the list."""
        r, _ = self.call(LIST_URL, user_id=OTHER, access=PAYROLL_GRANT)
        self.assertEqual(r.status_code, 200)
        r, _ = self.call(LIST_URL, method="POST", user_id=OTHER, access=PAYROLL_GRANT,
                         body={"action": "add", "user_id": ABEL, "paid_by": "Pro Stage"})
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(self.audits), 1)

    def test_a_non_admin_is_refused(self):
        r, _ = self.call(LIST_URL, cohort="operations")
        self.assertEqual(r.status_code, 403)
        self.assertEqual(self.calls, [])

    def test_a_lookup_failure_is_503(self):
        r, _ = self.call(LIST_URL, access=None)
        self.assertEqual(r.status_code, 503)
        self.assertEqual(self.calls, [])

    def test_every_response_is_no_store(self):
        r, _ = self.call(LIST_URL)
        self.assertEqual(r.headers.get("Cache-Control"), "no-store")
        r, _ = self.call(LIST_URL, method="POST",
                         body={"action": "add", "user_id": ABEL, "paid_by": "Pro Stage"})
        self.assertEqual(r.headers.get("Cache-Control"), "no-store")
        r, _ = self.call(LIST_URL, method="POST", body={"action": "nope"})
        self.assertEqual(r.headers.get("Cache-Control"), "no-store")


class ListRead(Base):

    def test_the_list_passes_through(self):
        r, d = self.call(LIST_URL)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(d["entries"][0]["paid_by"], "Pro Stage")
        self.assertEqual(self.calls[0][2], {})

    def test_all_1_is_forwarded(self):
        self.call(LIST_URL + "?all=1")
        self.assertEqual(self.calls[0][2], {"all": "1"})

    def test_a_wrong_shape_is_a_502_not_an_empty_list(self):
        self.answers["get-paid-elsewhere.php"] = FakeResp(200, {"entries": "oops"})
        r, d = self.call(LIST_URL)
        self.assertEqual(r.status_code, 502)
        self.assertIn("unexpected shape", d["error"])


class ListWrite(Base):

    def post(self, body, **kw):
        return self.call(LIST_URL, method="POST", body=body, **kw)

    def test_add_forwards_the_cleaned_body_and_audits_once(self):
        r, d = self.post({"action": "add", "user_id": str(ABEL),
                          "paid_by": "  Pro Stage ", "note": "  crew boss "})
        self.assertEqual(r.status_code, 200)
        method, url, _p, sent = self.calls[0]
        self.assertEqual(method, "POST")
        self.assertIn("/ajax/crew/set-paid-elsewhere.php", url)
        self.assertEqual(sent, {"action": "add", "user_id": ABEL,
                                "paid_by": "Pro Stage", "note": "crew boss"})
        self.assertEqual(self.audits, [(
            "accounting.paid_elsewhere.add", "user", ABEL,
            {"user_id": ABEL, "paid_by": "Pro Stage", "entry_id": 5})])

    def test_remove_audits_the_person_who_was_on_the_list(self):
        self.answers["set-paid-elsewhere.php"] = FakeResp(200, {"ok": True, "entry": REMOVED})
        r, _ = self.post({"action": "remove", "id": 5})
        self.assertEqual(r.status_code, 200)
        self.assertEqual(self.calls[0][3], {"action": "remove", "id": 5})
        self.assertEqual(self.audits, [(
            "accounting.paid_elsewhere.remove", "user", ABEL,
            {"user_id": ABEL, "paid_by": "Pro Stage", "entry_id": 5})])

    def test_a_remove_that_smartstaff_did_not_confirm_is_a_502_and_no_audit(self):
        # The entry came back still active.
        r, d = self.post({"action": "remove", "id": 5})
        self.assertEqual(r.status_code, 502)
        self.assertEqual(self.audits, [])

    def test_the_php_refusal_passes_through_with_no_audit(self):
        self.answers["set-paid-elsewhere.php"] = FakeResp(
            400, {"error": "That person is already on the paid-elsewhere list"})
        r, d = self.post({"action": "add", "user_id": ABEL, "paid_by": "Pro Stage"})
        self.assertEqual(r.status_code, 400)
        self.assertEqual(d["error"], "That person is already on the paid-elsewhere list")
        self.assertEqual(self.audits, [])

    def test_shapes_are_checked_before_smartstaff_is_asked(self):
        bad = [
            None,
            {"action": "nope"},
            {"action": "add", "paid_by": "Pro Stage"},
            {"action": "add", "user_id": 0, "paid_by": "Pro Stage"},
            {"action": "add", "user_id": "x", "paid_by": "Pro Stage"},
            {"action": "add", "user_id": ABEL},
            {"action": "add", "user_id": ABEL, "paid_by": "   "},
            {"action": "add", "user_id": ABEL, "paid_by": 7},
            {"action": "add", "user_id": ABEL, "paid_by": "x" * 41},
            {"action": "add", "user_id": ABEL, "paid_by": "Pro Stage", "note": "n" * 201},
            {"action": "add", "user_id": ABEL, "paid_by": "Pro Stage", "note": 5},
            {"action": "remove"},
            {"action": "remove", "id": -1},
        ]
        for body in bad:
            self.calls = []
            r, _ = self.post(body)
            self.assertEqual(r.status_code, 400, body)
            self.assertEqual(self.calls, [], body)
        self.assertEqual(self.audits, [])

    def test_the_actor_is_never_taken_from_the_body(self):
        self.post({"action": "add", "user_id": ABEL, "paid_by": "Pro Stage",
                   "added_by": 1, "actor_user_id": 1})
        sent = self.calls[0][3]
        self.assertNotIn("added_by", sent)
        self.assertNotIn("actor_user_id", sent)


if __name__ == "__main__":
    unittest.main()
