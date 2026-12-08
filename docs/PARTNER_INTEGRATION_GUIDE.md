# Partner integration guide

This guide describes the contracts currently implemented in PatientCare, not a
partner-approved production contract. It covers the five existing modules
(SPRS, ASS, TOCS, EERTS, IBMS); integrations do not add a module. Confirm every
field, status, identifier mapping, privacy purpose, and endpoint with the partner
group before enabling live traffic.

## Shared connection contract

### Authentication and signing

All paths below are relative to `/api/v1` for inbound calls. Partner API calls
use these exact headers:

| Direction | Headers |
|---|---|
| Partner calls PatientCare status or webhook API | `X-Partner-Code`, `X-Integration-Key` |
| Additional webhook headers | `X-Webhook-Timestamp`, `X-Webhook-Signature`, `X-Event-Id` |
| PatientCare calls partner | `Authorization: Bearer <outbound_token>`, `Idempotency-Key`, `X-Request-ID`, `Accept: application/json`, `Content-Type: application/json` |

Webhook signatures are hexadecimal HMAC-SHA256. The signed UTF-8 message is
the decimal Unix timestamp, a literal period, and the exact raw HTTP request
body bytes:

```text
message = timestamp + "." + exact_raw_body
signature = lowercase_hex(HMAC-SHA256(webhook_secret, message))
```

For a reproducible **synthetic-only** example, use timestamp `1700000000`.
This historical timestamp is for calculation only and will fail today's
replay-window check. Use body `{"event_id":"evt-123","status":"READY"}` and
the illustrative string `illustrative-only-not-a-secret` as the HMAC key. The
signed message is exactly:

```text
1700000000.{"event_id":"evt-123","status":"READY"}
```

The resulting lowercase SHA-256 HMAC is:

```text
1822abb509c904d6b3dc34f1e52cbbeaf297f619ad2179b19942990d0aef8ac6
```

This signature is only a worked calculation, not a credential. Do not
re-serialize JSON between signing and sending: whitespace, key order, and
encoding are part of the signed body.

The receiver accepts timestamps within
`INTEGRATION_WEBHOOK_TOLERANCE_SECONDS` of its clock (default 300 seconds).
The partner API key and webhook secret are separate credentials. Human
`Authorization` headers/sessions are rejected on partner-authenticated
webhook routes.

Every webhook body must carry `event_id`, unless the same identifier is sent
in `X-Event-Id`; the header wins if both are supplied. Deduplication is scoped
to `(partner, event_id)`. The first processed response status/body is saved in
`integration_events`; a duplicate returns that saved response without applying
the business change again. A repeated response can have a new `request_id`
because it is attached to the current HTTP attempt.

### Common responses and privacy

Partner-authentication and signature failures use:

```json
{"success":false,"code":"webhook_signature_invalid","message":"A valid partner webhook signature is required.","request_id":"request-id"}
```

The error code/message vary by cause. Typical inbound response codes are:

| HTTP | Meaning |
|---|---|
| 200 | Callback accepted or an idempotent duplicate |
| 401 | Missing/invalid partner key, signature, or replay-window timestamp |
| 403 | Partner lacks the route ability, or is not the partner for that route |
| 404 | Unknown opaque external/reference ID |
| 409 | Invalid state transition, stale version, or resource conflict |
| 422 | Invalid/missing fields or unsupported status |
| 429 | Rate limit (VRDS dispatch-status route is limited to 30/minute) |
| 500 | Unexpected processing/storage failure |

Business errors use the same general envelope:

```json
{"success":false,"code":"invalid_status_transition","message":"The status transition is not allowed.","request_id":"request-id"}
```

Some framework-level validation failures can use Laravel's validation response
shape. Outbound requests use a bearer token, idempotency key, and request ID;
PatientCare accepts any 2xx response and expects an object containing
`external_id` and `status` for workflows that persist a partner reference.
Partner response schemas are not otherwise validated. The outbound response
examples below show the local mock response shape/minimum fields consumed by
the sender; live partner response formats are NOT VERIFIED.

Patient-level outbound payloads require current `DATA_PRIVACY` consent and the
partner-specific sharing consent. The disclosure log records purpose and field
names. Payloads use partner-scoped opaque references; never send patient names,
contact details, MRNs, addresses, free-text clinical narratives, or full
records. HADS sends aggregate-only data without a patient subject. VRDS sends
no patient reference and records a no-patient disclosure. HRMS and SAS use
opaque provider/account references. Apply minimum-necessary access and
retention on the partner side as well.

