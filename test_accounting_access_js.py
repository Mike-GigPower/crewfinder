#!/usr/bin/env python3
"""Accounting › Access: the page's own JavaScript.

BRIEF-accounting-slice-c0.md §7 (the JS bullet), finding S5.

TWO THINGS ARE CHECKED.

1. `node --check` on the page's whole inline script, so a stray bracket in the
   Access block cannot ship. index.html is one enormous inline script served to
   THE GOAT as a template: a syntax error anywhere in it is a BLANK APP, and
   nothing else in the build would catch it.

2. applyAccountingTabs(), WHICH IS WHY IT IS A FUNCTION. Before C0 the reveal
   was four lines inline in loadWhoami(), where nothing could reach it. It was
   extracted so the fail-closed cases could be tested: a missing field, an
   older server that does not send the new ones, and accounting_areas arriving
   as something that is not an array must all leave every sub-tab hidden.

   HIDING A TAB IS NOT ACCESS CONTROL, so none of this is the gate -- the
   routes are, and test_accounting_access_admin.py tests those. What this
   catches is the other bug: a tab that is drawn and then 403s, or one that is
   hidden from somebody who was just given access.

Skips when node isn't installed.

Run:  python3 test_accounting_access_js.py
"""
import json
import os
import re
import subprocess
import tempfile
import unittest

import js_harness as H
from test_accounting_payroll_js import inline_script

FUNCS = H.extract("applyAccountingTabs", "accName", "accDay", "accStamp")

# accDay() reads this, and H.extract() only pulls functions -- so it is taken
# out of the page by pattern rather than retyped here, where it could drift
# from the month names the page actually prints.
_months = re.search(r"^var ACC_MONTHS = \[[^\]]*\];", H.page(), re.M)
if not _months:
    raise AssertionError("ACC_MONTHS not found in index.html")
MONTHS = _months.group(0)

# Four buttons, created up front so a `show` of none is distinguishable from a
# button the page never had.
KEYS = ("invoicing", "payroll", "accounting-dashboard", "accounting-access")

PRELUDE = H.DOM_PRELUDE + MONTHS + chr(10) + "".join(
    "_el('tab-btn-%s').style.display = 'none';\n" % k for k in KEYS)


def shown(whoami):
    """Which sub-tab buttons applyAccountingTabs() leaves visible."""
    return H.run(PRELUDE + FUNCS + r"""
    applyAccountingTabs(%s);
    var out = {};
    %s
    console.log(JSON.stringify(out));
    """ % (json.dumps(whoami),
           "".join("out['%s'] = _el('tab-btn-%s').style.display !== 'none';\n"
                   % (k, k) for k in KEYS)))


class ScriptParses(unittest.TestCase):

    @unittest.skipUnless(H.NODE, "node not installed")
    def test_the_whole_inline_script_parses(self):
        body = inline_script()
        self.assertGreater(len(body), 100000, "the inline script was not found")
        # The Access block really is in what was extracted.
        self.assertIn("function applyAccountingTabs(", body)
        self.assertIn("function accessRender(", body)
        self.assertIn("async function accessLoad(", body)

        path = None
        try:
            with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False,
                                             encoding="utf-8") as f:
                f.write(body)
                path = f.name
            r = subprocess.run([H.NODE, "--check", path],
                               capture_output=True, text=True, timeout=120)
            self.assertEqual(r.returncode, 0, r.stderr[-3000:])
        finally:
            if path and os.path.exists(path):
                os.unlink(path)

    def test_the_tab_calls_the_access_entry_point(self):
        """A panel nobody loads is the same bug as a panel that fails to load,
        and it looks like an empty tab either way."""
        self.assertIn("if(tab==='accounting-access') accessLoad();", H.page())

    def test_the_access_sub_tab_ships_hidden(self):
        """Fail closed in the markup too: if this ever ships visible, every
        admin sees a tab whose routes refuse them."""
        src = H.page()
        i = src.index('id="tab-btn-accounting-access"')
        self.assertIn("display:none", src[i:i + 200])

    def test_the_panel_gets_the_same_width_and_centring_as_payroll(self):
        """There is no bare .admin-hub rule: width, centring and padding all
        come from a per-id selector, so a panel left out of these two lines
        gets none of them and sits flush against the left edge."""
        src = H.page()
        i = src.index("#tab-accounting-access .admin-hub")
        rule = src[i:src.index("}", i)]
        self.assertIn("max-width:1200px", rule)
        self.assertIn("margin:0 auto", rule)
        # and the same selector really is the one Payroll uses
        self.assertIn("#tab-payroll .admin-hub", src[i - 120:i])

    def test_the_panel_can_scroll_like_the_other_accounting_hubs(self):
        """.tab-panel is overflow:hidden and flex-direction:row for the Crew
        Finder split pane. Without this override Past access goes out of reach
        as it grows -- the same bug the placeholders were too short to show."""
        src = H.page()
        i = src.index("#tab-accounting-access{overflow-y:auto")
        self.assertIn("flex-direction:column", src[i:src.index("}", i)])

    def test_the_group_knows_about_the_new_child(self):
        """TAB_GROUPS drives the group button's visibility and the palette, so
        a child missing from it is a tab with no way back to it."""
        src = H.page()
        i = src.index("accounting:  [")
        self.assertIn("'accounting-access'", src[i:i + 160])


