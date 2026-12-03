#!/usr/bin/env python3
"""Tests for the scheduled security scan helpers.

Run from the repository root:

    python -m unittest discover -s .github/scripts/security_scan/tests -v

The suite needs no Docker, AWS, Trivy or ``gh``: the GitHub CLI is replaced by a
recording double for the reconciliation tests and by a stub process for the
``GhClient`` test, so the issue rules can be exercised offline.
"""

from __future__ import annotations

import json
import os
import shutil
import sys
import textwrap
import unittest
import uuid
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import scan  # noqa: E402

NOW = datetime(2026, 12, 3, 3, 17, tzinfo=timezone.utc)
DIGEST_A = "sha256:" + "a" * 64
DIGEST_B = "sha256:" + "b" * 64
SHA = "c" * 40

SUBJECT = "base image nginx:alpine"


def trivy_payload(entries):
    """Build a minimal Trivy JSON report from (id, package, installed, fixed, severity)."""

    return {
        "SchemaVersion": 2,
        "Results": [
            {
                "Target": "test",
                "Class": "os-pkgs",
                "Vulnerabilities": [
                    {
                        "VulnerabilityID": vuln_id,
                        "PkgName": package,
                        "InstalledVersion": installed,
                        "FixedVersion": fixed,
                        "Severity": severity,
                        "Title": "test finding",
                        "PrimaryURL": f"https://avd.aquasec.com/nvd/{vuln_id.lower()}",
                    }
                    for vuln_id, package, installed, fixed, severity in entries
                ],
            }
        ],
    }


SCRATCH = Path(__file__).resolve().parent / ".scratch"


def scratch_dir() -> str:
    """Return a writable scratch directory inside the workspace.

    ``tempfile.mkdtemp`` is avoided deliberately: the Windows harness sandbox
    denies writes into the owner-restricted directory it creates, while a plain
    ``mkdir`` inherits the workspace ACL. On a Linux runner both behave the
    same, and the directory is cleaned up by the test that made it.
    """

    SCRATCH.mkdir(parents=True, exist_ok=True)
    directory = SCRATCH / uuid.uuid4().hex
    directory.mkdir()
    return str(directory)


def write_json(directory: str, name: str, payload) -> str:
    path = os.path.join(directory, name)
    with open(path, "w", encoding="utf-8") as handle:
        json.dump(payload, handle)
    return path


def tearDownModule() -> None:
    shutil.rmtree(SCRATCH, ignore_errors=True)


def load_packages(entries) -> dict[str, scan.PackageState]:
    return scan.group_by_package(
        scan.load_findings(write_json(scratch_dir(), "report.json", trivy_payload(entries)))
    )


LIBXML = ("CVE-2026-1", "libxml2", "2.13.9-r3", "2.13.9-r5", "HIGH")
BUSYBOX = ("CVE-2026-140044", "busybox", "1.37.0-r31", "1.37.0-r32", "HIGH")


