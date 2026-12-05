# CampusDesk CI/CD and Operations Status

**Last reviewed:** 4 December 2026

This file is the entry point for the CampusDesk CI/CD work. Detailed implementation records live under `Docs/`.

The remediation plan is the [CI/CD Hardening Plan](Docs/CI_CD_HARDENING_PLAN.md): it records the five defects found during the November 2026 staging investigation (ancestor-only release validation, duplicated build recipes, no build-once promotion, the hardcoded Reverb key, and release observability) and the phased, testable plan that fixed them. All five phases are complete.

Phase 1's release-selection design — release manifests, normal/idempotent/rollback rules, the IAM split, and the PR sequence — is in [Phase 1 design records](Docs/CI_CD_HARDENING_PLAN.md#phase-1-design--release-selection-guard).

Phase 2's one-build-recipe design is in [Phase 2 design records](Docs/CI_CD_HARDENING_PLAN.md#phase-2-design--one-build-recipe). Both the PR validation path and the development publication path call the same reusable workflow, [build-images.yml](.github/workflows/build-images.yml).

Phase 3's reproducible-build design is in [Phase 3 design records](Docs/CI_CD_HARDENING_PLAN.md#phase-3-design--reproducible-release-builds). Base images are pinned by digest, release images carry provenance and SBOM, and a separate dispatch verifies application-file reproducibility.

Phase 4's runtime Reverb design is in [Phase 4 design records](Docs/CI_CD_HARDENING_PLAN.md#phase-4-design--runtime-reverb-configuration). The frontend image is key-free; an Nginx entrypoint writes `/config.js` from the container environment. Key rotation recreates the containers without rebuilding the image.

Phase 5's end-to-end release verification design is in [Phase 5 design records](Docs/CI_CD_HARDENING_PLAN.md#phase-5-design--end-to-end-release-verification). The backend bakes its build SHA and commit time; `/api/version`, the SPA meta, and `config.js` expose the same identity; the host verifies them before recording the deployment. A separate Trivy job scans the published images before the release manifest. Phase 5 is closed.

## Workflow inventory

| Workflow | Trigger | Role |
| --- | --- | --- |
| [ci.yml](.github/workflows/ci.yml) | pull request or push to `development`; dispatch | Runs the backend, frontend, staging-Compose, and scan-helper jobs, then either validates (and scans) PR images or publishes release images, scans the release digests, and writes the release manifest. |
| [build-images.yml](.github/workflows/build-images.yml) | `workflow_call` only | The single image recipe: build, smoke-test, optional Trivy scan, optional ECR publication, digest output, optional reproducibility file hashes. |
| [deploy-staging.yml](.github/workflows/deploy-staging.yml) | `workflow_dispatch` on `development`, behind the protected `staging` environment | Validates the release against the manifest and ECR, selects normal/idempotent/rollback, sends the restricted SSM command for the exact digests, waits, and verifies the record. |
| [security-scan.yml](.github/workflows/security-scan.yml) | daily schedule and dispatch | Scans the deployed digests, pinned base tags, and lockfiles; files and refreshes subject-level issues; never fails on findings. |
| [verify-reproducibility.yml](.github/workflows/verify-reproducibility.yml) | dispatch | Builds the same commit twice cold and compares the application file hashes. |

## Image publication model

Pull-request runs build both images to validate the Dockerfiles and scan them with Trivy, so a CRITICAL/HIGH base-image finding fails the pull request; those images are never published. A push to `development`, including a merged pull request, runs the publish jobs, which build and push the release images tagged with the pushed commit SHA. Release images are built from digest-pinned bases and carry build provenance (with build arguments and materials) and an SBOM. Deployment resolves those tags to immutable digests. The hardening plan records how this model was tightened.

### Model A: build once per development commit

- The release identity is the `development` commit SHA.
- A pull request build validates the recipe, scans the built images, and never publishes.
- A `development` push builds that commit once, publishes the images with provenance and SBOM, and writes the release manifest.
- Deployments consume the manifest and pull the recorded digests; they never rebuild.
- A PR merge ref and its merge commit are different SHAs by design; the recipe is identical.

### Runtime Reverb configuration

