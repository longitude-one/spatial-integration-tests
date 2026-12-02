"""Controlled catalog, validation history and workflow decision tests."""

import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import run


def release(version, normalized):
    return {"version": version, "version_normalized": normalized}


class PublishedVersionsTest(unittest.TestCase):
    def test_selects_highest_v1_prerelease_instead_of_newer_major_or_older_stable(self):
        releases = [
            release("dev-main", "dev-main"),
            release("1.0.x-dev", "1.0.9999999.9999999-dev"),
            release("2.0.0", "2.0.0.0"),
            release("1.8.0", "1.8.0.0"),
            release("1.10.0-RC.2", "1.10.0.0-RC2"),
            release("1.10.0-RC.10", "1.10.0.0-RC10"),
            release("1.10.0-beta.30", "1.10.0.0-beta30"),
        ]
        self.assertEqual("1.10.0-RC.10", run.latest_v1("example", releases)["version"])
        releases.append(release("1.10.0", "1.10.0.0"))
        self.assertEqual("1.10.0", run.latest_v1("example", releases)["version"])

    def test_reports_absence_of_v1(self):
        with self.assertRaisesRegex(ValueError, "no published v1 version"):
            run.latest_v1("example", [release("0.1.0", "0.1.0.0")])

    def test_pins_manifest_and_installation_to_same_commit(self):
        package = run.PACKAGES[0]
        commit = "b" * 40
        manifest = {"name": package, "require": {"php": "^8.4"}, "conflict": {"example/types": "<1.0"}}
        with patch.object(run, "fetch_json", return_value=manifest) as fetch:
            definition = run.pinned_package(package, {"version": "dev-main", "commit": commit})
        fetch.assert_called_once_with(f"https://raw.githubusercontent.com/{package}/{commit}/composer.json")
        self.assertEqual(commit, definition["dist"]["reference"])
        self.assertTrue(definition["dist"]["url"].endswith(commit))
        self.assertEqual(commit, definition["source"]["reference"])
        self.assertEqual(manifest["require"], definition["require"])
        self.assertEqual(manifest["conflict"], definition["conflict"])


