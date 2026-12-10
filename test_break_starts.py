#!/usr/bin/env python3
"""Breaks as a start and minutes in THE GOAT's times grid, and the 24-hour flag
on Import from check-in (BRIEF-goat-break-starts, 10 Dec 2026).

  - derivation.break_lengths_hhmm: the split, the minute rule, inside the
    shift, overnight shifts, several breaks per band
  - api_call_times_save: a row with `breaks` is split in Flask and overwrites
    what the browser sent; a row without passes through; one bad row is a 400
    and SmartStaff is never asked; the answer carries what was written
  - checkin_import.row_flags: shift_24h at 24 hours or more, and the row
    starts unticked
  - the grid (under node): no ct-brkn- left, fill-down copies a list, the
    boss's breaks pre-fill (never on a No-show), the unsaved-times guard sees
    a break change, and no day/night boundary literal in the grid's script

Made-up calls 9xxxx and users 8xxxx, invented names only.
Run: python3 test_break_starts.py
"""
import json
import subprocess
import unittest
from unittest import mock

import app as A
import checkin_import as C
import derivation as D
import js_harness as H


def split(on, off, *breaks):
    return D.break_lengths_hhmm(on, off, [{"start": s, "mins": m} for s, m in breaks])


# ── derivation ──────────────────────────────────────────────────────────────

class Split(unittest.TestCase):

    def test_a_break_across_nightstart_is_split(self):
        self.assertEqual(split("18:00", "23:00", ("19:50", 30)), ("00:10", "00:20"))

    def test_a_lunch_break_is_all_day(self):
        self.assertEqual(split("08:00", "17:00", ("12:00", 30)), ("00:30", "00:00"))

    def test_overnight_shift_break_before_midnight_is_night(self):
        self.assertEqual(split("18:00", "02:00", ("23:45", 30)), ("00:00", "00:30"))

    def test_overnight_shift_break_after_midnight_is_the_next_day(self):
        self.assertEqual(split("18:00", "02:00", ("00:30", 30)), ("00:00", "00:30"))

    def test_two_breaks_summed_per_band(self):
        self.assertEqual(split("08:00", "23:00", ("12:00", 30), ("19:50", 30)), ("00:40", "00:20"))

    def test_no_breaks_is_zero_and_needs_no_times(self):
        self.assertEqual(D.break_lengths_hhmm("", "", []), ("00:00", "00:00"))

    def test_45_minutes_is_accepted(self):
        self.assertEqual(split("08:00", "17:00", ("12:00", 45)), ("00:45", "00:00"))

    def test_a_break_before_the_start_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "07:30.*outside the shift"):
            split("08:00", "17:00", ("07:30", 30))

    def test_a_break_running_past_the_finish_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "outside"):
            split("08:00", "17:00", ("16:45", 30))

    def test_early_start_on_a_day_shift_is_not_moved_to_the_next_day(self):
        # B4: only a shift that crosses midnight puts an early break on day 2.
        with self.assertRaisesRegex(D.DerivationError, "outside"):
            split("08:00", "17:00", ("01:00", 30))

    def test_a_start_typed_as_a_length_is_refused(self):
        # The "13:00" mistake, as 780 minutes.
        with self.assertRaisesRegex(D.DerivationError, "at most 240"):
            split("08:00", "23:00", ("13:00", 780))

    def test_20_minutes_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "15-minute steps"):
            split("08:00", "17:00", ("12:00", 20))

    def test_zero_and_negative_minutes_are_refused(self):
        for m in (0, -15):
            with self.assertRaises(D.DerivationError):
                split("08:00", "17:00", ("12:00", m))

    def test_a_break_needs_on_and_off(self):
        with self.assertRaisesRegex(D.DerivationError, "sign-on and a sign-off"):
            split("", "17:00", ("12:00", 30))

    def test_overlapping_breaks_are_refused_naming_both(self):
        with self.assertRaisesRegex(D.DerivationError,
                                    r"^break 12:15 \+30m overlaps break 12:00 \+30m$"):
            split("08:00", "17:00", ("12:00", 30), ("12:15", 30))

    def test_a_break_inside_another_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "overlaps"):
            split("08:00", "17:00", ("12:00", 60), ("12:15", 15))

    def test_overnight_overlap_across_midnight_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "00:00 \\+30m overlaps break 23:45"):
            split("18:00", "02:00", ("23:45", 30), ("00:00", 30))

    def test_breaks_that_only_touch_are_allowed(self):
        self.assertEqual(split("08:00", "17:00", ("12:00", 30), ("12:30", 30)), ("01:00", "00:00"))

    def test_a_bad_start_is_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "not a time"):
            split("08:00", "17:00", ("noon", 30))

    def test_five_breaks_are_refused(self):
        with self.assertRaisesRegex(D.DerivationError, "at most 4"):
            split("08:00", "23:00", *[("%02d:00" % h, 15) for h in (9, 10, 11, 12, 13)])

    def test_the_bands_always_add_up_to_the_break(self):
        for start in ("19:44", "19:52", "07:59", "07:52"):
            d, n = split("06:00", "23:00", (start, 15))
            tot = sum(int(x[:2]) * 60 + int(x[3:]) for x in (d, n))
            self.assertEqual(tot, 15, start)

    def test_checkin_and_the_grid_share_one_band_dict(self):
        self.assertIs(C.SPLIT_CFG, D.SPLIT_CFG)


