#!/usr/bin/env python3
"""Who may reach /api/accounting/payruns/* — and what the two documents do.

BRIEF-accounting-slice-c1.md §6, in the style of test_accounting_access.py.

TWO LAYERS, AND THEY ARE NOT THE SAME THING: the ROUTE guard is the access
control, and the tab button in index.html only decides what is drawn. "Hiding a
tab is not access control" (the note on the accounting gate in app.py), so the
route tests are the ones that matter.

SmartStaff is faked at the HTTP boundary and every call to it is RECORDED, so
the refusal tests can assert the stronger thing: not merely that the answer was
403, but that SmartStaff was never asked in the first place.

THE TWO DOCUMENT ROUTES GET THE MOST ATTENTION HERE, because they are the two
that hand Mike a DOCUMENT. SmartStaff answers a lapsed session with an HTML
login page and an HTTP 200, so without a body check the wages route would save
that page as a .txt for someone to feed to Employment Hero, and the print route
would serve it as the night's workslips. Both checks, and the rule that the
audit row is written only AFTER a good body exists, are tested rather than
trusted.

THE PRINT ROUTE ALSO CARRIES TWO HEADERS THAT ARE NOT DECORATION (A1): the
charset, because SmartStaff's HTML is iso-8859-1 and a relabelled accent is
mojibake on a payroll document, and the CSP, because the page is served from
THE GOAT's own address and SmartStaff's own template has a <script> tag in it.

Run:  python3 test_accounting_payroll_routes.py
"""
import json
import unittest
from unittest import mock

from werkzeug.datastructures import Headers

import app as A

# The 27 Oct 2026 run from brief §7 step 10.
WE = 1793072538

ROUTES = (
    ("api_accounting_payruns",      "/api/accounting/payruns"),
    ("api_accounting_payrun_next",  "/api/accounting/payruns/next"),
    ("api_accounting_payrun",       "/api/accounting/payruns/%d" % WE),
    ("api_accounting_payrun_wages", "/api/accounting/payruns/%d/wages" % WE),
    ("api_accounting_payrun_print", "/api/accounting/payruns/%d/print" % WE),
)

# Mike's prod admin login. A LITERAL since C0: app.py holds no accounting set
# any more, so there is nothing to read it from -- it is only a plausible
# session identity for the fake.
MIKE = 10261
OTHER = 2973                      # the shared admin login on test

# What accounting_access() answers. These routes need "payroll"; the failure
# case is None, which must never read as "no access".
OWNER_ACCESS = {"owner": True, "areas": ["invoicing", "payroll"]}
NO_AREA = {"owner": False, "areas": []}
_UNSET = object()

LIST_BODY = {
    "page": 0, "per_page": 26, "total": 3, "start": None, "end": None,
    "runs": [
        {"week_ending": WE, "rows": 820, "crew": 234},
        {"week_ending": 1791043140, "rows": 4, "crew": 2},
    ],
}

# Two made-up people, one pay category. Floats arrive as strings and
# `calculated` as raw stored text, exactly as get-pay-run.php sends them.
RUN_ROWS = [
    {"id": 11, "userID": 900, "callID": 500, "bookingID": 300, "paygradeID": 7,
     "week_ending": WE,
     "calculated": '[{"timeTotal": 8, "rate": 40.00, "description": "Ordinary",'
                   ' "myobCode": "ORD"}]',
     "day_hours": "0", "night_hours": "0", "day_rate": "0", "night_rate": "0",
     "start_date": 1792800000, "call_name": "Bump In", "booking_name": "Civic Hall",
     "ein": "7001", "firstname": "Dana", "lastname": "Abel",
     "day_desc": "Ordinary", "night_desc": "Night",
     "day_myob": "ORD", "night_myob": "NGT", "specialrate": "0"},
    {"id": 12, "userID": 901, "callID": 501, "bookingID": 300, "paygradeID": 7,
     "week_ending": WE, "calculated": None,
     "day_hours": "6", "night_hours": "0", "day_rate": "44.00", "night_rate": "0",
     "start_date": 1792800000, "call_name": "Bump Out", "booking_name": "Civic Hall",
     "ein": "7002", "firstname": "Kim", "lastname": "Brandt",
     "day_desc": "Ordinary", "night_desc": "Night",
     "day_myob": "ORD", "night_myob": "NGT", "specialrate": "0"},
]

