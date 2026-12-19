import unittest
from unittest.mock import Mock

from execution_pipeline import score_pronunciation, supports_execution
from pipeline_metrics import PipelineMetrics


class ExecutionPipelineTest(unittest.TestCase):
    def test_only_known_modes_are_enabled_by_the_experiment_flag(self):
        for profile in ("legacy", "server_pcm_v1", "local_aac_v1"):
            for schedule in ("serial", "parallel2"):
                self.assertTrue(supports_execution(profile, schedule, True))
                self.assertEqual(supports_execution(profile, schedule, False),
                                 profile == "legacy" and schedule == "serial")
                metrics = PipelineMetrics(profile, schedule)
                result = score_pronunciation("input", "Hi", "en", metrics, Mock(), Mock(return_value={"score": 99}))
                self.assertEqual(result["execution"]["feedback_schedule"], schedule)
        self.assertFalse(supports_execution("legacy", "parallel3", True))
        self.assertFalse(supports_execution("adaptive", "parallel2", True))

    def test_fixed_profiles_use_one_shared_decode_and_score(self):
        for profile, path in [("server_pcm_v1", "input.wav"), ("local_aac_v1", "input.m4a")]:
            with self.subTest(profile=profile):
                metrics = PipelineMetrics(profile)
                decoder = Mock(return_value="pcm")
                scorer = Mock(return_value={"score": 97, "differences": {"errors": []}})
                result = score_pronunciation(path, "Hello", "en", metrics, decoder, scorer)
                decoder.assert_called_once_with(path)
                scorer.assert_called_once_with("pcm", "Hello", lang="en")
                self.assertEqual(result["execution"]["profile"], profile)
                self.assertEqual(result["execution"]["feedback_schedule"], "serial")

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
