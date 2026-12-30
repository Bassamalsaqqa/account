"""Offline stdlib-only validator for Assistant receiving v1 contract, OpenAPI spec and synthetic fixtures."""
from copy import deepcopy
from datetime import date, datetime
from decimal import Decimal, ROUND_HALF_UP, localcontext
from hashlib import sha256
import json
from pathlib import Path
import re
import sys

ACTION = "purchase.receive_unpaid"
VERBS = ("capabilities", "prepare", "confirm", "status", "cancel")
FORBIDDEN_VERBS = ("open", "revise")
ID_KEYS = ("operation_ref", "review_ref", "lookup_id", "request_key", "client_event_id")
EXPECTED_MANIFEST = "3493758be785befae5e99bfd27b48d2491b3a87995c1d6146c068e5f3d362152"
MANIFEST_FILES = ["README.md", "examples.json", "openapi.json", "receiving.json"]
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
    "posting_version",
)
FORBIDDEN_LEAK_KEYS = (
    "unit_price",
    "basis",
    "discount",
    "warnings",
    "valuation",
    "inventory_value",
    "cost_basis",
    "margin",
    "profit",
    "cogs",
    "internal_id",
    "posting_batch_id",
    "journal_entry_id",
    "ledger_account_id",
    "landed_cost",
    "landed_costs",
    "landed_cost_allocations",
    "payment",
    "payments",
    "allocation",
    "allocations",
    "opening_allocation",
    "goods_receipt",
    "goods_receipts",
    "staged",
    "is_staged",
    "in_transit",
    "is_transit",
    "partial_receipt",
    "password",
    "secret",
    "token",
)
SUPPORTED_SCHEMA_KEYWORDS = frozenset({
    "$schema",
    "$defs",
    "$ref",
    "title",
    "description",
    "type",
    "const",
    "enum",
    "properties",
    "required",
    "additionalProperties",
    "items",
    "minItems",
    "maxItems",
    "uniqueItems",
    "minLength",
    "maxLength",
    "pattern",
    "format",
    "minimum",
    "maximum",
    "not",
    "oneOf",
    "anyOf",
    "allOf",
    "if",
    "then",
    "x-operations",
})
SHOP_DATE = "2026-12-30"
DISPATCHED_AT = "2026-12-30T09:01:55Z"
REQUESTED_AT = "2026-12-30T09:02:55Z"
NOW = "2026-12-30T09:04:00Z"
UUID4_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\Z")
ULID_RE = re.compile(r"^[0-7][0-9A-HJKMNP-TV-Z]{25}\Z")
DATE_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}\Z")
INSTANT_RE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\Z")
TRANSIT_WAREHOUSE_IDS = {"01JSZX6QRP3T8X14AA00070099"}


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
        elif doc_part == "../../purchases/v1/purchases.json":
            target_name = "purchases"
        else:
            raise ValueError(f"Unexpected external ref: {ref}")
    node = docs[target_name]
    for token in ptr.lstrip("/").split("/"):
        if token:
            node = node[token.replace("~1", "/").replace("~0", "~")]
    return node, target_name


def is_valid(schema, value, docs, doc_name):
    unknown = set(schema) - SUPPORTED_SCHEMA_KEYWORDS
    if unknown:
        raise ValueError(f"Unsupported schema keyword(s): {sorted(unknown)}")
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
    if "not" in schema:
        if is_valid(schema["not"], value, docs, doc_name):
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


def check_no_leaks(node, path="root"):
    if isinstance(node, list):
        for idx, item in enumerate(node):
            check_no_leaks(item, f"{path}[{idx}]")
    elif isinstance(node, dict):
        for key in FORBIDDEN_LEAK_KEYS:
            require(key not in node, f"Hidden/disallowed field exposed at {path}: {key}")
        for key, value in node.items():
            if key == "action_ref":
                require(path in ("root",), f"action_ref leaked inside nested object {path}")
            check_no_leaks(value, f"{path}.{key}")


def check_synthetic_only(node):
    if isinstance(node, list):
        for item in node:
            check_synthetic_only(item)
    elif isinstance(node, dict):
        for k, v in node.items():
            check_synthetic_only(k)
            check_synthetic_only(v)
    elif isinstance(node, str):
        require("@" not in node, f"Possible real email address in synthetic fixture: {node}")
        require("http://" not in node and "https://" not in node, f"Unexpected URL in fixture: {node}")


def check_distinct_ids(body):
    ids = [body[k] for k in ID_KEYS if k in body]
    form = body.get("form")
    if isinstance(form, dict) and isinstance(form.get("source"), str):
        ids.append(form["source"])
    terms = body.get("terms")
    if isinstance(terms, dict) and isinstance(terms.get("source"), dict):
        ids.append(terms["source"]["operation_ref"])
    require(len(ids) == len(set(ids)), "Overlapping UUIDv4 identities")