RUN_BODY = {"mode": "run", "week_ending": WE, "rows": RUN_ROWS,
            "calls_without_pay_rows": None}

NEXT_BODY = {"mode": "next", "week_ending": None, "rows": RUN_ROWS,
             "calls_without_pay_rows": [7001, 7002, 7003]}

WAGES_BODY = (b"Pay category external ID,Date,Units,Employee External ID\r\n"
              b"ORD,27/10/26,8,7001\r\n"
              b"ORD,27/10/26,6,7002")

# What SmartStaff actually answers a lapsed session with: a login page, and an
# HTTP 200 on top of it.
LOGIN_PAGE = b"<!DOCTYPE html><html><head><title>SmartStaff</title></head><body>"

# What ?action=print answers with: print-global.tpl around the workslips. The
# <h1> is the marker the route looks for. The accented name is a Latin-1 byte
# (0xEB), not utf-8 — the whole point of not re-encoding this.
PRINT_BODY = (b"<!DOCTYPE html PUBLIC>\n<html><head>"
              b'<meta http-equiv="Content-Type" content="text/html; charset=iso-8859-1" />'
              b"</head><body><div><h1>WORKSLIP</h1>"
              b"<b>Zo\xeb Abel</b></div></body></html>")

PRINT_CTYPE = "text/html; charset=ISO-8859-1"


class FakeResp:
    def __init__(self, code, content=b"", text=None, ctype=None):
        self.status_code = code
        self.content = content
        self.text = text if text is not None else content.decode("utf-8", "replace")
        # Flask's own header container, so .get() is case-insensitive here too.
        self.headers = Headers()
        if ctype:
            self.headers["Content-Type"] = ctype


class FakeSS:
    """Answers per endpoint, and records every request.

    The two JSON endpoints live under /ajax/crew/ and the two documents live at
    the SmartStaff docroot, so the recorded url is kept whole — a route that
    quietly started asking /ajax/crew/workslips.php would still "work" against
    a fake that only matched on the filename.
    """
    def __init__(self, t):
        self.t = t

    def get(self, url, params=None, timeout=None):
        self.t.calls.append((url, dict(params or {}), timeout))
        for frag, answer in self.t.answers.items():
            if frag in url:
                return answer
        return FakeResp(200, b"{}")


def _cohorts_for(view_name):
    """The cohorts require_cohort() was actually given for a route.

    Read out of the live wrapper's closure, not grepped, so this tests the
    object that runs. require_accounting applies require_cohort("admin")
    itself, so a route that forgot the decorator has no tuple to find and this
    raises rather than passing quietly.
    """
    view = A.app.view_functions[view_name]
    for cell in (view.__closure__ or ()):
        val = cell.cell_contents
        if isinstance(val, tuple) and val and all(isinstance(x, str) for x in val):
            return set(val)
    raise AssertionError("no cohort tuple in the closure of %s" % view_name)


class Base(unittest.TestCase):
    def setUp(self):
        self.calls = []
        self.audits = []
        self.answers = {
            "list-pay-runs.php": FakeResp(200, json.dumps(LIST_BODY).encode()),
            "get-pay-run.php":   FakeResp(200, json.dumps(RUN_BODY).encode()),
            "workslips.php":     FakeResp(200, WAGES_BODY),
        }
        self.ss = FakeSS(self)

    def call(self, path, cohort="admin", user_id=MIKE, logged_in=True,
             access=_UNSET):
        ss = self.ss if logged_in else None
        acc = OWNER_ACCESS if access is _UNSET else access
        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            with mock.patch.multiple(A, get_ss_session=lambda: ss,
                                     accounting_access=lambda: acc):
                with mock.patch.object(
                        A, "_write_audit",
                        side_effect=lambda *a, **k: self.audits.append(a)):
                    with mock.patch.dict(A._ss_identity,
                                         {"t": {"cohort": cohort, "usergroupID": 1,
                                                "user_id": user_id}}):
                        r = c.get(path)
        body = None
        try:
            body = r.get_json()
        except Exception:
            body = None
        return r, body


