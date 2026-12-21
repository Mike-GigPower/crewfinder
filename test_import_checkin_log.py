#!/usr/bin/env python3
"""Import from check-in: crew boss declines and the check-in log's flags
(Crew Hub feed fields `declined`, `log_flags`, `log_runs` — 21 Dec 2026,
claude/DESIGN-checkin-action-log.md).

  - a declined row: one info flag saying who, why and when, instead of
    "rostered, never tapped" / "no longer on the roster"; never a tab row
  - log flags: 'not_saved' holds the row (warn); every other kind is info
  - log runs become card notes with no name
  - an older feed without the fields behaves exactly as before

Made-up booking 90001, calls 9001x, EINs 90001+, invented names only.
Run: python3 test_import_checkin_log.py
"""
import unittest

import checkin_import as C

NOW = C.parse_iso("2026-11-24T07:30:00+11:00")
SCHED = C.parse_iso("2026-11-23T10:00:00+11:00")


def _row(ein, state="off", **kw):
    row = {"user_id": 80000 + ein, "ein": ein, "lastname": "Alpha", "firstname": "Ada",
           "unbooked": False, "on_roster": True, "state": state,
           "tapped_on": "2026-11-23T10:00:00+11:00", "tapped_off": "2026-11-23T15:00:00+11:00",
           "on_corrected": False, "off_corrected": False, "late": False, "late_source": None,
           "paid_on": "2026-11-23T10:00:00+11:00", "paid_off": "2026-11-23T15:00:00+11:00",
           "paid_hours": 5, "breaks": [], "under_4h": False, "note": ""}
    row.update(kw)
    return row


DECLINED = {"reason": "transport", "reason_label": "Transport", "note": "Car broke down",
            "at": "2026-11-23T08:45:00+11:00", "by_user_id": 90999, "by_name": "Boss, Bo"}


class Declined(unittest.TestCase):
    def test_declined_is_one_info_flag_not_missing(self):
        r = _row(90001, state="not_on", on_roster=False, paid_on=None, paid_off=None,
                 tapped_on=None, tapped_off=None, declined=DECLINED)
        fl = C.row_flags(r, SCHED, NOW)
        self.assertEqual([f["code"] for f in fl], ["declined"])
        self.assertEqual(fl[0]["level"], "info")
        self.assertEqual(fl[0]["text"],
                         "declined (rang in): Transport — Car broke down · 08:45 by Boss, Bo")

    def test_declined_without_note_or_name(self):
        d = dict(DECLINED, note=None, by_name="")
        self.assertEqual(C.declined_text(d), "declined (rang in): Transport · 08:45")

    def test_declined_rows_never_reach_the_tabs(self):
        feed = {"calls": [{"call_id": 90011, "call_name": "Load In",
                           "scheduled_start": "2026-11-23T10:00:00+11:00",
                           "rows": [_row(90001), _row(90002, state="not_on", on_roster=False,
                                                       paid_on=None, paid_off=None, declined=DECLINED)]}]}
        tabs = C.convert_feed(feed)["tabs"]
        self.assertEqual([r["ein"] for r in tabs[0]["rows"]], [90001])


class LogFlags(unittest.TestCase):
    def test_not_saved_holds_others_inform(self):
        r = _row(90001, log_flags=[
            {"kind": "not_saved", "text": "Shown on the phone but not saved: They're not signed on", "at": "x"},
            {"kind": "wrong_mode", "text": "Scanned in Sign-on mode but already signed on — meant Sign-off?", "at": "x"},
            {"kind": "two_phones", "text": "Two phones within 2 min", "at": "x"},
        ])
        fl = [f for f in C.row_flags(r, SCHED, NOW) if f["code"].startswith("log_")]
        self.assertEqual([(f["code"], f["level"]) for f in fl],
                         [("log_not_saved", "warn"), ("log_wrong_mode", "info"), ("log_two_phones", "info")])
        self.assertTrue(fl[1]["text"].startswith("log: Scanned in Sign-on mode"))

    def test_a_clean_row_and_an_old_feed_have_no_log_flags(self):
        self.assertEqual(C.row_flags(_row(90001, log_flags=[]), SCHED, NOW), [])
        self.assertEqual(C.row_flags(_row(90001), SCHED, NOW), [])

    def test_runs_become_nameless_card_notes(self):
        feed = {"calls": [{"call_id": 90011, "call_name": "Load In",
                           "scheduled_start": "2026-11-23T10:00:00+11:00",
                           "rows": [_row(90001)],
                           "log_runs": [{"kind": "wrong_mode", "at": "x",
                                         "text": "5 scans 15:00–15:04 wrote nothing — looks like the sheet was left in Sign-on mode"}]}]}
        preview = {"calls": [{"call_id": 90011, "matched": [{"ein": 90001}], "unmatched": [], "skipped": []}]}
        C.attach_flags(preview, feed, now=NOW)
        notes = preview["calls"][0]["checkin_notes"]
        self.assertEqual(len(notes), 1)
        self.assertEqual(notes[0]["name"], "")
        self.assertIsNone(notes[0]["ein"])
        self.assertIn("left in Sign-on mode", notes[0]["text"])

    def test_a_declined_person_is_named_in_the_card_notes(self):
        feed = {"calls": [{"call_id": 90011, "call_name": "Load In",
                           "scheduled_start": "2026-11-23T10:00:00+11:00",
                           "rows": [_row(90002, state="not_on", on_roster=False, paid_on=None,
                                         paid_off=None, lastname="Bravo", firstname="Ben", declined=DECLINED)]}]}
        preview = {"calls": [{"call_id": 90011, "matched": [], "unmatched": [], "skipped": []}]}
        C.attach_flags(preview, feed, now=NOW)
        notes = preview["calls"][0]["checkin_notes"]
        self.assertEqual([n["code"] for n in notes], ["declined"])
        self.assertEqual(notes[0]["ein"], 90002)
        self.assertIn("Transport", notes[0]["text"])


if __name__ == "__main__":
    unittest.main()
