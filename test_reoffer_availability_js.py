"""Booked elsewhere / Unavailable on the Call dialog's Booked Crew tab
(DESIGN-reoffer-availability v0.2, BRIEF-reoffer-availability + addendum 1).

Runs the page's own functions under node (js_harness). Skips when node isn't
installed. Every function named below is new or changed for this work, so the
file fails against an unpatched index.html (extract() raises on the first
missing name).

What is covered:
  1. the chip: which text, when there is none, what the tooltip lists
  2. 24-hour times in Melbourne, and an entity-encoded name decoded once
  3. the Hide filter: hides chipped rows, survives an in-place status change,
     is carried across a self-reload, is off on a fresh open, and (addendum
     A3) stops hiding a row whose live status has left the checked set
  4. the re-offer prompt: locked warning from the dry run, can-still-accept
     warning, fallback to the row's own lists, buttons never changed
  5. Left standby -> Unconfirmed gets the same warning

Test data is made up.
"""

import re
import unittest
from datetime import datetime, timezone

import js_harness as H

FUNCS = H.extract(
    # new
    "availStatusChecked", "availWhenPart", "availWhen", "availabilityReasons",
    "availabilityLineText", "availabilityLines", "availabilityChip",
    "availabilityOpen", "entityOpenCallFromCall", "callCrewItemFlagged",
    "callCrewAvailSync", "callCrewAvailToggle", "reofferAvailLists",
    "reofferAvailWarnHtml",
    # changed
    "callCrewChipsRender", "callCrewViewApply", "changeCrewStatus",
    "reofferDeclinedFlow",
    # as they are
    "_callCrewItems", "callCrewFilter", "callCrewDisplayName", "crewStatusInt",
    "fmtStamp24", "reofferWhen", "reofferRefusalText", "goatStatusLabel",
    "entityTabsState", "entityTabsCarry", "entityTabsPick",
) if H.NODE else ""


def _decl(name, open_c, close_c):
    """Lift a `var NAME = <literal>;` out of index.html (one source of truth)."""
    src = H.page()
    i = src.index("var %s = %s" % (name, open_c))
    j = src.index("%s;" % close_c, i)
    return src[i:j + 2]


CONSTS = "\n".join([
    _decl("CREW_WITHDRAWN_WORDS", "{", "}"),
    _decl("GOAT_STATUS_LABEL", "{", "}"),
    _decl("CALL_CREW_CHIPS", "[", "]"),
    _decl("CALL_CREW_ORDERS", "[", "]"),
]) if H.NODE else ""


def _mel(y, mo, d, h, mi=0):
    """Unix for a Melbourne wall-clock time in December 2026 (AEDT, UTC+11)."""
    return int(datetime(y, mo, d, h, mi, tzinfo=timezone.utc).timestamp()) - 11 * 3600


# Saturday 5 December 2026.
A_START, A_END = _mel(2026, 12, 5, 9), _mel(2026, 12, 5, 13)      # 09:00-13:00
C_START, C_END = _mel(2026, 12, 5, 13), _mel(2026, 12, 5, 17)     # 13:00-17:00
U_START, U_END = _mel(2026, 12, 5, 8), _mel(2026, 12, 5, 18)      # 08:00-18:00

BUSY_A = ("{call_id: 55502, booking_id: 12221, call_name: 'SX Load In',"
          " booking_name: 'Test Show', start_unix: %d, end_unix: %d}" % (A_START, A_END))
BUSY_C = ("{call_id: 55503, booking_id: 12221, call_name: 'Load Out',"
          " booking_name: 'Test Show', start_unix: %d, end_unix: %d}" % (C_START, C_END))
UNAV = "{start_unix: %d, end_unix: %d, title: 'Dentist'}" % (U_START, U_END)