## Administration group: priority integrations

### EMRS — medical records

- **Inbound callback:** `POST /api/v1/integrations/emrs/webhooks/clinical-document`
- **Outbound paths:** `POST /encounters`; `POST /discharge-summaries`
- **Outbound encounter example:**

  ```json
  {"patient_ref":"opaque-patient-ref","encounter_ref":"opaque-encounter-ref","encounter_type":"OUTPATIENT","started_at":"2026-11-18T09:00:00+08:00","ended_at":"2026-11-18T09:30:00+08:00","diagnosis_code":"Z00.0"}
  ```

- **Outbound discharge example:**

  ```json
  {"patient_ref":"opaque-patient-ref","encounter_ref":"opaque-encounter-ref","discharge_ref":"opaque-discharge-ref","discharged_at":"2026-11-18T10:00:00+08:00"}
  ```

- **Expected outbound response:** `{"success":true,"external_id":"emrs-record-123","status":"RECEIVED"}`.
- **Discharge ordering:** admission summaries use the admission's encounter when their own `encounter_id` is null. A discharge is held until that encounter's EMRS delivery is `SENT`; completed encounters are queued first if needed. Summaries without an encounter (including direct ER discharges) are not sent and are logged.
- **Patient-reference export:** prepare an input CSV with `patient_id,patient_no` headers and run `php artisan integrations:export-patient-refs <input.csv> <output.csv> --partner=emrs|bdms|hics`. The output columns are `patient_ref,patient_no,partner`. EMRS references use its integration reference map; BDMS and HICS use the shared opaque patient reference sent in their payloads. Keep both files in approved secure storage and out of version control.
- **Inbound example:**

  ```json
  {"event_id":"emrs-doc-event-1","encounter_ref":"opaque-encounter-ref","document_ref":"opaque-document-ref","status":"AVAILABLE"}
  ```

- **Successful inbound response:** `{"success":true,"data":{"status":"AVAILABLE"},"request_id":"request-id"}`.
- **Statuses:** first document record accepts `AVAILABLE`, `RECEIVED`, or `REJECTED`. There is no document-status transition graph: a repeat document reference for the same encounter returns its stored status; reuse against another encounter is 409.
- **Privacy/minimum fields:** only opaque patient/encounter/discharge references, timestamps, encounter type, and optionally an ICD diagnosis code are sent. Narrative and remote files are not exchanged. Remote document references are metadata only.

### HADS — analytics

- **Inbound callback:** `POST /api/v1/integrations/hads/webhooks/export-status`
- **Outbound path:** `POST /exports`
- **Outbound example:**

  ```json
  {"export_id":"opaque-export-ref","dataset":"triage_levels","from":"2026-11-01","to":"2026-11-14","format":"csv","row_count":5,"content_encoding":"base64","content":"YQ=="}
  ```

- **Expected outbound response:** `{"success":true,"external_id":"hads-export-123","status":"RECEIVED"}`.
- **Inbound example:**

  ```json
  {"event_id":"hads-event-1","export_id":"opaque-export-ref","status":"PROCESSING"}
  ```

- **Successful inbound response:** `{"success":true,"data":{"status":"PROCESSING"},"request_id":"request-id"}`.
- **Statuses/transitions:** `QUEUED` → `PROCESSING`/`READY`/`FAILED`/`EXPIRED`; `PROCESSING` → `READY`/`FAILED`/`EXPIRED`; `READY` → `EXPIRED`. Same-state updates are accepted. `FAILED` and `EXPIRED` are terminal.
- **Privacy/minimum fields:** datasets are `appointments`, `encounters`, `triage_levels`, `er_visits`, `bed_occupancy`, and `billing_totals`; exports are aggregate rows/date range only, with no patient subject, identifiers, names, contact details, or clinical free text.

### BDMS — billing and discharge management

- **Inbound callback:** `POST /api/v1/integrations/bdms/webhooks/payment-status`
- **Outbound path:** `POST /billing-statements` for both a billing statement and billing-clearance request.
- **Outbound example:**

  ```json
  {"patient_ref":"opaque-patient-ref","statement_ref":"opaque-statement-ref","encounter_ref":null,"admission_ref":"opaque-admission-ref","total":"1250.00","currency":"PHP"}
  ```

