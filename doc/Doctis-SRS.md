**Doctis**

Software Requirements Specification

---

| **Item** | **Detail** |
| --- | --- |
| Version | 1.1 (draft) |
| Date | 23 November 2026 |
| Prepared by | Sandeep |
| Status | Draft — partial owner review incorporated |

**Document control**

**Revision history**

| **Version** | **Date** | **Author** | **Changes** |
| --- | --- | --- | --- |
| **1.0** | 17 November 2026 | Sandeep | Issued for review |
| **1.1 (draft)** | 23 November 2026 | Editorial incorporation of owner review | Incorporated the complete DOCX comments RD1–RD28, cross-checked against the PDF; retained proposed changes and implementation questions for resolution. |

**Reviewers and sign-off**

| **Role** | **Name** | **Signature** | **Date** |
| --- | --- | --- | --- |
| Product owner |  |  |  |
| Engineering lead |  |  |  |
| QA lead |  |  |  |

**Review basis**

This draft incorporates the complete comments in the original version 1.0 DOCX,
cross-checked against the PDF export. The DOCX contains 28 comments, including
two replies, and no tracked insertions or deletions.
The owner stopped reviewing at the start of section 4 (RD28); this is not a
completed review or sign-off. Proposed changes and questions are identified in
section 9 and in the [review disposition record](Doctis-SRS-REVIEW.md).
A requirement states intended behaviour, not proof that the current software
implements it. The review record distinguishes source findings from proposals.

**Contents**

- 1. Introduction
  - 1.1 Purpose
  - 1.2 Scope
  - 1.3 Who should read this
  - 1.4 How to read the requirements
  - 1.5 Glossary
- 2. System overview
  - 2.1 Product perspective
  - 2.2 User roles
  - 2.3 Operating environment
  - 2.4 Assumptions and constraints
- 3. Documents and issues
  - 3.1 Document records
  - 3.2 Naming rules
  - 3.3 Status workflow
  - 3.4 Issues
  - 3.5 Primary file
  - 3.6 Publishing
  - 3.7 Licences
- 4. Users, meetings and the AI Assistant
  - 4.1 Signing in and accounts
  - 4.2 My View and the user profile
  - 4.3 Organisational chart
  - 4.4 Meetings
  - 4.5 AI Assistant and knowledge base
- 5. Documentation Topics
  - 5.1 Switching Topics on and managing catalogues
  - 5.2 Applicability and tagging
  - 5.3 Milestones, expectations and assessment
  - 5.4 Profile, readiness and snapshots
- 6. Git repositories
  - 6.1 Repositories and push policies
  - 6.2 Clone access and tokens
  - 6.3 Bringing in an existing repository
  - 6.4 Source records
  - 6.5 Repository Files and registration
  - 6.6 Git LFS
- 7. Administration and configuration
  - 7.1 Users and responsibilities
  - 7.2 Projects and repositories
  - 7.3 Configuration settings
- 8. Non-functional requirements
- 9. Open points

# 1. Introduction

## 1.1 Purpose

This specification sets out what Doctis needs to do. It is meant to be the single place the team goes to when agreeing scope, writing test cases or checking whether a behaviour is a bug or a feature.

Doctis is a document-control and corporate-information registration system. It originated as a fork of MantisBT and has substantially extended that code and database schema; the inherited components provide a framework within Doctis, rather than a separate MantisBT application or plug-in host. A document record may identify an externally stored item, a physical publication or content held in Doctis's optional Git storage backend. For Git-backed content, authors can work through Git clients or the Doctis upload interface, while approval remains an authorised Doctis workflow action.

## 1.2 Scope

The following areas are covered:

- document records, ownership and the review workflow

- issues raised against documents

- primary files, drafts and promotion

- publishing documents to a project website

- licences (qualifications held by users)

- user profiles and the organisational chart

- meetings, minutes and actions

- the AI Assistant and its knowledge base

- Documentation Topics and milestone readiness

- git hosting, source releases and Git LFS

- administration and configuration

Inherited functions such as accounts, filters and email notifications form part of Doctis. This initial specification concentrates on document-control behaviour and extensions; it is not yet an exhaustive specification of every inherited function.

## 1.3 Who should read this

Developers building or maintaining Doctis, testers writing acceptance tests, QA staff checking the system against the quality process, and project managers who need to know what the tool will and will not enforce.

## 1.4 How to read the requirements

- "Shall" means the requirement is mandatory. "Should" is recommended. "May" is optional.

- Each requirement has an ID with a short area prefix: DOC, ISS, FILE, PUB, LIC, USR, MTG, AI, TOP, GIT, ADM and NFR. Numbers are left with gaps on purpose so new items can be slotted in later.

- Access levels quoted are the baseline defaults. Thresholds, level labels and numeric mappings can be customised, but changes to the agreed baseline require an approved business case. Changing stored numeric mappings also requires a data-migration or rebuild plan; changing a label alone does not inherently require a rebuild.

- Text in `monospace` is an exact name: a setting, file, command or git ref.

- Angle brackets such as `<id>` or `<project>` are placeholders for a real value.

- Square-bracket values such as [myself], [none] and [no Topic] are filter options exactly as they appear on screen.

- An arrow in a menu path, for example Manage > Projects, means open the first item and then the second.

## 1.5 Glossary

| **Term** | **Meaning** |
| --- | --- |
| Document | A registered corporate information item such as a drawing, report, specification, source tree or physical book. It has a metadata record and workflow; its content may be held in Doctis, on an external service or in a physical collection. |
| Issue | A problem, question or action raised against a document. Underneath, this is a MantisBT bug. |
| On Record | The recorded version of a document's primary file; for Git-backed content it points to a specific commit. Approval is a workflow decision, and its relationship to draft promotion remains subject to OP-9. Externally held items are identified through their reference and version metadata. |
| Draft | A newer version of the file that has not been promoted yet. |
| Reference | An identifier for the registered item, such as an external URL, a Git commit SHA, a catalogue number or the ISBN of a physical book. |
| Licence | An informational record of a user's licence, clearance or qualification. The primary intended use case is tracking export-control licences; it can also record other credentials. Registration does not grant the underlying licence or access to restricted material. This is separate from software licensing. |
| Approved-version pin | A git ref managed by the server, `refs/doctis/approved/<id>/<n>`, that keeps an approved commit alive permanently. |
| Tracking line | A source record that follows a branch. |
| Frozen release | A source record pinned to one commit. |
| Topic | A numbered class in a documentation catalogue, for example in STD-ENG-004. |