# ── the route ───────────────────────────────────────────────────────────────

class Route(unittest.TestCase):

    def save(self, rows):
        self.sent = []

        def update(ss, call_id, rs):
            self.sent.append(rs)
            return {"ok": True, "rows": [{"user_id": r["user_id"], "ok": True} for r in rs]}, None

        with A.app.test_client() as c:
            with c.session_transaction() as s:
                s["sid"] = "t"
            with mock.patch.multiple(A, get_ss_session=lambda: object(), ss_update_call_times=update):
                with mock.patch.dict(A._ss_identity, {"t": {"cohort": "admin", "usergroupID": 1, "user_id": 1}}):
                    r = c.post("/api/call/90001/90011/times", json={"rows": rows})
        return r, r.get_json()

    def test_a_row_with_breaks_overwrites_what_the_browser_sent(self):
        r, d = self.save([{"user_id": 80001, "name": "Alpha, Ann", "on": "08:00", "off": "23:00",
                           "break": "05:00", "break_night": "05:00",
                           "breaks": [{"start": "12:00", "mins": 30}, {"start": "19:50", "mins": 30}]}])
        self.assertEqual(r.status_code, 200)
        row = self.sent[0][0]
        self.assertEqual((row["break"], row["break_night"]), ("00:40", "00:20"))
        self.assertNotIn("breaks", row)
        self.assertNotIn("name", row)
        self.assertEqual(d["breaks_written"], {"80001": {"break": "00:40", "break_night": "00:20"}})

    def test_an_empty_list_sends_both_breaks_blank(self):
        # As the grid sent an empty break box before this branch, so an
        # unkeyed row can be put back exactly. Overwrites what the browser sent.
        r, d = self.save([{"user_id": 80001, "on": "", "off": "", "break": "00:30",
                           "break_night": "00:15", "breaks": []}])
        self.assertEqual(r.status_code, 200)
        self.assertEqual((self.sent[0][0]["break"], self.sent[0][0]["break_night"]), ("", ""))
        self.assertEqual(d["breaks_written"]["80001"], {"break": "", "break_night": ""})

    def test_derivation_still_answers_zero_for_no_breaks(self):
        self.assertEqual(D.break_lengths_hhmm("08:00", "17:00", []), ("00:00", "00:00"))

    def test_a_row_without_breaks_passes_through_unchanged(self):
        r, d = self.save([{"user_id": 80002, "on": "08:00", "off": "17:00",
                           "break": "00:30", "break_night": "00:15", "late": 0, "note": ""}])
        self.assertEqual(r.status_code, 200)
        self.assertEqual(self.sent[0], [{"user_id": 80002, "on": "08:00", "off": "17:00",
                                         "break": "00:30", "break_night": "00:15", "late": 0, "note": ""}])
        self.assertEqual(d["breaks_written"]["80002"], {"break": "00:30", "break_night": "00:15"})

    def test_one_bad_row_is_a_400_naming_the_person_and_nothing_is_written(self):
        r, d = self.save([
            {"user_id": 80001, "name": "Alpha, Ann", "on": "08:00", "off": "17:00",
             "breaks": [{"start": "12:00", "mins": 30}]},
            {"user_id": 80002, "name": "Bravo, Bo", "on": "08:00", "off": "17:00",
             "breaks": [{"start": "07:30", "mins": 30}]}])
        self.assertEqual(r.status_code, 400)
        self.assertIn("Bravo, Bo", d["error"])
        self.assertIn("07:30", d["error"])
        self.assertEqual(self.sent, [])

    def test_a_bad_row_without_a_name_names_the_user_id(self):
        r, d = self.save([{"user_id": 80003, "on": "08:00", "off": "17:00",
                           "breaks": [{"start": "12:00", "mins": 20}]}])
        self.assertEqual(r.status_code, 400)
        self.assertIn("80003", d["error"])
        self.assertEqual(self.sent, [])


