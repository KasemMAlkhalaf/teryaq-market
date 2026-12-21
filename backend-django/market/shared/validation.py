"""Request validation with Laravel's rules and messages, so clients see the same errors.

    data = validate(request, {"phone": "required|string|max:30", "per_page": "nullable|integer|min:1|max:100"},
                    messages={"phone.regex": "..."})

Rules run in order; the first failing rule gives the field its message (Laravel's bail-less
default would list several; the apps only ever show the first). Returns only the fields
that have rules and were sent, like $request->validated().
"""
import re
import uuid as _uuid

from .clock import parse_date
from .errors import ValidationFailed

DEFAULTS = {
    "required": "The {attr} field is required.",
    "string": "The {attr} field must be a string.",
    "integer": "The {attr} field must be an integer.",
    "numeric": "The {attr} field must be a number.",
    "boolean": "The {attr} field must be true or false.",
    "array": "The {attr} field must be an array.",
    "min.string": "The {attr} field must be at least {0} characters.",
    "min.numeric": "The {attr} field must be at least {0}.",
    "min.array": "The {attr} field must have at least {0} items.",
    "max.string": "The {attr} field must not be greater than {0} characters.",
    "max.numeric": "The {attr} field must not be greater than {0}.",
    "max.array": "The {attr} field must not have more than {0} items.",
    "max.file": "The {attr} field must not be greater than {0} kilobytes.",
    "digits": "The {attr} field must be {0} digits.",
    "digits_between": "The {attr} field must be between {0} and {1} digits.",
    "between.numeric": "The {attr} field must be between {0} and {1}.",
    "in": "The selected {attr} is invalid.",
    "regex": "The {attr} field format is invalid.",
    "email": "The {attr} field must be a valid email address.",
    "uuid": "The {attr} field must be a valid UUID.",
    "date": "The {attr} field must be a valid date.",
    "date_format": "The {attr} field must match the format {0}.",
    "confirmed": "The {attr} field confirmation does not match.",
    "different": "The {attr} field and {other} must be different.",
    "url": "The {attr} field must be a valid URL.",
    "after_or_equal": "The {attr} field must be a date after or equal to {other}.",
    "before": "The {attr} field must be a date before {other}.",
    "after": "The {attr} field must be a date after {other}.",
    "unique": "The {attr} has already been taken.",
    "file": "The {attr} field must be a file.",
    "letters": "The {attr} field must contain at least one letter.",
    "numbers": "The {attr} field must contain at least one number.",
    "size.string": "The {attr} field must be {0} characters.",
    "required_if": "The {attr} field is required when {other} is {1}.",
    "prohibited": "The {attr} field is prohibited.",
    "required_with": "The {attr} field is required when {other} is present.",
    "present": "The {attr} field must be present.",
}

PASSWORD = "required|string|min:8|letters|numbers|max:72"
PASSWORD_MESSAGES = {
    "password.min": "كلمة المرور 8 أحرف على الأقل.",
    "password.letters": "كلمة المرور يجب أن تحتوي حرفاً.",
    "password.numbers": "كلمة المرور يجب أن تحتوي رقماً.",
}

_INT = re.compile(r"^[+-]?\d+$")
_NUM = re.compile(r"^[+-]?(\d+(\.\d*)?|\.\d+)$")
_EMAIL = re.compile(r"^[^@\s]+@[^@\s]+\.[^@\s]+$")
_URL = re.compile(r"^https?://[^\s/$.?#][^\s]*$", re.I)


def _is_int(v):
    return isinstance(v, int) and not isinstance(v, bool) or isinstance(v, str) and bool(_INT.match(v))


def _is_num(v):
    return isinstance(v, (int, float)) and not isinstance(v, bool) or isinstance(v, str) and bool(_NUM.match(v))


def _is_file(v):
    return hasattr(v, "read") and hasattr(v, "size")


def _kind(v, rules):
    if _is_file(v):
        return "file"
    if isinstance(v, (list, dict)):
        return "array"
    if any(r in ("integer", "numeric") for r in rules) and _is_num(v):
        return "numeric"
    return "string"


def _size(v, kind):
    if kind == "file":
        return v.size / 1024
    if kind == "array":
        return len(v)
    if kind == "numeric" and _is_num(v):
        return float(v)
    return len(str(v))


