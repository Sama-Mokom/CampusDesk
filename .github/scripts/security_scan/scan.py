#!/usr/bin/env python3
"""Helpers for the CampusDesk scheduled security scan.

The workflow (``.github/workflows/security-scan.yml``) keeps the AWS, Docker and
Trivy glue in bash and delegates every decision worth testing to this module:

``matrix``   derive the scanned base images from the Dockerfile ``FROM`` lines so
             the scan cannot drift out of step with the images that are built;
``resolve``  turn the deployed release manifest into scannable image references;
``drift``    decide whether a pinned base digest has moved upstream;
``report``   reconcile one Trivy report with the open GitHub issues.

Only the standard library is used: the scheduled job runs on a stock
``ubuntu-24.04`` runner, and the logic is exercised locally by
``tests/test_scan.py`` without Docker, AWS or Trivy.

Findings never fail the process. A non-zero exit means the inputs were
untrustworthy (a malformed report, an unparsable manifest, a failed ``gh``
call), which is an infrastructure problem rather than a vulnerability.
"""

from __future__ import annotations

import argparse
import base64
import binascii
import hashlib
import json
import os
import re
import shlex
import subprocess
import sys
import tempfile
from dataclasses import dataclass
from datetime import datetime, timezone
from typing import Any, Iterable, Sequence

DIGEST_RE = re.compile(r"sha256:[0-9a-f]{64}")
COMMIT_RE = re.compile(r"[0-9a-f]{40}")
REPOSITORY_RE = re.compile(r"[a-z0-9]+(?:[._/-][a-z0-9]+)*")

SEVERITY_RANK = {
    "CRITICAL": 4,
    "HIGH": 3,
    "MEDIUM": 2,
    "LOW": 1,
    "UNKNOWN": 0,
}

STATE_PREFIX = "<!-- campusdesk-scan-state:"
STATE_SUFFIX = " -->"

ISSUE_TITLE_PREFIX = "[security]"

FROM_RE = re.compile(
    r"FROM\s+(?:--platform=\S+\s+)?(?P<reference>\S+)"
    r"(?:\s+AS\s+(?P<alias>\S+))?",
    re.IGNORECASE,
)

STAGE_ALIAS_RE = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]*")

CONTEXT_LABELS = (
    ("artifact", "Artifact"),
    ("digest", "Digest"),
    ("release", "Release"),
    ("base_image", "Base image"),
    ("pinned_digest", "Pinned digest"),
    ("upstream_digest", "Upstream digest"),
    ("drift", "Base drift"),
)


class ScanError(RuntimeError):
    """An input or a GitHub call could not be trusted."""


# ---------------------------------------------------------------------------
# Base image matrix
# ---------------------------------------------------------------------------


def sanitize_name(value: str) -> str:
    """Return a job-name-safe identifier for an image reference."""

    name = re.sub(r"[^a-z0-9.]+", "-", value.lower()).strip("-.")
    return name or "image"


def parse_image_reference(reference: str) -> tuple[str, str | None]:
    """Split ``tag@digest`` into the tag reference and the optional digest."""

    tag, _, digest = reference.partition("@")
    return tag, (digest or None)


def dockerfile_images(path: str) -> list[dict[str, str | bool | None]]:
    """Return the external base images declared by one Dockerfile.

    Build-stage aliases (``FROM build``) are skipped: a reference without a tag
    or a registry path is a previous stage, not something to pull. The last
    external image in the file is the stage that becomes the image; every
    earlier one is a build stage whose packages never reach the artifact.
    """

    images: list[dict[str, str | bool | None]] = []

    with open(path, encoding="utf-8") as handle:
        for line in handle:
            match = FROM_RE.match(line.strip())
            if not match:
                continue

            reference = match.group("reference")
            tag, digest = parse_image_reference(reference)

            if tag.lower() == "scratch":
                continue

            if (
                digest is None
                and "/" not in tag
                and ":" not in tag
                and STAGE_ALIAS_RE.fullmatch(tag)
            ):
                # Previous build stage, not an image to pull.
                continue

            if digest is not None and not DIGEST_RE.fullmatch(digest):
                raise ScanError(
                    f"{path}: base image {reference!r} has a malformed digest."
                )

            images.append({"tag": tag, "pinned": digest, "source": path})

    for image in images:
        image["runtime"] = False

    if images:
        images[-1]["runtime"] = True

    return images


def build_matrix(dockerfiles: Iterable[str]) -> list[dict[str, str | bool | None]]:
    """Merge every Dockerfile into the base-image scan matrix.

    The matrix deliberately includes build-stage images: a compromised
    ``node`` or ``composer`` image still produces the published artifact, so it
    is worth scanning. It is not worth an issue, though, which is why each row
    records whether it is a build stage. One row per tag; the same tag pinned
    two different ways is an error, because it means the repository no longer
    has one answer for what that base is.
    """

    seen: dict[str, dict[str, str | bool | None]] = {}

    for path in dockerfiles:
        for image in dockerfile_images(path):
            tag = str(image["tag"])
            pinned = image["pinned"]
            existing = seen.get(tag)

            if existing is None:
                seen[tag] = image
                continue

            if existing["pinned"] != pinned:
                raise ScanError(
                    f"{tag!r} is pinned differently by {existing['source']} "
                    f"({existing['pinned'] or 'a tag'}) and {path} "
                    f"({pinned or 'a tag'}). Use one digest."
                )

            # The same tag can be a build stage in one file and the runtime in
            # another; runtime wins, because that is the stricter report.
            if image.get("runtime"):
                existing["runtime"] = True

    matrix = []
    for tag, image in seen.items():
        matrix.append(
            {
                "name": sanitize_name(tag),
                "tag": tag,
                # An empty string rather than null: the workflow feeds this list
                # straight into a job matrix, where null is not a valid value.
                "pinned": image["pinned"] or "",
                "dockerfile": image["source"],
                "subject": f"base image {tag}",
                "build_stage": not bool(image.get("runtime")),
            }
        )

    if not matrix:
        raise ScanError("No base images were found in the given Dockerfiles.")

    return matrix


