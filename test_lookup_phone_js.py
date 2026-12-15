"""Phone lookup, page side (5.141.0): BRIEF-phone-lookup Step 4 + addendum 1.

Runs the page's own functions under node (js_harness). Skips when node isn't
installed. Covers:
  1. normalisePhone agrees with app.normalise_phone on every format
  2. the row text, inactive and converted marks, partial and no-match lines
  3. who may open what (§A): admin everything but staff, operations applicants only
  4. ⌘K: 9+ digits -> the phone row only; 1-8 digits -> open-by-#ID only (§B)
  5. the Manage boxes: name search under 9 digits, Enter hint at 9+, results
     narrowed to the screen's kind (§D)
  6. crew search: a 9+ digit query matches the stored number whatever its format

Test data is made up.
"""

import json
import re
import unittest

import app as A
import js_harness as H

FUNCS = H.extract(
    "normalisePhone", "phoneTypedDigits", "phoneAllowed", "phoneCanOpen",
    "phoneMatchLabel", "phonePartialText", "phoneNoneText", "phoneOpen",
    "phoneOpenReg", "renderPhoneMatches", "phonePaletteRows", "phoneManageBlock",
    "obiAllowed", "obiNumber", "obiPaletteRows", "crewMatchesQuery",
    "crewPhoneMatchesQuery", "fmtPhone",
) if H.NODE else ""


def _const(name):
    src = H.page()
    i = src.index("const %s = {" % name)
    j = src.index("};", i)
    return src[i:j + 2]


CONSTS = "\n".join(_const(n) for n in (
    "PHONE_KIND_LABELS", "PHONE_FIELD_LABELS", "RECRUIT_STATUS_LABELS")) if H.NODE else ""

PRELUDE = r"""
var _phState = null, _obiState = null, _phoneReg = {}, _phoneRegSeq = 0, _phManage = {};
var _opened = [];
function paletteIsOpen(){ return false; }
function closePalette(){}
function openCrewEdit(id){ _opened.push(['crew', id]); }
function openContactEdit(id){ _opened.push(['contact', id]); }
function openCustomerEdit(id){ _opened.push(['customer', id]); }
function recruitOpenCandidate(m){ _opened.push(['applicant', m.id]); }
var RES = {n: '412574104', typed: '0412 574 104', partial: [], matches: [
  {kind:'crew', id:5177, name:'Camilleri, Emil', ein:3315, field:'mobile', fields:['mobile'], active:true},
  {kind:'crew', id:6000, name:'Able, Old', ein:1, field:'phone_work', fields:['phone_work'], active:false},
  {kind:'contact', id:8051, name:'Brown, Monty', field:'mobile', fields:['mobile','phone'], active:true,
   customers:[{id:1618, name:'Gig Power'}, {id:7, name:'Other Co'}]},
  {kind:'customer', id:1618, name:'Gig &amp; Power', field:'phone', fields:['phone'], active:true},
  {kind:'applicant', id:'a2', name:'Monty Brown', stage:'active_crew', converted:true, active:true},
  {kind:'staff', id:12, name:'Zed, Office', field:'phone', active:true}
]};
"""


def _run(body):
    return H.run(H.DOM_PRELUDE + CONSTS + "\n" + FUNCS + "\n" + PRELUDE + body)