class RouteGates(Base):

    def test_every_route_is_admin_only(self):
        """Not READ_ALL_COHORTS, and not admin+operations. It is payroll."""
        for view, _ in ROUTES:
            self.assertEqual(_cohorts_for(view), {"admin"}, view)

    def test_a_non_admin_cohort_is_refused_and_smartstaff_is_never_asked(self):
        for cohort in ("operations", "leadership", "crew"):
            for _, path in ROUTES:
                self.calls = []
                r, _ = self.call(path, cohort=cohort)
                self.assertEqual(r.status_code, 403, (cohort, path))
                self.assertEqual(self.calls, [], (cohort, path))

    def test_an_admin_with_no_accounting_area_is_refused(self):
        """THE CHECK THAT MATTERS. 2973 is an admin on test and must still be
        refused: hiding the tab is not access control. Since C0 what refuses
        it is having no grant, not its userID failing to match a set."""
        for _, path in ROUTES:
            self.calls = []
            r, body = self.call(path, cohort="admin", user_id=OTHER, access=NO_AREA)
            self.assertEqual(r.status_code, 403, path)
            self.assertEqual(body.get("error"), "Not enabled for this account", path)
            self.assertEqual(self.calls, [], path)

    def test_no_session_is_401_not_403(self):
        """"Log in again" and "you may not have this" are different answers."""
        for _, path in ROUTES:
            self.calls = []
            r, _ = self.call(path, logged_in=False)
            self.assertEqual(r.status_code, 401, path)
            self.assertEqual(self.calls, [], path)

    def test_a_refused_request_writes_no_audit_row(self):
        """An audit row for a disclosure that did not happen is worse than
        none at all."""
        for _, path in ROUTES:
            self.audits = []
            self.call(path, cohort="admin", user_id=OTHER, access=NO_AREA)
            self.assertEqual(self.audits, [], path)

    def test_invoicing_alone_does_not_open_the_pay_runs(self):
        """A grant is PER AREA (D13). Somebody given Invoicing must not be
        able to read what anybody is paid."""
        for _, path in ROUTES:
            self.calls = []
            r, body = self.call(path, access={"owner": False, "areas": ["invoicing"]})
            self.assertEqual(r.status_code, 403, path)
            self.assertEqual(body.get("error"), "Not enabled for this account", path)
            self.assertEqual(self.calls, [], path)

    def test_payroll_alone_is_enough_for_these_routes(self):
        """The other half of per-area access: no invoicing grant is needed.
        The print route gets the print fixture, as its own tests do -- the
        default workslips.php answer is the WAGES file, which /print rightly
        refuses whoever asks for it."""
        for name, path in ROUTES:
            if path.endswith("/print"):
                self.answers["workslips.php"] = FakeResp(
                    200, PRINT_BODY, ctype="text/html; charset=iso-8859-1")
            r, _ = self.call(path, access={"owner": False, "areas": ["payroll"]})
            self.assertEqual(r.status_code, 200, path)

    def test_a_lookup_failure_is_503_and_never_200(self):
        """A FAILURE NEVER GRANTS, and never reads as "not enabled" either."""
        for _, path in ROUTES:
            self.calls = []
            r, body = self.call(path, access=None)
            self.assertEqual(r.status_code, 503, path)
            self.assertIn("Couldn't check Accounting access", body.get("error", ""), path)
            self.assertEqual(self.calls, [], path)

    def test_a_lookup_failure_writes_no_audit_row(self):
        """An audit row for a disclosure that did not happen is worse than
        none at all, and a 503 is not a disclosure."""
        for _, path in ROUTES:
            self.audits = []
            self.call(path, access=None)
            self.assertEqual(self.audits, [], path)

    def test_every_response_is_no_store(self):
        for _, path in ROUTES:
            r, _ = self.call(path)
            self.assertEqual(r.headers.get("Cache-Control"), "no-store", path)