# A real single-pass decoder in place of the harness's identity stub, so
# "decoded once" means something. Everything else the functions touch is
# recorded, not performed.
PRELUDE = r"""
function decodeEntities(s){
  if(s == null) return '';
  return String(s).replace(/&(amp|lt|gt|quot|#39);/g, function(m, k){
    return {amp:'&', lt:'<', gt:'>', quot:'"', '#39':"'"}[k];
  });
}
var _shown = [], _alerted = [], _opened = [], _pushed = [], _posts = [];
var _answer = 'cancel';
var _preview = {ok: true, dry_run: true, calls: [], responded_at: null};
var _statusReply = {ok: true};
window._cohort = 'admin';
window.fetch = function(u, o){
  var body = {};
  try{ body = JSON.parse((o && o.body) || '{}'); }catch(e){}
  _posts.push({url: u, body: body});
  var j = /\/reoffer$/.test(u) ? _preview : _statusReply;
  return Promise.resolve({ ok: true, status: 200, json: function(){ return Promise.resolve(j); } });
};
var fetch = window.fetch;
function goatChoice(spec){ _shown.push(spec); return Promise.resolve(_answer); }
function openCallDialog(b, c){ _opened.push([String(b), String(c)]); }
function entityStackPush(key, label, reopen){ _pushed.push([key, label]); }
function goatInfoToast(m){ }
function alert(m){ _alerted.push(m); }
function crewStatusColors(){ return ['#111', '#222']; }
function refreshCallCrewSummary(){ }
function entityTabsEl(){ return window._tabsEl || null; }
function entityScrollEl(){ return null; }

function _sel(attrs, item){
  return { disabled: false, value: '', style: {}, _a: attrs,
           getAttribute: function(k){ return this._a.hasOwnProperty(k) ? this._a[k] : null; },
           setAttribute: function(k, v){ this._a[k] = String(v); },
           removeAttribute: function(k){ delete this._a[k]; },
           closest: function(){ return item || null; } };
}
function _item(status, avail, idx){
  var a = {'data-status': String(status), 'data-name': 'name'+idx, 'data-idx': String(idx)};
  if(avail) a['data-avail'] = '1';
  var chip = avail ? {style: {}} : null;
  return { _a: a, _chip: chip, style: {},
           getAttribute: function(k){ return a.hasOwnProperty(k) ? a[k] : null; },
           setAttribute: function(k, v){ a[k] = String(v); },
           querySelector: function(s){ return s === '.cc-avail' ? chip : null; } };
}
function _mount(items){
  _els['cc-list-55501']  = { appendChild: function(){}, querySelectorAll: function(){ return items; } };
  _els['cc-chips-55501'] = { innerHTML: '' };
  window._callCrewView = { key: 'call:12220:55501', callId: '55501',
                           view: { filter: 'all', order: 'status', hideAvail: false } };
}
function _ask(prev, attrs, done){
  var sel = _sel(attrs);
  reofferDeclinedFlow('12220', '55501', 4211, sel, prev).then(function(r){
    done({html: _shown.length ? _shown[0].html : '',
          buttons: _shown.length ? _shown[0].buttons : [], result: r});
  });
}
"""

BASE = (H.DOM_PRELUDE + CONSTS + FUNCS + PRELUDE) if H.NODE else ""


def run(js):
    return H.run(BASE + js)