def check_purchase_terms_math(terms):
    form = terms["form"]
    purchase_date = date.fromisoformat(terms["purchase_date"])
    require(terms["currency"] == "ILS", "Currency must be ILS")
    require(form["vendor_invoice_number"] != "0", "Literal '0' vendor invoice number forbidden")
    require(form["vendor_invoice_number"] == form["vendor_invoice_number"].strip(),
            "Untrimmed vendor invoice number")
    if form["due_date"] is not None:
        due_date = date.fromisoformat(form["due_date"])
        require(due_date >= purchase_date, "due_date precedes purchase_date")
    form_lines = form["lines"]
    lines = terms["lines"]
    require(len(form_lines) == len(lines) and 1 <= len(lines) <= 12, "Line count drift")

    subtotal = tax_total = total = Decimal(0)
    with localcontext() as ctx:
        ctx.prec = 64
        ctx.rounding = ROUND_HALF_UP
        unit = Decimal("0.01")
        for inp, line in zip(form_lines, lines, strict=True):
            require(Decimal(line["quantity"]) == Decimal(inp["quantity"]), "Quantity drift")
            require(Decimal(line["quantity"]) > 0, "Non-positive quantity")
            require(line["unit_cost"] == inp["unit_cost"], "Unit cost drift")
            cost = Decimal(line["unit_cost"])
            require(cost >= 0, "Negative unit cost")
            base = (Decimal(line["quantity"]) * cost).quantize(unit)
            detail = line["tax"]
            require(inp["tax_code"] == (detail["code"] if detail else None), "Tax code drift")
            rate = Decimal(detail["rate"]) / 100 if detail else Decimal(0)
            require(rate >= 0, "Negative tax rate")
            inclusive = detail is not None and detail["calculation"] == "inclusive"
            if inclusive:
                net = (base / (1 + rate)).quantize(unit)
                line_tax = base - net
                gross = base
            else:
                line_tax = (base * rate).quantize(unit)
                gross = base + line_tax
            if cost == 0:
                require(line_tax == 0 and gross == 0, "Zero-cost line must have zero tax and total")
            require(line_tax == Decimal(line["tax_amount"]), "Line tax drift")
            require(gross == Decimal(line["total"]), "Line total drift")
            subtotal += base
            tax_total += line_tax
            total += gross
    for key, expected in (("subtotal", subtotal), ("tax_amount", tax_total), ("total", total)):
        require(Decimal(terms[key]) == expected, f"Purchase {key} drift")


def check_receiving_terms(terms, company_id, actor_id, shop_date=SHOP_DATE):
    source = terms["source"]
    invoice = terms["invoice"]
    require(source["number"] is None, "Source draft must be unnumbered")
    require(terms["received_in_full"] is True, "Physical receipt in full must be explicitly true")
    require(terms["settlement"] == "unpaid", "Settlement must be unpaid")
    require(terms["paid"] == "0.00", "Paid amount must be 0.00")
    require(invoice["currency"] == "ILS", "Currency must be ILS")
    require(invoice["purchase_date"] == shop_date, "Source draft must match shop business date")
    require(invoice["warehouse"]["id"] not in TRANSIT_WAREHOUSE_IDS, "Transit warehouse rejected")

    check_purchase_terms_math(invoice)
    require(Decimal(terms["amount_due"]) >= 0, "Amount due must be nonnegative")
    require(terms["amount_due"] == invoice["total"], "Amount due must equal unmodified purchase total")

    other_ids = {company_id, actor_id, invoice["vendor"]["id"], invoice["warehouse"]["id"]}
    for line in invoice["lines"]:
        other_ids.add(line["product"]["id"])
        other_ids.add(line["unit"]["id"])
    require(source["id"] not in other_ids, "Purchase ULID must be distinct from actor/company/vendor/warehouse/line IDs")


def check_review_pair(pair, shop_date=SHOP_DATE):
    req, resp = pair["request"], pair["response"]
    require(req["form"]["received_in_full"] is True, "Prepare form must acknowledge full receipt")
    require(resp["action"] == req["action"] == ACTION, "Action drift")
    require(resp["revision"] == 1, "Receiving review revision must be 1")
    require(resp["terms"]["source"]["operation_ref"] == req["form"]["source"], "Source operation_ref drift")
    require(req["request_key"] != req["form"]["source"], "request_key aliased to source")
    require(req["request_key"] not in (resp["operation_ref"], resp["review_ref"]), "request_key aliased to review ids")
    require(resp["review_digest"] == digest({"action": resp["action"], "terms": resp["terms"]}), "Review digest drift")
    check_receiving_terms(resp["terms"], resp["company"]["id"], resp["actor"]["id"], shop_date)


