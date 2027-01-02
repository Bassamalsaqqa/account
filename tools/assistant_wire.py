"""Offline wire checks shared by both repositories. Test code only."""
from hashlib import sha256
import json

from jsonschema import Draft202012Validator, FormatChecker
from openapi_spec_validator import validate


def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def reject_number(_value):
    raise ValueError("Numbers must be safe integers")


def integer(value):
    require(value != "-0" and abs(int(value)) < 2**53, "Noncanonical integer")
    return int(value)


def unique(pairs):
    result = dict(pairs)
    require(len(pairs) == len(result), "Duplicate key")
    return result


def checked(value, depth=0):
    if isinstance(value, (list, dict)):
        require(depth < 32, "Too deep")
    if isinstance(value, str):
        require(len(value.encode("utf-16-be")) <= 131072, "String too long")
    if isinstance(value, list):
        return [checked(v, depth + 1) for v in value]
    if isinstance(value, dict):
        keys = sorted(value, key=lambda k: k.encode("utf-16-be"))
        return {checked(k): checked(value[k], depth + 1) for k in keys}
    return value


def parse(raw, limit=1048576):
    require(len(raw) <= limit, "Too large")
    value = json.loads(raw.decode("utf-8"), object_pairs_hook=unique, parse_int=integer,
                       parse_float=reject_number, parse_constant=reject_number)
    require(isinstance(value, (list, dict)), "Bad root")
    return checked(value)


def digest(value):
    canonical = json.dumps(checked(value), ensure_ascii=False, separators=(",", ":"))
    return "sha256:" + sha256(canonical.encode()).hexdigest()


def mutate(body, path, value):
    from copy import deepcopy
    result = node = deepcopy(body)
    *parents, key = path.split(".")
    for part in parents:
        node = node[int(part)] if isinstance(node, list) else node[part]
    node[key] = value
    return result


def resolve(api, path):
    require(path.startswith("#/components/"), "Nonlocal reference")
    node = api
    for part in path[2:].split("/"):
        node = node[part]
    return node


def check_refs(api, node):
    if isinstance(node, list):
        for value in node:
            check_refs(api, value)
    if isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef", "$schema"}, "Unexpected resource")
        if "$ref" in node:
            resolve(api, node["$ref"])
        if node.get("type") == "object":
            require(node.get("additionalProperties") is False, "Open object")
        for value in node.values():
            check_refs(api, value)


def validator(api, schema):
    return Draft202012Validator({"components": api["components"], **schema},
                                 format_checker=FormatChecker())


def check_messages(api, examples, messages, negatives):
    check_refs(api, api)
    require(api["jsonSchemaDialect"] == "https://json-schema.org/draft/2020-12/schema", "Dialect")
    validate(api)
    components = api["components"]
    for spec in components["schemas"].values():
        Draft202012Validator.check_schema(spec)

    paths = api["paths"]
    expected = {"Capabilities": "capabilities", "Turn": "turn", "Revise": "revise",
                "PrepareMedia": "media/prepare", "Confirm": "confirm", "Cancel": "cancel",
                "Status": "status"}
    require(messages.keys() == expected.keys() and len(paths) == 14, "Action inventory")
    schemes = components["securitySchemes"]
    require(schemes["MobileBearer"]["scheme"] == "bearer" and
            schemes["WebSession"]["in"] == "cookie" and
            schemes["Csrf"]["name"] == "X-CSRF-TOKEN", "Authentication schemes")
    require(components["headers"]["NoStore"] ==
            {"required": True, "schema": {"type": "string", "const": "no-store"}}, "Caching")
    bindings = {}
    for prefix, security in [
        ("/api/assistant/v1/", {"WebSession": [], "Csrf": []}),
        ("/api/mobile/assistant/v1/companies/{companyId}/", {"MobileBearer": []}),
    ]:
        for action, tail in expected.items():
            vector = messages[action]
            path = paths[prefix + tail]
            require(list(path) == ["post"], tail)
            route = path["post"]
            require(route["security"] == [security], "Mixed transport")
            require(route.get("parameters", []) == (
                [{"$ref": "#/components/parameters/Company"}] if "MobileBearer" in security else []
            ), "Company binding")
            body = resolve(api, route["requestBody"]["$ref"])
            require(body["required"], "Optional envelope")
            schemas = {"requests": body["content"]["application/json"]["schema"]}
            require(schemas["requests"] == {"$ref": "#/components/schemas/" + action + "Request"},
                    "Request action mismatch")
            for status, ref in route["responses"].items():
                result = resolve(api, ref["$ref"])
                require(result["headers"]["Cache-Control"] ==
                        {"$ref": "#/components/headers/NoStore"}, "Cacheable response")
                schemas[status] = result["content"]["application/json"]["schema"]
            require(set(schemas) == {"requests", "200", "400", "401", "403", "404", "405",
                                    "406", "409", "413", "415", "422", "429", "500", "503"},
                    "HTTP outcomes")
            for status, schema in schemas.items():
                test = validator(api, schema)
                if status in ("200", "requests"):
                    labels = vector["requests" if status == "requests" else "success"]
                else:
                    labels = [vector["errors"][status]] if status in vector.get("errors", {}) else []
                    error = resolve(api, schema["$ref"])
                    codes = error["properties"]["code"]
                    for code in codes["enum"] if "enum" in codes else [codes["const"]]:
                        envelope = {"protocol_version": 1, "kind": "exception", "code": code}
                        require(test.is_valid(envelope) and
                                not test.is_valid({**envelope, "details": "private"}), "Unsafe error")
                    if action in ("Cancel", "Status"):
                        require(not test.is_valid(examples["stopped"]), "Stopped recovery")
                for label in labels:
                    require(test.is_valid(examples[label]), f"{tail} {status} {label}")
                    bindings.setdefault(label, []).append(test)
    require(bindings.keys() == examples.keys(), "Unbound example")
    for case in negatives["changes"]:
        label = case["example"]
        altered = mutate(examples[label], case["field"], case["value"])
        for test in bindings[label]:
            require(not test.is_valid(altered), f"Accepted {label}.{case['field']}")
    raw = [(v["name"], v["wire"].encode()) for v in negatives["raw"]]
    raw += [("UTF-8", b'{"x":"\xff"}'), ("limit", b" " * 1048576 + b"{}"),
            ("depth", b"[" * 33 + b"]" * 33), ("long", b'["' + b"x" * 65537 + b'"]')]
    for label, data in raw:
        try:
            parse(data)
        except (ValueError, RecursionError):
            continue
        raise ValueError("Accepted " + label)
    print(f"PASS {len(paths)} routes, {len(components['schemas'])} schemas, "
          f"{len(bindings)} examples, {len(negatives['changes']) + len(raw)} malformed inputs")
