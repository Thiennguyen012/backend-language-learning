import unittest
from copy import deepcopy
from subprocess import TimeoutExpired
from unittest.mock import Mock, patch

from pipeline_metrics import PipelineMetrics
from pronunciation_feedback import enrich_pronunciation_result, word_to_ipa


class PronunciationFeedbackTest(unittest.TestCase):
    def test_equal_feedback_for_raw_derived_malformed_empty_and_duplicate_words(self):
        for differences, words in [
            ({"errors": [{"word": " cat "}, None, {"word": "see"}, {"word": "cat"},
                         {"word": " ", "expected": "θ"}]}, ["cat", "see", "cat"]),
            ({"errors": "invalid", "expected_phonemes": ["æ", "ə", "iː"],
              "transcribed_phonemes": ["k", "ə", "s"]}, ["cat", "see"]),
            ({"errors": [False, None]}, []),
            ({"errors": []}, []),
            (None, []),
        ]:
            with self.subTest(differences=differences):
                source = {"score": 53, "transcribe": "cut and sea", "differences": differences}
                original = deepcopy(source)
                outputs = []
                for schedule in ("serial", "parallel2"):
                    lookup = Mock(side_effect=lambda word, lang: {"cat": "/ˈkæt/", "see": "/siː/"}[word])
                    metrics = PipelineMetrics(feedback_schedule=schedule)
                    outputs.append(enrich_pronunciation_result(source, "en", lookup, "cat and see", metrics))
                    calls = [call.args for call in lookup.call_args_list]
                    self.assertCountEqual(calls, [(word, "en") for word in words])
                    self.assertEqual(metrics.lookup_count, len(words))
                    if schedule == "serial":
                        self.assertEqual([args[0] for args in calls], words)
                    self.assertEqual(source, original)
                self.assertEqual(outputs[0], outputs[1])

    def test_each_lookup_can_fall_back_independently(self):
        words = ["one", "two", "three"]
        source = {"score": 86, "transcribe": "all", "differences": {
            "errors": [{"word": word, "expected": f"[{index}]"} for index, word in enumerate(words)]
        }}
        for index in range(len(words)):
            for error in (TimeoutExpired("espeak-ng", 5), RuntimeError(), None):
                with self.subTest(index=index, error=error):
                    def lookup(word, lang):
                        if word != words[index]:
                            return f"/{word}/"
                        if error:
                            raise error
                        return None

                    serial = enrich_pronunciation_result(source, "en", lookup)
                    parallel = enrich_pronunciation_result(
                        source, "en", lookup, metrics=PipelineMetrics(feedback_schedule="parallel2")
                    )
                    self.assertEqual(serial, parallel)
                    self.assertEqual((parallel["score"], parallel["transcribe"]), (86, "all"))
                    expected = [f"/{word}/" for word in words]
                    expected[index] = f"/{index}/"
                    self.assertEqual([e["expected_ipa"] for e in parallel["differences"]["errors"]], expected)

    @patch("pronunciation_feedback.subprocess.run", side_effect=TimeoutExpired("espeak-ng", 5))
    def test_espeak_keeps_sanitization_argv_timeout_and_fallback(self, run):
        self.assertIsNone(word_to_ipa("!c@at123", "en"))
        run.assert_called_once_with(["espeak-ng", "-q", "--ipa=3", "-v", "en-us", "cat"],
                                    capture_output=True, check=True, text=True, timeout=5)

    def test_it_adds_ipa_guidance_and_learning_suggestions(self) -> None:
        result = {
            "score": 51,
            "differences": {
                "errors": [
                    {
                        "word": "borrowed",
                        "expected": "bɑɹoʊd",
                        "actual": "wz wə",
                    }
                ]
            },
        }

        enriched = enrich_pronunciation_result(
            result,
            lang="en",
            ipa_lookup=lambda word, lang: "/ˈbɒrəʊd/",
        )

        error = enriched["differences"]["errors"][0]
        self.assertEqual("/ˈbɒrəʊd/", error["expected_ipa"])
        self.assertEqual("/wz wə/", error["heard_ipa"])
        self.assertIn("borrowed", error["guidance"])
        self.assertTrue(error["sound_tips"])
        self.assertGreaterEqual(len(enriched["learning_suggestions"]), 2)

    def test_it_returns_general_advice_when_no_word_errors_exist(self) -> None:
        enriched = enrich_pronunciation_result(
            {"score": 92, "differences": {"errors": []}},
            lang="en",
            ipa_lookup=lambda word, lang: None,
        )

        self.assertEqual([], enriched["differences"]["errors"])
        self.assertTrue(enriched["learning_suggestions"])

    def test_it_builds_word_errors_when_openpronounce_returns_empty_errors(self) -> None:
        result = {
            "score": 37,
            "transcribe": "OUR TEACHERS VALE US",
            "differences": {
                "errors": [],
                "expected_phonemes": ["aʊɚ", "tiːtʃɚ", "ɡeɪv", "ʌs"],
                "transcribed_phonemes": ["aʊɚ", "tiːtʃɚz", "veɪl", "ʌs"],
            },
        }

        enriched = enrich_pronunciation_result(
            result,
            lang="en",
            ipa_lookup=lambda word, lang: f"/{word}/",
            expected_text="Our teacher gave us",
        )

        errors = enriched["differences"]["errors"]
        self.assertEqual(["teacher", "gave"], [error["word"] for error in errors])
        self.assertEqual("TEACHERS", errors[0]["heard_word"])
        self.assertEqual("/tiːtʃɚz/", errors[0]["heard_ipa"])


if __name__ == "__main__":
    unittest.main()