def check_confirm_pair(review, pair, prepare_req=None):
    event, result = pair["request"], pair["response"]
    require(payload_digest(event) == event["payload_digest"], "Payload digest drift")
    if prepare_req is not None:
        require(event["request_key"] != prepare_req["request_key"], "confirm request_key aliased to prepare")
        require(event["client_event_id"] != prepare_req["request_key"], "client_event_id aliased to prepare")
        require(event["client_event_id"] != prepare_req["form"]["source"], "client_event_id aliased to source")
    for key in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"):
        require(event[key] == review[key], f"Confirm parent drift: {key}")
    for key in ("operation_ref", "review_ref", "revision", "request_key", "client_event_id",
                "payload_digest", "review_digest"):
        require(result[key] == event[key], f"Receipt binding drift: {key}")
    require(result["action"] == ACTION, "Receipt action drift")
    require(result["company_id"] == review["company"]["id"], "Receipt company drift")
    rec = result["record"]
    require(rec["id"] == review["terms"]["source"]["id"], "Posted purchase ULID changed")
    require(isinstance(rec["number"], str) and rec["number"] == rec["number"].strip() and len(rec["number"]) > 0,
            "Posted purchase number must be clean nonblank")


def check_unique_vendor_invoices(prepare_pairs):
    seen = set()
    for pair in prepare_pairs:
        resp = pair["response"]
        inv = resp["terms"]["invoice"]
        key = (resp["company"]["id"], inv["vendor"]["id"], inv["form"]["vendor_invoice_number"])
        require(key not in seen, f"Colliding vendor invoice number: {key!r}")
        seen.add(key)


def check_status_pair(pair):
    req, resp = pair["request"], pair["response"]
    for key in ("operation_ref", "request_key", "client_event_id", "payload_digest"):
        require(req[key] == resp[key], f"Status echo drift: {key}")
    require(req["lookup_id"] not in (req["operation_ref"], req["request_key"], req["client_event_id"]),
            "lookup_id aliased to original identity")
    if resp["state"] == "known_absent":
        require(req["lookup_id"] == resp["lookup_id"], "Lookup id drift")
        require(req["lookup_id"] != resp["review_ref"], "lookup_id aliased to review_ref")


def check_cancel_pair(pair, results_by_review):
    req, resp = pair["request"], pair["response"]
    if resp["kind"] == "record_status":
        for key in ("operation_ref", "review_ref", "revision"):
            require(req[key] == resp[key], f"Cancel status drift: {key}")
    else:
        expected = results_by_review.get((req["operation_ref"], req["review_ref"], req["revision"]))
        require(expected == resp, "Cancel race recovery drift")


def check_openapi(api, receiving, purchases, base):
    docs = {"api": api, "base": base, "purchases": purchases, "receiving": receiving}
    check_closed_schema(api, docs, "api")
    require(api["jsonSchemaDialect"] == "https://json-schema.org/draft/2020-12/schema", "OpenAPI dialect drift")
    components = api["components"]
    for name, spec in receiving["$defs"].items():
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(spec),
                f"OpenAPI schema drift for {name}")
    for name in ("Code32", "VendorInvoiceNumber", "InputLine", "Purchase", "TaxDetail", "ReviewLine", "PurchaseTerms"):
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(purchases["$defs"][name]),
                f"OpenAPI purchases/v1 schema drift for {name}")
    for name in ("RequestId", "OpaqueToken", "Digest", "PublicId", "Money", "Quantity", "Instant", "BusinessDate", "Label", "DocumentNumber", "NamedRecord"):
        require(components["schemas"].get(name) == rewrite_refs_for_openapi(base["components"]["schemas"][name]),
                f"OpenAPI base schema drift for {name}")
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
        ("/api/assistant/v1/receiving/", {"WebSession": [], "Csrf": []}),
        ("/api/mobile/assistant/v1/companies/{companyId}/receiving/", {"MobileBearer": []}),
    ):
        for verb in VERBS:
            route_path = prefix + verb
            require(route_path in paths, f"Missing route: {route_path}")
            methods = paths[route_path]
            require(list(methods) == ["post"], f"Only POST permitted on {route_path}")
            route = methods["post"]
            require(route["security"] == [security], f"Security drift on {route_path}")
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


def normalize_record_status_header(value, proved_commit=True):
    return "posted" if (value == "posted" and proved_commit) else "unresolved"


def admit(channel, verb, facts):
    if channel not in ("web", "native") or verb not in VERBS:
        return "DENIED_WITHOUT_DATA"
    if not facts["authenticated"]:
        return "UNAUTHENTICATED"
    if not all(facts[k] for k in (
        "company_active", "member", "scope_matches", "binding_current",
        "role_current", "not_impersonated", "not_support_view", "not_admin_override",
        "vendors_view", "purchase_view", "cost_view", "original_author",
    )):
        return "DENIED_WITHOUT_DATA"
    if verb in ("status", "cancel"):
        return "ALLOW"
    if not all(facts[k] for k in (
        "workflows_on", "records_on", "purchases_on", "amendments_on",
        "receiving_on", "service_active",
    )):
        return "STOPPED"
    if not all(facts[k] for k in (
        "ai_assistant_use", "ai_purchases_use",
        "purchase_create", "purchase_edit_draft", "purchase_post",
    )):
        return "DENIED_WITHOUT_DATA"
    if channel == "native" and not facts["device_capable"]:
        return "DENIED_WITHOUT_DATA"
    return "ALLOW"


