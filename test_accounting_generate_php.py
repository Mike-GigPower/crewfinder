#!/usr/bin/env python3
"""generate-invoice.php's own invariants, read out of the file.

BRIEF-accounting-slice-b.md §7 ("PHP (static)"). These cannot be tested by
running anything: the file needs global.php, a SmartStaff session and a
MariaDB. What CAN be checked on this machine is the shape it relies on, and
every item below is a bug that has actually bitten this codebase before.

THE ONE THAT MATTERS: a named lock that is not released. GET_LOCK holds until
the connection closes, so a Generate that die()s on a path with no
RELEASE_LOCK would leave the booking refusing `busy` for as long as PHP keeps
the connection pooled. The file is written with exactly two exits, both of
which release, plus a shutdown function — and this test asserts there is no
third way out.

Run:  python3 test_accounting_generate_php.py
"""
import io
import os
import re
import shutil
import subprocess
import unittest

HERE  = os.path.dirname(os.path.abspath(__file__))
SS    = os.path.join(HERE, "smartstaff")
PHP   = shutil.which("php")

GEN   = os.path.join(SS, "generate-invoice.php")
LIST  = os.path.join(SS, "list-ready-to-invoice.php")
LIB   = os.path.join(SS, "accounting-ready-lib.php")
SLICE_A = [os.path.join(SS, f) for f in ("list-invoices.php", "get-invoice.php")]

ENDPOINTS = [GEN, LIST]
ALL_NEW   = [GEN, LIST, LIB]

# Slice C0: ONE gate, in one lib, and every accounting endpoint calls it with
# its own area. The old parity tests compared a userID set copied into five
# places; there is no set to compare any more, so what is checked instead is
# that the copies are really gone and that each file names the right area.
ACCESS_LIB = os.path.join(SS, "accounting-access-lib.php")
GATED = {
    "list-invoices.php":         "invoicing",
    "get-invoice.php":           "invoicing",
    "list-ready-to-invoice.php": "invoicing",
    "generate-invoice.php":      "invoicing",
    "list-pay-runs.php":         "payroll",
    "get-pay-run.php":           "payroll",
    # 3 Dec 2026: Performance became Accounting > Dashboard, so its endpoint
    # joined the gate. It was goat_can_read_all() -- admin, leadership and
    # operations -- and it is the only file here that was NOT already
    # admin-only, which is why §0's "ops and leadership lose Performance"
    # is a change to this file and not just to the app.
    "get-performance.php":       "dashboard",
}
# Spelled in two halves so this file does not itself match the grep in
# test_the_retired_user_set_is_gone_from_every_tracked_file.
RETIRED = "GOAT_" + "ACCOUNTING_USERS"

# Every PHP file slice C0 wrote or touched. Nothing else linted these: the
# slice B list above is three files, and a converted endpoint that no longer
# parses is a 500 on a page Mike uses weekly.
GET_ACCESS = os.path.join(SS, "get-accounting-access.php")
SET_ACCESS = os.path.join(SS, "set-accounting-access.php")
C0_PHP = [ACCESS_LIB, GET_ACCESS, SET_ACCESS] + \
         [os.path.join(SS, f) for f in sorted(GATED)]


def read(path):
    with io.open(path, encoding="utf-8") as fh:
        return fh.read()


def strip_comments(src):
    """The source without /* ... */ blocks or // lines.

    The file's comments talk ABOUT die() and RELEASE_LOCK at length, so every
    grep below would match prose rather than code without this.
    """
    src = re.sub(r"/\*.*?\*/", "", src, flags=re.S)
    return re.sub(r"(?m)//.*$", "", src)


