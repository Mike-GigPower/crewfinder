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
        self.assertEqual(
            shown({"accounting": True,
                   "accounting_areas": ["invoicing", "payroll"],
                   "accounting_owner": True}),
            {"invoicing": True, "payroll": True,
             "accounting-dashboard": True, "accounting-access": True})

    def test_payroll_only_sees_payroll_and_the_dashboard(self):
        """The bookkeeper case. No Invoicing, and NO ACCESS: a delegate cannot
        delegate (C0-6)."""
        self.assertEqual(
            shown({"accounting": True, "accounting_areas": ["payroll"],
                   "accounting_owner": False}),
            {"invoicing": False, "payroll": True,
             "accounting-dashboard": True, "accounting-access": False})

    def test_invoicing_only_sees_invoicing_and_the_dashboard(self):
        self.assertEqual(
            shown({"accounting": True, "accounting_areas": ["invoicing"],
                   "accounting_owner": False}),
            {"invoicing": True, "payroll": False,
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
        fix it is the one that must not disappear."""
        got = shown({"accounting_areas": [], "accounting_owner": True})
        self.assertTrue(got["accounting-access"])
        self.assertFalse(got["accounting-dashboard"])

    def test_an_unknown_area_reveals_nothing_of_its_own(self):
        """It still counts as "any area" for the Coming soon dashboard, which
        is harmless, but it must not draw a panel that does not exist."""
        got = shown({"accounting_areas": ["margin"], "accounting_owner": False})
        self.assertFalse(got["invoicing"])
        self.assertFalse(got["payroll"])
        self.assertFalse(got["accounting-access"])


@unittest.skipUnless(H.NODE, "node not installed")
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
