"""The production-only write guard (G27-99 / G27-100) still refuses.

Several route tests set A.BASE_URL = A.PROD_BASE_URL so they pass whatever
config.json's base_url says on the machine running them. This file keeps the
guard itself covered: one guarded write (+ New event, POST /api/events, which
goes through _pricing_context_request) is driven through the real route with
BASE_URL pointed at a test SmartStaff and then at production.

  - test URL: 409 with NOT_PROD_WRITE_MSG, and nothing is sent
  - production URL: past the guard, the write reaches the (recorded) edge
    function
  - _is_prod_target reads BASE_URL when called, not a copy taken at import

The HTTP layer is recorded and SmartStaff is stubbed: no network."""

import unittest

import app as A

TEST_URL = "https://test.example.invalid"
SUPABASE = "ihyvwhquycsxhmhulzmu.supabase.co"
EVENT = "0b6f6a3e-2c1d-4c55-9a43-6f1e2d3c4b5a"


class _Resp:
    status_code = 200

    @staticmethod
    def json():
        return {"id": EVENT, "name": "ZZ TEST Fest", "logged": True}


class ProdGuard(unittest.TestCase):
    def setUp(self):
        self.sent = []
        self._saved = {n: getattr(A, n) for n in ("get_ss_session", "GOAT_RATE_CARD_KEY", "BASE_URL")}
        self._saved_http = (A.http.get, A.http.post)
        A.get_ss_session = lambda: object()
        A.GOAT_RATE_CARD_KEY = "test-key"
        A.http.get = lambda url, *a, **kw: (self.sent.append(("GET", url)) or _Resp())
        A.http.post = lambda url, *a, **kw: (self.sent.append(("POST", url)) or _Resp())
        A._ss_identity["guard-sid"] = {"cohort": "admin", "user_id": "555"}
        self.client = A.app.test_client()
        with self.client.session_transaction() as s:
            s["sid"] = "guard-sid"

    def tearDown(self):
        for n, v in self._saved.items():
            setattr(A, n, v)
        A.http.get, A.http.post = self._saved_http
        A._ss_identity.pop("guard-sid", None)

    def create_event(self):
        return self.client.post("/api/events", json={"name": "ZZ TEST Fest"})

    def test_test_url_is_refused_and_sends_nothing(self):
        A.BASE_URL = TEST_URL
        self.assertFalse(A._is_prod_target())
        r = self.create_event()
        self.assertEqual(r.status_code, 409, r.get_json())
        self.assertEqual(r.get_json(), {"error": A.NOT_PROD_WRITE_MSG})
        self.assertEqual(self.sent, [], "nothing may leave THE GOAT")

    def test_production_url_gets_past_the_guard(self):
        A.BASE_URL = A.PROD_BASE_URL
        self.assertTrue(A._is_prod_target())
        r = self.create_event()
        self.assertEqual(r.status_code, 200, r.get_json())
        self.assertTrue(any(SUPABASE in url and method == "POST" for method, url in self.sent),
                        self.sent)

    def test_guard_reads_base_url_at_call_time(self):
        for url, prod in ((TEST_URL, False), (A.PROD_BASE_URL, True),
                          (A.PROD_BASE_URL + "/", True), (TEST_URL, False)):
            A.BASE_URL = url
            self.assertIs(A._is_prod_target(), prod, url)


if __name__ == "__main__":
    unittest.main()