# ── check-in: shifts of 24 hours or more ────────────────────────────────────

def _feed_row(on, off):
    return {"user_id": 80001, "ein": 90001, "lastname": "Alpha", "firstname": "Ann",
            "state": "off", "on_roster": True, "late": False,
            "paid_on": on, "paid_off": off, "tapped_on": on, "breaks": []}


class Shift24h(unittest.TestCase):
    NOW = C.parse_iso("2026-11-20T09:00:00+11:00")
    SCHED = C.parse_iso("2026-11-14T07:00:00+11:00")

    def codes(self, row):
        return [f["code"] for f in C.row_flags(row, self.SCHED, self.NOW)]

    def test_a_25_hour_row_is_flagged_and_says_what_smartstaff_would_record(self):
        row = _feed_row("2026-11-14T07:00:00+11:00", "2026-11-15T08:00:00+11:00")
        fl = [f for f in C.row_flags(row, self.SCHED, self.NOW) if f["code"] == "shift_24h"]
        self.assertEqual(len(fl), 1)
        self.assertEqual(fl[0]["level"], "warn")
        self.assertIn("25 h", fl[0]["text"])
        self.assertIn("would record 1 h", fl[0]["text"])

    def test_a_23h45_row_is_not_flagged(self):
        row = _feed_row("2026-11-14T07:00:00+11:00", "2026-11-15T06:45:00+11:00")
        self.assertNotIn("shift_24h", self.codes(row))

    def test_exactly_24_hours_is_flagged(self):
        row = _feed_row("2026-11-14T07:00:00+11:00", "2026-11-15T07:00:00+11:00")
        self.assertIn("shift_24h", self.codes(row))

    def test_the_flagged_row_starts_unticked_and_is_in_the_notes(self):
        row = _feed_row("2026-11-14T07:00:00+11:00", "2026-11-15T08:00:00+11:00")
        feed = {"calls": [{"call_id": 90011, "call_name": "Show",
                           "scheduled_start": "2026-11-14T07:00:00+11:00", "rows": [row]}]}
        prev = {"calls": [{"call_id": 90011, "matched": [{"ein": 90001, "user_id": 80001}],
                           "unmatched": [], "skipped": [], "roster_only": []}]}
        out = C.attach_flags(prev, feed, now=self.NOW)
        m = out["calls"][0]["matched"][0]
        self.assertTrue(m["checkin_hold"])
        self.assertIn("shift_24h", [n["code"] for n in out["calls"][0]["checkin_notes"]])