def confirm_decision(review, event, case):
    if not all(case.get(k, True) for k in (
        "authorized", "binding_current", "original_author", "same_company",
        "cost_view", "purchase_post", "not_support_view", "not_impersonated",
    )):
        return "DENIED_WITHOUT_DATA"
    if not case.get("enabled", True):
        return "STOPPED"
    if case.get("committed") or case.get("in_flight"):
        if event == case["approved"]:
            return "ORIGINAL_RECEIPT" if case.get("committed") else "PENDING"
        if any(event[k] == case["approved"][k] for k in ("request_key", "client_event_id", "action_ref")):
            return "CONFLICT"
        return "STALE_REVIEW"
    if (not case.get("received_in_full_acknowledged", True)
            or case.get("cancelled")
            or case.get("superseded")
            or case.get("changed_source")
            or case.get("transit_warehouse")
            or case.get("staged_bill")
            or case.get("partial_receipt")
            or case.get("has_landed_cost")
            or case.get("has_opening_allocation")
            or case.get("has_goods_receipt")
            or case.get("legacy_unproven")
            or case.get("paid_nonzero")
            or case.get("non_unpaid")
            or case.get("has_payment_or_allocation")
            or not case.get("proof_consistent", True)
            or case.get("shop_date", review["terms"]["invoice"]["purchase_date"]) != review["terms"]["invoice"]["purchase_date"]
            or case.get("now", NOW) >= review["expires_at"]
            or any(event[k] != review[k] for k in ("operation_ref", "review_ref", "revision", "review_digest", "action_ref"))):
        return "STALE_REVIEW"
    return "COMMIT_ONCE"


