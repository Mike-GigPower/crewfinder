"""Import Times applies No Show (5.137.0, BRIEF 8 Dec 2026).

  - parse_crew_row keeps on/off None on a No Show row (nothing written changes)
    and adds had_times, so the review can see "No Show on sheet, but times
    entered" (R2).
  - _build_import_preview puts a rostered No Show in card.no_show, markable
    only when Confirmed (5) and not promoted-pending (R1); a No Show not on
    the roster goes to unmatched (R4); blank rows stay in skipped.
  - import_mark_no_show re-reads the roster, marks only people still 5,
    one ss_update_crew_status(..., 8) at a time, and marks nobody when the
    roster can't be read.
  - the review's tick defaults: ticked when markable, unticked under R2,
    never tickable otherwise.

Made-up people and ids only."""

import unittest
from datetime import datetime
from unittest import mock

import app as A
import js_harness as H
from timesheet_common import parse_crew_row

COL = {"lastname": 1, "firstname": 2, "ein": 3, "status": 4, "on": 5, "off": 6}


def _row(last, ein, status="", on=None, off=None):
    cells = {1: last, 2: "F", 3: ein, 4: status, 5: on, 6: off}
    return parse_crew_row(lambda c: cells.get(c), COL)


class ParseRow(unittest.TestCase):

    def test_normal_row_unchanged(self):
        r = _row("Alpha", 91001, "", "10:00", "15:00")
        self.assertEqual((r["on"], r["off"], r["no_show"], r["had_times"]),
                         ("10:00", "15:00", False, False))

    def test_late_row_unchanged(self):
        r = _row("Alpha", 91001, "Late", "10:30", "15:00")
        self.assertEqual((r["on"], r["off"], r["late"], r["had_times"]), ("10:30", "15:00", 1, False))

    def test_no_show_without_times(self):
        r = _row("Bravo", 91002, "No Show")
        self.assertEqual((r["on"], r["off"], r["no_show"], r["had_times"]), (None, None, True, False))

    def test_no_show_with_times_keeps_on_off_none_but_flags(self):
        r = _row("Bravo", 91002, "No Show", "10:00", "15:00")
        self.assertEqual((r["on"], r["off"], r["no_show"], r["had_times"]), (None, None, True, True))
        r = _row("Bravo", 91002, "noshow", None, "15:00")
        self.assertTrue(r["had_times"])


def _ts(y, m, d):
    return int(datetime(y, m, d).timestamp())


BOOKING = {"name": "Made-up", "calls": [
    {"call_id": 95001, "call_name": "Load In", "start_date": _ts(2026, 11, 23), "start_time": "10:00:00"}]}

# EIN -> (status, promo_pending)
ROSTER = {91001: (5, False), 91002: (5, False), 91003: (5, False), 91004: (8, False),
          91005: (5, True), 91006: (6, False), 91008: (5, False), 91009: (5, False)}
# 91009 is the placeholder account (R6): SmartStaff userID 5227, whatever his EIN.
_UID = {91009: 5227}


def _times(ss, cid):
    return {"crew": [{"ein": e, "user_id": _UID.get(e, 80000 + e), "lastname": "L%d" % e, "firstname": "F",
                      "status": st, "promo_pending": pp} for e, (st, pp) in ROSTER.items()]}, None


def _tab(rows):
    return {"tabs": [{"tab_name": "Load In", "call_id": 95001, "call_time": "2026-11-23T10:00:00",
                      "rows": rows}], "skipped_tabs": []}