# ── the grid, under node ────────────────────────────────────────────────────

GRID_FUNCS = ("hms2hm", "_ctPad", "_ctParseClock", "_ctIsConfirmed", "_ctPromoPending",
              "_ctIsCancelPaid", "_ctEditable", "_ctReported", "_ctTakesTimes", "_ctUnkeyed",
              "_ctHasLengths", "_ctInitBreaks", "_ctHm", "_ctBreaksHtml", "_ctFindCrew",
              "_ctReadBreaks", "_ctRedrawBreaks", "_ctFillDownBreaks", "ctFillDown",
              "ctBreakAdd", "ctBreakDel", "ctBreakClearLengths", "_ctRowBreaks",
              "_ctGridState", "_ctLoadSubmissions", "_ctShowWritten", "_ctBreaksHeader")

# The page's own CT_BRK_ width constants, so the tests measure what ships.
BRK_CONSTS = "\n".join(l for l in H.page().splitlines() if l.startswith("const CT_BRK_"))

PRELUDE = r"""
var CT_MAX_BREAKS = 4;
_el('ct-result'); _el('entity-modal-body');
// Every ct- input that exists, for _ctGridState's querySelectorAll.
_els['entity-modal-body'].querySelectorAll = function(){
  return Object.keys(_els).filter(function(k){ return /^ct-(on|off|bs|bm|pg|late|note)-/.test(k); })
    .map(function(k){ return _els[k]; });
};
function crew(uid, extra){
  var c = {user_id: uid, status: 5, firstname: 'F'+uid, lastname: 'L'+uid, on: '', off: '',
           break: '00:00:00', break_night: '00:00:00'};
  for(var k in (extra || {})) c[k] = extra[k];
  _ctInitBreaks(c);
  return c;
}
// The cell's boxes, as the browser would hold them after _ctBreaksHtml.
function drawBoxes(c){
  (c._brk || []).forEach(function(b, i){
    _el('ct-bs-'+c.user_id+'-'+i).value = b.start;
    _el('ct-bm-'+c.user_id+'-'+i).value = b.mins;
  });
}
"""


def grid(js):
    src = H.DOM_PRELUDE + BRK_CONSTS + "\n" + H.extract(*GRID_FUNCS) + PRELUDE + js
    return H.run(src)


