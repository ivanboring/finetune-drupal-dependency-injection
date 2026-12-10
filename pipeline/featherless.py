"""Minimal client for OpenAI-compatible chat APIs: Featherless (default), Fireworks, and the
model endpoint from the installer (DI_LLM_BASE_URL: RunPod, a local vLLM or any other server)."""

import json
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

from . import env

API = "https://api.featherless.ai/v1"
# name -> (display name, base URL, key getter, key variable, key required). URLs are read when called.
PROVIDERS = {
    "featherless": ("Featherless", lambda: API, env.featherless_key, "FEATHERLESS_API_KEY", True),
    "fireworks": ("Fireworks", lambda: "https://api.fireworks.ai/inference/v1", env.fireworks_key,
                  "FIREWORKS_API_KEY", True),
    # The installer's endpoint. Its key is RUNPOD_API whatever the server; a local server may need none.
    "endpoint": ("the model endpoint", env.llm_base_url, env.runpod_key, "RUNPOD_API", False),
}
# Words in an error body that mean "try again later" rather than "this request is wrong".
TRANSIENT = ("concurrency", "rate limit", "too many", "overload", "busy", "unavailable", "timeout", "try again")


class FeatherlessError(RuntimeError):
    def __init__(self, message, status=None):
        super().__init__(message)
        self.status = status  # the HTTP status, when the server answered


def _host(url):
    """The host of a URL, for messages (never the key, never the path)."""
    return urllib.parse.urlsplit(url).netloc or url


def _note(text):
    print(f"  … {text}", file=sys.stderr, flush=True)


def chat(model, messages, *, provider="featherless", api_base=None, api_key=None, max_tokens=6000,
         temperature=0.0, thinking=False, timeout=None, retries=6):
    """Return {"text", "reasoning", "usage", "seconds"} for one chat completion.

    api_base points at any other OpenAI-compatible server (a local vLLM, say); its key
    is optional. Self-hosted endpoints wait DI_LLM_TIMEOUT seconds for an answer, hosted
    APIs 900.
    """
    if api_base:
        api, key = api_base.rstrip("/"), api_key or ""
        name = _host(api)
    else:
        name, get_api, get_key, key_name, key_required = PROVIDERS[provider]
        api, key = get_api().rstrip("/"), get_key()
        if not api:
            raise FeatherlessError(f"No {name}: set DI_LLM_BASE_URL in .ddev/.env.")
        if key_required and not key:
            raise FeatherlessError(f"No {name} key: set {key_name} in .ddev/.env or .env.")
        if provider == "endpoint":
            name = _host(api)
    if timeout is None:
        timeout = env.llm_timeout() if (api_base or provider == "endpoint") else 900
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
                _note(f"HTTP {e.code} from {name}; retry {attempt + 1}/{retries} in {wait:.0f} s")
                time.sleep(wait)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"HTTP {e.code} from {name} for {model}: {detail}", e.code) from None
        except (urllib.error.URLError, TimeoutError) as e:
            if attempt < retries:
                reason = "no answer in time (a GPU may still be starting)" if "timed out" in str(e) \
                    or isinstance(e, TimeoutError) else f"can't reach it ({e})"
                _note(f"{name}: {reason}; retry {attempt + 1}/{retries} in {delay} s")
                time.sleep(delay)
                delay = min(delay * 2, 120)
                continue
            raise FeatherlessError(f"Could not reach {name}: {e}") from None
        if not payload.get("choices"):
            # Some errors (concurrency, context length) arrive in a 200 body.
            detail = json.dumps(payload.get("error") or payload)[:500]
            if attempt < retries and any(w in detail.lower() for w in TRANSIENT):
                _note(f"{name} is busy; retry {attempt + 1}/{retries} in {delay} s")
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
