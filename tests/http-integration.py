#!/usr/bin/env python3
"""Native HTTP regression suite for a disposable local WordPress installation."""
import http.cookiejar
import json
import os
import pathlib
import re
import secrets
import signal
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

wpdir = pathlib.Path(sys.argv[1]).resolve()
if not str(wpdir).startswith("/tmp/tlcd-"):
    raise RuntimeError("Only disposable /tmp/tlcd-* WordPress installations are supported")
base = "http://127.0.0.1:8080"
test_dir = pathlib.Path(__file__).resolve().parent

def wp(*args, env=None):
    subprocess.run(["wp", "--path=" + str(wpdir), *args], env=env, check=True)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def client():
    jar = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect())

def request(opener, url, data=None):
    parsed = urllib.parse.urlsplit(url)
    if parsed.scheme != "http" or parsed.netloc != "127.0.0.1:8080":
        raise RuntimeError("Non-local HTTP target")
    req = urllib.request.Request(url, data=None if data is None else urllib.parse.urlencode(data).encode())
    try:
        response = opener.open(req, timeout=30)
    except urllib.error.HTTPError as exc:
        response = exc
    with response:
        return response.code, response.read().decode("utf-8", "replace")

def check(ok, name):
    if not ok:
        raise AssertionError(name)
    print("PASS:", name, flush=True)

def expect(result, status, name, contains=None, excludes=None):
    code, body = result
    check(code == status, f"{name}: HTTP {code}, expected {status}")
    if contains:
        check(contains in body, name + " contains fixture marker")
    if excludes:
        check(excludes not in body, name + " excludes locked fixture marker")
    return body