@unittest.skipUnless(H.NODE, "node not installed")
class Grid(unittest.TestCase):

    def test_no_ct_brkn_left_anywhere_tracked(self):
        out = subprocess.run(["git", "grep", "-n", "ct-brkn-", "--", ".", ":!test_break_starts.py"], capture_output=True, text=True, cwd=H.HERE)
        self.assertEqual(out.stdout.strip(), "")

    def test_no_band_boundary_literal_in_the_grid_script(self):
        page = H.page()
        g = page[page.index("// ── CALL TIMES GRID"):page.index("// ── ALL BOOKINGS TAB")]
        self.assertNotIn("20:00", g)
        self.assertNotIn("08:00", g)

    def test_the_page_caps_breaks_at_four(self):
        self.assertIn("const CT_MAX_BREAKS = 4;", H.page())

    def test_save_sends_the_name_last_first(self):
        js = H.extract("_ctSave")
        self.assertIn("name:decodeEntities(((c.lastname||'')+', '+(c.firstname||''))", js)

    def test_header_has_one_breaks_column(self):
        page = H.page()
        self.assertIn("+_ctBreaksHeader(fillArrow('breaks'))+", page)
        self.assertNotIn("thFill('Day Break'", page)
        self.assertNotIn("thFill('Breaks'", page)

    def test_breaks_header_labels_start_and_minutes_under_the_title(self):
        v = grid("""
console.log(JSON.stringify({arrow: _ctBreaksHeader(' <span>ARROW</span>'), bare: _ctBreaksHeader('')}));
""")
        h = v["arrow"]
        # Title, then the arrow where it was, then the second line's labels.
        self.assertLess(h.index("Breaks"), h.index("ARROW"))
        self.assertLess(h.index("ARROW"), h.index(">Start<"))
        self.assertLess(h.index(">Start<"), h.index(">Minutes<"))
        self.assertIn("text-transform:uppercase", h)
        self.assertIn("font-size:9px", h)
        self.assertNotIn("ARROW", v["bare"])
        self.assertIn(">Minutes<", v["bare"])

    def test_labels_and_boxes_share_widths_for_0_1_and_4_breaks(self):
        v = grid("""
var out = {head: _ctBreaksHeader(''), col: CT_BRK_COL_W, cells: {}};
[0, 1, 4].forEach(function(n){
  var c = crew(n + 10);
  for(var i = 0; i < n; i++) c._brk.push({start:'12:00', mins:'30'});
  out.cells[n] = _ctBreaksHtml(c, '');
});
console.log(JSON.stringify(out));
""")
        import re
        widths = lambda html: re.findall(r"width:(\d+)px", html)
        head = widths(v["head"])
        # The header box is the column width; Start and Minutes labels follow.
        self.assertEqual(head, [str(v["col"]), "50", "44"])
        self.assertEqual(v["col"], 50 + 44 + 8 + 24 + 3 * 4)
        for n in (1, 4):
            w = widths(v["cells"][str(n)])
            # Each break line: start box, minutes box, the m, the ✕.
            self.assertEqual(w, ["50", "44", "8", "24"] * n, n)
            self.assertEqual(v["cells"][str(n)].count("gap:4px"), n)
        self.assertNotIn("ct-bs-", v["cells"]["0"])
        self.assertIn("+ break", v["cells"]["0"])

    def test_the_breaks_cell_is_a_fixed_width_and_its_text_lines_wrap(self):
        g = H.extract("renderCallTimesGrid")
        self.assertIn("<div style=\"width:'+CT_BRK_COL_W+'px\">", g)
        self.assertNotIn("ct-brkout-'+uid+'\" style=\"font-size:10px;color:var(--muted);padding-top:2px;white-space:nowrap", g)
        v = grid("""
var c = crew(1, {break:'00:30:00', break_night:'00:30:00'});
console.log(JSON.stringify({html: _ctBreaksHtml(c, '')}));
""")
        line = v["html"][:v["html"].index("Day ")]
        self.assertNotIn("nowrap", line)

    def test_a_row_with_stored_lengths_shows_them_with_no_start(self):
        v = grid("""
var c = crew(1, {break:'00:30:00', break_night:'00:30:00'});
console.log(JSON.stringify({brk: c._brk, html: _ctBreaksHtml(c, ''), row: _ctRowBreaks(c)}));
""")
        self.assertIsNone(v["brk"])
        self.assertIn("Day 0:30 · Night 0:30 (no start recorded)", v["html"])
        self.assertEqual(v["row"]["breaks"], None)
        self.assertEqual(v["row"]["legacy"], {"break": "00:30", "break_night": "00:30"})

    def test_adding_a_break_replaces_stored_lengths_and_removing_it_restores_them(self):
        v = grid("""
_ctState = {locked:false, crew:[crew(1, {break:'00:30:00'})]};
var c = _ctState.crew[0];
ctBreakAdd(1);
var after = c._brk === null ? null : c._brk.length;
ctBreakDel(1, 0);
var back = c._brk;
ctBreakClearLengths(1);
console.log(JSON.stringify({after: after, back: back, cleared: c._brk}));
""")
        self.assertEqual(v["after"], 1)
        self.assertIsNone(v["back"])
        self.assertEqual(v["cleared"], [])

    def test_save_shape_skips_blank_breaks_and_reports_bad_ones(self):
        v = grid("""
var c = crew(1); c._brk = [{start:'', mins:''}, {start:'1950', mins:'30'}, {start:'x', mins:'3o'}];
drawBoxes(c);
console.log(JSON.stringify(_ctRowBreaks(c)));
""")
        self.assertEqual(v["breaks"], [{"start": "19:50", "mins": 30}])
        self.assertEqual(len(v["bad"]), 2)

    def test_fill_down_copies_the_whole_list(self):
        v = grid("""
_ctState = {locked:false, crew:[crew(1), crew(2), crew(3, {status:6}), crew(4, {break:'00:30:00'})]};
var top = _ctState.crew[0];
top._brk = [{start:'12:00', mins:'30'}, {start:'1950', mins:'30'}]; drawBoxes(top);
ctFillDown('breaks');
console.log(JSON.stringify(_ctState.crew.map(function(c){ return c._brk; })));
""")
        lst = [{"start": "12:00", "mins": "30"}, {"start": "19:50", "mins": "30"}]
        self.assertEqual(v[0], lst)
        self.assertEqual(v[1], lst)
        self.assertEqual(v[2], [])             # declined: not filled
        self.assertEqual(v[3], lst)            # stored lengths replaced

    def test_fill_down_lists_are_copies_not_shared(self):
        v = grid("""
_ctState = {locked:false, crew:[crew(1), crew(2)]};
_ctState.crew[0]._brk = [{start:'12:00', mins:'30'}]; drawBoxes(_ctState.crew[0]);
ctFillDown('breaks');
_ctState.crew[1]._brk[0].mins = '45';
console.log(JSON.stringify(_ctState.crew[0]._brk[0].mins));
""")
        self.assertEqual(v, "30")

    def _prefill(self, sub):
        return grid("""
var DATA = %s;
var fetch = function(){ return Promise.resolve({json: function(){ return Promise.resolve(DATA); }}); };
_ctState = {locked:false, callId:90011, restoredFor:{}, crew:[crew(1)]};
_ctLoadSubmissions().then(function(){
  var c = _ctState.crew[0];
  console.log(JSON.stringify({brk: c._brk, pre: !!c._prefilled, on: c.on}));
});
""" % json.dumps({"crew": [{"user_id": 1, "submission": sub}], "no_shows": []}))

    def test_prefill_fills_breaks_from_a_submission(self):
        v = self._prefill({"id": 5, "on_time": "08:00", "off_time": "23:00", "no_show": False,
                           "breaks": [{"start_time": "12:00:00", "start_next_day": 0, "duration_mins": 30},
                                      {"start_time": "19:50", "start_next_day": 0, "duration_mins": 30}]})
        self.assertTrue(v["pre"])
        self.assertEqual(v["brk"], [{"start": "12:00", "mins": "30"}, {"start": "19:50", "mins": "30"}])

    def test_a_no_show_submission_never_prefills_breaks(self):
        v = self._prefill({"id": 6, "on_time": "", "off_time": "", "no_show": True,
                           "breaks": [{"start_time": "12:00", "duration_mins": 30}]})
        self.assertFalse(v["pre"])
        self.assertEqual(v["brk"], [])

    def test_the_unsaved_guard_sees_a_break_change(self):
        v = grid("""
_ctState = {locked:false, crew:[crew(1)]};
var c = _ctState.crew[0];
c._brk = [{start:'12:00', mins:'30'}]; drawBoxes(c);
var a = _ctGridState();
_el('ct-bm-1-0').value = '45';
var b = _ctGridState();
_el('ct-bm-1-0').value = '30';
c._brk.push({start:'', mins:''}); drawBoxes(c);
var d = _ctGridState();
console.log(JSON.stringify({minsChange: a !== b, addChange: a !== d}));
""")
        self.assertTrue(v["minsChange"])
        self.assertTrue(v["addChange"])

    def test_the_unsaved_guard_sees_stored_lengths_cleared(self):
        v = grid("""
_ctState = {locked:false, crew:[crew(1, {break:'00:30:00'})]};
var a = _ctGridState();
ctBreakClearLengths(1);
console.log(JSON.stringify(a !== _ctGridState()));
""")
        self.assertTrue(v)

    def test_what_was_written_is_shown_under_the_cell(self):
        v = grid("""
_el('ct-brkout-1'); _el('ct-brkout-2');
_ctShowWritten({rows:[{user_id:1, ok:true}, {user_id:2, ok:false}],
                breaks_written:{'1':{break:'00:40', break_night:'00:20'}, '2':{break:'00:30', break_night:'00:00'}}});
console.log(JSON.stringify([_els['ct-brkout-1'].textContent, _els['ct-brkout-2'].textContent]));
""")
        self.assertEqual(v, ["→ day 0:40 · night 0:20", ""])


