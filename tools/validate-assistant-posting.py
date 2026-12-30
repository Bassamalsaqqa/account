"""Offline stdlib-only validator for Assistant posting v1 contract, OpenAPI spec and synthetic fixtures."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal, ROUND_HALF_UP
from hashlib import sha256
import json
from pathlib import Path
import re
import sys

ACTION = "sale.post_credit"
VERBS = ("capabilities", "prepare", "confirm", "status", "cancel")
FORBIDDEN_VERBS = ("open", "revise")
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
EXPECTED_MANIFEST = "7316f2e5d51b496cefad60ff1bd145b6bca7dd77f1c542ceff2f3c4001d65fa8"
MANIFEST_FILES = ["README.md", "examples.json", "openapi.json", "posting.json"]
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
    "opening_version",
    "profile_version",
)
FORBIDDEN_LEAK_KEYS = (
    "cost",
    "unit_cost",
    "valuation",
    "inventory_value",
    "margin",
    "profit",
    "cogs",
    "internal_id",
    "posting_batch_id",
    "journal_entry_id",
    "ledger_account_id",
)
ALLOWED_WARNINGS = (
    [],
    ["no_due_date"],
    ["credit_limit_exceeded"],
    ["credit_limit_check_unavailable"],
    ["credit_limit_exceeded", "no_due_date"],
    ["credit_limit_check_unavailable", "no_due_date"],
)
SHOP_DATE = "2026-12-30"
DISPATCHED_AT = "2026-12-30T09:01:55Z"
REQUESTED_AT = "2026-12-30T09:02:55Z"
NOW = "2026-12-30T09:04:00Z"
UUID4_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\Z")
ULID_RE = re.compile(r"^[0-7][0-9A-HJKMNP-TV-Z]{25}\Z")
DATE_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}\Z")
INSTANT_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\Z")
WALK_IN_IDS = {"01JSZX6QRP3T8X14AA00000099"}
WALK_IN_LABELS = {"walk-in", "walk-in customer", "عميل نقدي عابر", "زبون عابر"}


def require(ok, reason):
    if not ok:
        raise ValueError(reason)


def _reject_number(_value):
    raise ValueError("Numbers must be safe integers")


def _integer(value):
    require(value != "-0" and abs(int(value)) < 2**53, "Noncanonical integer")
    return int(value)


def _unique(pairs):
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
    value = json.loads(
        raw.decode("utf-8"),
        object_pairs_hook=_unique,
        parse_int=_integer,
        parse_float=_reject_number,
        parse_constant=_reject_number,
    )
    require(isinstance(value, (list, dict)), "Bad root")
    return checked(value)


def digest(value):
    canonical = json.dumps(checked(value), ensure_ascii=False, separators=(",", ":"))
    return "sha256:" + sha256(canonical.encode("utf-8")).hexdigest()


def payload_digest(confirm_request):
    return digest({k: v for k, v in confirm_request.items() if k != "payload_digest"})


def json_equal(a, b):
    if type(a) is not type(b):
        return False
    if isinstance(a, dict):
        return a.keys() == b.keys() and all(json_equal(a[k], b[k]) for k in a)
    if isinstance(a, list):
        return len(a) == len(b) and all(json_equal(x, y) for x, y in zip(a, b))
    return a == b


def _check_format(fmt, value):
    if fmt == "uuid":
        return bool(UUID4_RE.match(value))
    if fmt == "date":
        if not DATE_RE.match(value):
            return False
        try:
            date.fromisoformat(value)
            return True
        except ValueError:
            return False
    if fmt == "date-time":
        if not INSTANT_RE.match(value):
            return False
        try:
            datetime.fromisoformat(value[:-1] + "+00:00")
            return True
        except ValueError:
            return False
    raise ValueError(f"Unsupported format: {fmt}")


def _type_ok(expected, value):
    if expected == "object":
        return isinstance(value, dict)
    if expected == "array":
        return isinstance(value, list)
    if expected == "string":
        return isinstance(value, str)
    if expected == "integer":
        return type(value) is int
    if expected == "boolean":
        return type(value) is bool
    if expected == "null":
        return value is None
    raise ValueError(f"Unsupported schema type: {expected}")


def resolve_ref(ref, docs, current_name):
    doc_part, ptr = ref.split("#", 1) if "#" in ref else (ref, "")
    target_name = current_name if not doc_part else doc_part
    if doc_part:
        if doc_part == "../../v1/openapi.json":
            target_name = "base"
        elif doc_part == "../../records/v1/records.json":
            target_name = "records"
        else:
            raise ValueError(f"Unexpected external ref: {ref}")
    node = docs[target_name]
    for token in ptr.lstrip("/").split("/"):
        if token:
            node = node[token.replace("~1", "/").replace("~0", "~")]
    return node, target_name


def is_valid(schema, value, docs, doc_name):
    if "$ref" in schema:
        target, target_name = resolve_ref(schema["$ref"], docs, doc_name)
        if not is_valid(target, value, docs, target_name):
            return False
    if "const" in schema and not json_equal(value, schema["const"]):
        return False
    if "enum" in schema and not any(json_equal(value, item) for item in schema["enum"]):
        return False
    if "type" in schema:
        t = schema["type"]
        if isinstance(t, list):
            if not any(_type_ok(opt, value) for opt in t):
                return False
        elif not _type_ok(t, value):
            return False
    if isinstance(value, str):
        if "minLength" in schema and len(value) < schema["minLength"]:
            return False
        if "maxLength" in schema and len(value) > schema["maxLength"]:
            return False
        if "pattern" in schema and re.search(schema["pattern"], value) is None:
            return False
        if "format" in schema and not _check_format(schema["format"], value):
            return False
    if type(value) is int:
        if "minimum" in schema and value < schema["minimum"]:
            return False
        if "maximum" in schema and value > schema["maximum"]:
            return False
    if isinstance(value, list):
        if "minItems" in schema and len(value) < schema["minItems"]:
            return False
        if "maxItems" in schema and len(value) > schema["maxItems"]:
            return False
        if schema.get("uniqueItems"):
            for i in range(len(value)):
                for j in range(i + 1, len(value)):
                    if json_equal(value[i], value[j]):
                        return False
        if "items" in schema:
            for item in value:
                if not is_valid(schema["items"], item, docs, doc_name):
                    return False
    if isinstance(value, dict):
        for req_key in schema.get("required", ()):
            if req_key not in value:
                return False
        props = schema.get("properties", {})
        for key, prop_schema in props.items():
            if key in value and not is_valid(prop_schema, value[key], docs, doc_name):
                return False
        if schema.get("additionalProperties") is False:
            if not set(value).issubset(props):
                return False
    if "oneOf" in schema:
        matches = sum(1 for sub in schema["oneOf"] if is_valid(sub, value, docs, doc_name))
        if matches != 1:
            return False
    if "anyOf" in schema:
        if not any(is_valid(sub, value, docs, doc_name) for sub in schema["anyOf"]):
            return False
    if "allOf" in schema:
        if not all(is_valid(sub, value, docs, doc_name) for sub in schema["allOf"]):
            return False
    if "if" in schema:
        if is_valid(schema["if"], value, docs, doc_name):
            if "then" in schema and not is_valid(schema["then"], value, docs, doc_name):
                return False
    return True


def rewrite_refs_for_openapi(node):
    if isinstance(node, list):
        return [rewrite_refs_for_openapi(v) for v in node]
    if isinstance(node, dict):
        out = {}
        for k, v in node.items():
            if k == "$ref" and isinstance(v, str):
                out[k] = "#/components/schemas/" + v.split("/")[-1]
            else:
                out[k] = rewrite_refs_for_openapi(v)
        return out
    return node


def check_closed_schema(node, docs, doc_name):
    if isinstance(node, list):
        for item in node:
            check_closed_schema(item, docs, doc_name)
    elif isinstance(node, dict):
        require(not node.keys() & {"$id", "$dynamicRef", "else", "dependentSchemas"},
                "Unexpected schema resource")
        for forbidden in FORBIDDEN_DISCRIMINATORS:
            require(forbidden not in node, f"Foreign discriminator in schema: {forbidden}")
        if "$ref" in node:
            resolve_ref(node["$ref"], docs, doc_name)
        if node.get("type") == "object":
            require(node.get("additionalProperties") is False, "Open object schema")
        for key, value in node.items():
            if key == "$schema":
                require(value == "https://json-schema.org/draft/2020-12/schema", "Unexpected dialect")
            else:
                check_closed_schema(value, docs, doc_name)


def check_no_leaks(node):
    if isinstance(node, list):
        for item in node:
            check_no_leaks(item)
    elif isinstance(node, dict):
        for key in FORBIDDEN_LEAK_KEYS:
            require(key not in node, f"Sensitive or internal field exposed: {key}")
        for value in node.values():
            check_no_leaks(value)


def check_distinct_ids(body):
    ids = [body[k] for k in ID_KEYS if k in body]
    form = body.get("form")
    if isinstance(form, dict) and isinstance(form.get("source"), str):
        ids.append(form["source"])
    terms = body.get("terms")
    if isinstance(terms, dict) and isinstance(terms.get("source"), dict):
        ids.append(terms["source"]["operation_ref"])
    require(len(ids) == len(set(ids)), "Overlapping UUIDv4 identities")


def check_sale_terms_math(terms):
    lines = terms["lines"]
    require(len(lines) == len(terms["form"]["lines"]), "Line count drift")
    subtotal = tax_total = total = Decimal(0)

    def rounded(value):
        return value.quantize(Decimal("0.01"), rounding=ROUND_HALF_UP)

    for form_line, line in zip(terms["form"]["lines"], lines):
        require(Decimal(line["quantity"]) == Decimal(form_line["quantity"]), "Quantity drift")
        require((form_line["unit_price"] is None) == (line["basis"] == "catalogue"), "Price basis drift")
        if form_line["unit_price"] is not None:
            require(line["unit_price"] == form_line["unit_price"], "Manual price drift")
        base = rounded(Decimal(line["quantity"]) * Decimal(line["unit_price"]))
        detail = line["tax"]
        require(form_line["tax_code"] == (detail["code"] if detail else None), "Tax code drift")
        rate = Decimal(detail["rate"]) / 100 if detail else Decimal(0)
        inclusive = bool(detail and detail["calculation"] == "inclusive")
        tax = base - rounded(base / (1 + rate)) if inclusive else rounded(base * rate)
        gross = base if inclusive else base + tax
        require(tax == Decimal(line["tax_amount"]) and gross == Decimal(line["total"]), "Line amount drift")
        subtotal += base
        tax_total += tax
        total += gross

    for key, expected in (("subtotal", subtotal), ("tax_amount", tax_total), ("total", total)):
        require(Decimal(terms[key]) == expected, f"Invoice {key} drift")


def check_posting_terms(terms, company_id, actor_id, shop_date=SHOP_DATE):
    source = terms["source"]
    invoice = terms["invoice"]
    require(source["number"] is None, "Source draft must be unnumbered")
    require(terms["settlement"] == "deferred", "Settlement must be deferred")
    require(terms["paid"] == "0.00", "Paid amount must be 0.00")
    require(invoice["currency"] == "ILS", "Currency must be ILS")
    require(invoice["issue_date"] == shop_date, "Source draft must match shop business date")
    due = invoice["form"]["due_date"]
    if due is not None:
        require(date.fromisoformat(due) >= date.fromisoformat(invoice["issue_date"]), "Due date precedes issue date")
    require(invoice["customer"]["id"] not in WALK_IN_IDS, "Walk-in customer rejected")
    require(invoice["customer"]["label"].strip().lower() not in WALK_IN_LABELS, "Walk-in customer rejected")

    check_sale_terms_math(terms["invoice"])
    amount_due = Decimal(terms["amount_due"])
    require(amount_due > 0, "Amount due must be strictly positive")
    require(terms["amount_due"] == invoice["total"], "Amount due must equal invoice total")

    warnings = terms["warnings"]
    require(warnings in ALLOWED_WARNINGS, "Invalid warnings ordering or combination")
    credit_count = sum(1 for w in warnings if w in ("credit_limit_exceeded", "credit_limit_check_unavailable"))
    require(credit_count <= 1, "At most one credit warning allowed")
    require(("no_due_date" in warnings) == (due is None), "no_due_date must match null due_date")
    if "no_due_date" in warnings:
        require(warnings[-1] == "no_due_date", "no_due_date must be last")

    other_ids = {company_id, actor_id, invoice["customer"]["id"], invoice["warehouse"]["id"]}
    for line in invoice["lines"]:
        other_ids.add(line["product"]["id"])
        other_ids.add(line["unit"]["id"])
    require(source["id"] not in other_ids, "Invoice ULID must be distinct from actor/company/party/line IDs")


def check_review_pair(pair, shop_date=SHOP_DATE):
    req, resp = pair["request"], pair["response"]
    require(resp["action"] == req["action"] == ACTION, "Action drift")
    require(resp["revision"] == 1, "Posting review revision must be 1")
    require(resp["terms"]["source"]["operation_ref"] == req["form"]["source"], "Source operation_ref drift")
    require(resp["review_digest"] == digest({"action": resp["action"], "terms": resp["terms"]}), "Review digest drift")
    check_posting_terms(resp["terms"], resp["company"]["id"], resp["actor"]["id"], shop_date)


def check_confirm_pair(review, pair):
    event, result = pair["request"], pair["response"]
    require(payload_digest(event) == event["payload_digest"], "Payload digest drift")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(event[key] == review[key], f"Confirm parent drift: {key}")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(result[key] == event[key], f"Receipt binding drift: {key}")
    require(result["action"] == ACTION, "Receipt action drift")
    require(result["company_id"] == review["company"]["id"], "Receipt company drift")
    rec = result["record"]
    require(rec["id"] == review["terms"]["source"]["id"], "Posted invoice ULID changed")
    require(isinstance(rec["number"], str) and rec["number"] == rec["number"].strip() and len(rec["number"]) > 0,
            "Posted invoice number must be clean nonblank")


def check_status_pair(pair):
    req, resp = pair["request"], pair["response"]
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        require(req[key] == resp[key], f"Status echo drift: {key}")
    if resp["state"] == "known_absent":
        require(req["lookup_id"] == resp["lookup_id"], "Lookup id drift")


def check_cancel_pair(pair, results_by_review):
    req, resp = pair["request"], pair["response"]
    if resp["kind"] == "record_status":
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key], f"Cancel status drift: {key}")
    else:
        expected = results_by_review.get((req["operation_ref"], req["review_ref"], req["revision"]))
        require(expected == resp, "Cancel race recovery drift")


def check_openapi(api, posting, records, base):
    docs = {"api": api, "base": base, "records": records, "posting": posting}
    check_closed_schema(api, docs, "api")
    require(api["jsonSchemaDialect"] == "https://json-schema.org/draft/2020-12/schema", "OpenAPI dialect drift")
    components = api["components"]
    for name, spec in posting["$defs"].items():
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(spec),
                f"OpenAPI schema drift for {name}")
    for name in ("InputLine", "Sale", "ReviewLine", "SaleTerms"):
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(records["$defs"][name]),
                f"OpenAPI records/v1 schema drift for {name}")
    require(components["headers"]["NoStore"] ==
            {"required": True, "schema": {"type": "string", "const": "no-store"}}, "NoStore drift")
    require(components["headers"]["RecordStatus"]["schema"] ==
            {"type": "string", "enum": ["posted"]}, "RecordStatus drift")
    require(components["parameters"]["Company"] == base["components"]["parameters"]["Company"], "Company param drift")
    schemes = components["securitySchemes"]
    require(schemes["MobileBearer"]["scheme"] == "bearer"
            and schemes["WebSession"]["in"] == "cookie"
            and schemes["Csrf"]["name"] == "X-CSRF-TOKEN", "Auth scheme drift")

    paths = api["paths"]
    require(len(paths) == 10, "OpenAPI route count must be exactly 10 (5 web + 5 native)")
    for bad_verb in FORBIDDEN_VERBS:
        require(not any(p.endswith("/" + bad_verb) for p in paths), f"Forbidden verb exposed: {bad_verb}")
    expected_statuses = {"200", "400", "401", "403", "404", "405", "406", "409", "413", "415", "422", "429", "500", "503"}
    for prefix, security in (
        ("/api/assistant/v1/posting/", {"WebSession": [], "Csrf": []}),
        ("/api/mobile/assistant/v1/companies/{companyId}/posting/", {"MobileBearer": []}),
    ):
        for verb in VERBS:
            route_path = prefix + verb
            require(route_path in paths, f"Missing route: {route_path}")
            require(list(paths[route_path]) == ["post"], f"Non-POST method on {route_path}")
            route = paths[route_path]["post"]
            require(route["security"] == [security], f"Mixed security on {route_path}")
            require(route.get("parameters", []) == (
                [{"$ref": "#/components/parameters/Company"}] if "MobileBearer" in security else []
            ), f"Company param mismatch on {route_path}")
            require(set(route["responses"]) == expected_statuses, f"HTTP statuses drift on {route_path}")
            for code, resp_ref in route["responses"].items():
                resp = components["responses"][resp_ref["$ref"].split("/")[-1]]
                require(resp["headers"]["Cache-Control"] == {"$ref": "#/components/headers/NoStore"},
                        f"Missing NoStore on {route_path} {code}")
                if code == "200":
                    if verb == "prepare":
                        require("X-Assistant-Shop-Date" in resp["headers"], "Missing ShopDate on prepare")
                    if verb in ("confirm", "status", "cancel"):
                        require(resp["headers"].get("X-Assistant-Record-Status") ==
                                {"$ref": "#/components/headers/RecordStatus"}, f"Missing RecordStatus on {verb}")
                else:
                    schema = resp["content"]["application/json"]["schema"]
                    err_schema = components["schemas"][schema["$ref"].split("/")[-1]]
                    codes = err_schema["properties"]["code"]
                    for err_code in codes["enum"] if "enum" in codes else [codes["const"]]:
                        env = {"protocol_version": 1, "kind": "exception", "code": err_code}
                        require(is_valid(schema, env, docs, "api")
                                and not is_valid(schema, env | {"details": "private"}, docs, "api"),
                                f"Unsafe error envelope on {route_path} {code}")
                    if verb in ("status", "cancel") and code == "503":
                        require(not is_valid(schema, {"protocol_version": 1, "kind": "exception", "code": "STOPPED"}, docs, "api"),
                                f"STOPPED allowed on recovery {verb}")
                    if verb in ("capabilities", "status") and code == "409":
                        require(err_schema["properties"]["code"] == {"type": "string", "const": "CONFLICT"},
                                f"Unexpected 409 code on {verb}")


def normalize_record_status_header(value):
    return "posted" if value == "posted" else "unverified"


def admit(channel, verb, facts):
    if channel not in ("web", "native") or verb not in VERBS:
        return "DENIED_WITHOUT_DATA"
    if not facts["authenticated"]:
        return "UNAUTHENTICATED"
    if not all(facts[k] for k in (
        "company_active", "member", "scope_matches", "binding_current",
        "role_current", "not_impersonated", "not_support_view", "not_admin_override",
        "required_grants", "original_author",
    )):
        return "DENIED_WITHOUT_DATA"
    if verb in ("status", "cancel"):
        return "ALLOW"
    if not all(facts[k] for k in ("workflows_on", "records_on", "drafts_on", "posting_on", "service_active")):
        return "STOPPED"
    if not facts["ai_assistant_use"]:
        return "DENIED_WITHOUT_DATA"
    if channel == "native" and not facts["device_capable"]:
        return "DENIED_WITHOUT_DATA"
    return "ALLOW"


def confirm_decision(review, event, case):
    if not all(case.get(k, True) for k in ("authorized", "binding_current", "original_author", "same_company")):
        return "DENIED_WITHOUT_DATA"
    if not case.get("enabled", True):
        return "STOPPED"
    if case.get("committed") or case.get("in_flight"):
        if event == case["approved"]:
            return "ORIGINAL_RECEIPT" if case.get("committed") else "PENDING"
        if any(event[k] == case["approved"][k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if (case.get("cancelled")
            or case.get("superseded")
            or case.get("changed_source")
            or case.get("walk_in")
            or case.get("legacy_unproven")
            or case.get("blocked")
            or case.get("paid_nonzero")
            or case.get("non_deferred")
            or case.get("zero_total")
            or not case.get("proof_consistent", True)
            or case.get("now", NOW) >= review["expires_at"]
            or any(event[k] != review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recover(review, lookup_req, case, status_schema, docs):
    if case.get("http") in (401, 403) or not all(case.get(k, True) for k in ("authorized", "scope_current")):
        return "clear_scope"
    if case.get("previous_terminal") == "saved":
        return "keep_original"
    if case.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if case.get("http", 200) != 200 or not case.get("proof_consistent", True):
        return "lookup_only"
    body = case["body"]
    if not is_valid(status_schema, body, docs, "api"):
        return "lookup_only"
    if body["company_id"] != review["company"]["id"]:
        return "lookup_only"
    if any(body[k] != lookup_req[k] for k in ("operation_ref", "request_key", "client_event_id", "payload_digest")):
        return "lookup_only"
    now = case.get("now", NOW)
    ts = body["saved_at"] if body["state"] == "saved" else body["checked_at"]
    earliest = case.get("dispatched_at", DISPATCHED_AT) if body["state"] == "saved" else case.get("requested_at", REQUESTED_AT)
    if not earliest <= ts <= now:
        return "lookup_only"
    if body["state"] == "saved":
        if (body["record"]["id"] != review["terms"]["source"]["id"]
                or body["review_digest"] != review["review_digest"]
                or not case.get("command_proof", True)
                or not case.get("accounting_proof", True)
                or not case.get("movement_proof", True)):
            return "lookup_only"
        return "saved"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != 1
                or body["review_digest"] != review["review_digest"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or body["expires_at"] != review["expires_at"]):
            return "lookup_only"
        return "cancel_before_retry"
    return "lookup_only"


def expect_rejected(fn, label):
    try:
        fn()
    except ValueError:
        return
    raise ValueError(f"Accepted invalid case: {label}")


def run_policy_and_recovery_checks(examples, api, docs):
    base_facts = {
        "authenticated": True,
        "company_active": True,
        "member": True,
        "scope_matches": True,
        "binding_current": True,
        "role_current": True,
        "not_impersonated": True,
        "not_support_view": True,
        "not_admin_override": True,
        "required_grants": True,
        "original_author": True,
        "workflows_on": True,
        "records_on": True,
        "drafts_on": True,
        "posting_on": True,
        "service_active": True,
        "ai_assistant_use": True,
        "device_capable": True,
    }
    admission_cases = [
        ("web", "capabilities", {}, "ALLOW"),
        ("native", "prepare", {}, "ALLOW"),
        ("native", "confirm", {}, "ALLOW"),
        ("messaging", "prepare", {}, "DENIED_WITHOUT_DATA"),
        ("web", "revise", {}, "DENIED_WITHOUT_DATA"),
        ("web", "open", {}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"authenticated": False}, "UNAUTHENTICATED"),
        ("web", "prepare", {"posting_on": False}, "STOPPED"),
        ("web", "prepare", {"drafts_on": False}, "STOPPED"),
        ("web", "prepare", {"records_on": False}, "STOPPED"),
        ("web", "prepare", {"workflows_on": False}, "STOPPED"),
        ("web", "prepare", {"service_active": False}, "STOPPED"),
        ("web", "status", {"posting_on": False, "service_active": False, "ai_assistant_use": False}, "ALLOW"),
        ("native", "cancel", {"posting_on": False, "service_active": False, "ai_assistant_use": False}, "ALLOW"),
        ("web", "prepare", {"original_author": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"required_grants": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"not_support_view": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"not_impersonated": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"not_admin_override": False}, "DENIED_WITHOUT_DATA"),
        ("native", "prepare", {"device_capable": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"scope_matches": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"company_active": False}, "DENIED_WITHOUT_DATA"),
    ]
    for channel, verb, delta, expected in admission_cases:
        require(admit(channel, verb, base_facts | delta) == expected, f"Admission {channel}/{verb}/{delta}")

    review = examples["prepare"][0]["response"]
    approved = examples["confirm"][0]["request"]
    saved = examples["confirm"][0]["response"]

    confirm_cases = [
        ("commit_once", approved, {"approved": approved}, "COMMIT_ONCE"),
        ("replay_committed", approved, {"approved": approved, "committed": True}, "ORIGINAL_RECEIPT"),
        ("replay_in_flight", approved, {"approved": approved, "in_flight": True}, "PENDING"),
        ("conflict_request_key", approved | {"client_event_id": examples["confirm"][1]["request"]["client_event_id"]}, {"approved": approved, "committed": True}, "CONFLICT"),
        ("conflict_action_ref", approved | {"request_key": examples["confirm"][1]["request"]["request_key"], "client_event_id": examples["confirm"][1]["request"]["client_event_id"]}, {"approved": approved, "committed": True}, "CONFLICT"),
        ("expired", approved, {"approved": approved, "now": review["expires_at"]}, "STALE_REVIEW"),
        ("stale_review_digest", approved | {"review_digest": examples["confirm"][1]["request"]["review_digest"]}, {"approved": approved}, "STALE_REVIEW"),
        ("stale_action_ref", approved | {"action_ref": examples["confirm"][1]["request"]["action_ref"]}, {"approved": approved}, "STALE_REVIEW"),
        ("cancelled", approved, {"approved": approved, "cancelled": True}, "STALE_REVIEW"),
        ("superseded", approved, {"approved": approved, "superseded": True}, "STALE_REVIEW"),
        ("changed_source", approved, {"approved": approved, "changed_source": True}, "STALE_REVIEW"),
        ("walk_in", approved, {"approved": approved, "walk_in": True}, "STALE_REVIEW"),
        ("legacy_unproven", approved, {"approved": approved, "legacy_unproven": True}, "STALE_REVIEW"),
        ("blocked_stock_or_tax", approved, {"approved": approved, "blocked": True}, "STALE_REVIEW"),
        ("paid_nonzero", approved, {"approved": approved, "paid_nonzero": True}, "STALE_REVIEW"),
        ("non_deferred", approved, {"approved": approved, "non_deferred": True}, "STALE_REVIEW"),
        ("zero_total", approved, {"approved": approved, "zero_total": True}, "STALE_REVIEW"),
        ("wrong_party_actor", approved, {"approved": approved, "original_author": False}, "DENIED_WITHOUT_DATA"),
        ("wrong_company", approved, {"approved": approved, "same_company": False}, "DENIED_WITHOUT_DATA"),
        ("disabled", approved, {"approved": approved, "enabled": False}, "STOPPED"),
    ]
    for label, event, case, expected in confirm_cases:
        require(confirm_decision(review, event, case) == expected, f"Confirm oracle {label}")

    status_schema = api["components"]["responses"]["Status"]["content"]["application/json"]["schema"]
    saved_lookup = examples["status"][0]["request"]
    absent_pair = next(p for p in examples["status"] if p["response"]["state"] == "known_absent")
    unknown_pair = next(p for p in examples["status"] if p["response"]["state"] == "unknown")
    in_prog_pair = next(p for p in examples["status"] if p["response"]["state"] == "in_progress")
    rejected_pair = next(p for p in examples["status"] if p["response"]["state"] == "rejected")
    cancelled_pair = next(p for p in examples["status"] if p["response"]["state"] == "cancelled")

    recovery_cases = [
        ("saved_verified", saved_lookup, {"body": saved}, "saved"),
        ("saved_missing_movement_proof", saved_lookup, {"body": saved, "movement_proof": False}, "lookup_only"),
        ("saved_missing_accounting_proof", saved_lookup, {"body": saved, "accounting_proof": False}, "lookup_only"),
        ("saved_missing_command_proof", saved_lookup, {"body": saved, "command_proof": False}, "lookup_only"),
        ("saved_conflicting_proof", saved_lookup, {"body": saved, "proof_consistent": False}, "lookup_only"),
        ("saved_wrong_company", saved_lookup, {"body": saved | {"company_id": "01JSZX6QRP3T8X14AA00000098"}}, "lookup_only"),
        ("saved_future_timestamp", saved_lookup, {"body": saved | {"saved_at": "2026-12-30T09:05:00Z"}}, "lookup_only"),
        ("saved_before_dispatch", saved_lookup, {"body": saved | {"saved_at": "2026-12-30T09:01:00Z"}}, "lookup_only"),
        ("previous_saved_wins", saved_lookup, {"body": unknown_pair["response"], "previous_terminal": "saved"}, "keep_original"),
        ("previous_cancelled_stops", saved_lookup, {"body": unknown_pair["response"], "previous_terminal": "cancelled"}, "stop"),
        ("previous_rejected_stops", saved_lookup, {"body": unknown_pair["response"], "previous_terminal": "rejected"}, "stop"),
        ("auth_loss_401", saved_lookup, {"body": saved, "http": 401}, "clear_scope"),
        ("auth_loss_403", saved_lookup, {"body": saved, "http": 403}, "clear_scope"),
        ("scope_changed", saved_lookup, {"body": saved, "scope_current": False}, "clear_scope"),
        ("unknown_stays_lookup", unknown_pair["request"], {"body": unknown_pair["response"]}, "lookup_only"),
        ("in_progress_stays_lookup", in_prog_pair["request"], {"body": in_prog_pair["response"]}, "lookup_only"),
        ("rejected_stays_lookup", rejected_pair["request"], {"body": rejected_pair["response"]}, "lookup_only"),
        ("cancelled_stays_lookup", cancelled_pair["request"], {"body": cancelled_pair["response"]}, "lookup_only"),
        ("known_absent_cancel_first", absent_pair["request"], {"body": absent_pair["response"]}, "cancel_before_retry"),
        ("known_absent_wrong_lookup", absent_pair["request"], {"body": absent_pair["response"] | {"lookup_id": saved_lookup["lookup_id"]}}, "lookup_only"),
        ("known_absent_stale_digest", absent_pair["request"], {"body": absent_pair["response"] | {"review_digest": examples["confirm"][1]["request"]["review_digest"]}}, "lookup_only"),
    ]
    for label, req, case, expected in recovery_cases:
        require(recover(review, req, case, status_schema, docs) == expected, f"Recovery oracle {label}")

    require(normalize_record_status_header("posted") == "posted", "posted header")
    for bad_hdr in (None, "", "draft", "reversed", "changed", "POSTED"):
        require(normalize_record_status_header(bad_hdr) == "unverified", f"unverified header {bad_hdr}")

    # Five-verb lifecycle (no open, no revise)
    edges = {
        "idle": {"prepare": "reviewing"},
        "reviewing": {"confirm": "saved", "cancel": "cancelled", "expire": "expired"},
        "saved": {"status": "saved"},
        "cancelled": {"status": "cancelled"},
        "expired": {"cancel": "cancelled"},
    }
    for blocked in ("open", "revise"):
        require(all(blocked not in evs for evs in edges.values()), f"Forbidden transition {blocked}")
    for steps, end_state in (
        (("prepare", "confirm", "status"), "saved"),
        (("prepare", "cancel", "status"), "cancelled"),
        (("prepare", "expire", "cancel"), "cancelled"),
    ):
        state = "idle"
        for step in steps:
            state = edges[state][step]
        require(state == end_state, f"Lifecycle {steps}")

    return len(admission_cases) + len(confirm_cases) + len(recovery_cases)


def main():
    root = Path(__file__).resolve().parents[1] / "contracts/assistant"
    folder = root / "posting/v1"
    actual_files = sorted(p.name for p in folder.iterdir() if p.is_file())
    require(actual_files == sorted([*MANIFEST_FILES, "manifest.sha256"]), f"Unexpected files: {actual_files}")
    manifest = (folder / "manifest.sha256").read_bytes()
    require(sha256(manifest).hexdigest() == EXPECTED_MANIFEST, "Posting manifest digest mismatch")
    recomputed = "".join(
        f"{sha256((folder / name).read_bytes()).hexdigest()}  {name}\n" for name in MANIFEST_FILES
    ).encode("ascii")
    require(manifest == recomputed, "Posting source hash mismatch")

    base = parse((root / "v1/openapi.json").read_bytes())
    records = parse((root / "records/v1/records.json").read_bytes())
    posting = parse((folder / "posting.json").read_bytes())
    api = parse((folder / "openapi.json").read_bytes())
    examples = parse((folder / "examples.json").read_bytes())

    docs = {"base": base, "records": records, "posting": posting, "api": api}
    check_closed_schema(posting, docs, "posting")
    check_openapi(api, posting, records, base)

    operations = posting["x-operations"]
    require(set(operations.keys()) == set(VERBS), "Posting verbs must be exactly 5")
    require(set(examples.keys()) == set(VERBS), "Incomplete examples set")
    require(posting["$defs"]["PostingTerms"]["properties"]["invoice"] ==
            {"$ref": "../../records/v1/records.json#/$defs/SaleTerms"},
            "Must reuse original records/v1 SaleTerms schema verbatim")

    checked_msgs = rejected_msgs = 0
    for verb in VERBS:
        pairs = examples[verb]
        require(len(pairs) >= 3, f"Missing fixtures for {verb}")
        for side in ("request", "response"):
            schema = operations[verb][side]
            api_schema = (
                api["components"]["requestBodies"][verb.capitalize()]["content"]["application/json"]["schema"]
                if side == "request"
                else api["components"]["responses"][verb.capitalize()]["content"]["application/json"]["schema"]
            )
            for pair in pairs:
                body = pair[side]
                require(is_valid(schema, body, docs, "posting"), f"posting.json rejected {verb}.{side}")
                require(is_valid(api_schema, body, docs, "api"), f"openapi.json rejected {verb}.{side}")
                check_no_leaks(body)
                check_distinct_ids(body)
                checked_msgs += 1

                negatives = [
                    body | {"extra": True},
                    body | {"protocol_version": 2},
                    body | {"posting_version": 2},
                    body | {"posting_version": "1"},
                    body | {"posting_version": True},
                    body | {"record_version": 1},
                    body | {"draft_version": 1},
                    body | {"opening_version": 1},
                    body | {"quote_version": 1},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                for bad in negatives:
                    require(not is_valid(schema, bad, docs, "posting"), f"Accepted bad {verb}.{side}: {bad}")
                    rejected_msgs += 1

    # Cross-message and domain checks
    seen_warnings = []
    seen_locales = set()
    seen_tax_modes = set()
    seen_bases = set()
    results_by_review = {}
    for prep_pair, conf_pair in zip(examples["prepare"], examples["confirm"]):
        check_review_pair(prep_pair)
        check_confirm_pair(prep_pair["response"], conf_pair)
        terms = prep_pair["response"]["terms"]
        seen_warnings.append(terms["warnings"])
        seen_locales.add(terms["invoice"]["form"]["document_locale"])
        for line in terms["invoice"]["lines"]:
            seen_bases.add(line["basis"])
            seen_tax_modes.add(line["tax"]["calculation"] if line["tax"] else "none")
        res = conf_pair["response"]
        results_by_review[(res["operation_ref"], res["review_ref"], res["revision"])] = res

    require(len(seen_warnings) == 6 and all(w in seen_warnings for w in ALLOWED_WARNINGS),
            "Fixtures must cover all 6 valid warning arrays")
    require(seen_locales == {"en", "ar"}, "Fixtures must cover EN and AR")
    require(seen_tax_modes == {"exclusive", "inclusive", "none"}, "Fixtures must cover all tax modes")
    require(seen_bases == {"catalogue", "manual"}, "Fixtures must cover catalogue and manual price bases")

    saved_states = set()
    for pair in examples["status"]:
        check_status_pair(pair)
        saved_states.add(pair["response"]["state"])
    require(saved_states == {"saved", "in_progress", "unknown", "rejected", "cancelled", "known_absent"},
            "Status fixtures must cover all 6 states")
    for res in results_by_review.values():
        require(any(p["response"] == res for p in examples["status"]), "Every confirm receipt needs status recovery")
    for pair in examples["cancel"]:
        check_cancel_pair(pair, results_by_review)
    require({p["response"]["state"] for p in examples["cancel"]} == {"cancelled", "saved"},
            "Cancel fixtures must cover cancelled and race-recovery saved")

    # Domain & schema negative mutations on prepare response
    sample_review = examples["prepare"][0]["response"]
    review_schema = operations["prepare"]["response"]
    for label, mutated in (
        ("paid_nonzero", sample_review | {"terms": sample_review["terms"] | {"paid": "1.00"}}),
        ("settlement_cash", sample_review | {"terms": sample_review["terms"] | {"settlement": "cash"}}),
        ("settlement_partial", sample_review | {"terms": sample_review["terms"] | {"settlement": "partial"}}),
        ("amount_due_zero", sample_review | {"terms": sample_review["terms"] | {"amount_due": "0.00"}}),
        ("amount_due_negative", sample_review | {"terms": sample_review["terms"] | {"amount_due": "-1.00"}}),
        ("amount_due_1dp", sample_review | {"terms": sample_review["terms"] | {"amount_due": "69.6"}}),
        ("amount_due_leading_zero", sample_review | {"terms": sample_review["terms"] | {"amount_due": "069.60"}}),
        ("source_numbered", sample_review | {"terms": sample_review["terms"] | {"source": sample_review["terms"]["source"] | {"number": "INV-1"}}}),
        ("warn_wrong_order", sample_review | {"terms": sample_review["terms"] | {"warnings": ["no_due_date", "credit_limit_exceeded"]}}),
        ("warn_both_credit", sample_review | {"terms": sample_review["terms"] | {"warnings": ["credit_limit_exceeded", "credit_limit_check_unavailable"]}}),
        ("warn_dup_credit", sample_review | {"terms": sample_review["terms"] | {"warnings": ["credit_limit_exceeded", "credit_limit_exceeded"]}}),
        ("warn_dup_due", sample_review | {"terms": sample_review["terms"] | {"warnings": ["no_due_date", "no_due_date"]}}),
        ("warn_unexpected_no_due", sample_review | {"terms": sample_review["terms"] | {"warnings": ["no_due_date"]}}),
        ("warn_unknown", sample_review | {"terms": sample_review["terms"] | {"warnings": ["tax_changed"]}}),
        ("revision_2", sample_review | {"revision": 2}),
        ("wrong_action", sample_review | {"action": "sale.draft"}),
        ("missing_due_warning", examples["prepare"][1]["response"] | {"terms": examples["prepare"][1]["response"]["terms"] | {"warnings": []}}),
    ):
        require(not is_valid(review_schema, mutated, docs, "posting"), f"Schema accepted {label}")
        rejected_msgs += 1

    # Semantic negative checks
    bad_amount = deepcopy(examples["prepare"][0])
    bad_amount["response"]["terms"]["amount_due"] = "70.00"
    bad_amount["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_amount["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_amount), "amount_due != invoice.total")

    bad_day = deepcopy(examples["prepare"][0])
    bad_day["response"]["terms"]["invoice"]["issue_date"] = "2026-12-29"
    bad_day["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_day["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_day), "stale issue_date")

    bad_due = deepcopy(examples["prepare"][0])
    bad_due["response"]["terms"]["invoice"]["form"]["due_date"] = "2026-12-29"
    bad_due["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_due["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_due), "due_date precedes issue_date")

    bad_walkin = deepcopy(examples["prepare"][0])
    bad_walkin["response"]["terms"]["invoice"]["customer"] = {"id": "01JSZX6QRP3T8X14AA00000099", "label": "Walk-in"}
    bad_walkin["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_walkin["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_walkin), "walk-in customer")

    bad_src = deepcopy(examples["prepare"][0])
    bad_src["response"]["terms"]["source"]["operation_ref"] = examples["prepare"][1]["request"]["form"]["source"]
    bad_src["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_src["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_src), "source operation_ref mismatch")

    bad_ulid = deepcopy(examples["confirm"][0])
    bad_ulid["response"]["record"]["id"] = examples["prepare"][1]["response"]["terms"]["source"]["id"]
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_ulid), "record ULID mismatch")

    bad_num_ws = deepcopy(examples["confirm"][0])
    bad_num_ws["response"]["record"]["number"] = " INV-2026-000101"
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_num_ws), "invoice number leading whitespace")

    bad_leak = deepcopy(examples["prepare"][0]["response"])
    bad_leak["terms"]["invoice"]["lines"][0]["unit_cost"] = "5.00"
    expect_rejected(lambda: check_no_leaks(bad_leak), "cost leak")

    # Canonical JSON malformed wire checks
    for label, raw in (
        ("duplicate_key", b'{"a":1,"a":2}'),
        ("float", b'{"a":1.0}'),
        ("nan", b'{"a":NaN}'),
        ("neg_zero", b'{"a":-0}'),
        ("unsafe_int", b'{"a":9007199254740992}'),
        ("invalid_utf8", b'{"a":"\xff"}'),
        ("too_deep", b"[" * 33 + b"]" * 33),
        ("too_large", b" " * 1048576 + b"{}"),
    ):
        expect_rejected(lambda r=raw: parse(r), f"malformed JSON {label}")

    oracle_count = run_policy_and_recovery_checks(examples, api, docs)
    print(
        f"PASS posting v1 {EXPECTED_MANIFEST[:12]}: 10 routes, 5 verbs, "
        f"{checked_msgs} valid messages, {rejected_msgs} schema negatives, "
        f"{oracle_count} policy/confirm/recovery checks"
    )


if __name__ == "__main__":
    main()
