"""Import Times: the Write button after a write, and Select all / Deselect all
for the calls (5.139.3).

After a clean write the button reads "✓ Times written" and is disabled; after a
partial write it reads "Write again" and stays live; changing a tick puts it back
to "Write N times". The result is drawn at the top (#ti-result) and beside the
button (#ti-result-bar) from the one string. Runs the page's own
renderTimesheetImportPreview / writeTimesImport / tick handlers under node, with
the review's helper blocks stubbed out and fetch faked. Made-up data only."""

import unittest

import js_harness as H


JS = H.DOM_PRELUDE + H.extract(
    "entityBtn", "tiCallLabel",
    "_tiRowOn", "_tiCallRows", "_tiNsOn", "_tiNsRows", "_tiAddedOn", "_tiAddedRows",
    "renderTimesheetImportPreview", "writeTimesImport",
    "tiToggleCall", "tiToggleRow", "tiToggleNs", "tiToggleAdded",
    "_tiCallTickable", "_tiSelectAllLine", "tiSelectAllCalls", "tiDeselectAllCalls",
) + r"""
['entity-modal-title', 'entity-modal-body', 'entity-modal-actions'].forEach(_el);
const _get = document.getElementById;
// Ids written by the render only exist once the render has put them in the page.
document.getElementById = function(id){
  if(id === 'ti-result' || id === 'ti-write-btn'){
    const html = _els['entity-modal-body'].innerHTML + _els['entity-modal-actions'].innerHTML;
    return html.indexOf('id="' + id + '"') >= 0 ? _el(id) : null;
  }
  return _get(id);
};
function _blank(){ return ''; }
var _tiIsConfirmed = function(m){ return Number(m.status) === 1; };
var _tiPromoPending = function(){ return false; };
var _tiStatusChip = _blank, _tiFlagChips = _blank, _tiAbsentExtra = _blank;
var _tiNsBlock = _blank, _tiAddedBlock = _blank, _tiMovedBlock = _blank, _tiCheckinCardNotes = _blank;
var _tiCheckinBlock = _blank, _tiDuplicateBlock = _blank, _tiNeedsCallBlock = _blank;
var _tiCancelledBlock = _blank, _tiRecoveredBlock = _blank;
function _tiRowTimes(m){ return m.on + '-' + m.off; }
function _tiNsName(n){ return n.name; }
var _told = [];
function goatTell(t, b){ _told.push(t); }

function row(uid, status){
  return {user_id: uid, name: 'Test Person ' + uid, status: status, on: '08:00', off: '12:00',
          break: '00:00', break_night: '00:00', late: false, note: ''};
}
function fresh(){
  _tiState = {bookingId: 11, source: 'gsheet', manual: {}, file: null, written: null,
              rowOff: {}, rowOnHeld: {}, rowOnAdded: {}, nsPick: {},
              include: {501: true},
              data: {calls: [{call_id: 501, call_name: 'Load in', call_time: '', tab_name: 'Load in',
                              map_by: 'call_id', matched: [row(1, 1), row(2, 1), row(3, 0)],
                              unmatched: [], skipped: [], no_show: [], checkin_added: []}]}};
  _tiState.rowOff['501:3'] = true;   // the unconfirmed row starts unticked
  renderTimesheetImportPreview();
}
// Each times POST answers per row; uids in `refuse` come back not ok.
var refuse = [];
var posts = 0;
function fetch(url, opts){
  posts++;
  const body = JSON.parse(opts.body);
  const rows = (body.rows || []).map(function(r){
    return refuse.indexOf(r.user_id) >= 0 ? {user_id: r.user_id, ok: false, error: 'refused'} : {user_id: r.user_id, ok: true};
  });
  return Promise.resolve({status: 200, json: function(){ return Promise.resolve({rows: rows}); }});
}
// Three calls: 501 (two confirmed rows + an amber one, ticked), 502 (one row,
// unticked), 503 (nothing to write: its box is disabled).
function many(){
  fresh();
  _tiState.data.calls.push(
    {call_id: 502, call_name: 'Show', call_time: '', tab_name: 'Show', map_by: 'call_id',
     matched: [row(4, 1)], unmatched: [], skipped: [], no_show: [], checkin_added: []},
    {call_id: 503, call_name: 'Pack out', call_time: '', tab_name: 'Pack out', map_by: 'call_id',
     matched: [], unmatched: [], skipped: [], no_show: [{user_id: 5, name: 'x', markable: false}], checkin_added: []});
  _tiState.include[502] = false;
  renderTimesheetImportPreview();
}
function line(){
  const m = _els['entity-modal-body'].innerHTML.match(/<div id="ti-select-all"[^>]*>(.*?)<\/div>/);
  if(!m) return null;
  return {sel: /onclick="tiSelectAllCalls\(\)/.test(m[1]), desel: /onclick="tiDeselectAllCalls\(\)/.test(m[1]),
          count: (m[1].match(/(\d+ of \d+ calls? selected)/) || [])[1]};
}
function snap(){
  const acts = _els['entity-modal-actions'].innerHTML;
  const btn = (acts.match(/<button id="ti-write-btn"[^>]*>([^<]*)<\/button>/) || []);
  const top = (_els['entity-modal-body'].innerHTML.match(/<div id="ti-result"[^>]*>(.*?)<\/div>/) || [])[1] || '';
  const bar = (acts.match(/<span id="ti-result-bar"[^>]*>(.*?)<\/span>/) || [])[1];
  return {label: btn[1], disabled: /^<button id="ti-write-btn"\s+disabled/.test(btn[0] || ''),
          top: top, bar: bar === undefined ? null : bar, written: _tiState.written};
}
var _tiState;
"""


