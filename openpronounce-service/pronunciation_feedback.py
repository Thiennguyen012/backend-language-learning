import re
import subprocess
from copy import deepcopy
from threading import Event
from typing import Callable

from ipa_scheduler import lookup_words
from pipeline_metrics import PipelineMetrics


IpaLookup = Callable[[str, str], str | None]

SOUND_TIPS = (
    ("θ", "For /θ/, place the tongue lightly between the teeth and let air pass without using your voice."),
    ("ð", "For /ð/, use the same tongue position as /θ/, but add your voice."),
    ("tʃ", "For /tʃ/, briefly stop the air, then release it as in ‘chair’."),
    ("dʒ", "For /dʒ/, use the sound at the beginning of ‘job’ and keep it voiced."),
    ("ŋ", "For /ŋ/, lift the back of the tongue and let the air leave through the nose."),
    ("ɹ", "For /ɹ/, raise the tongue toward the roof without touching it and round the lips slightly."),
    ("æ", "For /æ/, open the mouth wide and keep the tongue low and forward, as in ‘cat’."),
    ("ɑː", "For /ɑː/, lower the jaw, keep the tongue back, and hold the vowel a little longer."),
    ("ɔː", "For /ɔː/, round the lips and hold the back vowel a little longer."),
    ("ə", "For /ə/, relax the mouth and make a very short, unstressed vowel sound."),
    ("ɪ", "For /ɪ/, use a short relaxed vowel, as in ‘sit’."),
    ("iː", "For /iː/, spread the lips slightly and hold the vowel, as in ‘see’."),
    ("ʌ", "For /ʌ/, relax the jaw and keep the tongue central, as in ‘cup’."),
    ("oʊ", "For /oʊ/, start with a mid back vowel and glide toward rounded /ʊ/."),
    ("aʊ", "For /aʊ/, open the mouth first, then glide toward rounded /ʊ/."),
    ("aɪ", "For /aɪ/, start with an open vowel and glide toward /ɪ/."),
    ("v", "For /v/, touch the upper teeth to the lower lip and keep the voice on."),
    ("w", "For /w/, round the lips first, then glide quickly into the following vowel."),
)


def format_ipa(value: object) -> str | None:
    """Return a phoneme string in the conventional /ipa/ display format."""
    if value is None:
        return None

    phonemes = str(value).replace("\u200c", "").replace("\u200d", "").replace("\ufeff", "")
    phonemes = phonemes.strip().strip("/[]").strip()
    if not phonemes:
        return None

    return f"/{phonemes}/"


def word_to_ipa(word: str, lang: str) -> str | None:
    """Use the espeak-ng binary bundled in the container for dictionary-like IPA."""
    safe_word = re.sub(r"[^A-Za-zÀ-ÖØ-öø-ÿ'-]", "", word)[:80]
    if not safe_word:
        return None

    voice = {
        "en": "en-us",
        "fr": "fr-fr",
        "es": "es",
        "de": "de",
        "it": "it",
        "pt": "pt",
        "nl": "nl",
    }.get(lang, lang)

    try:
        completed = subprocess.run(
            ["espeak-ng", "-q", "--ipa=3", "-v", voice, safe_word],
            capture_output=True,
            check=True,
            text=True,
            timeout=5,
        )
    except (OSError, subprocess.SubprocessError):
        return None

    ipa = re.sub(r"\s+", " ", completed.stdout).strip()
    return format_ipa(ipa)


def _words(value: object) -> list[str]:
    if not value:
        return []
    return re.findall(r"[A-Za-zÀ-ÖØ-öø-ÿ'-]+", str(value))


def _derive_word_errors(result: dict, differences: dict, expected_text: str | None) -> list[dict]:
    """Recover per-word errors when OpenPronounce leaves its errors array empty."""
    expected_phonemes = differences.get("expected_phonemes")
    heard_phonemes = differences.get("transcribed_phonemes")
    if not isinstance(expected_phonemes, list) or not isinstance(heard_phonemes, list):
        return []

    expected_words = _words(expected_text)
    heard_words = _words(result.get("transcribe"))
    errors = []
    total = max(len(expected_phonemes), len(heard_phonemes), len(expected_words))
    for index in range(total):
        expected = str(expected_phonemes[index]).strip() if index < len(expected_phonemes) else ""
        actual = str(heard_phonemes[index]).strip() if index < len(heard_phonemes) else ""
        if expected == actual:
            continue

        word = expected_words[index] if index < len(expected_words) else f"word {index + 1}"
        heard_word = heard_words[index] if index < len(heard_words) else None
        errors.append({
            "word": word,
            "heard_word": heard_word,
            "expected": expected,
            "actual": actual,
        })

    return errors