The frontend image contains no Reverb key. The Nginx entrypoint writes `/usr/share/nginx/html/config.js` from the container's `REVERB_APP_KEY`; `index.html` loads it before the app bundle, and `config.js` is served with `Cache-Control: no-store`. The host `/opt/campusdesk/.env.staging` is the single source for the frontend, backend, Reverb, and workers. Rotating the key requires recreating those containers, not rebuilding the image.

### Release verification and scan

The backend image bakes `APP_BUILD_SHA` and the commit-timestamp `APP_BUILD_TIME`; `GET /api/version` returns both. The frontend bakes its build SHA into `meta[name="app-build"]` and `config.js` (`buildSha`). The host deploy script compares all three with `RELEASE_SHA` and writes the verified identity to `release.json`. The deployment summary uses only verified step and host outputs. A separate Trivy `scan-release` job gates the release manifest on CRITICAL/HIGH findings, uploads `release-scan-<sha>`, records `scan.status` in the manifest, and the host records `scan_status`; pre-scan releases are treated as `not-recorded` for rollback. Since 3 December 2026 the same Trivy gate also runs on pull-request image builds, so a base-image finding fails the pull request before merge. The gate blocked `a211508`; the remediated `67ea352` passed and was deployed on 26 November 2026. Staging has since deployed `6de2f36` (30 November 2026) and the current release `4bd4f26` (3 December 2026), both through the same manifest/digest path. Phase 5 is closed.

Deployments now require a published release manifest. A normal deployment must use the current `development` tip and the latest published release; re-deploying the current release is idempotent; a rollback requires `allow_previous_release` plus a reason and a target older than the deployed release. The operator procedure is in the handoff guide.

### Scheduled vulnerability scan

