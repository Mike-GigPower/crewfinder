"""Crew photos are read through get-crew-photo.php, never from the open
images/crewpics folder. No network: SmartStaff is stubbed. Made-up ids only."""

import contextlib
import io
import pathlib
import unittest
from unittest import mock

import app as A

JPEG = b"\xff\xd8\xff\xe0made-up picture"


class _Resp:
    def __init__(self, status=200, content=JPEG, ctype="image/jpeg"):
        self.status_code = status
        self.content = content
        self.headers = {"Content-Type": ctype}


class _SmartStaff:
    def __init__(self, answer):
        self.answer = answer
        self.asked = []

    def get(self, url, params=None, **kw):
        self.asked.append((url, params))
        if isinstance(self.answer, Exception):
            raise self.answer
        return self.answer


def thumb(answer, crew_id="42"):
    """(result, requests made, what was logged)"""
    ss = _SmartStaff(answer)
    log = io.StringIO()
    with contextlib.redirect_stdout(log):
        got = A._ss_crew_thumb(ss, crew_id)
    return got, ss.asked, log.getvalue()


class CrewThumb(unittest.TestCase):
    def test_a_photo_comes_from_the_checked_file(self):
        got, asked, log = thumb(_Resp())
        self.assertEqual(got, (JPEG, "image/jpeg"))
        self.assertEqual(asked, [(A.BASE_URL.rstrip("/") + "/ajax/crew/get-crew-photo.php", {"user": "42"})])
        self.assertEqual(log, "")

    def test_a_number_works_as_well_as_text(self):
        self.assertEqual(thumb(_Resp(), 42)[1][0][1], {"user": "42"})

    def test_no_photo_is_one_request_and_not_logged(self):
        got, asked, log = thumb(_Resp(404, b'{"error":"No photo"}', "application/json"))
        self.assertIsNone(got)
        self.assertEqual(len(asked), 1)
        self.assertEqual(log, "")

    def test_anything_else_is_not_a_photo_and_is_logged(self):
        for name, answer in {
            "endpoint missing": _Resp(404, b"<html>", "text/html"),
            "not allowed": _Resp(403, b'{"error":"x"}', "application/json"),
            "login page after an expired session": _Resp(200, b"<html>login", "text/html; charset=UTF-8"),
            "says JPEG, isn't": _Resp(200, b"<html>", "image/jpeg"),
            "empty": _Resp(200, b"", "image/jpeg"),
            "no answer": ConnectionError("made up"),
        }.items():
            with self.subTest(name):
                got, asked, log = thumb(answer)
                self.assertIsNone(got)
                self.assertEqual(len(asked), 1)
                self.assertIn("[crew-photo]", log)
                self.assertNotIn("42", log)          # nobody's id in the log

    def test_an_odd_id_is_never_sent(self):
        for bad in ("", "0", "042", "-1", "4/2", "../42", "42\n", "42.jpg", None, "٤٢"):
            with self.subTest(bad=bad):
                got, asked, _ = thumb(_Resp(), bad)
                self.assertIsNone(got)
                self.assertEqual(asked, [])


class CrewPhotoRoute(unittest.TestCase):
    def ask(self, answer):
        ss = _SmartStaff(answer)
        view = A.api_crew_photo
        while hasattr(view, "__wrapped__"):          # the sign-in check has its own tests
            view = view.__wrapped__
        with A.app.test_request_context("/api/crew-photo/42"), \
                mock.patch.object(A, "get_ss_session", return_value=ss), \
                contextlib.redirect_stdout(io.StringIO()):
            return A.app.make_response(view("42"))

    def test_photo_and_no_photo(self):
        r = self.ask(_Resp())
        self.assertEqual((r.status_code, r.mimetype, r.get_data()), (200, "image/jpeg", JPEG))
        self.assertEqual(self.ask(_Resp(404, b"{}", "application/json")).status_code, 404)


class NothingReadsTheOpenFolder(unittest.TestCase):
    def test_no_web_address_in_the_folder(self):
        here = pathlib.Path(__file__).parent
        for name in ("app.py", "templates/index.html"):
            self.assertNotIn("/images/crewpics/", (here / name).read_text(encoding="utf-8"), name)


if __name__ == "__main__":
    unittest.main()
