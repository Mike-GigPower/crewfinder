#!/usr/bin/env python3
"""get-paid-elsewhere.php and set-paid-elsewhere.php, read out of the files.

BRIEF-accounting-paid-elsewhere.md §7 ("PHP"), in the C0 style of
test_accounting_generate_php.py. Neither file can be run here (it needs
global.php, a SmartStaff session and MariaDB), so what is checked is the shape
the house rules require, plus `php -l` when php is installed. The server is
PHP 5.6 and the local php is newer, so `php -l` on the server is still Mike's
step 6.

Run:  python3 test_accounting_paid_elsewhere_php.py
"""
import io
import os
import re
import shutil
import subprocess
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
SS = os.path.join(HERE, "smartstaff")
PHP = shutil.which("php")

GET = os.path.join(SS, "get-paid-elsewhere.php")
SET = os.path.join(SS, "set-paid-elsewhere.php")
BOTH = [GET, SET]
MIGRATION = os.path.join(SS, "MIGRATION-paid-elsewhere.sql")


def read(path):
    with io.open(path, encoding="utf-8") as fh:
        return fh.read()


def strip_comments(src):
    src = re.sub(r"/\*.*?\*/", "", src, flags=re.S)
    return re.sub(r"(?m)//.*$", "", src)


class HouseRules(unittest.TestCase):

    def test_global_php_is_included_exactly_once(self):
        for p in BOTH:
            self.assertEqual(read(p).count("include('../../global.php')"), 1,
                             os.path.basename(p))

    def test_ss_no_smarty_is_defined_above_the_include(self):
        for p in BOTH:
            src = read(p)
            self.assertLess(src.index("define('SS_NO_SMARTY', true)"),
                            src.index("include('../../global.php')"),
                            os.path.basename(p))

    def test_the_libs_are_included_after_global_php(self):
        for p in BOTH:
            src = read(p)
            g = src.index("include('../../global.php')")
            for lib in ("cohort.php", "goat-db.php", "accounting-access-lib.php"):
                self.assertGreater(src.index(lib), g, (os.path.basename(p), lib))

    def test_both_use_the_payroll_gate(self):
        """D6: anyone with Payroll, through the one gate, refused with the
        file's own fail function."""
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertIn("goat_accounting_gate('payroll')", code, p)
            self.assertIn("$gate['code']", code, p)
            # No owners-only check: Payroll grants may change the list too.
            self.assertNotIn("goat_accounting_is_owner(", code, p)
            self.assertNotIn("goat_user_cohort() !== 'admin'", code, p)

    def test_new_sql_goes_through_goat_pdo_and_nothing_else(self):
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertIn("goat_pdo()", code, p)
            self.assertIn("$pdo === null", code, p)
            self.assertNotRegex(code, r"\bmysql_\w+\(", p)
            self.assertNotRegex(code, r"\bmysqli_\w+\(", p)

    def test_send_status_is_defined_before_use(self):
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertLess(code.index("function send_status("),
                            code.index("send_status($code"), p)

    def test_php_5_6_syntax(self):
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertNotIn("??", code, p)
            self.assertNotRegex(code, r"=\s*\[", p)        # short array syntax
            self.assertNotRegex(code, r"(?m)^ {4}", p)      # tabs, not spaces

    def test_a_failed_query_names_its_label_not_the_sql(self):
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertIn("'query' => $label", code, p)

    def test_one_echo_at_the_end(self):
        """Never a partial body."""
        for p in BOTH:
            code = strip_comments(read(p))
            self.assertEqual(len(re.findall(r"\becho\b", code)), 1, p)

    @unittest.skipUnless(PHP, "php not installed")
    def test_php_lint(self):
        for p in BOTH:
            out = subprocess.run([PHP, "-l", p], capture_output=True, text=True)
            self.assertEqual(out.returncode, 0, out.stdout + out.stderr)


class TheWrite(unittest.TestCase):

    @classmethod
    def setUpClass(cls):
        cls.code = strip_comments(read(SET))

    def test_post_only(self):
        self.assertIn("'Method Not Allowed'", self.code)

    def test_the_actor_comes_from_the_session(self):
        self.assertIn("$sessionUser = (int) $_SESSION[SITE_KEY]['userID']", self.code)
        self.assertIn("':by'      => $sessionUser", self.code)
        self.assertNotIn("$body['added_by']", self.code)
        self.assertNotIn("$body['removed_by']", self.code)

    def test_an_unknown_user_is_refused(self):
        """D7: keyed on users.id, and the id has to be a real user."""
        self.assertIn("SELECT id FROM users WHERE id = :id", self.code)
        self.assertIn("There is no crew member with that id", self.code)

    def test_a_blank_company_is_refused(self):
        self.assertIn("Say which company pays them", self.code)

    def test_a_second_active_entry_is_refused_inside_a_transaction(self):
        b = self.code.index("beginTransaction()")
        sel = self.code.index("removed_at IS NULL'", b)
        ins = self.code.index("INSERT INTO goat_paid_elsewhere", b)
        self.assertLess(sel, ins)
        self.assertIn("FOR UPDATE", self.code)
        self.assertIn("That person is already on the paid-elsewhere list", self.code)

    def test_removal_is_soft(self):
        self.assertNotRegex(self.code, r"DELETE\s+FROM\s+goat_paid_elsewhere")
        self.assertIn("SET removed_by = :by, removed_at = :at", self.code)

    def test_success_is_the_read_back(self):
        self.assertNotIn("rowCount()", self.code)
        self.assertGreaterEqual(self.code.count("spe_read_back($pdo"), 2)


class TheMigration(unittest.TestCase):

    def test_the_table_is_as_briefed(self):
        sql = read(MIGRATION)
        for frag in ("CREATE TABLE IF NOT EXISTS `goat_paid_elsewhere`",
                     "ENGINE=InnoDB", "utf8mb4_unicode_ci",
                     "`paid_by`     VARCHAR(40)  NOT NULL",
                     "KEY `user_active` (`user_id`, `removed_at`)",
                     "CONSTRAINT `chk_gpe_removed` CHECK ((`removed_by` IS NULL) = (`removed_at` IS NULL))",
                     "CONSTRAINT `chk_gpe_paid_by` CHECK (CHAR_LENGTH(TRIM(`paid_by`)) > 0)"):
            self.assertIn(frag, sql)

    def test_verification_cleans_up_inside_a_transaction(self):
        sql = read(MIGRATION)
        s = sql.index("START TRANSACTION;")
        self.assertLess(s, sql.index("DELETE FROM `goat_paid_elsewhere` WHERE `user_id` = 999999;"))
        self.assertLess(s, sql.index("COMMIT;"))


if __name__ == "__main__":
    unittest.main()
