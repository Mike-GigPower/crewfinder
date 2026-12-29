#!/usr/bin/env python3
"""The desktop's Edit booking form: what it draws and what it saves.

Two faults found on 29 Dec 2026, reading the form for the web GOAT
(DESIGN-web-edit-booking in the GOAT 27 project):

1. The lists hold only ACTIVE contacts, customers and venues. A booking whose
   on-site contact had since been made inactive drew a blank box, and a blank
   on-site contact is saved as the Gig Power office. So changing the notes
   replaced the on-site contact without a word.
2. A blank date was saved as 1 January 1970.

Runs the page's own functions under node. Skips when node isn't installed."""
import json
import os
import re
import unittest

import js_harness as H

LOOKUPS = {"customers": [{"id": 1, "name": "Client A"}],
           "venues":    [{"id": 5, "name": "Hall A"}],
           "contacts":  [{"id": 20, "name": "Example, Pat"}, {"id": 21, "name": "Sample, Alex"}]}


def booking(**over):
    b = {"name": "Show", "creation_date": 1798376400, "reference": "00123", "notes": "",
         "customer": {"id": 1, "name": "Client A"}, "venue": {"id": 5, "name": "Hall A"},
         "contact": {"id": 20, "name": "Pat Example"}, "onsite": {"id": 21, "name": "Alex Sample"}}
    b.update(over)
    return b


def form(b, change=""):
    """Draw the form for `b`, take each box's drawn value as a browser would,
    apply `change`, press Save. Returns {html, sent, status}."""
    return H.run(H.DOM_PRELUDE + r"""
    var ENTITY_MODAL_W = 0, _bookingIndex = {}, _callSiblings = {};
    function entityModalWidth(){} function entityStackPush(){} function entityBtn(){ return ''; }
    function efRow(l, v){ return v; }
    function openBookingDialog(){}
    async function ensureBookingLookups(){ return """ + json.dumps(LOOKUPS) + r"""; }
    var sent = null;
    async function fetch(u, o){ sent = JSON.parse(o.body).booking; return {ok: true, status: 200, json: async function(){ return {ok: true}; }}; }
    ['entity-modal-title','entity-modal-sub','entity-modal-body','entity-modal-actions','be-status','be-save'].forEach(_el);
    window._curBookingEdit = """ + json.dumps(b) + ";\n"
    + H.extract("efInput", "efTextarea", "efSelect", "_efVal", "unixToYmd",
                "openBookingEditForm", "saveBookingEdit")
    + ("\n" + H.extract("efListWith") if "function efListWith(" in H.page() else "") + r"""
    (async function(){
      await openBookingEditForm('9');
      var html = _els['entity-modal-body'].innerHTML, m;
      var un = function(s){ return s.replace(/&quot;/g,'"').replace(/&#39;/g,"'").replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&amp;/g,'&'); };
      var inp = /<input id="([^"]+)"[^>]*? value="([^"]*)"/g;
      while((m = inp.exec(html))) _el(m[1]).value = un(m[2]);
      var ta = /<textarea id="([^"]+)"[^>]*>([^<]*)</g;
      while((m = ta.exec(html))) _el(m[1]).value = un(m[2]);
      var se = /<select id="([^"]+)"[^>]*>(.*?)<\/select>/g;
      while((m = se.exec(html))){ var o = /<option value="([^"]*)" selected/.exec(m[2]); _el(m[1]).value = o ? o[1] : ''; }
      """ + change + r"""
      await saveBookingEdit('9');
      console.log(JSON.stringify({html: html, sent: sent, status: _els['be-status'].textContent}));
    })();
    """)


@unittest.skipUnless(H.NODE, "node not installed")
class BookingEditForm(unittest.TestCase):

    def test_untouched_form_saves_what_was_there(self):
        s = form(booking())["sent"]
        self.assertEqual((s["customer_id"], s["contact_id"], s["onsite_contact_id"], s["venue_id"]),
                         ("1", "20", "21", "5"))
        self.assertEqual(s["reference"], "00123")

    def test_inactive_onsite_contact_survives_a_notes_change(self):
        r = form(booking(onsite={"id": 77, "name": "Sam <Gone>"}), "_el('be-notes').value = 'Dock 3';")
        self.assertEqual(r["sent"]["notes"], "Dock 3")
        self.assertEqual(r["sent"]["onsite_contact_id"], "77")
        self.assertIn("Sam &lt;Gone&gt; (current)", r["html"])

    def test_inactive_customer_contact_and_venue_are_kept_too(self):
        s = form(booking(customer={"id": 71, "name": "Old Client"}, contact={"id": 72, "name": "Kim Old"},
                         venue={"id": 73, "name": "Old Hall"}))["sent"]
        self.assertIsNotNone(s)
        self.assertEqual((s["customer_id"], s["contact_id"], s["venue_id"]), ("71", "72", "73"))

    def test_an_inactive_person_is_offered_only_where_they_already_are(self):
        html = form(booking(onsite={"id": 77, "name": "Sam Gone"}))["html"]
        self.assertEqual(len(re.findall(r'value="77"', html)), 1)

    def test_choosing_nobody_on_site_still_means_the_office(self):
        s = form(booking(), "_el('be-onsite').value = '';")["sent"]
        self.assertEqual(s["onsite_contact_id"], "")

    def test_no_onsite_contact_recorded(self):
        for none in ({"id": 0, "name": ""}, None):
            r = form(booking(onsite=none))
            self.assertEqual(r["sent"]["onsite_contact_id"], "")
            self.assertNotIn("(current)", r["html"])

    def test_a_blank_date_is_not_saved(self):
        r = form(booking(), "_el('be-date').value = '';")
        self.assertIsNone(r["sent"])
        self.assertEqual(r["status"], "Date is required")


class AdminSignInHasItsOwnForm(unittest.TestCase):
    """A password box outside a form made Chrome fill a saved username into Reference."""

    def test_every_password_box_is_inside_a_form(self):
        path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "templates", "index.html")
        with open(path, encoding="utf-8") as f:
            page = f.read()
        boxes = [m.start() for m in re.finditer(r'<input[^>]*type="password"', page)]
        self.assertTrue(boxes)
        for at in boxes:
            self.assertGreater(page.rfind("<form", 0, at), page.rfind("</form>", 0, at))
        inside = page[page.index('<form id="elevate-form"'):]
        inside = inside[:inside.index("</form>")]
        self.assertIn('id="elevate-user"', inside)
        self.assertIn('id="elevate-pass"', inside)


if __name__ == "__main__":
    unittest.main()