def _error_word(error: dict) -> str:
    return str(error.get("word") or "").strip()


def lookup_expected_ipas(
    errors: list[dict], lang: str, schedule: str, ipa_lookup: IpaLookup = word_to_ipa,
    metrics: PipelineMetrics | None = None, cancelled: Event | None = None,
) -> list[str | None]:
    words = [_error_word(error) for error in errors]
    metrics = metrics or PipelineMetrics(feedback_schedule=schedule)
    return lookup_words(words, lang, schedule, ipa_lookup, metrics, cancelled)


def enrich_pronunciation_result(
    result: dict,
    lang: str,
    ipa_lookup: IpaLookup = word_to_ipa,
    expected_text: str | None = None,
    metrics: PipelineMetrics | None = None,
    cancelled: Event | None = None,
) -> dict:
    """Add learner-friendly IPA, word guidance and study suggestions."""
    metrics = metrics or PipelineMetrics()
    with metrics.span("collect_errors"):
        enriched = deepcopy(result)
        errors = collect_errors(enriched, expected_text)
    with metrics.span("ipa"):
        pronunciations = lookup_expected_ipas(
            errors, lang, metrics.feedback_schedule, ipa_lookup, metrics, cancelled
        )
    with metrics.span("feedback"):
        return assemble_feedback(enriched, errors, pronunciations)


def collect_errors(enriched: dict, expected_text: str | None) -> list[dict]:
    differences = enriched.get("differences")
    if not isinstance(differences, dict):
        differences = {}

    raw_errors = differences.get("errors")
    if not isinstance(raw_errors, list):
        raw_errors = []
    if not raw_errors:
        raw_errors = _derive_word_errors(enriched, differences, expected_text)

    return [dict(error) for error in raw_errors if isinstance(error, dict)]


def assemble_feedback(enriched, errors, pronunciations):
    differences = enriched.get("differences")
    if not isinstance(differences, dict):
        differences = {}
    for error, expected_ipa in zip(errors, pronunciations):
        word = _error_word(error)
        expected_ipa = expected_ipa or format_ipa(error.get("expected"))
        heard_ipa = format_ipa(error.get("actual"))

        guidance_parts = []
        if word and expected_ipa:
            guidance_parts.append(f'Say “{word}” as {expected_ipa}.')
        elif word:
            guidance_parts.append(f'Listen to “{word}” and repeat it slowly.')
        if heard_ipa and expected_ipa:
            guidance_parts.append(f"Your recording was closest to {heard_ipa}; compare it with {expected_ipa}.")
        if expected_ipa and "ˈ" in expected_ipa:
            guidance_parts.append("The ˈ mark comes before the stressed sound; make that syllable clearer and stronger.")
        guidance_parts.append("Repeat the word three times, then use it in the complete sentence.")

        error["expected_ipa"] = expected_ipa
        error["heard_ipa"] = heard_ipa
        error["guidance"] = " ".join(guidance_parts)
        error["sound_tips"] = [
            tip for symbol, tip in SOUND_TIPS if expected_ipa and symbol in expected_ipa
        ][:3]

    differences["errors"] = errors
    enriched["differences"] = differences

    score = float(enriched.get("score") or 0)
    suggestions = []
    difficult_words = [str(error.get("word")) for error in errors if error.get("word")]
    if difficult_words:
        suggestions.append("Focus first on these words: " + ", ".join(difficult_words[:4]) + ".")
    if score < 60:
        suggestions.append("Practise at a slower speed, then increase to your normal speaking pace.")
    elif score < 80:
        suggestions.append("Keep a steady pace and make the stressed syllables clearer.")
    else:
        suggestions.append("Maintain your rhythm and repeat the sentence once more for consistency.")
    suggestions.append("Listen to a native model, shadow it once, then record yourself again.")
    enriched["learning_suggestions"] = suggestions

    return enriched