# ── the grid's dialog width ─────────────────────────────────────────────────

WIDTH_PRELUDE = "\n".join(l for l in H.page().splitlines() if l.startswith("var ENTITY_MODAL_W")) + r"""
var CT_TITLE = 'View / Enter Times';
_el('entity-modal'); _el('entity-modal-panel'); _el('entity-modal-title'); _el('entity-modal-sub');
_el('entity-modal-body'); _el('entity-modal-actions');
var _entityStack = [], _ctState = null;
function W(){ return _els['entity-modal-panel'].style.width; }
function entityStackPush(){}
function entityLeave(fn){ fn(); }
function callNavRender(){} function callNavHide(){} function entityRenderTrail(){} function goatHarryStop(){}
function entityBtn(){ return ''; }
// A load that fails takes the short path: the width is set before the fetch.
async function fetch(){ return { json: async function(){ return {error: 'test'}; } }; }
// The call dialog as it is: a fresh shell, then its own width.
function openCallDialog(){ openEntityModal(); entityModalWidth(ENTITY_MODAL_W_CALL); }
"""


def width_js(js):
    src = (H.DOM_PRELUDE + WIDTH_PRELUDE
           + H.extract("entityModalWidth", "openEntityModal", "closeEntityModal",
                       "_ctRestoreWidth", "ctClose", "ctBackToCall", "openCallTimes")
           + "\n(async function(){\n" + js + "\n})();")
    return H.run(src)