@unittest.skipUnless(H.NODE, "node not installed")
class ChipTests(unittest.TestCase):

    def _chip(self, crew):
        return run("console.log(JSON.stringify({html: availabilityChip(%s, '55501')}));" % crew)["html"]

    def test_busy_only_reads_booked_elsewhere(self):
        html = self._chip("{id: 4211, status: 'declined', busy_elsewhere: [%s], unavailable: []}" % BUSY_A)
        self.assertIn(">Booked elsewhere</span>", html)
        self.assertIn("Confirmed: SX Load In", html)
        self.assertNotIn("Unavailable:", html)

    def test_unavailable_only_reads_unavailable(self):
        html = self._chip("{id: 4211, status: 'noresponse', busy_elsewhere: [], unavailable: [%s]}" % UNAV)
        self.assertIn(">Unavailable</span>", html)
        self.assertIn("Unavailable: Sat 08:00–18:00 · Dentist", html)

    def test_both_reads_booked_elsewhere_and_lists_both_booked_first(self):
        html = self._chip("{id: 4211, status: 'declined', busy_elsewhere: [%s], unavailable: [%s]}"
                          % (BUSY_A, UNAV))
        self.assertIn(">Booked elsewhere</span>", html)
        self.assertLess(html.index("Confirmed:"), html.index("Unavailable:"))

    def test_empty_lists_draw_nothing(self):
        self.assertEqual(self._chip("{id: 4211, status: 'declined', busy_elsewhere: [], unavailable: []}"), "")

    def test_null_lists_draw_nothing(self):
        """null is "unknown" (a failed lookup, or old PHP). Never "free", and
        never a chip."""
        self.assertEqual(self._chip("{id: 4211, status: 'declined', busy_elsewhere: null, unavailable: null}"), "")
        self.assertEqual(self._chip("{id: 4211, status: 'declined'}"), "")

    def test_one_null_list_does_not_hide_the_other(self):
        html = self._chip("{id: 4211, status: 'declined', busy_elsewhere: null, unavailable: [%s]}" % UNAV)
        self.assertIn(">Unavailable</span>", html)

    def test_checked_statuses_only(self):
        """0, 1, 6, 10 and 13 get a chip; Confirmed and Backup never do, even
        if lists somehow arrive on them."""
        for label in ("unconfirmed", "sent", "declined", "noresponse", "leftstandby"):
            self.assertNotEqual(
                self._chip("{id: 1, status: '%s', busy_elsewhere: [%s]}" % (label, BUSY_A)), "", label)
        for label in ("confirmed", "backup", "cancelled", "noshow", "moved", "withdrawn", "notdelivered"):
            self.assertEqual(
                self._chip("{id: 1, status: '%s', busy_elsewhere: [%s]}" % (label, BUSY_A)), "", label)

    def test_tooltip_is_24_hour_with_the_call_number(self):
        html = self._chip("{id: 4211, status: 'declined', busy_elsewhere: [%s], unavailable: []}" % BUSY_C)
        self.assertIn("Confirmed: Load Out · Test Show · Sat 13:00–17:00 (#55503)", html)
        self.assertNotRegex(html, r"(?i)\b(am|pm)\b")

    def test_reasons_are_in_start_order(self):
        html = self._chip("{id: 4211, status: 'declined', busy_elsewhere: [%s, %s]}" % (BUSY_C, BUSY_A))
        self.assertLess(html.index("SX Load In"), html.index("Load Out"))

    def test_an_entity_encoded_name_decodes_once(self):
        out = run(r"""
        var o = {call_id: 55502, booking_id: 12221, call_name: 'SX &amp; VX Load In',
                 booking_name: 'Bump &amp;amp; Run', start_unix: %d, end_unix: %d};
        console.log(JSON.stringify({
          text: availabilityLineText('busy', o),
          html: availabilityChip({id: 4211, status: 'declined', busy_elsewhere: [o]}, '55501')}));
        """ % (A_START, A_END))
        self.assertIn("SX & VX Load In", out["text"])
        self.assertIn("Bump &amp; Run", out["text"])       # decoded once, not twice
        self.assertIn("SX &amp; VX Load In", out["html"])   # then escaped once
        self.assertNotIn("<", out["html"].split("title=\"")[1].split("\"")[0])

    def test_markup_in_a_title_is_escaped(self):
        html = self._chip("{id: 4211, status: 'declined', unavailable: "
                          "[{start_unix: %d, end_unix: %d, title: '<img src=x onerror=1>'}]}" % (U_START, U_END))
        self.assertNotIn("<img", html)
        self.assertIn("&lt;img", html)

    def test_a_span_over_midnight_names_both_days(self):
        out = run("console.log(JSON.stringify({w: availWhen(%d, %d)}));"
                  % (_mel(2026, 12, 5, 22), _mel(2026, 12, 6, 6)))
        self.assertEqual(out["w"], "Sat 5 Dec 22:00–Sun 6 Dec 06:00")