# ---------------------------------------------------------------------------
# Published release resolution
# ---------------------------------------------------------------------------


def resolve_targets(manifest: dict[str, Any]) -> list[dict[str, str]]:
    """Turn a release manifest into the two scannable image targets.

    The manifest is what was actually published and deployed, so it is the
    authority for both repository and digest; nothing here guesses from tags.
    The Dockerfile is recorded alongside each role so the issue can name the
    file a digest bump belongs in.

    The registry host is deliberately **not** part of the result. It contains
    the AWS account id, which ``aws-actions/configure-aws-credentials``
    registers as a masked value, and GitHub silently drops a job output that
    contains one: ``Skip output 'targets' since it may contain secret.`` That
    left the ``published-images`` matrix with an empty string on the first real
    run. The matrix job builds the pull reference from repository variables
    instead, so nothing masked ever crosses an output boundary.
    """

    sha = str(manifest.get("sha") or "")
    if not COMMIT_RE.fullmatch(sha):
        raise ScanError("The release manifest does not contain a full commit SHA.")

    role_dockerfiles = {
        "backend": "campusdesk/Dockerfile",
        "frontend": "Frontend/Dockerfile",
    }

    targets: list[dict[str, str]] = []

    for role in ("backend", "frontend"):
        entry = manifest.get(role)
        if not isinstance(entry, dict):
            raise ScanError(f"The release manifest has no {role} entry.")

        repository = str(entry.get("repository") or "")
        digest = str(entry.get("digest") or "")

        if not REPOSITORY_RE.fullmatch(repository):
            raise ScanError(
                f"The release manifest's {role} repository {repository!r} is invalid."
            )

        if not DIGEST_RE.fullmatch(digest):
            raise ScanError(
                f"The release manifest's {role} digest is invalid; "
                "refusing to scan an unpinned image."
            )

        targets.append(
            {
                "name": role,
                "subject": f"campusdesk/{role}",
                "digest": digest,
                "repository": repository,
                "release": sha,
                "dockerfile": role_dockerfiles[role],
            }
        )

    return targets


# ---------------------------------------------------------------------------
# Base recovery drift
# ---------------------------------------------------------------------------


def classify_drift(pinned: str, current: str) -> str:
    """Compare the digest recorded in a Dockerfile with the tag's digest."""

    pinned = pinned.strip()
    current = current.strip()

    if not pinned:
        return "unpinned"

    if not DIGEST_RE.fullmatch(pinned):
        raise ScanError(f"Pinned digest {pinned!r} is malformed.")

    if not current:
        return "unknown"

    if not DIGEST_RE.fullmatch(current):
        raise ScanError(f"Upstream digest {current!r} is malformed.")

    return "current" if pinned == current else "stale"


# ---------------------------------------------------------------------------
# Trivy report model
# ---------------------------------------------------------------------------


@dataclass(frozen=True)
class Finding:
    """One vulnerability reported by Trivy."""

    vuln_id: str
    package: str
    installed: str
    fixed: tuple[str, ...]
    severity: str
    title: str
    url: str


@dataclass
class PackageState:
    """The findings for one package inside one scanned subject."""

    package: str
    findings: list[Finding]

    @property
    def installed(self) -> tuple[str, ...]:
        return tuple(
            sorted({finding.installed for finding in self.findings if finding.installed})
        )

    @property
    def fixed(self) -> tuple[str, ...]:
        versions: set[str] = set()
        for finding in self.findings:
            versions.update(finding.fixed)
        return tuple(sorted(versions))

    @property
    def counts(self) -> dict[str, int]:
        counts: dict[str, int] = {}
        for finding in self.findings:
            counts[finding.severity] = counts.get(finding.severity, 0) + 1
        return counts

    @property
    def highest(self) -> str:
        return max(
            (finding.severity for finding in self.findings),
            key=lambda severity: SEVERITY_RANK.get(severity, 0),
            default="UNKNOWN",
        )

    def ordered(self) -> list[Finding]:
        return sorted(
            self.findings,
            key=lambda finding: (
                -SEVERITY_RANK.get(finding.severity, 0),
                finding.vuln_id,
            ),
        )


def split_fixed_versions(value: Any) -> tuple[str, ...]:
    """Trivy lists the fixing releases in one comma-separated field."""

    if not value:
        return ()

    if isinstance(value, (list, tuple)):
        candidates = [str(item) for item in value]
    else:
        candidates = str(value).split(",")

    return tuple(
        sorted({candidate.strip() for candidate in candidates if candidate.strip()})
    )


def load_findings(path: str) -> list[Finding]:
    """Read a Trivy JSON report.

    A report that cannot be parsed, or that has no ``Results`` key, is treated
    as untrustworthy: closing issues because a scan half-failed would hide a
    live vulnerability, so the caller fails loudly instead.
    """

    try:
        with open(path, encoding="utf-8") as handle:
            payload = json.load(handle)
    except FileNotFoundError as error:
        raise ScanError(f"The Trivy report {path!r} does not exist.") from error
    except json.JSONDecodeError as error:
        raise ScanError(
            f"The Trivy report {path!r} is not valid JSON: {error}"
        ) from error

    if not isinstance(payload, dict) or "Results" not in payload:
        raise ScanError(
            f"The Trivy report {path!r} has no Results key; it was not produced by "
            "a completed scan."
        )

    findings: list[Finding] = []

    for result in payload.get("Results") or []:
        if not isinstance(result, dict):
            continue

        for vulnerability in result.get("Vulnerabilities") or []:
            if not isinstance(vulnerability, dict):
                continue

            package = str(vulnerability.get("PkgName") or "").strip()
            vuln_id = str(vulnerability.get("VulnerabilityID") or "").strip()

            if not package or not vuln_id:
                continue

            findings.append(
                Finding(
                    vuln_id=vuln_id,
                    package=package,
                    installed=str(vulnerability.get("InstalledVersion") or "").strip(),
                    fixed=split_fixed_versions(vulnerability.get("FixedVersion")),
                    severity=str(vulnerability.get("Severity") or "UNKNOWN")
                    .strip()
                    .upper(),
                    title=str(vulnerability.get("Title") or "").strip(),
                    url=str(vulnerability.get("PrimaryURL") or "").strip(),
                )
            )

    return findings


