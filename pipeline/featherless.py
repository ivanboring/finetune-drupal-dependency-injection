"""Minimal client for Featherless's OpenAI-compatible chat API."""

import json
import time
import urllib.error
import urllib.request

from . import env

API = "https://api.featherless.ai/v1"
# Words in an error body that mean "try again later" rather than "this request is wrong".
TRANSIENT = ("concurrency", "rate limit", "too many", "overload", "busy", "unavailable", "timeout", "try again")


class FeatherlessError(RuntimeError):
    pass


def chat(model, messages, *, max_tokens=6000, temperature=0.0, thinking=False, timeout=900, retries=6):
    """Return {"text", "reasoning", "usage", "seconds"} for one chat completion."""
    key = env.featherless_key()
    if not key:
        raise FeatherlessError("No Featherless key: set FEATHERLESS_API_KEY in .ddev/.env (or FEATHERLESS in .env).")
    body = {
        "model": model,
        "messages": messages,
        "max_tokens": max_tokens,
        "temperature": temperature,
        # Qwen3/3.5 chat templates read this; other templates ignore it.
        "chat_template_kwargs": {"enable_thinking": bool(thinking)},
    }
    data = json.dumps(body).encode()
    delay = 5
    for attempt in range(retries + 1):
        request = urllib.request.Request(
            f"{API}/chat/completions", data=data, method="POST",
            headers={"Authorization": f"Bearer {key}", "Content-Type": "application/json"},
        )
        start = time.time()
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                payload = json.loads(response.read())
        except urllib.error.HTTPError as e:
            detail = e.read().decode(errors="replace")[:500]
            if e.code in (429, 500, 502, 503, 504) and attempt < retries:
                wait = float(e.headers.get("Retry-After") or delay)
                time.sleep(wait)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"HTTP {e.code} from Featherless for {model}: {detail}") from None
        except (urllib.error.URLError, TimeoutError) as e:
            if attempt < retries:
                time.sleep(delay)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"Could not reach Featherless: {e}") from None
        if not payload.get("choices"):
            # Featherless sometimes reports errors (concurrency, context length) in a 200 body.
            detail = json.dumps(payload.get("error") or payload)[:500]
            if attempt < retries and any(w in detail.lower() for w in TRANSIENT):
                time.sleep(delay)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"No answer from Featherless for {model}: {detail}")
        choice = payload["choices"][0]
        message = choice.get("message") or {}
        return {
            "text": message.get("content") or "",
            "reasoning": message.get("reasoning_content") or message.get("reasoning") or "",
            "finish_reason": choice.get("finish_reason"),
            "usage": payload.get("usage") or {},
            "seconds": round(time.time() - start, 1),
        }
    raise FeatherlessError("Featherless kept failing; giving up.")