with tempfile.TemporaryDirectory(prefix="tlcd-http-") as temp:
    manifest = pathlib.Path(temp) / "fixture.json"
    password = secrets.token_urlsafe(24)
    env = dict(os.environ, TLCD_FIXTURE_FILE=str(manifest), TLCD_FIXTURE_PASSWORD=password)
    def phase(name):
        wp("eval-file", str(test_dir / "http-fixture.php"), env=dict(env, TLCD_TEST_PHASE=name))
    wp("config", "set", "WP_ENVIRONMENT_TYPE", "local", "--type=constant")
    wp("option", "update", "home", base)
    wp("option", "update", "siteurl", base)
    wp("rewrite", "structure", "/%postname%/")
    wp("rewrite", "flush")
    phase("setup")
    m = json.loads(manifest.read_text())
    guest = client()
    log_file = pathlib.Path(temp) / "server.log"
    with log_file.open("w") as log:
        server = subprocess.Popen(["wp", "--path=" + str(wpdir), "server", "--host=127.0.0.1", "--port=8080"],
                                  stdout=log, stderr=subprocess.STDOUT, start_new_session=True)
        try:
            for _ in range(60):
                if server.poll() is not None:
                    raise RuntimeError("WordPress server exited")
                try:
                    if request(guest, base + "/wp-login.php")[0] == 200:
                        break
                except (OSError, urllib.error.URLError):
                    pass
                time.sleep(1)
            else:
                raise RuntimeError("WordPress HTTP server failed readiness")

            def login(username):
                session = client()
                expect(request(session, base + "/wp-login.php"), 200, "WordPress login form")
                status, _ = request(session, base + "/wp-login.php", {
                    "log": username, "pwd": password, "wp-submit": "Log In",
                    "redirect_to": m["course_url"], "testcookie": "1"})
                check(status in (302, 303), "native WordPress test learner login")
                return session

            learner = login("tlcd_http_student")
            other = login("tlcd_http_other")
            page = expect(request(learner, m["lesson_urls"][0]), 200, "open lesson URL")
            match = re.search(r"var\s+_tutorobject\s*=\s*(\{.*?\});", page, re.S)
            check(match is not None, "native Tutor frontend script data found")
            nonce = json.loads(match.group(1))[m["nonce_name"]]

            def ajax(action, **fields):
                return request(learner, m["ajax"], dict({"action": action, m["nonce_name"]: nonce}, **fields))
            def submit(url, action, **fields):
                return request(learner, url, dict({"tutor_action": action, m["nonce_name"]: nonce}, **fields))
            def rest(route, **params):
                return request(guest, m["rest"] + route + ("?" + urllib.parse.urlencode(params) if params else ""))
            def locked_ajax(action, **fields):
                body = expect(ajax(action, **fields), 403, action)
                check(json.loads(body)["data"]["code"] == "tlcd_locked", "ContentDrip AJAX guard")
            phase("check-0")
            for i in (1, 2, 3):
                expect(request(learner, m["lesson_urls"][i]), 403, "locked learner URL", excludes=m["markers"][i])
            expect(request(guest, m["lesson_urls"][1]), 403, "locked guest URL", excludes=m["markers"][1])
            body = expect(ajax("tutor_render_lesson_content", lesson_id=m["lessons"][0]), 200, "open native AJAX", contains=m["markers"][0])
            check(json.loads(body)["success"] is True, "open AJAX returns success")
            locked_ajax("tutor_render_lesson_content", lesson_id=m["lessons"][1])
            expect(submit(m["course_url"], "tutor_complete_lesson", lesson_id=m["lessons"][1]), 403, "locked lesson completion request")
            expect(rest("lessons", topic_id=m["topics"][0]), 200, "open native REST", contains=m["markers"][0])
            body = expect(rest("lessons", topic_id=m["topics"][1]), 403, "locked native REST", excludes=m["markers"][1])
            check(json.loads(body)["code"] == "tlcd_locked", "ContentDrip REST guard")
            expect(rest("topics", course_id=m["course"]), 403, "locked aggregate topic endpoint")
            expect(rest("course-contents/" + str(m["course"])), 403, "locked aggregate curriculum endpoint")
            code, body = ajax("tutor_complete_course", course_id=m["course"])
            # Tutor LMS 4.2.1 JsonResponse::response_bad_request uses
            # {status_code, message, data} with no 'success' field.
            denied = json.loads(body)
            check(code == 400 and denied.get("status_code") == 400
                  and isinstance(denied.get("message"), str) and denied["message"]
                  and denied.get("data") is None,
                  "early native course completion rejected with Tutor error schema")
            phase("check-0")
            for i in range(4):
                if i:
                    phase("open-" + str(i + 1))
                    expect(request(learner, m["lesson_urls"][i]), 200, "released lesson URL")
                    expect(rest("lessons", topic_id=m["topics"][i]), 200, "released REST", contains=m["markers"][i])
                code, _ = submit(m["lesson_urls"][i], "tutor_complete_lesson", lesson_id=m["lessons"][i])
                check(code in (200, 302, 303), "native lesson completion request")
                phase("check-" + str(i + 1))
            body = expect(ajax("tutor_complete_course", course_id=m["course"]), 200, "native course completion")
            check(json.loads(body)["success"] is True, "native completion success")
            phase("completed")
            phase("relock")
            phase("relocked")
            expect(request(learner, m["lesson_urls"][3]), 403, "relocked lesson URL")
            phase("relative")
            phase("relative-check")
            expect(request(learner, m["lesson_urls"][3]), 200, "older enrollment released")
            expect(request(other, m["lesson_urls"][3]), 403, "new enrollment still locked")
            expect(request(learner, m["quiz_url"]), 403, "locked quiz URL")
            locked_ajax("tutor_render_quiz_content", quiz_id=m["quiz"])
            expect(submit(m["course_url"], "tutor_start_quiz", quiz_id=m["quiz"]), 403, "locked quiz start request")
            phase("quiz-locked")
            phase("quiz-open")
            code, _ = submit(m["quiz_url"], "tutor_start_quiz", quiz_id=m["quiz"])
            check(code in (200, 302, 303), "native quiz start request")
            phase("quiz-started")
            expect(request(learner, m["video_quiz_url"]), 302, "post-test redirects to the unwatched video")
            page = expect(request(learner, m["video_url"]), 200, "video lesson URL", contains="tlcd_watch_beat")
            beat = re.search(r'"action":"tlcd_watch_beat","lesson_id":\d+,"nonce":"(\w+)"', page)
            check(beat is not None, "watch heartbeat script present")
            def watch_beat(n):
                return request(learner, m["ajax"], {"action": "tlcd_watch_beat", "lesson_id": m["video_lesson"], "nonce": n})
            expect(watch_beat("bad"), 403, "watch heartbeat rejects a bad nonce")
            ended = dict(post_id=m["video_lesson"], is_ended="true", duration="300", currentTime="300")
            ajax("sync_video_playback", **ended)
            phase("video-skipped")
            phase("video-watched-225")
            ajax("sync_video_playback", **dict(ended, duration="1"))
            phase("video-skipped")  # a forged 1 s duration cannot undercut the saved 5 min runtime
            phase("video-watched-235")
            result = expect(watch_beat(beat.group(1)), 200, "watch heartbeat accepted")
            check(json.loads(result)["data"]["completed"] is True, "heartbeat alone marks lesson complete")
            phase("video-completed")
            expect(request(learner, m["video_quiz_url"]), 200, "post-test opens without an ended event")
            phase("video-recovery")
            expect(request(learner, m["video_quiz_url"]), 200, "prior 80% watch time recovers on post-test visit")
            phase("video-completed")
            phase("video-recovery")
            expect(request(learner, m["video_url"]), 200, "prior 80% watch time recovers on lesson visit")
            phase("video-completed")
            print("PASS: native HTTP regression suite")
        except Exception:
            log.flush()
            print(log_file.read_text(errors="replace")[-8000:], file=sys.stderr)
            raise
        finally:
            try:
                os.killpg(server.pid, signal.SIGTERM)
            except ProcessLookupError:
                pass
            try:
                server.wait(timeout=10)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