@unittest.skipUnless(H.NODE, "node not installed")
class PhonePage(unittest.TestCase):
    def test_normalise_twin_agrees_with_python(self):
        samples = ["0412 574 104", "+61 412 574 104", "61412574104", "412574104",
                   "(03) 9376 9500", "9376 9500", "9376 950", "", "fred@hotmail.com",
                   "+61 3 9376-9500"]
        got = _run("console.log(JSON.stringify(%s.map(normalisePhone)));" % json.dumps(samples))
        self.assertEqual(got, [A.normalise_phone(s) for s in samples])

    def test_row_text(self):
        got = _run("""
          var r = {}; RES.matches.forEach(function(m){ r[m.kind + m.id] = phoneMatchLabel(m); });
          console.log(JSON.stringify(r));""")
        self.assertEqual(got["crew5177"], "Crew · Camilleri, Emil · EIN 3315 · mobile")
        self.assertEqual(got["crew6000"], "Crew · Able, Old · EIN 1 · work phone · inactive")
        self.assertEqual(got["contact8051"],
                         "Contact · Brown, Monty · Gig Power, Other Co · mobile, phone")
        self.assertEqual(got["customer1618"], "Customer · Gig &amp; Power · phone")   # harness decode is identity
        self.assertEqual(got["applicanta2"], "Applicant · Monty Brown · Crew (converted)")
        self.assertEqual(got["staff12"], "Staff · Zed, Office")

    def test_who_may_open_what(self):
        got = _run("""
          var out = {};
          ['admin','operations','leadership'].forEach(function(c){
            window._cohort = c;
            out[c] = RES.matches.filter(phoneCanOpen).map(function(m){ return m.kind; });
          });
          window._cohort = 'operations';
          RES.matches.forEach(phoneOpen);
          out.opened = _opened;
          console.log(JSON.stringify(out));""")
        self.assertEqual(got["admin"], ["crew", "crew", "contact", "customer", "applicant"])
        self.assertEqual(got["operations"], ["applicant"])
        self.assertEqual(got["leadership"], [])
        self.assertEqual(got["opened"], [["applicant", "a2"]])

    def test_renderer_buttons_partial_and_none(self):
        got = _run("""
          window._cohort = 'operations';
          var ops = renderPhoneMatches(Object.assign({}, RES, {partial:['applicants']}));
          window._cohort = 'admin';
          var adm = renderPhoneMatches(RES, {kinds:['contact'], note:'Matched by phone number'});
          var none = renderPhoneMatches({typed:'0412574104', matches:[], partial:[]}, {kinds:['customer']});
          var n = function(s){ return (s.match(/>Open</g) || []).length; };
          console.log(JSON.stringify({ops: n(ops), adm: n(adm), opsHtml: ops, admHtml: adm, none: none}));""")
        self.assertEqual(got["ops"], 1)
        self.assertIn("Applicants couldn’t be searched.", got["opsHtml"])
        self.assertEqual(got["adm"], 1)
        self.assertIn("Matched by phone number", got["admHtml"])
        self.assertNotIn("Camilleri", got["admHtml"])
        self.assertIn("No customer has 0412 574 104", got["none"])

    def test_palette_digit_boundary(self):
        got = _run("""
          var out = {};
          window._cohort = 'admin';
          ['38965', '12345678', '412574104', '0412 574 104', '#38965'].forEach(function(q){
            out[q] = {ph: phonePaletteRows(q).map(function(r){ return r.label; }),
                      obi: obiPaletteRows(q).map(function(r){ return r.label; })};
          });
          window._cohort = 'operations';
          out.ops = {ph: phonePaletteRows('0412574104').length, obi: obiPaletteRows('38965').length};
          window._cohort = 'leadership';
          out.lead = phonePaletteRows('0412574104').length;
          window._cohort = 'operations';
          _phState = {q:'0412574104', status:'done', res: RES};
          out.done = phonePaletteRows('0412574104').map(function(r){ return [r.ph, r.inert ? 1 : 0]; });
          _phState = {q:'0412574104', status:'done', res:{matches:[], partial:[]}};
          out.empty = phonePaletteRows('0412574104').map(function(r){ return r.label; });
          // Test 12: a source that wasn't searched is not named in the no-match line.
          _phState = {q:'0412574104', status:'done', res:{matches:[], partial:['applicants']}};
          out.noApp = phonePaletteRows('0412574104').map(function(r){ return r.label; });
          _phState = {q:'0412574104', status:'done', res:{matches:[], partial:['smartstaff']}};
          out.noSS = phonePaletteRows('0412574104').map(function(r){ return r.label; });
          out.contactGone = phoneNoneText('0412574104', ['contact'], ['smartstaff']);
          console.log(JSON.stringify(out));""")
        self.assertEqual(got["38965"], {"ph": [], "obi": ["Call or booking #38965"]})
        self.assertEqual(got["12345678"], {"ph": [], "obi": ["Call or booking #12345678"]})
        self.assertEqual(got["412574104"], {"ph": ["Who is 412574104?"], "obi": []})       # §B
        self.assertEqual(got["0412 574 104"]["obi"], [])
        self.assertEqual(got["0412 574 104"]["ph"], ["Who is 0412 574 104?"])
        self.assertEqual(got["ops"], {"ph": 1, "obi": 0})
        self.assertEqual(got["lead"], 0)
        # operations: only the applicant row is openable
        self.assertEqual(got["done"], [["inert", 1], ["inert", 1], ["inert", 1],
                                       ["inert", 1], ["open", 0], ["inert", 1]])
        self.assertEqual(got["empty"], ["No crew, contact, customer or applicant has 0412 574 104"])
        self.assertEqual(got["noApp"], ["Applicants couldn\u2019t be searched.",
                                        "No crew, contact or customer has 0412 574 104"])
        self.assertEqual(got["noSS"], ["Crew, contacts and customers couldn\u2019t be searched.",
                                       "No applicant has 0412 574 104"])
        self.assertEqual(got["contactGone"], "")

    def test_manage_box_states(self):
        got = _run("""
          window._cohort = 'admin';
          var out = {};
          out.name = phoneManageBlock('b', 'Smith', 'contact');
          out.short = phoneManageBlock('b', '9376 9500', 'contact');
          out.hint = phoneManageBlock('b', '0412574104', 'contact');
          _phManage.b = {q:'0412574104', status:'done', res: RES};
          out.done = phoneManageBlock('b', '0412574104', 'contact');
          out.stale = phoneManageBlock('b', '0412574105', 'contact');
          console.log(JSON.stringify(out));""")
        self.assertIsNone(got["name"])
        self.assertIsNone(got["short"])
        self.assertIn("Press Enter to look up this number", got["hint"])
        self.assertIn("Matched by phone number", got["done"])
        self.assertIn("Brown, Monty", got["done"])
        self.assertNotIn("Camilleri", got["done"])
        self.assertIn("Press Enter", got["stale"])

    def test_crew_search_phone(self):
        got = _run("""
          var c = {name:'Camilleri, Emil', ein:3315, phone:'0412 574 104'};
          var out = {};
          ['0412574104', '+61412574104', '412574104', '0412 574 104', '574 104', '0412 574',
           '0412574105', '3315', 'camil'].forEach(function(q){ out[q] = crewMatchesQuery(c, q); });
          console.log(JSON.stringify(out));""")
        for q in ("0412574104", "+61412574104", "412574104", "0412 574 104", "574 104",
                  "0412 574", "3315", "camil"):
            self.assertTrue(got[q], q)
        self.assertFalse(got["0412574105"])


if __name__ == "__main__":
    unittest.main()
