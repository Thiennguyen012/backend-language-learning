from concurrent.futures import FIRST_COMPLETED, CancelledError, ThreadPoolExecutor, wait
from threading import BoundedSemaphore, Event


WINDOWS = {"serial": 1, "parallel2": 2}
MAX_REQUESTS = 32
_requests = BoundedSemaphore(MAX_REQUESTS)
_pool = ThreadPoolExecutor(max_workers=2, thread_name_prefix="ipa")


def lookup_words(words, lang, schedule, lookup, metrics, cancelled: Event | None = None):
    """Bound both schedules together to 32 requests × at most two unfinished lookups."""
    window = WINDOWS[schedule]
    results = [None] * len(words)
    remaining = ((i, word) for i, word in enumerate(words) if word)
    pending = {}

    def check_cancelled():
        if cancelled is not None and cancelled.is_set():
            raise CancelledError()

    def run(word):
        check_cancelled()
        with metrics.ipa_lookup():
            try:
                return lookup(word, lang)
            except CancelledError:
                raise
            except Exception:
                # One unavailable pronunciation uses the scorer's own phonemes.
                return None

    check_cancelled()
    if not any(words):
        return results

    with _requests:
        try:
            while True:
                check_cancelled()
                while len(pending) < window:
                    item = next(remaining, None)
                    if item is None:
                        break
                    index, word = item
                    pending[_pool.submit(run, word)] = index
                if not pending:
                    return results
                done, _ = wait(pending, return_when=FIRST_COMPLETED)
                for future in done:
                    index = pending.pop(future)
                    results[index] = future.result()
        finally:
            # Drain before releasing the slot, even on cancellation. Queued calls
            # check the event and running espeak processes retain their 5s timeout.
            if pending:
                wait(pending)
