# Statement of Intent — Pickup Receipts

**Status:** Confirmed; implemented 28 November 2026; re-verified against the shipped code 4 December 2026
**Confirmed:** 27 November 2026
**Feature owner:** Nkeng Sama Mokom
**Downstream spec:** [SPEC_PICKUP_RECEIPTS.md](../SPEC_PICKUP_RECEIPTS.md)

This document records *what the feature is for* and *what was decided during the
requirements interview*. It is the source of truth for the spec. If a later decision
contradicts it, update this file first.

## Outcome

Every request that reaches `ready` produces a receipt that is the only means by which its
document can be collected. A staff-recorded handover is the only path to `collected`, and
every release is attributable to a staff member, a request, and a timestamp.

## User

- **Students** download, print, and present the receipt.
- **Pickup-office staff** type the receipt code, see the full identity, and press
  "Hand over Document".
- **Super Admin** configures the pickup office and collection instructions per request type,
  can re-point a single request's pickup office, and can override a missing receipt with a
  logged reason.

## Why now

When this intent was confirmed on 27 November 2026, `collected` was student
self-attestation (`PATCH /api/requests/{request}/collect`). The system recorded no handover
at all, so any student could present themselves at a counter and claim any ready document,
and afterwards nothing could contradict them. That endpoint was removed in the shipped
implementation (28 November 2026); this section records why the feature was commissioned,
not current behaviour.

## Success

- Every `collected` request has a pickup record naming the staff member and time.
- Zero handovers occur without a code except logged, reason-bearing overrides.
- A staff member verifies and releases from a desktop in under a minute.
- No student-reachable path to `collected` remains.

## Constraint

Desktop or laptop at the counter with no camera, so the human-readable code is the
interface. Lookup is strict and code-only. No expiry. Single-developer build on the existing
Laravel + Vue stack.

## Out of scope

QR or camera scanning, receipt expiry, abandonment/uncollected state, matricule search for
pickup staff, refunds, student photographs, real office metadata (address/hours/phone), SMS,
public verification, admin code regeneration, multi-copy quantities, appointments, thermal
printing.

## Decisions

| # | Decision |
|---|---|
| 1 | Receipt is a **pickup authorization**, not a payment record; minted **at `ready`**, never for rejected requests |
| 2 | `collected` is reachable **only** by staff handover; the student path is deleted |
| 3 | Pickup office = `pickup_department_id` on `request_types`, set by Super Admin, **snapshotted** onto the request at submission |
| 4 | Eligibility = **any staff assigned to the request's pickup department**; lookup is **department-scoped** |
| 5 | **One code does both jobs**: `CD-2026-4F7QK2`, unique, human-typable, no ambiguous characters; never reissued; no admin regeneration |
| 6 | **One receipt per request**, minted once in the same transaction as the `ready` transition; unique on `request_id`; code immutable |
| 7 | Receipt carries **document + fee/payment + student identity**: name, matricule, programme, document type, tier, total paid with payment breakdown, pickup office, collection instructions |
| 8 | **Proxies allowed**: physical receipt + photocopy of school ID; matricule cross-check expected but not strict; staff judgement is the control |
| 9 | Audit record = **actor + request + timestamp**; "handed to" is optional free text, not required |
| 10 | **Strict counter rule**: no code, no handover, no matricule search for pickup staff; override requires an admin and a written reason, and is logged |
| 11 | **Read-only "Awaiting pickup" list** scoped to the pickup department: document + matricule + age in days, sorted oldest-first, aged rows flagged; **no release action** for ordinary staff |
| 12 | **Strictly monotonic** (shipped with one admin exception): nothing but handover removes a request from the awaiting list, except a Super Admin re-pointing the collection office, which moves the row to the new office's list; no expiry, no abandonment in V1 |
| 13 | PDF is a **permanent record**, reachable after collection; official header + office-stamp block; no signature line |
| 14 | **`collection_instructions`** free text on `request_types`, printed on the receipt and shown on the request page |
| 15 | Delivery: in-app notification, ready email **with the PDF attached**, permanent Download action on the request page |
| 16 | **Format: A5 default, A4 selectable, A6 optional, thermal out**; emailed PDF fixed at A5; one template with a page-size parameter |
| 17 | **Existing data**: backfill mints receipts for requests already `ready`; already-`collected` requests get **no** retroactive receipt |
| 18 | **Re-pointing** a request's pickup office notifies the student and records the change (actor, before/after office, reason) in `administrative_actions`; no department notification was implemented, and the PDF renders the new office live; an old printout naming the old office will not resolve in the lookup at the new one |

## Verification note

Re-read against the shipped controllers, services, models, migrations and routes on
4 December 2026. Decisions 12 and 18 carry inline corrections for two points where the
confirmed wording did not survive implementation; the rest match. Decisions deliberately not
built in V1 are recorded in the out-of-scope list above, not silently dropped.

## Note on the printed artifact

The printed receipt is **not** the trust anchor. A forged PDF carrying a real, unconsumed code
is functionally identical to a genuine one, so the design effort belongs in the lookup, the
department scoping, and the handover record — not in tamper-proofing the document.