@unittest.skipUnless(H.NODE, "node not installed")
class SubTabVisibility(unittest.TestCase):

    def test_an_owner_sees_all_four(self):
        """An owner's areas carry "dashboard" too, because
        goat_accounting_areas_for() hands an owner goat_accounting_area_names()
        entire. Dashboard is read off the AREAS, never off accounting_owner, so
        this fixture has to be a real owner's answer to prove anything."""
        self.assertEqual(
            shown({"accounting": True,
                   "accounting_areas": ["invoicing", "payroll", "dashboard"],
                   "accounting_owner": True}),
            {"invoicing": True, "payroll": True,
             "accounting-dashboard": True, "accounting-access": True})

    def test_payroll_only_sees_payroll_alone(self):
        """The bookkeeper case. No Invoicing, NO ACCESS (a delegate cannot
        delegate, C0-6) and -- since 3 Dec 2026 -- NO DASHBOARD.

        This is the test the move is for. While the panel said "Coming soon",
        any area revealed it and that cost nothing. It now holds Performance:
        the revenue of the business, the customer ranking and the forward book.
        A Payroll grant is not a decision to show somebody that."""
        self.assertEqual(
            shown({"accounting": True, "accounting_areas": ["payroll"],
                   "accounting_owner": False}),
            {"invoicing": False, "payroll": True,
             "accounting-dashboard": False, "accounting-access": False})

    def test_invoicing_only_sees_invoicing_alone(self):
        self.assertEqual(
            shown({"accounting": True, "accounting_areas": ["invoicing"],
                   "accounting_owner": False}),
            {"invoicing": True, "payroll": False,
             "accounting-dashboard": False, "accounting-access": False})

    def test_dashboard_only_sees_the_dashboard_alone(self):
        """Rich and Monty's shape after §6 step 3: Performance, and no
        Invoicing, no Payroll and no Access. The grant that replaced their
        READ_ALL_COHORTS reach into Today › Performance."""
        self.assertEqual(
            shown({"accounting": True, "accounting_areas": ["dashboard"],
                   "accounting_owner": False}),
            {"invoicing": False, "payroll": False,
             "accounting-dashboard": True, "accounting-access": False})

    def test_nobody_sees_nothing(self):
        self.assertEqual(
            shown({"accounting": False, "accounting_areas": [],
                   "accounting_owner": False}),
            {k: False for k in KEYS})

    def test_a_malformed_areas_field_hides_everything(self):
        """FAILS CLOSED. A string is iterable and "payroll".indexOf('payroll')
        is 0, so a naive check would reveal Payroll on a field that is not even
        the right type."""
        for areas in ("payroll", "invoicing,payroll", 7, {"payroll": True},
                      None, True):
            with self.subTest(areas=areas):
                self.assertEqual(
                    shown({"accounting": True, "accounting_areas": areas,
                           "accounting_owner": False}),
                    {k: False for k in KEYS})

    def test_a_whoami_with_none_of_the_new_fields_hides_everything(self):
        """An older server, or a fetch that failed and left {}. Before C0 this
        page keyed on `accounting` alone, so a server sending only that must
        not accidentally reveal a tab."""
        for d in ({}, {"accounting": True}, {"cohort": "admin"}):
            with self.subTest(d=d):
                self.assertEqual(shown(d), {k: False for k in KEYS})

    def test_the_owner_flag_has_to_be_exactly_true(self):
        """A truthy value is not a yes. Only `=== true` opens the tab that
        gives access away."""
        for v in (1, "true", "yes", [1], {}):
            with self.subTest(v=v):
                self.assertFalse(
                    shown({"accounting_areas": ["payroll"],
                           "accounting_owner": v})["accounting-access"], v)

    def test_an_owner_with_no_areas_still_gets_access(self):
        """Not a real state -- the PHP gives an owner every area -- but if the
        areas ever came back empty for an owner, the tab that would let them
        fix it is the one that must not disappear. Dashboard is NOT that tab:
        it reads the areas like any other panel, so it stays hidden here."""
        got = shown({"accounting_areas": [], "accounting_owner": True})
        self.assertTrue(got["accounting-access"])
        self.assertFalse(got["accounting-dashboard"])

    def test_an_unknown_area_reveals_nothing_at_all(self):
        """A newer lib against an older app. It used to count as "any area"
        and reveal the Coming soon dashboard, which was harmless; now that the
        dashboard is a real panel with real figures in it, an area this copy of
        THE GOAT does not recognise must open nothing whatsoever."""
        got = shown({"accounting_areas": ["margin"], "accounting_owner": False})
        self.assertEqual(got, {k: False for k in KEYS})