def group_by_package(findings: Iterable[Finding]) -> dict[str, PackageState]:
    grouped: dict[str, PackageState] = {}

    for finding in findings:
        state = grouped.get(finding.package)
        if state is None:
            state = PackageState(package=finding.package, findings=[])
            grouped[finding.package] = state
        state.findings.append(finding)

    return grouped


def subject_fingerprint(packages: dict[str, PackageState]) -> str:
    """A stable hash of every finding across the subject.

    One issue covers the whole subject, so the fingerprint covers the whole
    finding set: any package appearing, disappearing, changing version or
    changing severity is a change worth a comment.
    """

    lines = [
        "|".join(
            (
                state.package,
                finding.vuln_id,
                finding.installed,
                ",".join(finding.fixed),
                finding.severity,
            )
        )
        for state in packages.values()
        for finding in state.findings
    ]

    return hashlib.sha256("\n".join(sorted(lines)).encode("utf-8")).hexdigest()[:32]


CONTEXT_FINGERPRINT_KEYS = (
    "artifact",
    "digest",
    "release",
    "base_image",
    "pinned_digest",
    "upstream_digest",
    "drift",
    "dockerfile",
    "lockfile",
    "ecosystem",
    "exposure",
)


def context_fingerprint(context: dict[str, Any] | None) -> str:
    """A stable hash of the facts the body states about the scan itself.

    The finding fingerprint deliberately ignores these, so without a second
    hash a change in the pinned digest, the upstream digest or the drift would
    leave the body claiming something that is no longer true. ``run_url`` is
    excluded so a new run does not rewrite every open body.
    """

    payload = {
        key: str((context or {}).get(key) or "") for key in CONTEXT_FINGERPRINT_KEYS
    }
    encoded = json.dumps(payload, sort_keys=True, separators=(",", ":"))
    return hashlib.sha256(encoded.encode("utf-8")).hexdigest()[:32]


def subject_payload(
    subject: str,
    kind: str,
    packages: dict[str, PackageState],
    context: dict[str, Any],
) -> dict[str, Any]:
    return {
        "v": 2,
        "subject": subject,
        "kind": kind,
        "fingerprint": subject_fingerprint(packages),
        "context": context_fingerprint(context),
        "packages": [
            {
                "package": state.package,
                "findings": [
                    [
                        finding.vuln_id,
                        finding.severity,
                        finding.installed,
                        ",".join(finding.fixed),
                    ]
                    for finding in state.ordered()
                ],
            }
            for state in sorted(packages.values(), key=lambda item: item.package)
        ],
    }


def encode_state(state: dict[str, Any]) -> str:
    raw = json.dumps(state, sort_keys=True, separators=(",", ":")).encode("utf-8")
    encoded = base64.urlsafe_b64encode(raw).decode("ascii").rstrip("=")
    return f"{STATE_PREFIX}{encoded}{STATE_SUFFIX}"


def decode_state(body: str) -> dict[str, Any] | None:
    """Read the hidden state marker from an issue body.

    A hand-edited or truncated body simply means "no previous state": the next
    scan rewrites the body instead of guessing at a diff.
    """

    start = body.find(STATE_PREFIX)
    if start < 0:
        return None

    start += len(STATE_PREFIX)
    end = body.find(STATE_SUFFIX, start)
    if end < 0:
        return None

    encoded = body[start:end].strip()
    padding = "=" * (-len(encoded) % 4)

    try:
        decoded = base64.urlsafe_b64decode(encoded + padding).decode("utf-8")
        payload = json.loads(decoded)
    except (binascii.Error, UnicodeDecodeError, json.JSONDecodeError):
        return None

    return payload if isinstance(payload, dict) else None


# ---------------------------------------------------------------------------
# Rendering
# ---------------------------------------------------------------------------


def subject_title(subject: str, kind: str) -> str:
    """The single issue title for a subject.

    One issue per image or lockfile, not per package. A single Alpine advisory
    wave touches five packages across four images; per-package issues turn that
    into twenty notifications for three CVEs.
    """

    noun = "dependency" if kind == "lockfile" else "container"
    return f"{ISSUE_TITLE_PREFIX} {noun} findings in {subject}"


def belongs_to_subject(title: str, subject: str) -> bool:
    return title.startswith(f"{ISSUE_TITLE_PREFIX} ") and title.endswith(
        f" in {subject}"
    )


def format_versions(versions: Sequence[str], empty: str = "—") -> str:
    if not versions:
        return empty
    return ", ".join(f"`{version}`" for version in versions)


def summarise(text: str, limit: int = 90) -> str:
    """One table cell's worth of advisory title."""

    collapsed = " ".join(str(text or "").split())
    if not collapsed:
        return "—"
    if len(collapsed) <= limit:
        return collapsed
    return collapsed[: limit - 3].rstrip() + "..."


def context_lines(context: dict[str, Any]) -> list[str]:
    lines = []

    for key, label in CONTEXT_LABELS:
        value = str(context.get(key) or "").strip()
        if value:
            lines.append(f"- {label}: `{value}`")

    return lines


def packages_with_fix(packages: dict[str, PackageState]) -> list[PackageState]:
    return [
        state
        for state in sorted(packages.values(), key=lambda item: item.package)
        if state.fixed
    ]


def packages_without_fix(packages: dict[str, PackageState]) -> list[str]:
    return sorted(state.package for state in packages.values() if not state.fixed)