# 2. System overview

## 2.1 Product perspective

Doctis combines document registration and control with issue tracking inherited from its MantisBT origins. Git hosting is optional: a record can index an item stored in any suitable external or physical medium, with its reference, edition and revision identifying the official company information item. For content held in the Git backend, subsequent uploads and pushes produce Drafts without silently replacing the On Record version. Initial registration and controlled workflows have their own rules. The proposed relationship between approval and draft promotion is recorded in OP-9.

## 2.2 User roles

| **Level** | **Value** | **What they can do by default** |
| --- | --- | --- |
| VIEWER | 10 | See document metadata, nothing more |
| REPORTER | 25 | Open and download primary files, raise issues, see Topics |
| UPDATER | 40 | Edit document records and upload a replacement Draft |
| DEVELOPER | 55 | Add and edit notes, tag Topics, clone and push to git, register source records |
| MANAGER | 70 | Promote Drafts, publish, manage licence requirements, set owners, decide Topic applicability, assess, take snapshots, see every meeting, review the knowledge base |
| ADMINISTRATOR | 90 | Everything, plus push policies, Topic catalogues, the Git Store and deleting users |

The labels and numeric values above are the agreed baseline for this specification, not immutable platform constants. Customising them requires the change control described in section 1.4.

Some roles are tied to a particular record rather than to an access level. A meeting has a chair, a minute taker and an organiser. A document has an Owner and an Assigned To. Outside of people, the AI Assistant (backed by the Anthropic API) and ordinary git clients also interact with the system.

## 2.3 Operating environment

- Runs as a PHP web application derived from, and substantially extending, MantisBT. Doctis is a fork, not a MantisBT plug-in. Configuration lives in `config/config_inc.php`.

- Git is served over HTTPS under `/git/`, and Doctis also acts as the Git LFS server.

- Publishing needs pandoc 3. PDF output additionally needs the TeX packages.

- Repeating meetings rely on `scripts/meeting_schedule.php` running from cron every hour.

## 2.4 Assumptions and constraints

- The current list of document statuses is a working set. It will change once the QMS approval workflow is agreed. A possible future scope is general engineering-project review, approval and release workflow management; this is a direction for further requirements work, not a claim of delivered functionality.

- Licence records are self-maintained information about who holds which credentials, primarily export-control licences. They help staff select suitably authorised reviewers and responsible persons; they do not confer a licence or grant access. Properly restricted material shall remain in an external storage service or other medium that enforces its access rules, unless Doctis is separately assessed and approved for that security use. Doctis can register and reference the material. Ordinary Doctis project membership and visibility rules still apply to its records; they are not a substitute for that external security boundary. Existing licence-related workflow checks require reconciliation under OP-2.

- Topic coverage and readiness say whether the documentation is there and good enough. They do not approve documents, gates or releases, and should not be read as doing so.

# 3. Documents and issues

The document record is the centre of the system. It has a unique system-assigned ID, a title and an audit history. It can also carry document metadata, responsibility fields, a reference, a status and an optional primary file. Registering a document does not require its content to be uploaded or stored in Doctis.

## 3.1 Document records

| **ID** | **Requirement** |
| --- | --- |
| **DOC-01** | Document records shall be kept separate from issues. Each document has its own metadata and status workflow, with optional internal file storage or references to externally held content. |
| **DOC-02** | Only Document Title is mandatory document-identifying input when registering an item. Number, Reference, Revision, Author, Publisher, Classification, Category and the primary file are optional document metadata. A Number, like Revision or Edition, records an item's own designation when it has one; it is not the database identity. Titles and document numbers need not be unique. Every registration receives a unique, system-assigned database ID; project selection and access are still governed by the registration context. |
| **DOC-03** | Three people are recorded separately: Created by (never changes), Owner (accountable for the document) and Assigned To (whoever is working on it now). |
| **DOC-04** | A user meeting the document-ownership eligibility and claim thresholds shall be able to claim ownership for themselves, including taking over an already-owned document, and release their own ownership. An eligible self-claim shall not require the previous owner's approval or intervention by a third party; ownership records accountability rather than an exclusive editing lock. Users with the appropriate assignment rights shall be able to claim or release the current task assignment. Every change is audited. The current difference between unowned claims and takeovers is tracked in OP-7. |
| **DOC-05** | Managers and above can set another person as owner, including clearing an existing owner, and can use bulk Set Owner. Bulk responsibility transfer supports staff departures and changes of department or project; it is distinct from routine self-claiming. **Proposed change from RD12:** disabling a user should automatically transfer their responsibilities to their registered manager/supervisor. The current confirmation-based transfer and the scope and safeguards for the proposed automatic transfer require reconciliation under OP-13. Historical attribution shall be preserved. Archived records retain the responsibility requirement in DOC-13. |
| **DOC-06** | Every change of Owner or Assigned To shall be recorded in History with the actor and time. Ownership changes shall notify the previous and new owners, where applicable, through the configured notification system, so that a takeover is visible and can be challenged or reversed by an authorised user. |
| **DOC-07** | The Reference is shown in one of three ways depending on its type: a hyperlink for an external ID, a download link showing the first 8 characters for a git SHA, or plain text for an ISBN or catalogue number. |
| **DOC-08** | For files stored in Git, the Reference follows the On Record commit automatically. While a primary file is registered, that Git reference is system-managed rather than editable by hand. This does not prevent maintaining the separate Link URL. |
| **DOC-09** | A document can have an optional Link URL, independent of the Reference and primary file. Publishing through the internal pipeline populates this URL automatically, subject to the unpublishing behaviour in PUB-05. |
| **DOC-10** | The Edit Document form groups its fields under Document, Record, People and Description, then shows any custom fields and an optional change note. |
| **DOC-11** | The Owner field on the edit form is locked until the user clicks [Edit] next to it. This makes the action deliberate; it is not a guarantee against accidental changes and does not replace server-side permission checks or the history trail. |
| **DOC-12** | The status drop-down only offers moves that the workflow allows from where the document is now. |
| **DOC-13** | Documents in a read-only status, such as archived, cannot normally be edited, but an authorised user shall still be able to replace the owner. An archived record shall retain a current responsible person accountable for its custody. |
| **DOC-14** | Every field change is written to History with the old value, new value, user and time. |
| **DOC-15** | The document list shows priority, ID, counts of notes, attachments and open issues, category, status, owner, assignee, last updated, title, number, revision and reference. |
| **DOC-16** | The list can be filtered by status, number, revision, reference, Owner (including [myself] and [none]) and Created by. |
| **DOC-17** | Document notes can be disabled site-wide. **Proposed enhancement:** notes should support threaded replies. Threading was questioned in the review and is not established by the current flat note model; see OP-8. |