class TheLockIsAlwaysReleased(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.src  = read(GEN)
        cls.code = strip_comments(cls.src)

    def test_the_lock_is_taken_with_get_lock_and_a_wait(self):
        self.assertIn("GET_LOCK(", self.code)
        self.assertRegex(self.code, r"\$GOAT_GEN_LOCK_WAIT\s*=\s*10")

    def test_only_an_exact_one_counts_as_holding_it(self):
        """0 is a timeout and NULL is an error; both mean someone else may be
        mid-write, so neither may proceed."""
        self.assertRegex(self.code, r"\(int\)\s*\$got\s*!==\s*1")
        self.assertIn("'busy'", self.code)

    def test_there_is_a_release_function_and_a_shutdown_hook(self):
        self.assertIn("function gen_release_lock()", self.code)
        self.assertIn("register_shutdown_function('gen_release_lock')", self.code)
        self.assertIn("RELEASE_LOCK(", self.code)

    def test_every_die_is_inside_gen_fail_or_gen_ok(self):
        """THE INVARIANT. Both of those release the lock first, so if no other
        function can die(), no exit can skip the release.

        Brace-matched rather than grepped by line, because a die() added to a
        new helper three months from now is exactly the regression this is
        here to catch.
        """
        spans = {}
        for name in ("gen_fail", "gen_ok"):
            i = self.code.index("function %s(" % name)
            j = self.code.index("{", i)
            depth, k = 0, j
            while k < len(self.code):
                if self.code[k] == "{":
                    depth += 1
                elif self.code[k] == "}":
                    depth -= 1
                    if depth == 0:
                        break
                k += 1
            spans[name] = (i, k)

        stray = []
        for m in re.finditer(r"\b(?:die|exit)\s*\(", self.code):
            at = m.start()
            if not any(a <= at <= b for a, b in spans.values()):
                line = self.code[:at].count("\n") + 1
                stray.append((line, self.code[at:at + 60]))

        self.assertEqual(stray, [], "a die()/exit() outside gen_fail/gen_ok "
                                   "would skip the lock release: %r" % (stray,))

    def test_gen_fail_and_gen_ok_both_release_before_they_die(self):
        for name in ("gen_fail", "gen_ok"):
            i = self.code.index("function %s(" % name)
            body = self.code[i:i + 700]
            rel  = body.index("gen_release_lock()")
            die  = body.index("die(")
            self.assertLess(rel, die, name)

    def test_the_lock_name_carries_the_database(self):
        """Test and prod share one MariaDB server and named locks are
        server-wide (callout.php l. 31), so an unqualified name would let a
        test Generate make a real one wait."""
        self.assertIn("SELECT DATABASE()", self.code)
        self.assertRegex(self.code, r"'goat_gen_inv_'\s*\.\s*\$dbName")

    def test_the_lock_name_is_cut_to_fit(self):
        """MariaDB lock names are limited to 64 characters."""
        self.assertRegex(self.code, r"substr\(preg_replace\(.*?,\s*\$dbName\),\s*0,\s*30\)")


class TheGuardsAreInThisOrder(unittest.TestCase):
    """§3.2: lock, re-read, note the max id, write, read back. Out of order,
    each guard stops working: re-reading BEFORE the lock would let two
    requests both pass it."""

    @classmethod
    def setUpClass(cls):
        cls.code = strip_comments(read(GEN))

    def at(self, needle):
        return self.code.index(needle)

    def test_the_lock_comes_before_the_state_is_read(self):
        self.assertLess(self.at("GET_LOCK("), self.at("goat_ready_scan("))

    def test_the_state_is_read_before_the_write(self):
        self.assertLess(self.at("goat_ready_scan("),
                        self.at("generateAccountingData("))

    def test_the_max_invoice_id_is_noted_before_the_write(self):
        self.assertLess(self.at("COALESCE(MAX(id), 0)"),
                        self.at("generateAccountingData("))

    def test_the_read_back_comes_after_the_write(self):
        self.assertLess(self.at("generateAccountingData("),
                        self.at("'new invoice'"))

    def test_post_only(self):
        self.assertRegex(self.code, r"\$method\s*!==\s*'POST'")
        self.assertIn("405", self.code)

    def test_both_inputs_are_validated_before_the_database_is_touched(self):
        self.assertLess(self.at("[0-9a-f]{40}"), self.at("goat_ready_connect("))
        self.assertIn("'bad_booking_id'", self.code)
        self.assertIn("'bad_fingerprint'", self.code)

    def test_success_is_never_assumed(self):
        """The class returns nothing and reports nothing, so `ok` is decided by
        the read-back alone."""
        self.assertRegex(self.code, r"'ok'\s*=>\s*\(count\(\$failed\) < 1\)")

    def test_the_class_is_checked_for_before_it_is_called(self):
        """No ajax/crew endpoint has ever used a legacy class, so whether
        global.php loads it under SS_NO_SMARTY is checked, not assumed."""
        self.assertLess(self.at("class_exists('accounting')"),
                        self.at("accounting::getInstance()"))
        self.assertIn("'class_unavailable'", self.code)

    def test_exactly_one_new_invoice_row_is_required(self):
        self.assertIn("new invoice rows were created, not one", self.code)

    def test_the_money_check_is_skipped_when_the_prediction_is_not_exact(self):
        """A false alarm on an invoice that cannot be rolled back is worse
        than no check: mixed crew groups and NULL `calculated` make the
        class's own figure unpredictable in SQL."""
        self.assertRegex(self.code, r"\$expectedExact\s*=")
        self.assertRegex(self.code, r"&&\s*\$expectedExact")
        self.assertIn("'money_checked'", self.code)

    def test_one_log_line_per_generate(self):
        self.assertRegex(self.code, r"error_log\('generate-invoice: booking '")


class HouseRules(unittest.TestCase):
    """The same checks every new ajax/crew file in this repo gets."""

    def test_global_php_is_included_exactly_once_in_each_endpoint(self):
        for p in ENDPOINTS:
            self.assertEqual(read(p).count("include('../../global.php')"), 1,
                             os.path.basename(p))

    def test_the_lib_does_not_include_global_php(self):
        """It is included BY the endpoints; a second include would run
        global.php twice."""
        self.assertEqual(read(LIB).count("include('../../global.php')"), 0)

    def test_ss_no_smarty_is_defined_above_the_include(self):
        for p in ENDPOINTS:
            src = read(p)
            self.assertLess(src.index("define('SS_NO_SMARTY', true)"),
                            src.index("include('../../global.php')"),
                            os.path.basename(p))

    def test_every_gated_endpoint_calls_the_one_gate_with_its_area(self):
        """Slice C0 replaced two hand-written checks per file with one call.
        A file that did its own check again would be a second gate nobody
        would think to widen."""
        for name, area in GATED.items():
            code = strip_comments(read(os.path.join(SS, name)))
            self.assertIn("goat_accounting_gate('%s')" % area, code, name)
            # the lib has to be included, or the call is a fatal error
            self.assertIn("accounting-access-lib.php", code, name)
            # and the file still sends the refusal with its OWN fail function
            self.assertIn("$gate['code']", code, name)

    def test_no_gated_endpoint_checks_the_cohort_by_hand_any_more(self):
        """The gate answers 'Admin only' itself. A leftover cohort check would
        shadow it and send a 403 the lib never decided."""
        for name in GATED:
            code = strip_comments(read(os.path.join(SS, name)))
            self.assertNotIn("goat_user_cohort() !== 'admin'", code, name)
            self.assertNotIn("'Not enabled for this account'", code, name)

    def test_the_retired_user_set_is_gone_from_every_tracked_file(self):
        """THE WHOLE POINT OF C0. One copy left behind is one place that still
        has to be edited to add a person, which is what this slice removed.
        Tracked files only: an untracked local probe is not part of the repo
        (finding S1), and the check Mike runs is `git grep`."""
        out = subprocess.run(["git", "grep", "-l", RETIRED],
                             cwd=HERE, capture_output=True, text=True)
        # git grep exits 1 when it finds nothing, which is the pass.
        self.assertEqual(out.stdout.strip(), "", out.stdout)

    def test_the_owners_array_is_mike_and_joe(self):
        """Mike (10261) and Joe (10260), the latter added 3 Dec 2026 on Mike's
        say-so (C0 Q1). Widening ownership is a deliberate code change."""
        m = re.search(r"\$GOAT_ACCOUNTING_OWNERS\s*=\s*array\(([^)]*)\)",
                      read(ACCESS_LIB))
        self.assertIsNotNone(m)
        got = sorted(int(x) for x in m.group(1).split(",") if x.strip())
        self.assertEqual(got, [10260, 10261])

    def test_the_area_names_are_the_three(self):
        """Invoicing, Payroll and -- from 3 Dec 2026 -- Dashboard (§2.2).

        THE ORDER MATTERS: goat_accounting_areas_for() builds its answer by
        walking this list, and app.py's ACCOUNTING_AREAS filters through the
        same order, so this is what decides the order the Access blocks and
        the area ticks are drawn in.

        An owner gets whatever this returns, so adding a name here hands it to
        Mike and Joe on the next deploy with no grant and no migration -- which
        is why chk_gaa_area has to be widened FIRST (§6 step 1).
        """
        m = re.search(
            r"function goat_accounting_area_names\(\)\s*\{\s*return\s*array\(([^)]*)\)",
            read(ACCESS_LIB))
        self.assertIsNotNone(m, "goat_accounting_area_names() not found")
        got = [x.strip().strip("'\"") for x in m.group(1).split(",") if x.strip()]
        self.assertEqual(got, ["invoicing", "payroll", "dashboard"])

    def test_the_migration_widens_the_area_constraint_to_the_same_three(self):
        """The CHECK and the lib cannot be allowed to disagree: a name the lib
        offers and the constraint refuses is a grant that fails at the INSERT,
        after set-accounting-access.php has already accepted it."""
        sql = read(os.path.join(SS, "MIGRATION-accounting-access-dashboard.sql"))
        m = re.search(
            r"ADD CONSTRAINT `chk_gaa_area`\s*\n?\s*CHECK \(`area` IN \(([^)]*)\)",
            sql)
        self.assertIsNotNone(m, "the ADD CONSTRAINT statement was not found")
        got = [x.strip().strip("'\"") for x in m.group(1).split(",") if x.strip()]
        self.assertEqual(sorted(got), ["dashboard", "invoicing", "payroll"])
        # And it drops the old one by name first, or the ADD fails on a
        # duplicate symbol.
        self.assertIn("DROP CONSTRAINT `chk_gaa_area`", sql)

    def test_the_lib_never_uses_curdate(self):
        """expires_on is a MELBOURNE day (C0-2). CURDATE() is the database
        server's idea of today, which is the one thing this must not use."""
        code = strip_comments(read(ACCESS_LIB))
        self.assertNotIn("CURDATE", code.upper())
        self.assertIn("Australia/Melbourne", read(ACCESS_LIB))

    def test_the_owners_come_back_with_their_names(self):
        """An owner MAKES grants and never holds one, so there is no grant row
        to read a name off and the Access tab drew Mike as "#10261". One
        lookup by id, and the entry survives a missing users row so that the
        owner list stays the authority on who owns Accounting."""
        code = strip_comments(read(GET_ACCESS))
        self.assertIn("SELECT id, firstname, lastname FROM users", code)
        self.assertIn("$out['owners'] = $ownerRows", code)
        # Not the bare id list it used to be.
        self.assertNotIn("array_values($owners)", code)

    def test_the_owner_lookup_binds_its_ids(self):
        """The ids are ints from code, not input, but an IN list built by
        string concatenation is the habit that goes wrong the first time one
        of them is not."""
        code = strip_comments(read(GET_ACCESS))
        self.assertIn("array_fill(0, count($owners), '?')", code)
        self.assertIn("array_map('intval', $owners)", code)

    @unittest.skipUnless(PHP, "php not installed")
    def test_every_c0_php_file_lints(self):
        """The lib, the two new endpoints, and all six converted ones. The
        server is PHP 5.6 and the local php is 8.x, so this catches a broken
        file but not 5.6-only syntax -- test_no_php_7_only_syntax does that."""
        for path in C0_PHP:
            out = subprocess.run([PHP, "-l", path], capture_output=True, text=True)
            self.assertEqual(out.returncode, 0,
                             "%s: %s" % (os.path.basename(path), out.stdout))

    def test_no_php_7_only_syntax_in_the_c0_files(self):
        """Same rules as ALL_NEW: the server is 5.6 and the local php would
        accept every one of these quietly."""
        for path in C0_PHP:
            code = strip_comments(read(path))
            name = os.path.basename(path)
            self.assertNotIn("??", code, name)
            self.assertNotIn("?->", code, name)
            self.assertNotRegex(code, r"=>\s*\[", name)
            self.assertNotRegex(code, r"=\s*\[\s*\]", name)

    def test_the_lib_checks_goat_pdo_for_null(self):
        """goat_pdo() returns NULL when it cannot resolve credentials rather
        than throwing (finding S6), so without this check a dead database is a
        PHP fatal instead of the 500 the gate promises."""
        code = strip_comments(read(ACCESS_LIB))
        self.assertIn("=== null", code)
        self.assertIn("throw new RuntimeException", code)

    def test_no_php_7_only_syntax(self):
        """The server is PHP 5.6; the local php is 8.x and would accept all of
        this quietly."""
        for p in ALL_NEW:
            code = strip_comments(read(p))
            name = os.path.basename(p)
            self.assertNotIn("??", code, name)
            self.assertNotIn("<=>", code.replace("g.vmin <=> g.vmax", ""), name)
            self.assertNotRegex(code, r"=>\s*\[", name)
            self.assertNotRegex(code, r"=\s*\[\s*\]", name)
            self.assertNotIn("?->", code, name)
            self.assertNotIn("str_contains", code, name)

    def test_tabs_not_spaces(self):
        for p in ALL_NEW:
            lines = [l for l in read(p).split("\n")
                     if l.startswith("    ") and not l.startswith("\t")]
            self.assertEqual(lines, [], os.path.basename(p))

    def test_the_read_only_endpoint_writes_nothing(self):
        """list-ready-to-invoice.php and the lib are READS. One stray UPDATE
        in the lib would be run by BOTH endpoints."""
        for p in (LIST, LIB):
            code = strip_comments(read(p)).upper()
            # Word-boundaried: the JSON key `truncated` is not a TRUNCATE.
            for verb in (r"INSERT\s+INTO", r"\bUPDATE\b", r"DELETE\s+FROM",
                         r"REPLACE\s+INTO", r"\bTRUNCATE\b", r"\bDROP\b",
                         r"\bGET_LOCK\b"):
                self.assertIsNone(re.search(verb, code),
                                  (os.path.basename(p), verb))

    def test_the_sums_are_not_cast_to_float_in_php(self):
        """fix 1: mysqli returns a DECIMAL as a string, and (float) would put
        it into a double where json_encode could print 32783.950000000004."""
        code = strip_comments(read(LIB))
        self.assertIn("(string) $row['expected_charge']", code)
        self.assertNotRegex(code, r"\(float\)\s*\$row\['expected_charge'\]")

    # The columns and JSON fields whose values started life as a single-
    # precision FLOAT or a JSON double. Multiplying two of these inside SQL is
    # what put invoice #34334 a cent out (fix 1); an integer qty or a COUNT(*)
    # times an already-DECIMAL expression is exact and needs no cast.
    FLOATY = (r"(?:jt\.t|jt\.co|chargeout_rate|hours|flatrate"
              r"|day_chargeout|day_hours)")

    def test_no_float_column_is_ever_a_bare_factor(self):
        """The other half of fix 1. A bare `jt.t * jt.co` would accumulate
        single-precision error over a booking's worth of lines, so every
        float-origin value is CAST to DECIMAL before it is multiplied."""
        for p in (LIB, GEN):
            code = strip_comments(read(p))
            name = os.path.basename(p)
            for pat in (self.FLOATY + r"\s*\*", r"\*\s*" + self.FLOATY):
                for m in re.finditer(pat, code):
                    self.fail("%s: %r is multiplied without a CAST (near %r)"
                              % (name, m.group(0),
                                 code[max(0, m.start() - 60):m.end() + 20]))

    def test_the_casts_are_actually_there(self):
        """Otherwise the test above would pass on a file with no maths at
        all."""
        self.assertIn("CAST(jt.t AS DECIMAL(14,6))", read(LIB))
        self.assertIn("CAST(jt.co AS DECIMAL(12,4))", read(LIB))
        self.assertIn("CAST(chargeout_rate AS DECIMAL(12,4))", read(GEN))
        self.assertIn("CAST(flatrate AS DECIMAL(12,4))", read(GEN))

    @unittest.skipUnless(PHP, "php not installed")
    def test_every_file_lints(self):
        for p in ALL_NEW:
            out = subprocess.run([PHP, "-l", p], capture_output=True, text=True)
            self.assertEqual(out.returncode, 0,
                             "%s: %s" % (os.path.basename(p), out.stdout))


class ThePredictionMirrorsTheClass(unittest.TestCase):
    """accounting-ready-lib.php exists to predict generateAccountingData().
    These assert it still quotes the conditions it is copying, so a change to
    the class shows up as a failing test rather than as a wrong invoice."""

    @classmethod
    def setUpClass(cls):
        cls.lib   = read(LIB)
        cls.code  = strip_comments(cls.lib)
        cls.klass = read(os.path.join(SS, "classes", "class.accounting.php"))

    def test_the_crew_status_condition_is_the_classs_own(self):
        """l. 406 / l. 440: confirmed crew, and cancellations still paid or
        charged. Compared with whitespace removed, so formatting does not
        matter but the logic does."""
        squash = lambda s: re.sub(r"\s+", "", s)
        want = squash("(call_crew_map.status=5 OR (call_crew_map.status=9 AND "
                      "call_crew_map.prev_status=5 AND (call_crew_map.cancel_pay=1 "
                      "OR call_crew_map.cancel_charge=1)))")
        self.assertIn(want, squash(self.klass),
                      "the class's condition changed — re-read l. 406")
        got = squash("(m.status = 5 OR (m.status = 9 AND m.prev_status = 5 AND "
                     "(m.cancel_pay = 1 OR m.cancel_charge = 1)))")
        self.assertIn(got, squash(self.code))

    def test_the_grouping_key_is_the_classs_own(self):
        """l. 408. If the class ever adds a column here, qty changes and the
        expected amount with it."""
        squash = lambda s: re.sub(r"\s+", "", s)
        self.assertIn(squash("GROUP BY accounting.callID, call_crew_map.on, "
                             "call_crew_map.off, CONCAT(call_crew_map.on, "
                             "call_crew_map.off, call_crew_map.break, "
                             "call_crew_map.break_night), accounting.day_hours, "
                             "accounting.day_chargeout"),
                      squash(self.klass),
                      "the class's GROUP BY changed — re-read l. 408")
        self.assertIn(squash("GROUP BY r.callID, r.m_on, r.m_off, CONCAT(r.m_on, "
                             "r.m_off, r.m_break, r.m_break_night), r.day_hours, "
                             "r.day_chargeout"),
                      squash(self.code))

    def test_no_query_result_is_counted(self):
        """db::select() returns NULL when nothing matches, and count(NULL) is a
        fatal TypeError on PHP 8. In generateAccountingData() that stopped after
        the invoice row was written and the calls were attached to it, leaving
        the booking stuck."""
        code = strip_comments(self.klass)
        self.assertEqual(re.findall(r"\b(?:count|sizeof)\(\$\w+\)", code), [])
        self.assertEqual(len(re.findall(r"if \(! empty\(\$\w+\)\)", code)), 7)

    def test_regenerating_an_invoice_uses_only_its_own_calls(self):
        """SmartStaff's accounting.php has a Generate button beside every existing
        invoice. selectFirst('call_list', 'id=...') passed the condition as the
        TABLE, so the query always failed and the invoice was rebuilt from every
        locked call on the booking, including another invoice's calls."""
        code = " ".join(strip_comments(self.klass).split())
        self.assertIn("selectFirst('call_list', 'invoices', 'id='", code)
        # sc() would quote the whole list, and MySQL then matches only its first id.
        self.assertIn("'calls.id IN (' . implode(',', $callIDs) . ')'", code)
        self.assertNotIn("sc($callList) . ')'", code)
        self.assertNotIn("$callList = '1'", code)
        # Its lines are deleted only once its calls are known.
        self.assertLess(code.index("if (empty($callIDs)) { return;"),
                        code.index("delete('invoice_lines', 'invoiceID='"))
        # A closed call not yet invoiced must not be marked as invoiced.
        self.assertIn("(isset($callIDs) ? ' AND ' . $callList : '')", code)

    def test_the_call_list_rule_is_locked_and_uninvoiced(self):
        """l. 366: call_locked = 1 AND invoiceID = 0 — NOT invoice_generated."""
        self.assertIn("call_locked=1 AND invoiceID = 0", self.klass)

    def test_the_lines_query_still_does_not_filter_on_invoiceid(self):
        """THE REASON A STUCK CALL BLOCKS ITS BOOKING. If the class ever starts
        filtering on invoiceID, this slice is over-cautious and the blocked
        path can go."""
        i = self.klass.index("calls.invoice_generated=0 AND calls.call_locked=1")
        self.assertNotIn("invoiceID", self.klass[i:i + 400])

    def test_the_lib_names_the_lines_it_copied_from(self):
        for ref in ("l. 366", "l. 406", "l. 408", "l. 604"):
            self.assertIn(ref, self.lib, ref)

    def test_the_legacy_null_calculated_branch_is_accounted_for(self):
        """The class re-prices day/night hours in PHP and substitutes Sunday
        and public-holiday rates when `calculated` is NULL, which SQL cannot
        reproduce — so those rows are counted, not priced."""
        self.assertIn("null_calc", self.code)
        self.assertIn("expected_exact", self.code)
        self.assertIn("is_pubhol", self.klass)


if __name__ == "__main__":
    unittest.main(verbosity=2)
