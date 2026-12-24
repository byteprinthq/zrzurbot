"""check.py <id> [...]: is ext/<id>/zrzur.json in order, and its words there in all languages? Exit 1 when not."""
import json, os, re, sys

here = os.path.dirname(os.path.abspath(__file__))
LANGUAGES = ["en", "ar", "de", "fr", "es", "ru", "zh-Hans"]
GROUPS = "servers backups support signins security news other".split()
WHO = ["person", "event"]
KEY = re.compile(r"^[a-z][a-z0-9_]{0,39}$")


def words(path):
    found = {}
    with open(path, encoding="utf8") as file:
        for line in file:
            match = re.match(r"""^\s*'([^']+)'\s*=>\s*(['"])(.*)\2,\s*$""", line.rstrip("\n"))
            if match:
                found[match[1]] = match[3]
    return found


def check(folder):
    problems = []
    try:
        with open(os.path.join(folder, "zrzur.json"), encoding="utf8") as file:
            declared = json.load(file)
    except (OSError, ValueError) as why:
        return [f"zrzur.json: {why}"]
    if not isinstance(declared, dict) or declared.get("version") != 1 or not isinstance(declared.get("kinds"), list) or not declared["kinds"]:
        return ['zrzur.json: needs "version": 1 and a list "kinds"']
    needed, seen = [], set()
    for kind in declared["kinds"]:
        name = kind.get("id", "") if isinstance(kind, dict) else ""
        if not KEY.match(name) or name in seen:
            problems.append(f"kind id {name!r}: small letters, digits, _, each once")
            continue
        seen.add(name)
        if kind.get("group") not in GROUPS:
            problems.append(f"{name}: group is one of {', '.join(GROUPS)}")
        if not isinstance(kind.get("for"), list) or not kind["for"] or set(kind["for"]) - set(WHO):
            problems.append(f"{name}: for is a list of person and/or event")
        for switch in ("on", "mail"):
            if not isinstance(kind.get(switch), bool):
                problems.append(f"{name}: {switch} is true or false")
        if "only" in kind and (kind["only"] != "admins" or "person" not in (kind.get("for") or [])):
            problems.append(f'{name}: only is "admins", on a kind for persons')
        needed += [name, f"{name}_text"]
    handler = declared.get("handler")
    if handler is not None and not re.match(r"^[A-Za-z]+(\\[A-Za-z]+)+$", str(handler)):
        problems.append("handler: the full name of a PHP class")
    needed += [f"action.{key}" for key in declared.get("actions", [])]
    english = {}
    for language in LANGUAGES:
        try:
            have = words(os.path.join(folder, "resources", "lang", language, "zrzur.php"))
        except OSError:
            problems.append(f"{language}: resources/lang/{language}/zrzur.php is missing")
            continue
        for key in needed:
            if not have.get(key, "").strip():
                problems.append(f"{language}: {key} is missing")
            elif language == "en":
                english[key] = sorted(re.findall(r":[a-z_]+", have[key]))
            elif key in english and sorted(re.findall(r":[a-z_]+", have[key])) != english[key]:
                problems.append(f"{language}: {key} has other :names than English")
    return problems


bad = 0
for extension in sys.argv[1:] or ["?"]:
    found = check(os.path.join(here, "..", extension))
    bad += bool(found)
    print(f"{extension:15} " + ("in order" if not found else "\n                ".join(found)))
sys.exit(1 if bad else 0)
