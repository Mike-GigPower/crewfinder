#!/usr/bin/env python3
"""The payroll page's own JavaScript: it parses, and its totals agree.

BRIEF-accounting-slice-c1.md §6 (the JS bullet).

TWO THINGS ARE CHECKED, and the second is the interesting one.

1. `node --check` on the page's whole inline script, so a stray bracket in the
   payroll block cannot ship. index.html is one 30,000-line script served to
   THE GOAT as a template: a syntax error anywhere in it is a blank app, and
   nothing else in the build would catch it.

2. THE PEOPLE TABLE'S TOTALS ROW EQUALS THE SUMMARY STRIP. The run's hours and
   gross are drawn three times on one screen — in the strip at the top, in the
   people table's totals row, and in the pay-categories totals row — and they
   are the same figures added by person and by category. The whole chain runs
   here: a fixture goes through accounting_payroll.pay_run_summary() in Python
   and the result is handed to index.html's OWN render functions under node.

   Neither half proves anything alone. Python could add correctly while the
   page formatted one of the three differently, and the page could format
   consistently while the summary disagreed with itself.

Skips when node isn't installed.

Run:  python3 test_accounting_payroll_js.py
"""
import json
import os
import re
import subprocess
import tempfile
import unittest

import accounting_payroll as P
import js_harness as H
from test_accounting_payroll import WAGES_FIXTURE, buckets, row

FUNCS = H.extract(
    "paySafe", "payMoney", "payHours", "payInt", "payLineDate", "payTotals",
    "payStripHtml", "payCallText", "payPersonMatches", "payPeopleHtml",
    "payLinesHtml", "payCatsHtml", "payDocLinks", "payPaidElsewhereChip",
) if H.NODE else ""

# _payState is module-level page state, not a function, so the harness cannot
# extract it; the render functions read .search and .open off it.
STATE = "var _payState = { search:{dlg:'', next:''}, open:{} };\n"

WE = 1793072538

_CELL = re.compile(r"<td[^>]*>(.*?)</td>", re.S)


def inline_script():
    """The page's one big inline <script> body.

    Found from the qrcode <script src=> that precedes it, so this does not
    depend on it being the first or the last script on the page. The only other
    occurrence of a closing tag in the file is written `<\\/script>` inside a
    JS string, which deliberately does not match here.
    """
    src = H.page()
    anchor = src.index("qrcode-generator.js")
    start = src.index("<script>", anchor)
    start = src.index(">", start) + 1
    end = src.index("</script>", start)
    return src[start:end]


class ScriptParses(unittest.TestCase):

    @unittest.skipUnless(H.NODE, "node not installed")
    def test_the_whole_inline_script_parses(self):
        body = inline_script()
        self.assertGreater(len(body), 100000, "the inline script was not found")
        # The payroll block really is in what was extracted.
        self.assertIn("function payPeopleHtml(", body)
        self.assertIn("function payViewEnter(", body)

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

    def test_the_tab_calls_the_payroll_entry_point(self):
        """A panel nobody loads is the same bug as a panel that fails to load,
        and it looks like "Coming soon" either way."""
        src = H.page()
        self.assertIn("if(tab==='payroll') payViewEnter();", src)


def render(summary, we):
    """The strip, the people table and the categories, from the real page."""
    return H.run(H.DOM_PRELUDE + STATE + FUNCS + r"""
    var d = %s;
    var we = %d;
    console.log(JSON.stringify({
      strip:  payStripHtml(d, we),
      people: payPeopleHtml(d, we, 'dlg'),
      next:   payPeopleHtml(d, 0, 'next'),
      cats:   payCatsHtml(d),
      links:  payDocLinks(we),
      totals: payTotals(d)
    }));
    """ % (json.dumps(summary), we))