def run(script):
    return H.run(JS + "(async function(){\n" + script + "\n})();")


@unittest.skipUnless(H.NODE, "node not installed")
class WriteButton(unittest.TestCase):

    def test_before_a_write_the_button_offers_the_selection(self):
        out = run("fresh(); console.log(JSON.stringify(snap()));")
        self.assertEqual(out["label"], "Write 2 times")
        self.assertFalse(out["disabled"])
        self.assertIsNone(out["bar"])
        self.assertEqual(out["top"], "")
        self.assertIsNone(out["written"])

    def test_a_clean_write_spends_the_button_and_shows_the_result_beside_it(self):
        out = run("fresh(); await writeTimesImport(); console.log(JSON.stringify(snap()));")
        self.assertEqual(out["label"], "✓ Times written")
        self.assertTrue(out["disabled"])
        self.assertTrue(out["written"]["ok"])
        self.assertIn("Wrote times for 2 crew across 1 call.", out["top"])
        self.assertEqual(out["bar"], out["top"])           # one string, both places

    def test_changing_a_tick_brings_the_write_button_back(self):
        out = run("""fresh(); await writeTimesImport();
tiToggleRow(501, 3, {checked: true});
const a = snap();
await writeTimesImport();
console.log(JSON.stringify([a, snap()]));""")
        self.assertEqual(out[0]["label"], "Write 3 times")
        self.assertFalse(out[0]["disabled"])
        self.assertIsNone(out[0]["bar"])
        self.assertEqual(out[0]["top"], "")
        self.assertEqual(out[1]["label"], "✓ Times written")

    def test_every_tick_handler_clears_the_result(self):
        out = run("""fresh();
const seen = [];
const ticks = [
  function(){ tiToggleCall(501, {checked: true}); },
  function(){ tiToggleRow(501, 1, {checked: true}); },
  function(){ tiToggleNs(501, 1, {checked: false}); },
  function(){ tiToggleAdded(501, 9, {checked: false}); },
];
for(const t of ticks){
  _tiState.written = {ok: true, text: 'x'};
  t();
  seen.push(_tiState.written);
}
console.log(JSON.stringify(seen));""")
        self.assertEqual(out, [None, None, None, None])

    def test_a_refused_row_leaves_write_again_live_and_red(self):
        out = run("refuse = [2]; fresh(); await writeTimesImport(); console.log(JSON.stringify(snap()));")
        self.assertEqual(out["label"], "Write again")
        self.assertFalse(out["disabled"])
        self.assertFalse(out["written"]["ok"])
        self.assertIn("Not written (1): Test Person 2: refused", out["top"])
        # The detail stays at the top; beside the button, only the first line.
        self.assertEqual(out["bar"], out["top"].split("<br>")[0])
        self.assertNotIn("Not written", out["bar"])

    def test_write_again_then_clean_write_ends_spent(self):
        out = run("""refuse = [2]; fresh(); await writeTimesImport();
refuse = []; await writeTimesImport();
console.log(JSON.stringify(snap()));""")
        self.assertEqual(out["label"], "✓ Times written")
        self.assertTrue(out["disabled"])

    def test_a_review_replaced_during_the_write_is_not_painted_over(self):
        out = run("""fresh();
const p = writeTimesImport();
const old = _tiState;
fresh();                                  // ↻ Choose another while the write runs
await p;
console.log(JSON.stringify([old.written.ok, snap().label, _tiState.written]));""")
        self.assertEqual(out, [True, "Write 2 times", None])



