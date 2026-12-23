#!/usr/bin/env python3
"""Endpoints read text as utf8mb4, on PHP 5.6 and on 8.x.

PHP 5.6 opens a mysqli connection as utf8mb4 here; PHP 8.3 opens it as latin1.
class.db.php pins utf8mb4 on the shared connection, so an endpoint is safe if it
uses that one, or pins the charset on its own. A second connection per request
also uses up the server's limit (refusals at 7 am, 21 and 22 Dec 2026).

Run:  python3 test_shared_db_connection_php.py
"""
import glob
import io
import os
import re
import unittest

SS = os.path.join(os.path.dirname(os.path.abspath(__file__)), "smartstaff")
CONVERTED = ["leave-standby.php", "reoffer-declined.php", "get-booking-figures.php",
             "get-performance.php", "get-performance-cost.php"]


def code(path):
    with io.open(path, encoding="utf-8", errors="replace") as fh:
        return re.sub(r"/\*.*?\*/", " ", fh.read(), flags=re.S)


class SharedConnection(unittest.TestCase):
    def test_no_connection_is_opened_without_a_charset(self):
        opened = 0
        for path in glob.glob(os.path.join(SS, "**", "*.php"), recursive=True):
            src = code(path)
            if re.search(r"\bmysqli_connect\(|new mysqli\(", src):
                opened += 1
                with self.subTest(os.path.relpath(path, SS)):
                    self.assertIn("mysqli_set_charset(", src)
        self.assertGreater(opened, 0)

    def test_the_converted_five_use_the_shared_connection(self):
        for name in CONVERTED:
            with self.subTest(name):
                src = code(os.path.join(SS, name))
                self.assertIn("db::getInstance()->connection", src)
                self.assertNotIn("mysqli_connect(", src)
                # Closing it would cut off everything else in the request.
                self.assertNotIn("mysqli_close(", src)


if __name__ == "__main__":
    unittest.main(verbosity=2)
