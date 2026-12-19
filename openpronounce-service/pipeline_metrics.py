from contextlib import contextmanager
from threading import Lock
from time import perf_counter_ns


class PipelineMetrics:
    """One clock origin per scoring request. All offsets and durations use milliseconds."""

    def __init__(self, profile="legacy", feedback_schedule="serial"):
        self.profile = profile
        self.feedback_schedule = feedback_schedule
        self.origin = perf_counter_ns()
        self.spans = {}
        self.lookup_count = 0
        self.max_concurrency = 0
        self._active = 0
        self._lock = Lock()

    @contextmanager
    def ipa_lookup(self):
        with self._lock:
            self.lookup_count += 1
            self._active += 1
            self.max_concurrency = max(self.max_concurrency, self._active)
        try:
            yield
        finally:
            with self._lock:
                self._active -= 1

    @contextmanager
    def span(self, name):
        start = perf_counter_ns()
        try:
            yield
        finally:
            self.spans[name] = {
                "start_ms": (start - self.origin) / 1_000_000,
                "duration_ms": (perf_counter_ns() - start) / 1_000_000,
            }

    def execution(self):
        timing = {name + "_ms": span["duration_ms"] for name, span in self.spans.items()}
        timing["service_ms"] = (perf_counter_ns() - self.origin) / 1_000_000
        return {
            "profile": self.profile,
            "feedback_schedule": self.feedback_schedule,
            "pipeline_version": "speaking-v1",
            "timing": timing,
            "spans": self.spans,
            "ipa": {"lookup_count": self.lookup_count, "max_concurrency": self.max_concurrency},
        }
