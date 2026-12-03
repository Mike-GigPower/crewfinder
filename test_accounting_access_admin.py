#!/usr/bin/env python3
"""Accounting › Access: the three owner-only routes, and the lookup behind them.

BRIEF-accounting-slice-c0.md §7, in the style of test_accounting_access.py.

THREE THINGS ARE CHECKED HERE, and they are not the same thing.

1. THE OWNER GATE. Only an owner may read the roster or change it (C0-6: a
   delegate cannot delegate). Every refusal asserts the stronger thing -- not
   merely that the answer was 403, but that SmartStaff was never asked.

2. THE LOOKUP ITSELF, unmocked. The other accounting test files mock
   accounting_access() so they can test route guards in isolation; this file
   exercises the real one, because the 60-second cache IS the design's "a
   removal takes effect within a minute" and a cache that never expired, or
   one that cached a failure, would both look fine from a route test.

3. WHAT A FAILURE DOES. None means "I could not find out" and never "you have
   nothing": a lookup failure is a 503 on the routes and all-false on whoami,
   and it is NEVER cached, so the next request is free to ask again.

Run:  python3 test_accounting_access_admin.py
"""
import json
import unittest
from unittest import mock

import app as A

OWNER    = 10261          # Mike's prod admin login
DELEGATE = 2973           # the shared admin login on test
GRANT_ID = 41

# What the Access routes ask for and what SmartStaff answers.
ACCESS_ALL = {
    "user_id": OWNER, "owner": True, "areas": ["invoicing", "payroll"],
    "today": "2026-12-03",
    # Objects, not bare ids: an owner makes grants and never holds one, so
    # there is no grant row to read a name off (the "#10261" bug).
    "owners": [{"id": OWNER, "firstname": "Mike", "lastname": "Lack"}],
    "admins": [{"id": 10259, "firstname": "Rich", "lastname": "Cosgriff",
                "username": "rich"}],
    "grants": [{
        "id": GRANT_ID, "user_id": 10259, "area": "payroll",
        "granted_by": OWNER, "granted_at": "2026-12-03 09:12:00",
        "expires_on": "2026-12-12", "revoked_by": None, "revoked_at": None,
        "note": "Joe away 8-12 Dec", "state": "active",
        "user_firstname": "Rich", "user_lastname": "Cosgriff",
        "granted_by_firstname": "Mike", "granted_by_lastname": "Lack",
        "revoked_by_firstname": None, "revoked_by_lastname": None,
    }],
}

GRANT_OK = {"ok": True, "replaced_id": None,
            "grant": dict(ACCESS_ALL["grants"][0])}

REVOKE_OK = {"ok": True, "grant": dict(ACCESS_ALL["grants"][0],
                                       revoked_by=OWNER,
                                       revoked_at="2026-12-03 10:00:00",
                                       state="removed")}

# The plain (uncached) lookup THE GOAT makes for whoami and every route guard.
SELF_OWNER    = {"user_id": OWNER,    "owner": True,
                 "areas": ["invoicing", "payroll"]}
SELF_DELEGATE = {"user_id": DELEGATE, "owner": False, "areas": ["payroll"]}
SELF_NOBODY   = {"user_id": DELEGATE, "owner": False, "areas": []}


class FakeResp:
    def __init__(self, code, text="", content=b""):
        self.status_code = code
        self.text = text
        self.content = content


class FakeSS:
    """Answers per PHP filename, and records every request."""
    def __init__(self, t):
        self.t = t

    def _record(self, url, params, body):
        self.t.calls.append((url.rsplit("/", 1)[-1], dict(params or {}), body))
        return self.t.answers.get(url.rsplit("/", 1)[-1],
                                  FakeResp(404, "not stubbed"))

    def get(self, url, params=None, timeout=None):
        return self._record(url, params, None)

    def post(self, url, json=None, timeout=None):
        return self._record(url, None, json)


