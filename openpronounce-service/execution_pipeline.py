from ipa_scheduler import WINDOWS
from pronunciation_feedback import enrich_pronunciation_result


def supports_execution(profile, schedule, experiments):
    if not experiments:
        return profile == "legacy" and schedule == "serial"
    return profile in {"legacy", "local_aac_v1", "server_pcm_v1"} and schedule in WINDOWS


async def watch_disconnect(receive, cancelled):
    # FastAPI has already consumed the multipart body before entering the route.
    while (await receive())["type"] != "http.disconnect":
        pass
    cancelled.set()


def score_pronunciation(audio_path, expected_text, lang, metrics, decode, score, cancelled=None):
    with metrics.span("decode"):
        audio = decode(audio_path)
    with metrics.span("scoring"):
        result = score(audio, expected_text, lang=lang)
    enriched = enrich_pronunciation_result(
        result, lang, expected_text=expected_text, metrics=metrics, cancelled=cancelled
    )
    enriched["execution"] = metrics.execution()
    return enriched