- BDMS receives only a persisted, generated statement total. A preview value,
  incomplete bill, missing admission timestamp, or zero-value fallback is not
  sent. Billing-clearance delivery requires a generated statement; incomplete
  outbox items are dead-lettered for operator review.
- **Expected outbound response:** `{"success":true,"external_id":"bdms-statement-123","status":"RECEIVED"}`.
- **Inbound example** (for a bill already in `RECEIVED`):

  ```json
  {"event_id":"bdms-payment-event-1","external_id":"bdms-statement-123","status":"PAID","payment_ref":"bdms-payment-123"}
  ```

- **Successful inbound response:** `{"success":true,"data":{"status":"PAID"},"request_id":"request-id"}`.
- **Statuses/transitions:** bills: unset → `REQUESTED`/`RECEIVED`/`UNPAID`; `REQUESTED` → `RECEIVED`/`UNPAID`/`REJECTED`; `RECEIVED` → `UNPAID`/`PAID`/`REJECTED`; `UNPAID` → `PAID`/`REJECTED`; `PAID` → `CLEARED`. Clearance requests may move from `REQUESTED`, `RECEIVED`, `UNPAID`, or `PAID` to `CLEARED`/`REJECTED`. Same-state is accepted. `PAID` and `CLEARED` require `payment_ref`.
- **Privacy/minimum fields:** opaque patient, statement, encounter, and admission references; total and currency only. No line-item description, patient identity, or clinical detail is sent. Patient-level consent applies.

### HICS — insurance / letters of authorization

- **Inbound callback:** `POST /api/v1/integrations/hics/webhooks/loa-status`
- **Outbound path:** `POST /loa-requests`
- **Outbound example:**

  ```json
  {"patient_ref":"opaque-patient-ref","admission_ref":"opaque-admission-ref","request_ref":null,"coverage_code":"PLAN-CODE","requested_amount":"5000.00"}
  ```

- **Expected outbound response:** `{"success":true,"external_id":"hics-loa-123","status":"RECEIVED"}`.
- **Inbound example:**

  ```json
  {"event_id":"hics-loa-event-1","external_id":"hics-loa-123","status":"APPROVED","approved_amount":"4500.00","payer_reference":"opaque-payer-ref"}
  ```

- **Successful inbound response:** `{"success":true,"data":{"status":"APPROVED"},"request_id":"request-id"}`.
- **Statuses/transitions:** `PENDING` → `APPROVED`/`DENIED`/`EXPIRED`/`CANCELLED`; same-state is accepted; final states cannot move to another state. `APPROVED` requires a non-negative `approved_amount`.
- **Privacy/minimum fields:** opaque patient and admission/care-request references, coverage code, requested amount, approved amount, and optional opaque payer reference. Do not send policy-holder names or full insurance records. Patient-level consent applies.

### SAS — security and administration

- **Inbound callbacks:** `POST /api/v1/integrations/sas/webhooks/account-status`; `PUT /api/v1/integrations/sas/users/{externalId}`.
- **Outbound path:** `POST /audit-events`
- **Outbound example:**

  ```json
  {"event_type":"LOGIN_FAILURE","actor_ref":"opaque-user-ref","timestamp":"2026-11-18T10:00:00+08:00","outcome":"FAILURE"}
  ```

- **Expected outbound response:** `{"success":true,"external_id":"sas-event-123","status":"RECEIVED"}` (the response reference is not persisted for audit events).
- **SAS account-reference export:** prepare an input CSV with `user_id,partner_account` headers and run `php artisan integrations:export-sas-user-refs <input.csv> <output.csv>`. The output columns are `user_ref,partner_account`, with `user_ref` matching the SAS `actor_ref` reference. Only doctor, nurse, and registration accounts are eligible; admin and super-admin accounts are rejected. Names and email addresses are not exported. Keep both files in approved secure storage and out of version control.
- **Account-status callback example:**

  ```json
  {"event_id":"sas-account-event-1","external_id":"opaque-user-ref","status":"SUSPENDED"}
  ```

- **Successful account response:** `{"success":true,"data":{"status":"SUSPENDED"},"request_id":"request-id"}`.
- **Account statuses:** `ACTIVE`, `SUSPENDED`, `DISABLED`. `DISABLED` is terminal; SAS may reactivate only a SAS-suspended account. SAS cannot disable local admin/super-admin accounts or reactivate locally disabled accounts.
- **Role-mapping example:** `PUT /api/v1/integrations/sas/users/{externalId}` accepts `{"event_id":"sas-role-event-1","external_id":"opaque-user-ref","role":"nurse"}` and returns `{"success":true,"data":{"role":"nurse"},"request_id":"request-id"}`. `role` must map to the configured allowlist (`doctor`, `nurse`, `registration`); arbitrary roles, user creation, `admin`, and `super-admin` are rejected.
- **Privacy/minimum fields:** opaque actor/account references, event type, timestamp, outcome, status, and allowlisted role only. Never send names, credentials, patient data, or full account records.

