from pronunciation_feedback import enrich_pronunciation_result


def score_pronunciation(audio_path, expected_text, lang, metrics, decode, score):
    with metrics.span("decode"):
        audio = decode(audio_path)
    with metrics.span("scoring"):
        result = score(audio, expected_text, lang=lang)
    enriched = enrich_pronunciation_result(result, lang, expected_text=expected_text, metrics=metrics)
    enriched["execution"] = metrics.execution()
    return enriched