class Routing(Base):

    def test_next_routes_to_the_next_handler_not_the_int_one(self):
        """The int converter will not match "next", so the two cannot collide
        — but relying on that means a future change of converter silently
        reroutes this. Asserted on the real url_map."""
        adapter = A.app.url_map.bind("localhost")
        endpoint, args = adapter.match("/api/accounting/payruns/next")
        self.assertEqual(endpoint, "api_accounting_payrun_next")
        self.assertEqual(args, {})

    def test_a_number_still_routes_to_the_int_handler(self):
        adapter = A.app.url_map.bind("localhost")
        endpoint, args = adapter.match("/api/accounting/payruns/%d" % WE)
        self.assertEqual(endpoint, "api_accounting_payrun")
        self.assertEqual(args, {"week_ending": WE})

    def test_next_asks_get_pay_run_with_next_1_and_no_week_ending(self):
        self.answers["get-pay-run.php"] = FakeResp(200, json.dumps(NEXT_BODY).encode())
        r, _ = self.call("/api/accounting/payruns/next")
        self.assertEqual(r.status_code, 200)
        # The paid-elsewhere list is a second call since 10 Dec 2026; the pay
        # run itself is still exactly one, and it comes first.
        runs = [c for c in self.calls if "get-pay-run.php" in c[0]]
        self.assertEqual(len(runs), 1)
        self.assertIn("get-pay-run.php", self.calls[0][0])
        url, params, _timeout = runs[0]
        self.assertIn("/ajax/crew/get-pay-run.php", url)
        self.assertEqual(params, {"next": "1"})

    def test_a_week_ending_of_zero_is_refused_before_any_smartstaff_call(self):
        """workslips.php would answer ?id=0 with a cheerful EMPTY wages file
        rather than an error, so it is stopped here."""
        for suffix in ("", "/wages", "/print"):
            self.calls = []
            r, body = self.call("/api/accounting/payruns/0" + suffix)
            self.assertEqual(r.status_code, 400, suffix)
            self.assertEqual(body.get("error"), "That is not a pay run number")
            self.assertEqual(self.calls, [], suffix)


class ListRoute(Base):

    def test_a_label_is_added_to_every_run(self):
        r, body = self.call("/api/accounting/payruns")
        self.assertEqual(r.status_code, 200)
        self.assertEqual(body["total"], 3)
        self.assertEqual(body["per_page"], 26)
        self.assertEqual(body["runs"][0]["label"], "Tue 27 Oct 2026, 14:42")
        self.assertEqual(body["runs"][1]["label"], "Sun 4 Oct 2026, 01:59")

    def test_the_dates_are_forwarded_and_an_empty_one_is_not(self):
        self.call("/api/accounting/payruns?p=2&start=2026-10-01&end=")
        _url, params, _t = self.calls[0]
        self.assertEqual(params, {"p": "2", "start": "2026-10-01"})

    def test_a_body_of_the_wrong_shape_is_a_502_not_an_empty_list(self):
        """A failure is never an empty list: "no pay runs" and "the query
        failed" look identical in a blank table and mean opposite things."""
        self.answers["list-pay-runs.php"] = FakeResp(200, b'{"runs": "oops"}')
        r, body = self.call("/api/accounting/payruns")
        self.assertEqual(r.status_code, 502)
        self.assertIn("unexpected shape", body["error"])

    def test_a_lapsed_session_says_to_sign_out_and_back_in(self):
        self.answers["list-pay-runs.php"] = FakeResp(200, LOGIN_PAGE)
        r, body = self.call("/api/accounting/payruns")
        self.assertEqual(r.status_code, 502)
        self.assertIn("Sign out and back in", body["error"])

    def test_a_web_server_404_says_it_may_not_be_deployed(self):
        self.answers["list-pay-runs.php"] = FakeResp(404, b"<html>Not Found</html>")
        r, body = self.call("/api/accounting/payruns")
        self.assertEqual(r.status_code, 404)
        self.assertIn("may not be deployed", body["error"])