class Base(unittest.TestCase):
    """A client whose accounting_access() is MOCKED, for the route guards."""

    def setUp(self):
        self.calls = []
        self.audits = []
        self.answers = {
            "get-accounting-access.php": FakeResp(200, json.dumps(ACCESS_ALL)),
            "set-accounting-access.php": FakeResp(200, json.dumps(GRANT_OK)),
        }
        self.ss = FakeSS(self)

    def call(self, path, method="GET", body=None, cohort="admin",
             user_id=OWNER, access=None, logged_in=True):
        ss = self.ss if logged_in else None
        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            with mock.patch.multiple(A, get_ss_session=lambda: ss,
                                     accounting_access=lambda: access):
                with mock.patch.object(
                        A, "_write_audit",
                        side_effect=lambda *a, **k: self.audits.append(a)):
                    with mock.patch.dict(A._ss_identity,
                                         {"t": {"cohort": cohort,
                                                "usergroupID": 1,
                                                "user_id": user_id}}):
                        r = c.open(path, method=method,
                                   json=body if body is not None else None)
        try:
            return r, r.get_json()
        except Exception:
            return r, None

    def as_owner(self, path, method="GET", body=None, **kw):
        return self.call(path, method, body,
                         access={"owner": True, "areas": ["invoicing", "payroll"]},
                         **kw)


ROUTES = (
    ("/api/accounting/access",              "GET"),
    ("/api/accounting/access/grants",       "POST"),
    ("/api/accounting/access/grants/%d" % GRANT_ID, "DELETE"),
)


class OwnerGate(Base):

    def test_every_access_route_is_admin_only(self):
        """Not READ_ALL_COHORTS and not admin+operations. It is who gets to
        see the money."""
        for view in ("api_accounting_access", "api_accounting_access_grant",
                     "api_accounting_access_revoke"):
            v = A.app.view_functions[view]
            found = None
            for cell in (v.__closure__ or ()):
                val = cell.cell_contents
                if isinstance(val, tuple) and val and all(isinstance(x, str) for x in val):
                    found = set(val)
            self.assertEqual(found, {"admin"}, view)

    def test_a_non_admin_cohort_is_refused_and_smartstaff_is_never_asked(self):
        for cohort in ("operations", "leadership", "crew"):
            for path, method in ROUTES:
                self.calls = []
                r, _ = self.call(path, method, {"user_id": 10259, "area": "payroll"},
                                 cohort=cohort,
                                 access={"owner": False, "areas": []})
                self.assertEqual(r.status_code, 403, (cohort, path))
                self.assertEqual(self.calls, [], (cohort, path))

    def test_a_delegate_is_refused_on_all_three(self):
        """THE CHECK C0-6 TURNS ON. Somebody who was GIVEN Payroll must not be
        able to give it to anybody else, or even read who has it."""
        for path, method in ROUTES:
            self.calls = []
            r, body = self.call(path, method, {"user_id": 10259, "area": "payroll"},
                                user_id=DELEGATE,
                                access={"owner": False, "areas": ["payroll"]})
            self.assertEqual(r.status_code, 403, path)
            self.assertEqual(body.get("error"), "Only an owner can change access", path)
            self.assertEqual(self.calls, [], path)

    def test_a_lookup_failure_is_503_on_all_three_and_asks_nothing(self):
        for path, method in ROUTES:
            self.calls = []
            r, body = self.call(path, method, {"user_id": 10259, "area": "payroll"},
                                access=None)
            self.assertEqual(r.status_code, 503, path)
            self.assertIn("Couldn't check Accounting access", body.get("error", ""), path)
            self.assertEqual(self.calls, [], path)

    def test_no_session_is_401_not_403(self):
        for path, method in ROUTES:
            self.calls = []
            r, _ = self.call(path, method, {"user_id": 10259, "area": "payroll"},
                             logged_in=False,
                             access={"owner": True, "areas": ["invoicing", "payroll"]})
            self.assertEqual(r.status_code, 401, path)
            self.assertEqual(self.calls, [], path)

    def test_an_owner_reads_the_roster_and_nothing_is_cached(self):
        r, body = self.as_owner("/api/accounting/access")
        self.assertEqual(r.status_code, 200)
        self.assertEqual(r.headers.get("Cache-Control"), "no-store")
        self.assertEqual(body["grants"][0]["id"], GRANT_ID)
        # ?all=1 is what makes it the roster rather than just "my own areas".
        self.assertEqual(self.calls[0][0], "get-accounting-access.php")
        self.assertEqual(self.calls[0][1], {"all": "1"})

    def test_the_owners_come_back_with_their_names(self):
        """Flask proxies them as they are. The page draws an owner as a fixed
        row in both blocks, and before this it had no name to draw."""
        r, body = self.as_owner("/api/accounting/access")
        self.assertEqual(r.status_code, 200)
        self.assertEqual(body["owners"],
                         [{"id": OWNER, "firstname": "Mike", "lastname": "Lack"}])

    def test_the_session_users_own_owner_and_areas_are_unchanged(self):
        """`owners` is the list; `owner` and `areas` are still about THE
        SESSION USER, and nothing about this fix touches them."""
        r, body = self.as_owner("/api/accounting/access")
        self.assertIs(body["owner"], True)
        self.assertEqual(body["areas"], ["invoicing", "payroll"])
        self.assertEqual(body["user_id"], OWNER)

    def test_the_names_are_passed_through_still_encoded(self):
        """Flask decodes NOTHING (§5.3). The page runs decodeEntities() then
        escapeHtml(); decoding here too would decode twice and hand the page
        markup it would then trust."""
        raw = dict(ACCESS_ALL)
        raw["grants"] = [dict(ACCESS_ALL["grants"][0], user_lastname="O&#39;Brien")]
        self.answers["get-accounting-access.php"] = FakeResp(200, json.dumps(raw))
        r, body = self.as_owner("/api/accounting/access")
        self.assertEqual(body["grants"][0]["user_lastname"], "O&#39;Brien")