@unittest.skipUnless(H.NODE, "node not installed")
class PerformanceMoved(unittest.TestCase):
    """The nav side of the move (§3, §0a/P1, §0a/P2, §0a/P3).

    Source assertions, not node: these are about what the page DECLARES -- the
    group lists, the deep-link alias and one CSS rule -- and each of them is a
    thing that silently does nothing if it is wrong.
    """

    def test_today_no_longer_lists_performance(self):
        src = H.page()
        i = src.index("today:")
        self.assertNotIn("'performance'", src[i:src.index("\n", i)])
        # and the two boards and System are all still there
        for key in ("'ops'", "'ops-crew'", "'system'"):
            self.assertIn(key, src[i:src.index("\n", i)], key)

    def test_the_performance_tab_key_is_gone_from_the_page(self):
        """Button, panel and the switchTab hook. A leftover button would be a
        tab with no panel; a leftover panel would be dead markup that the
        palette could still never reach."""
        src = H.page()
        self.assertNotIn('id="tab-btn-performance"', src)
        self.assertNotIn('id="tab-performance"', src)
        self.assertNotIn("switchTab('performance')", src)
        self.assertNotIn("if(tab==='performance')", src)

    def test_the_dashboard_tab_loads_performance(self):
        src = H.page()
        self.assertIn("if(tab==='accounting-dashboard') loadPerformance();", src)

    def test_the_panel_holds_the_perf_markup_now(self):
        """The move is of the CONTENT: same .perf-panel, same #perf-body and
        #perf-asat ids the Performance JS writes into, so none of that JS
        changed."""
        src = H.page()
        i = src.index('<div class="tab-panel" id="tab-accounting-dashboard">')
        panel = src[i:src.index('<div class="tab-panel" id="tab-accounting-access">')]
        self.assertIn('class="perf-panel"', panel)
        self.assertIn('id="perf-body"', panel)
        self.assertIn('id="perf-asat"', panel)
        self.assertIn("loadPerformance(true)", panel)
        self.assertNotIn("Coming soon", panel)
        # The label inside the panel stays PERFORMANCE (§3).
        self.assertIn("PERFORMANCE", panel)

    def test_the_old_hash_is_aliased_before_the_visibility_test(self):
        """§0a/P2. #performance is in pop-out windows, bookmarks and pasted
        links. The alias has to come BEFORE the `tab-btn-` lookup so it goes
        through the same cohort check: ORDER IS THE WHOLE POINT, because an
        alias applied after it would either be ignored or bypass it."""
        src = H.page()
        alias = src.index("if(wantTab === 'performance') wantTab = 'accounting-dashboard';")
        check = src.index("document.getElementById('tab-btn-' + wantTab)")
        self.assertLess(alias, check)
        # wantTab has to be reassignable for the alias to work at all.
        self.assertIn("let wantTab =", src)
        self.assertNotIn("const wantTab =", src)

    def test_todays_last_tab_memory_is_not_remapped(self):
        """§0a/P2, the other half: clicking ⚡ Today stays in Today.
        switchGroup() already falls back to the first visible child, so a
        remembered 'performance' resolves to Bookings & Calls and must NOT be
        rewritten to an Accounting tab."""
        src = H.page()
        i = src.index("function switchGroup(")
        body = src[i:src.index("\n}", i)]
        self.assertNotIn("accounting-dashboard", body)
        self.assertIn("kids.includes(remembered) ? remembered : kids[0]", body)

    def test_the_palette_still_finds_it_by_its_old_name(self):
        src = H.page()
        i = src.index("'accounting-dashboard': [")
        row = src[i:src.index("]", i)]
        for alias in ("'performance'", "'revenue'", "'margin'",
                      "'accounting'", "'finance'"):
            self.assertIn(alias, row, alias)

    def test_the_dashboard_panel_keeps_its_own_scroll(self):
        """§0a/P3. .perf-body scrolls inside .perf-panel with .perf-toolbar
        pinned, so this panel must NOT join the other Accounting panels'
        overflow-y:auto rule -- that nests a second scroller and carries the
        as-at stamp and Refresh button off the top."""
        src = H.page()
        i = src.index("#tab-accounting-access{overflow-y:auto")
        rule_start = src.rindex("#tab-invoicing", 0, i)
        self.assertNotIn("#tab-accounting-dashboard", src[rule_start:i])
        # and the 880px stub rule went with the stub
        self.assertNotIn("#tab-accounting-dashboard .admin-hub", src)

    def test_the_group_still_knows_about_the_dashboard(self):
        src = H.page()
        i = src.index("accounting:  [")
        row = src[i:i + 160]
        self.assertIn("'accounting-dashboard'", row)
        self.assertIn("'accounting-access'", row)


