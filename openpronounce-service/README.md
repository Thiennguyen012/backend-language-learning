# Pronunciation feedback scheduling

The default multipart request uses `execution_profile=legacy` and
`feedback_schedule=serial`. The experiment accepts `serial` or `parallel2`
with `legacy`, `local_aac_v1` or `server_pcm_v1`. Laravel requires
`APP_ENV=local` or `testing`, `SPEAKING_ASSESSMENT_PROVIDER=openpronounce`
and `SPEAKING_EXECUTION_EXPERIMENTS=true`. Compose passes the same experiment
flag to Python. Rebuild and recreate the service, refresh Laravel configuration
and restart queue workers after changing these settings. Keep the service private.

Use one container and the Dockerfile's single Uvicorn worker for the demo.
Each service process owns two IPA threads shared across all requests. With
multiple replicas or workers the upper bound is twice the total number of
service processes. This bound applies to feedback lookups only.

Up to 32 requests enter the IPA scheduler at once. Further callers wait for
capacity. Serial submits one word at a time in input order. Parallel submits
up to two independent words and replaces each completed lookup while keeping
the original indices. At most 64 lookups are outstanding per process, including
those running. Disconnects at the Python endpoint stop further lookups once
observed. Already running processes retain their five-second timeout. An
Android disconnect from Laravel does not cancel a dispatched queue job.

Compare the two schedules on the same build. Both include shared executor,
admission and timing overhead, including the serial experimental baseline.
`ipa_ms` measures the entire lookup stage including waiting. `service_ms`
starts in the route before thread dispatch and ends after feedback assembly.
`ipa.lookup_count` counts attempts for nonblank words, including duplicates
and failures. `ipa.max_concurrency` records peak overlapping lookup calls for
that request. A value below two is possible in either mode. Decode and model
scoring each run once before IPA. Report measured service time separately
from lookup time and client polling latency.