@unittest.skipUnless(H.NODE, "node not installed")
class TotalsAgree(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        # The three-person fixture from the pure tests, plus a person whose
        # gross only comes out right if each line is rounded on its own: three
        # lines of 1.5 h × $52.41 print as three $78.62s and add to $235.86,
        # where the rounded exact sum would be $235.85.
        rows = list(WAGES_FIXTURE) + [
            row(id=14, userID=903, lastname="Doyle", firstname="Sam", ein="7004",
                calculated=buckets((1.5, "52.41", "Ordinary", "ORD"),
                                   (1.5, "52.41", "Ordinary", "ORD"),
                                   (1.5, "52.41", "Ordinary", "ORD"))),
        ]
        cls.summary = P.pay_run_summary(rows)
        cls.out = render(cls.summary, WE)

    def totals_row_cells(self, html):
        """The cells of the row marked pay-tot in a rendered table."""
        rows = [r for r in html.split("<tr") if "pay-tot" in r]
        self.assertTrue(rows, "no totals row was drawn")
        return [re.sub(r"<[^>]+>", "", c).strip() for c in _CELL.findall(rows[0])]

    def test_the_strip_and_the_people_totals_row_show_the_same_figures(self):
        t = self.out["totals"]
        cells = self.totals_row_cells(self.out["people"])
        self.assertIn(t["hours"], cells)
        self.assertIn(t["gross"], cells)
        # And the strip carries both, formatted identically.
        self.assertIn(t["hours"], self.out["strip"])
        self.assertIn(t["gross"], self.out["strip"])

    def test_the_pay_categories_totals_row_agrees_too(self):
        """The same addition done the other way round — by category rather than
        by person. §5.3 promises these two tables agree."""
        t = self.out["totals"]
        cells = self.totals_row_cells(self.out["cats"])
        self.assertIn(t["hours"], cells)
        self.assertIn(t["gross"], cells)

    def test_the_figures_are_the_per_line_rounded_ones(self):
        """Sam Doyle's $235.86, not $235.85 — which is the number on the PDF."""
        doyle = [p for p in self.summary["people"] if p["name"] == "Doyle, Sam"][0]
        self.assertEqual(doyle["gross"], 235.86)
        self.assertIn("$235.86", self.out["people"])

    def test_the_grand_total_is_what_python_computed(self):
        # Abel 440 + Brandt 264 + Calder 0 + Doyle 235.86.
        self.assertEqual(self.summary["totals"]["gross"], 939.86)
        self.assertEqual(self.out["totals"]["gross"], "$939.86")
        self.assertIn("$939.86", self.out["strip"])

    def test_the_browser_adds_nothing_up(self):
        """Every figure drawn is a field of the response. If the page ever
        starts summing on screen, these two will drift by a cent on a long
        run and nobody will know which is right (slice A's rule)."""
        script = inline_script()
        start = script.index("function payTotals(")
        end = script.index("function payViewBind(")
        block = script[start:end]
        # No accumulator loops over money in the payroll render block.
        self.assertNotIn("+= Number(", block)
        self.assertNotIn("reduce(", block)


@unittest.skipUnless(H.NODE, "node not installed")
class WhatTheTableDraws(unittest.TestCase):

    def test_the_next_view_has_no_workslip_column(self):
        """There is no week_ending yet, so there is no per-person PDF to link
        to (§5.4)."""
        out = render(P.pay_run_summary(list(WAGES_FIXTURE)), WE)
        self.assertIn("/payslips/", out["people"])
        self.assertNotIn("/payslips/", out["next"])
        self.assertIn("<th>Workslip</th>", out["people"])
        self.assertNotIn("<th>Workslip</th>", out["next"])

    def test_an_empty_next_run_says_nothing_is_waiting(self):
        out = render(P.pay_run_summary([]), 0)
        self.assertIn("Nothing is waiting for the next pay run", out["next"])

    def test_a_name_arrives_as_text_not_markup(self):
        """SmartStaff stores names HTML-encoded and a crew member really is
        called O'Lack. decodeEntities() then escapeHtml(), and the only markup
        in the cell is THE GOAT's own."""
        rows = [row(userID=900, lastname="O&#39;Lack &amp; Sons",
                    firstname="<script>x</script>", ein="7001",
                    calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        out = render(P.pay_run_summary(rows), WE)
        self.assertNotIn("<script>x", out["people"])
        self.assertIn("&lt;script&gt;", out["people"])

    def test_a_row_with_no_call_draws_no_call_link(self):
        """N6: the joins are LEFT joins, so a row whose call was deleted still
        prints — and openCallDialog(0, 0) would open a dialog for nothing."""
        rows = [row(userID=900, callID=0, bookingID=0, call_name=None,
                    booking_name=None, start_date=None,
                    day_hours="4", day_rate="40.00")]
        summary = P.pay_run_summary(rows)
        out = H.run(H.DOM_PRELUDE
                    + "var _payState = { search:{dlg:''}, open:{'dlg:900':true} };\n"
                    + FUNCS + r"""
        var d = %s;
        console.log(JSON.stringify({people: payPeopleHtml(d, %d, 'dlg')}));
        """ % (json.dumps(summary), WE))
        self.assertIn("no call record", out["people"])
        self.assertNotIn("pay-call", out["people"])

    def test_a_person_with_no_ein_is_marked_in_the_table(self):
        rows = [row(userID=900, ein="", calculated=buckets((4, "40.00", "Ordinary", "ORD")))]
        out = render(P.pay_run_summary(rows), WE)
        self.assertIn(">none<", out["people"])


@unittest.skipUnless(H.NODE, "node not installed")
class PrintAllNotPdf(unittest.TestCase):
    """A1: the all-crew button is Print all, and it points at /print.

    SmartStaff's ?action=pdf on a whole run is refused by the host, and the
    route behind the old button is gone — so a leftover /pdf link here would
    be a 404 on the one button payroll reaches for every week.
    """

    @classmethod
    def setUpClass(cls):
        cls.out = render(P.pay_run_summary(list(WAGES_FIXTURE)), WE)

    def test_the_list_row_and_the_strip_both_link_to_print(self):
        for where in ("links", "strip"):
            self.assertIn("/api/accounting/payruns/%d/print" % WE,
                          self.out[where], where)
            self.assertIn("/api/accounting/payruns/%d/wages" % WE,
                          self.out[where], where)

    def test_the_strip_says_print_all(self):
        self.assertIn("Print all", self.out["strip"])
        self.assertNotIn("PDF (all)", self.out["strip"])

    def test_it_opens_in_a_new_tab_like_the_per_person_workslip(self):
        """Same target and same rel: on a failure the route answers JSON, and
        a same-tab navigation would replace THE GOAT with it."""
        for where in ("links", "strip"):
            self.assertIn('target="_blank"', self.out[where], where)
            self.assertIn('rel="noopener"', self.out[where], where)

    def test_the_tooltip_says_how_to_get_a_pdf(self):
        """The button no longer hands over a PDF, so it has to say where one
        comes from."""
        for where in ("links", "strip"):
            self.assertIn("save as PDF from the print window",
                          self.out[where], where)

    def test_no_payrun_pdf_url_is_left_anywhere_on_the_page(self):
        src = H.page()
        self.assertNotIn("/payruns/' + n + '/pdf", src)
        self.assertNotIn("/payruns/' + Number(we) + '/pdf", src)
        # The PER-PERSON workslip is still a real PDF — small enough for
        # dompdf — so this must not be read as "no PDFs in payroll".
        self.assertIn("/payslips/' + Number(we)", src)

    def test_the_next_view_offers_neither_document(self):
        """There is no week_ending yet, so there is nothing to print and no
        wages file to download (§5.4)."""
        self.assertEqual(payless(self.out["next"]), "")


def payless(html):
    """Whatever document links a rendered table holds."""
    return "".join(re.findall(r"/api/accounting/payruns/\d+/\w+", html))


if __name__ == "__main__":
    unittest.main(verbosity=2)
