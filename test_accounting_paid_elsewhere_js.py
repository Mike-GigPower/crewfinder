#!/usr/bin/env python3
"""The paid-elsewhere parts of the Payroll page, drawn by index.html's own
render functions under node (BRIEF-accounting-paid-elsewhere.md §7, JS).

A fixture goes through accounting_payroll.pay_run_summary() in Python and the
result is handed to the page's functions, as test_accounting_payroll_js.py
does, so the chip and the "Paid by Gig Power" line are checked against the
figures the server really sends.

Skips when node isn't installed.

Run:  python3 test_accounting_paid_elsewhere_js.py
"""
import json
import unittest

import accounting_payroll as P
import js_harness as H
from test_accounting_payroll import WAGES_FIXTURE

FUNCS = H.extract(
    "paySafe", "payMoney", "payHours", "payInt", "payLineDate", "payTotals",
    "payStripHtml", "payCallText", "payPersonMatches", "payPeopleHtml",
    "payLinesHtml", "payFlagsHtml", "payPaidHereHtml", "payPaidElsewhereChip",
    "crewMatchesQuery", "crewPhoneMatchesQuery", "phoneTypedDigits", "normalisePhone",
    "peName", "peWhen", "peHtml", "peFormHtml",
    "pePickedHtml", "peHitsHtml",
) if H.NODE else ""

STATE = "var _payState = { search:{dlg:'', next:''}, open:{} };\n"

WE = 1793072538
ABEL = 900

ENTRY = {"id": 5, "user_id": 7337, "firstname": "Jesse", "lastname": "O&#039;Neil",
         "ein": "8123", "paid_by": "Pro Stage", "note": "crew boss",
         "added_by": 10261, "added_at": "2026-12-10 14:02:11",
         "added_by_firstname": "Mike", "added_by_lastname": "Lack",
         "removed_by": None, "removed_at": None, "active": True}
REMOVED = dict(ENTRY, id=4, removed_by=2973, removed_at="2026-12-09 09:05:00",
               removed_by_firstname="Rich", removed_by_lastname="Admin", active=False)


def render(summary):
    return H.run(H.DOM_PRELUDE + STATE + FUNCS + r"""
    var d = %s;
    console.log(JSON.stringify({
      people: payPeopleHtml(d, %d, 'dlg'),
      next:   payPeopleHtml(d, 0, 'next'),
      here:   payPaidHereHtml(d),
      flags:  payFlagsHtml(d.flags),
      strip:  payStripHtml(d, %d)
    }));
    """ % (json.dumps(summary), WE, WE))


def render_pe(state):
    return H.run(H.DOM_PRELUDE + FUNCS + r"""
    console.log(JSON.stringify({ html: peHtml(%s) }));
    """ % json.dumps(state))["html"]