class GrantValidation(Base):
    """Shape checks Flask makes BEFORE spending a SmartStaff round trip. The
    rules about who may be granted what are the PHP's, and its messages are
    passed straight through -- these are only the ones Flask can answer."""

    def grant(self, body):
        return self.as_owner("/api/accounting/access/grants", "POST", body)

    def test_a_body_that_is_not_json_is_400(self):
        r, body = self.as_owner("/api/accounting/access/grants", "POST", None)
        self.assertEqual(r.status_code, 400)
        self.assertEqual(self.calls, [])

    def test_an_unknown_area_is_400_and_asks_nothing(self):
        for area in ("margin", "", None, "INVOICING", "payroll ", 7):
            self.calls = []
            r, body = self.grant({"user_id": 10259, "area": area})
            self.assertEqual(r.status_code, 400, area)
            self.assertEqual(body.get("error"), "That is not an Accounting area", area)
            self.assertEqual(self.calls, [], area)

    def test_a_missing_or_nonsense_user_id_is_400(self):
        for uid in (None, 0, -3, "", "rich", [10259]):
            self.calls = []
            r, body = self.grant({"user_id": uid, "area": "payroll"})
            self.assertEqual(r.status_code, 400, uid)
            self.assertEqual(body.get("error"), "No account was named", uid)
            self.assertEqual(self.calls, [], uid)

    def test_a_malformed_end_date_is_400(self):
        for exp in ("12 Dec 2026", "2026-12", "26-12-12", "2026/12/12", 20261212):
            self.calls = []
            r, body = self.grant({"user_id": 10259, "area": "payroll",
                                  "expires_on": exp})
            self.assertEqual(r.status_code, 400, exp)
            self.assertEqual(body.get("error"), "The end date has to be YYYY-MM-DD", exp)
            self.assertEqual(self.calls, [], exp)

    def test_a_blank_or_absent_end_date_means_no_end_date(self):
        """Q3: a grant with no end date is allowed. Both spellings reach the
        PHP as a real null, never as the string "" -- which would fail its own
        date check and refuse a grant Mike had asked for."""
        for body in ({"user_id": 10259, "area": "payroll"},
                     {"user_id": 10259, "area": "payroll", "expires_on": ""},
                     {"user_id": 10259, "area": "payroll", "expires_on": None}):
            self.calls = []
            r, _ = self.grant(body)
            self.assertEqual(r.status_code, 200, body)
            self.assertIsNone(self.calls[0][2]["expires_on"], body)

    def test_a_note_over_200_characters_is_400(self):
        r, body = self.grant({"user_id": 10259, "area": "payroll",
                              "note": "x" * 201})
        self.assertEqual(r.status_code, 400)
        self.assertEqual(body.get("error"), "The note is longer than 200 characters")
        self.assertEqual(self.calls, [])

    def test_a_note_of_exactly_200_characters_is_accepted(self):
        """The column is VARCHAR(200), so 200 fits. An off-by-one here would
        refuse a note the database would have taken."""
        r, _ = self.grant({"user_id": 10259, "area": "payroll", "note": "x" * 200})
        self.assertEqual(r.status_code, 200)

    def test_the_php_s_own_refusal_is_passed_through_with_its_words(self):
        """The PHP decides who may be granted what, and its messages are
        written for a person to read. Flask must not reword them."""
        self.answers["set-accounting-access.php"] = FakeResp(
            400, '{"error":"That person is an owner and already has every area"}')
        r, body = self.grant({"user_id": OWNER, "area": "payroll"})
        self.assertEqual(r.status_code, 400)
        self.assertEqual(body["error"],
                         "That person is an owner and already has every area")