class DockerfileMatrixTests(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = scratch_dir()
        self.addCleanup(lambda: shutil.rmtree(self.directory, True))

    def write(self, name: str, body: str) -> str:
        path = os.path.join(self.directory, name)
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(textwrap.dedent(body).lstrip())
        return path

    def test_skips_build_stages_and_scratch(self) -> None:
        path = self.write(
            "Dockerfile",
            f"""
            FROM --platform=linux/amd64 debian:bookworm@{DIGEST_A} AS build
            FROM build AS test
            FROM scratch
            FROM nginx:alpine@{DIGEST_B}
            """,
        )

        images = scan.dockerfile_images(path)

        self.assertEqual(
            [image["tag"] for image in images], ["debian:bookworm", "nginx:alpine"]
        )
        self.assertEqual(images[0]["pinned"], DIGEST_A)
        self.assertEqual(images[1]["pinned"], DIGEST_B)

    def test_marks_every_stage_before_the_last_as_a_build_stage(self) -> None:
        path = self.write(
            "Dockerfile",
            f"""
            FROM node:26-alpine@{DIGEST_A} AS build
            FROM nginx:alpine@{DIGEST_B}
            """,
        )

        images = scan.dockerfile_images(path)

        self.assertEqual(images[0]["runtime"], False)
        self.assertEqual(images[1]["runtime"], True)

    def test_rejects_a_malformed_digest(self) -> None:
        path = self.write("Dockerfile", "FROM nginx:alpine@sha256:not-a-digest\n")

        with self.assertRaises(scan.ScanError):
            scan.dockerfile_images(path)

    def test_matrix_dedupes_across_dockerfiles(self) -> None:
        first = self.write(
            "a", f"FROM composer:2@{DIGEST_A} AS composer\nFROM php:8.3-apache\n"
        )
        second = self.write("b", f"FROM php:8.3-apache\nFROM nginx:alpine@{DIGEST_B}\n")

        matrix = scan.build_matrix([first, second])

        self.assertEqual(
            [row["tag"] for row in matrix],
            ["composer:2", "php:8.3-apache", "nginx:alpine"],
        )
        self.assertEqual(matrix[1]["pinned"], "")
        self.assertEqual(matrix[1]["dockerfile"], first)
        self.assertEqual(matrix[2]["subject"], "base image nginx:alpine")
        self.assertEqual(
            [row["name"] for row in matrix],
            ["composer-2", "php-8.3-apache", "nginx-alpine"],
        )
        # composer is a build stage, php and nginx are runtime images.
        self.assertEqual([row["build_stage"] for row in matrix], [True, False, False])

    def test_matrix_rejects_conflicting_pins(self) -> None:
        first = self.write("a", f"FROM nginx:alpine@{DIGEST_A}\n")
        second = self.write("b", f"FROM nginx:alpine@{DIGEST_B}\n")

        with self.assertRaises(scan.ScanError) as raised:
            scan.build_matrix([first, second])

        self.assertIn("pinned differently", str(raised.exception))

    def test_matrix_requires_at_least_one_image(self) -> None:
        path = self.write("a", "FROM scratch\n")

        with self.assertRaises(scan.ScanError):
            scan.build_matrix([path])


class ReleaseResolutionTests(unittest.TestCase):
    def manifest(self, **overrides):
        manifest = {
            "schema": 1,
            "sha": SHA,
            "backend": {"repository": "campusdesk-backend", "digest": DIGEST_A},
            "frontend": {"repository": "campusdesk-frontend", "digest": DIGEST_B},
        }
        manifest.update(overrides)
        return manifest

    def test_resolves_both_roles_by_digest(self) -> None:
        targets = scan.resolve_targets(self.manifest())

        self.assertEqual([target["name"] for target in targets], ["backend", "frontend"])
        self.assertEqual(targets[0]["digest"], DIGEST_A)
        self.assertEqual(targets[0]["repository"], "campusdesk-backend")
        self.assertEqual(targets[1]["subject"], "campusdesk/frontend")
        self.assertEqual(targets[1]["release"], SHA)
        self.assertEqual(targets[1]["dockerfile"], "Frontend/Dockerfile")

    def test_targets_carry_no_registry_host(self) -> None:
        """The matrix output must never contain the masked AWS account id.

        GitHub drops a job output that contains a masked value, which emptied
        the published-images matrix and failed the job on its first real run.
        """

        targets = scan.resolve_targets(self.manifest())
        serialized = json.dumps(targets)

        self.assertNotIn("image", targets[0])
        self.assertNotIn("dkr.ecr", serialized)
        self.assertNotIn("amazonaws.com", serialized)
        self.assertNotIn("111", serialized)
        self.assertEqual(
            sorted(targets[0]),
            ["digest", "dockerfile", "name", "release", "repository", "subject"],
        )

    def test_rejects_a_short_sha(self) -> None:
        with self.assertRaises(scan.ScanError):
            scan.resolve_targets(self.manifest(sha="deadbeef"))

    def test_rejects_an_unpinned_image(self) -> None:
        broken = self.manifest(
            backend={"repository": "campusdesk-backend", "digest": "sha256:abc"}
        )

        with self.assertRaises(scan.ScanError) as raised:
            scan.resolve_targets(broken)

        self.assertIn("refusing to scan an unpinned image", str(raised.exception))

    def test_rejects_a_missing_role(self) -> None:
        manifest = self.manifest()
        del manifest["frontend"]

        with self.assertRaises(scan.ScanError):
            scan.resolve_targets(manifest)

    def test_rejects_a_malformed_repository(self) -> None:
        broken = self.manifest(
            frontend={"repository": "CampusDesk Frontend", "digest": DIGEST_A}
        )

        with self.assertRaises(scan.ScanError):
            scan.resolve_targets(broken)


class DriftTests(unittest.TestCase):
    def test_classifies_every_state(self) -> None:
        self.assertEqual(scan.classify_drift(DIGEST_A, DIGEST_A), "current")
        self.assertEqual(scan.classify_drift(DIGEST_A, DIGEST_B), "stale")
        self.assertEqual(scan.classify_drift(DIGEST_A, ""), "unknown")
        self.assertEqual(scan.classify_drift("", DIGEST_B), "unpinned")

    def test_rejects_garbage(self) -> None:
        with self.assertRaises(scan.ScanError):
            scan.classify_drift("latest", DIGEST_B)
        with self.assertRaises(scan.ScanError):
            scan.classify_drift(DIGEST_A, "sha256:short")

    def test_cli_writes_github_output(self) -> None:
        directory = scratch_dir()
        self.addCleanup(lambda: shutil.rmtree(directory, True))
        output = os.path.join(directory, "output.txt")

        exit_code = scan.main(
            [
                "drift",
                "--tag",
                "nginx:alpine",
                "--pinned",
                DIGEST_A,
                "--current",
                DIGEST_B,
                "--github-output",
                output,
            ]
        )

        self.assertEqual(exit_code, 0)
        with open(output, encoding="utf-8") as handle:
            written = handle.read()

        self.assertIn("drift=stale", written)
        self.assertIn(f"pinned_digest={DIGEST_A}", written)
        self.assertIn(f"upstream_digest={DIGEST_B}", written)


class ReportModelTests(unittest.TestCase):
    def test_groups_findings_and_keeps_the_highest_severity(self) -> None:
        packages = load_packages(
            [
                ("CVE-1", "libxml2", "2.13.9-r3", "2.13.9-r4, 2.13.9-r5", "HIGH"),
                ("CVE-2", "libxml2", "2.13.9-r3", "2.13.9-r4", "CRITICAL"),
                ("CVE-3", "openssl", "3.0.1", "", "HIGH"),
            ]
        )

        self.assertEqual(sorted(packages), ["libxml2", "openssl"])
        self.assertEqual(packages["libxml2"].highest, "CRITICAL")
        self.assertEqual(packages["libxml2"].installed, ("2.13.9-r3",))
        self.assertEqual(packages["libxml2"].fixed, ("2.13.9-r4", "2.13.9-r5"))
        self.assertEqual(
            [finding.vuln_id for finding in packages["libxml2"].ordered()],
            ["CVE-2", "CVE-1"],
        )
        self.assertEqual(packages["openssl"].fixed, ())

    def test_subject_fingerprint_is_order_independent(self) -> None:
        first = load_packages([LIBXML, ("CVE-2", "busybox", "1", "2", "HIGH")])
        second = load_packages([("CVE-2", "busybox", "1", "2", "HIGH"), LIBXML])

        self.assertEqual(
            scan.subject_fingerprint(first), scan.subject_fingerprint(second)
        )

    def test_fingerprint_changes_with_the_installed_version(self) -> None:
        base = {"libxml2": scan.PackageState("libxml2", [scan.Finding("CVE-1", "libxml2", "1.0", ("2.0",), "HIGH", "", "")])}
        newer = {"libxml2": scan.PackageState("libxml2", [scan.Finding("CVE-1", "libxml2", "1.1", ("2.0",), "HIGH", "", "")])}

        self.assertNotEqual(
            scan.subject_fingerprint(base), scan.subject_fingerprint(newer)
        )

    def test_state_marker_round_trips(self) -> None:
        payload = scan.subject_payload(
            SUBJECT, "base", load_packages([LIBXML]), {"drift": "current"}
        )
        body = f"{scan.encode_state(payload)}\n\n## body"

        self.assertEqual(scan.decode_state(body), payload)

    def test_untrustworthy_reports_are_rejected(self) -> None:
        directory = scratch_dir()
        empty = write_json(directory, "empty.json", {"SchemaVersion": 2, "Results": None})
        no_results = write_json(directory, "none.json", {"SchemaVersion": 2})

        self.assertEqual(scan.load_findings(empty), [])

        with self.assertRaises(scan.ScanError):
            scan.load_findings(no_results)
        with self.assertRaises(scan.ScanError):
            scan.load_findings(os.path.join(directory, "missing.json"))


class BodyRenderingTests(unittest.TestCase):
    def packages(self):
        return load_packages([LIBXML, BUSYBOX])

    def base_context(self, drift="current", upstream=DIGEST_B):
        return {
            "base_image": "nginx:alpine",
            "dockerfile": "Frontend/Dockerfile",
            "pinned_digest": DIGEST_A,
            "upstream_digest": upstream,
            "drift": drift,
            "exposure": "Serves static assets and proxies /api.",
            "run_url": "https://github.com/o/r/actions/runs/1",
        }

    def body(self, kind="base", context=None) -> str:
        return scan.render_body(
            SUBJECT, kind, self.packages(), context or self.base_context(), NOW
        )

    def test_one_body_covers_every_package(self) -> None:
        body = self.body()

        self.assertTrue(body.startswith(scan.STATE_PREFIX))
        self.assertIn("## 2 HIGH findings across 2 packages in `base image nginx:alpine`", body)
        self.assertIn("| `libxml2` | HIGH | `2.13.9-r3` | `2.13.9-r5` | 1 |", body)
        self.assertIn("| `busybox` | HIGH | `1.37.0-r31` | `1.37.0-r32` | 1 |", body)
        self.assertIn("| `libxml2` | [CVE-2026-1](", body)
        self.assertIn("<summary>Advisory detail</summary>", body)
        self.assertIn("- Base drift: `current`", body)

    def test_current_pin_offers_a_package_pin_listing_every_fixed_package(self) -> None:
        body = self.body()

        self.assertIn(
            'RUN apk add --no-cache "busybox=1.37.0-r32" "libxml2=2.13.9-r5"', body
        )
        self.assertNotIn(f"FROM nginx:alpine@{DIGEST_B}", body)
        self.assertIn("Do **not** run `apk upgrade --no-cache`", body)

    def test_stale_pin_offers_the_digest_bump(self) -> None:
        body = self.body(context=self.base_context(drift="stale"))

        self.assertIn(f"FROM nginx:alpine@{DIGEST_B}", body)
        self.assertNotIn("RUN apk add --no-cache", body)

    def test_lockfile_body_names_the_ecosystem_command(self) -> None:
        npm = scan.render_body(
            "Frontend/package-lock.json",
            "lockfile",
            self.packages(),
            {"lockfile": "Frontend/package-lock.json", "ecosystem": "npm"},
            NOW,
        )
        composer = scan.render_body(
            "campusdesk/composer.lock",
            "lockfile",
            self.packages(),
            {"lockfile": "campusdesk/composer.lock", "ecosystem": "composer"},
            NOW,
        )

        self.assertIn("npm install busybox@1.37.0-r32 libxml2@2.13.9-r5", npm)
        self.assertIn("composer update busybox libxml2 --with-all-dependencies", composer)

    def test_change_comment_reports_new_packages_and_versions(self) -> None:
        previous_packages = load_packages(
            [("CVE-2026-1", "libxml2", "2.13.9-r2", "2.13.9-r5", "HIGH")]
        )
        previous = scan.subject_payload(
            SUBJECT, "base", previous_packages, self.base_context()
        )

        comment = scan.render_change_comment(
            SUBJECT, self.packages(), previous, NOW
        )

        self.assertIn("- Packages reported: 2 (was 1)", comment)
        self.assertIn("- New packages: `busybox`", comment)
        self.assertIn("- `libxml2`: installed `2.13.9-r2` → `2.13.9-r3`", comment)

    def test_clean_comment_is_about_the_subject(self) -> None:
        comment = scan.render_clean_comment(SUBJECT, NOW)

        self.assertIn("No CRITICAL or HIGH findings were reported for this subject", comment)

    def test_build_stage_and_superseded_comments_explain_themselves(self) -> None:
        build_stage = scan.render_build_stage_comment("base image node:26-alpine", NOW)
        superseded = scan.render_superseded_comment(
            SUBJECT, scan.subject_title(SUBJECT, "base"), NOW
        )

        self.assertIn("is a build stage", build_stage)
        self.assertIn("run summary only", build_stage)
        self.assertIn("tracked in one issue", superseded)


class FakeGh(scan.GhClient):
    """Records every issue operation instead of calling GitHub."""

    def __init__(self, issues=None):
        super().__init__(repo="o/r", dry_run=True)
        self.issues = [dict(issue) for issue in (issues or [])]
        self.created = []
        self.comments = []
        self.edits = []
        self.closed = []
        self.list_calls = 0

    def ensure_label(self, *args, **kwargs):
        return None

    def open_issues(self, label):
        self.list_calls += 1
        return [dict(issue) for issue in self.issues]

    def create(self, title, body, label):
        number = 100 + len(self.created)
        self.created.append({"title": title, "body": body, "label": label, "number": number})
        self.issues.append({"number": number, "title": title, "body": body, "url": ""})
        return number

    def comment(self, number, body):
        self.comments.append({"number": number, "body": body})

    def edit(self, number, body):
        self.edits.append({"number": number, "body": body})
        for issue in self.issues:
            if issue["number"] == number:
                issue["body"] = body

    def close(self, number, body):
        self.closed.append({"number": number, "body": body})


class ReconciliationTests(unittest.TestCase):
    def context(self, drift="stale"):
        return {
            "label": "security-scan",
            "base_image": "nginx:alpine",
            "dockerfile": "Frontend/Dockerfile",
            "drift": drift,
            "upstream_digest": DIGEST_B,
        }

    def legacy_title(self, package: str) -> str:
        return f"[security] {package} in {SUBJECT}"

    def test_first_run_creates_one_issue_for_the_subject(self) -> None:
        client = FakeGh()

        outcomes = scan.reconcile(
            client, SUBJECT, "base", load_packages([LIBXML, BUSYBOX]), self.context(), NOW, True
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["created"])
        self.assertEqual(len(client.created), 1)
        self.assertEqual(
            client.created[0]["title"],
            "[security] container findings in base image nginx:alpine",
        )
        self.assertEqual(client.created[0]["label"], "security-scan")
        self.assertIn("`libxml2`", client.created[0]["body"])
        self.assertIn("`busybox`", client.created[0]["body"])

    def test_second_run_with_the_same_findings_is_a_no_op(self) -> None:
        first = FakeGh()
        scan.reconcile(
            first, SUBJECT, "base", load_packages([LIBXML, BUSYBOX]), self.context(), NOW, True
        )

        second = FakeGh(first.issues)
        outcomes = scan.reconcile(
            second, SUBJECT, "base", load_packages([LIBXML, BUSYBOX]), self.context(), NOW, True
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["unchanged"])
        self.assertEqual(second.created, [])
        self.assertEqual(second.comments, [])
        self.assertEqual(second.edits, [])

    def test_context_only_change_refreshes_the_body_without_a_comment(self) -> None:
        first = FakeGh()
        scan.reconcile(
            first, SUBJECT, "base", load_packages([LIBXML]), self.context(), NOW, True
        )

        second = FakeGh(first.issues)
        outcomes = scan.reconcile(
            second,
            SUBJECT,
            "base",
            load_packages([LIBXML]),
            self.context(drift="current"),
            NOW,
            True,
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["refreshed"])
        self.assertEqual(second.comments, [])
        self.assertEqual(len(second.edits), 1)
        self.assertIn("Base drift: `current`", second.edits[0]["body"])

    def test_changed_findings_comment_and_refresh_the_body(self) -> None:
        first = FakeGh()
        scan.reconcile(
            first, SUBJECT, "base", load_packages([LIBXML]), self.context(), NOW, True
        )

        second = FakeGh(first.issues)
        outcomes = scan.reconcile(
            second,
            SUBJECT,
            "base",
            load_packages([LIBXML, BUSYBOX]),
            self.context(),
            NOW,
            True,
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["updated"])
        self.assertEqual(len(second.comments), 1)
        self.assertIn("New packages: `busybox`", second.comments[0]["body"])
        self.assertEqual(len(second.edits), 1)
        self.assertIn("`busybox`", second.edits[0]["body"])

    def test_state_without_a_context_hash_is_refreshed(self) -> None:
        packages = load_packages([LIBXML])
        payload = scan.subject_payload(SUBJECT, "base", packages, self.context())
        payload.pop("context")
        legacy_body = scan.encode_state(payload) + "\n\nold body"
        client = FakeGh(
            [
                {
                    "number": 7,
                    "title": scan.subject_title(SUBJECT, "base"),
                    "body": legacy_body,
                    "url": "",
                }
            ]
        )

        outcomes = scan.reconcile(client, SUBJECT, "base", packages, self.context(), NOW, True)

        self.assertEqual([outcome.action for outcome in outcomes], ["refreshed"])
        self.assertEqual(client.comments, [])
        self.assertEqual(len(client.edits), 1)

    def test_clean_scan_closes_the_subject_issue(self) -> None:
        client = FakeGh(
            [
                {
                    "number": 7,
                    "title": scan.subject_title(SUBJECT, "base"),
                    "body": "old",
                    "url": "",
                },
                {
                    "number": 8,
                    "title": "[security] container findings in campusdesk/frontend",
                    "body": "other subject",
                    "url": "",
                },
            ]
        )

        outcomes = scan.reconcile(client, SUBJECT, "base", {}, self.context(), NOW, True)

        self.assertEqual([outcome.action for outcome in outcomes], ["closed"])
        self.assertEqual([entry["number"] for entry in client.closed], [7])
        self.assertIn("No CRITICAL or HIGH findings", client.closed[0]["body"])

    def test_per_package_issues_are_retired_when_the_subject_issue_is_created(self) -> None:
        client = FakeGh(
            [
                {
                    "number": 7,
                    "title": self.legacy_title("libxml2"),
                    "body": "old",
                    "url": "",
                },
                {
                    "number": 9,
                    "title": self.legacy_title("busybox"),
                    "body": "old",
                    "url": "",
                },
            ]
        )

        outcomes = scan.reconcile(
            client, SUBJECT, "base", load_packages([LIBXML, BUSYBOX]), self.context(), NOW, True
        )

        self.assertEqual(
            [outcome.action for outcome in outcomes], ["created", "retired", "retired"]
        )
        self.assertEqual(len(client.created), 1)
        self.assertEqual([entry["number"] for entry in client.closed], [7, 9])
        self.assertIn("tracked in one issue", client.closed[0]["body"])

    def test_build_stage_subject_is_not_filed_and_retires_its_issues(self) -> None:
        client = FakeGh(
            [
                {
                    "number": 7,
                    "title": "[security] tar in base image node:26-alpine",
                    "body": "old",
                    "url": "",
                }
            ]
        )

        outcomes = scan.reconcile(
            client,
            "base image node:26-alpine",
            "base",
            load_packages([BUSYBOX]),
            self.context(),
            NOW,
            True,
            build_stage=True,
        )

        self.assertEqual(
            [outcome.action for outcome in outcomes],
            ["not filed (build stage)", "retired"],
        )
        self.assertEqual(client.created, [])
        self.assertEqual([entry["number"] for entry in client.closed], [7])
        self.assertIn("build stage", client.closed[0]["body"])

    def test_build_stage_never_files_even_when_clean(self) -> None:
        client = FakeGh()

        outcomes = scan.reconcile(
            client,
            "base image composer:2",
            "base",
            {},
            self.context(),
            NOW,
            True,
            build_stage=True,
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["not filed (build stage)"])
        self.assertEqual(client.created, [])
        self.assertEqual(client.closed, [])

    def test_reporting_disabled_lists_but_never_mutates(self) -> None:
        client = FakeGh(
            [
                {
                    "number": 7,
                    "title": scan.subject_title(SUBJECT, "base"),
                    "body": "old",
                    "url": "",
                }
            ]
        )

        outcomes = scan.reconcile(
            client, SUBJECT, "base", load_packages([LIBXML]), self.context(), NOW, False
        )

        self.assertEqual([outcome.action for outcome in outcomes], ["would update"])
        self.assertEqual(client.comments, [])
        self.assertEqual(client.edits, [])
        self.assertEqual(client.closed, [])
        self.assertEqual(client.created, [])
        self.assertEqual(client.list_calls, 1)


class GhClientTests(unittest.TestCase):
    """Exercises the real subprocess path with a stub in place of gh."""

    def setUp(self) -> None:
        self.directory = scratch_dir()
        self.addCleanup(lambda: shutil.rmtree(self.directory, True))
        self.log = os.path.join(self.directory, "log.jsonl")
        self.state = os.path.join(self.directory, "state.json")
        with open(self.state, "w", encoding="utf-8") as handle:
            json.dump(
                [
                    {
                        "number": 3,
                        "title": "[security] container findings in base image nginx:alpine",
                        "body": "old",
                        "url": "",
                    }
                ],
                handle,
            )

        self.stub = os.path.join(self.directory, "gh_stub.py")
        with open(self.stub, "w", encoding="utf-8") as handle:
            handle.write(
                textwrap.dedent(
                    """
                    import json, os, sys

                    arguments = sys.argv[1:]
                    body = None
                    if "--body-file" in arguments:
                        index = arguments.index("--body-file")
                        with open(arguments[index + 1], encoding="utf-8") as stream:
                            body = stream.read()

                    with open(os.environ["FAKE_GH_LOG"], "a", encoding="utf-8") as log:
                        log.write(json.dumps({"arguments": arguments, "body": body}) + "\\n")

                    if arguments[:2] == ["issue", "list"]:
                        with open(os.environ["FAKE_GH_STATE"], encoding="utf-8") as stream:
                            print(stream.read())
                    elif arguments[:2] == ["issue", "create"]:
                        print("https://github.com/o/r/issues/42")
                    """
                ).lstrip()
            )

        self.environment = {
            "FAKE_GH_LOG": self.log,
            "FAKE_GH_STATE": self.state,
        }
        self.saved = {key: os.environ.get(key) for key in self.environment}
        os.environ.update(self.environment)
        self.addCleanup(self.restore_environment)

    def restore_environment(self) -> None:
        for key, value in self.saved.items():
            if value is None:
                os.environ.pop(key, None)
            else:
                os.environ[key] = value

    def command(self) -> str:
        return f'"{sys.executable}" "{self.stub}"'

    def recorded(self):
        with open(self.log, encoding="utf-8") as handle:
            return [json.loads(line) for line in handle if line.strip()]

    def test_lists_issues_through_the_cli(self) -> None:
        client = scan.GhClient("o/r", gh_cmd=self.command())

        issues = client.open_issues("security-scan")

        self.assertEqual([issue["number"] for issue in issues], [3])
        self.assertEqual(self.recorded()[0]["arguments"][:2], ["issue", "list"])

    def test_create_passes_the_body_file_and_returns_the_number(self) -> None:
        client = scan.GhClient("o/r", gh_cmd=self.command())

        number = client.create("[security] x in y", "the body", "security-scan")

        self.assertEqual(number, 42)
        call = self.recorded()[0]
        self.assertEqual(call["body"], "the body")
        self.assertEqual(call["arguments"][:2], ["issue", "create"])

    def test_close_passes_the_explanation_as_a_comment(self) -> None:
        client = scan.GhClient("o/r", gh_cmd=self.command())

        client.close(7, "clean")

        arguments = self.recorded()[0]["arguments"]
        self.assertEqual(arguments[:2], ["issue", "close"])
        self.assertIn("--comment", arguments)
        self.assertNotIn("--body-file", arguments)

    def test_failure_is_reported_as_a_scan_error(self) -> None:
        client = scan.GhClient("o/r", gh_cmd=self.command())
        os.environ["FAKE_GH_LOG"] = os.path.join(self.directory, "missing", "log.jsonl")

        with self.assertRaises(scan.ScanError):
            client.open_issues("security-scan")


class ReportCommandTests(unittest.TestCase):
    def setUp(self) -> None:
        self.directory = scratch_dir()
        self.addCleanup(lambda: shutil.rmtree(self.directory, True))

        self.report = write_json(
            self.directory,
            "trivy.json",
            trivy_payload([LIBXML, BUSYBOX]),
        )
        self.context = write_json(
            self.directory,
            "context.json",
            {
                "base_image": "nginx:alpine",
                "dockerfile": "Frontend/Dockerfile",
                "drift": "stale",
                "upstream_digest": DIGEST_B,
            },
        )
        self.summary = os.path.join(self.directory, "summary.md")

    def invoke(self, *extra):
        return scan.main(
            [
                "report",
                "--subject",
                SUBJECT,
                "--kind",
                "base",
                "--input",
                self.report,
                "--context",
                self.context,
                "--repo",
                "o/r",
                "--summary",
                self.summary,
                *extra,
            ]
        )

    def test_dry_run_reports_without_touching_github(self) -> None:
        exit_code = self.invoke("--dry-run")

        self.assertEqual(exit_code, 0)
        with open(self.summary, encoding="utf-8") as handle:
            summary = handle.read()

        self.assertIn("Security scan — `base image nginx:alpine`", summary)
        self.assertIn("| `libxml2` | HIGH |", summary)
        self.assertIn("| `busybox` | HIGH |", summary)
        self.assertIn("Issue: created", summary)

    def test_no_report_issues_marks_the_summary(self) -> None:
        exit_code = self.invoke("--dry-run", "--no-report-issues")

        self.assertEqual(exit_code, 0)
        with open(self.summary, encoding="utf-8") as handle:
            summary = handle.read()

        self.assertIn("report_issues=false", summary)
        self.assertIn("would create", summary)

    def test_build_stage_reports_in_the_summary_only(self) -> None:
        exit_code = self.invoke("--dry-run", "--build-stage")

        self.assertEqual(exit_code, 0)
        with open(self.summary, encoding="utf-8") as handle:
            summary = handle.read()

        self.assertIn("Build stage: reported here only", summary)
        self.assertIn("not filed (build stage)", summary)

    def test_untrustworthy_input_fails_the_run(self) -> None:
        with open(self.report, "w", encoding="utf-8") as handle:
            json.dump({"SchemaVersion": 2}, handle)

        self.assertEqual(self.invoke("--dry-run"), 2)

    def test_clean_scan_renders_a_clean_summary(self) -> None:
        with open(self.report, "w", encoding="utf-8") as handle:
            json.dump({"SchemaVersion": 2, "Results": None}, handle)

        self.assertEqual(self.invoke("--dry-run"), 0)
        with open(self.summary, encoding="utf-8") as handle:
            self.assertIn("No CRITICAL or HIGH findings.", handle.read())


if __name__ == "__main__":
    unittest.main()