@unittest.skipUnless(H.NODE, "node not installed")
class PayRunScreens(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.with_list = P.pay_run_summary(list(WAGES_FIXTURE),
                                          paid_elsewhere={ABEL: "Pro Stage"})
        cls.out = render(cls.with_list)
        cls.plain = render(P.pay_run_summary(list(WAGES_FIXTURE)))

    def test_the_chip_is_drawn_beside_the_listed_person_only(self):
        people = self.out["people"]
        self.assertEqual(people.count("pay-chip-pe"), 1)
        self.assertIn(">Paid by Pro Stage</span>", people)
        abel_row = [r for r in people.split("<tr") if "Abel, Dana" in r][0]
        self.assertIn("pay-chip-pe", abel_row)
        self.assertIn("pay-chip-pe", self.out["next"])

    def test_the_paid_by_gig_power_line_uses_the_servers_figures(self):
        h = self.out["here"]
        t = self.with_list["totals_paid_here"]
        self.assertIn("Paid by Gig Power:", h)
        self.assertIn("<b>2</b> crew", h)
        self.assertIn("$264.00", h)
        self.assertEqual(t["gross"], 264.00)

    def test_smartstaffs_totals_are_still_drawn_unchanged(self):
        """D4: the strip is SmartStaff's gross, with Abel in it."""
        self.assertIn("$704.00", self.out["strip"])
        self.assertEqual(self.out["strip"], self.plain["strip"])

    def test_the_flag_is_last_and_grey(self):
        flags = self.out["flags"]
        last = flags.rsplit('<div class="pay-flag', 1)[1]
        self.assertTrue(last.startswith(' pay-flag-info"'), last)
        self.assertIn("paid by another company (Pro Stage)", last)

    def test_without_the_list_nothing_new_is_drawn(self):
        self.assertEqual(self.plain["here"], "")
        self.assertNotIn("pay-chip-pe", self.plain["people"])
        self.assertNotIn("pay-flag-info", self.plain["flags"])

    def test_the_unread_flag_is_grey_too(self):
        out = H.run(H.DOM_PRELUDE + FUNCS + r"""
        console.log(JSON.stringify({ f: payFlagsHtml([{kind:'paid_elsewhere_unread',
          count:0, text:"Couldn't read the paid-elsewhere list."}]) }));
        """)["f"]
        self.assertIn("pay-flag-info", out)

    def test_the_company_name_arrives_as_text_not_markup(self):
        s = P.pay_run_summary(list(WAGES_FIXTURE),
                              paid_elsewhere={ABEL: "<b>Pro</b> & Co"})
        people = render(s)["people"]
        self.assertIn("Paid by &lt;b&gt;Pro&lt;/b&gt; &amp; Co", people)
        self.assertNotIn("<b>Pro</b>", people)


@unittest.skipUnless(H.NODE, "node not installed")
class PaidElsewhereView(unittest.TestCase):

    def state(self, **kw):
        st = {"entries": [ENTRY], "all": False, "adding": False, "roster": None,
              "rosterErr": "", "q": "", "picked": None, "busy": False, "err": ""}
        st.update(kw)
        return st

    def test_add_and_remove_are_offered(self):
        """D6: anyone on the Payroll screen sees both. Nothing on this page
        looks at ownership."""
        html = render_pe(self.state())
        self.assertIn('id="pe-add"', html)
        self.assertIn('class="inv-link pe-remove" data-id="5"', html)

    def test_a_row_reads_last_first_ein_company_note_and_who_added(self):
        html = render_pe(self.state())
        self.assertIn("O&amp;#039;Neil, Jesse", html)    # the prelude's decode is a no-op
        self.assertIn("8123", html)
        self.assertIn("Pro Stage", html)
        self.assertIn("crew boss", html)
        self.assertIn("Lack, Mike", html)
        self.assertIn("10 Dec 2026, 14:02", html)

    def test_a_removed_entry_has_no_remove_button_and_says_who_removed_it(self):
        html = render_pe(self.state(entries=[REMOVED], all=True))
        self.assertNotIn("pe-remove\"", html)
        self.assertNotIn(">Remove</button>", html)
        self.assertIn("Removed by Admin, Rich 9 Dec 2026, 09:05", html)

    def test_an_empty_list_says_so(self):
        html = render_pe(self.state(entries=[]))
        self.assertIn("Nobody is on the paid-elsewhere list.", html)
        self.assertIn('id="pe-add"', html)

    def test_the_add_form_finds_by_name_or_ein(self):
        roster = [{"id": 7337, "name": "Jesse O'Neil", "ein": "8123"},
                  {"id": 5925, "name": "Test Person", "ein": "5925"}]
        by_name = render_pe(self.state(adding=True, roster=roster, q="jes"))
        self.assertIn('data-uid="7337"', by_name)
        self.assertNotIn('data-uid="5925"', by_name)
        by_ein = render_pe(self.state(adding=True, roster=roster, q="5925"))
        self.assertIn('data-uid="5925"', by_ein)
        self.assertNotIn('id="pe-add"', by_ein)          # the form replaces the button
        self.assertIn('id="pe-paid-by"', by_ein)
        self.assertIn('<option value="Pro Stage">', by_ein)   # companies already used


if __name__ == "__main__":
    unittest.main()