class RunRoute(Base):

    def test_the_summary_and_the_label_come_back(self):
        r, body = self.call("/api/accounting/payruns/%d" % WE)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(body["mode"], "run")
        self.assertEqual(body["week_ending"], WE)
        self.assertEqual(body["label"], "Tue 27 Oct 2026, 14:42")
        self.assertEqual([p["name"] for p in body["people"]],
                         ["Abel, Dana", "Brandt, Kim"])
        # 8 × 40 = 320, 6 × 44 = 264.
        self.assertEqual(body["totals"]["gross"], 584.00)
        self.assertEqual(body["totals"]["hours"], 14.0)
        self.assertEqual(body["totals"]["crew"], 2)
        self.assertEqual(body["calls_without_pay_rows"], None)

    def test_the_week_ending_is_forwarded_untouched(self):
        self.call("/api/accounting/payruns/%d" % WE)
        _url, params, _t = self.calls[0]
        self.assertEqual(params, {"week_ending": WE})

    def test_a_php_404_passes_straight_through_with_its_own_message(self):
        self.answers["get-pay-run.php"] = FakeResp(
            404, b'{"error": "No pay run with that number"}')
        r, body = self.call("/api/accounting/payruns/%d" % WE)
        self.assertEqual(r.status_code, 404)
        self.assertEqual(body["error"], "No pay run with that number")

    def test_the_next_route_returns_the_calls_with_no_pay_rows(self):
        self.answers["get-pay-run.php"] = FakeResp(200, json.dumps(NEXT_BODY).encode())
        r, body = self.call("/api/accounting/payruns/next")
        self.assertEqual(r.status_code, 200)
        self.assertEqual(body["mode"], "next")
        self.assertIsNone(body["week_ending"])
        self.assertEqual(body["calls_without_pay_rows"], [7001, 7002, 7003])
        # N4: both rows already carry a week_ending, so Generate would move them.
        kinds = [f["kind"] for f in body["flags"]]
        self.assertIn("already_in_a_run", kinds)


class WagesRoute(Base):

    PATH = "/api/accounting/payruns/%d/wages" % WE

    def test_a_good_file_comes_back_as_an_attachment_named_for_the_run(self):
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(r.headers["Content-Disposition"],
                         'attachment; filename="20261027 Wages.txt"')
        self.assertTrue(r.headers["Content-Type"].startswith("text/plain"))

    def test_the_bytes_are_not_touched(self):
        """This file is what Employment Hero is fed. The one promise worth
        making about it is that THE GOAT changed nothing — CRLFs and the
        missing trailing newline included."""
        r, _ = self.call(self.PATH)
        self.assertEqual(r.data, WAGES_BODY)
        self.assertFalse(r.data.endswith(b"\r\n"))

    def test_it_asks_workslips_php_at_the_docroot_not_ajax_crew(self):
        self.call(self.PATH)
        self.assertEqual(len(self.calls), 1)
        url, params, timeout = self.calls[0]
        self.assertNotIn("/ajax/crew/", url)
        self.assertTrue(url.endswith("/workslips.php"))
        self.assertEqual(params, {"action": "getworkslips", "id": WE})
        self.assertEqual(timeout, A.ACCOUNTING_WAGES_TIMEOUT)

    def test_a_login_page_is_a_502_and_not_a_downloaded_html_file(self):
        """SmartStaff answers a lapsed session with a login page AND AN HTTP
        200, so the status alone proves nothing."""
        self.answers["workslips.php"] = FakeResp(200, LOGIN_PAGE)
        r, body = self.call(self.PATH)
        self.assertEqual(r.status_code, 502)
        self.assertEqual(body["error"], "SmartStaff did not return a wages file")

    def test_an_empty_body_is_a_502(self):
        self.answers["workslips.php"] = FakeResp(200, b"")
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 502)

    def test_the_audit_row_is_written_once_and_only_on_good_bytes(self):
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(self.audits), 1)
        action, subject_type, subject_id, detail = self.audits[0]
        self.assertEqual(action, "payrun.wages.download")
        self.assertEqual(subject_type, "payrun")
        self.assertEqual(subject_id, str(WE))
        self.assertEqual(detail, {"week_ending": WE})

    def test_no_audit_row_when_the_body_was_a_login_page(self):
        self.answers["workslips.php"] = FakeResp(200, LOGIN_PAGE)
        self.call(self.PATH)
        self.assertEqual(self.audits, [])


