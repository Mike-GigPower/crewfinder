"""Travel calls (Estimator D35) in THE GOAT.

    venv/bin/python3 -m unittest test_travel_calls -v

An Estimator "Travel" line imports as a SmartStaff call named "Travel". Crew
from the job are put on it with + Add Crew; it is never offered. So:

  * Clash Rule 2 (long shift needs a 6 h gap) never fires when either side is
    a Travel call. Rules 1, 3 and 4 still apply: travel hours still count
    toward 16 in 24.
  * A Travel call is never "unfilled": not in the Finder's Unfilled Calls, not
    in the Ops lane, not in a day's unfilled count.

Synthetic data only: this repo is public.
"""

import unittest
from datetime import datetime

import app as A


def shift(start, end, name="Load In", venue="Forum"):
    return {"start": start, "end": end, "venue": venue, "call_name": name}


class Rule2SkipsTravel(unittest.TestCase):
    """An 8 h call 08:00-16:00, then a call at 16:00: a 0 h gap."""

    WORK = shift("2026-10-14T08:00:00", "2026-10-14T16:00:00")
    T0 = datetime(2026, 10, 14, 16, 0)
    T1 = datetime(2026, 10, 14, 18, 0)

    def test_work_after_a_long_shift_still_fires_rule_2(self):
        hit, _, rule = A.check_conflict([self.WORK], self.T0, self.T1, "Forum",
                                        target_call_name="Load Out")
        self.assertEqual((hit, rule), (True, 2))

    def test_travel_after_a_long_shift_does_not(self):
        hit, _, rule = A.check_conflict([self.WORK], self.T0, self.T1, "Forum",
                                        target_call_name="Travel")
        self.assertEqual((hit, rule), (False, 0))

    def test_a_long_travel_shift_does_not_fire_it_either(self):
        trav = shift("2026-10-14T08:00:00", "2026-10-14T16:00:00", name="Travel")
        hit, _, _ = A.check_conflict([trav], self.T0, self.T1, "Forum",
                                     target_call_name="Load Out")
        self.assertFalse(hit)

    def test_no_target_name_keeps_the_old_behaviour(self):
        hit, _, rule = A.check_conflict([self.WORK], self.T0, self.T1, "Forum")
        self.assertEqual((hit, rule), (True, 2))

    def test_any_name_containing_travel_skips_rule_2(self):
        """SmartStaff names are free text (interim rule, 10 Dec 2026)."""
        for name in ("Travel", "  Travel ", "Travel to venue", "Travel from venue",
                     "Second day crew travel", "TRAVEL", "Load Out &amp; Travel"):
            hit, _, _ = A.check_conflict([self.WORK], self.T0, self.T1, "Forum",
                                         target_call_name=name)
            self.assertFalse(hit, name)

    def test_a_name_without_travel_still_fires_rule_2(self):
        for name in ("Load Out", "Trav", "Bump Out - Truck"):
            hit, _, rule = A.check_conflict([self.WORK], self.T0, self.T1, "Forum",
                                            target_call_name=name)
            self.assertEqual((hit, rule), (True, 2), name)

    def test_rule_1_still_blocks_an_overlapping_travel_call(self):
        hit, _, rule = A.check_conflict([self.WORK], datetime(2026, 10, 14, 15, 0),
                                        self.T1, "Forum", target_call_name="Travel")
        self.assertEqual((hit, rule), (True, 1))

    def test_rule_4_still_counts_travel_hours(self):
        """12 h of work, then 4.5 h of travel: 16.5 h in 24."""
        work = shift("2026-10-14T06:00:00", "2026-10-14T18:00:00")
        hit, _, rule = A.check_conflict([work], datetime(2026, 10, 14, 18, 0),
                                        datetime(2026, 10, 14, 22, 30), "Forum",
                                        target_call_name="Travel")
        self.assertEqual((hit, rule), (True, 4))

    def test_the_planner_shift_carries_its_call_name(self):
        t = {"start": self.T0, "end": self.T1, "venue": "Forum", "call_name": "Travel"}
        self.assertEqual(A._plan_shift(t)["call_name"], "Travel")


class TravelIsNeverUnfilled(unittest.TestCase):

    def row(self, name, booked=0, required=2):
        return {"booking_id": 1, "call_id": 10, "call_name": name, "booked": booked,
                "required": required, "date_iso": "2026-10-14", "date": "", "time": "",
                "length": 2, "venue": "", "notes": ""}

    def test_bulk_shape(self):
        self.assertTrue(A._bulk_call_to_scrape_shape(self.row("Load In"))["unfilled"])
        self.assertFalse(A._bulk_call_to_scrape_shape(self.row("Travel"))["unfilled"])
        self.assertFalse(A._bulk_call_to_scrape_shape(self.row("Second day crew travel"))["unfilled"])

    def test_day_totals_count_work_but_not_travel(self):
        days = A.ops_day_totals([self.row("Load In"), self.row("Travel")])
        d = days["2026-10-14"]
        self.assertEqual((d["calls"], d["unfilled"]), (2, 1))
        # The seats still show: Travel's required is real, it just isn't chased.
        self.assertEqual(d["required"], 4)


if __name__ == "__main__":
    unittest.main()


class TravelNameRule(unittest.TestCase):
    """The one predicate every THE GOAT caller uses for a SmartStaff name,
    and the Estimator-parity one calc_line keeps."""

    def test_contains_travel_any_case(self):
        import estimator_calc as ec
        for name in ("Travel", "Travel to venue", "Travel from venue",
                     "Second day crew travel", "travelling", "TRAVEL"):
            self.assertTrue(ec.is_travel_call_name(name), name)
        for name in ("", None, "Load In", "Trav", "Show Call"):
            self.assertFalse(ec.is_travel_call_name(name), name)

    def test_calc_line_keeps_the_estimators_exact_rule(self):
        import estimator_calc as ec
        self.assertTrue(ec.is_travel_line({"callName": " Travel "}))
        self.assertFalse(ec.is_travel_line({"callName": "Travel to venue"}))
