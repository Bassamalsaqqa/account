"""TEST-ONLY synthetic observations. These tests are not merchant measurements."""
import copy
import hashlib
import json
import contextlib
import io
import unittest
from unittest.mock import patch
from pathlib import Path

import summarize as tool


def encode(value):
    return json.dumps(value).encode()


def context(count=1):
    return {
        'schema_version': 1,
        'provenance': {key: 'TEST-ONLY declaration' for key in tool.PROVENANCE}
        | {'source_sha': 'a' * 40, 'environment': 'lab'},
        'groups': [{'id': 'test-only-search', 'cache': 'warm', 'metric': 'wall_ms',
                    'boundary': 'TEST-ONLY synthetic clock values', 'indices': list(range(count))}],
    }


class SummaryTests(unittest.TestCase):
    def report(self, samples, ctx=None):
        return tool.summarize(encode({'samples': samples}), encode(ctx or context(len(samples))))

    def test_nearest_rank_and_no_outlier_removal(self):
        samples = [{'status': 200, 'wall_ms': n} for n in range(1, 60)]
        samples.append({'status': 200, 'wall_ms': 99999})
        result = self.report(samples)
        self.assertEqual(result['issues'], [])
        self.assertEqual(result['groups'][0]['successful_observed'],
                         {'count': 60, 'min': 1, 'p50': 30, 'p95': 57, 'max': 99999})
        self.assertEqual(result['groups'][0]['samples'][-1]['value'], 99999)

    def test_errors_and_missing_values_remain_visible(self):
        result = self.report([{'status': 200, 'wall_ms': 5},
                              {'status': 500, 'wall_ms': 10000, 'error': 'TEST-ONLY secret'},
                              {'ok': False, 'error': 'TEST-ONLY timeout'}])
        group = result['groups'][0]
        self.assertEqual((group['attempts'], group['errors'], group['missing_metrics']), (3, 2, 1))
        self.assertEqual(group['all_observed']['p95'], 10000)
        self.assertEqual(group['successful_observed']['p95'], 5)
        self.assertEqual(len(group['samples']), 3)
        self.assertNotIn('secret', json.dumps(result))
        self.assertEqual(len(group['issues']), 3)

    def test_empty_declared_group_reports_missing_data(self):
        group = self.report([])['groups'][0]
        self.assertEqual(group['attempts'], 0)
        self.assertIsNone(group['all_observed']['p95'])
        self.assertIn('insufficient successful timed samples', group['issues'])

    def test_cold_and_warm_never_pool(self):
        ctx = context(1)
        cold = copy.deepcopy(ctx['groups'][0])
        cold.update(id='test-only-cold', cache='cold', indices=[1])
        ctx['groups'].append(cold)
        result = self.report([{'status': 200, 'wall_ms': 3}, {'status': 200, 'wall_ms': 300}], ctx)
        self.assertEqual([g['all_observed']['p95'] for g in result['groups']], [3, 300])

    def test_unknown_cache_and_missing_provenance_disclosed(self):
        ctx = context()
        ctx['provenance'] = {}
        ctx['groups'][0]['cache'] = 'unknown'
        result = self.report([{'status': 200, 'wall_ms': 3}], ctx)
        self.assertEqual(len(result['issues']), len(tool.PROVENANCE) + 2)
        self.assertEqual(result['provenance_declared_unverified'], {})

    def test_every_sample_requires_exactly_one_assignment(self):
        for indices in ([], [0, 0], [1], [-1], [True]):
            with self.subTest(indices=indices):
                ctx = context()
                ctx['groups'][0]['indices'] = indices
                with self.assertRaises(ValueError):
                    self.report([{'status': 200, 'wall_ms': 1}], ctx)

    def test_missing_status_cannot_look_successful(self):
        with self.assertRaises(ValueError):
            self.report([{'wall_ms': 2}])
        result = self.report([{'ok': False, 'wall_ms': 2}, {'ok': True, 'wall_ms': 3}])
        self.assertEqual(result['groups'][0]['successful_observed']['count'], 1)

    def test_http_and_application_errors_override_success(self):
        group = self.report([{'status': 500, 'ok': True, 'wall_ms': 1},
                             {'status': 200, 'ok': False, 'wall_ms': 2},
                             {'status': 200, 'error': 'TEST-ONLY failure', 'wall_ms': 3}])['groups'][0]
        self.assertEqual(group['errors'], 3)
        self.assertEqual(group['successful_observed']['count'], 0)

    def test_bad_metrics_rejected_without_coercion(self):
        for value in (-1, True, '5', [], {}, float('nan'), float('inf')):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.report([{'status': 200, 'wall_ms': value}])

    def test_bad_status_rejected(self):
        for value in (True, '200', 99, 600, 200.0):
            with self.subTest(value=value), self.assertRaises(ValueError):
                self.report([{'status': value, 'wall_ms': 2}])

    def test_cannot_lower_sample_floor(self):
        ctx = context()
        ctx['minimum_samples'] = 3
        with self.assertRaises(ValueError):
            self.report([{'status': 200, 'wall_ms': 2}], ctx)

    def test_no_raw_request_payload_echo(self):
        result = self.report([{'status': 200, 'wall_ms': 2,
                               'path': '/TEST-ONLY-private-id', 'operation': 'TEST-ONLY query',
                               'token': 'TEST-ONLY token'}])
        self.assertNotIn('private-id', json.dumps(result))
        self.assertNotIn('token', json.dumps(result))

    def test_raw_input_and_context_hashes_are_exact(self):
        raw = b'{"samples": []}\n'
        metadata = encode(context(0))
        result = tool.summarize(raw, metadata)
        self.assertEqual(result['evidence_sha256'], hashlib.sha256(raw).hexdigest())
        self.assertEqual(result['context_sha256'], hashlib.sha256(metadata).hexdigest())

    def test_duplicate_json_key_rejected(self):
        with self.assertRaises(ValueError):
            tool.summarize(b'{"samples":[],"samples":[]}', encode(context(0)))

    def test_bad_context_cannot_disguise_coverage(self):
        for key, value in (('cache', 'first'), ('metric', 'money'), ('id', '/private/path'),
                           ('boundary', ''), ('indices', '0')):
            with self.subTest(key=key):
                ctx = context()
                ctx['groups'][0][key] = value
                with self.assertRaises(ValueError):
                    self.report([{'status': 200, 'wall_ms': 1}], ctx)
        ctx = context()
        ctx['schema_version'] = True
        with self.assertRaises(ValueError):
            self.report([{'status': 200, 'wall_ms': 1}], ctx)
        ctx = context()
        ctx['groups'].append(copy.deepcopy(ctx['groups'][0]))
        with self.assertRaises(ValueError):
            self.report([{'status': 200, 'wall_ms': 1}], ctx)

    def test_example_is_explicitly_insufficient(self):
        folder = Path(__file__).parent
        result = tool.summarize((folder / 'test-only-evidence.json').read_bytes(),
                                (folder / 'test-only-context.json').read_bytes())
        self.assertEqual(len(result['groups']), 3)
        self.assertEqual(sum(g['attempts'] for g in result['groups']), 3)
        self.assertEqual(sum(g['errors'] for g in result['groups']), 1)
        self.assertEqual(sum(g['missing_metrics'] for g in result['groups']), 1)
        self.assertEqual(sum('insufficient' in issue for issue in result['issues']), 3)

    def test_cli_exit_codes_and_sanitized_failure(self):
        cases = [
            (encode({'samples': [{'status': 200, 'wall_ms': 1}] * 60}), context(60), 0),
            (encode({'samples': []}), context(0), 1),
            (b'TEST-ONLY-private-invalid-json', context(0), 2),
        ]
        for raw, ctx, expected in cases:
            with self.subTest(expected=expected):
                stdout, stderr = io.StringIO(), io.StringIO()
                with patch.object(Path, 'read_bytes', side_effect=[raw, encode(ctx)]):
                    with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
                        code = tool.main(['test-only-evidence.json', 'test-only-context.json'])
                self.assertEqual(code, expected)
                if expected == 0:
                    self.assertEqual(json.loads(stdout.getvalue())['issues'], [])
                elif expected == 1:
                    self.assertIsNone(json.loads(stdout.getvalue())['groups'][0]['all_observed']['p95'])
                else:
                    self.assertEqual(stdout.getvalue(), '')
                    self.assertNotIn('private-invalid', stderr.getvalue())


if __name__ == '__main__':
    unittest.main()