class AuditAndCacheDrop(Base):

    def test_a_grant_writes_one_audit_row_after_the_read_back(self):
        r, _ = self.as_owner("/api/accounting/access/grants", "POST",
                             {"user_id": 10259, "area": "payroll",
                              "expires_on": "2026-12-12", "note": "cover"})
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(self.audits), 1)
        action, subject_type, subject_id, detail = self.audits[0]
        self.assertEqual(action, "accounting.access.grant")
        self.assertEqual(subject_type, "user")
        self.assertEqual(subject_id, 10259)
        self.assertEqual(detail["area"], "payroll")
        self.assertEqual(detail["expires_on"], "2026-12-12")
        self.assertEqual(detail["grant_id"], GRANT_ID)

    def test_a_revoke_credits_the_person_who_lost_it_not_the_owner(self):
        """The subject is whoever the access was taken FROM. The actor is
        resolved from the session by _write_audit itself."""
        self.answers["set-accounting-access.php"] = FakeResp(200, json.dumps(REVOKE_OK))
        r, _ = self.as_owner("/api/accounting/access/grants/%d" % GRANT_ID, "DELETE")
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(self.audits), 1)
        action, _st, subject_id, detail = self.audits[0]
        self.assertEqual(action, "accounting.access.revoke")
        self.assertEqual(subject_id, 10259)
        self.assertEqual(detail["grant_id"], GRANT_ID)

    def test_a_php_error_writes_no_audit_row_at_all(self):
        """An audit row for a change that did not happen is worse than none."""
        for answer in (FakeResp(400, '{"error":"That is not a real date"}'),
                       FakeResp(500, '{"error":"The accounting access write failed"}'),
                       FakeResp(409, '{"error":"That access has already ended"}')):
            self.audits = []
            self.answers["set-accounting-access.php"] = answer
            self.as_owner("/api/accounting/access/grants", "POST",
                          {"user_id": 10259, "area": "payroll"})
            self.assertEqual(self.audits, [], answer.text)

    def test_a_grant_the_php_did_not_confirm_is_a_502_and_is_not_audited(self):
        """Success is the read-back, never a 200. A body with no grant in it
        means the PHP never confirmed the row."""
        self.answers["set-accounting-access.php"] = FakeResp(200, '{"ok":true}')
        r, body = self.as_owner("/api/accounting/access/grants", "POST",
                                {"user_id": 10259, "area": "payroll"})
        self.assertEqual(r.status_code, 502)
        self.assertEqual(self.audits, [])

    def test_a_revoke_whose_row_is_still_live_is_a_502(self):
        """The read-back has to show revoked_at set. Anything else means the
        removal did not happen, whatever the status code said."""
        self.answers["set-accounting-access.php"] = FakeResp(
            200, json.dumps({"ok": True, "grant": dict(ACCESS_ALL["grants"][0])}))
        r, _ = self.as_owner("/api/accounting/access/grants/%d" % GRANT_ID, "DELETE")
        self.assertEqual(r.status_code, 502)
        self.assertEqual(self.audits, [])


# ─────────────────────────────────────────────────────────────────────────────
# THE REAL LOOKUP. Nothing below mocks accounting_access().
# ─────────────────────────────────────────────────────────────────────────────