class ValidationTest(unittest.TestCase):
    def setUp(self):
        self.revision = "a" * 40
        self.tree = "tracked suite"
        self.runtime = {"php": {"version": "8.4.0"}}
        self.selected = {package: {"commit": "b" * 40, "ref": "refs/heads/main", "version": "dev-main"}
                         for package in run.PACKAGES}
        self.patch("command", side_effect=lambda _, action, *_args, **_kwargs:
                   self.revision if action == "rev-parse" else self.tree)
        self.patch("runtime", side_effect=lambda: self.runtime)
        self.patch("select", side_effect=lambda _, package: self.selected[package])
        self.patch("pinned_image", side_effect=lambda tag: tag)
        self.patch("archive_suite")
        self.prepare = self.patch("prepare", side_effect=self.prepare_dependencies)
        self.tests = self.patch("test_suite")

    def patch(self, name, **kwargs):
        patcher = patch.object(run, name, **kwargs)
        self.addCleanup(patcher.stop)
        return patcher.start()

    @staticmethod
    def prepare_dependencies(_work, selected, report):
        report["dependencies"] = {name: {"version": item["version"], "reference": item["commit"]}
                                  for name, item in selected.items()}

    def validation(self, kind="nightly", previous=None, force=False):
        report = {"campaign": kind, "stage": "preparation", "selected": {}, "environment": {}}
        run.validate(kind, force, lambda: run.previous_validation(previous, kind), report)
        return report

    def test_first_run_and_unchanged_carry_forward_success_for_both_campaigns(self):
        for kind in ("nightly", "weekly"):
            with self.subTest(kind=kind):
                self.tests.reset_mock()
                first = self.validation(kind)
                self.assertEqual("success", first["status"])
                self.revision = "c" * 40
                skip = self.validation(kind, previous=first)
                self.assertEqual("skipped", skip["status"])
                self.assertEqual(first["validation"], skip["validation"])
                self.assertEqual(self.revision, skip["suite_revision"])
                self.assertEqual("skipped", self.validation(kind, previous=skip)["status"])
                self.tests.assert_called_once()

    def test_changes_to_refs_suite_or_environment_trigger_tests(self):
        previous = self.validation()
        self.selected[run.PACKAGES[0]]["commit"] = "c" * 40
        previous = self.validation(previous=previous)
        self.assertEqual("success", previous["status"])
        self.tree = "changed suite"
        previous = self.validation(previous=previous)
        self.assertEqual("success", previous["status"])
        self.runtime["php"]["version"] = "8.4.1"
        self.assertEqual("success", self.validation(previous=previous)["status"])
        self.assertEqual(4, self.tests.call_count)

    def test_failed_or_interrupted_reports_do_not_prevent_retries(self):
        successful = self.validation()
        for status in ("failure", "interrupted"):
            previous = {**successful, "status": status}
            self.assertEqual("success", self.validation(previous=previous)["status"])
        self.assertEqual("success", self.validation("weekly", previous=successful)["status"])
        self.assertEqual("success", self.validation(previous=successful, force=True)["status"])

    def test_reports_preparation_and_test_failures_without_validating(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            output = root / "build" / "campaigns" / "nightly.json"
            with patch.object(run, "ROOT", root), patch("sys.argv", ["run.py", "nightly"]), patch("builtins.print"):
                self.prepare.side_effect = subprocess.CalledProcessError(1, ["composer", "install"])
                self.assertEqual(1, run.main())
                failed = json.loads(output.read_text())
                self.assertEqual(("failure", "preparation"), (failed["status"], failed["stage"]))
                self.assertNotIn("validation", failed)
                self.tests.assert_not_called()
                self.prepare.side_effect = self.prepare_dependencies
                self.tests.side_effect = subprocess.CalledProcessError(1, ["composer", "test-local"])
                self.assertEqual(1, run.main())
                failed = json.loads(output.read_text())
                self.assertEqual(("failure", "tests"), (failed["status"], failed["stage"]))
                self.assertNotIn("validation", failed)


class GitHubHistoryTest(unittest.TestCase):
    def test_reuses_success_from_same_campaign_and_branch_only(self):
        validation = {"fingerprint": "current", "suite_revision": "a" * 40, "dependencies": {"phpunit": {}}}

        def gh(*args):
            if "--slurp" in args:
                self.assertIn("branch=main", args[-1])
                return json.dumps([{"workflow_runs": [
                    {"id": 3, "display_title": "Integration campaign · weekly", "conclusion": "cancelled"},
                    {"id": 2, "display_title": "Integration campaign · nightly", "conclusion": "failure"},
                    {"id": 1, "display_title": "Integration campaign · weekly", "conclusion": "success"},
                ]}])
            if args[1] == "api":
                self.assertTrue(args[2].endswith("runs/1/artifacts?name=campaign-weekly"))
                return json.dumps({"artifacts": [{"expired": False}]})
            self.assertEqual("1", args[3])
            (Path(args[-1]) / "weekly.json").write_text(json.dumps({
                "campaign": "weekly", "status": "skipped", "validation": validation,
            }))
            return ""

        with patch.dict("os.environ", {"GITHUB_REPOSITORY": "longitude-one/example",
                                       "GITHUB_REF_NAME": "main", "GITHUB_RUN_ID": "3"}):
            with patch.object(run, "command", side_effect=gh) as command:
                self.assertEqual(validation, run.github_validation("weekly"))
        self.assertEqual(3, command.call_count)

    def test_failed_or_cancelled_latest_run_invalidates_older_success(self):
        with patch.dict("os.environ", {"GITHUB_REPOSITORY": "longitude-one/example",
                                       "GITHUB_REF_NAME": "main", "GITHUB_RUN_ID": "3"}):
            for conclusion in ("failure", "cancelled"):
                with self.subTest(conclusion=conclusion):
                    payload = [{"workflow_runs": [
                        {"id": 2, "display_title": "Integration campaign · weekly", "conclusion": conclusion},
                        {"id": 1, "display_title": "Integration campaign · weekly", "conclusion": "success"},
                    ]}]
                    with patch.object(run, "command", return_value=json.dumps(payload)) as command:
                        self.assertIsNone(run.github_validation("weekly"))
                    command.assert_called_once()


if __name__ == "__main__":
    unittest.main()
