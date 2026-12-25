"""Exercise ADR-0034 using local Git commits and the real compatibility evaluator."""
import json
import re
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
MANIFEST = Path('tools/disposable-demo-installer/compatibility.json')
AUTH = Path('clinic-practice-management/src/Auth/RolesAndCapabilities.php')


class ReviewedTransition(unittest.TestCase):
    def check_transition(self, case):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp) / 'repo'
            subprocess.run(['git', 'clone', '--quiet', '--shared', str(ROOT), str(root)], check=True)
            def run(*args):
                return subprocess.check_output(args, cwd=root, text=True)
            def commit():
                run('git', 'add', '-A')
                run('git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                    'commit', '--quiet', '--allow-empty', '-m', 'Test fixture')
            def sync():
                run(sys.executable, '.github/scripts/companion-compat/generate.py', '--root', '.', '--write')
            auth = root / AUTH
            marker = 'public const MANAGER_CAPS = [\n'
            initial = auth.read_text().replace(marker + '        self::FINANCE_READ,\n', marker)
            self.assertIn(marker, initial)
            auth.write_text(initial)
            sync()
            commit()
            base = run('git', 'rev-parse', 'HEAD').strip()
            auth.write_text(initial.replace(marker, marker + '        self::FINANCE_READ,\n'))
            sync()
            report = run(sys.executable, '.github/scripts/companion-compat/evaluate.py', '--gate', 'compatibility')
            missing = re.findall(r'^\[GAP\] feature_surface: production route `([^`]+)`', report, re.M)
            p = root / MANIFEST
            obj = json.loads(p.read_text())
            next(f for f in obj['features'] if f['id'] == 'core_six_persona_demo')['routes'].extend(sorted(missing))
            p.write_text(json.dumps(obj, indent=2, ensure_ascii=False, sort_keys=True) + '\n')
            if case == 'role_only':
                old = json.loads(run('git', 'show', f'{base}:{MANIFEST}'))
                self.assertEqual(old['features'], obj['features'])
                old['roles_capabilities']['role_capability_templates']['manager'].append('cpms_finance_read')
                old['roles_capabilities']['role_capability_templates']['manager'].sort()
                self.assertEqual(old, obj)
            if case == 'extra':
                with (root / MANIFEST.parent / 'uninstall.php').open('a') as handle:
                    handle.write('\n')
            elif case == 'unrelated':
                p = root / MANIFEST
                obj = json.loads(p.read_text()); obj['review_note'] = 'unrelated'
                p.write_text(json.dumps(obj, indent=2, ensure_ascii=False, sort_keys=True) + '\n')
            elif case == 'red':
                # یک نقش تازه عمداً در قرارداد ثبت نشده تا خود ارزیاب رد کند.
                auth.write_text(auth.read_text().replace(marker, "public const ROLE_TRANSITION_TEST = 'cpms_transition_test';\n    " + marker))
                ev = subprocess.run([sys.executable, '.github/scripts/companion-compat/evaluate.py', '--gate', 'compatibility'], cwd=root, capture_output=True, text=True)
                self.assertNotEqual(0, ev.returncode)
                self.assertIn('cpms_transition_test', ev.stdout)
            commit()
            paths = run('git', 'diff', '--name-only', base, 'HEAD')
            result = subprocess.run([sys.executable, '.github/scripts/companion-isolation.py', '--base', base],
                                    cwd=root, input=paths, capture_output=True, text=True)
            self.assertEqual(0 if case in ('approved', 'role_only') else 1, result.returncode, result.stdout + result.stderr)

    def test_reviewed_change(self): self.check_transition('approved')
    def test_other_companion_file(self): self.check_transition('extra')
    def test_red_compatibility_gate(self): self.check_transition('red')
    def test_unrelated_manifest_edit(self): self.check_transition('unrelated')

    def test_role_only_after_routes_are_declared(self): self.check_transition('role_only')