## 3.2 Naming rules

| **ID** | **Requirement** |
| --- | --- |
| **DOC-20** | Project, tag, user and custom-field names must be unique across the whole system, ignoring case. Sub-projects come from the same pool as projects, so a sub-project cannot have the same name as its parent. |
| **DOC-21** | Licence names must be unique once case, spaces, hyphens and punctuation are ignored. "First Aid" and "first-aid" count as the same name. |
| **DOC-22** | Category and version names only need to be unique inside their own project. |
| **DOC-23** | Repository folder names are built from the letters and digits of the project name plus a fixed ID. Punctuation in a project name can therefore never change where files are stored. |

## 3.3 Status workflow

Out of the box, a document moves through these statuses in order: pending, received, triage, JoS, assigned to, review, draft, independent review, approved, incorporated and archived.

| **ID** | **Requirement** |
| --- | --- |
| **DOC-30** | The status sequence shall be configurable, and ship with the eleven statuses listed above. |
| **DOC-31** | The stored values for draft (165) and approved (180) must not change. These two were renamed from rework and accepted on 13 October 2026, and existing records depend on the numbers. |
| **DOC-32** | Status can be changed from the Update Document page and from the quick-status buttons on the document view. |

## 3.4 Issues

| **ID** | **Requirement** |
| --- | --- |
| **ISS-01** | The issue report form shall have an optional Document field. An issue may concern a specific document or be a generic project issue with no linked document. Report Issue on a document page provides the document context. |
| **ISS-02** | An issue linked to a document shows that document's title, current reference, number, revision and release date. |
| **ISS-03** | The document list shows how many open issues are linked to each document. Clicking the number opens the issue list already filtered. |
| **ISS-04** | Default severities are comment, query, minor and major. |
| **ISS-05** | Severity, Reproducibility and Resolution are issue fields and shall not be shown on View Document. |

## 3.5 Primary file

| **ID** | **Requirement** |
| --- | --- |
| **FILE-01** | The Primary Document panel always shows an On Record row. If there is a staged upload or a git change waiting for that document, a Draft row appears under it. |
| **FILE-02** | Replace Document (UPDATER and above) creates a Draft, or replaces the existing one. It does not touch On Record or the Reference. |
| **FILE-03** | Promote Draft currently requires MANAGER or above and makes the selected Draft the On Record version, including filename, content and Reference. Automatic promotion on approval, and whether manual promotion itself constitutes approval, remain proposed workflow changes under OP-9. |
| **FILE-04** | Promotion shall use the recorded Git-backed Draft and check that it is still current for the document path. A stale staged Draft or a Draft changed since confirmation shall not be silently promoted. Refresh and review the intended repository revision when needed; a file already present in the Git store shall not require re-upload solely to be promoted. Browser upload remains an alternative for users who do not work through an external Git clone. |
| **FILE-05** | A manager can currently apply a named Git tag to the On Record commit. **Proposed change:** make this action available to DEVELOPER users; confirm the access policy under OP-10 before treating the lower threshold as the baseline. |
| **FILE-06** | Download always gives the On Record version. Download Draft Version gives the Draft so the two can be compared. |
| **FILE-07** | The current primary-file access threshold defaults to REPORTER. **Proposed target:** users who can see a document record, including VIEWER users, should be able to view and download its file. Private-project membership and document visibility checks must still apply. Confirm the proposed baseline change under OP-11. |
| **FILE-08** | Every upload and promotion is logged in History with the commit SHA and filename. |
| **FILE-09** | Moving a document to another project commits the On Record file into the target repository, makes it On Record there, updates the Reference and removes it from the old repository. |
| **FILE-10** | A move is refused while the document has a Draft, and the user is told why. |
| **FILE-11** | Freeze stops a git-backed document from picking up new Drafts. Unfreeze reverses that. Both actions are logged. |

## 3.6 Publishing

| **ID** | **Requirement** |
| --- | --- |
| **PUB-01** | A manager can publish the On Record version of a Markdown document by rendering its content into a read-only HTML page on the project website. The output follows the repository path with an `.html` extension; this is content conversion, not renaming the source file. When PDF generation is enabled, the website also links to the generated PDF described in PUB-04. |
| **PUB-02** | Every published page carries a document-control block: number, title, revision, status, classification, owner, approver and approval date, effective date, next review date, On Record commit and time of publishing. |
| **PUB-03** | Site navigation and the index of published documents are rebuilt each time something is published. |
| **PUB-04** | When PDF output is switched on, a PDF is produced as well. Each page shows the number, revision, status, classification, "Page X of Y" and the line "UNCONTROLLED COPY WHEN PRINTED OR TRANSMITTED". |
| **PUB-05** | Publishing fills in the document's URL field. Unpublishing clears it, unless someone has changed the URL in the meantime. |
| **PUB-06** | If the document is promoted again or its status changes after publishing, the Published row shows "out of date" and offers Republish and Unpublish. |
| **PUB-07** | Publish All Documents publishes every eligible document in the project and in any sub-projects that share the same site. It works in steps that can be resumed, and finishes with a list of what was published, what failed and what was skipped, each with a reason. |
| **PUB-08** | The following are never published: private documents, licence-restricted documents, non-Markdown files, files tracked in LFS, and Drafts. |
| **PUB-09** | Deleting a document, or moving it to a project with a different site, takes its published page down. |

