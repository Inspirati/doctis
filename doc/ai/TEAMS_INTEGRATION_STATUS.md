# Teams integration implementation status

**16 December 2026 · Stage 1 open · Manage diagnostics implemented**

The [proposal](TEAMS_INTEGRATION_PROPOSAL.md) defines the scope. This tracker
uses its five stages and [acceptance test numbers](TEAMS_INTEGRATION_PROPOSAL.md#9-acceptance-tests).
Administrators can open **Manage → Teams Pilot** for the IT setup instructions,
editable pilot settings and the first three pilot tests. These check Entra
sign-in, approved and excluded calendar access, and creation and removal of a
synthetic Teams event without attendees. The page shows the latest ten runs
in the administrator's session with HTTP status, timings and service error
codes or request IDs when available. Tenant verification is pending.

**Next actions** — Open a private pilot change request using the checklist
below, enter the pilot settings in Doctis and run the Manage tests. The
attendee meeting, Teams lookup and transcript retrieval in 1E are separate
checks and remain pending. Wait for a successful tenant transcript retrieval
before building the calendar workflow. Estimate delivery after the pilot.

| Stage | Owner | State | Evidence needed to close |
|---|---|---|---|
| 1. Feasibility | IT and development | Open | Scoped access tests and a real synthetic meeting transcript |
| 2. Calendar | Development | Waiting for 1 | One invitation per occurrence, change and cancellation tests |
| 3. Transcripts | Development and DevOps | Waiting for 2 | Correct segments, access checks, recovery and deletion tests |
| 4. Draft minutes | Development and chair | Waiting for 3 and AI approval | Reviewed draft, protected edits and one issue per approved action |
| 5. Automation | IT, DevOps and product owner | Waiting for 4 and capture approval | Unattended run, recovery rehearsal and release decision |

Check items only after verification. Record date, environment class, tested
revision, owner, result and outstanding exceptions here when a stage changes.
Keep tenant IDs, account details, screenshots, request IDs, join URLs, transcripts
and detailed evidence in the private change record. Transfer credentials only
through the approved secret store.

## Stage 1 — IT pilot change request

**Requested scope** — One single-tenant pilot application, one designated
organiser, two consenting attendees and a separate excluded test organiser.
Use scheduled, private, calendar-backed Teams meetings with synthetic speech.
Keep production access, recording and AI processing disabled for this pilot.

### 1A. Agree the test boundary

- [ ] **Project owner** names the acceptance owner, Microsoft 365 administrator,
  DevOps contact and information owner. Book a supported test window and agree
  who will cancel test events and remove pilot access afterwards.
- [ ] **Microsoft 365 administrator** returns the cloud, tenant ID, organiser
  object IDs and mailbox addresses privately. Confirm Exchange Online calendars,
  Teams licences and effective scheduling policies for both test organisers.
  Check the approved calendar's `allowedOnlineMeetingProviders` includes
  `teamsForBusiness`. Confirm the human starter can join and start transcription.
  Record the intended production model (designated organiser or individual chairs).
- [ ] **Information owner** approves notice, consent, language, participant roles,
  lobby and external-user rules, sensitivity labels and excluded meeting types.
  Set deletion dates and hold exceptions for Microsoft and downloaded test data.
  Decide whether speakers may be identified. Use no customer material.

### 1B. Register the application and restrict calendar access

- [ ] **Entra administrator** registers a single-tenant application and assigns
  owners. The Manage tests use a short-lived pilot client secret, if approved
  by IT. Transfer its value through the approved secret store. Return the
  client ID, enterprise application's service principal object ID, credential
  expiry, rotation owner and emergency revocation contact. If IT requires
  certificate authentication, add that credential method before using
  the page. The app registration's object ID is different from the service
  principal ID.
- [ ] **Exchange administrator** uses Exchange Online PowerShell to register
  the enterprise service principal with `New-ServicePrincipal -AppId <client-id>
  -ObjectId <service-principal-id> -DisplayName <pilot-name>` if absent.
- [ ] Create a dedicated recipient scope with `New-ManagementScope` and a
  `-RecipientRestrictionFilter` matching only the approved pilot mailbox.
  Preview the filter with `Get-Recipient -RecipientPreviewFilter` using the
  saved scope's RecipientFilter. Check the complete result before assigning access.
- [ ] Run `New-ManagementRoleAssignment -Name <assignment> -App <service-principal-id>
  -Role "Application Calendars.ReadWrite" -CustomResourceScope <scope-name>`.
  Review all other assignments and Entra grants. Omit unrestricted Entra
  `Calendars.ReadWrite` because grants add together.
- [ ] Run `Test-ServicePrincipalAuthorization -Identity <service-principal-id>
  -Resource <mailbox>` for each organiser. Return the role and scope results
  privately. This test covers Exchange RBAC only. Verify effective Graph access
  separately in 1E. See [Exchange application RBAC](https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac).

### 1C. Authorise Teams access and transcription

- [ ] **Entra administrator** adds Microsoft Graph **application** permissions
  `OnlineMeetings.Read.All` and `OnlineMeetingTranscript.Read.All` and grants
  tenant admin consent. Record the effective grants. Omit mail, directory,
  recording, chat and meeting-write permissions.
- [ ] **Teams administrator** checks existing per-user and global application
  access policies. Save the previous assignments. Preserve any existing required
  app IDs when preparing the organiser's policy. For a new dedicated policy use
  `New-CsApplicationAccessPolicy -Identity <policy> -AppIds <client-id>` then
  `Grant-CsApplicationAccessPolicy -PolicyName <policy> -Identity <organiser-object-id>`.
  Keep the pilot app out of global and excluded-user policies. Allow up to
  30 minutes for [policy propagation](https://learn.microsoft.com/en-us/graph/cloud-communication-online-meeting-application-access-policy).
- [ ] Check effective [meeting transcription policies](https://learn.microsoft.com/en-us/microsoftteams/meeting-transcription-captions)
  for organiser and starter (Teams admin center → Meetings → Meeting policies
  → Recording & transcription → Transcription, PowerShell `AllowTranscription`).
  Confirm meeting options permit the chosen starter. Separately confirm Graph
  transcript access and the speaker-attribution setting. Report any tenant-wide
  change needed for separate approval before changing it.
- [ ] Return the effective policies and proposed automatic start method,
  including licensing, template and recording implications. Permission to
  transcribe alone does not start capture. Defer automatic capture to stage 5.

### 1D. Prepare the server and the first development task

- [ ] **DevOps** enables outbound HTTPS from the pilot runtime to
  `login.microsoftonline.com` and `graph.microsoft.com` for the global cloud.
  Verify DNS, time synchronisation, proxy and TLS trust. Confirm equivalent
  endpoints and API availability first for other clouds. Polling needs no
  inbound webhook.
- [ ] **Pilot owner** opens **Manage → Teams Pilot** over HTTPS and enters
  the tenant ID, client ID, approved and excluded organiser object IDs and
  pilot client secret value. Doctis keeps the IDs for the administrator's
  session. Enter the secret for each manual test. DevOps can instead supply the
  optional `DOCTIS_TEAMS_PILOT_*` settings in the PHP web runtime. A blank
  secret uses the enabled server credential only with the original server IDs.
  Run connection and calendar access first. The write test uses
  only the approved organiser and checks for excluded calendar denial
  before writing. If cleanup is uncertain, use the logged synthetic subject
  to find and remove the calendar entry before rerunning.
- [ ] **Development** prepares the remaining Teams lookup and transcript
  proof. Default to read-only checks. Use the agreed pilot recipients
  and protected storage for the separate transcript meeting in 1E.
- [ ] **IT and development** prepare known valid control data. The excluded
  organiser independently hosts a synthetic meeting and verifies its transcript
  in Teams. Supply its identifiers securely for direct denial tests. Never
  expand the pilot app's scope to obtain control data.

### 1E. Run and sign off the tenant proof (tests 1 and 4)

Use the same app identity from the pilot server throughout. Follow the
[Graph request sequence](TEAMS_INTEGRATION_PROPOSAL.md#54-transcript-retrieval)
under `/v1.0/users/{organiser-id}`. Record each result separately.

| Check | Approved organiser | Excluded organiser |
|---|---|---|
| Read calendar and events | Success | Access denied |
| Resolve known join URL using onlineMeetings | Matching meeting ID | Access denied |
| List transcripts by known meeting ID | Expected segment IDs after publication | Access denied |
| Read content by known transcript ID | Expected synthetic phrase | Access denied |

1. Test both calendars first. Stop on unexpected access. Create one approved
   event with `isOnlineMeeting=true`, `onlineMeetingProvider=teamsForBusiness`,
   a stable `transactionId` and the agreed attendees. Verify the invitation
   and join link, then resolve the meeting by its escaped join URL.
2. Join, give notice, start transcription manually, speak an agreed phrase,
   stop transcription and end the meeting. Record publication delay. List and
   download the segments and check the phrase against the correct event.
3. Request `text/vtt` when attribution is approved. For anonymous text use
   `Accept: application/vnd.microsoft.graph.transcript+text`. A
   `SpeakerAttributionNotAllowed` response permits this fallback.
   `GraphAccessToTranscriptsDisabled` requires IT review.
   See [Microsoft transcript formats and controls](https://learn.microsoft.com/en-us/graph/api/calltranscript-get?view=graph-rest-1.0).
4. Complete the excluded tests with known resources. An empty list, missing
   object, expired token or invalid identifier leaves the test inconclusive.
   Investigate any unexpected success immediately and suspend pilot access.
5. Verify update and cancellation on a separate future pilot event. Clean up
   test data per 1A. IT and the acceptance owner record pass, blocked or
   failed for every row and decide whether to retain time-limited pilot access.
   Manual start can pass stage 1. An uploaded file cannot prove Graph retrieval.

## Stage 2 — Calendar integration (tests 2, 3 and 9)

- [ ] Add disabled-by-default settings in `config_defaults_inc.php`, additive
  schema and upgrade steps in the existing migration paths. Map each Doctis
  occurrence to tenant, organiser, event ID, join URL, online meeting ID,
  transaction ID and remote version. Leave existing meetings unchanged.
- [ ] Queue durable, versioned create/update/cancel work after confirmed changes
  in `core/meeting_api.php` and `ai_assist_meeting_api.php`. Include occurrences
  from `scripts/meeting_schedule.php`. Reconcile uncertain writes before retry,
  reject stale jobs and flag conflicting remote edits for review.
- [ ] Show link, pending/error state and authorised retry on the meeting page.
  Let Microsoft send calendar invitations for linked events. Suppress competing
  ICS attachments in `core/meeting_api.php` and review `meeting_ics.php` and
  `core/meeting_calendar_api.php` downloads. Preserve agenda mail, manual
  minutes and existing ICS behaviour for unlinked meetings.
- [ ] Verify one event after timeout and restart, attendee changes, cancellation,
  recurrence across daylight saving and unrelated meeting regression tests.

## Stage 3 — Transcript ingestion (tests 1, 4, 5 and 8)

- [ ] **IT and DevOps** agree retrieval window, worker frequency, storage ACLs,
  encryption, backup access, retention, deletion and hold handling. Schedule
  the CLI worker and verify runtime configuration under its actual account.
- [ ] Poll after meeting end through the agreed window. Track each segment by
  meeting, transcript ID and hash. Validate format and size, handle overruns,
  late segments and repeated downloads. Respect Retry-After and bound retries.
- [ ] Distinguish waiting, unavailable, denied and exhausted retries. Provide
  controlled retry and manual upload with provenance and identical access rules.
  Test unauthorised reads, revoked access, expiry, 429/5xx, restore and purge.

## Stage 4 — Reviewed AI drafts (tests 6, 7 and 8)

- [ ] **Information owner** approves provider, region, training and retention
  terms, redaction, eligible meetings, audit copies and exports before AI use.
- [ ] Treat speech as untrusted input. Generate structured discussion, decisions
  and proposed actions with segment references and timestamps where available.
  Flag unknown speakers, owners and dates. Record input hashes, model, prompt
  version and usage. Enforce input and cost ceilings.
- [ ] Save a separate review draft. Test hostile instructions, regeneration and
  preservation of human edits. Require explicit circulation and chair approval.
  Confirm approved actions create issues exactly once.

## Stage 5 — Unattended operation and release (tests 4, 5, 8 and 9)

- [ ] **Teams administrator** demonstrates a second meeting with no human start.
  Document the exact template or option and whether recording occurs. Obtain
  separate recording approval if required. Review any need to replace meeting
  read access with `OnlineMeetings.ReadWrite.All` before granting it.
  If unsupported, retain manual start and mark unattended capture blocked.
- [ ] **DevOps** tests bounded automatic drafting, stalled-job alerts, credential
  rotation, worker restart, failed deployment and recovery. Verify disabled
  workers cannot replay stale invitations or send transcripts to AI.
- [ ] **Release owner** reviews all nine tests on the VM and remote development
  deployment as applicable. Require separate production authorisation. Repeat
  1A–1E with a dedicated production identity and controlled test recipients
  before widening scope. Record support contacts and the next access review.

**Rollback** — Disable new integration work, stop workers and preserve mappings
and pending jobs for reconciliation. The organiser reviews outstanding events
before cancelling or resuming them. Continue manual minutes. IT revokes pilot
credentials, removes dedicated grants and restores prior policy assignments
when retiring access. Verify denial and apply agreed retention and hold rules.
