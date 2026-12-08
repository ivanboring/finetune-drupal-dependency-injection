"""Pull the PHP file (and optional services.yml) out of a model answer."""

import re

FENCE = re.compile(r"```[ \t]*([\w.+-]*)[^\n]*\n(.*?)```", re.S)
THINK = re.compile(r"<think>.*?</think>", re.S)


def answer(text):
    """Return {"php": str|None, "yaml": str|None}."""
    text = THINK.sub("", text or "")
    php = yaml = None
    for lang, body in FENCE.findall(text):
        lang = lang.lower()
        if php is None and (lang == "php" or body.lstrip().startswith("<?php")):
            php = body
        elif yaml is None and lang in ("yaml", "yml"):
            yaml = body
    if php is None and text.lstrip().startswith("<?php"):
        php = text
    if php is not None and not php.endswith("\n"):
        php += "\n"
    return {"php": php, "yaml": yaml}
