"""Select, compare and validate the inputs of a scheduled integration campaign."""

import argparse
import hashlib
import json
import os
import platform
import re
import subprocess
import tarfile
import tempfile
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import urlopen


ROOT = Path(__file__).resolve().parents[1]
PACKAGES = ("longitude-one/spatial-encoder", "longitude-one/spatial-decoder")
IMAGES = {
    "mysql": "docker.io/library/mysql:8.4",
    "postgis": "docker.io/postgis/postgis:16-3.5",
}
INPUT_PATHS = (".env", ".github/workflows/campaigns.yml", "audit", "campaigns/run.py",
               "composer.json", "composer.lock", "tests")
SHA = re.compile(r"[0-9a-f]{40}")
V1 = re.compile(r"1\.(\d+)\.(\d+)\.(\d+)(?:-(alpha|beta|RC|patch)(\d*)?)?")
STABILITY = {"alpha": 0, "beta": 1, "RC": 2, None: 3, "patch": 4}


def command(*args, **kwargs):
    return subprocess.check_output(args, text=True, **kwargs).strip()


def suite_environment():
    return {key: value for key, value in os.environ.items() if key != "GH_TOKEN"}


def fetch_json(url):
    with urlopen(url, timeout=30) as response:
        return json.load(response)


def version_key(release):
    version = V1.fullmatch(release["version_normalized"])
    if version is None:
        return None
    minor, patch, revision, stability, sequence = version.groups()
    return int(minor), int(patch), int(revision), STABILITY[stability], int(sequence or 0)


def latest_v1(package, releases):
    candidates = [release for release in releases if version_key(release) is not None]
    if not candidates:
        raise ValueError(f"{package} has no published v1 version on Packagist")
    return max(candidates, key=version_key)


def select(kind, package):
    repository = f"https://github.com/{package}.git"
    if kind == "nightly":
        ref = "refs/heads/main"
        output = command("git", "ls-remote", "--exit-code", repository, ref)
        commit, actual_ref = output.split()
        if actual_ref != ref:
            raise ValueError(f"{package} returned an unexpected reference: {actual_ref}")
        version = "dev-main"
    else:
        try:
            catalog = fetch_json(f"https://packagist.org/packages/{package}.json")
        except HTTPError as error:
            if error.code == 404:
                raise ValueError(f"{package} has no published v1 version on Packagist") from error
            raise
        release = latest_v1(package, catalog["package"]["versions"].values())
        version = ref = release["version"]
        source = release["source"]
        if source["url"].removesuffix(".git") != repository.removesuffix(".git"):
            raise ValueError(f"{package} has an unexpected Packagist source repository")
        commit = source["reference"]
    if not SHA.fullmatch(commit):
        raise ValueError(f"{package} has an invalid commit for {ref}: {commit}")
    return {"ref": ref, "commit": commit, "version": version}


def pinned_package(package, selected):
    commit = selected["commit"]
    manifest = fetch_json(f"https://raw.githubusercontent.com/{package}/{commit}/composer.json")
    if manifest["name"] != package:
        raise ValueError(f"Unexpected Composer package name at {package}@{commit}")
    return {
        **manifest,
        "version": selected["version"],
        "source": {"type": "git", "url": f"https://github.com/{package}.git", "reference": commit},
        "dist": {"type": "zip", "url": f"https://api.github.com/repos/{package}/zipball/{commit}", "reference": commit},
    }


def write_json(path, data):
    temporary = path.with_suffix(".tmp")
    temporary.write_text(json.dumps(data, indent=2, sort_keys=True) + "\n")
    temporary.replace(path)


def archive_suite(revision, work):
    with tempfile.TemporaryFile() as archive:
        subprocess.run(["git", "archive", revision], cwd=ROOT, stdout=archive, check=True)
        archive.seek(0)
        with tarfile.open(fileobj=archive) as source:
            # Git generates this archive from the selected, trusted suite revision.
            source.extractall(work)


