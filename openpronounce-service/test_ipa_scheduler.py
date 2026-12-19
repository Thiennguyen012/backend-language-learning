import asyncio
import unittest
from concurrent.futures import CancelledError, ThreadPoolExecutor
from threading import Barrier, Event, Lock, get_ident
from unittest.mock import AsyncMock, patch

import ipa_scheduler
import pronunciation_feedback as feedback
from execution_pipeline import watch_disconnect
from pipeline_metrics import PipelineMetrics


TIMEOUT = 5


class IpaSchedulerTest(unittest.TestCase):
    def test_overlap_refill_and_assembly_on_request_thread_in_input_order(self):
        caller = get_ident()
        first_pair = Barrier(2, timeout=TIMEOUT)
        third_done = Event()
        finished = []
        assembled = []
        original = feedback.assemble_feedback

        def lookup(word, lang):
            if word in ("one", "two"):
                first_pair.wait()
            if word == "one":
                third_done.wait(TIMEOUT)
            finished.append(word)
            if word == "three":
                third_done.set()
            return f"/{word}/"

        def assemble(*args):
            assembled.append((get_ident(), finished.copy()))
            return original(*args)

        metrics = PipelineMetrics(feedback_schedule="parallel2")
        errors = [{"word": word} for word in ("one", "two", "three")]
        with patch.object(feedback, "assemble_feedback", assemble):
            result = feedback.enrich_pronunciation_result(
                {"differences": {"errors": errors}}, "en", lookup, metrics=metrics
            )
        self.assertEqual(assembled, [(caller, ["two", "three", "one"])])
        self.assertEqual([e["expected_ipa"] for e in result["differences"]["errors"]],
                         ["/one/", "/two/", "/three/"])
        execution = metrics.execution()
        self.assertEqual(execution["ipa"], {"lookup_count": 3, "max_concurrency": 2})
        self.assertGreaterEqual(execution["timing"]["service_ms"], execution["timing"]["ipa_ms"])

    def test_process_limit_and_request_windows_apply_backpressure(self):
        limit = ipa_scheduler.MAX_REQUESTS
        self.assertLessEqual(limit * 2, 64)
        lock = Lock()
        release = Event()
        first_pair = Barrier(3, timeout=TIMEOUT)
        submitted = []
        full = Event()
        entered = Event()
        threads = set()
        original_submit = ipa_scheduler._pool.submit
        original_requests = ipa_scheduler._requests

        def submit(task, word):
            with lock:
                submitted.append(word)
                if len(submitted) == 2 * limit:
                    full.set()
            return original_submit(task, word)

        def lookup(word, lang):
            with lock:
                new_worker = get_ident() not in threads
                threads.add(get_ident())
            if new_worker:
                first_pair.wait()
            release.wait(TIMEOUT)
            return word

        def request(index, schedule):
            errors = [{"word": f"{index}-{i}"} for i in range(10)]
            metrics = PipelineMetrics(feedback_schedule=schedule)
            results = feedback.lookup_expected_ipas(errors, "en", schedule, lookup, metrics)
            self.assertEqual(results, [e["word"] for e in errors])
            self.assertLessEqual(metrics.max_concurrency, ipa_scheduler.WINDOWS[schedule])

        class ObservedAdmission:
            def __enter__(self):
                entered.set()
                original_requests.acquire()

            def __exit__(self, *args):
                original_requests.release()

        with patch.object(ipa_scheduler._pool, "submit", submit), ThreadPoolExecutor(limit + 1) as clients:
            requests = [clients.submit(request, i, "parallel2") for i in range(limit)]
            try:
                first_pair.wait()
                self.assertTrue(full.wait(TIMEOUT))
                with patch.object(ipa_scheduler, "_requests", ObservedAdmission()):
                    requests.append(clients.submit(request, limit, "serial"))
                    self.assertTrue(entered.wait(TIMEOUT))
                    self.assertCountEqual(submitted, [f"{i}-{j}" for i in range(limit) for j in range(2)])
            finally:
                release.set()
            for request_future in requests:
                request_future.result(timeout=TIMEOUT)
        self.assertEqual(len(threads), 2)

    def test_disconnect_during_lookup_stops_refill_and_releases_capacity(self):
        cancelled = Event()
        release = Event()
        pair = Barrier(3, timeout=TIMEOUT)
        calls = []

        def lookup(word, lang):
            calls.append(word)
            pair.wait()
            release.wait(TIMEOUT)
            return word

        errors = [{"word": str(i)} for i in range(10)]
        with ThreadPoolExecutor(1) as client:
            future = client.submit(feedback.lookup_expected_ipas, errors, "en", "parallel2",
                                   lookup, cancelled=cancelled)
            try:
                pair.wait()
                receive = AsyncMock(side_effect=[{"type": "http.request"}, {"type": "http.disconnect"}])
                asyncio.run(watch_disconnect(receive, cancelled))
            finally:
                release.set()
            with self.assertRaises(CancelledError):
                future.result(timeout=TIMEOUT)
        self.assertCountEqual(calls, ["0", "1"])
        with self.assertRaises(CancelledError):
            feedback.lookup_expected_ipas(errors, "en", "serial", lookup, cancelled=cancelled)
        self.assertEqual(feedback.lookup_expected_ipas(errors[:1], "en", "parallel2", lambda w, _: w), ["0"])

    def test_single_lookup_reports_actual_peak_even_in_parallel_mode(self):
        metrics = PipelineMetrics(feedback_schedule="parallel2")
        result = feedback.lookup_expected_ipas([{}, {"word": "ok"}], "en", "parallel2", lambda w, _: w, metrics)
        self.assertEqual(result, [None, "ok"])
        self.assertEqual(metrics.execution()["ipa"], {"lookup_count": 1, "max_concurrency": 1})
