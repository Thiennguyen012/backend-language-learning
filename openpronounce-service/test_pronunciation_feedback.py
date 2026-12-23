import unittest

from pronunciation_feedback import enrich_pronunciation_result


class PronunciationFeedbackTest(unittest.TestCase):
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