def unfixed_note(packages: dict[str, PackageState]) -> list[str]:
    names = packages_without_fix(packages)
    if not names:
        return []

    return [
        "",
        "No fixed version is published yet for "
        + ", ".join(f"`{name}`" for name in names)
        + "; those resolve when upstream republishes.",
    ]


def lockfile_remediation(
    packages: dict[str, PackageState], context: dict[str, Any]
) -> str:
    lockfile = str(context.get("lockfile") or "the lockfile")
    ecosystem = str(context.get("ecosystem") or "").lower()
    fixed = packages_with_fix(packages)

    if ecosystem == "npm":
        command = (
            "npm install " + " ".join(f"{state.package}@{state.fixed[0]}" for state in fixed)
            if fixed
            else "npm audit fix"
        )
        return "\n".join(
            (
                f"Bump the vulnerable packages in `{lockfile}` and commit the "
                "regenerated lockfile:",
                "",
                "```bash",
                "cd Frontend",
                command,
                "npm audit --audit-level=high",
                "```",
                *unfixed_note(packages),
                "",
                "Dependabot tracks the npm ecosystem for this repository and opens "
                "the same bumps weekly, so taking its pull request is the lower-risk "
                "path. The frontend image ships only `dist/`, which is why these "
                "packages never appear in an image scan.",
            )
        )

    command = (
        "composer update "
        + " ".join(state.package for state in fixed)
        + " --with-all-dependencies"
        if fixed
        else "composer update --with-all-dependencies"
    )
    return "\n".join(
        (
            f"Bump the vulnerable packages in `{lockfile}` and commit the "
            "regenerated lockfile:",
            "",
            "```bash",
            "cd campusdesk",
            command,
            "composer audit --locked",
            "```",
            *unfixed_note(packages),
            "",
            "Dependabot tracks the Composer ecosystem for this repository and opens "
            "the same bumps weekly; taking its pull request is the lower-risk path.",
        )
    )


def base_remediation(
    packages: dict[str, PackageState], context: dict[str, Any]
) -> str:
    base_image = str(context.get("base_image") or "the base image")
    dockerfile = str(context.get("dockerfile") or "the Dockerfile")
    drift = str(context.get("drift") or "unknown")
    upstream = str(context.get("upstream_digest") or "").strip()
    fixed = packages_with_fix(packages)

    lines = [f"Base image `{base_image}` in `{dockerfile}`.", ""]

    if drift == "stale" and upstream:
        lines.extend(
            (
                f"**Preferred:** a newer `{base_image}` exists. Bump the pin to the "
                "digest this scan resolved:",
                "",
                "```dockerfile",
                f"FROM {base_image}@{upstream}",
                "```",
                "",
                "Dependabot opens the same digest bump weekly for this directory. "
                "Rebuilding against the new base keeps the build deterministic and "
                "`verify-reproducibility` still holds.",
            )
        )
        return "\n".join(lines)

    if fixed:
        pins = " ".join(f'"{state.package}={state.fixed[0]}"' for state in fixed)
        lines.extend(
            (
                "**Preferred:** bump the base digest in "
                f"`{dockerfile}` once upstream republishes. "
                + (
                    "This scan resolved the tag to the same digest that is already "
                    "pinned, so there is no newer base to move to yet."
                    if drift == "current"
                    else "This scan could not confirm that the pin still matches the "
                    "upstream tag, so check the tag before assuming a bump is available."
                ),
                "",
                "**Until then:** pin the fixed packages in the layer that installs them:",
                "",
                "```dockerfile",
                f"RUN apk add --no-cache {pins}",
                "```",
                "",
                "For a Debian base use `apt-get install -y --no-install-recommends` "
                "with the same `package=version` pairs. The pins fail loudly when the "
                "repository prunes a revision instead of drifting silently.",
                "",
                "Do **not** run `apk upgrade --no-cache`: it makes the image depend on "
                "when it was built, which is what the digest pins exist to prevent, and "
                "`verify-reproducibility` would not catch the drift.",
                *unfixed_note(packages),
            )
        )
        return "\n".join(lines)

    lines.extend(
        (
            "No fixed version is published yet for any package this scan reports, so "
            "there is nothing to pin. This closes when upstream republishes the base.",
        )
    )
    return "\n".join(lines)


def image_remediation(
    packages: dict[str, PackageState], context: dict[str, Any]
) -> str:
    digest = str(context.get("digest") or "the deployed digest")
    release = str(context.get("release") or "")
    dockerfile = str(context.get("dockerfile") or "")
    fixed = packages_with_fix(packages)

    lines = [
        "This is the artifact that actually runs on staging, resolved from the "
        f"deployment record: `{digest}`" + (f" (release `{release}`)." if release else "."),
        "",
    ]

    if dockerfile:
        lines.extend(
            (
                f"1. Bump the base digest in `{dockerfile}` and merge it to "
                "`development`; Dependabot opens the same bump weekly.",
                "2. The release rebuild republishes both images under a new commit "
                "SHA and the release gate scans them again.",
                "3. Deploy, then confirm the next scheduled run reads the new digest "
                "from `/campusdesk/staging/last-deployed-sha`.",
            )
        )
    else:
        lines.extend(
            (
                "1. Bump the base digest used to build this image.",
                "2. Publish a new release; the release gate scans it again.",
                "3. Deploy, then confirm the next scheduled run reads the new digest.",
            )
        )

    if fixed:
        pairs = ", ".join(f"`{state.package}={state.fixed[0]}`" for state in fixed)
        lines.extend(
            (
                "",
                "If the registry has not republished the base yet, pin the fixed "
                f"packages in the Dockerfile ({pairs}) so the build fails loudly when "
                "a revision disappears.",
            )
        )

    lines.extend(unfixed_note(packages))
    return "\n".join(lines)


def plural(count: int, singular: str, plural_form: str | None = None) -> str:
    return singular if count == 1 else (plural_form or f"{singular}s")