class PrintRoute(Base):
    """A1: the all-crew document is SmartStaff's HTML print view, not a PDF.

    ?action=pdf on a whole run is refused by the host (503 every time, from
    THE GOAT and from a browser), so there is no /pdf route to test — and
    NothingWrites below would not notice its absence. The route table at the
    top of this file is what keeps it gone: add /pdf back and every gate test
    would start asking for it.
    """

    PATH = "/api/accounting/payruns/%d/print" % WE

    def setUp(self):
        super().setUp()
        self.answers["workslips.php"] = FakeResp(200, PRINT_BODY,
                                                 ctype=PRINT_CTYPE)

    def test_the_html_comes_back_byte_for_byte(self):
        """Not resp.text re-encoded. The accented byte is Latin-1 and must
        still be Latin-1 when it reaches the print window."""
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(r.data, PRINT_BODY)
        self.assertIn(b"Zo\xeb", r.data)

    def test_smartstaffs_own_charset_is_passed_through(self):
        r, _ = self.call(self.PATH)
        self.assertEqual(r.headers["Content-Type"], PRINT_CTYPE)

    def test_a_response_with_no_charset_is_labelled_iso_8859_1(self):
        """What the template's own <meta> says. NEVER utf-8: a header that
        lies about the bytes is worse than no header, because the browser
        believes it."""
        for ctype in (None, "text/html"):
            self.answers["workslips.php"] = FakeResp(200, PRINT_BODY, ctype=ctype)
            r, _ = self.call(self.PATH)
            self.assertEqual(r.headers["Content-Type"],
                             "text/html; charset=iso-8859-1", ctype)

    def test_it_is_served_sandboxed_with_no_script(self):
        """The page is on THE GOAT's own address, and print-global.tpl has a
        jQuery <script> in it. Without this, anything in SmartStaff's HTML —
        or in a booking name stored unescaped — runs with THE GOAT's
        session."""
        r, _ = self.call(self.PATH)
        csp = r.headers["Content-Security-Policy"]
        self.assertIn("sandbox", csp)
        self.assertIn("script-src 'none'", csp)
        self.assertIn("object-src 'none'", csp)

    def test_nothing_is_injected_into_the_body(self):
        """No <base>, no rewritten links. print-global.tpl carries its own
        base and the workslips have no images (A1)."""
        r, _ = self.call(self.PATH)
        self.assertEqual(r.data.count(b"<base"), 0)
        self.assertEqual(len(r.data), len(PRINT_BODY))

    def test_it_asks_for_the_print_action_with_the_print_timeout(self):
        self.call(self.PATH)
        self.assertEqual(len(self.calls), 1)
        url, params, timeout = self.calls[0]
        self.assertNotIn("/ajax/crew/", url)
        self.assertTrue(url.endswith("/workslips.php"))
        self.assertEqual(params, {"action": "print", "id": WE})
        self.assertEqual(timeout, A.ACCOUNTING_PRINT_TIMEOUT)

    def test_a_body_without_the_workslip_heading_is_a_502(self):
        """A login page and the host's own 503 page both arrive as HTML, and
        one of them arrives with an HTTP 200."""
        for body in (LOGIN_PAGE, b"", b"<html><body>Server busy</body></html>"):
            self.answers["workslips.php"] = FakeResp(200, body, ctype=PRINT_CTYPE)
            self.audits = []
            r, out = self.call(self.PATH)
            self.assertEqual(r.status_code, 502, body[:20])
            self.assertIn("did not return the workslips", out["error"])
            self.assertIn("sign out and back in", out["error"])
            self.assertEqual(self.audits, [], body[:20])

    def test_the_audit_row_is_written_once_after_a_good_body(self):
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(len(self.audits), 1)
        action, subject_type, subject_id, detail = self.audits[0]
        self.assertEqual(action, "payrun.print.view")
        self.assertEqual(subject_type, "payrun")
        self.assertEqual(subject_id, str(WE))
        self.assertEqual(detail, {"week_ending": WE})

    def test_a_403_from_smartstaff_stays_a_403(self):
        self.answers["workslips.php"] = FakeResp(403, b"")
        r, _ = self.call(self.PATH)
        self.assertEqual(r.status_code, 403)
        self.assertEqual(self.audits, [])

    def test_there_is_no_pdf_route_left(self):
        """A1 removed it. If it comes back, it comes back deliberately."""
        rules = [str(r) for r in A.app.url_map.iter_rules()]
        self.assertNotIn("/api/accounting/payruns/<int:week_ending>/pdf", rules)
        self.assertNotIn("api_accounting_payrun_pdf", A.app.view_functions)


class NothingWrites(unittest.TestCase):

    def test_every_payroll_route_is_get_only(self):
        """Slice C1 is read-only: closing the pay week is C2. A POST appearing
        on one of these would be the first write in payroll, and it should not
        arrive by accident."""
        for rule in A.app.url_map.iter_rules():
            if not str(rule).startswith("/api/accounting/payruns"):
                continue
            methods = rule.methods - {"HEAD", "OPTIONS"}
            self.assertEqual(methods, {"GET"}, str(rule))


if __name__ == "__main__":
    unittest.main(verbosity=2)