## Remaining partners

### LIS — laboratory

- **Inbound:** `POST /api/v1/integrations/lis/webhooks/results`
- **Outbound:** `POST /lab-orders`
- **Outbound request/expected response:** `{"patient_ref":"opaque-patient-ref","request_ref":"opaque-request-ref","tests":["laboratory"],"urgency":"routine"}` → `{"success":true,"external_id":"lis-order-123","status":"RECEIVED"}`.
- **Inbound request/response:** `{"event_id":"lis-event-1","external_id":"lis-order-123","status":"ACCEPTED"}` → `{"success":true,"data":{"status":"ACCEPTED"},"request_id":"request-id"}`.
- **Statuses/transitions:** unset → `REQUESTED`/`ACCEPTED`/`CANCELLED`/`REJECTED`; `REQUESTED` → `REQUESTED`/`ACCEPTED`/`CANCELLED`/`REJECTED`; `ACCEPTED` → `IN_PROGRESS`/`RESULTED`/`CANCELLED`/`REJECTED`; `IN_PROGRESS` → `RESULTED`/`CANCELLED`/`REJECTED`. Same-state is accepted; terminal states cannot move elsewhere. `RESULTED` requires `result_ref` or `document_ref`; local result conflicts return 409.
- **Privacy/minimum fields:** opaque patient/request references, generic laboratory category, urgency, and opaque result reference only. The current schema has no specific test catalog mapping.

### RIS — radiology / imaging

- **Inbound:** `POST /api/v1/integrations/ris/webhooks/results`
- **Outbound:** `POST /imaging-orders`
- **Outbound request/expected response:** `{"patient_ref":"opaque-patient-ref","request_ref":"opaque-request-ref","modality":"imaging","urgency":"routine"}` → `{"success":true,"external_id":"ris-order-123","status":"RECEIVED"}`.
- **Inbound request/response:** `{"event_id":"ris-event-1","external_id":"ris-order-123","status":"ACCEPTED"}` → `{"success":true,"data":{"status":"ACCEPTED"},"request_id":"request-id"}`.
- **Statuses/transitions:** unset → `REQUESTED`/`ACCEPTED`/`CANCELLED`/`REJECTED`; `REQUESTED` → `REQUESTED`/`ACCEPTED`/`CANCELLED`/`REJECTED`; `ACCEPTED` → `IN_PROGRESS`/`RESULTED`/`CANCELLED`/`REJECTED`; `IN_PROGRESS` → `RESULTED`/`CANCELLED`/`REJECTED`. Same-state is accepted; terminal states cannot move elsewhere. `RESULTED` requires `result_ref` or `document_ref`; local result conflicts return 409.
- **Privacy/minimum fields:** opaque patient/request references, generic imaging modality, urgency, and opaque result reference only. The current schema has no procedure/modality catalog mapping.

### PMS — pharmacy

- **Inbound:** `POST /api/v1/integrations/pms/webhooks/dispense-status`
- **Outbound:** `POST /prescriptions`
- **Outbound request/expected response:** `{"patient_ref":"opaque-patient-ref","prescription_ref":"opaque-prescription-ref","items":[{"drug_code":"medication-name","quantity":5,"instructions":"Take after meals."}]}` → `{"success":true,"external_id":"pms-rx-123","status":"RECEIVED"}`.
- **Inbound request/response:** `{"event_id":"pms-event-1","external_id":"pms-rx-123","status":"SENT"}` → `{"success":true,"data":{"status":"SENT"},"request_id":"request-id"}`.
- **Statuses/transitions:** unset → `SENT`/`ACCEPTED`/`REJECTED`/`CANCELLED`; `SENT` → `ACCEPTED`/`REJECTED`/`CANCELLED`; `ACCEPTED` → `PARTIALLY_DISPENSED`/`DISPENSED`/`REJECTED`/`CANCELLED`; `PARTIALLY_DISPENSED` → `DISPENSED`. Same-state is accepted; terminal statuses do not regress. `SENT`/`ACCEPTED` do not set `dispensed_at`.
- **Privacy/minimum fields:** opaque patient/prescription references and medication, quantity, instructions. The current factory uses the medication name as `drug_code`; production requires an approved formulary mapping, not a free-text assumption.