[security-scan.yml](.github/workflows/security-scan.yml) runs daily and on dispatch, deliberately outside the release path. The release gate answers "is this artifact acceptable to publish?"; the schedule answers "what changed upstream since we last built?". It scans three surfaces — the digests recorded by the last successful deployment, the upstream base tags derived from both Dockerfiles, and the npm and Composer lockfiles — and files one GitHub issue per subject (an image digest, a base tag, or a lockfile) with a table of every package: it creates the issue when absent, rewrites the body when only the stated context changes, comments when the findings change, and closes it when the subject comes back clean. Build-stage subjects are reported in the run summary only, and any issue they already had is retired. It never fails on findings; a red run means the scan could not run. The design, the issue rules and the operator notes are in [SECURITY.md](Docs/SECURITY.md#container-and-dependency-vulnerability-scanning); the decision is [ADR-18](Docs/DECISIONS.md#adr-18-scheduled-vulnerability-scanning-reports-through-issues-not-the-release-gate).

## Current status

- [x] Repair and verify existing backend and frontend quality gates.
- [x] Dockerize the Laravel backend.
- [x] Dockerize the Vue frontend with an Nginx runtime.
- [x] Run MySQL, Laravel, the default and realtime queue workers, the Reverb server, the scheduler, and the frontend with Docker Compose.
- [x] Verify health checks, queue execution, private attachment persistence, database persistence, and same-origin API proxying.
- [x] Establish the GitHub Actions execution model for quality gates, image publication, and controlled deployment.
- [x] Add continuous integration for backend and frontend checks.
- [x] Build images in CI after the quality gates pass.
- [x] Publish commit-SHA-tagged images to immutable Amazon ECR repositories through GitHub OIDC.
- [x] Deploy digest-pinned images to an Ubuntu 24.04 AMD64 EC2 instance.
- [x] Run migrations and the full demonstration seed explicitly.
- [x] Create and verify student and Super Admin access.
- [x] Restrict the staging frontend to EC2 loopback and reach it through a loopback port forward (Session Manager, with source-restricted SSH as the rollback path).
- [x] Add a protected, manually approved deployment workflow using GitHub OIDC and a restricted SSM document.
- [x] Verify deployment locking, exact digest resolution, migration execution, health checks, and the idempotent no-op path.
- [x] Initialize the private attachment volume before application startup and reject failed storage writes without persisting corrupt records.
- [x] Functionally verify the full request lifecycle and authenticated attachment upload/download in staging.
- [x] Provision encrypted, versioned off-host recovery storage and least-privilege runtime access.
- [x] Automate twice-daily coherent database/attachment recovery capture with upload/download verification.
- [x] Complete an isolated database, attachment, and captured-backend-image restore test.
- [x] Enable 15-minute freshness monitoring and verify the missing-heartbeat CloudWatch alarm returns to `OK`.
- [x] Verify the first unattended systemd timer-triggered backup cycle.
- [x] Deploy permanent account disablement and remediate every staging account still matching the known demonstration password.
- [x] Verify retained-role access, a zero-result follow-up scan, application health, and a post-remediation off-site capture and isolated restore.
- [x] Add the scheduled container and dependency vulnerability scan, with subject-level GitHub issues as its alert channel.
- [x] Run the image vulnerability gate on pull-request builds so base findings fail before merge.
- [ ] Add DNS and HTTPS before controlled public staging access.

## Comprehensive implementation and operations guide

Read the consolidated [CI/CD Comprehensive Implementation and Operations Guide](Docs/CI_CD_SESSION_2_HANDOFF.md) for:

- the verified local Docker architecture, files, service boundaries, and operating commands;
- local environment, networking, persistence, queue, upload-limit, health-check, and shutdown behavior;
- local and staging verification evidence and troubleshooting history;
- the current GitHub Actions workflow and event behavior;
- GitHub OIDC, least-privilege IAM, and ECR configuration;
- the EC2 architecture and security boundary;
- digest-pinned Compose deployment and operating commands;
- the protected GitHub `staging` environment, dedicated deployment role, restricted SSM document, and fixed host script;
- migrations, one-time seeding, and manual Super Admin creation;
- attachment-volume initialization, storage failure handling, authorization hardening, and staging verification;
- every significant deployment failure and its resolution; and
- recovery infrastructure, scheduled capture, isolated restore, freshness monitoring, and first unattended-cycle evidence;
- current limitations and prioritized continuation work.

## End-to-end direction

```mermaid
flowchart LR
    A[Developer pushes code] --> B[GitHub Actions runner]
    B --> C[Backend and frontend quality gates]
    C --> D[Build immutable images]
    D --> E[Publish images to Amazon ECR]
    E --> F[Manual dispatch and staging approval]
    F --> S[Restricted SSM deployment]
    S --> G[Ubuntu EC2 pulls exact digests]
    G --> H[Frontend Nginx]
    H --> I[Laravel API]
    I --> J[(MySQL)]
    K[Laravel worker] --> J
```

## Current staging architecture

```mermaid
flowchart LR
    Browser -->|"Loopback tunnel localhost:18080"| Web[Frontend: Nginx and Vue]
    Web -->|/api| API[Laravel: PHP and Apache]
    Web -->|"/app WebSocket proxy"| Reverb[Reverb server: 8085]
    API -->|broadcast events| Reverb
    API --> DB[(MySQL)]
    Worker[Default queue worker] --> DB
    Realtime[Realtime queue worker] --> DB
    Scheduler[Scheduler] --> DB
    API --> Uploads[(Private attachment volume)]
    Worker --> Uploads
    Realtime --> Uploads
    Init[One-shot attachments initializer] --> Uploads
    DB --> Data[(Named database volume)]
```

## Next operational milestone

The controlled deployment, credential remediation, and recovery workflows are implemented and verified. The next milestone is public-access readiness and continued operational assurance:

1. keep deployed image digests, backup IDs, and restore evidence in the approved operational record;
2. continue periodic isolated restore drills and investigate every backup/monitor service failure;
3. repeat credential remediation after any future full demonstration seed or pre-remediation restore;
4. triage the scheduled vulnerability scan's issues on the cadence recorded in [SECURITY.md](Docs/SECURITY.md#cadence-options-and-failure-semantics) and keep the base-image pins current;
5. complete the gated SSH-removal decision now that Session Manager shell and port-forward access are validated; and
6. add stable DNS and HTTPS before controlled public access.

Pushes to `development` publish immutable images automatically. EC2 deployment remains deliberately manual-triggered and approval-gated, and the application remains private behind a loopback port forward (Session Manager, or source-restricted SSH as the rollback path). Repository changes to `compose.staging.yaml` or the fixed host deployment script require a separate reviewed host update.