@unittest.skipUnless(H.NODE, "node not installed")
class ChipClickTests(unittest.TestCase):

    CTX = r"""
    window._callAddCtx = {bookingId: '12220', callId: '55501', crew: [
      {id: 4211, status: 'declined', firstname: 'Joe', lastname: 'Blow',
       busy_elsewhere: [%s], unavailable: [%s]}]};
    """ % (BUSY_A, UNAV)

    def test_admin_can_open_the_clashing_call_with_a_way_back(self):
        out = run(self.CTX + r"""
        _answer = 'open:0';
        availabilityOpen('55501', 4211).then(function(){
          console.log(JSON.stringify({shown: _shown[0], opened: _opened, pushed: _pushed, posts: _posts}));
        });
        """)
        self.assertIn("Confirmed: SX Load In", out["shown"]["html"])
        self.assertIn("Unavailable: Sat 08:00", out["shown"]["html"])
        self.assertEqual(out["shown"]["buttons"][0]["label"], "Open SX Load In (#55502)")
        self.assertEqual(out["pushed"], [["call:12220:55501", "call"]])
        self.assertEqual(out["opened"], [["12221", "55502"]])
        self.assertEqual(out["posts"], [], "opening a clash must write nothing")

    def test_other_cohorts_get_the_lines_and_no_open_button(self):
        out = run(self.CTX + r"""
        window._cohort = 'operations';
        availabilityOpen('55501', 4211).then(function(){
          console.log(JSON.stringify({shown: _shown[0], opened: _opened}));
        });
        """)
        self.assertEqual([b["label"] for b in out["shown"]["buttons"]], ["Close"])
        self.assertIn("Confirmed: SX Load In", out["shown"]["html"])
        self.assertEqual(out["opened"], [])


