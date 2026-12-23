import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

import php_floor


ROOT = Path(__file__).resolve().parents[2]


class HarnessTests(unittest.TestCase):
    def floor_result(self, php):
        with tempfile.TemporaryDirectory() as path:
            directory = Path(path)
            (directory / 'installed.json').write_text(json.dumps({'php': php}))
            (directory / 'php.xml').write_text('<testsuite><testcase name="pass"/></testsuite>')
            subprocess.run([
                sys.executable, str(ROOT / 'tests/bin/result.py'), path,
                'cell', 'worktree', 'sha', 'start', 'complete', '0', 'true', 'false', '',
            ], check=True, stderr=subprocess.DEVNULL)
            return json.loads((directory / 'result.json').read_text())

    def test_every_matrix_cell_series_has_a_security_floor(self):
        floors = php_floor.load_floors()
        cells = json.loads((ROOT / 'tests/matrix.json').read_text())['cells']
        for name, cell in cells.items():
            with self.subTest(cell=name):
                self.assertRegex(floors.get(cell['php'], ''), '^' + re.escape(cell['php']) + r'\.\d+$')

    def test_cell_result_fails_below_the_security_floor(self):
        series, floor = next(iter(php_floor.load_floors().items()))
        result = self.floor_result(series + '.0')
        self.assertEqual(1, result['exit_code'])
        self.assertEqual(floor, result['php_security_floor'])
        self.assertIs(False, result['php_meets_security_floor'])
        self.assertEqual('passed', result['suites']['php']['status'])

    def test_cell_result_passes_at_and_above_the_security_floor(self):
        series, floor = next(iter(php_floor.load_floors().items()))
        newer = series + '.' + str(int(floor.rsplit('.', 1)[1]) + 1)
        for php in (floor, newer):
            with self.subTest(php=php):
                result = self.floor_result(php)
                self.assertEqual(0, result['exit_code'])
                self.assertIs(True, result['php_meets_security_floor'])

    def test_cell_result_fails_when_the_series_has_no_floor(self):
        result = self.floor_result('7.4.33')
        self.assertEqual(1, result['exit_code'])
        self.assertIsNone(result['php_security_floor'])
        self.assertIs(False, result['php_meets_security_floor'])

    def test_floor_comparison_handles_suffixed_and_unknown_versions(self):
        floors = {'8.6': '8.6.1'}
        for version, expected in [('8.6.1RC1', False), ('8.6.1-dev', False), ('8.6.1-1+deb13u1', True),
                                  ('8.6.2RC1', True), ('8.6.10', True), ('8.6.0', False)]:
            with self.subTest(version=version):
                self.assertIs(expected, php_floor.evaluate(version, floors)['php_meets_security_floor'])
        self.assertEqual({'php_security_floor': None, 'php_meets_security_floor': None},
                         php_floor.evaluate(None, floors))

    def test_malformed_floor_file_is_rejected(self):
        with tempfile.TemporaryDirectory() as path:
            for body in ('{}', '{"floor": {"8.3": "8.4.1"}}', '{"floor": {"8.3": "8.3"}}'):
                with self.subTest(body=body):
                    file = Path(path) / 'floor.json'
                    file.write_text(body)
                    with self.assertRaises(ValueError):
                        php_floor.load_floors(file)

    def test_probe_requires_the_apache_handler_at_or_above_the_floor(self):
        floors = {'8.3': '8.3.38'}
        for sapi, php, expected in [('apache2handler', '8.3.38', True), ('cli', '8.3.38', False),
                                    ('apache2handler', '8.3.37', False)]:
            with self.subTest(sapi=sapi, php=php):
                checked = php_floor.check_probe({'sapi': sapi, 'php': php}, floors)
                self.assertIs(expected, checked['ok'])
                self.assertEqual('8.3.38', checked['php_security_floor'])

    def test_probe_command_exit_code_reports_the_check(self):
        series, floor = next(iter(php_floor.load_floors().items()))
        for sapi, code in [('apache2handler', 0), ('cli', 1)]:
            with self.subTest(sapi=sapi):
                run = subprocess.run([sys.executable, str(ROOT / 'tests/bin/php_floor.py')],
                                     input=json.dumps({'sapi': sapi, 'php': floor}),
                                     stdout=subprocess.PIPE, universal_newlines=True)
                self.assertEqual(code, run.returncode)
                self.assertIs(code == 0, json.loads(run.stdout)['ok'])

    def test_php_translation_calls_use_the_declared_domain(self):
        domain = re.search(r'^ \* Text Domain: (.+)$', (ROOT / 'credit-key.php').read_text(), re.M)[1]
        for path in [ROOT / 'credit-key.php', *(ROOT / 'includes').glob('*.php')]:
            with self.subTest(file=path.name):
                calls = re.findall(r"\b(?:__|_e|esc_html__)\(\s*'[^']*',\s*'([^']+)'", path.read_text())
                self.assertTrue(all(call == domain for call in calls), calls)

    def test_gating_reports_require_a_passing_test(self):
        for suite, report in [('php', 'php.xml'), ('browser', 'playwright.xml')]:
            for extra, expected in [('', 1), ('<testcase name="pass"/>', 0)]:
                with self.subTest(suite=suite, exit_code=expected), tempfile.TemporaryDirectory() as path:
                    directory = Path(path)
                    (directory / 'installed.json').write_text('{}')
                    (directory / report).write_text(
                        '<testsuite><testcase name="skip"><skipped/></testcase>' + extra + '</testsuite>'
                    )
                    subprocess.run([
                        sys.executable, str(ROOT / 'tests/bin/result.py'), path,
                        'cell', 'source', 'sha', 'start', 'complete', '0',
                        str(suite == 'php').lower(), str(suite == 'browser').lower(), '',
                    ], check=True)
                    result = json.loads((directory / 'result.json').read_text())
                    self.assertEqual(expected, result['exit_code'])
                    self.assertEqual('failed' if expected else 'passed', result['suites'][suite]['status'])

    def test_browser_does_not_start_after_failed_provisioning(self):
        compose = (ROOT / 'docker-compose.test.yml').read_text()
        command = re.search(r"command: \[bash, -c, '(.*)'\]", compose)[1]
        with tempfile.TemporaryDirectory() as path:
            directory = Path(path)
            for executable, code in [('provision', 'exit 42'), ('apache2-foreground', 'exit 0')]:
                script = directory / executable
                script.write_text('#!/bin/sh\n' + code + '\n')
                script.chmod(0o700)
            command = command.replace('/workspace/tests/bin/provision.sh', str(directory / 'provision'))
            env = dict(os.environ, PATH=f'{path}:{os.environ["PATH"]}', CK_BROWSER_SERVER='1')
            self.assertEqual(42, subprocess.run(['bash', '-c', command], env=env).returncode)
            (directory / 'provision').write_text('exit 0\n')
            self.assertEqual(0, subprocess.run(['bash', '-c', command], env=env).returncode)
            (directory / 'provision').unlink()
            self.assertEqual(0, subprocess.run(['bash', '-c', command], env=dict(env, CK_BROWSER_SERVER='0')).returncode)

    def upgrade_result(self, before=None):
        with tempfile.TemporaryDirectory() as path:
            directory = Path(path)
            installed = {'woocommerce': '11.4.1', 'woocommerce_db_version': '11.4.1'}
            (directory / 'installed.json').write_text(json.dumps(installed))
            if before is not None:
                (directory / 'installed-before.json').write_text(json.dumps(before))
            (directory / 'php.xml').write_text('<testsuite><testcase name="pass"/></testsuite>')
            subprocess.run([
                sys.executable, str(ROOT / 'tests/bin/result.py'), path,
                'cell', 'worktree', 'sha', 'start', 'complete', '0', 'true', 'false', '',
            ], check=True)
            return json.loads((directory / 'result.json').read_text())

    def test_upgrade_report_records_the_previous_versions(self):
        before = {'woocommerce': '11.3.2', 'woocommerce_db_version': '11.3.2'}
        result = self.upgrade_result(dict(before, php='8.4.29'))
        self.assertEqual(before, result.get('upgraded_from'))
        self.assertEqual('11.4.1', result['woocommerce_db_version'])

    def test_ordinary_report_has_no_upgrade_field(self):
        self.assertNotIn('upgraded_from', self.upgrade_result())

    def test_upgrade_cells_declare_a_target_and_the_upgrade_group(self):
        cells = json.loads((ROOT / 'tests/matrix.json').read_text())['cells']
        for name, storage in [('u1', 'hpos'), ('u2', 'legacy')]:
            with self.subTest(cell=name):
                cell = cells.get(name, {})
                self.assertEqual(('11.3.2', '11.4.1', 'upgrade', storage), tuple(
                    cell.get(field) for field in ('woocommerce', 'upgrade_to', 'group', 'order_storage')
                ))


if __name__ == '__main__':
    unittest.main()