def recover(review, lookup_req, case, status_schema, docs):
    if case.get("http") in (401, 403) or not all(case.get(k, True) for k in ("authorized", "scope_current", "cost_view")):
        return "clear_scope"
    if case.get("previous_terminal") == "saved":
        return "keep_original"
    if case.get("previous_terminal") in ("cancelled", "rejected"):
        return "stop"
    if case.get("http", 200) != 200 or not case.get("proof_consistent", True):
        return "unresolved"
    body = case["body"]
    if not is_valid(status_schema, body, docs, "api"):
        return "unresolved"
    if body["company_id"] != review["company"]["id"]:
        return "unresolved"
    if any(body[k] != lookup_req[k] for k in ("operation_ref", "request_key", "client_event_id", "payload_digest")):
        return "unresolved"
    now = case.get("now", NOW)
    ts = body["saved_at"] if body["state"] == "saved" else body["checked_at"]
    earliest = case.get("dispatched_at", DISPATCHED_AT) if body["state"] == "saved" else case.get("requested_at", REQUESTED_AT)
    if not earliest <= ts <= now:
        return "unresolved"
    if body["state"] == "saved":
        is_zero_cost = Decimal(review["terms"]["amount_due"]) == 0
        accounting_ok = case.get("zero_cost_receipt_proof", True) if is_zero_cost else case.get("accounting_proof", True)
        if (body["record"]["id"] != review["terms"]["source"]["id"]
                or body["review_digest"] != review["review_digest"]
                or not case.get("command_proof", True)
                or not case.get("movement_proof", True)
                or not accounting_ok):
            return "unresolved"
        return "saved"
    if body["state"] == "known_absent":
        if (body["review_ref"] != review["review_ref"]
                or body["revision"] != 1
                or body["review_digest"] != review["review_digest"]
                or body["lookup_id"] != lookup_req["lookup_id"]
                or body["expires_at"] != review["expires_at"]):
            return "unresolved"
        return "cancel_before_retry"
    return "unresolved"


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
        "vendors_view": True,
        "purchase_view": True,
        "cost_view": True,
        "purchase_create": True,
        "purchase_edit_draft": True,
        "purchase_post": True,
        "ai_assistant_use": True,
        "ai_purchases_use": True,
        "original_author": True,
        "workflows_on": True,
        "records_on": True,
        "purchases_on": True,
        "amendments_on": True,
        "receiving_on": True,
        "service_active": True,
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
        ("web", "prepare", {"receiving_on": False}, "STOPPED"),
        ("web", "prepare", {"amendments_on": False}, "STOPPED"),
        ("web", "prepare", {"purchases_on": False}, "STOPPED"),
        ("web", "prepare", {"records_on": False}, "STOPPED"),
        ("web", "prepare", {"workflows_on": False}, "STOPPED"),
        ("web", "prepare", {"service_active": False}, "STOPPED"),
        ("web", "status", {"receiving_on": False, "service_active": False, "ai_assistant_use": False, "purchase_post": False}, "ALLOW"),
        ("native", "cancel", {"receiving_on": False, "service_active": False, "ai_assistant_use": False, "purchase_post": False}, "ALLOW"),
        ("web", "status", {"cost_view": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"cost_view": False}, "DENIED_WITHOUT_DATA"),
        ("web", "confirm", {"purchase_post": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"purchase_edit_draft": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"purchase_create": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"ai_purchases_use": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"vendors_view": False}, "DENIED_WITHOUT_DATA"),
        ("web", "prepare", {"original_author": False}, "DENIED_WITHOUT_DATA"),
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
        ("missing_receipt_ack", approved, {"approved": approved, "received_in_full_acknowledged": False}, "STALE_REVIEW"),
        ("partial_receipt", approved, {"approved": approved, "partial_receipt": True}, "STALE_REVIEW"),
        ("transit_warehouse", approved, {"approved": approved, "transit_warehouse": True}, "STALE_REVIEW"),
        ("staged_bill", approved, {"approved": approved, "staged_bill": True}, "STALE_REVIEW"),
        ("landed_cost", approved, {"approved": approved, "has_landed_cost": True}, "STALE_REVIEW"),
        ("opening_allocation", approved, {"approved": approved, "has_opening_allocation": True}, "STALE_REVIEW"),
        ("existing_goods_receipt", approved, {"approved": approved, "has_goods_receipt": True}, "STALE_REVIEW"),
        ("paid_nonzero", approved, {"approved": approved, "paid_nonzero": True}, "STALE_REVIEW"),
        ("non_unpaid", approved, {"approved": approved, "non_unpaid": True}, "STALE_REVIEW"),
        ("payment_allocation", approved, {"approved": approved, "has_payment_or_allocation": True}, "STALE_REVIEW"),
        ("superseded", approved, {"approved": approved, "superseded": True}, "STALE_REVIEW"),
        ("changed_source", approved, {"approved": approved, "changed_source": True}, "STALE_REVIEW"),
        ("stale_day", approved, {"approved": approved, "shop_date": "2026-12-31"}, "STALE_REVIEW"),
        ("expired", approved, {"approved": approved, "now": review["expires_at"]}, "STALE_REVIEW"),
        ("lost_cost_view", approved, {"approved": approved, "cost_view": False}, "DENIED_WITHOUT_DATA"),
        ("lost_purchase_post", approved, {"approved": approved, "purchase_post": False}, "DENIED_WITHOUT_DATA"),
        ("disabled", approved, {"approved": approved, "enabled": False}, "STOPPED"),
        ("other_author", approved, {"approved": approved, "original_author": False}, "DENIED_WITHOUT_DATA"),
        ("support_view", approved, {"approved": approved, "not_support_view": False}, "DENIED_WITHOUT_DATA"),
    ]
    for label, event, case, expected in confirm_cases:
        require(confirm_decision(review, event, case) == expected, f"Confirm case {label}")

    status_schema = api["components"]["responses"]["Status"]["content"]["application/json"]["schema"]
    lookup_req = examples["status"][0]["request"]
    zero_review = examples["prepare"][2]["response"]
    zero_lookup = examples["status"][2]["request"]
    zero_saved = examples["status"][2]["response"]
    ka_pair = next(p for p in examples["status"] if p["response"]["state"] == "known_absent")
    recover_cases = [
        ("saved", review, lookup_req, {"body": saved}, "saved"),
        ("zero_saved", zero_review, zero_lookup, {"body": zero_saved}, "saved"),
        ("zero_no_receipt_proof", zero_review, zero_lookup, {"body": zero_saved, "zero_cost_receipt_proof": False}, "unresolved"),
        ("missing_movement_proof", review, lookup_req, {"body": saved, "movement_proof": False}, "unresolved"),
        ("missing_accounting_proof", review, lookup_req, {"body": saved, "accounting_proof": False}, "unresolved"),
        ("missing_command_proof", review, lookup_req, {"body": saved, "command_proof": False}, "unresolved"),
        ("known_absent", review, ka_pair["request"], {"body": ka_pair["response"]}, "cancel_before_retry"),
        ("known_absent_bad_lookup", review, ka_pair["request"] | {"lookup_id": lookup_req["lookup_id"]}, {"body": ka_pair["response"]}, "unresolved"),
        ("401_clears", review, lookup_req, {"http": 401}, "clear_scope"),
        ("lost_cost_view_clears", review, lookup_req, {"cost_view": False}, "clear_scope"),
        ("503_unresolved", review, lookup_req, {"http": 503}, "unresolved"),
        ("wrong_company", review, lookup_req, {"body": saved | {"company_id": review["actor"]["id"]}}, "unresolved"),
        ("wrong_ulid", review, lookup_req, {"body": saved | {"record": saved["record"] | {"id": zero_review["terms"]["source"]["id"]}}}, "unresolved"),
        ("keep_original", review, lookup_req, {"previous_terminal": "saved"}, "keep_original"),
        ("stop_rejected", review, lookup_req, {"previous_terminal": "rejected"}, "stop"),
        ("future_ts", review, lookup_req, {"body": saved | {"saved_at": "2026-12-30T09:04:01Z"}}, "unresolved"),
    ]
    for label, rev, req, case, expected in recover_cases:
        require(recover(rev, req, case, status_schema, docs) == expected, f"Recover case {label}")

    require(normalize_record_status_header("posted", proved_commit=True) == "posted", "Header posted")
    for bad, proved in (
        ("posted", False),
        ("unresolved", True),
        ("draft", True),
        ("saved", True),
        ("unverified", True),
        ("", True),
        (None, True),
    ):
        require(normalize_record_status_header(bad, proved_commit=proved) == "unresolved",
                f"Header fallback {bad!r}/{proved}")

    return len(admission_cases) + len(confirm_cases) + len(recover_cases) + 8