## 3.7 Licences

| **ID** | **Requirement** |
| --- | --- |
| **LIC-01** | **Target workflow, still being refined:** users shall maintain their own licence register, including recording an application and updating it to acquired or held after the external licensing authority grants the licence. A Doctis administrator does not grant the external licence. The intended authority-administration function is to send an application email to the licensing authority; completing that workflow and defining its states remain subject to OP-12. Pending applications are currently distinguished in brown. |
| **LIC-02** | Managers and above can add or remove licence requirements on a document. |
| **LIC-03** | Nobody can be made Owner of a document unless they hold every licence that document requires. |
| **LIC-04** | Licence entries are informational and shall neither grant a security clearance nor grant access to restricted content. Licence requirements do not prevent ordinary viewing or downloading in Doctis; project access and document visibility rules still apply. Properly restricted content shall be held in a separately controlled medium, with Doctis serving as its register or index. Reconcile existing licence-related workflow checks under OP-2. |

The licence feature is a work in progress. LIC-03 and the licence-based exclusion
in PUB-08 describe existing checks that need explicit review against the
informational-register intent; their presence must not be interpreted as proof
that Doctis is approved to store export-controlled material.

# 4. Users, meetings and the AI Assistant

> **Review checkpoint (RD28):** the owner's PDF review stops at this heading.
> The requirements from this section onward have not been accepted by that
> partial review. Section 9 also records follow-up questions raised earlier.

Profile data drives the org chart, decides who gets meeting invitations and gives the AI Assistant its context. If profiles are incomplete, those features suffer, so profile quality matters more here than in a typical tracker.

## 4.1 Signing in and accounts

| **ID** | **Requirement** |
| --- | --- |
| **USR-01** | Users can sign in with either their username or their primary email address, in any letter case. The same permissions and failed-attempt limits apply either way. |
| **USR-02** | Signing in with an email only works if that address belongs to exactly one enabled account. If the text typed is an exact username, the username wins. |
| **USR-03** | Email sign-in can be turned off with `$g_email_login_enabled`. |
| **USR-04** | New users can sign up with a username and email address and are sent a link to set their password. |
| **USR-05** | Usernames are 2 to 20 characters long and may contain lowercase letters, digits, full stops, hyphens and underscores. They must start with a letter and end with a letter or digit. Capitals are converted to lowercase. Email addresses, spaces and reserved names are rejected. |
| **USR-06** | Sign-up is only open to approved email domains. Staff domains do not see the captcha. |

## 4.2 My View and the user profile

| **ID** | **Requirement** |
| --- | --- |
| **USR-10** | My View has these tabs: My Issues, My Documents (owned, assigned, unassigned, created and recent), My Meetings, My Configuration and Organisational Chart. |
| **USR-11** | The profile holds real name, position, department, phone, company, timezone, Reports To, alternative manager, Meeting Invites (all, departmental or never, defaulting to all) and notification email. |
| **USR-12** | The timezone on the profile and the one in Account Preferences are kept in step. Changing one changes the other. |
| **USR-13** | Administrators can edit the same profile fields from Manage Users without having to log in as the user. |
| **USR-14** | Administrators maintain the list of companies. Names are unique. A company can be disabled but never deleted. "Not specified" is reserved and always enabled. |

## 4.3 Organisational chart

| **ID** | **Requirement** |
| --- | --- |
| **USR-20** | The chart includes every enabled user who has a real name filled in, arranged by Reports To. Managers who are not registered users appear as dashed boxes marked external. |
| **USR-21** | If someone's manager is left off the chart, they appear under their alternative manager instead, or at the top level if there is none. |
| **USR-22** | PDF / Print produces the whole chart, including branches that are scrolled out of view. |
| **USR-23** | Export CSV (Visio) writes UTF-8 rows with a unique Employee ID, Name, Reports To, Title, Department, Company and, for external rows, Type. Any reporting loops in the data are kept as they are. |

## 4.4 Meetings

| **ID** | **Requirement** |
| --- | --- |
| **MTG-01** | A user plans a meeting by describing it to the AI Assistant in a single sentence. The person asking becomes the chair and the first person named becomes minute taker. |
| **MTG-02** | Only users whose Meeting Invites setting allows it are invited. Anyone else mentioned is added as a named guest. |
| **MTG-03** | Once confirmed, the agenda is saved as a controlled document in the meeting project's repository using template TMPL-SYS-001, with a reference such as MIN-QA-20261020. It goes straight On Record and is emailed out with a calendar invitation. |
| **MTG-04** | My Meetings lists upcoming and past meetings with the user's role, the participants and the status. Managers can see all meetings, not just their own. |
| **MTG-05** | Draft minutes are due two working days after the meeting. Anything overdue is shown in red. |
| **MTG-06** | Saving the minutes creates a Draft revision, which is emailed to participants. They have three working days to send corrections. |
| **MTG-07** | When the chair clicks Approve Minutes, the minutes are promoted to On Record, the status is set to approved, the release date is filled in and participants are emailed. |
| **MTG-08** | On approval, each action in the minutes becomes an issue linked to the meeting document and assigned to the action owner with its due date. If the owner is not a member of the project, they are added. |
| **MTG-09** | Change Meeting and Cancel Meeting notify everyone invited. A cancellation goes out as a proper calendar cancellation. |
| **MTG-10** | Plan Next Meeting carries over the attendees, location, format, an item to approve the previous minutes and any actions still open. |
| **MTG-11** | A meeting can repeat weekly, fortnightly or monthly. The next one is created automatically a few days before it is due and invitations are sent. |
| **MTG-12** | Every meeting is stored with a named timezone. Repeating meetings stay at the same local time when the clocks change. |
| **MTG-13** | A local time that does not exist because of a clock change cannot be booked. A local time that happens twice requires the user to pick which one. If a repeating series hits either case, automatic scheduling stops until someone sorts it out. |
| **MTG-14** | Calendar (`.ics`) files use UTC times. |