def _split(spec):
    if isinstance(spec, (list, tuple)):
        return list(spec)
    out = []
    for part in spec.split("|"):
        out.append(part)
    return out


_MISSING = object()


def dget(data, path, default=None):
    """data_get(): "items.0.qty" walks dicts and lists."""
    cur = data
    for seg in path.split("."):
        if isinstance(cur, dict) and seg in cur:
            cur = cur[seg]
        elif isinstance(cur, list) and seg.isdigit() and int(seg) < len(cur):
            cur = cur[int(seg)]
        else:
            return default
    return cur


def dset(data, path, value):
    segs = path.split(".")
    cur = data
    for i, seg in enumerate(segs[:-1]):
        nxt = segs[i + 1]
        if isinstance(cur, list):
            idx = int(seg)
            while len(cur) <= idx:
                cur.append(None)
            if not isinstance(cur[idx], (dict, list)):
                cur[idx] = [] if nxt.isdigit() else {}
            cur = cur[idx]
        else:
            if not isinstance(cur.get(seg), (dict, list)):
                cur[seg] = [] if nxt.isdigit() else {}
            cur = cur[seg]
    last = segs[-1]
    if isinstance(cur, list):
        idx = int(last)
        while len(cur) <= idx:
            cur.append(None)
        cur[idx] = value
    else:
        cur[last] = value


def _expand(data, pattern):
    """"variants.*.sku" -> ["variants.0.sku", "variants.1.sku"], over the keys that were sent."""
    if "*" not in pattern:
        return [pattern]
    out = [""]
    for seg in pattern.split("."):
        nxt = []
        for prefix in out:
            if seg == "*":
                node = dget(data, prefix) if prefix else data
                keys = range(len(node)) if isinstance(node, list) else (node.keys() if isinstance(node, dict) else [])
                nxt.extend(f"{prefix}.{k}" if prefix else str(k) for k in keys)
            else:
                nxt.append(f"{prefix}.{seg}" if prefix else seg)
        out = nxt
    return out


def _pattern_match(key, field):
    """Does a messages key like "variants.*.sku" name this concrete field?"""
    a, b = key.split("."), field.split(".")
    return len(a) == len(b) and all(x == "*" or x == y for x, y in zip(a, b))