def severity_counts(packages: dict[str, PackageState]) -> dict[str, int]:
    counts: dict[str, int] = {}
    for state in packages.values():
        for severity, count in state.counts.items():
            counts[severity] = counts.get(severity, 0) + count
    return counts


def severity_summary(packages: dict[str, PackageState]) -> str:
    return ", ".join(
        f"{severity} {count}"
        for severity, count in sorted(
            severity_counts(packages).items(),
            key=lambda item: -SEVERITY_RANK.get(item[0], 0),
        )
    )


def remediation_for(
    kind: str, packages: dict[str, PackageState], context: dict[str, Any]
) -> str:
    if kind == "base":
        return base_remediation(packages, context)
    if kind == "image":
        return image_remediation(packages, context)
    return lockfile_remediation(packages, context)


def render_body(
    subject: str,
    kind: str,
    packages: dict[str, PackageState],
    context: dict[str, Any],
    generated_at: datetime,
) -> str:
    """Render the single subject issue: one table, every package."""

    states = sorted(
        packages.values(),
        key=lambda item: (-SEVERITY_RANK.get(item.highest, 0), item.package),
    )
    total = sum(len(state.findings) for state in states)
    highest = max(
        (state.highest for state in states),
        key=lambda severity: SEVERITY_RANK.get(severity, 0),
        default="UNKNOWN",
    )

    summary_rows = []
    detail_rows = []
    for state in states:
        summary_rows.append(
            "| `{package}` | {highest} | {installed} | {fixed} | {count} |".format(
                package=state.package,
                highest=state.highest,
                installed=format_versions(state.installed),
                fixed=format_versions(state.fixed),
                count=len(state.findings),
            )
        )

        for finding in state.ordered():
            if finding.url.startswith("https://"):
                advisory = f"[{finding.vuln_id}]({finding.url})"
            else:
                advisory = finding.vuln_id

            detail_rows.append(
                "| `{package}` | {advisory} | {severity} | {installed} | {fixed} |".format(
                    package=state.package,
                    advisory=advisory,
                    severity=finding.severity,
                    installed=f"`{finding.installed}`" if finding.installed else "—",
                    fixed=format_versions(finding.fixed),
                )
            )

    exposure = str(context.get("exposure") or "").strip()
    run_url = str(context.get("run_url") or "").strip()
    metadata = context_lines(context)
    generated = generated_at.strftime("%Y-%m-%d %H:%M UTC")

    parts: list[str] = [
        encode_state(subject_payload(subject, kind, packages, context)),
        "",
        (
            f"## {total} {highest} {plural(total, 'finding')} across "
            f"{len(states)} {plural(len(states), 'package')} in `{subject}`"
        ),
        "",
    ]

    if metadata:
        parts.extend(metadata)
        parts.append("")

    parts.extend(
        (
            "- Packages: " + ", ".join(f"`{state.package}`" for state in states),
            f"- Severity: {severity_summary(packages)}",
            f"- Scanned: {generated}",
            "",
            "| Package | Highest | Installed | Fixed | Advisories |",
            "| --- | --- | --- | --- | --- |",
            *summary_rows,
            "",
            "<details>",
            "<summary>Advisory detail</summary>",
            "",
            "| Package | Advisory | Severity | Installed | Fixed |",
            "| --- | --- | --- | --- | --- |",
            *detail_rows,
            "",
            "</details>",
            "",
            "### Remediation",
            "",
            remediation_for(kind, packages, context),
        )
    )

    if exposure:
        parts.extend(("", "### Exposure", "", exposure))

    parts.extend(
        (
            "",
            "---",
            "",
            "Filed by the scheduled security scan "
            "(`.github/workflows/security-scan.yml`). One issue covers every "
            "package in this subject; it closes automatically when a scan reports "
            "no CRITICAL or HIGH findings for it.",
        )
    )

    if run_url.startswith("https://"):
        parts.extend(("", f"Last run: {run_url}"))

    parts.append("")
    return "\n".join(parts)


def render_change_comment(
    subject: str,
    packages: dict[str, PackageState],
    previous: dict[str, Any] | None,
    generated_at: datetime,
) -> str:
    """Describe what changed since the subject's body was last written."""

    current = {
        state.package: [
            [finding.vuln_id, finding.severity, finding.installed, ",".join(finding.fixed)]
            for finding in state.ordered()
        ]
        for state in packages.values()
    }

    previous_packages: dict[str, list[list[Any]]] = {}
    if previous:
        for entry in previous.get("packages") or []:
            if not isinstance(entry, dict) or not entry.get("package"):
                continue
            previous_packages[str(entry["package"])] = [
                row for row in entry.get("findings") or [] if isinstance(row, list)
            ]

    def advisory_ids(rows: Sequence[Sequence[Any]]) -> set[str]:
        return {str(row[0]) for row in rows if row}

    def column(rows: Sequence[Sequence[Any]], index: int) -> list[str]:
        return sorted(
            {str(row[index]) for row in rows if len(row) > index and str(row[index])}
        )

    def fixed_versions(rows: Sequence[Sequence[Any]]) -> list[str]:
        return sorted(
            {
                version.strip()
                for row in rows
                if len(row) > 3
                for version in str(row[3]).split(",")
                if version.strip()
            }
        )

    def highest(rows: Sequence[Sequence[Any]]) -> str:
        return max(
            (str(row[1]) for row in rows if len(row) > 1),
            key=lambda severity: SEVERITY_RANK.get(severity, 0),
            default="UNKNOWN",
        )

    current_ids = {vuln for rows in current.values() for vuln in advisory_ids(rows)}
    previous_ids = {vuln for rows in previous_packages.values() for vuln in advisory_ids(rows)}
    added = sorted(current_ids - previous_ids)
    resolved = sorted(previous_ids - current_ids)
    new_packages = sorted(set(current) - set(previous_packages))
    gone_packages = sorted(set(previous_packages) - set(current))

    changes = [
        f"- Packages reported: {len(current)} (was {len(previous_packages)})",
        f"- Advisories reported: {len(current_ids)} (was {len(previous_ids)})",
    ]

    if new_packages:
        changes.append(
            "- New packages: " + ", ".join(f"`{name}`" for name in new_packages)
        )
    if gone_packages:
        changes.append(
            "- Packages no longer reported: "
            + ", ".join(f"`{name}`" for name in gone_packages)
        )
    if added:
        changes.append("- New advisories: " + ", ".join(added))
    if resolved:
        changes.append("- Advisories no longer reported: " + ", ".join(resolved))

    for name in sorted(set(current) & set(previous_packages)):
        before, after = previous_packages[name], current[name]
        notes = []

        if column(before, 2) != column(after, 2):
            notes.append(
                "installed {} → {}".format(
                    format_versions(column(before, 2)), format_versions(column(after, 2))
                )
            )
        if fixed_versions(before) != fixed_versions(after):
            notes.append(
                "fixed {} → {}".format(
                    format_versions(fixed_versions(before)),
                    format_versions(fixed_versions(after)),
                )
            )
        if highest(before) != highest(after):
            notes.append(f"{highest(before)} → {highest(after)}")

        if not notes:
            package_added = sorted(advisory_ids(after) - advisory_ids(before))
            package_gone = sorted(advisory_ids(before) - advisory_ids(after))
            if package_added:
                notes.append("new " + ", ".join(package_added))
            elif package_gone:
                notes.append(", ".join(package_gone) + " resolved")

        if notes:
            changes.append(f"- `{name}`: " + "; ".join(notes))

    lines = [
        f"### Scan update — {generated_at.strftime('%Y-%m-%d %H:%M UTC')}",
        "",
        *changes,
        "",
        "The issue body has been refreshed with the current report.",
    ]
    return "\n".join(lines)