## 4.5 AI Assistant and knowledge base

| **ID** | **Requirement** |
| --- | --- |
| **AI-01** | The Assistant has Help, Meeting and Knowledge tabs. SOP and Other tabs exist but are not active yet. |
| **AI-02** | Answers are based on the pages the user is allowed to open, the built-in user manual and the knowledge base. Nothing else. |
| **AI-03** | Conversations are kept between visits. Starting a new conversation archives the old one rather than deleting it. Meeting conversations are stored separately from general ones. |
| **AI-04** | Conversation History lets users read their past conversations and download them as JSON together with diagnostics (prompt, invitee list, raw reply, timing and any errors). Administrators can see other users' records as well. |
| **AI-05** | If an answer is wrong, the user can click Correct this and give the right answer. If the Assistant agrees, the correction is saved as an unverified knowledge-base entry and starts being used for everyone straight away. |
| **AI-06** | Anyone can add an entry. Managers can publish, edit, retire or delete entries. Publishing a correction retires the entry it replaces. |
| **AI-07** | An entry can be restricted to one project. It is then only used for users who have access to that project. |

# 5. Documentation Topics

Topics let a project sort its documents against a catalogue such as STD-ENG-004, and show whether the documentation each milestone needs actually exists and is good enough. Doctis itself is the index, so there is no separate index document to keep up to date.

## 5.1 Switching Topics on and managing catalogues

| **ID** | **Requirement** |
| --- | --- |
| **TOP-01** | Topics are off by default for the whole system, and each project has to opt in. Switching Topics off for a project hides them but keeps every tag and decision. |
| **TOP-02** | Once a project has Topic records, it stays on the same catalogue. The only way to change is a reviewed move to a new revision of that catalogue. |
| **TOP-03** | Administrators can load the bundled STD-ENG-004 Rev A catalogue. A catalogue is either Draft (editable), Published (locked; Topics can only be retired or restored, and codes are never reused) or Retired (no new projects can adopt it). |
| **TOP-04** | A catalogue can only be published if its source document is in an allowed status. By default that means approved or incorporated. |
| **TOP-05** | Topics nest one level deep and no further. A retired Topic cannot be given new tags but keeps the ones it already has. |
| **TOP-06** | New revision copies a Published catalogue into a new Draft. When a project moves to the new revision, it first sees a preview listing each code as unchanged, changed, added, retired or missing. The move is blocked if a missing code still has records against it. |
| **TOP-07** | After the move, expectations on changed Topics need to be reassessed and the profile needs authorising again. Existing snapshots keep pointing at the old revision. |

## 5.2 Applicability and tagging

| **ID** | **Requirement** |
| --- | --- |
| **TOP-10** | Every Topic is Applicable, Not applicable or Undecided, starting as Undecided. Choosing Not applicable needs a reason. All decisions are kept with who made them and when. |
| **TOP-11** | A document can be tagged to a Topic as Whole Topic or Part of Topic, with optional section numbers. Tagging can be done from the document panel, the Topics page, a Topic's own page, the create form or with bulk Add Topic. |
| **TOP-12** | If bulk Add Topic includes documents that are already tagged, those are reported as failed and left alone. |
| **TOP-13** | A document can have many Topics and a Topic many documents. Every tag change is logged in the document history. |
| **TOP-14** | The Topics page shows, for each Topic, what is required, which documents are tagged and the coverage: Complete (declared), Partial, No documents or Not applicable. Totals appear at the top and there is a section for untagged documents. |
| **TOP-15** | Coverage is worked out from each Topic's own tags only. Child Topics do not count towards their parent, and a parent marked Not applicable has no effect on its children. Archived documents are shown struck through and are not counted. |
| **TOP-16** | Documents the user cannot see are included in the counts but not named. |
| **TOP-17** | The document list has a Topics column, with whole-Topic tags in bold and details on hover. There is also a Topics filter that includes [no Topic]. Filtering on a parent Topic includes its children. |
| **TOP-18** | Printed and CSV output includes the project, catalogue, who generated it, when, and a note that it reflects the live state. It only shows what the user is allowed to see. |
| **TOP-19** | A project can tag and use as evidence a document that belongs to another project. That document's page lists every project using it. |

## 5.3 Milestones, expectations and assessment

| **ID** | **Requirement** |
| --- | --- |
| **TOP-20** | Project managers can load the STD-ENG-004 milestone list or create their own, and mark each milestone as achieved. The current milestone is the first one not yet achieved. Order is what counts, not dates. |
| **TOP-21** | An expectation records what information is needed, who owns it, the milestone from which it is due and the maturity required (Draft, Under Review or Approved). Each change creates a new revision. |
| **TOP-22** | Only documents in the project that are tagged with the Topic can be linked as evidence. Removing the tag removes the link too. |
| **TOP-23** | Authorised assessors record Adequate or Gap with a reason. The exact version of each evidence document is captured at that moment: the On Record commit, or the edition and revision. |
| **TOP-24** | To assess, a user must meet the assess threshold and hold any licences configured for that Topic code. Administrators do not automatically get these licences. |
| **TOP-25** | At the selected milestone each expectation has exactly one state, with the reason shown: Not due, Reassessment required, Missing, Gap, Pending or Satisfied. |
| **TOP-26** | Maturity is derived from document status using a configurable mapping. By default, anything up to draft counts as Draft, review and independent review count as Under Review, and approved and incorporated count as Approved. A higher maturity meets a lower requirement. |
| **TOP-27** | If the evidence has no identifiable version, the expectation stays Pending. |
| **TOP-28** | Each Topic is Satisfied, Incomplete, Not due or No expectations. A child Topic never changes the state of its parent. |

