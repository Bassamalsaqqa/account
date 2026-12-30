"""Validate the independently discoverable opening trade balances v1 profile, OpenAPI spec and synthetic evidence."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal
from hashlib import sha256
import json
from pathlib import Path
import re
import sys
import unicodedata

from jsonschema import Draft202012Validator, FormatChecker
from openapi_spec_validator import validate as validate_openapi

TOOLS_DIR = Path(__file__).resolve().parent
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

from assistant_wire import check_refs, digest, parse, require

ACTIONS = ("customer.opening", "vendor.opening")
VERBS = {"capabilities", "prepare", "revise", "confirm", "status", "cancel"}
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
EXPECTED_MANIFEST = "4b1bbdcc03a16c0d0066612cd334a60950d3f803ef1dd2d08a9b494dd002a7c2"
MANIFEST_FILES = ["README.md", "examples.json", "openapi.json", "openings.json"]
FORBIDDEN_DISCRIMINATORS = (
    "record_version",
    "update_version",
    "draft_version",
    "catalog_version",
    "directory_version",
    "purchase_version",
    "quote_version",
    "inventory_version",
    "amendment_version",
    "correction_version",
    "workflow_version",
    "menu_version",
)
ALLOWED_KEYWORDS = {
    "$defs", "$ref", "$schema", "additionalProperties", "allOf", "const", "enum", "if",
    "items", "maxItems", "maxLength", "maximum", "minLength", "minimum", "not", "oneOf",
    "pattern", "properties", "request", "required", "response", "then", "title", "type",
    "uniqueItems", "x-operations",
}
HIDDEN_FORMAT_CHARS = {
    0x00AD, 0x034F, 0x061C, 0x06DD, 0x070F, 0x0890, 0x0891, 0x08E2,
    0x115F, 0x1160, 0x17B4, 0x17B5, *range(0x180B, 0x1810), 0x2028, 0x2029,
    *range(0xFE00, 0xFE10), *range(0xE0100, 0xE01F0),
    0x2800, 0x3164, 0xFEFF, 0xFFA0, 0xFFF9, 0xFFFA, 0xFFFB, 0x1D159,
}
AMOUNT_RE = re.compile(r"^(?:0\.(?:0[1-9]|[1-9][0-9])|[1-9][0-9]{0,11}\.[0-9]{2})\Z")
ISO_DATE_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}\Z")
ULID_RE = re.compile(r"^[0-7][0-9A-HJKMNP-TV-Z]{25}\Z")
SHOP_DATE = "2026-12-30"
NOW = "2026-12-30T09:04:00Z"
DISPATCHED = "2026-12-30T09:01:55Z"
REQUESTED = "2026-12-30T09:02:55Z"
MAX_AMOUNT = Decimal("999999999999.99")


def payload_digest(confirm_request):
    return digest({k: v for k, v in confirm_request.items() if k != "payload_digest"})


def normalize_record_status_header(value):
    return value if value in ("posted", "reversed") else "unverified"


def check_closed_local(node):
    if isinstance(node, list):
        for item in node:
            check_closed_local(item)
    elif isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef", "else", "dependentSchemas"}, "Unexpected schema resource")
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in schema: {forbidden}")
        if node.get("type") == "object":
            require(node.get("additionalProperties") is False, "Open object schema")
        for key, value in node.items():
            if key == "$schema":
                require(value == "https://json-schema.org/draft/2020-12/schema", "Unexpected dialect")
            elif key in ("properties", "$defs", "x-operations") and isinstance(value, dict):
                for child in value.values():
                    check_closed_local(child)
            else:
                require(key in ALLOWED_KEYWORDS, f"Unsupported restricted-validator keyword: {key}")
                check_closed_local(value)


def rewrite_refs_for_openapi(node):
    if isinstance(node, list):
        return [rewrite_refs_for_openapi(v) for v in node]
    if isinstance(node, dict):
        out = {}
        for k, v in node.items():
            if k == "$ref" and isinstance(v, str):
                if v.startswith("#/$defs/"):
                    out[k] = "#/components/schemas/" + v[len("#/$defs/"):]
                elif v.startswith("../../v1/openapi.json#/components/schemas/"):
                    out[k] = "#/components/schemas/" + v.split("/")[-1]
                else:
                    raise ValueError(f"Unexpected ref: {v}")
            else:
                out[k] = rewrite_refs_for_openapi(v)
        return out
    return node


def check_no_foreign_discriminators(node):
    if isinstance(node, list):
        for item in node:
            check_no_foreign_discriminators(item)
    elif isinstance(node, dict):
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in OpenAPI: {forbidden}")
        for value in node.values():
            check_no_foreign_discriminators(value)


def check_openapi(api, profile, base, examples):
    check_refs(api, api)
    check_no_foreign_discriminators(api)
    require(api["jsonSchemaDialect"] == "https://json-schema.org/draft/2020-12/schema", "OpenAPI dialect drift")
    validate_openapi(api)

    components = api["components"]
    for spec in components["schemas"].values():
        Draft202012Validator.check_schema(spec)

    for name, spec in profile["$defs"].items():
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(spec),
                f"OpenAPI schema drift for {name}")

    schemes = components["securitySchemes"]
    require(schemes["MobileBearer"]["scheme"] == "bearer"
            and schemes["WebSession"]["in"] == "cookie"
            and schemes["Csrf"]["name"] == "X-CSRF-TOKEN", "OpenAPI auth scheme drift")
    require(components["headers"]["NoStore"] ==
            {"required": True, "schema": {"type": "string", "const": "no-store"}}, "OpenAPI NoStore drift")
    require(components["headers"]["RecordStatus"]["schema"] ==
            {"type": "string", "enum": ["posted", "reversed"]}, "OpenAPI RecordStatus drift")
    require(components["parameters"]["Company"] == base["components"]["parameters"]["Company"],
            "OpenAPI Company parameter drift")

    paths = api["paths"]
    expected = {
        "capabilities": "Capabilities",
        "prepare": "Prepare",
        "revise": "Revise",
        "confirm": "Confirm",
        "status": "Status",
        "cancel": "Cancel",
    }
    require(len(paths) == 12, "OpenAPI route count must be 12")
    expected_statuses = {"200", "400", "401", "403", "404", "405", "406", "409", "413", "415", "422", "429", "500", "503"}

    for prefix, security in (
        ("/api/assistant/v1/openings/", {"WebSession": [], "Csrf": []}),
        ("/api/mobile/assistant/v1/companies/{companyId}/openings/", {"MobileBearer": []}),
    ):
        for tail, action_name in expected.items():
            path = paths[prefix + tail]
            require(list(path) == ["post"], f"Non-POST method on {tail}")
            route = path["post"]
            require(route["security"] == [security], f"Mixed transport on {tail}")
            require(route.get("parameters", []) == (
                [{"$ref": "#/components/parameters/Company"}] if "MobileBearer" in security else []
            ), f"Company binding drift on {tail}")
            rb = components["requestBodies"][action_name]
            require(route["requestBody"] == {"$ref": f"#/components/requestBodies/{action_name}"} and rb["required"],
                    f"Request body drift on {tail}")
            require(set(route["responses"]) == expected_statuses, f"HTTP outcome set drift on {tail}")
            for status_code, resp_ref in route["responses"].items():
                resp = components["responses"][resp_ref["$ref"].split("/")[-1]]
                require(resp["headers"]["Cache-Control"] == {"$ref": "#/components/headers/NoStore"},
                        f"Cacheable response on {tail} {status_code}")
                schema = resp["content"]["application/json"]["schema"]
                if status_code not in ("200",):
                    err_validator = Draft202012Validator({"components": components, **schema}, format_checker=FormatChecker())
                    err_schema = components["schemas"][schema["$ref"].split("/")[-1]]
                    codes = err_schema["properties"]["code"]
                    for code in codes["enum"] if "enum" in codes else [codes["const"]]:
                        envelope = {"protocol_version": 1, "kind": "exception", "code": code}
                        require(err_validator.is_valid(envelope)
                                and not err_validator.is_valid({**envelope, "details": "private"}),
                                f"Unsafe error envelope on {tail} {status_code}")
                    if tail in ("cancel", "status"):
                        require(not err_validator.is_valid({"protocol_version": 1, "kind": "exception", "code": "STOPPED"}),
                                f"Stopped recovery error allowed on {tail} {status_code}")
                    if tail in ("capabilities", "status") and status_code == "409":
                        require(err_schema["properties"]["code"] == {"type": "string", "const": "CONFLICT"},
                                f"Unexpected 409 error on {tail}")

            req_validator = Draft202012Validator(
                {"components": components, **rb["content"]["application/json"]["schema"]},
                format_checker=FormatChecker(),
            )
            ok_schema = components["responses"][action_name]["content"]["application/json"]["schema"]
            resp_validator = Draft202012Validator(
                {"components": components, **ok_schema},
                format_checker=FormatChecker(),
            )
            for pair in examples[tail]:
                req_validator.validate(pair["request"])
                resp_validator.validate(pair["response"])


def check_correspondence(profile, corrections):
    require(profile["x-operations"] == corrections["x-operations"], "x-operations drift against corrections/v1")
    for schema_name in ("CapabilitiesRequest", "Capabilities", "PrepareRequest", "ReviseRequest",
                        "Review", "ConfirmRequest", "Result", "StatusRequest", "Status",
                        "ProvenAbsence", "CancelRequest", "Cancelled"):
        open_req = {k.replace("opening_version", "correction_version")
                    for k in profile["$defs"][schema_name]["required"]}
        corr_req = set(corrections["$defs"][schema_name]["required"])
        require(open_req == corr_req, f"Envelope required keys drift for {schema_name}")


def check_distinct_ids(body):
    ids = [body[key] for key in ID_KEYS if key in body]
    require(len(ids) == len(set(ids)), "Overlapping identities")


def check_clean_text(value, limit, label):
    require(isinstance(value, str), f"{label} must be a string")
    require(1 <= len(value) <= limit, f"{label} length out of bounds")
    require(value == value.strip(), f"{label} has leading/trailing whitespace")
    require(unicodedata.is_normalized("NFC", value), f"{label} is not NFC normalized")
    for ch in value:
        cp = ord(ch)
        cat = unicodedata.category(ch)
        require(cat[0] != "C", f"{label} contains control or format character U+{cp:04X}")
        require(ch not in "<>", f"{label} contains unsafe bracket")
        require(cp not in HIDDEN_FORMAT_CHARS, f"{label} contains hidden formatting character U+{cp:04X}")
        require(not (0x0600 <= cp <= 0x0605 or 0x200B <= cp <= 0x200F
                     or 0x202A <= cp <= 0x202E or 0x2060 <= cp <= 0x206F
                     or 0x1D173 <= cp <= 0x1D17A or 0xE0000 <= cp <= 0xE007F),
                f"{label} contains forbidden directional or formatting character U+{cp:04X}")


def check_party_code(value):
    check_clean_text(value, 64, "party_code")
    for ch in value:
        cp = ord(ch)
        is_ascii = 0x20 <= cp <= 0x7E and ch not in "<>"
        is_arabic = (
            0x0606 <= cp <= 0x061B
            or 0x061D <= cp <= 0x06DC
            or 0x06DE <= cp <= 0x06FF
            or 0x0750 <= cp <= 0x077F
            or 0x08A0 <= cp <= 0x08E1
            or 0x08E3 <= cp <= 0x08FF
        )
        require(is_ascii or is_arabic, f"party_code contains non-ASCII/non-Arabic character U+{cp:04X}")


def check_calendar_date(value, label):
    require(isinstance(value, str) and ISO_DATE_RE.fullmatch(value) is not None, f"Invalid date syntax for {label}")
    return date.fromisoformat(value)


def check_opening_terms(action, terms, shop_date=SHOP_DATE):
    require(action in ACTIONS, f"Unknown action: {action}")
    require(set(terms) == {"form", "party", "side", "direction", "currency"}, "Unexpected terms keys")
    require(terms["currency"] == "ILS", "Currency must be ILS")

    expected_side = "customer" if action == "customer.opening" else "vendor"
    expected_direction = "receivable" if expected_side == "customer" else "payable"
    require(terms["side"] == expected_side, "Side mismatch for action")
    require(terms["direction"] == expected_direction, "Direction mismatch for side")

    form = terms["form"]
    require(set(form) == {"party_code", "opening_date", "due_date", "amount", "original_reference"},
            "Unexpected form keys")
    check_party_code(form["party_code"])

    opening_d = check_calendar_date(form["opening_date"], "opening_date")
    shop_d = check_calendar_date(shop_date, "shop_date")
    require(opening_d <= shop_d, "opening_date cannot be in the future")

    if form["due_date"] is not None:
        check_calendar_date(form["due_date"], "due_date")

    amt = form["amount"]
    require(isinstance(amt, str) and AMOUNT_RE.fullmatch(amt) is not None, "Invalid opening amount syntax")
    amt_dec = Decimal(amt)
    require(Decimal("0.01") <= amt_dec <= MAX_AMOUNT, "Opening amount out of bounds")

    if form["original_reference"] is not None:
        check_clean_text(form["original_reference"], 100, "original_reference")

    party = terms["party"]
    require(isinstance(party, dict) and set(party) == {"id", "code", "label"}, "Invalid party object")
    require(isinstance(party["id"], str) and ULID_RE.fullmatch(party["id"]) is not None, "Invalid party ULID")
    check_party_code(party["code"])
    require(party["code"] == form["party_code"], "party.code must exactly match form.party_code")
    check_clean_text(party["label"], 200, "party.label")


def check_review_pair(start, edit):
    first = start["response"]
    review = edit["response"]
    require(first["revision"] == 1 and review["revision"] == 2, "Revision drift")
    require(first["review_ref"] != review["review_ref"] and first["action_ref"] != review["action_ref"],
            "Reused approval")
    for key in ("operation_ref", "review_ref", "revision"):
        require(edit["request"][key] == first[key], "Stale edit parent")
    for key in ("operation_ref", "actor", "company", "action"):
        require(first[key] == review[key], "Action/identity drift across revise")
    for entry in (start, edit):
        resp = entry["response"]
        terms = resp["terms"]
        require(resp["action"] == entry["request"]["action"], "Action drift")
        require(terms["form"] == entry["request"]["form"], "Form drift")
        require(resp["review_digest"] == digest({"action": resp["action"], "terms": terms}),
                "Review digest drift")
        check_opening_terms(resp["action"], terms)
    require(first["terms"]["party"]["id"] == review["terms"]["party"]["id"]
            and first["terms"]["party"]["code"] == review["terms"]["party"]["code"],
            "Party drift across revise")


def check_confirm_receipt(review, save):
    event = save["request"]
    result = save["response"]
    require(event["payload_digest"] == payload_digest(event), "Payload digest drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(review[key] == event[key], "Confirm parent drift")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(event[key] == result[key], "Receipt drift")
    require(result["action"] == review["action"] and result["action"] in ACTIONS, "Swapped receipt action")
    require(result["company_id"] == review["company"]["id"], "Company drift")
    record = result["record"]
    require(set(record) == {"id", "number"} and record["number"] is None, "Unexpected record shape")
    forbidden_ids = {
        review["company"]["id"],
        review["actor"]["id"],
        review["terms"]["party"]["id"],
    }
    require(record["id"] not in forbidden_ids, "Opening trade item ID reused by entity")


def check_status_pair(pair):
    req, resp = pair["request"], pair["response"]
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        require(req[key] == resp[key], "Status evidence drift")
    if resp["state"] == "known_absent":
        require(req["lookup_id"] == resp["lookup_id"], "Lookup id drift")


def check_cancel_pair(pair, results_by_review):
    req, resp = pair["request"], pair["response"]
    if resp["kind"] == "record_status":
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key], "Cancel status drift")
    else:
        expected = results_by_review.get((req["operation_ref"], req["review_ref"], req["revision"]))
        require(expected == resp, "Cancel race recovery drift")


def has_side_grants(action, facts):
    if not facts.get("accounting_manage", True):
        return False
    if action == "customer.opening":
        return facts.get("customers_manage", True) and facts.get("customers_view", True)
    if action == "vendor.opening":
        return (facts.get("vendors_manage", True)
                and facts.get("vendors_view", True)
                and facts.get("purchasing_cost_view", True))
    return False


def confirm_decision(review, approved, command, facts):
    channel = facts.get("channel", "web")
    if (channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("assistant_use", True)
            or not has_side_grants(review["action"], facts)
            or facts.get("admin_override", False)
            or facts.get("impersonating", False)
            or facts.get("support_view", False)):
        return "DENIED_WITHOUT_DATA"
    if (not facts.get("workflows_enabled", True)
            or not facts.get("records_enabled", True)
            or not facts.get("openings_enabled", True)):
        return "STOPPED"
    if facts.get("committed") or facts.get("in_flight"):
        if command == approved:
            return "ORIGINAL_RECEIPT" if facts.get("committed") else "PENDING"
        if any(command[k] == approved[k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if facts.get("prior_key_conflict", False):
        return "CONFLICT"
    shop_date = facts.get("shop_date", SHOP_DATE)
    if (facts.get("cancelled")
            or facts.get("party_inactive", False)
            or facts.get("walk_in_party", False)
            or facts.get("legacy_gl_overlap", False)
            or facts.get("missing_account", False)
            or facts.get("base_currency", "ILS") != "ILS"
            or review["terms"]["form"]["opening_date"] > shop_date
            or not facts.get("dependency_current", True)
            or facts.get("now", NOW) >= review["expires_at"]
            or not all(command[k] == review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recovery_decision(review, lookup_req, body, validator, facts):
    channel = facts.get("channel", "web")
    if (facts.get("http") in (401, 403)
            or channel not in ("web", "native")
            or not facts.get("authorized", True)
            or not facts.get("membership_active", True)
            or not facts.get("binding_current", True)
            or not facts.get("scope_current", True)
            or not has_side_grants(review["action"], facts)
            or facts.get("admin_override", False)
            or facts.get("impersonating", False)
            or facts.get("support_view", False)):
        return "clear_scope"
    if facts.get("previous_terminal") == "saved":
        return "keep_original"
    if facts.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if facts.get("http", 200) != 200 or not facts.get("current_lookup", True):
        return "lookup_only"
    if not validator.is_valid(body):
        return "lookup_only"
    if body["company_id"] != review["company"]["id"]:
        return "lookup_only"
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        if body[key] != lookup_req[key]:
            return "lookup_only"
    timestamp = body["saved_at"] if body["state"] == "saved" else body["checked_at"]
    try:
        datetime.fromisoformat(timestamp)
    except ValueError:
        return "lookup_only"
    now = facts.get("now", NOW)
    dispatched = facts.get("dispatched_at", DISPATCHED)
    requested = facts.get("requested_at", REQUESTED)
    earliest = dispatched if body["state"] == "saved" else requested
    if not (dispatched <= requested <= now and earliest <= timestamp <= now):
        return "lookup_only"
    if body["state"] == "saved":
        forbidden_ids = {
            review["company"]["id"],
            review["actor"]["id"],
            review["terms"]["party"]["id"],
        }
        status_header = normalize_record_status_header(facts.get("record_status_header", "posted"))
        allowed_headers = ("posted", "reversed") if facts.get("allow_reversed", True) else ("posted",)
        if (body["action"] != review["action"]
                or body["review_digest"] != review["review_digest"]
                or body["record"]["number"] is not None
                or body["record"]["id"] in forbidden_ids
                or status_header not in allowed_headers):
            return "lookup_only"
        return "keep_original"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != review["revision"]
                or body["review_digest"] != review["review_digest"]
                or body["expires_at"] != review["expires_at"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or not all(facts.get(k, True) for k in ("can_commit", "openings_enabled", "review_current"))):
            return "lookup_only"
        if not facts.get("request_retained", True) or now >= body["expires_at"]:
            return "stop"
        return "cancel_then_reprepare"
    if body["state"] in ("cancelled", "rejected"):
        return "stop"
    return "lookup_only"


def expect_rejected(fn, label):
    try:
        fn()
    except ValueError:
        return
    raise ValueError(f"Accepted semantic violation: {label}")


def build_validator(profile, base, schema):
    resolved = json.loads(json.dumps(schema | {
        "$defs": profile["$defs"],
        "components": base["components"],
    }).replace("../../v1/openapi.json#", "#"))
    Draft202012Validator.check_schema(resolved)
    return Draft202012Validator(resolved, format_checker=FormatChecker())


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "openings/v1"
    require(folder.is_dir() and not folder.is_symlink(), "Invalid openings directory")
    actual_files = sorted(p.name for p in folder.iterdir() if p.name != "manifest.sha256")
    require(actual_files == MANIFEST_FILES, f"Unexpected files in openings/v1: {actual_files}")
    for name in MANIFEST_FILES:
        require(not (folder / name).is_symlink(), f"Symlink not allowed: {name}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Openings manifest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode("ascii")
    require(manifest == recomputed, "Openings source mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    corrections = parse((root / "corrections/v1/corrections.json").read_bytes())
    profile = parse((folder / "openings.json").read_bytes())
    api = parse((folder / "openapi.json").read_bytes())
    fixtures = parse((folder / "examples.json").read_bytes())
    check_closed_local(profile)
    check_correspondence(profile, corrections)
    check_openapi(api, profile, base, fixtures)

    operations = profile["x-operations"]
    require(set(fixtures) == set(operations) == VERBS, "Incomplete exchange set")

    checked = rejected = 0
    invalid_party_codes = (
        "", " ", "   ", " 00412", "00412 ", "\u00a000412", "00412\u00a0", "\u2003A", "A\u2003",
        "\ufeffA", "A\ufeff", "A" * 65, "A<B", "A>B", "A\u0000B", "A\n", "A\tB",
        "A\u0085B", "A\u061cB", "A\u200eB", "A\u200fB", "A\u200bB", "A\u2060B",
        "A\u2028B", "A\u2029B", "A\u202eB", "A\u2066B", "A\u00adB",
        "\U0001d159A", "A\U0001d173", "\U0001d17aA", "A\U000e0020", "Ж-01",
        123, True, None,
    )
    invalid_references = (
        "", " ", "   ", " R", "R ", "\u00a0R", "R\u00a0", "\ufeffR", "R\ufeff",
        "R" * 101, "R<1", "R>1", "R\u0000", "R\n", "R\t", "R\u0085",
        "R\u2028", "R\u2029", "R\u200b", "R\u202e", "R\u2069", "R\u00ad",
        "R\U000e0020", 1, True,
    )
    invalid_amounts = (
        "", "0", "0.0", "0.00", "0.1", "00.50", "01.00", "1", "1.5", "1.000",
        "1000000000000.00", "-1.00", "+1.00", "1,000.00", "1e2", "١٠.٠٠",
        "1.00 ", " 1.00", 1, 1.5, None, True,
    )
    invalid_date_syntax = ("2026-13-01", "30-12-2026", "2026/12/30", "", 1, True)
    forbidden_actions = (
        "customer.create", "vendor.create", "customer.edit", "vendor.edit",
        "opening.reverse", "customer.opening.reverse", "stock.increase",
        "stock.transfer", "sale.draft", "purchase.draft",
    )

    for verb, messages in fixtures.items():
        require(len(messages) >= 3, f"Missing exchanges for {verb}")
        for side in ("request", "response"):
            validator = build_validator(profile, base, operations[verb][side])
            for pair in messages:
                body = pair[side]
                validator.validate(body)
                checked += 1
                check_distinct_ids(body)

                invalid = [
                    body | {"model": "suggest"},
                    body | {"grant": True},
                    body | {"batch_id": "01JSZX6QRP3T8X14AA00099999"},
                    body | {"posting_batch_id": 12},
                    body | {"internal_id": 1},
                    body | {"opening_version": 2},
                    body | {"opening_version": "1"},
                    body | {"opening_version": True},
                    body | {"protocol_version": 2},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                    *[body | {disc: 1} for disc in FORBIDDEN_DISCRIMINATORS],
                ]
                if "form" in body:
                    form = body["form"]
                    for bad_action in forbidden_actions:
                        invalid.append(body | {"action": bad_action})
                    for bad_code in invalid_party_codes:
                        invalid.append(body | {"form": form | {"party_code": bad_code}})
                    for bad_amt in invalid_amounts:
                        invalid.append(body | {"form": form | {"amount": bad_amt}})
                    for bad_date in (*invalid_date_syntax, None):
                        invalid.append(body | {"form": form | {"opening_date": bad_date}})
                    for bad_due in invalid_date_syntax:
                        invalid.append(body | {"form": form | {"due_date": bad_due}})
                    for bad_ref in invalid_references:
                        invalid.append(body | {"form": form | {"original_reference": bad_ref}})
                    invalid += [
                        body | {"form": form | {"extra": True}},
                        body | {"form": form | {"currency": "ILS"}},
                        body | {"form": form | {"side": "customer"}},
                        body | {"form": form | {"notes": "note"}},
                    ]
                if "terms" in body:
                    terms = body["terms"]
                    for bad_cur in ("USD", "JOD", "ils", "", None):
                        invalid.append(body | {"terms": terms | {"currency": bad_cur}})
                    wrong_dir = "payable" if terms["side"] == "customer" else "receivable"
                    wrong_side = "vendor" if terms["side"] == "customer" else "customer"
                    invalid += [
                        body | {"terms": terms | {"direction": wrong_dir}},
                        body | {"terms": terms | {"side": wrong_side}},
                        body | {"terms": terms | {"party": terms["party"] | {"id": "bad"}}},
                        body | {"terms": terms | {"party": terms["party"] | {"label": "X<Y"}}},
                        body | {"terms": terms | {"party": terms["party"] | {"extra": 1}}},
                    ]
                if "record" in body:
                    rec = body["record"]
                    invalid += [
                        body | {"record": rec | {"incoming_id": "01JSZX6QRP3T8X14AA00090999"}},
                        body | {"record": rec | {"posting_batch_id": "01JSZX6QRP3T8X14AA00090998"}},
                        body | {"record": rec | {"reversal_posting_batch_id": "01JSZX6QRP3T8X14AA00090997"}},
                        body | {"record": rec | {"number": "OTI-001"}},
                        body | {"record": rec | {"id": "BAD"}},
                    ]
                for bad in invalid:
                    require(not validator.is_valid(bad), f"Open {verb} {side}: {bad!r}")
                    rejected += 1

    # Capabilities ordering & empty edge case.
    cap_validator = build_validator(profile, base, {"$ref": "#/$defs/Capabilities"})
    cap_validator.validate(fixtures["capabilities"][0]["response"] | {"actions": []})
    checked += 1
    require(fixtures["capabilities"][0]["response"]["actions"] == list(ACTIONS), "EN full action order drift")
    require(fixtures["capabilities"][1]["response"]["actions"] == list(ACTIONS), "AR full action order drift")
    require(fixtures["capabilities"][2]["response"]["actions"] == ["customer.opening"], "EN customer-only drift")
    require(fixtures["capabilities"][3]["response"]["actions"] == ["customer.opening"], "AR customer-only drift")
    require(fixtures["capabilities"][4]["response"]["actions"] == ["vendor.opening"], "EN vendor-only drift")
    require(fixtures["capabilities"][5]["response"]["actions"] == ["vendor.opening"], "AR vendor-only drift")

    # Coverage across both actions, EN/AR, date relations, nullability, codes and exact amount boundaries.
    results_by_review = {}
    seen_action_lang = set()
    saw_overdue = saw_same_day = saw_future_due = saw_null_due = False
    saw_ref = saw_null_ref = saw_min_amt = saw_max_amt = saw_leading_zero_code = saw_ar_code = False

    for start, edit, save in zip(fixtures["prepare"], fixtures["revise"], fixtures["confirm"], strict=True):
        check_review_pair(start, edit)
        review = edit["response"]
        lang = "en" if review["company"]["label"] == "Test shop" else "ar"
        seen_action_lang.add((review["action"], lang))
        for entry in (start, edit):
            f = entry["response"]["terms"]["form"]
            if f["due_date"] is None:
                saw_null_due = True
            elif f["due_date"] < f["opening_date"]:
                saw_overdue = True
            elif f["due_date"] == f["opening_date"]:
                saw_same_day = True
            else:
                saw_future_due = True
            if f["original_reference"] is None:
                saw_null_ref = True
            else:
                saw_ref = True
            if f["amount"] == "0.01":
                saw_min_amt = True
            if f["amount"] == "999999999999.99":
                saw_max_amt = True
            if f["party_code"].startswith("00"):
                saw_leading_zero_code = True
            if any(0x0600 <= ord(c) <= 0x06FF for c in f["party_code"]):
                saw_ar_code = True
        check_confirm_receipt(review, save)
        result = save["response"]
        results_by_review[(result["operation_ref"], result["review_ref"], result["revision"])] = result
        require(any(row["response"] == result for row in fixtures["status"]), "Missing lost-response recovery")

    require(seen_action_lang == {(a, lang) for a in ACTIONS for lang in ("en", "ar")},
            "Missing EN/AR coverage across both actions")
    require(saw_overdue and saw_same_day and saw_future_due and saw_null_due, "Missing due_date mode coverage")
    require(saw_ref and saw_null_ref, "Missing original_reference nullability coverage")
    require(saw_min_amt and saw_max_amt, "Missing amount boundary coverage")
    require(saw_leading_zero_code and saw_ar_code, "Missing party code coverage")

    for pair in fixtures["status"]:
        check_status_pair(pair)
    require({"in_progress", "unknown", "rejected", "cancelled", "known_absent", "saved"}
            <= {pair["response"]["state"] for pair in fixtures["status"]}, "Missing status states")

    for pair in fixtures["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({"cancelled", "saved"} <= {pair["response"]["state"] for pair in fixtures["cancel"]},
            "Missing cancel outcomes")

    # Header normalization checks (reversal distinction).
    require(normalize_record_status_header("posted") == "posted", "posted header rejected")
    require(normalize_record_status_header("reversed") == "reversed", "reversed header rejected")
    for h in (None, "", "draft", "POSTED", "REVERSED", "cancelled", "changed", "unverified"):
        require(normalize_record_status_header(h) == "unverified", f"Unsupported header accepted: {h!r}")

    # Policy oracle checks.
    cust_rev, cust_save = fixtures["revise"][0], fixtures["confirm"][0]
    ar_cust_rev, ar_cust_save = fixtures["revise"][1], fixtures["confirm"][1]
    vend_rev, vend_save = fixtures["revise"][2], fixtures["confirm"][2]
    status_validator = build_validator(profile, base, operations["status"]["response"])

    def conflict_cmd(approved, other, key):
        cmd = {k: (approved[k] if k == key else other[k]) for k in approved if k != "payload_digest"}
        cmd["payload_digest"] = payload_digest(cmd)
        return cmd

    policy_checks = 0
    for expected_outcome, rev, save, cmd, facts in (
        ("COMMIT_ONCE", cust_rev, cust_save, cust_save["request"], {"purchasing_cost_view": False}),
        ("COMMIT_ONCE", vend_rev, vend_save, vend_save["request"], {"customers_manage": False, "customers_view": False}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"accounting_manage": False}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"customers_manage": False}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"customers_view": False}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", vend_rev, vend_save, vend_save["request"], {"accounting_manage": False}),
        ("DENIED_WITHOUT_DATA", vend_rev, vend_save, vend_save["request"], {"vendors_manage": False}),
        ("DENIED_WITHOUT_DATA", vend_rev, vend_save, vend_save["request"], {"vendors_view": False}),
        ("DENIED_WITHOUT_DATA", vend_rev, vend_save, vend_save["request"], {"purchasing_cost_view": False}),
        ("DENIED_WITHOUT_DATA", vend_rev, vend_save, vend_save["request"], {"assistant_use": False}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"channel": "messaging"}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"admin_override": True}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"impersonating": True}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"support_view": True}),
        ("DENIED_WITHOUT_DATA", cust_rev, cust_save, cust_save["request"], {"membership_active": False}),
        ("STOPPED", cust_rev, cust_save, cust_save["request"], {"openings_enabled": False}),
        ("STOPPED", cust_rev, cust_save, cust_save["request"], {"records_enabled": False}),
        ("STOPPED", cust_rev, cust_save, cust_save["request"], {"workflows_enabled": False}),
        ("ORIGINAL_RECEIPT", cust_rev, cust_save, cust_save["request"], {"committed": True}),
        ("PENDING", cust_rev, cust_save, cust_save["request"], {"in_flight": True}),
        ("CONFLICT", cust_rev, cust_save, conflict_cmd(cust_save["request"], ar_cust_save["request"], "request_key"), {"committed": True}),
        ("CONFLICT", cust_rev, cust_save, conflict_cmd(cust_save["request"], ar_cust_save["request"], "client_event_id"), {"committed": True}),
        ("CONFLICT", cust_rev, cust_save, conflict_cmd(cust_save["request"], ar_cust_save["request"], "action_ref"), {"in_flight": True}),
        ("CONFLICT", cust_rev, cust_save, cust_save["request"], {"prior_key_conflict": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"cancelled": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"party_inactive": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"walk_in_party": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"legacy_gl_overlap": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"missing_account": True}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"base_currency": "USD"}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"shop_date": "2026-12-27"}),
        ("STALE_REVIEW", cust_rev, cust_save, cust_save["request"], {"now": "2026-12-30T09:05:00Z"}),
    ):
        require(confirm_decision(rev["response"], save["request"], cmd, facts) == expected_outcome,
                f"Confirm policy mismatch for {expected_outcome} ({facts})")
        policy_checks += 1

    ar_saved_status = next(p for p in fixtures["status"]
                           if p["response"]["state"] == "saved"
                           and p["response"]["operation_ref"] == ar_cust_rev["response"]["operation_ref"])
    vend_saved_status = next(p for p in fixtures["status"]
                             if p["response"]["state"] == "saved"
                             and p["response"]["operation_ref"] == vend_rev["response"]["operation_ref"])
    ar_absent_status = next(p for p in fixtures["status"] if p["response"]["state"] == "known_absent")
    ar_unknown_status = next(p for p in fixtures["status"] if p["response"]["state"] == "unknown")
    ar_cancelled_status = next(p for p in fixtures["status"] if p["response"]["state"] == "cancelled")

    for expected_outcome, rev, pair, facts in (
        # Initial confirm expects posted only; subsequent status accepts posted or reversed.
        ("keep_original", ar_cust_rev, ar_saved_status, {"record_status_header": "posted", "allow_reversed": False}),
        ("lookup_only", ar_cust_rev, ar_saved_status, {"record_status_header": "reversed", "allow_reversed": False}),
        ("keep_original", ar_cust_rev, ar_saved_status, {"record_status_header": "reversed", "allow_reversed": True}),
        ("keep_original", ar_cust_rev, ar_saved_status, {"record_status_header": "posted", "assistant_use": False, "openings_enabled": False}),
        ("keep_original", vend_rev, vend_saved_status, {"record_status_header": "reversed", "assistant_use": False, "openings_enabled": False}),
        ("lookup_only", ar_cust_rev, ar_saved_status, {"record_status_header": "draft"}),
        ("lookup_only", ar_cust_rev, ar_saved_status, {"record_status_header": None}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"http": 401}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"http": 403}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"accounting_manage": False}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"customers_manage": False}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"customers_view": False}),
        ("clear_scope", vend_rev, vend_saved_status, {"purchasing_cost_view": False}),
        ("clear_scope", vend_rev, vend_saved_status, {"vendors_view": False}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"channel": "messaging"}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"impersonating": True}),
        ("clear_scope", ar_cust_rev, ar_saved_status, {"support_view": True}),
        ("lookup_only", ar_cust_rev, ar_saved_status, {"http": 503}),
        ("lookup_only", ar_cust_rev, ar_unknown_status, {}),
        ("stop", ar_cust_rev, ar_cancelled_status, {}),
        ("cancel_then_reprepare", ar_cust_rev, ar_absent_status, {}),
        ("stop", ar_cust_rev, ar_absent_status, {"now": "2026-12-30T09:05:00Z"}),
        ("lookup_only", ar_cust_rev, ar_absent_status, {"openings_enabled": False}),
    ):
        require(recovery_decision(rev["response"], pair["request"], pair["response"], status_validator, facts) == expected_outcome,
                f"Recovery policy mismatch for {expected_outcome} ({facts})")
        policy_checks += 1

    # Reused party ID rejected during recovery.
    reused_in_recovery = deepcopy(ar_saved_status["response"])
    reused_in_recovery["record"]["id"] = ar_cust_rev["response"]["terms"]["party"]["id"]
    require(recovery_decision(ar_cust_rev["response"], ar_saved_status["request"], reused_in_recovery, status_validator, {}) == "lookup_only",
            "Reused party ID accepted as opening trade item ID during recovery")
    policy_checks += 1

    # Semantic negative checks.
    semantic_negatives = 0

    def neg(fn, name):
        nonlocal semantic_negatives
        expect_rejected(fn, name)
        semantic_negatives += 1

    cust_terms = fixtures["prepare"][0]["response"]["terms"]
    vend_terms = fixtures["prepare"][2]["response"]["terms"]

    t = deepcopy(cust_terms); t["currency"] = "USD"
    neg(lambda: check_opening_terms("customer.opening", t), "non-ILS currency")

    t = deepcopy(cust_terms); t["form"]["opening_date"] = "2026-02-30"
    neg(lambda: check_opening_terms("customer.opening", t), "invalid calendar opening_date Feb 30")

    t = deepcopy(cust_terms); t["form"]["opening_date"] = "2026-02-29"
    neg(lambda: check_opening_terms("customer.opening", t), "non-leap year opening_date Feb 29")

    t = deepcopy(cust_terms); t["form"]["due_date"] = "2026-02-30"
    neg(lambda: check_opening_terms("customer.opening", t), "invalid calendar due_date Feb 30")

    t = deepcopy(cust_terms); t["form"]["opening_date"] = "2026-12-31"
    neg(lambda: check_opening_terms("customer.opening", t), "future opening_date")

    t = deepcopy(cust_terms); t["party"]["code"] = "412"
    neg(lambda: check_opening_terms("customer.opening", t), "dropped leading zero in party.code")

    t = deepcopy(cust_terms); t["form"]["party_code"] = "e\u0301-1"; t["party"]["code"] = "e\u0301-1"
    neg(lambda: check_opening_terms("customer.opening", t), "non-NFC party_code")

    t = deepcopy(cust_terms); t["form"]["original_reference"] = "cafe\u0301"
    neg(lambda: check_opening_terms("customer.opening", t), "non-NFC original_reference")

    t = deepcopy(cust_terms); t["party"]["label"] = "ش\u064a\u0654"
    neg(lambda: check_opening_terms("customer.opening", t), "non-NFC party.label")

    t = deepcopy(cust_terms); t["side"] = "vendor"; t["direction"] = "payable"
    neg(lambda: check_opening_terms("customer.opening", t), "side/action mismatch")

    t = deepcopy(vend_terms); t["direction"] = "receivable"
    neg(lambda: check_opening_terms("vendor.opening", t), "direction/side mismatch")

    t = deepcopy(cust_terms); t["form"]["amount"] = "0.00"
    neg(lambda: check_opening_terms("customer.opening", t), "zero amount")

    t = deepcopy(cust_terms); t["form"]["amount"] = "0100.00"
    neg(lambda: check_opening_terms("customer.opening", t), "leading zero amount")

    t = deepcopy(cust_terms); t["form"]["amount"] = "100.0"
    neg(lambda: check_opening_terms("customer.opening", t), "1dp amount")

    t = deepcopy(cust_terms); t["form"]["amount"] = "100.000"
    neg(lambda: check_opening_terms("customer.opening", t), "3dp amount")

    for hidden in ("\u180b", "\ufe0f", "\U000e0100"):
        t = deepcopy(cust_terms); t["form"]["original_reference"] = "ref" + hidden
        neg(lambda: check_opening_terms("customer.opening", t), "hidden variation selector")
    t = deepcopy(cust_terms); t["form"]["original_reference"] = "bad<ref>"
    neg(lambda: check_opening_terms("customer.opening", t), "unsafe bracket in reference")

    swap_action = deepcopy(fixtures["revise"][0])
    swap_action["request"]["action"] = "vendor.opening"
    swap_action["response"]["action"] = "vendor.opening"
    swap_action["response"]["terms"]["side"] = "vendor"
    swap_action["response"]["terms"]["direction"] = "payable"
    neg(lambda: check_review_pair(fixtures["prepare"][0], swap_action), "action changed across revise")

    swap_party = deepcopy(fixtures["revise"][0])
    swap_party["response"]["terms"]["party"]["id"] = "01JSZX6QRP3T8X14AA00091199"
    swap_party["response"]["review_digest"] = digest({
        "action": swap_party["response"]["action"],
        "terms": swap_party["response"]["terms"],
    })
    neg(lambda: check_review_pair(fixtures["prepare"][0], swap_party), "party changed across revise")

    for role, bad_id in (
        ("company", ar_cust_rev["response"]["company"]["id"]),
        ("actor", ar_cust_rev["response"]["actor"]["id"]),
        ("party", ar_cust_rev["response"]["terms"]["party"]["id"]),
    ):
        bad_save = deepcopy(ar_cust_save)
        bad_save["response"]["record"]["id"] = bad_id
        neg(lambda bs=bad_save: check_confirm_receipt(ar_cust_rev["response"], bs),
            f"opening trade item ID reused by {role}")

    print(
        f"Assistant openings {EXPECTED_MANIFEST}: {len(operations)} operations, "
        f"{len(api['paths'])} OpenAPI routes, {checked} messages, {rejected} schema negative checks, "
        f"{semantic_negatives} semantic negative checks, {policy_checks} policy checks"
    )


if __name__ == "__main__":
    main()