def prepare(work, selected, report):
    manifest_path = work / "composer.json"
    manifest = json.loads(manifest_path.read_text())
    repositories = []
    for package, selection in selected.items():
        repositories.append({"type": "package", "package": pinned_package(package, selection)})
        manifest["require-dev"][package] = selection["version"]
    manifest["repositories"] = repositories + manifest.get("repositories", [])
    write_json(manifest_path, manifest)
    subprocess.run(["composer", "update", "--no-install", "--no-interaction"],
                   cwd=work, check=True, env=suite_environment())
    lock = json.loads((work / "composer.lock").read_text())
    dependencies = {
        item["name"]: {"version": item["version"], "reference": (item.get("source") or item.get("dist") or {}).get("reference")}
        for section in ("packages", "packages-dev") for item in lock[section]
    }
    report["dependencies"] = dependencies
    for package, selection in selected.items():
        if dependencies[package] != {"version": selection["version"], "reference": selection["commit"]}:
            raise ValueError(f"Composer resolved unexpected code for {package}")
    subprocess.run(["composer", "install", "--prefer-dist", "--no-interaction"],
                   cwd=work, check=True, env=suite_environment())


def runtime():
    return {
        "os": platform.platform(),
        "runner_image": {key: os.getenv(key) for key in ("ImageOS", "ImageVersion")},
        "php": json.loads(command("php", "-r", """$extensions = [];
            foreach (get_loaded_extensions() as $name) { $extensions[$name] = phpversion($name); }
            echo json_encode(['version' => PHP_VERSION, 'extensions' => $extensions]);""")),
        "composer": command("composer", "--version", "--no-ansi"),
        "docker": json.loads(command("docker", "info", "--format", "{{json .ServerVersion}}")),
    }


def pinned_image(tag):
    digest = json.loads(command("docker", "buildx", "imagetools", "inspect",
                                tag, "--format", "{{json .Manifest.Digest}}"))
    if not re.fullmatch(r"sha256:[0-9a-f]{64}", digest):
        raise ValueError(f"Unexpected Docker image digest for {tag}: {digest}")
    return f"{tag.split(':')[0]}@{digest}"


def wait_for_mysql(container):
    deadline = time.monotonic() + 120
    while time.monotonic() < deadline:
        status = subprocess.run(
            ["docker", "exec", "-e", "MYSQL_PWD=integration", container,
             "mysql", "-h127.0.0.1", "-uintegration", "spatial_integration", "-e", "SELECT 1"],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
        ).returncode
        if status == 0:
            return
        time.sleep(1)
    raise RuntimeError("The campaign MySQL container did not become ready")


def test_suite(work, environment):
    mysql = environment["images"]["mysql"]
    container = command(
        "docker", "run", "--rm", "-d", "-p", "127.0.0.1::3306",
        "-e", "MYSQL_ROOT_PASSWORD=integration-root", "-e", "MYSQL_PASSWORD=integration",
        "-e", "MYSQL_USER=integration", "-e", "MYSQL_DATABASE=spatial_integration", mysql,
    )
    try:
        wait_for_mysql(container)
        port = command("docker", "port", container, "3306/tcp").rsplit(":", 1)[1]
        subprocess.run(["composer", "test-local"], cwd=work, check=True, env={
            **suite_environment(),
            "MYSQL_DSN": f"mysql:host=127.0.0.1;port={port};dbname=spatial_integration;charset=utf8mb4",
            "MYSQL_USER": "integration",
            "MYSQL_PASSWORD": "integration",
            "SPATIAL_AUDIT_MYSQL_IMAGE": mysql,
            "SPATIAL_AUDIT_POSTGIS_IMAGE": environment["images"]["postgis"],
        })
    finally:
        subprocess.run(["docker", "rm", "-f", container], check=True)


def previous_validation(report, kind):
    if not report or report.get("campaign") != kind or report.get("status") not in {"success", "skipped"}:
        return None
    proof = report.get("validation", {})
    if not all(proof.get(key) for key in ("fingerprint", "suite_revision", "dependencies")):
        return None
    return proof