class LookupAndCache(unittest.TestCase):

    def setUp(self):
        self.calls = []
        self.answers = {"get-accounting-access.php": FakeResp(200, json.dumps(SELF_OWNER))}
        self.ss = FakeSS(self)
        A._accounting_access_forget()
        self.addCleanup(A._accounting_access_forget)

    def ask(self, cohort="admin", user_id=OWNER, sid="t"):
        """accounting_access() inside a request context, as a route sees it."""
        with A.app.test_request_context("/"):
            from flask import session as fsession
            fsession["sid"] = sid
            with mock.patch.multiple(A, get_ss_session=lambda: self.ss):
                with mock.patch.dict(A._ss_identity,
                                     {sid: {"cohort": cohort, "usergroupID": 1,
                                            "user_id": user_id}}):
                    return A.accounting_access()

    def test_an_owner_gets_both_areas(self):
        self.assertEqual(self.ask(), {"owner": True,
                                      "areas": ["invoicing", "payroll"]})

    def test_a_delegate_gets_only_what_was_granted(self):
        self.answers["get-accounting-access.php"] = FakeResp(200, json.dumps(SELF_DELEGATE))
        self.assertEqual(self.ask(user_id=DELEGATE),
                         {"owner": False, "areas": ["payroll"]})

    def test_the_second_call_inside_the_minute_asks_nothing(self):
        """The cache IS the design's "a removal takes effect within a minute".
        Without it every route guard would be a SmartStaff round trip."""
        self.ask()
        self.assertEqual(len(self.calls), 1)
        self.ask()
        self.assertEqual(len(self.calls), 1)

    def test_the_cache_is_per_session_not_global(self):
        """Two people signed in to one Flask process must not share an answer."""
        self.ask(sid="mike")
        self.answers["get-accounting-access.php"] = FakeResp(200, json.dumps(SELF_DELEGATE))
        got = self.ask(sid="rich", user_id=DELEGATE)
        self.assertEqual(got["areas"], ["payroll"])
        self.assertEqual(len(self.calls), 2)

    def test_the_entry_expires(self):
        self.ask()
        self.assertEqual(len(self.calls), 1)
        # Move the deadline into the past rather than sleeping 60 s.
        for sid, (_deadline, val) in list(A._accounting_access_cache.items()):
            A._accounting_access_cache[sid] = (0.0, val)
        self.ask()
        self.assertEqual(len(self.calls), 2)

    def test_a_non_admin_is_answered_locally_with_no_smartstaff_call(self):
        """The PHP refuses a non-admin too, so asking would be a round trip to
        be told what the session already knows."""
        got = self.ask(cohort="crew")
        self.assertEqual(got, {"owner": False, "areas": []})
        self.assertEqual(self.calls, [])

    def test_a_failure_is_none_and_is_never_cached(self):
        """A cached failure would turn one bad moment into a minute of 503s."""
        self.answers["get-accounting-access.php"] = FakeResp(500, '{"error":"nope"}')
        self.assertIsNone(self.ask())
        self.assertEqual(A._accounting_access_cache, {})
        # And the next request really does ask again.
        self.answers["get-accounting-access.php"] = FakeResp(200, json.dumps(SELF_OWNER))
        self.assertEqual(self.ask()["areas"], ["invoicing", "payroll"])

    def test_a_login_page_with_an_http_200_is_not_an_empty_area_list(self):
        """SmartStaff answers a lapsed session with HTML AND a 200. Empty areas
        would read as "you have nothing", which would be a lie."""
        self.answers["get-accounting-access.php"] = FakeResp(
            200, "<html><body>Please log in</body></html>")
        self.assertIsNone(self.ask())

    def test_an_area_the_php_did_not_name_is_dropped(self):
        """ACCOUNTING_AREAS is the only list of areas Flask honours, so a
        stray value in the table cannot reach a route guard."""
        self.answers["get-accounting-access.php"] = FakeResp(200, json.dumps(
            {"owner": False, "areas": ["payroll", "margin", "everything"]}))
        self.assertEqual(self.ask()["areas"], ["payroll"])

    def test_areas_that_are_not_a_list_are_a_failure_not_an_empty_list(self):
        for areas in ("payroll", 7, {"payroll": True}, None):
            A._accounting_access_forget()
            self.answers["get-accounting-access.php"] = FakeResp(
                200, json.dumps({"owner": False, "areas": areas}))
            self.assertIsNone(self.ask(), areas)

    def test_forgetting_everybody_clears_every_session(self):
        """What a grant or a revoke does: the person whose access changed is a
        DIFFERENT session, and theirs is the one that has to stop working."""
        self.ask(sid="mike")
        self.ask(sid="rich")
        self.assertEqual(len(A._accounting_access_cache), 2)
        A._accounting_access_forget()
        self.assertEqual(A._accounting_access_cache, {})