## 5.4 Profile, readiness and snapshots

| **ID** | **Requirement** |
| --- | --- |
| **TOP-30** | The profile can only be authorised when every Topic has a decision, every applicable Topic has at least one expectation and every expectation has an owner. Each authorisation creates a numbered revision. |
| **TOP-31** | If the profile is edited after authorisation, it shows "Changed since authorisation". Achieving milestones, linking evidence and recording assessments are not treated as profile edits. |
| **TOP-32** | Readiness at the selected milestone is one of Ready, Not ready, No expectations due or Profile unresolved. |
| **TOP-33** | A snapshot freezes the decisions, documents, expectations, states, reasons, evidence versions, assessments, readiness and profile revision. It carries a SHA-256 fingerprint, flags any mismatch and can never be changed afterwards. |
| **TOP-34** | Opening a snapshot does not reveal the names of documents the user cannot see today. |
| **TOP-35** | An Activity log lists every Topic action with who did it and when. |
| **TOP-36** | If someone else has changed a decision, expectation, evidence set or profile since the page was loaded, the save is refused and the user is asked to reload. |

# 6. Git repositories

This section applies to content stored in the optional Git backend. Items registered by an external reference, including physical publications, do not require a Doctis-hosted file or Git clone. For Git-backed content, users with the required repository access can use normal Git clients, while Doctis maintains its recorded versions and approved-commit pins.

## 6.1 Repositories and push policies

| **ID** | **Requirement** |
| --- | --- |
| **GIT-01** | A top-level project and its sub-projects share one repository by default. A sub-project may be given its own. |
| **GIT-02** | Repositories are named `<project-name>-r<N>`. N is fixed for life. The name part follows the project if it is renamed, and the old address keeps working. |
| **GIT-03** | Repositories are served at `https://<server>/git/<project>-r<N>.git`. |
| **GIT-04** | Every time a version goes On Record, a permanent ref `refs/doctis/approved/<id>/<n>` is created, numbered per document. |
| **GIT-05** | Pushes to anything under `refs/doctis/*` are always refused, whatever the push policy. |
| **GIT-06** | Each repository has one push policy: Document control (the default) or Source repository. |
| **GIT-07** | Under Document control, force-pushes, deleting branches or tags and moving tags are all refused. Source repository allows them. |
| **GIT-08** | When a push is refused, the message names the ref and says why. |
| **GIT-09** | A push that changes a registered document's file creates or updates the Draft for that document only. On Record is never changed by a push. |

## 6.2 Clone access and tokens

| **ID** | **Requirement** |
| --- | --- |
| **GIT-10** | Clone Repository creates an API token, shows a clone command ready to copy, and offers clone scripts for both `.sh` and `.cmd`. |
| **GIT-11** | Git only accepts a username and API token. Account passwords are rejected. |
| **GIT-12** | A token is shown once and only a hash of it is stored. Clicking Clone again adds another token. The user can choose to revoke the older ones and is told what will stop working if they do. |
| **GIT-13** | Users can see and revoke their tokens under My Account > API Tokens. |
| **GIT-14** | Requests without credentials get a 401 response with `WWW-Authenticate: Basic realm="Doctis Git"`. |
| **GIT-15** | Clone and push are checked against the project that owns the repository, with separate thresholds for reading and writing. Being a member of a child project does not give access to the parent's repository. |

## 6.3 Bringing in an existing repository

| **ID** | **Requirement** |
| --- | --- |
| **GIT-20** | Administrators create a project's repository and choose its policy. The Repository tab shows it as empty until the first push. |
| **GIT-21** | Push Existing Repository walks the user through the steps: installing git, getting a token, `.gitignore`, LFS, the push itself and the usual errors. The commands use the repository's real address, and the user can create a token and have it dropped straight into them. |
| **GIT-22** | History, branches and tags pushed in this way arrive exactly as they were. |

## 6.4 Source records

| **ID** | **Requirement** |
| --- | --- |
| **GIT-30** | If a project has source releases switched on, a document with no primary file offers Register Source Release. The user picks a branch and can optionally give a commit, a subfolder and a release note. |
| **GIT-31** | A source record is either a Tracking line, which follows the branch and offers a new Draft on each push, or a Frozen release, which is pinned to one commit and never gets Drafts. |
| **GIT-32** | Download returns the recorded tree as a zip containing a single folder named after the repository and commit, with file permissions and symlinks kept. Adding `format=tar.gz` returns a tarball instead. |
| **GIT-33** | Promoting a line's Draft pins it as the next approved version. All the earlier approved versions stay pinned and can still be downloaded. |
| **GIT-34** | Cut Release creates a separate frozen release document. The revision must be unique within the line (ignoring case) and a release date is required, defaulting to today. Owner, assignee, status, category and classification are copied from the line. Both documents record the cut in their history. |
| **GIT-35** | The release commit must be part of the line's branch history. If it is not, Register Source Release and Cut Release explain why and nothing is created. |
| **GIT-36** | If a released commit later drops out of the branch history, or the branch is deleted, the release can still be downloaded and its page explains what happened. |
| **GIT-37** | The document list has a Kind column and filter with four values: document, frozen document, source line and source release. |

## 6.5 Repository Files and registration