def github_validation(kind):
    repository = os.environ["GITHUB_REPOSITORY"]
    branch = os.environ["GITHUB_REF_NAME"]
    name = f"campaign-{kind}"
    query = urlencode({"branch": branch, "status": "completed", "per_page": 100})
    endpoint = f"repos/{repository}/actions/workflows/campaigns.yml/runs?{query}"
    pages = json.loads(command("gh", "api", "--paginate", "--slurp", endpoint))
    for page in pages:
        for workflow in page["workflow_runs"]:
            run_id = str(workflow["id"])
            if workflow["display_title"] != f"Integration campaign · {kind}" or run_id == os.getenv("GITHUB_RUN_ID"):
                continue
            # A failed forced run invalidates an older success even if its inputs were unchanged.
            if workflow["conclusion"] != "success":
                return None
            artifacts = json.loads(command("gh", "api", f"repos/{repository}/actions/runs/{run_id}/artifacts?name={name}"))
            if not any(not artifact["expired"] for artifact in artifacts["artifacts"]):
                return None
            with tempfile.TemporaryDirectory() as download:
                command("gh", "run", "download", run_id, "--repo", repository, "--name", name, "--dir", download)
                report = json.loads((Path(download) / f"{kind}.json").read_text())
                return previous_validation(report, kind)
    return None


def fingerprint(report, suite_tree):
    inputs = [report["selected"], report["environment"], suite_tree]
    return hashlib.sha256(json.dumps(inputs, sort_keys=True).encode()).hexdigest()


def validate(kind, force, previous, report):
    report["suite_revision"] = command("git", "rev-parse", "HEAD", cwd=ROOT)
    suite_tree = command("git", "ls-tree", report["suite_revision"], "--", *INPUT_PATHS, cwd=ROOT)
    report["environment"].update(runtime())
    for name in PACKAGES:
        report["selected"][name] = select(kind, name)
    report["environment"]["images"] = {name: pinned_image(tag) for name, tag in IMAGES.items()}
    report["fingerprint"] = fingerprint(report, suite_tree)
    proof = None if force else previous()
    if proof and proof["fingerprint"] == report["fingerprint"]:
        report.update(status="skipped", stage="unchanged", validation=proof, dependencies=proof["dependencies"])
        return

    with tempfile.TemporaryDirectory(prefix="spatial-campaign-") as directory:
        work = Path(directory)
        archive_suite(report["suite_revision"], work)
        prepare(work, report["selected"], report)
        report["stage"] = "tests"
        test_suite(work, report["environment"])
    report.update(status="success", stage="complete", validation={
        "fingerprint": report["fingerprint"],
        "suite_revision": report["suite_revision"],
        "dependencies": report["dependencies"],
        "run_id": os.getenv("GITHUB_RUN_ID"),
    })


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("kind", choices=("nightly", "weekly"))
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--previous", type=Path, help="Reuse a previous local report")
    parser.add_argument("--github-history", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()
    output = ROOT / "build" / "campaigns" / f"{args.kind}.json"
    output.parent.mkdir(parents=True, exist_ok=True)
    report = {"campaign": args.kind, "status": "interrupted", "stage": "preparation",
              "selected": {}, "environment": {}, "dependencies": {}}
    try:
        local = None
        if args.previous and not args.force:
            local = previous_validation(json.loads(args.previous.read_text()), args.kind)
        write_json(output, report)

        def previous():
            return github_validation(args.kind) if args.github_history else local

        validate(args.kind, args.force, previous, report)
    except (OSError, ValueError, KeyError, TypeError, RuntimeError, subprocess.SubprocessError) as error:
        report.update(status="failure", error=str(error))
    finally:
        write_json(output, report)
        print(json.dumps(report, indent=2, sort_keys=True))
    return 0 if report["status"] in {"success", "skipped"} else 1


if __name__ == "__main__":
    raise SystemExit(main())