### HRMS — provider availability

- **Inbound:** `PUT` or `POST /api/v1/integrations/hrms/providers/{externalId}/availability`
- **Outbound:** none implemented; this workflow is inbound-only.
- **Inbound request/response:**

  ```json
  {"event_id":"hrms-change-104","provider_ref":"opaque-provider-ref","version":104,"schedule":[{"day":1,"start":"09:00","end":"17:00"}],"unavailable":[{"starts_at":"2026-11-16T09:00:00+08:00","ends_at":"2026-11-16T17:00:00+08:00","reason_code":"SICK_LEAVE"}]}
  ```

  Response: `{"success":true,"data":{"status":"APPLIED","version":104},"request_id":"request-id"}`.

- **Statuses/transitions:** `event_id` dedupe plus strictly increasing provider `version`; equal/older versions return 409. `day` is 0–6 (Sunday–Saturday); reason codes are `SICK_LEAVE`, `EMERGENCY`, `OTHER`. Each unavailable period must have `ends_at` after `starts_at`.
- **Privacy/minimum fields:** opaque mapped provider reference, weekly schedule, unavailable periods and reason codes. No staff IDs, salary, address, or HR file is imported.

### VRDS — transport dispatch

- **Inbound:** `POST /api/v1/integrations/vrds/webhooks/dispatch-status`
- **Outbound:** `POST /dispatch-requests`; cancellation `POST /dispatch-requests/{external_id}/cancel` with `{"request_ref":"opaque-uuid"}`.
- **Outbound request/expected response:**

  ```json
  {"request_ref":"opaque-uuid","priority":"URGENT","pickup_zone":"ER","destination_zone":"WARD","needs":{"stretcher_required":true,"oxygen_support":false,"wheelchair":false},"passenger_count":1}
  ```

  Response: `{"success":true,"external_id":"vrds-request-123","status":"ACCEPTED"}`.

- **Inbound request/response:**

  ```json
  {"event_id":"vrds-event-1","external_id":"vrds-request-123","status":"DISPATCHED","vehicle_ref":"opaque-vehicle-ref","eta_at":"2026-11-18T13:30:00+08:00"}
  ```

  Response: `{"success":true,"data":{"status":"DISPATCHED"},"request_id":"request-id"}`.

- **Statuses/transitions:** unset → `REQUESTED`/`ACCEPTED`; `REQUESTED` → `ACCEPTED`/`CANCELLED`; `ACCEPTED` → `DISPATCHED`/`CANCELLED`; `DISPATCHED` → `ARRIVED`/`CANCELLED`; `ARRIVED` → `COMPLETED`; `COMPLETED` and `CANCELLED` are terminal. Same-state callbacks are accepted. Unknown external IDs return 404.
- **Zone codes:** `ER` (Emergency Department), `WARD` (Inpatient Ward), `MAIN_ENTRANCE` (Main Entrance), `OUTSIDE` (outside-address zone). Only these codes are accepted; no street address is sent.
- **Privacy/minimum fields:** opaque request and vehicle references, priority, zone codes, transport flags, passenger count, and ETA. No patient reference, name, contact, diagnosis, address, or free text.

## Role and implementation boundary

Partner authentication is distinct from human role authentication; partner
webhook/status routes reject human sessions/tokens. This guide and the
companion smoke-test script are documentation/tooling only and change none of
the frontend, backend, database, or API behavior for patient, doctor, nurse,
registration/staff, admin, or super-admin. Existing human permissions are not
made identical by integration documentation: for example, billing preview
screens/endpoints and payment-status endpoints have different existing role
gates.

## Implementation references

- `config/integrations.php`
- `app/Http/Middleware/EnsureIntegrationPartner.php`
- `app/Http/Middleware/VerifyIntegrationWebhookSignature.php`
- `app/Http/Controllers/Api/V1/IntegrationWebhookController.php`
- `app/Services/RoundThreeIntegrationService.php`
- `app/Services/IntegrationPayloadFactory.php`
- `app/Jobs/DeliverIntegrationOutbox.php`
- `app/Services/HttpPartnerClient.php`
- `docs/INTEGRATION_ARCHITECTURE.md`