@unittest.skipUnless(H.NODE, "node not installed")
class FilterTests(unittest.TestCase):

    def test_the_filter_hides_chipped_rows_only(self):
        out = run(r"""
        var x = _item(6, true, 0), y = _item(6, false, 1), z = _item(5, false, 2);
        _mount([x, y, z]);
        callCrewViewApply('55501');
        var before = [x.style.display, y.style.display, z.style.display];
        callCrewAvailToggle('55501');
        console.log(JSON.stringify({before: before,
          after: [x.style.display, y.style.display, z.style.display],
          chips: _els['cc-chips-55501'].innerHTML}));
        """)
        self.assertEqual(out["before"], ["", "", ""])
        self.assertEqual(out["after"], ["none", "", ""])
        self.assertIn("Hide booked elsewhere / unavailable", out["chips"])
        self.assertRegex(out["chips"], r'class="cc-chip on"[^>]*callCrewAvailToggle')
        # the status chips still count every row
        self.assertIn("All<b>3</b>", out["chips"])
        self.assertIn("Declined<b>2</b>", out["chips"])

    def test_no_control_when_nothing_is_flagged(self):
        out = run(r"""
        _mount([_item(6, false, 0), _item(5, false, 1)]);
        callCrewViewApply('55501');
        console.log(JSON.stringify({chips: _els['cc-chips-55501'].innerHTML}));
        """)
        self.assertNotIn("Hide booked elsewhere", out["chips"])

    def test_it_combines_with_a_status_chip(self):
        out = run(r"""
        var x = _item(6, true, 0), y = _item(6, false, 1), z = _item(10, true, 2);
        _mount([x, y, z]);
        callCrewAvailToggle('55501');
        callCrewFilter('55501', '6');
        console.log(JSON.stringify({shown: [x.style.display, y.style.display, z.style.display]}));
        """)
        self.assertEqual(out["shown"], ["none", "", "none"])

    def test_it_survives_a_status_change_on_another_row(self):
        """changeCrewStatus patches the row in place and redraws the chips.
        The filter stays on and the hidden row stays hidden."""
        out = run(r"""
        var x = _item(6, true, 0), y = _item(6, false, 1);
        _mount([x, y]);
        callCrewAvailToggle('55501');
        var sel = _sel({'data-prev': '6'}, y); sel.value = '7';
        changeCrewStatus('12220', '55501', 4212, sel).then(function(){
          console.log(JSON.stringify({x: x.style.display, y: y.getAttribute('data-status'),
            on: window._callCrewView.view.hideAvail, chips: _els['cc-chips-55501'].innerHTML,
            alerted: _alerted}));
        });
        """)
        self.assertEqual(out["alerted"], [])
        self.assertEqual(out["y"], "7")
        self.assertEqual(out["x"], "none")
        self.assertTrue(out["on"])
        self.assertRegex(out["chips"], r'class="cc-chip on"[^>]*callCrewAvailToggle')

    def test_a_row_that_leaves_the_checked_statuses_loses_its_chip_and_is_not_hidden(self):
        """Addendum A3. Declined -> Confirmed in place: the chip goes, and the
        Hide filter, which reads the same live test, no longer hides the row."""
        out = run(r"""
        var x = _item(6, true, 0), y = _item(6, true, 1);
        _mount([x, y]);
        callCrewViewApply('55501');
        var sel = _sel({'data-prev': '6'}, x); sel.value = '5';
        changeCrewStatus('12220', '55501', 4211, sel).then(function(){
          var chipAfter = x._chip.style.display;
          callCrewAvailToggle('55501');
          console.log(JSON.stringify({chip: chipAfter, flagged: callCrewItemFlagged(x),
            x: x.style.display, y: y.style.display, yChip: y._chip.style.display || '',
            chips: _els['cc-chips-55501'].innerHTML}));
        });
        """)
        self.assertEqual(out["chip"], "none")
        self.assertFalse(out["flagged"])
        self.assertEqual(out["x"], "", "a row with no chip must not be hidden by the filter")
        self.assertEqual(out["y"], "none")
        self.assertEqual(out["yChip"], "")
        self.assertIn("Hide booked elsewhere / unavailable<b>1</b>", out["chips"])

    def test_the_chip_comes_back_if_the_row_returns_to_a_checked_status(self):
        out = run(r"""
        var x = _item(6, true, 0);
        x.setAttribute('data-status', '5'); callCrewAvailSync(x);
        var gone = x._chip.style.display;
        x.setAttribute('data-status', '0'); callCrewAvailSync(x);
        console.log(JSON.stringify({gone: gone, back: x._chip.style.display}));
        """)
        self.assertEqual(out["gone"], "none")
        self.assertEqual(out["back"], "")

    def test_the_filter_is_carried_across_a_self_reload(self):
        """A reload (openCallDialog on the same call) carries the view, and
        with it hideAvail, exactly as it carries filter and order."""
        out = run(r"""
        _els['entity-modal'] = { style: {display: 'block'} };
        window._tabsEl = { getAttribute: function(k){
          return k === 'data-tabs-key' ? 'call:12220:55501' : 'crew'; } };
        _mount([]);
        window._callCrewView.view.hideAvail = true;
        entityTabsCarry('call:12220:55501');
        var p = entityTabsPick('call:12220:55501');
        var fresh = entityTabsPick('call:12220:55501');
        console.log(JSON.stringify({carried: p.crewView, fromCarry: p.fromCarry, fresh: fresh.crewView}));
        """)
        self.assertTrue(out["fromCarry"])
        self.assertTrue(out["carried"]["hideAvail"])
        self.assertIsNone(out["fresh"], "nothing carried -> the render builds a fresh view")

    def test_a_fresh_open_starts_with_the_filter_off(self):
        """renderCallDialog is too wide to run here, so this reads the one
        statement that builds the view: a carried view keeps hideAvail, a
        fresh one is false (D7)."""
        src = H.page()
        i = src.index("window._callCrewView = { key: _tabsKey")
        stmt = src[i:src.index(";", i)]
        self.assertRegex(stmt, r"hideAvail:\s*!!_pick\.crewView\.hideAvail")
        self.assertRegex(stmt, r":\s*\{\s*filter:\s*'all',\s*order:\s*'status',\s*hideAvail:\s*false\s*\}")


