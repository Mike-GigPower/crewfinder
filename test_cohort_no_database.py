#!/usr/bin/env python3
"""No database connection must be an error, never an empty list.

22 Dec 2026: the server refused 42 connections between 7 and 8 am over two days.
Endpoints then answered HTTP 200 with empty lists, because mysqli_query() on a
missing connection returns NULL on PHP 5.6 and they test for `=== false`.
cohort.php now answers 503 before any endpoint code runs.

Run:  python3 test_cohort_no_database.py
"""
import glob
import io
import json
import os
import re
import shutil
import subprocess
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
SS = os.path.join(HERE, "smartstaff")
PHP = shutil.which("php")

INCLUDE = re.compile(r"\b(?:include|require)(?:_once)?\s*\(?[^;]*cohort\.php")
# Endpoint code that reads, writes or answers.
ACTS = re.compile(r"\b(?:die|exit|echo)\b|checkSession|mysqli_|\$db->")
# Command-line only, with its own locks ahead of any request.
CLI_ONLY = {"smoke-crew-self-times.php", "check-lean-reads.php", "check-people-columns.php"}


def code(path):
    with io.open(path, encoding="utf-8", errors="replace") as fh:
        return re.sub(r"/\*.*?\*/", " ", fh.read(), flags=re.S)


def run(db_class):
    """Include cohort.php with a stand-in db class; return (status, output)."""
    # PHP 8.5 (a Mac's own copy) also objects to the (double) spelling, which 5.6 and
    # 8.3, the versions the server uses, accept. Everything else still counts.
    src = ("<?php ini_set('display_errors','1');\n"
           "error_reporting(PHP_VERSION_ID >= 80500 ? E_ALL & ~E_DEPRECATED : E_ALL);\n"
           "register_shutdown_function(function () {"
           " $c = http_response_code(); echo '|', is_int($c) ? $c : 200; });\n"
           + db_class +
           "\ninclude(" + json.dumps(os.path.join(SS, "cohort.php")) + ");\n"
           "echo function_exists('goat_can_read_all') ? 'CARRIED ON' : 'NO FUNCTIONS';")
    with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False) as fh:
        fh.write(src)
    try:
        out = subprocess.run([PHP, fh.name], capture_output=True, text=True).stdout
    finally:
        os.unlink(fh.name)
    body, _, status = out.rpartition("|")
    return int(status), body


def db_with(value):
    return ("class db { public $connection; static function getInstance() {"
            " $d = new db; $d->connection = %s; return $d; } }" % value)


@unittest.skipUnless(PHP, "php not installed")
class NoDatabase(unittest.TestCase):
    def test_a_missing_connection_is_a_503_with_a_readable_reason(self):
        for value in ("null", "false"):
            with self.subTest(value):
                status, body = run(db_with(value))
                self.assertEqual(status, 503)
                answer = json.loads(body)      # one clean JSON body, no warnings
                self.assertIs(answer["ok"], False)
                self.assertIs(answer["retry"], True)
                self.assertIn("did not answer", answer["error"])

    def test_a_real_connection_object_carries_on(self):
        probe = subprocess.run([PHP, "-r", "echo class_exists('mysqli') ? 1 : 0;"],
                               capture_output=True, text=True).stdout
        if probe != "1":
            self.skipTest("php has no mysqli")
        status, body = run(db_with("mysqli_init()"))
        self.assertEqual((status, body), (200, "CARRIED ON"))

    def test_without_global_php_it_does_not_look_for_a_database(self):
        """emergency-scope-test.php loads cohort.php with no db class at all."""
        trap = "spl_autoload_register(function ($c) { echo 'AUTOLOADED ', $c; });"
        self.assertEqual(run(trap), (200, "CARRIED ON"))


class EveryEndpointIsCovered(unittest.TestCase):
    def test_nothing_happens_before_cohort_is_included(self):
        """The 503 says nothing was changed. That is only true while the include
        comes before any endpoint code."""
        found = 0
        for path in sorted(glob.glob(os.path.join(SS, "*.php"))
                           + glob.glob(os.path.join(SS, "calendar", "*.php"))):
            name = os.path.basename(path)
            src = code(path)
            m = INCLUDE.search(src)
            if not m or name == "cohort.php" or name in CLI_ONLY:
                continue
            found += 1
            with self.subTest(name):
                self.assertIsNone(ACTS.search(src[:m.start()]))
        self.assertGreater(found, 170)


if __name__ == "__main__":
    unittest.main(verbosity=2)