def main():
    root = Path(__file__).resolve().parents[1]
    base_dir = root / "contracts/assistant/receiving/v1"

    manifest_raw = (base_dir / "manifest.sha256").read_bytes()
    require(sha256(manifest_raw).hexdigest() == EXPECTED_MANIFEST, "Manifest checksum drift")
    manifest_lines = manifest_raw.decode("ascii").splitlines()
    require(len(manifest_lines) == len(MANIFEST_FILES), "Manifest entry count drift")
    for line, expected_name in zip(manifest_lines, MANIFEST_FILES):
        expected_hash, name = line.split("  ", 1)
        require(name == expected_name, f"Manifest filename drift: {name}")
        actual_hash = sha256((base_dir / name).read_bytes()).hexdigest()
        require(actual_hash == expected_hash, f"Digest mismatch for {name}")

    base = parse((root / "contracts/assistant/v1/openapi.json").read_bytes())
    purchases = parse((root / "contracts/assistant/purchases/v1/purchases.json").read_bytes())
    receiving = parse((base_dir / "receiving.json").read_bytes())
    api = parse((base_dir / "openapi.json").read_bytes())
    examples = parse((base_dir / "examples.json").read_bytes())
    docs = {"receiving": receiving, "purchases": purchases, "base": base, "api": api}

    check_closed_schema(receiving, docs, "receiving")
    check_openapi(api, receiving, purchases, base)
    check_synthetic_only(examples)

    require(list(examples) == sorted(VERBS), "examples.json verbs drift")
    operations = receiving["x-operations"]
    checked_msgs = 0
    rejected_msgs = 0

    for verb in VERBS:
        pairs = examples[verb]
        require(len(pairs) >= 2, f"Missing bilingual fixtures for {verb}")
        for pair in pairs:
            require(set(pair) == {"request", "response"}, f"Fixture shape drift for {verb}")
            for side in ("request", "response"):
                body = pair[side]
                schema = operations[verb][side]
                require(is_valid(schema, body, docs, "receiving"), f"Invalid {verb}.{side}")
                check_distinct_ids(body)
                check_no_leaks(body)
                checked_msgs += 1
                negatives = [
                    body | {"extra": 1},
                    body | {"receiving_version": 2},
                    body | {"receiving_version": "1"},
                    body | {"receiving_version": True},
                    body | {"record_version": 1},
                    body | {"draft_version": 1},
                    body | {"purchase_version": 1},
                    body | {"amendment_version": 1},
                    body | {"posting_version": 1},
                    body | {"opening_version": 1},
                    body | {"quote_version": 1},
                    *[{k: v for k, v in body.items() if k != key} for key in body],
                ]
                for bad in negatives:
                    require(not is_valid(schema, bad, docs, "receiving"), f"Accepted bad {verb}.{side}: {bad}")
                    rejected_msgs += 1

    # Cross-message and domain checks
    seen_locales = set()
    seen_tax_modes = set()
    seen_zero_total = False
    seen_null_due = False
    seen_set_due = False
    seen_null_warehouse = False
    seen_explicit_warehouse = False
    results_by_review = {}
    check_unique_vendor_invoices(examples["prepare"])
    for prep_pair, conf_pair in zip(examples["prepare"], examples["confirm"], strict=True):
        check_review_pair(prep_pair)
        check_confirm_pair(prep_pair["response"], conf_pair, prep_pair["request"])
        terms = prep_pair["response"]["terms"]
        inv = terms["invoice"]
        seen_locales.add(inv["form"]["document_locale"])
        if Decimal(terms["amount_due"]) == 0:
            seen_zero_total = True
        if inv["form"]["due_date"] is None:
            seen_null_due = True
        else:
            seen_set_due = True
        if inv["form"]["warehouse"] is None:
            seen_null_warehouse = True
        else:
            seen_explicit_warehouse = True
        for line in inv["lines"]:
            seen_tax_modes.add(line["tax"]["calculation"] if line["tax"] else "none")
        res = conf_pair["response"]
        results_by_review[(res["operation_ref"], res["review_ref"], res["revision"])] = res

    require(seen_locales == {"en", "ar"}, "Fixtures must cover EN and AR")
    require(seen_tax_modes == {"exclusive", "inclusive", "none"}, "Fixtures must cover all tax modes")
    require(seen_zero_total, "Fixtures must cover legitimate zero-cost purchase ('0.00')")
    require(seen_null_due and seen_set_due, "Fixtures must cover null and set due_date")
    require(seen_null_warehouse and seen_explicit_warehouse, "Fixtures must cover defaulted and explicit warehouse")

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

    # Schema negative mutations: prepare request (missing/false acknowledgement, aliasing, cross-profile)
    sample_prep_req = examples["prepare"][0]["request"]
    prep_req_schema = operations["prepare"]["request"]
    for label, mutated in (
        ("missing_ack", sample_prep_req | {"form": {"source": sample_prep_req["form"]["source"]}}),
        ("false_ack", sample_prep_req | {"form": sample_prep_req["form"] | {"received_in_full": False}}),
        ("null_ack", sample_prep_req | {"form": sample_prep_req["form"] | {"received_in_full": None}}),
        ("str_ack", sample_prep_req | {"form": sample_prep_req["form"] | {"received_in_full": "true"}}),
        ("int_ack", sample_prep_req | {"form": sample_prep_req["form"] | {"received_in_full": 1}}),
        ("extra_form_field", sample_prep_req | {"form": sample_prep_req["form"] | {"partial": True}}),
        ("wrong_action_posting", sample_prep_req | {"action": "sale.post_credit"}),
        ("wrong_action_purchase_draft", sample_prep_req | {"action": "purchase.draft"}),
        ("wrong_action_purchase_edit", sample_prep_req | {"action": "purchase.edit"}),
        ("bad_source_ulid", sample_prep_req | {"form": sample_prep_req["form"] | {"source": "01JSZX6QRP3T8X14AA00090101"}}),
    ):
        require(not is_valid(prep_req_schema, mutated, docs, "receiving"), f"Schema accepted prep req {label}")
        rejected_msgs += 1

    # Schema negative mutations: prepare response
    sample_review = examples["prepare"][0]["response"]
    review_schema = operations["prepare"]["response"]
    for label, mutated in (
        ("paid_nonzero", sample_review | {"terms": sample_review["terms"] | {"paid": "1.00"}}),
        ("settlement_cash", sample_review | {"terms": sample_review["terms"] | {"settlement": "cash"}}),
        ("settlement_deferred", sample_review | {"terms": sample_review["terms"] | {"settlement": "deferred"}}),
        ("settlement_partial", sample_review | {"terms": sample_review["terms"] | {"settlement": "partial"}}),
        ("received_false", sample_review | {"terms": sample_review["terms"] | {"received_in_full": False}}),
        ("received_missing", sample_review | {"terms": {k: v for k, v in sample_review["terms"].items() if k != "received_in_full"}}),
        ("amount_due_negative", sample_review | {"terms": sample_review["terms"] | {"amount_due": "-1.00"}}),
        ("amount_due_1dp", sample_review | {"terms": sample_review["terms"] | {"amount_due": "53.0"}}),
        ("amount_due_leading_zero", sample_review | {"terms": sample_review["terms"] | {"amount_due": "053.00"}}),
        ("source_numbered", sample_review | {"terms": sample_review["terms"] | {"source": sample_review["terms"]["source"] | {"number": "PUR-1"}}}),
        ("hidden_warnings", sample_review | {"terms": sample_review["terms"] | {"warnings": []}}),
        ("hidden_payment", sample_review | {"terms": sample_review["terms"] | {"payment": "0.00"}}),
        ("hidden_allocations", sample_review | {"terms": sample_review["terms"] | {"allocations": []}}),
        ("hidden_landed_cost", sample_review | {"terms": sample_review["terms"] | {"landed_cost": "0.00"}}),
        ("vendor_inv_zero", sample_review | {"terms": sample_review["terms"] | {"invoice": sample_review["terms"]["invoice"] | {"form": sample_review["terms"]["invoice"]["form"] | {"vendor_invoice_number": "0"}}}}),
        ("revision_2", sample_review | {"revision": 2}),
        ("wrong_action", sample_review | {"action": "purchase.draft"}),
    ):
        require(not is_valid(review_schema, mutated, docs, "receiving"), f"Schema accepted review {label}")
        rejected_msgs += 1

    # Semantic negative checks (wrong totals, aliasing, IDs, digests, hidden fields, transit warehouse)
    bad_amount = deepcopy(examples["prepare"][0])
    bad_amount["response"]["terms"]["amount_due"] = "54.00"
    bad_amount["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_amount["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_amount), "amount_due != invoice.total")

    bad_subtotal = deepcopy(examples["prepare"][0])
    bad_subtotal["response"]["terms"]["invoice"]["subtotal"] = "48.00"
    bad_subtotal["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_subtotal["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_subtotal), "tampered invoice subtotal")

    bad_digest = deepcopy(examples["prepare"][0])
    bad_digest["response"]["review_digest"] = "sha256:" + "0" * 64
    expect_rejected(lambda: check_review_pair(bad_digest), "wrong review_digest")

    bad_payload_digest = deepcopy(examples["confirm"][0])
    bad_payload_digest["request"]["payload_digest"] = "sha256:" + "1" * 64
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_payload_digest), "wrong payload_digest")

    bad_day = deepcopy(examples["prepare"][0])
    bad_day["response"]["terms"]["invoice"]["purchase_date"] = "2026-12-29"
    bad_day["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_day["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_day), "stale purchase_date")

    bad_due = deepcopy(examples["prepare"][0])
    bad_due["response"]["terms"]["invoice"]["form"]["due_date"] = "2026-12-29"
    bad_due["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_due["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_due), "due_date precedes purchase_date")

    bad_transit = deepcopy(examples["prepare"][0])
    bad_transit["response"]["terms"]["invoice"]["warehouse"] = {"id": "01JSZX6QRP3T8X14AA00070099", "label": "In-Transit"}
    bad_transit["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_transit["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_transit), "transit warehouse")

    bad_src = deepcopy(examples["prepare"][0])
    bad_src["response"]["terms"]["source"]["operation_ref"] = examples["prepare"][1]["request"]["form"]["source"]
    bad_src["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_src["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_src), "source operation_ref mismatch")

    bad_alias_req = deepcopy(examples["prepare"][0]["request"])
    bad_alias_req["request_key"] = bad_alias_req["form"]["source"]
    expect_rejected(lambda: check_distinct_ids(bad_alias_req), "request_key aliased to source")

    bad_alias_confirm = deepcopy(examples["confirm"][0])
    bad_alias_confirm["request"]["client_event_id"] = examples["prepare"][0]["request"]["request_key"]
    bad_alias_confirm["request"]["payload_digest"] = payload_digest(bad_alias_confirm["request"])
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_alias_confirm, examples["prepare"][0]["request"]),
                    "client_event_id aliased to prepare request_key")

    bad_ulid_collision = deepcopy(examples["prepare"][0])
    bad_ulid_collision["response"]["terms"]["source"]["id"] = bad_ulid_collision["response"]["company"]["id"]
    bad_ulid_collision["response"]["review_digest"] = digest({"action": ACTION, "terms": bad_ulid_collision["response"]["terms"]})
    expect_rejected(lambda: check_review_pair(bad_ulid_collision), "purchase ULID aliased to company ID")

    bad_ulid = deepcopy(examples["confirm"][0])
    bad_ulid["response"]["record"]["id"] = examples["prepare"][1]["response"]["terms"]["source"]["id"]
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_ulid), "record ULID mismatch")

    bad_num_ws = deepcopy(examples["confirm"][0])
    bad_num_ws["response"]["record"]["number"] = " PUR-2026-000101"
    expect_rejected(lambda: check_confirm_pair(examples["prepare"][0]["response"], bad_num_ws), "purchase number leading whitespace")

    bad_leak_margin = deepcopy(examples["prepare"][0]["response"])
    bad_leak_margin["terms"]["invoice"]["lines"][0]["margin"] = "1.00"
    expect_rejected(lambda: check_no_leaks(bad_leak_margin), "hidden margin leak")

    bad_leak_landed = deepcopy(examples["prepare"][0]["response"])
    bad_leak_landed["terms"]["landed_cost_allocations"] = []
    expect_rejected(lambda: check_no_leaks(bad_leak_landed), "hidden landed_cost_allocations leak")

    bad_email = {"vendor": "real@example.com"}
    expect_rejected(lambda: check_synthetic_only(bad_email), "non-synthetic email")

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
        f"PASS receiving v1 {EXPECTED_MANIFEST[:12]}: 10 routes, 5 verbs, "
        f"{checked_msgs} valid messages, {rejected_msgs} schema negatives, "
        f"16 semantic negatives, 8 JSON wire negatives, {oracle_count} policy/confirm/recovery checks"
    )


if __name__ == "__main__":
    main()