| **ID** | **Requirement** |
| --- | --- |
| **GIT-40** | Anyone who can clone can use Repository Files to browse folders, download files (with real LFS content) and page through the history of the repository, a file or a folder, including files as they were at older commits. |
| **GIT-41** | The page lists what is registered, including paths that do not exist at the selected commit, and has a Registration gaps list of files not yet registered. |
| **GIT-42** | Register is only offered for unregistered files on the default branch, and only to users who can create documents. It opens Create Document with the path already filled in. |
| **GIT-43** | A registered file is pinned to the commit that last changed it. |
| **GIT-44** | Any file type can be registered. |
| **GIT-45** | For Markdown files, frontmatter fields (`doc_id`, `title`, `revision`, `status`, `author`) pre-fill the form. Register all N registers every file with frontmatter in one go. |
| **GIT-46** | Files that sit inside a registered source record are left out of the gaps list and Register all by default. They can still be registered one at a time. |
| **GIT-47** | Documents held in a Source repository show the warning "Source repository: not under full document control" on their page, when registering, when promoting and when moving to an approved status. The warning does not block anything. |

## 6.6 Git LFS

| **ID** | **Requirement** |
| --- | --- |
| **GIT-50** | Doctis is the LFS server for its own repositories and accepts the same token as git. |
| **GIT-51** | Documents backed by LFS files show the real file size and download the real file, not the pointer. |
| **GIT-52** | Whole-repository archive downloads may contain LFS pointers rather than the files themselves. |

# 7. Administration and configuration

Administration is designed around keeping the audit trail intact. Users are disabled rather than deleted, repositories outlive the projects that created them, and responsibilities are handed over deliberately rather than left hanging.

## 7.1 Users and responsibilities

| **ID** | **Requirement** |
| --- | --- |
| **ADM-01** | A disabled user cannot log in or receive email and no longer appears in people pickers or the org chart. Their name stays on every record, shown struck through, and their username and email stay reserved. |
| **ADM-02** | Deleting a user is an administrator action controlled by `$g_delete_user_threshold`. |
| **ADM-03** | Prune Accounts only removes accounts that have never logged in. |
| **ADM-04** | Disabling a user who still holds responsibilities opens Transfer Responsibilities. This lists their owned and assigned documents, issues, meetings they chair, open meeting actions, Topic expectations and categories where they are the default assignee. |
| **ADM-05** | Transfer suggests the user's Reports To manager as successor. Items the successor is not allowed to hold are skipped and reported. Creator fields are never changed. The transfer page can still be reached from the user's page later on. |

## 7.2 Projects and repositories

| **ID** | **Requirement** |
| --- | --- |
| **ADM-10** | Every project names an Owner. Sub-projects inherit it unless they set their own. A disabled owner is treated as no owner. The project list shows the owner. |
| **ADM-11** | The project owner is suggested as successor during transfers, and becomes Owner of new documents when the person creating them is not allowed to own documents. |
| **ADM-12** | Projects have a free-text Classification field. It is stored but not used for anything yet. |
| **ADM-13** | Give this project its own repository is refused once the project already keeps documents in an inherited repository. |
| **ADM-14** | Only administrators can set the push policy, and only on the project that owns the repository. Manage > Projects shows each project's repository and policy. |
| **ADM-15** | Manage > Git Store (administrators only) shows files, registered documents and their states, commits, refs and approved pins across all repositories, and allows registration in any of them. |
| **ADM-16** | Deleting a project does not delete its repository. The repository shows as unowned and can only be removed with an explicit Remove repository, which deletes the working copy and the LFS objects. |
| **ADM-17** | Backup Git Store includes the LFS objects. |

## 7.3 Configuration settings

The settings below control the Doctis-specific behaviour. All are set in `config/config_inc.php`.

| **Setting** | **What it controls** | **Default** |
| --- | --- | --- |
| `$g_email_login_enabled` | Sign-in by email address | ON |
| `$g_dwg_primary_document_threshold` | Who can view or download primary files | REPORTER |
| `$g_dwg_view_page_fields` | Optional fields on View Document. Remove dwgnotes to turn notes off. | Includes classification |
| `$g_qms_url, $g_qms_icon` | Link to an external QMS in the sidebar | Empty (link hidden) |
| `$g_dwg_publish_roots` | Website folders that can be published to | Empty (publishing off) |
| `$g_dwg_publish_threshold` | Who can publish | MANAGER |
| `$g_dwg_publish_pdf_papersize` | PDF paper size | letter or a4 |
| `$g_topics_enabled` | Whether Topics are available at all | OFF |
| `$g_manage_topic_threshold` | Managing catalogues | ADMINISTRATOR |
| `$g_topic_profile_threshold` | Switching Topics on and deciding applicability | MANAGER |
| `$g_topic_tag_threshold` | Tagging documents | DEVELOPER |
| `$g_topic_view_threshold` | Seeing Topics | REPORTER |
| `$g_topic_assess_threshold` | Recording assessments | MANAGER |
| `$g_topic_snapshot_threshold` | Taking snapshots | MANAGER |
| `$g_topic_inactive_status` | Statuses whose tags are not counted | archived |
| `$g_topic_catalogue_publish_status` | Source document statuses that allow a catalogue to be published | approved, incorporated |
| `$g_topic_maturity_map` | Mapping from status to maturity | As in TOP-26 |
| `$g_topic_assessor_licenses` | Licences an assessor needs, per Topic code | Empty |
| `$g_anthropic_api_key` | Turns the AI Assistant on | Blank (Assistant hidden) |
| `$g_meeting_project_id` | Project where meeting records are kept | 0 (none) |
| `$g_meeting_view_all_threshold` | Seeing all meetings | MANAGER |
| `$g_ai_knowledge_review_threshold` | Reviewing the knowledge base | MANAGER |
| `$g_ai_knowledge_manual_path` | Manual the Assistant reads from | MANUAL.md |
| `$g_git_http_enabled` | Remote git access | Not set |
| `$g_git_http_read_threshold` | Clone and fetch | DEVELOPER |
| `$g_git_http_write_threshold` | Push | DEVELOPER (see OP-1) |
| `$g_update_dwg_threshold` | Registering a source record | DEVELOPER |
| `$g_git_lfs_enabled, $g_git_lfs_root` | LFS and where its files are stored (must be persistent) | Not set |

The web server's upload size limit must be raised for `/git/`. Otherwise larger pushes fail with HTTP 413.

# 8. Non-functional requirements

