#!/usr/bin/env python3
"""A failed induction read must never look like a clean compliance result, and a
refused SmartStaff login must never look like a wrong password.

GOAT 27 slice 3 step 2, plus the 22 Dec 2026 web-host block. No network, no
login; all names are made up.

    python3 test_inductions_fail_closed.py
"""
import json
import os
import tempfile
import unittest
from datetime import datetime, timedelta
from unittest import mock

import app as A
import js_harness

CAT = {"warn_days_default": 14, "rows": [
    {"code": "T", "validity_months": 12, "warn_days": 14, "match_keywords": ["test arena"],
     "sort_order": 1, "show_in_checker": True, "published": True, "venue_ids": frozenset()}]}


def ago(days):
    return (datetime.now() - timedelta(days=days)).strftime("%d %b %Y")


def crew(cid, inductions, ok=True):
    return {"id": cid, "manage_id": cid, "name": "Person, Test " + cid, "phone": "", "ein": cid,
            "groups": [], "rating": 5, "inductions": inductions, "inductions_ok": ok, "postcode": ""}


GOOD = {"Test Arena": {"status": "Complete", "completed": ago(30)}}


class Resp:
    def __init__(self, url="", status=200, body=None):
        self.url, self.status_code, self.text = url, status, json.dumps(body or {})