@unittest.skipUnless(H.NODE, "node not installed")
class GridWidth(unittest.TestCase):

    def test_the_grid_is_wider_than_the_call_dialog(self):
        self.assertIn("var ENTITY_MODAL_W_TIMES = 824;", H.page())
        self.assertIn("entityModalWidth(ENTITY_MODAL_W_TIMES);", H.extract("openCallTimes"))

    def test_the_width_is_restored_however_the_grid_goes(self):
        v = width_js("""
var out = {};
openCallDialog(); out.call = W();
await openCallTimes(1, 2); out.grid = W();
ctClose(); out.close = W();
await openCallTimes(1, 2);
_ctState = {bookingId: 1, callId: 2}; ctBackToCall(); out.back = W();
await openCallTimes(1, 2);
closeEntityModal(); out.esc = W();                      // ✕, Esc, backdrop
await openCallTimes(1, 2);
openCallDialog(); out.nav = W();                        // Prev/Next or the trail to a call view
await openCallTimes(1, 2);
openEntityModal(); entityModalWidth(ENTITY_MODAL_W_INVOICE); out.other = W();
closeEntityModal(); out.otherClosed = W();              // the grid's restore never touches another view
console.log(JSON.stringify(out));
""")
        self.assertEqual(v["call"], "680px")
        self.assertEqual(v["grid"], "824px")
        self.assertEqual(v["close"], "560px")
        self.assertEqual(v["back"], "680px")
        self.assertEqual(v["esc"], "560px")
        self.assertEqual(v["nav"], "680px")
        self.assertEqual(v["other"], "1000px")
        self.assertEqual(v["otherClosed"], "1000px")


if __name__ == "__main__":
    unittest.main()
