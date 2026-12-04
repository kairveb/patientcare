# Partner onboarding checklist

Use the test environment first. Do not enable live delivery until the partner
contract, privacy review, credential rotation, and rollback owner are approved.
All requests below are contract questions, not a request to send secrets over
email/chat.

## Request from each partner group

For BDMS, HICS, LIS, RIS, PMS, EMRS, HRMS, HADS, SAS, and VRDS, obtain and record:

- [ ] Named technical and operational contacts, escalation contact, support
  hours, and an incident contact.
- [ ] A test/sandbox base URL, a production base URL, TLS certificate/hostname
  details, source IP/network requirements, and environment separation.
- [ ] Their outbound authentication method and exact header names, token
  lifetime/refresh process, and any signing requirements they expect from us.
- [ ] The inbound endpoints/methods they will call on PatientCare, the
  outbound endpoints/methods they expose, API versioning, and timeout/rate
  limits.
- [ ] Their field names, types, required/optional/null semantics, identifier
  formats, opaque-reference mapping requirements, date/time zone, and
  currency conventions.
- [ ] Their status values and valid transitions, terminal states, retry
  behavior, duplicate/idempotency behavior, and error/status-code contract.
- [ ] Whether they can send webhooks with a raw-body HMAC-SHA256 signature,
  timestamp, event ID, and shared replay window; agree how they will retry and
  rotate the webhook secret.
- [ ] Data classification, purpose, minimum fields, consent/legal basis,
  retention/deletion, breach contact, and whether each field is needed.
- [ ] A test fixture/reference for each callback that resolves to a test
  PatientCare record; do not test against a real patient record.
- [ ] A written go-live and rollback approval from both groups.

Also resolve the partner-specific mapping gaps in
[PARTNER_INTEGRATION_GUIDE.md](./PARTNER_INTEGRATION_GUIDE.md), especially
HADS/SAS callback field requirements, PMS formulary codes, and LIS/RIS catalog
codes.

## What PatientCare provides

Share only the approved interface guide, test base URL, endpoint paths, header
names, HMAC procedure, replay tolerance, test payload shapes, status mappings,
opaque-reference setup procedure, privacy constraints, and test contact.
Share the API key and webhook secret with the partner only through the
organization-approved private credential vault or encrypted secrets-sharing
channel, with recipient verification and expiration/rotation instructions.
Never put credentials in this document, source control, issue comments, chat,
email, screenshots, or ordinary logs. The partner should deliver its outbound
token (if required) through the same controlled channel. Do not give a partner
database access or internal numeric IDs.

## HostForge environment variables (BDMS example)

Set names only in the HostForge secret/environment manager; do not paste values
into this checklist or a deploy command:

- `INTEGRATION_BDMS_BASE_URL`
- `INTEGRATION_BDMS_API_KEY`
- `INTEGRATION_BDMS_OUTBOUND_TOKEN`
- `INTEGRATION_BDMS_WEBHOOK_SECRET`
- `BDMS_SHARING_CONSENT_VERSION`
- `INTEGRATION_MODE`
- `INTEGRATION_WEBHOOK_TOLERANCE_SECONDS`

The first four names are read by `IntegrationPartnerSeeder` when creating a
missing BDMS row; they do not update an existing row. Existing partner
credentials must be rotated/provisioned through the secure command and
administrative process below. The consent version is used by privacy
configuration. `INTEGRATION_MODE` is a global safety override: `mock` forces
all partners to mock; otherwise the partner's
`integration_partners.mode` controls delivery. The admin page and admin API
show the effective mode. New rows default to `mock`; rerunning the seeder does
not change an existing partner's mode, key hash, webhook secret, or outbound
token (nor does it sync changes to existing base URLs or abilities). Do not
assume an environment update changed database credentials or endpoint data.
Existing partner base URLs can be provisioned with the audited
`integrations:partner-url` command below. It accepts only HTTPS URLs with public
hosts and records the old and new hostnames, never the URL path or a credential.

Before any real connection, rotate exposed values. An active super-admin user
ID is required as `--actor-id`; commands write the actor and safe metadata to
the audit log, never a credential value:

```powershell
php artisan integrations:partner-url bdms https://<approved-bdms-host>/<base-path> --actor-id=<active-super-admin-user-id>
php artisan integrations:partner-rotate bdms --type=api-key --actor-id=<active-super-admin-user-id>
php artisan integrations:partner-rotate bdms --type=webhook-secret --actor-id=<active-super-admin-user-id>
```

Run API-key and webhook-secret rotation in a private interactive terminal;
they are displayed once and must be delivered through the approved vault.
For a hosting console without hidden prompts, place the partner-issued token
temporarily in the hosting secret environment under `PARTNER_NEW_TOKEN`, then
run the following non-interactive command. It reads the token only from that
environment variable and never displays or logs its value. Remove the temporary
environment variable after the command succeeds:

```powershell
php artisan integrations:partner-rotate bdms --type=outbound-token --actor-id=<active-super-admin-user-id> --from-env=PARTNER_NEW_TOKEN --no-interaction
```

## Exact one-partner live activation sequence (BDMS)

Use the approved maintenance window and confirm rollback ownership first. Do
not run migrations or seeders for this sequence. Keep HostForge
`INTEGRATION_MODE=mock` and every unapproved partner row in `mock` until the
partner-specific checks are complete. Run the following in order:

1. Provision the approved base URL:

   ```powershell
   php artisan integrations:partner-url bdms https://<approved-bdms-host>/<base-path> --actor-id=<active-super-admin-user-id>
   ```

2. Rotate the API key and webhook secret using the private interactive
   commands above, then rotate the partner-issued outbound token using
   `--from-env=PARTNER_NEW_TOKEN`. Deliver generated inbound credentials only
   through the approved vault.
3. Set only BDMS's stored mode to live while the global override is still
   `mock`:

   ```powershell
   php artisan integrations:partner-mode bdms live --actor-id=<active-super-admin-user-id>
   ```

4. Set HostForge `INTEGRATION_MODE=live`, then refresh cached configuration:

   ```powershell
   php artisan config:cache
   ```

5. Restart the queue workers:

   ```powershell
   php artisan queue:restart
   ```

6. Ask the partner to verify the authenticated status ping against
   `GET https://patientaccess.djnrmhs.com/api/v1/integrations/partner/status`
   using `X-Partner-Code: bdms` and its `X-Integration-Key` from the approved
   vault. Expect HTTP 200 and
   `{"success":true,"data":{"partner":"bdms"}}`. This is an inbound key check,
   not proof of webhook-signature or outbound delivery behavior.
7. Roll back by setting HostForge `INTEGRATION_MODE=mock` first, then run:

   ```powershell
   php artisan config:cache
   php artisan integrations:partner-mode bdms mock --actor-id=<active-super-admin-user-id>
   php artisan queue:restart
   ```

   Confirm the effective mode is `mock` and review outstanding outbox rows;
   preserve delivery, disclosure, and audit history. Never include a real
   secret in a command argument or this checklist.

## Verify a test connection

1. Confirm the test partner row is active, its abilities match the approved
   contract, and its test URL/key/secret were provisioned through the approved
   administrative process. Do not print secret-bearing model attributes.
2. From the partner's test environment, call
   `GET /api/v1/integrations/partner/status` with `X-Partner-Code` and
   `X-Integration-Key`. Expect HTTP 200 and
   `{"success":true,"data":{"partner":"<partner-code>"}}`. This is a key
   authentication ping; it is not a webhook signature test.
3. Use a known, disposable test reference to send one signed callback. Expect
   the documented response and a corresponding row in `integration_events`
   keyed by partner plus event ID. Re-send the exact event ID/body and verify
   that the business change is not applied twice and the stored result is
   returned.
4. Trigger one approved outbound test delivery. Inspect:
   - `integration_outbox`: partner, entity reference, attempts, idempotency key,
     status, retry time, and safe error detail (`PENDING`, `FAILED`, `SENT`, or
     `DEAD` as applicable).
   - `integration_events`: inbound partner/event deduplication and stored
     response status/body.
   - `integration_logs`: request ID, partner, event, result/status code; never
     use logs as a credential store.
   - `integration_disclosures`: patient subject (null for aggregate/no-patient
     flows), purpose, exact field names shared, and request ID.
5. Confirm the partner receives only approved fields and that a rejected
   consent or invalid status is visible to the authorized operator.
6. Record results with synthetic/test identifiers only. Do not execute this
   checklist or the smoke test against production without an approved
   maintenance window and named operator.

## Rollback to mock

1. Stop/hold queued live deliveries and notify both partner contacts; do not
   delete outbox/event/disclosure history.
2. To roll back one partner while leaving other approved partners unchanged,
   run `php artisan integrations:partner-mode bdms mock
   --actor-id=<active-super-admin-user-id>`. To roll back every partner, set
   global `INTEGRATION_MODE=mock` using the approved HostForge change process,
   then run `php artisan config:cache`. The global override returns every
   partner to mock regardless of its stored mode.
3. Check `integration_outbox` for outstanding `PENDING`/`FAILED` rows and
   prevent a deployment/queue restart from unexpectedly resuming live calls.
   Review retry/dead-letter handling with the operations owner.
4. Verify the affected non-production flow reports the mock response and that
   no live partner URL is contacted. Preserve audit and disclosure evidence.
5. Revoke/rotate exposed credentials with the partner, update the approved
   secret store and partner row through a controlled process, investigate
   logs, and require a new test sign-off before any later live attempt.

Rollback does not change human-role authorization; frontend/backend/database
and API access remains governed by the existing role and permission rules for
patient, doctor, nurse, registration/staff, admin, and super-admin.
