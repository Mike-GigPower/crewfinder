"""Phone lookup (5.141.0): the matching key, the merge of SmartStaff and the
applicant feed, partial failure, and the admin + operations gate.

DESIGN-phone-lookup-v0_1.md, BRIEF-phone-lookup.md + addendum 1. No network:
lookup-phone.php and the recruitment feed are both stubbed."""

import json
import unittest

import app as A


class NormalisePhone(unittest.TestCase):
    def test_every_stored_format_of_one_mobile_has_one_key(self):
        for s in ("0412 574 104", "0412574104", "+61 412 574 104", "61412574104",
                  "412574104", "(04) 1257-4104"):
            with self.subTest(s=s):
                self.assertEqual(A.normalise_phone(s), "412574104")

    def test_landlines_with_and_without_area_code(self):
        self.assertEqual(A.normalise_phone("03 9376 9500"), "393769500")
        self.assertEqual(A.normalise_phone("+61 3 9376 9500"), "393769500")
        # §E: exactly 8 digits saved = a Melbourne landline
        self.assertEqual(A.normalise_phone("9376 9500"), "393769500")

    def test_short_or_empty_has_no_key(self):
        for s in ("", None, "9376 950", "13 13 13", "fred@hotmail.com"):
            with self.subTest(s=s):
                self.assertEqual(A.normalise_phone(s), "")


class _Resp:
    def __init__(self, body, status=200, headers=None):
        self.text = json.dumps(body)
        self.status_code = status
        self.headers = headers or {}
        self._body = body

    def json(self):
        return self._body


SS_MATCHES = [
    {"kind": "staff", "id": 12, "firstname": "Office", "lastname": "Zed", "name": "Zed, Office",
     "field": "phone", "active": True},
    {"kind": "contact", "id": 8051, "firstname": "Monty", "lastname": "Brown", "name": "Brown, Monty",
     "field": "mobile", "active": True, "customers": [{"id": 1618, "name": "Gig Power"}]},
    {"kind": "crew", "id": 5177, "firstname": "Monty", "lastname": "Brown", "name": "Brown, Monty",
     "ein": 3315, "field": "mobile", "active": True},
    {"kind": "crew", "id": 6000, "firstname": "Old", "lastname": "Able", "name": "Able, Old",
     "ein": 1, "field": "mobile", "active": False},
    {"kind": "crew", "id": 5227, "firstname": "Casper", "lastname": "Ghost", "name": "Ghost, Casper",
     "ein": 91009, "field": "mobile", "active": True},
    {"kind": "customer", "id": 5227, "name": "Customer 5227", "field": "phone", "active": True},
]

FEED = [
    {"id": "a1", "name": "Ann Applicant", "status": "applied", "phone": "0412 574 104"},
    {"id": "a2", "name": "Monty Brown", "status": "active_crew", "phone": "+61412574104"},
    {"id": "a3", "name": "Test Person", "status": "applied", "phone": "0412574104", "is_test": True},
    {"id": "a4", "name": "Other Number", "status": "applied", "phone": "0499 999 999"},
]


class _SmartStaff:
    def __init__(self, test):
        self.t = test

    def get(self, url, params=None, **kw):
        self.t.ss_calls.append((url, params))
        if self.t.ss_fail:
            return _Resp({"error": "query failed: boom"}, 500)
        return _Resp({"n": params["n"], "matches": SS_MATCHES})