@unittest.skipUnless(H.NODE, "node not installed")
class PromptTests(unittest.TestCase):

    ROW = r"""
    window._callAddCtx = {bookingId: '12220', callId: '55501', crew: [
      {id: 4211, status: '%s', busy_elsewhere: %s, unavailable: %s}]};
    """
    ASK = r"""
    _ask(%d, {'data-prev': '%d', 'data-crew-name': 'Joe Blow'},
         function(o){ console.log(JSON.stringify(o)); });
    """

    def _labels(self, out):
        return [b["label"] for b in out["buttons"]]

    def test_dry_run_clashes_give_the_locked_warning(self):
        out = run(r"_preview.clashes = [%s]; _preview.unavailable = [];" % BUSY_C + self.ASK % (6, 6))
        self.assertIn("<b>Joe Blow is confirmed on Load Out (Sat 13:00–17:00) at the same time.</b>", out["html"])
        self.assertIn("Crew Hub will show this offer locked; they can't accept it unless that shift is dropped.",
                      out["html"])
        self.assertNotIn("can still accept", out["html"])

    def test_dry_run_unavailable_gives_the_can_still_accept_warning(self):
        out = run(r"_preview.clashes = []; _preview.unavailable = [%s];" % UNAV + self.ASK % (6, 6))
        self.assertIn("<b>Joe Blow has marked themselves unavailable Sat 08:00–18:00.</b>", out["html"])
        self.assertIn("They can still accept the offer in Crew Hub.", out["html"])
        self.assertNotIn("locked", out["html"])

    def test_one_line_per_clash_and_the_note_once(self):
        out = run(r"_preview.clashes = [%s, %s]; _preview.unavailable = [];" % (BUSY_C, BUSY_A)
                  + self.ASK % (6, 6))
        self.assertEqual(out["html"].count(" at the same time."), 2)
        self.assertEqual(out["html"].count("Crew Hub will show this offer locked"), 1)
        self.assertLess(out["html"].index("SX Load In"), out["html"].index("Load Out"))

    def test_the_package_wins_over_the_row(self):
        """The dry run covers every call in the package, so when it answers
        it is used as it stands — even [] — and the row is not consulted."""
        out = run(self.ROW % ("declined", "[%s]" % BUSY_A, "[]")
                  + r"_preview.clashes = [%s]; _preview.unavailable = [];" % BUSY_C + self.ASK % (6, 6))
        self.assertIn("Load Out", out["html"])
        self.assertNotIn("SX Load In", out["html"])

        out = run(self.ROW % ("declined", "[%s]" % BUSY_A, "[%s]" % UNAV)
                  + r"_preview.clashes = []; _preview.unavailable = [];" + self.ASK % (6, 6))
        self.assertNotIn("at the same time", out["html"])
        self.assertNotIn("unavailable", out["html"])

    def test_absent_fields_fall_back_to_the_row(self):
        """Old PHP on the server: the dry run has no such keys."""
        out = run(self.ROW % ("declined", "[%s]" % BUSY_A, "[%s]" % UNAV) + self.ASK % (6, 6))
        self.assertIn("Joe Blow is confirmed on SX Load In (Sat 09:00–13:00) at the same time.", out["html"])
        self.assertIn("Joe Blow has marked themselves unavailable Sat 08:00–18:00.", out["html"])

    def test_null_fields_fall_back_to_the_row_one_list_at_a_time(self):
        """A failed lookup is null, per list."""
        out = run(self.ROW % ("declined", "[%s]" % BUSY_A, "[%s]" % UNAV)
                  + r"_preview.clashes = null; _preview.unavailable = [];" + self.ASK % (6, 6))
        self.assertIn("confirmed on SX Load In", out["html"])
        self.assertNotIn("marked themselves unavailable", out["html"])

    def test_nothing_known_anywhere_shows_nothing(self):
        out = run(self.ROW % ("declined", "null", "null")
                  + r"_preview.clashes = null; _preview.unavailable = null;" + self.ASK % (6, 6))
        self.assertNotIn("at the same time", out["html"])
        self.assertNotIn("unavailable", out["html"])
        self.assertNotIn("undefined", out["html"])

    def test_the_buttons_are_never_changed(self):
        """D3: advisory. Same three buttons with or without a warning, none
        disabled, and Send still sends."""
        plain = run(self.ASK % (6, 6))
        warned = run(r"_preview.clashes = [%s]; _preview.unavailable = [%s];" % (BUSY_C, UNAV)
                     + self.ASK % (6, 6))
        self.assertEqual(self._labels(plain), ["Cancel", "Change without sending", "Send offer"])
        self.assertEqual(warned["buttons"], plain["buttons"])
        for b in warned["buttons"]:
            self.assertNotIn("disabled", b)

        out = run(r"""
        _preview.clashes = [%s];
        _answer = 'send';
        var _n = 0;
        var _real = window.fetch;
        window.fetch = fetch = function(u, o){
          _n++;
          if(_n === 1) return _real(u, o);
          _posts.push({url: u, body: JSON.parse(o.body)});
          return Promise.resolve({ok: true, status: 200, json: function(){
            return Promise.resolve({ok: true, reopened: [55501], push: 'sent'}); }});
        };
        reofferDeclinedFlow('12220', '55501', 4211, _sel({'data-prev': '6', 'data-crew-name': 'Joe Blow'}), 6)
          .then(function(r){ console.log(JSON.stringify({result: r, posts: _posts})); });
        """ % BUSY_C)
        self.assertEqual(out["result"], "sent")
        self.assertEqual(out["posts"][-1]["body"], {"dry_run": False})

    def test_left_standby_gets_the_same_warning(self):
        out = run(r"_preview.clashes = [%s]; _preview.unavailable = [%s];" % (BUSY_C, UNAV)
                  + self.ASK % (13, 13))
        self.assertIn("They took themselves off standby", out["html"])
        self.assertIn("Joe Blow is confirmed on Load Out (Sat 13:00–17:00) at the same time.", out["html"])
        self.assertIn("Joe Blow has marked themselves unavailable Sat 08:00–18:00.", out["html"])
        self.assertEqual(self._labels(out), ["Cancel", "Change without sending", "Send offer"])

    def test_no_response_gets_it_too(self):
        out = run(r"_preview.clashes = [%s];" % BUSY_C + self.ASK % (10, 10))
        self.assertIn("confirmed on Load Out", out["html"])

    def test_a_failed_dry_run_still_warns_from_the_row(self):
        out = run(self.ROW % ("declined", "[%s]" % BUSY_A, "[]") + r"""
        window.fetch = fetch = function(){ return Promise.reject(new Error('offline')); };
        """ + self.ASK % (6, 6))
        self.assertIn("Couldn't check what a re-offer would re-open", out["html"])
        self.assertIn("confirmed on SX Load In", out["html"])
        self.assertEqual(self._labels(out), ["Cancel", "Change without sending"])

    def test_no_name_reads_they(self):
        out = run(r"""
        _preview.clashes = [%s]; _preview.unavailable = [%s];
        reofferDeclinedFlow('12220', '55501', 4211, _sel({'data-prev': '6'}), 6).then(function(){
          console.log(JSON.stringify({html: _shown[0].html}));
        });
        """ % (BUSY_C, UNAV))
        self.assertIn("They are confirmed on Load Out", out["html"])
        self.assertIn("They have marked themselves unavailable", out["html"])

    def test_an_encoded_call_name_is_decoded_once_and_escaped(self):
        out = run(r"""
        _preview.clashes = [{call_id: 9, booking_id: 1, call_name: 'A &amp; B <i>',
                             start_unix: %d, end_unix: %d}];
        """ % (C_START, C_END) + self.ASK % (6, 6))
        self.assertIn("confirmed on A &amp; B &lt;i&gt; (", out["html"])


class RowRenderWiringTests(unittest.TestCase):
    """renderCallDialog is not run here; these read the three places it has to
    call the helpers, so the helpers cannot pass their own tests and do
    nothing in the app."""

    def test_the_row_draws_the_chip_after_the_round_badge_and_marks_the_item(self):
        src = H.page()
        badge = src.index("+_xo+_xsuf+' offer</span>'")
        chip = src.index("var _av = isCancelled ? '' : availabilityChip(c, callId);")
        item = src.index("(_av ? ' data-avail=\"1\"' : '')")
        self.assertLess(badge, chip)
        self.assertLess(chip, src.index("promo += _av;", chip))
        self.assertLess(chip, item)

    def test_the_status_change_syncs_the_chip(self):
        src = H.page()
        i = src.index("async function changeCrewStatus(")
        body = src[i:src.index("function refreshCallCrewSummary(", i)]
        self.assertLess(body.index("_item.setAttribute('data-status'"), body.index("callCrewAvailSync(_item)"))
        self.assertLess(body.index("callCrewAvailSync(_item)"), body.index("callCrewChipsRender(callId)"))


if __name__ == "__main__":
    unittest.main()