def render_clean_comment(subject: str, generated_at: datetime) -> str:
    return "\n".join(
        (
            "No CRITICAL or HIGH findings were reported for this subject in the "
            f"latest scan of `{subject}` "
            f"({generated_at.strftime('%Y-%m-%d %H:%M UTC')}).",
            "",
            "Closing automatically; a later scan files a new issue if findings "
            "return.",
        )
    )


def render_build_stage_comment(subject: str, generated_at: datetime) -> str:
    return "\n".join(
        (
            f"`{subject}` is a build stage: its packages never reach the published "
            "artifact, so its findings are reported in the run summary only and no "
            "longer open an issue.",
            "",
            "The scan still reports them in the job summary every run "
            f"({generated_at.strftime('%Y-%m-%d %H:%M UTC')}). Closing this issue so "
            "the security queue only carries artifacts that run.",
        )
    )


def render_superseded_comment(
    subject: str, title: str, generated_at: datetime
) -> str:
    return "\n".join(
        (
            f"Findings for this subject are now tracked in one issue: `{title}` "
            "(one report with the full package table).",
            "",
            "Closing this per-package issue so the subject has a single place to "
            f"look ({generated_at.strftime('%Y-%m-%d %H:%M UTC')}).",
        )
    )


def render_summary(
    subject: str,
    kind: str,
    packages: dict[str, PackageState],
    outcomes: Sequence["IssueOutcome"],
    context: dict[str, Any],
    generated_at: datetime,
    report_issues: bool,
    build_stage: bool,
) -> str:
    lines = [f"### Security scan — `{subject}` (`{kind}`)", ""]

    if build_stage:
        lines.extend(
            (
                "_Build stage: reported here only, because its packages never reach "
                "the published artifact._",
                "",
            )
        )

    metadata = context_lines(context)
    if metadata:
        lines.extend(metadata)
        lines.append("")

    if packages:
        lines.extend(
            (
                "| Package | Highest | Installed | Findings |",
                "| --- | --- | --- | --- |",
            )
        )
        for state in sorted(
            packages.values(),
            key=lambda item: (-SEVERITY_RANK.get(item.highest, 0), item.package),
        ):
            lines.append(
                "| `{package}` | {highest} | {installed} | {count} |".format(
                    package=state.package,
                    highest=state.highest,
                    installed=format_versions(state.installed),
                    count=len(state.findings),
                )
            )
    else:
        lines.append("No CRITICAL or HIGH findings.")

    if outcomes:
        main, *others = outcomes
        label = main.action + (f" `#{main.number}`" if main.number else "")
        lines.extend(("", f"- Issue: {label}"))
        if others:
            lines.append(
                "- Retired: "
                + ", ".join(f"`{entry.title}`" for entry in others)
            )

    if not report_issues:
        lines.extend(
            (
                "",
                "_Issue reporting was disabled for this run (`report_issues=false`); "
                "the table above is the report._",
            )
        )

    lines.append("")
    return "\n".join(lines)


# ---------------------------------------------------------------------------
# GitHub issue reconciliation
# ---------------------------------------------------------------------------


@dataclass
class IssueOutcome:
    """What happened to the subject's issue in this run."""

    action: str
    title: str = ""
    number: int | None = None


