"""Minimal client for OpenAI-compatible chat APIs: Featherless (default), Fireworks and RunPod."""

import json
import time
import urllib.error
import urllib.request

from . import env

API = "https://api.featherless.ai/v1"
# name -> (display name, base URL, key getter, key variable). The RunPod URL is read when called.
PROVIDERS = {
    "featherless": ("Featherless", lambda: API, env.featherless_key, "FEATHERLESS_API_KEY"),
    "fireworks": ("Fireworks", lambda: "https://api.fireworks.ai/inference/v1", env.fireworks_key, "FIREWORKS_API_KEY"),
    "runpod": ("RunPod", env.runpod_endpoint, env.runpod_key, "RUNPOD_API"),
}
# Words in an error body that mean "try again later" rather than "this request is wrong".
TRANSIENT = ("concurrency", "rate limit", "too many", "overload", "busy", "unavailable", "timeout", "try again")


class FeatherlessError(RuntimeError):
    pass


def chat(model, messages, *, provider="featherless", api_base=None, api_key=None, max_tokens=6000,
         temperature=0.0, thinking=False, timeout=900, retries=6):
    """Return {"text", "reasoning", "usage", "seconds"} for one chat completion.

    api_base points at any other OpenAI-compatible server (a local vLLM, say); its key
    is optional.
    """
    if api_base:
        api, name, key = api_base.rstrip("/"), api_base, api_key or ""
    else:
        name, get_api, get_key, key_name = PROVIDERS[provider]
        api, key = get_api().rstrip("/"), get_key()
        if not api:
            raise FeatherlessError(f"No {name} endpoint: set RUNPOD_ENDPOINT in .ddev/.env.")
        if not key:
            raise FeatherlessError(f"No {name} key: set {key_name} in .ddev/.env or .env.")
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
            f"{api}/chat/completions", data=data, method="POST",
            headers={"Content-Type": "application/json", **({"Authorization": f"Bearer {key}"} if key else {})},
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
            raise FeatherlessError(f"HTTP {e.code} from {name} for {model}: {detail}") from None
        except (urllib.error.URLError, TimeoutError) as e:
            if attempt < retries:
                time.sleep(delay)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"Could not reach {name}: {e}") from None
        if not payload.get("choices"):
            # Some errors (concurrency, context length) arrive in a 200 body.
            detail = json.dumps(payload.get("error") or payload)[:500]
            if attempt < retries and any(w in detail.lower() for w in TRANSIENT):
                time.sleep(delay)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"No answer from {name} for {model}: {detail}")
        choice = payload["choices"][0]
        message = choice.get("message") or {}
        return {
            "text": message.get("content") or "",
            "reasoning": message.get("reasoning_content") or message.get("reasoning") or "",
            "finish_reason": choice.get("finish_reason"),
            "usage": payload.get("usage") or {},
            "seconds": round(time.time() - start, 1),
        }
    raise FeatherlessError(f"{name} kept failing; giving up.")