@unittest.skipUnless(H.NODE, "node not installed")
class AreaLabels(unittest.TestCase):
    """One label map, used everywhere (§0a/P5)."""

    FN = H.extract("accAreaLabel")

    def label(self, area):
        src = re.search(r"^var ACC_AREA_LABELS = \{[^}]*\};", H.page(), re.M)
        self.assertIsNotNone(src, "ACC_AREA_LABELS not found")
        return H.run(H.DOM_PRELUDE + src.group(0) + "\n" + self.FN +
                     "console.log(JSON.stringify(accAreaLabel(%s)));"
                     % json.dumps(area))

    def test_the_three_areas(self):
        self.assertEqual(self.label("invoicing"), "Invoicing")
        self.assertEqual(self.label("payroll"), "Payroll")
        self.assertEqual(self.label("dashboard"), "Dashboard")

    def test_an_unknown_area_reads_as_itself_never_as_another_area(self):
        """The bug the old ternary had: anything that was not 'payroll' read as
        'Invoicing', so a Dashboard grant would have been labelled Invoicing in
        the Remove confirm. A key this app does not know must read as the key."""
        self.assertEqual(self.label("margin"), "margin")
        self.assertEqual(self.label(""), "")
        self.assertEqual(self.label(None), "")

    def test_no_two_area_ternary_survives_on_the_access_screen(self):
        """There were three, and the one in accessRemove() was in a confirm()
        the operator reads before destroying a grant. Asserted over the four
        functions that held them rather than the whole page, so the comment
        that records what they used to say does not fail this."""
        code = H.extract("accPastHtml", "accessReplaceHint", "accessRemove",
                         "accessRender")
        self.assertNotIn("'payroll' ? 'Payroll' : 'Invoicing'", code)
        self.assertNotIn("'Invoicing'", code)
        self.assertNotIn("'Payroll'", code)
        # All four read their label from the one map instead.
        for fn in ("accPastHtml", "accessReplaceHint", "accessRemove",
                   "accessRender"):
            self.assertIn("accAreaLabel(", H.extract(fn), fn)

    def test_the_keys_match_the_php_and_flask_lists(self):
        src = H.page()
        m = re.search(r"^var ACC_AREA_KEYS = \[([^\]]*)\];", src, re.M)
        self.assertIsNotNone(m)
        keys = [x.strip().strip("'\"") for x in m.group(1).split(",") if x.strip()]
        self.assertEqual(keys, ["invoicing", "payroll", "dashboard"])