class WriteRoutesDropTheCache(Base):
    """The routes really call _accounting_access_forget(), not just the docs."""

    def run_with_cache_watch(self, path, method, body=None):
        A._accounting_access_cache["someone-else"] = (9e9, SELF_DELEGATE)
        self.as_owner(path, method, body)
        return "someone-else" in A._accounting_access_cache

    def test_a_grant_drops_the_whole_cache(self):
        self.assertFalse(self.run_with_cache_watch(
            "/api/accounting/access/grants", "POST",
            {"user_id": 10259, "area": "payroll"}))

    def test_a_revoke_drops_the_whole_cache(self):
        self.answers["set-accounting-access.php"] = FakeResp(200, json.dumps(REVOKE_OK))
        self.assertFalse(self.run_with_cache_watch(
            "/api/accounting/access/grants/%d" % GRANT_ID, "DELETE"))

    def test_a_refused_grant_leaves_the_cache_alone(self):
        """Nothing changed, so nobody's access needs re-reading."""
        self.answers["set-accounting-access.php"] = FakeResp(
            400, '{"error":"That end date has already passed"}')
        self.assertTrue(self.run_with_cache_watch(
            "/api/accounting/access/grants", "POST",
            {"user_id": 10259, "area": "payroll", "expires_on": "2020-01-01"}))

    def test_logging_out_clears_that_session(self):
        A._accounting_access_cache["t"] = (9e9, SELF_OWNER)
        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            c.get("/logout")
        self.assertNotIn("t", A._accounting_access_cache)


class WhoamiFields(unittest.TestCase):
    """What the page is told, and therefore which sub-tabs it draws."""

    def who(self, access):
        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            with mock.patch.multiple(A, get_ss_session=lambda: object(),
                                     accounting_access=lambda: access,
                                     current_margin_user_id=lambda: None,
                                     current_pref_key=lambda: "k"):
                with mock.patch.dict(A._ss_identity,
                                     {"t": {"cohort": "admin", "usergroupID": 1,
                                            "user_id": OWNER, "name": "Mike"}}):
                    return c.get("/api/whoami").get_json()

    def test_an_owner_gets_both_areas_and_the_owner_flag(self):
        d = self.who({"owner": True, "areas": ["invoicing", "payroll"]})
        self.assertTrue(d["accounting"])
        self.assertEqual(d["accounting_areas"], ["invoicing", "payroll"])
        self.assertTrue(d["accounting_owner"])

    def test_a_delegate_gets_one_area_and_no_owner_flag(self):
        d = self.who({"owner": False, "areas": ["payroll"]})
        self.assertTrue(d["accounting"])
        self.assertEqual(d["accounting_areas"], ["payroll"])
        self.assertFalse(d["accounting_owner"])

    def test_somebody_with_nothing_gets_all_three_off(self):
        d = self.who({"owner": False, "areas": []})
        self.assertFalse(d["accounting"])
        self.assertEqual(d["accounting_areas"], [])
        self.assertFalse(d["accounting_owner"])

    def test_a_lookup_failure_fails_closed_on_all_three(self):
        """As it did before C0: if identity cannot be read, nothing is drawn."""
        d = self.who(None)
        self.assertFalse(d["accounting"])
        self.assertEqual(d["accounting_areas"], [])
        self.assertFalse(d["accounting_owner"])

    def test_the_old_accounting_flag_still_means_any_area(self):
        """Older UI code reads whoami.accounting and nothing else, so it has
        to keep meaning "is in Accounting at all"."""
        self.assertTrue(self.who({"owner": False, "areas": ["invoicing"]})["accounting"])
        self.assertTrue(self.who({"owner": True, "areas": ["payroll"]})["accounting"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
