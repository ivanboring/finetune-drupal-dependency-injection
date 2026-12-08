"""The one prompt builder used for training data, evals and inference.

Two variants:
  bare     the file (plus the module's services.yml for service classes)
  context  the same, plus facts from php/context.php: class type, parent
           constructor and create(), inherited properties, and the service
           behind every \\Drupal:: call.
"""

SYSTEM = """You refactor Drupal 11 PHP code. Replace the \\Drupal:: static service calls in the given class with dependency injection.

Rules:
- Inject services the way the class type requires: services and event subscribers get constructor arguments listed in their services.yml entry; plugins implement ContainerFactoryPluginInterface; plugins, forms and controllers get services through create() (the inherited one autowires typed constructor parameters); entity handlers through createInstance(); hook classes through autowired constructor parameters.
- Type-hint the interface where one exists. Call the parent constructor with every argument it needs.
- Do not redeclare a property the parent class already declares; assign it instead.
- Leave \\Drupal:: calls unchanged inside static methods and in classes that do not support dependency injection, such as entities.
- Keep behaviour identical and change nothing else. Keep the existing coding style.

Answer with the complete updated PHP file in one ```php block. If the class's services.yml entry must change, add the updated entry (under `services:`, like the one you were given) in one ```yaml block after it. If nothing should change, return the file unchanged. No other text."""

VARIANTS = ("bare", "context")


def _short(name):
    return name.rsplit("\\", 1)[-1] if name else name


def facts(ctx):
    """Render php/context.php output as a short list of facts."""
    lines = [f"- Class type: {ctx['type']}. {ctx['type_note']}"]
    parent = ctx.get("parent")
    if parent:
        lines.append(f"- Parent class: \\{parent['class']}")
        ctor = parent.get("constructor")
        if ctor:
            lines.append(f"- Parent constructor (declared in \\{ctor['declared_in']}): {ctor['signature']}")
        else:
            lines.append("- The parent class has no constructor.")
        create = parent.get("create")
        if create and create.get("source"):
            lines.append(f"- Parent create() (declared in \\{create['declared_in']}):\n```php\n{create['source']}\n```")
        untyped = [p["name"] for p in parent.get("properties", []) if p["type"] is None]
        typed = [f"${p['name']} ({p['type']})" for p in parent.get("properties", []) if p["type"] is not None]
        if untyped:
            lines.append("- Inherited properties without a type (assign them; redeclaring them with a type is a fatal error): "
                         + ", ".join(f"${n}" for n in untyped))
        if typed:
            lines.append("- Inherited typed properties: " + ", ".join(typed))
    calls = ctx.get("calls", [])
    if calls:
        lines.append("- \\Drupal calls:")
        for call in calls:
            if not call["injectable"]:
                lines.append(f"  - line {call['line']} {call['code']}: leave as is ({call['reason']})")
            elif call.get("service") and call.get("service_exists"):
                text = f"  - line {call['line']} {call['code']}: service \"{call['service']}\", inject as \\{call['inject_as']}"
                if call.get("then"):
                    text += f", then call {call['then']}"
                lines.append(text)
            else:
                lines.append(f"  - line {call['line']} {call['code']}: no matching service found")
    return "\n".join(lines)


def user_message(case, variant):
    """case: dict with path, code, services_yml (optional), context (for the context variant)."""
    parts = [f"File: {case['path']}\n```php\n{case['code'].rstrip()}\n```"]
    if case.get("services_yml") is not None:
        parts.append(f"File: {case['services_path']} (entry for this class)\n```yaml\n{case['services_yml'].rstrip()}\n```")
    if variant == "context":
        parts.append("Facts from the codebase:\n" + facts(case["context"]))
    return "\n\n".join(parts)


def answer(code, entry=None):
    """The assistant answer for a target file (and changed services.yml entry)."""
    text = f"```php\n{code.rstrip()}\n```"
    if entry:
        text += f"\n\n```yaml\n{entry.rstrip()}\n```"
    return text


def messages(case, variant):
    if variant not in VARIANTS:
        raise ValueError(f"Unknown prompt variant {variant!r}; use one of {VARIANTS}")
    return [
        {"role": "system", "content": SYSTEM},
        {"role": "user", "content": user_message(case, variant)},
    ]