def validate(data, rules, messages=None, attributes=None):
    """data: a dict (use inputs(request)). rules: {field: "a|b:c" or [rule, callable]}; "items.*.qty" works."""
    messages = messages or {}
    errors = {}
    clean = {}
    expanded = []
    for pattern, spec in rules.items():
        for field in _expand(data, pattern):
            expanded.append((field, pattern, spec))
    for field, pattern, spec in expanded:
        rule_list = _split(spec)
        names = [r.split(":", 1)[0] for r in rule_list if isinstance(r, str)]
        value = dget(data, field, _MISSING)
        present = value is not _MISSING
        if not present:
            value = None
        attr = (attributes or {}).get(field) or (attributes or {}).get(pattern) or field.replace("_", " ")

        def fail(rule, *args, other=None, field=field, pattern=pattern, attr=attr):
            base = rule.split(".")[0]
            msg = (messages.get(f"{field}.{rule}") or messages.get(f"{field}.{base}")
                   or messages.get(f"{pattern}.{rule}") or messages.get(f"{pattern}.{base}")
                   or next((m for k, m in messages.items() if "*" in k and k.endswith("." + base) and _pattern_match(k[:-len(base) - 1], field)), None)
                   or messages.get(base) or DEFAULTS.get(rule) or DEFAULTS.get(base))
            other_attr = (other or "").replace("_", " ")
            errors.setdefault(field, []).append(msg.format(*args, attr=attr, other=other_attr))

        if "sometimes" in names and not present:
            continue
        if "present" in names and not present:
            fail("present")
            continue
        if "required" in names and (value is None or value == "" or value == [] or value == {}):
            fail("required")
            continue
        empty = value is None or value == "" or value == [] and "array" not in names
        if empty:
            if "required" in names:
                fail("required")
            elif "required_if" in names:
                spec_r = next(r for r in rule_list if isinstance(r, str) and r.startswith("required_if:"))
                other, *vals = spec_r.split(":", 1)[1].split(",")
                if str(data.get(other)) in vals:
                    fail("required_if", other, vals[0], other=other)
            elif "required_with" in names:
                spec_r = next(r for r in rule_list if isinstance(r, str) and r.startswith("required_with:"))
                others = spec_r.split(":", 1)[1].split(",")
                if any(dget(data, o) not in (None, "", []) for o in others):
                    fail("required_with", other=" / ".join(others))
            if present and "nullable" in names or present and not ("required" in names):
                dset(clean, field, None if value == "" else value)
            continue
        if "prohibited" in names:
            fail("prohibited")
            continue
        kind = _kind(value, names)
        stop = "bail" in names  # Laravel checks every rule of a field unless it says bail
        for rule in rule_list:
            if callable(rule):
                msg = rule(value, data)
                if msg:
                    errors.setdefault(field, []).append(msg)
                    if stop:
                        break
                continue
            name, _, arg = rule.partition(":")
            args = arg.split(",") if arg else []
            bad = False
            if name in ("required", "nullable", "sometimes", "bail", "required_if", "required_with", "present"):
                continue
            elif name == "string":
                bad = not isinstance(value, str)
            elif name == "integer":
                bad = not _is_int(value)
            elif name == "numeric":
                bad = not _is_num(value)
            elif name == "boolean":
                bad = value not in (True, False, 0, 1, "0", "1", "true", "false")
            elif name == "array":
                bad = not isinstance(value, (list, dict))
            elif name == "file" or name == "image":
                bad = not _is_file(value)
            elif name in ("min", "max", "size"):
                n = float(args[0])
                s = _size(value, kind)
                bad = s < n if name == "min" else s > n if name == "max" else s != n
                if bad:
                    fail(f"{name}.{kind}", args[0])
                    if stop:
                        break
                continue
            elif name == "between":
                s = _size(value, kind)
                bad = not (float(args[0]) <= s <= float(args[1]))
                if bad:
                    fail(f"between.{kind}", *args)
                    if stop:
                        break
                continue
            elif name == "digits":
                bad = not (isinstance(value, (str, int)) and re.fullmatch(r"\d+", str(value)) and len(str(value)) == int(args[0]))
            elif name == "digits_between":
                bad = not (re.fullmatch(r"\d+", str(value)) and int(args[0]) <= len(str(value)) <= int(args[1]))
            elif name == "in":
                bad = str(value) not in args or isinstance(value, (list, dict))
            elif name == "regex":
                pat = arg
                if len(pat) > 1 and pat[0] == "/":
                    body, _, flags = pat[1:].rpartition("/")
                    pat = ("(?i)" if "i" in flags else "") + body
                bad = not isinstance(value, (str, int)) or not re.search(pat, str(value))
            elif name == "email":
                bad = not isinstance(value, str) or not _EMAIL.match(value)
            elif name == "uuid":
                try:
                    _uuid.UUID(str(value))
                    bad = not re.fullmatch(r"[0-9a-fA-F-]{36}", str(value))
                except ValueError:
                    bad = True
            elif name == "url":
                bad = not isinstance(value, str) or not _URL.match(value)
            elif name == "date":
                bad = parse_date(value) is None
            elif name == "date_format":
                bad = parse_date(value) is None
            elif name == "confirmed":
                bad = dget(data, f"{field}_confirmation") != value
            elif name == "different":
                bad = data.get(args[0]) == value
                if bad:
                    fail("different", other=args[0])
                    if stop:
                        break
                continue
            elif name in ("after_or_equal", "before", "after"):
                other = data.get(args[0])
                a, b = parse_date(value), parse_date(other) if other is not None else parse_date(args[0])
                if b is not None and a is not None:
                    bad = a < b if name == "after_or_equal" else a <= b if name == "after" else a >= b
                if bad:
                    fail(name, other=args[0])
                    if stop:
                        break
                continue
            elif name == "letters":
                bad = not re.search(r"[^\W\d_]", str(value))
            elif name == "numbers":
                bad = not re.search(r"\d", str(value))
            else:
                raise ValueError(f"Unknown rule {name}")
            if bad:
                fail(name, *args)
                if stop:
                    break
        dset(clean, field, value)
    if errors:
        raise ValidationFailed(errors)
    return clean