@unittest.skipUnless(H.NODE, "node not installed")
class SelectAll(unittest.TestCase):

    def test_the_line_counts_only_live_calls(self):
        out = run("many(); console.log(JSON.stringify([line(), snap().label]));")
        self.assertEqual(out[0], {"sel": True, "desel": True, "count": "1 of 2 calls selected"})
        self.assertEqual(out[1], "Write 2 times")

    def test_select_all_ticks_only_live_calls_and_no_rows(self):
        out = run("""many(); tiSelectAllCalls();
console.log(JSON.stringify([_tiState.include, _tiState.rowOff, line(), snap().label]));""")
        self.assertEqual(out[0], {"501": True, "502": True})   # 503's box is dead: left unticked
        self.assertEqual(out[1], {"501:3": True})             # the amber row stays off
        self.assertEqual(out[2], {"sel": False, "desel": True, "count": "2 of 2 calls selected"})
        self.assertEqual(out[3], "Write 3 times")

    def test_deselect_all_unticks_every_call_and_no_rows(self):
        out = run("""many(); tiSelectAllCalls(); tiDeselectAllCalls();
console.log(JSON.stringify([_tiState.include, _tiState.rowOff, line(), snap().label]));""")
        self.assertEqual(out[0], {"501": False, "502": False, "503": False})
        self.assertEqual(out[1], {"501:3": True})
        self.assertEqual(out[2], {"sel": True, "desel": False, "count": "0 of 2 calls selected"})
        self.assertEqual(out[3], "Write 0 times")

    def test_either_link_after_a_clean_write_brings_the_write_button_back(self):
        out = run("""many(); await writeTimesImport();
const a = snap().label;
tiDeselectAllCalls();
const b = snap();
await writeTimesImport();       // nothing selected
tiSelectAllCalls();
console.log(JSON.stringify([a, b.label, b.disabled, b.written, snap().label]));""")
        self.assertEqual(out, ["✓ Times written", "Write 0 times", False, None, "Write 3 times"])

    def test_no_cards_no_line(self):
        out = run("""fresh(); _tiState.data.calls = []; renderTimesheetImportPreview();
console.log(JSON.stringify(line()));""")
        self.assertIsNone(out)

    def test_card_box_uses_the_same_test(self):
        out = run("""many();
const html = _els['entity-modal-body'].innerHTML;
const boxes = html.match(/<input type="checkbox"[^>]*tiToggleCall\((\d+)[^>]*>/g)
  .map(function(b){ return [b.match(/tiToggleCall\((\d+)/)[1], / disabled/.test(b)]; });
console.log(JSON.stringify(boxes));""")
        self.assertEqual(out, [["501", False], ["502", False], ["503", True]])


if __name__ == "__main__":
    unittest.main()
