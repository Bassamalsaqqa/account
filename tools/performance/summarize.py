#!/usr/bin/env python3
"""Offline performance evidence summarizer; no collection or qualification claims."""
import argparse
import hashlib
import json
import math
import re
import sys
from pathlib import Path

PROVENANCE = (
    'source_sha', 'source_state', 'environment', 'runtime', 'database', 'build',
    'device', 'network', 'cache_protocol', 'dataset', 'order_protocol', 'captured_at',
)
LABEL = re.compile(r'[A-Za-z0-9_.-]{1,100}\Z')
METRICS = {
    'wall_ms', 'server_ms', 'sql_ms', 'queries', 'request_bytes', 'response_bytes',
    'input_to_visible_ms', 'click_to_usable_ms', 'lcp_ms', 'inp_ms', 'cls',
    'dns_ms', 'connect_ms', 'tls_ms', 'ttfb_ms', 'transfer_ms', 'render_ms',
    'hydration_ms', 'morph_ms', 'dom_nodes',
}


def require(condition, message):
    if not condition:
        raise ValueError(message)


def object_pairs(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, 'duplicate JSON key')
        result[key] = value
    return result


def decode(raw):
    def invalid_constant(_):
        raise ValueError('non-finite JSON constant')
    return json.loads(raw, object_pairs_hook=object_pairs, parse_constant=invalid_constant)


def stats(values):
    """Nearest rank: sorted[ceil(p*n)-1]; every observed value participates."""
    values = sorted(values)
    if not values:
        return {'count': 0, 'min': None, 'p50': None, 'p95': None, 'max': None}
    return {'count': len(values), 'min': values[0],
            'p50': values[math.ceil(.50 * len(values)) - 1],
            'p95': values[math.ceil(.95 * len(values)) - 1], 'max': values[-1]}


def summarize(raw, context_raw):
    data, context = decode(raw), decode(context_raw)
    require(isinstance(data, dict) and isinstance(data.get('samples'), list),
            'evidence must contain a samples array')
    require(isinstance(context, dict) and type(context.get('schema_version')) is int and context['schema_version'] == 1,
            'context schema_version must be 1')
    minimum = context.get('minimum_samples', 60)
    require(type(minimum) is int and minimum >= 60, 'minimum_samples must be >=60')
    provenance = context.get('provenance', {})
    require(isinstance(provenance, dict), 'provenance must be an object')
    missing = [key for key in PROVENANCE
               if not isinstance(provenance.get(key), str) or not provenance[key].strip()]
    if 'source_sha' not in missing:
        require(re.fullmatch('[0-9a-f]{40}', provenance['source_sha']) is not None,
                'source_sha must be a full lowercase SHA')
    if 'environment' not in missing:
        require(provenance['environment'] in ('lab', 'field'), 'environment must be lab or field')
    groups = context.get('groups')
    require(isinstance(groups, list) and len(groups) > 0, 'groups must be a nonempty array')
    seen, names, reports = set(), set(), []
    issues = ['missing provenance: ' + key for key in missing]
    for group in groups:
        require(isinstance(group, dict), 'group must be an object')
        name = group.get('id')
        require(isinstance(name, str) and LABEL.fullmatch(name), 'group id must be a safe label')
        require(name not in names, 'duplicate group id')
        names.add(name)
        require(group.get('cache') in ('cold', 'warm', 'unknown'), 'cache must be cold/warm/unknown')
        require(group.get('metric') in METRICS, 'unsupported metric')
        require(isinstance(group.get('boundary'), str) and group['boundary'].strip(),
                'group boundary description required')
        indices = group.get('indices')
        require(isinstance(indices, list), 'indices must be an array (zero-based)')
        observed, successful, retained = [], [], []
        errors = missing_metrics = 0
        for index in indices:
            require(type(index) is int and 0 <= index < len(data['samples']), 'index out of range')
            require(index not in seen, 'sample assigned more than once')
            seen.add(index)
            sample = data['samples'][index]
            require(isinstance(sample, dict), 'sample must be an object')
            status = sample.get('status')
            require(status is None or (type(status) is int and 100 <= status <= 599),
                    'status must be HTTP integer or null')
            # Explicit ok is required for non-HTTP observations; HTTP errors always win.
            ok = sample.get('ok')
            require(ok is None or type(ok) is bool, 'ok must be boolean or null')
            require(status is not None or ok is not None or bool(sample.get('error')),
                    'sample needs status, ok, or error')
            error = bool(sample.get('error')) or ok is False or (status is not None and status >= 400)
            value = sample.get(group['metric'])
            require(value is None or (type(value) in (int, float) and math.isfinite(value) and value >= 0),
                    'metric must be finite nonnegative number or null')
            if value is None:
                missing_metrics += 1
            else:
                observed.append(value)
                if not error:
                    successful.append(value)
            errors += int(error)
            # Do not echo paths, request bodies, free-text errors, or unknown input fields.
            retained.append({'index': index, 'status': status, 'error': error, 'value': value})
        group_issues = []
        if len(successful) < minimum:
            group_issues.append('insufficient successful timed samples')
        if errors:
            group_issues.append('errors retained')
        if missing_metrics:
            group_issues.append('missing metric values')
        if group['cache'] == 'unknown':
            group_issues.append('cache state unknown')
        issues.extend(name + ': ' + issue for issue in group_issues)
        reports.append({'id': name, 'cache': group['cache'], 'metric': group['metric'],
                        'boundary': group['boundary'], 'attempts': len(indices),
                        'errors': errors, 'missing_metrics': missing_metrics,
                        'all_observed': stats(observed), 'successful_observed': stats(successful),
                        'issues': group_issues, 'samples': retained})
    require(len(seen) == len(data['samples']), 'every sample must be assigned exactly once')
    return {
        'schema_version': 1,
        'purpose': 'Descriptive evidence only; not a performance acceptance or speedup claim.',
        'method': 'nearest-rank p50/p95; no trimming; no cache/order inference',
        'minimum_successful_samples': minimum,
        'evidence_sha256': hashlib.sha256(raw).hexdigest(),
        'context_sha256': hashlib.sha256(context_raw).hexdigest(),
        'provenance_declared_unverified': {key: provenance[key] for key in PROVENANCE if key not in missing},
        'issues': issues, 'groups': reports,
    }


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('evidence', type=Path)
    parser.add_argument('context', type=Path)
    args = parser.parse_args(argv)
    try:
        report = summarize(args.evidence.read_bytes(), args.context.read_bytes())
    except (OSError, ValueError, TypeError, OverflowError, RecursionError):
        # Exception details can include arbitrary input; keep stderr free of payloads.
        print('Invalid or unreadable evidence/context; validate against the documented schema.', file=sys.stderr)
        return 2
    print(json.dumps(report, indent=2, allow_nan=False))
    return 1 if report['issues'] else 0


if __name__ == '__main__':
    sys.exit(main())