@unittest.skipUnless(H.NODE, "node not installed")
class GiveAccessPicker(unittest.TestCase):
    """Give access… sends ONE POST per ticked area (§2.4, §5).

    A grant is per area (D13), and each one may replace a live row (C0-4), so
    they go sequentially and in ACC_AREA_KEYS order however they were clicked.
    """

    def grant(self, ticked, who=4242):
        keys = re.search(r"^var ACC_AREA_KEYS = \[[^\]]*\];", H.page(), re.M).group(0)
        js = H.DOM_PRELUDE + keys + "\n" + H.extract(
            "accTickedAreas", "accessGrant") + r"""
        // The ticks, in the DOM order the page writes them, NOT the order the
        // test lists them: accTickedAreas() has to impose its own order.
        var _cbs = %s.map(function(v){ return {value: v, checked: true}; });
        document.querySelectorAll = function(sel){
          return sel === '.acc-area-cb' ? _cbs : [];
        };
        // Created up front, all four: DOM_PRELUDE's getElementById returns
        // null for an id nothing has touched, and accessGrant() quietly skips
        // a message it has nowhere to put.
        _el('acc-err');
        _el('acc-who').value = '%d';
        _el('acc-until').value = '2026-12-31';
        _el('acc-note').value = 'fixture';
        var _posts = [];
        globalThis.fetch = function(url, opt){
          _posts.push({url: url, body: JSON.parse(opt.body)});
          return Promise.resolve({ok: true, json: function(){
            return Promise.resolve({grant: {id: _posts.length}});
          }});
        };
        function closeEntityModal(){}
        function accessLoad(){}
        accessGrant().then(function(){
          console.log(JSON.stringify({posts: _posts,
                                      err: _el('acc-err').textContent}));
        });
        """ % (json.dumps(ticked), who)
        return H.run(js)

    def test_one_post_per_ticked_area(self):
        out = self.grant(["invoicing", "payroll", "dashboard"])
        self.assertEqual([p["body"]["area"] for p in out["posts"]],
                         ["invoicing", "payroll", "dashboard"])
        for p in out["posts"]:
            self.assertEqual(p["url"], "/api/accounting/access/grants")
            self.assertEqual(p["body"]["user_id"], 4242)
            self.assertEqual(p["body"]["expires_on"], "2026-12-31")
            self.assertEqual(p["body"]["note"], "fixture")

    def test_one_area_is_one_post(self):
        out = self.grant(["dashboard"])
        self.assertEqual(len(out["posts"]), 1)
        self.assertEqual(out["posts"][0]["body"]["area"], "dashboard")

    def test_the_order_is_the_draw_order_not_the_click_order(self):
        """So "Dashboard then Invoicing" grants invoicing first, and the
        replace warning above the button reads in the same order as the blocks
        it is warning about."""
        out = self.grant(["dashboard", "invoicing"])
        self.assertEqual([p["body"]["area"] for p in out["posts"]],
                         ["invoicing", "dashboard"])

    def test_nothing_ticked_sends_nothing_and_says_so(self):
        """The old select could not express "no area"; three checkboxes can,
        so there has to be something between an empty form and a silent
        no-op."""
        out = self.grant([])
        self.assertEqual(out["posts"], [])
        self.assertEqual(out["err"], "Tick at least one area.")

    def test_no_person_sends_nothing(self):
        out = self.grant(["payroll"], who=0)
        self.assertEqual(out["posts"], [])
        self.assertEqual(out["err"], "Choose a person.")

    def test_the_select_and_its_both_option_are_gone(self):
        """"both" was only ever Invoicing+Payroll; with three areas it would
        have had to become four more options."""
        src = H.page()
        self.assertNotIn('<option value="both">', src)
        self.assertNotIn("area === 'both'", src)
        self.assertIn('class="acc-area-cb"', src)