Above everything else, controlled records must keep their integrity. Once a version is approved, neither that version nor the trail that led to it can be changed without anyone noticing.

| **ID** | **Area** | **Requirement** |
| --- | --- | --- |
| **NFR-01** | Integrity | Approved versions cannot be changed and can always be retrieved, even if the branch they came from is rewritten or deleted. |
| **NFR-02** | Integrity | Document-control repositories are append-only. Every change between approved versions, and every Draft that was reviewed, is kept. |
| **NFR-03** | Compliance | The system shall support ISO 9001:2015 clauses 7.5.2 (review and approval), 7.5.3 (protection, change control and retention) and 8.5.2 (identification and traceability). |
| **NFR-04** | Auditability | Changes to documents, ownership, assignment, files, publishing, tags, Topic records and meetings are all logged with the user and time. |
| **NFR-05** | Auditability | Who did what stays visible after people leave, because users are disabled rather than deleted. |
| **NFR-06** | Security | Git credentials are per-user API tokens, stored as hashes, shown once and revocable one by one. |
| **NFR-07** | Security | Git is served over HTTPS. The server may refuse plain HTTP. |
| **NFR-08** | Security | Where files are stored on disk never depends on names typed in by users. |
| **NFR-09** | Confidentiality | Screens, exports and snapshots never show the names of documents a user cannot see, but the counts are still correct. |
| **NFR-10** | Concurrency | Two people editing the same Topic decision, expectation, evidence set or profile at once is detected, and the second save is refused (optimistic locking). |
| **NFR-11** | Reliability | Bulk publishing runs in steps that can be resumed and reports the result for each document. |
| **NFR-12** | Reliability | Removing a repository is always an explicit action. Deleting a project never destroys repository data. |
| **NFR-13** | Time handling | Times are stored as UTC. They are displayed in each user's own timezone, and repeating meetings handle daylight saving correctly. |
| **NFR-14** | Usability | Error messages say what went wrong and what to do about it. This applies in particular to refused pushes, release-branch checks, blocked moves and name clashes. |
| **NFR-15** | Usability | Developers use their normal git client and tools. No Doctis-specific client is needed. |
| **NFR-16** | Privacy | AI diagnostics can only be seen by the owner of the conversation and by administrators, because they may contain organisational details. |
| **NFR-17** | Portability | Org chart exports are UTF-8 CSV that Visio and similar employee/manager import tools can read. |

# 9. Open points

These still need a decision. The requirements they affect should not be treated as final until they are closed.

| **ID** | **Question** | **Affects** | **Suggested way forward** |
| --- | --- | --- | --- |
| **OP-1** | What is the default access level for pushing to git? DEVELOPER and MANAGER have both been proposed. | GIT-15, section 7.3 | Agree one value with the team and make the setting and help text match. |
| **OP-2** | The review confirms that licence records are informational, not a mechanism for granting restricted-content access. How should existing ownership, publication and Topic-assessment checks be reconciled with that policy? | LIC-03, LIC-04, PUB-08, TOP-24 | Retain the agreed informational purpose and external storage boundary. Review each existing workflow check explicitly rather than assuming that a recorded licence establishes security authorisation. |
| **OP-3** | Anyone with push rights can create a Draft on any document in the repository, because push permission is not limited by path. | GIT-09, GIT-15 | Confirm this is acceptable given that promotion is still restricted to managers. |
| **OP-4** | The document status list is temporary until the QMS workflow is agreed. | DOC-30, TOP-26 | Fix the list once the QMS workflow is signed off. |
| **OP-5** | Project Classification is stored but has no effect. | ADM-12 | Define a classification scheme and what it should control. |
| **OP-6** | The SOP and Other tabs in the AI Assistant are placeholders. | AI-01 | Either specify what they should do or take them out. |
| **OP-7** | The owner intends eligible users to claim already-owned documents without prior-owner approval or third-party intervention, but the current defaults require MANAGER for a takeover and DEVELOPER for an unowned claim. | DOC-04, DOC-05, DOC-06 | Confirm the eligible claimant level and separate self-takeover from assigning ownership to others. Retain server-side eligibility checks, audit history and notification; ownership shall not imply an exclusive editing lock. Verify previous-owner notification and archived-record custody. |
| **OP-8** | Threaded document notes were questioned; the inspected note model and add path do not establish reply relationships. | DOC-17 | Treat threading as a proposed enhancement and define reply, visibility, notification and history behaviour before scheduling implementation. |
| **OP-9** | Approval should automatically promote the reviewed Draft. Should Promote Draft also constitute approval? | FILE-03, DOC-32 | Define both directions, authorised roles and status transitions. Bind the decision to the reviewed Draft commit and reject stale confirmations. Do not assume that promotion and approval are already equivalent. |
| **OP-10** | Should applying a tag to the On Record commit be available to DEVELOPER rather than MANAGER? | FILE-05 | Confirm the lower access threshold and update the tag action and tests if approved. |
| **OP-11** | Should VIEWER users be able to download primary files whenever the corresponding record is visible? | FILE-07, section 2.2, section 7.3 | Confirm the intended default, retain private-project and document-visibility checks, and align configuration, code and tests. |
| **OP-12** | The licence workflow is incomplete: personal tracking is distinct from sending an application to an external licensing authority. | LIC-01 | Define application and held/acquired states, who sends the request, the authority contact and notification behaviour. Doctis records the outcome; it does not itself grant the licence. |
| **OP-13** | RD12 describes automatic transfer to the manager/supervisor when an owner is disabled. Current software and the earlier user-lifecycle policy require an administrator to confirm the successor, with the manager only suggested. | DOC-05, ADM-04, ADM-05 | Decide whether the automatic-transfer proposal supersedes the earlier policy. Define which responsibilities “all records” covers, behaviour for missing/disabled/ineligible managers, fallback and incomplete transfers, and audit/notification requirements. Preserve creator fields and historical attribution. ADM-04/05 retain the current confirmation-based baseline until this decision is made. |