class Preview(unittest.TestCase):

    def setUp(self):
        p = mock.patch.multiple(A, fetch_booking_bulk=lambda ss, b: (BOOKING, None),
                                ss_get_call_times=_times)
        p.start()
        self.addCleanup(p.stop)
        rows = [
            _row("Alpha", 91001, "", "10:00", "15:00"),        # normal
            _row("Bravo", 91002, "No Show"),                   # A: tickable
            _row("Charlie", 91003, "No Show", "10:00", "15:00"),  # B: R2
            _row("Delta", 91004, "No Show"),                   # already 8
            _row("Echo", 91005, "No Show"),                    # promoted, not accepted
            _row("Foxtrot", 91006, "No Show"),                 # declined
            _row("Golf", 91007, "No Show"),                    # not on roster (R4)
            _row("Hotel", 91008, ""),                          # blank
            _row("Ghost", 91009, "No Show"),                   # placeholder (R6)
        ]
        prev, err = A._build_import_preview(object(), "1", _tab(rows))
        self.assertIsNone(err)
        self.card = prev["calls"][0]

    def test_normal_row_still_matched(self):
        self.assertEqual([m["ein"] for m in self.card["matched"]], [91001])
        self.assertEqual((self.card["matched"][0]["on"], self.card["matched"][0]["off"]), ("10:00", "15:00"))

    def test_no_show_group(self):
        ns = {n["ein"]: (n["markable"], n["had_times"], n["user_id"]) for n in self.card["no_show"]}
        self.assertEqual(ns, {91002: (True, False, 171002), 91003: (True, True, 171003),
                              91004: (False, False, 171004), 91005: (False, False, 171005),
                              91006: (False, False, 171006)})

    def test_not_on_roster_is_unmatched(self):
        self.assertEqual([u["ein"] for u in self.card["unmatched"]], [91007])

    def test_skipped_keeps_only_blank_and_placeholder_rows(self):
        self.assertEqual([(s["ein"], s["reason"]) for s in self.card["skipped"]],
                         [(91008, "no times in sheet"), (91009, "no times in sheet")])

    def test_placeholder_never_in_no_show_section(self):
        # R6: matched on userID 5227, not EIN, so his EIN can be anything.
        self.assertNotIn(91009, [n["ein"] for n in self.card["no_show"]])
        self.assertNotIn(5227, [n["user_id"] for n in self.card["no_show"]])
        self.assertEqual(A.PLACEHOLDER_USER_IDS, frozenset({5227}))


class MarkNoShow(unittest.TestCase):

    def _run(self, roster, uids, read_err=None):
        writes = []

        def ct(ss, cid):
            if read_err:
                return None, read_err
            return {"crew": [{"user_id": u, "status": st, "promo_pending": pp}
                             for u, (st, pp) in roster.items()]}, None

        def upd(ss, cid, uid, st):
            writes.append((cid, uid, st))
            return {"ok": True}, None

        with mock.patch.multiple(A, ss_get_call_times=ct, ss_update_crew_status=upd):
            out = A.import_mark_no_show(object(), 95001, uids)
        return out, writes

    def test_marks_confirmed_in_order(self):
        out, writes = self._run({1: (5, False), 2: (5, False)}, [2, 1])
        self.assertTrue(out["ok"])
        self.assertEqual(writes, [(95001, 2, 8), (95001, 1, 8)])
        self.assertTrue(all(r["ok"] for r in out["results"]))

    def test_status_changed_since_preview_is_skipped(self):
        out, writes = self._run({1: (8, False), 2: (6, False), 3: (5, True), 4: (5, False)},
                                [1, 2, 3, 4, 5])
        self.assertEqual(writes, [(95001, 4, 8)])
        res = {r["user_id"]: r for r in out["results"]}
        for u in (1, 2, 3, 5):
            self.assertFalse(res[u]["ok"], u)
            self.assertTrue(res[u].get("skipped"), u)
        self.assertTrue(res[4]["ok"])

    def test_placeholder_is_never_written_even_if_sent(self):
        out, writes = self._run({5227: (5, False), 4: (5, False)}, [5227, 4])
        self.assertEqual(writes, [(95001, 4, 8)])
        res = {r["user_id"]: r for r in out["results"]}
        self.assertTrue(res[5227]["skipped"])
        self.assertFalse(res[5227]["ok"])

    def test_roster_read_failure_marks_nobody(self):
        out, writes = self._run({}, [1], read_err="HTTP 500")
        self.assertFalse(out["ok"])
        self.assertEqual(writes, [])


@unittest.skipUnless(H.NODE, "node not installed")
class ReviewTicks(unittest.TestCase):

    JS = H.extract("_tiNsOn", "_tiNsRows")

    def test_defaults_and_toggles(self):
        out = H.run(self.JS + """
const c = {call_id: 9, no_show: [
  {user_id: 1, markable: true,  had_times: false},
  {user_id: 2, markable: true,  had_times: true},
  {user_id: 3, markable: false, had_times: false, status: 8}]};
const s = {nsPick: {}};
const a = c.no_show.map(function(n){ return _tiNsOn(s, 9, n); });
s.nsPick['9:1'] = false; s.nsPick['9:2'] = true; s.nsPick['9:3'] = true;
const b = c.no_show.map(function(n){ return _tiNsOn(s, 9, n); });
console.log(JSON.stringify([a, b, _tiNsRows(s, c).length, _tiNsRows({}, c).length]));
""")
        self.assertEqual(out, [[True, False, False], [False, True, False], 1, 1])


if __name__ == "__main__":
    unittest.main()