class NamesAndDates(unittest.TestCase):

    def fmt(self, fn, *args):
        return H.run(PRELUDE + FUNCS + "console.log(JSON.stringify(%s(%s)));"
                     % (fn, ", ".join(json.dumps(a) for a in args)))

    def test_a_name_is_taken_in_data_order_and_drawn_in_reading_order(self):
        """accName(first, last) -> "Last, First". THE ARGUMENT ORDER IS THE
        POINT: every caller holds a (firstname, lastname) pair, so a signature
        of (last, first) read correctly at each call site and rendered every
        name in the app backwards."""
        self.assertEqual(self.fmt("accName", "Rich", "Cosgriff"), "Cosgriff, Rich")

    def test_a_missing_half_does_not_draw_a_stray_comma(self):
        self.assertEqual(self.fmt("accName", "", "Cosgriff"), "Cosgriff")
        self.assertEqual(self.fmt("accName", "Rich", ""), "Rich")

    def test_a_deleted_account_draws_a_dash_not_undefined(self):
        """The PHP LEFT JOINs users so a grant whose account went away still
        lists. "undefined, undefined" would be the bug that made it pointless."""
        self.assertEqual(self.fmt("accName", None, None), "—")

    def test_a_name_is_escaped_after_being_decoded(self):
        """decodeEntities() then escapeHtml(): decode to get the real
        characters, escape to make them text again. The stub decoder is
        identity, so what this proves is that escaping happens at all."""
        self.assertEqual(self.fmt("accName", "Rich", "<script>"),
                         "&lt;script&gt;, Rich")

    def test_every_call_site_hands_it_firstname_then_lastname(self):
        """The guard on the bug above. Each pair is read out of the page and
        checked by SUFFIX, so a reversed call is a failure here rather than a
        backwards name nobody notices until a name has two obvious halves."""
        import re as _re
        raw = _re.findall(r"accName\(([^)]*)\)", H.page())
        pairs = []
        for call in raw:
            args = [x.strip() for x in call.split(",") if x.strip()]
            if args == ["first", "last"]:
                continue                      # the definition itself
            if not args:
                continue                      # "accName()" in a comment
            self.assertEqual(len(args), 2, call)
            pairs.append(args)
        # Seven real call sites today. A new one is meant to fail here, so that
        # its argument order gets looked at rather than assumed.
        self.assertEqual(len(pairs), 7, pairs)
        for a, b in pairs:
            self.assertTrue(a.endswith("firstname"), (a, b))
            self.assertTrue(b.endswith("lastname"), (a, b))

    def test_a_day_reads_as_a_person_would_write_it(self):
        self.assertEqual(self.fmt("accDay", "2026-12-12"), "12 Dec 2026")

    def test_the_first_of_a_month_is_not_off_by_one(self):
        """Built from the string's parts, never new Date(s) -- that reads a
        bare date as UTC and in Melbourne shows the day before."""
        self.assertEqual(self.fmt("accDay", "2026-01-01"), "1 Jan 2026")
        self.assertEqual(self.fmt("accDay", "2026-12-31"), "31 Dec 2026")

    def test_a_datetime_is_shown_as_its_day(self):
        self.assertEqual(self.fmt("accStamp", "2026-12-03 09:12:00"), "3 Dec 2026")

    def test_a_missing_stamp_is_a_dash(self):
        self.assertEqual(self.fmt("accStamp", None), "—")


if __name__ == "__main__":
    unittest.main(verbosity=2)