class GhClient:
    """Thin, testable wrapper around the ``gh`` CLI."""

    def __init__(
        self,
        repo: str,
        gh_cmd: str = "gh",
        dry_run: bool = False,
        verbose: bool = False,
    ) -> None:
        self.repo = repo
        self.command = shlex.split(gh_cmd) or ["gh"]
        self.dry_run = dry_run
        self.verbose = verbose

    # -- internals ---------------------------------------------------------

    def _run(self, arguments: Sequence[str], body: str | None = None) -> str:
        command = [*self.command, *arguments]

        if self.dry_run:
            print(f"::notice::dry run: {' '.join(command)}")
            return ""

        if self.verbose:
            print(f"+ {' '.join(command)}", file=sys.stderr)

        body_file = None
        try:
            if body is not None:
                with tempfile.NamedTemporaryFile(
                    "w", encoding="utf-8", suffix=".md", delete=False
                ) as handle:
                    handle.write(body)
                    body_file = handle.name
                command = [*command, "--body-file", body_file]

            completed = subprocess.run(
                command,
                capture_output=True,
                text=True,
                check=False,
            )
        finally:
            if body_file and os.path.exists(body_file):
                os.unlink(body_file)

        if completed.returncode != 0:
            raise ScanError(
                "gh {} failed (exit {}): {}".format(
                    arguments[0] if arguments else "command",
                    completed.returncode,
                    (completed.stderr or completed.stdout).strip()[:2000],
                )
            )

        return completed.stdout.strip()

    # -- operations --------------------------------------------------------

    def ensure_label(
        self, label: str, description: str, color: str = "FBCA04"
    ) -> None:
        """Create the label if it is missing; never fail the scan over it."""

        if self.dry_run:
            return

        completed = subprocess.run(
            [
                *self.command,
                "label",
                "create",
                label,
                "--repo",
                self.repo,
                "--description",
                description,
                "--color",
                color,
                "--force",
            ],
            capture_output=True,
            text=True,
            check=False,
        )

        if completed.returncode != 0 and self.verbose:
            print(
                "note: could not create label {}: {}".format(
                    label, (completed.stderr or "").strip()
                ),
                file=sys.stderr,
            )

    def open_issues(self, label: str) -> list[dict[str, Any]]:
        output = self._run(
            [
                "issue",
                "list",
                "--repo",
                self.repo,
                "--label",
                label,
                "--state",
                "open",
                "--limit",
                "300",
                "--json",
                "number,title,body,url",
            ]
        )

        if not output:
            return []

        try:
            issues = json.loads(output)
        except json.JSONDecodeError as error:
            raise ScanError(f"gh issue list returned invalid JSON: {error}") from error

        if not isinstance(issues, list):
            raise ScanError("gh issue list returned an unexpected payload.")

        return [issue for issue in issues if isinstance(issue, dict)]

    def create(self, title: str, body: str, label: str) -> int | None:
        output = self._run(
            [
                "issue",
                "create",
                "--repo",
                self.repo,
                "--title",
                title,
                "--label",
                label,
            ],
            body=body,
        )

        match = re.search(r"/issues/(\d+)\s*$", output)
        return int(match.group(1)) if match else None

    def comment(self, number: int, body: str) -> None:
        self._run(["issue", "comment", str(number), "--repo", self.repo], body=body)

    def edit(self, number: int, body: str) -> None:
        self._run(["issue", "edit", str(number), "--repo", self.repo], body=body)

    def close(self, number: int, body: str) -> None:
        # ``gh issue close`` takes the explanation as --comment, not a body file.
        self._run(
            [
                "issue",
                "close",
                str(number),
                "--repo",
                self.repo,
                "--comment",
                body,
            ]
        )


def reconcile(
    client: GhClient,
    subject: str,
    kind: str,
    packages: dict[str, PackageState],
    context: dict[str, Any],
    generated_at: datetime,
    report_issues: bool,
    build_stage: bool = False,
) -> list[IssueOutcome]:
    """Create, refresh or close the single issue for a subject.

    The rules are the ones in ``Docs/SECURITY.md``: one issue per image or
    lockfile, a comment only when the finding set changes, a silent body
    refresh when only the context moved, and an automatic close when the
    subject comes back clean. Build-stage subjects are reported in the run
    summary only, and any issue they already have is retired.
    """

    label = str(context.get("label") or "security-scan")
    title = subject_title(subject, kind)
    subject_issues = [
        issue
        for issue in client.open_issues(label)
        if belongs_to_subject(str(issue.get("title") or ""), subject)
    ]
    target = next(
        (
            issue
            for issue in subject_issues
            if str(issue.get("title") or "") == title
        ),
        None,
    )
    legacy = [issue for issue in subject_issues if issue is not target]
    outcomes: list[IssueOutcome] = []

    if build_stage:
        outcomes.append(IssueOutcome("not filed (build stage)"))
        for issue in subject_issues:
            number = int(issue.get("number"))
            if report_issues:
                client.close(number, render_build_stage_comment(subject, generated_at))
            action = "retired" if report_issues else "would retire"
            outcomes.append(
                IssueOutcome(action, str(issue.get("title") or ""), number)
            )
            print(f"{action}: {issue.get('title')} (#{number})")
        print(f"not filed: {subject} (build stage)")
        return outcomes

    if not packages:
        for issue in subject_issues:
            number = int(issue.get("number"))
            if report_issues:
                client.close(number, render_clean_comment(subject, generated_at))
        number = int(target["number"]) if target else None
        action = "closed" if report_issues else "would close"
        outcomes.append(IssueOutcome(action, title, number))
        print(f"{action}: {title}" + (f" (#{number})" if number else ""))
        return outcomes

    body = render_body(subject, kind, packages, context, generated_at)

    if target is None:
        number = client.create(title, body, label) if report_issues else None
        action = "created" if report_issues else "would create"
        outcomes.append(IssueOutcome(action, title, number))
        print(f"{action}: {title}" + (f" (#{number})" if number else ""))
    else:
        number = int(target.get("number"))
        previous = decode_state(str(target.get("body") or ""))
        same_findings = previous is not None and previous.get(
            "fingerprint"
        ) == subject_fingerprint(packages)
        same_context = previous is not None and previous.get(
            "context"
        ) == context_fingerprint(context)

        if same_findings and same_context:
            action = "unchanged"
        elif same_findings:
            # Only a fact the body states moved (pin, upstream digest, drift).
            # Keep the body truthful without adding a comment.
            if report_issues:
                client.edit(number, body)
            action = "refreshed" if report_issues else "would refresh"
        else:
            if report_issues:
                client.comment(
                    number,
                    render_change_comment(subject, packages, previous, generated_at),
                )
                client.edit(number, body)
            action = "updated" if report_issues else "would update"

        outcomes.append(IssueOutcome(action, title, number))
        print(f"{action}: {title} (#{number})")

    for issue in legacy:
        number = int(issue.get("number"))
        if report_issues:
            client.close(
                number, render_superseded_comment(subject, title, generated_at)
            )
        action = "retired" if report_issues else "would retire"
        outcomes.append(
            IssueOutcome(action, str(issue.get("title") or ""), number)
        )
        print(f"{action}: {issue.get('title')} (#{number})")

    return outcomes