class Cache(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        for p in (mock.patch.object(A, "CACHE_FILE", os.path.join(d.name, "c.json")),
                  mock.patch.object(A, "_inductions_read_error", None),
                  mock.patch.object(A, "gp_fetch_push_reachable", lambda: (None, None)),
                  mock.patch.object(A, "build_venue_cache", lambda ss: None),
                  mock.patch.object(A, "load_induction_catalogue", lambda ss=None: CAT)):
            p.start()
            self.addCleanup(p.stop)
        A._refresh_progress.clear()

    def refresh(self, rows):
        with mock.patch.object(A, "_get_all_crew", lambda ss: rows):
            A._do_cache_refresh(None)

    def api(self):
        with mock.patch.object(A, "get_ss_session", lambda: object()), \
             A.app.test_request_context("/api/inductions"):
            return A.api_inductions.__wrapped__().get_json()

    def raw(self):
        with open(A.CACHE_FILE) as f:
            return f.read()

    def test_good_read(self):
        self.refresh([crew("1", GOOD)])
        d = self.api()
        self.assertEqual(d["venues"], ["Test Arena"])
        self.assertEqual(d["crew"][0]["venue_status"]["Test Arena"]["status"], "Complete")
        self.assertIsNotNone(d["as_at"])

    def test_failed_induction_query_keeps_the_old_cache_and_shows_an_error(self):
        self.refresh([crew("1", GOOD)])
        before = self.raw()
        self.refresh([crew("1", {}, ok=False)])
        self.assertEqual(self.raw(), before)
        d = self.api()
        self.assertTrue(d["unavailable"])
        self.assertNotIn("crew", d)
        self.refresh([crew("1", GOOD)])          # and recovers by itself
        self.assertNotIn("unavailable", self.api())

    def test_no_crew_back_does_not_freshen_the_old_cache(self):
        self.refresh([crew("1", GOOD)])
        before = self.raw()
        self.refresh([])
        self.assertEqual(self.raw(), before)
        self.assertTrue(self.api()["unavailable"])

    def test_no_records_or_no_cache_is_an_error(self):
        self.assertTrue(self.api()["unavailable"])
        self.refresh([crew("1", {})])
        self.assertTrue(self.api()["unavailable"])

    def test_unreadable_rules_are_an_error(self):
        self.refresh([crew("1", GOOD)])
        with mock.patch.object(A, "load_induction_catalogue", lambda ss=None: None):
            self.assertTrue(self.api()["unavailable"])

    def test_a_save_without_a_read_keeps_the_read_time(self):
        self.refresh([crew("1", GOOD)])
        at = A.cache_inductions_at()
        cache, _ = A.load_cache()
        A.save_cache(cache)
        self.assertEqual(A.cache_inductions_at(), at)

    def test_endpoint_flag(self):
        def fetch(body):
            ss = mock.Mock()
            ss.get.return_value = Resp(body=body)
            with mock.patch.object(A, "_office_notes_cohort_ok", lambda: False):
                return A.fetch_crew_bulk(ss)[0][0]["inductions_ok"]
        rows = {"crew": [{"id": 1, "name": "Person, Test"}]}
        self.assertIs(fetch(dict(rows, inductions_ok=False)), False)
        self.assertIs(fetch(dict(rows, inductions_ok=True)), True)
        self.assertIs(fetch(rows), True)         # older endpoint: no flag


class Login(unittest.TestCase):
    def attempt(self, status, page="login"):
        s = mock.Mock(headers={})
        s.post = lambda url, **kw: Resp(A.BASE_URL + "/" + page, status)
        with mock.patch.object(A.http, "Session", lambda: s):
            return A.create_ss_session("someone", "x")

    def test_wrong_password(self):
        self.assertEqual(self.attempt(200), (None, "Invalid credentials"))

    def test_refused(self):
        for status in (401, 403, 429, 503):
            self.assertEqual(self.attempt(status), (None, A.SS_REFUSED_TEXT))

    def test_good_login(self):
        ss, err = self.attempt(200, "dash")
        self.assertIsNone(err)
        self.assertIsNotNone(ss)

    def test_refused_relogin_is_unreachable_not_logged_out(self):
        with mock.patch.dict(A._ss_creds, {"s": {"username": "u", "password": "x"}}), \
             mock.patch.object(A, "create_ss_session", lambda u, p: (None, A.SS_REFUSED_TEXT)):
            A._ss_unreachable.set(False)
            self.assertFalse(A.reauth_ss_session("s"))
            self.assertTrue(A._ss_unreachable.get())
            A._ss_unreachable.set(False)


@unittest.skipUnless(js_harness.NODE, "node not installed")
class Screen(unittest.TestCase):
    def test_checker(self):
        fns = js_harness.extract("loadInductions", "renderInductionsUnavailable", "inductionsAsAt",
                                  "buildVenueChecklist", "updateVenueBadge", "exportInductionCSV")
        out = js_harness.run("""
const els={}, document={getElementById:id=>els[id]||(els[id]={textContent:'',innerHTML:''})};
let _indData=null, _selectedVenues=new Set(), _indLoadSeq=0, drawn=0, csv=null, next=null, calls=0;
const crewFilter={}, escapeHtml=s=>String(s).replace(/</g,'&lt;');
const showOverlay=()=>{}, hideOverlay=()=>{}, renderIndGroupChips=()=>{}, renderInductionTable=()=>{drawn++;};
const goatExportCSV=(n,h,r)=>{csv=r;};
const fetch=async()=>{calls++; return {ok:next.ok!==false, json:async()=>next.body};};
""" + fns + """
(async()=>{
  const grid=v=>({body:{crew:[{name:'P', venue_status:{A:{status:'Expiring Soon',expiry:'1 Jan 2027'}}}], venues:v, as_at:'2026-12-22T11:00:00'}});
  const r={};
  next=grid(['A','B']); await loadInductions(); r.firstDraw=drawn; r.badge=els['venue-badge'].textContent;
  exportInductionCSV(); r.csv=csv[0][1];
  _selectedVenues=new Set(['A']); next=grid(['A','B','C']); await loadInductions();
  r.refetched=calls; r.kept=[..._selectedVenues];
  next={body:{unavailable:true,error:'<why>'}}; await loadInductions();
  r.err=els['ind-table-wrap'].innerHTML; r.cleared=_indData===null; r.asat=els['ind-asat'].textContent;
  next=grid(['A','B']); await loadInductions(); r.recovered=_indData!==null && _selectedVenues.size===2;
  next={ok:false, body:{error:'Not logged in'}}; await loadInductions(); r.http=_indData===null;
  console.log(JSON.stringify(r));
})();
""")
        self.assertEqual(out["firstDraw"], 1)
        self.assertEqual(out["badge"], "All")
        self.assertEqual(out["csv"], "Expiring soon (1 Jan 2027)")
        self.assertEqual(out["refetched"], 2)
        self.assertEqual(out["kept"], ["A"])
        self.assertIn("not an all-clear", out["err"])
        self.assertIn("&lt;why>", out["err"])
        self.assertTrue(out["cleared"] and out["recovered"] and out["http"])
        self.assertEqual(out["asat"], "")

    def test_label(self):
        self.assertIn("expiring_by:'Expires soon after'", js_harness.page())
        self.assertNotIn("Expires before call", js_harness.page())


if __name__ == "__main__":
    unittest.main()