class Lookup(unittest.TestCase):
    def setUp(self):
        self.ss_calls, self.ss_fail, self.feed_fail = [], False, False
        self.feed_headers = {}
        self._saved = {n: getattr(A, n) for n in ("get_ss_session", "GOAT_RECRUITMENT_KEY")}
        self._saved_get = A.http.get
        A.GOAT_RECRUITMENT_KEY = "test-key"
        self.ss = _SmartStaff(self)
        A.get_ss_session = lambda: self.ss

        def feed(url, *a, **kw):
            if self.feed_fail:
                raise RuntimeError("supabase down")
            return _Resp(FEED, headers=self.feed_headers)
        A.http.get = feed
        self.client = A.app.test_client()
        with self.client.session_transaction() as s:
            s["sid"] = "phone-sid"

    def tearDown(self):
        for n, v in self._saved.items():
            setattr(A, n, v)
        A.http.get = self._saved_get
        A._ss_identity.pop("phone-sid", None)

    def as_cohort(self, cohort):
        A._ss_identity["phone-sid"] = {"cohort": cohort, "user_id": "555"}

    def test_merge_order_casper_and_test_rows(self):
        out, err = A.phone_lookup(self.ss, "0412 574 104")
        self.assertIsNone(err)
        self.assertEqual(out["n"], "412574104")
        self.assertEqual(self.ss_calls[0][1], {"n": "412574104"})
        got = [(m["kind"], m["id"]) for m in out["matches"]]
        self.assertEqual(got, [
            ("crew", 5177), ("crew", 6000),            # crew; active before inactive
            ("contact", 8051),                          # Monty's two records stay two
            ("customer", 5227),                         # customer 5227 is not Casper
            ("applicant", "a1"), ("applicant", "a2"),
            ("staff", 12),
        ])
        conv = {m["id"]: m["converted"] for m in out["matches"] if m["kind"] == "applicant"}
        self.assertEqual(conv, {"a1": False, "a2": True})
        self.assertEqual(out["partial"], [])

    def test_fewer_than_nine_digits_is_refused_before_any_request(self):
        out, err = A.phone_lookup(self.ss, "9376 9500")
        self.assertIsNone(out)
        self.assertEqual(err[1], 400)
        self.assertEqual(self.ss_calls, [])

    def test_one_source_failing_is_partial_not_empty(self):
        self.feed_fail = True
        out, _ = A.phone_lookup(self.ss, "0412574104")
        self.assertEqual(out["partial"], ["applicants"])
        self.assertTrue(any(m["kind"] == "crew" for m in out["matches"]))
        self.feed_fail, self.ss_fail = False, True
        out, _ = A.phone_lookup(self.ss, "0412574104")
        self.assertEqual(out["partial"], ["smartstaff"])
        self.assertEqual({m["kind"] for m in out["matches"]}, {"applicant"})

    def test_truncated_feed_is_partial(self):
        self.feed_headers = {"X-Total-Count": "2500"}
        out, _ = A.phone_lookup(self.ss, "0412574104")
        self.assertEqual(out["partial"], ["applicants"])

    def test_both_failing_is_an_error(self):
        self.feed_fail = self.ss_fail = True
        out, err = A.phone_lookup(self.ss, "0412574104")
        self.assertIsNone(out)
        self.assertEqual(err[1], 502)

    def test_route_gate(self):
        for cohort in ("leadership", "crew"):
            self.as_cohort(cohort)
            r = self.client.get("/api/lookup-phone?n=0412574104")
            self.assertEqual(r.status_code, 403, cohort)
        self.assertEqual(self.ss_calls, [])
        for cohort in ("admin", "operations"):
            self.as_cohort(cohort)
            r = self.client.get("/api/lookup-phone?n=0412574104")
            self.assertEqual(r.status_code, 200, cohort)
        r = self.client.get("/api/lookup-phone?n=12345678")
        self.assertEqual(r.status_code, 400)

    def test_goat_tool_offered_and_refused_by_cohort(self):
        names = lambda c: {t["name"] for t in A.goat_tools_for(c)}
        self.assertIn("lookup_phone", names("admin"))
        self.assertIn("lookup_phone", names("operations"))
        self.assertNotIn("lookup_phone", names("leadership"))
        self.assertNotIn("lookup_phone", names("crew"))
        res = A.execute_goat_tool("lookup_phone", {"number": "0412574104"}, self.ss, "leadership")
        self.assertIn("above your access level", res)
        res = json.loads(A.execute_goat_tool("lookup_phone", {"number": "0412574104"}, self.ss, "operations"))
        self.assertTrue(res["found"])
        self.assertEqual(res["phone_matches"]["n"], "412574104")

    def test_goat_instructions_mention_phone_only_where_offered(self):
        # Smoke test 15 Dec 2026: leadership's GOAT called lookup_phone because
        # its instructions described it. The paragraph goes exactly where the tool does.
        for c in ("admin", "operations", "leadership", "crew", None):
            offered = "lookup_phone" in {t["name"] for t in A.goat_tools_for(c)}
            self.assertEqual("lookup_phone" in A.goat_system(c), offered, c)
        self.assertNotIn("lookup_phone", A.GOAT_SYSTEM)


if __name__ == "__main__":
    unittest.main()
