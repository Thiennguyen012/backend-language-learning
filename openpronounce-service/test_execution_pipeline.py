import unittest
from unittest.mock import Mock

from execution_pipeline import score_pronunciation
from pipeline_metrics import PipelineMetrics


class ExecutionPipelineTest(unittest.TestCase):
    def test_monotonic_stage_order_and_no_lookup_when_no_errors(self):
        decoded = object()
        decoder = Mock(return_value=decoded)
        scorer = Mock(return_value={"score": 97, "differences": {"errors": []}})
        result = score_pronunciation("sample.m4a", "Hello", "en", PipelineMetrics(), decoder, scorer)

        decoder.assert_called_once_with("sample.m4a")
        scorer.assert_called_once_with(decoded, "Hello", lang="en")
        self.assertEqual(result["score"], 97)
        execution = result["execution"]
        self.assertEqual(execution["ipa"], {"lookup_count": 0, "max_concurrency": 0})
        end = 0
        for stage in ["decode", "scoring", "collect_errors", "ipa", "feedback"]:
            span = execution["spans"][stage]
            self.assertGreaterEqual(span["start_ms"] + 1e-9, end)
            duration = execution["timing"][stage + "_ms"]
            self.assertEqual(duration, span["duration_ms"])
            end = span["start_ms"] + duration
        self.assertGreaterEqual(execution["timing"]["service_ms"] + 1e-9, end)