# ---------------------------------------------------------------------------
# Command line
# ---------------------------------------------------------------------------


def write_github_output(path: str | None, values: dict[str, str]) -> None:
    if not path:
        return

    with open(path, "a", encoding="utf-8") as handle:
        for key, value in values.items():
            handle.write(f"{key}={value}\n")


def command_matrix(arguments: argparse.Namespace) -> int:
    matrix = build_matrix(arguments.dockerfile)
    payload = json.dumps(matrix, separators=(",", ":"))

    if arguments.output:
        with open(arguments.output, "w", encoding="utf-8") as handle:
            handle.write(payload + "\n")

    print(payload)
    return 0


def command_resolve(arguments: argparse.Namespace) -> int:
    with open(arguments.manifest, encoding="utf-8") as handle:
        manifest = json.load(handle)

    if not isinstance(manifest, dict):
        raise ScanError("The release manifest is not a JSON object.")

    targets = resolve_targets(manifest)
    print(json.dumps(targets, separators=(",", ":")))
    return 0


def command_drift(arguments: argparse.Namespace) -> int:
    state = classify_drift(arguments.pinned, arguments.current)

    pinned = arguments.pinned.strip()
    current = arguments.current.strip()

    messages = {
        "current": f"{arguments.tag}: the pinned digest is still the upstream digest.",
        "stale": (
            f"{arguments.tag}: the pin has moved upstream "
            f"({pinned or 'unpinned'} -> {current})."
        ),
        "unknown": (
            f"{arguments.tag}: the upstream digest could not be resolved; "
            "drift is unknown."
        ),
        "unpinned": f"{arguments.tag}: the Dockerfile does not pin a digest.",
    }
    print(messages[state])

    write_github_output(
        arguments.github_output,
        {
            "drift": state,
            "pinned_digest": pinned,
            "upstream_digest": current,
        },
    )
    return 0


def command_report(arguments: argparse.Namespace) -> int:
    with open(arguments.context, encoding="utf-8") as handle:
        context = json.load(handle)

    if not isinstance(context, dict):
        raise ScanError("The scan context is not a JSON object.")

    context.setdefault("label", arguments.label)

    generated_at = datetime.now(timezone.utc)
    packages = group_by_package(load_findings(arguments.input))

    client = GhClient(
        repo=arguments.repo,
        gh_cmd=arguments.gh_cmd,
        dry_run=arguments.dry_run,
        verbose=arguments.verbose,
    )

    if arguments.report_issues:
        client.ensure_label(
            arguments.label,
            "Automated container and dependency vulnerability scan findings",
        )

    outcomes = reconcile(
        client=client,
        subject=arguments.subject,
        kind=arguments.kind,
        packages=packages,
        context=context,
        generated_at=generated_at,
        report_issues=arguments.report_issues,
        build_stage=arguments.build_stage,
    )

    summary = render_summary(
        subject=arguments.subject,
        kind=arguments.kind,
        packages=packages,
        outcomes=outcomes,
        context=context,
        generated_at=generated_at,
        report_issues=arguments.report_issues,
        build_stage=arguments.build_stage,
    )

    if arguments.summary:
        with open(arguments.summary, "a", encoding="utf-8") as handle:
            handle.write(summary)
    else:
        print(summary)

    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="scan.py",
        description="Helpers for the CampusDesk scheduled security scan.",
    )
    subparsers = parser.add_subparsers(dest="command", required=True)

    matrix = subparsers.add_parser("matrix", help="derive the base-image scan matrix")
    matrix.add_argument("--dockerfile", action="append", required=True)
    matrix.add_argument("--output", help="also write the JSON matrix to this file")
    matrix.set_defaults(handler=command_matrix)

    resolve = subparsers.add_parser(
        "resolve", help="resolve a release manifest into images"
    )
    resolve.add_argument("--manifest", required=True)
    resolve.set_defaults(handler=command_resolve)

    drift = subparsers.add_parser(
        "drift", help="compare a pinned digest with upstream"
    )
    drift.add_argument("--tag", required=True)
    drift.add_argument("--pinned", default="")
    drift.add_argument("--current", default="")
    drift.add_argument("--github-output")
    drift.set_defaults(handler=command_drift)

    report = subparsers.add_parser(
        "report", help="reconcile a Trivy report with issues"
    )
    report.add_argument("--subject", required=True)
    report.add_argument("--kind", choices=("image", "base", "lockfile"), required=True)
    report.add_argument("--input", required=True)
    report.add_argument("--context", required=True)
    report.add_argument("--repo", required=True)
    report.add_argument("--label", default="security-scan")
    report.add_argument("--summary")
    report.add_argument("--gh-cmd", default=os.environ.get("GH_BIN", "gh"))
    report.add_argument("--dry-run", action="store_true")
    report.add_argument("--verbose", action="store_true")
    report.add_argument("--report-issues", dest="report_issues", action="store_true")
    report.add_argument("--no-report-issues", dest="report_issues", action="store_false")
    report.add_argument(
        "--build-stage",
        action="store_true",
        help="report in the summary only and retire any issue for the subject",
    )
    report.set_defaults(report_issues=True, handler=command_report)

    return parser


def main(argv: Sequence[str] | None = None) -> int:
    parser = build_parser()
    arguments = parser.parse_args(argv)

    try:
        return int(arguments.handler(arguments))
    except ScanError as error:
        print(f"security scan: {error}", file=sys.stderr)
        return 2
    except (OSError, json.JSONDecodeError) as error:
        print(f"security scan: {error}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    raise SystemExit(main())
