# Doctis SRS — partial review disposition and Markdown review options

Date: 23 November 2026. Status: working review record, not an approval.

The revised [SRS](Doctis-SRS.md) incorporates the complete feedback in
[the original Word document](Doctis-SRS.docx), version 1.0, cross-checked
against [the review PDF](Doctis-SRS.pdf).
Both source files are retained unchanged. The DOCX supplies the complete text
of four comments shortened in the PDF.
There are 28 distinct numbered review items, including the replies
**RD11R10** and **RD21R20**. RD5 is repeated across two pages, not two decisions.
PDF page references below are the physical page numbers in the supplied file.

Source fingerprints (SHA-256):

- Original review PDF: `f18bf8da756ebc183b55a55d16542111e241dc9d2ed39801e458ed3d146c7277`
- Original review DOCX: `a58352ef41cdf1dc2570ab63ec33f7d00cd4abcd1af482c9acecccfcbc3d4a16`
- Original Markdown export before this revision: `b14de363b5a864e1c2a195c0a361d1a8bfb344c455004ebc69cdc2607a66cfeb`

The review stops at the start of section 4, on PDF page 11 (RD28).
Sections 4–8 have not been accepted by that review.
The introduction to section 6 was adjusted only to remove its repeated claim
that every registered item must be hosted in Git; this follows RD4 and does
not represent a new review of the rest of that section.

The DOCX contains **28 comments by Robert Dickenson**, dated 18 November 2026,
and **no tracked insertions or deletions** in its main document XML. Its
thread metadata confirms RD11R10 as a reply to RD10 and RD21R20 as a reply to
RD20. All 28 Word comments are marked unresolved; their incorporation here
does not change that source metadata or imply reviewer acceptance.
Comment timestamps have no explicit timezone, so none is inferred.
The PDF's comment text is flattened into the page content; it is the DOCX
that supplies the full text, anchors and reply relationships.

## Disposition of the review comments

“Incorporated” means the wording or clarification is in this draft, not that
software has been changed or acceptance testing has proved compliance.
“Proposed / open” preserves a question or future change as such.

| PDF item | Page | Target | Disposition |
| --- | --- | --- | --- |
| RD1 | 5 | 1.1, 1.2, 2.1 | Incorporated: Doctis is a substantially developed MantisBT fork, not an application installed on top of an unchanged MantisBT instance. Removed the assumption that all content must be hosted in Git. |
| RD2 | 6 | 1.5 Reference | Incorporated the ISBN of a physical book as a reference example. |
| RD3 | 6 | 1.5 Licence, 2.4, 3.7 | Incorporated export-control licence tracking as the primary intended use case, without treating a Doctis entry as a grant of a licence or clearance. The owner's cited guidance is GUID-ENG-002, “Export Control Licensing — Policy and Guidance”; the private deployment URL is not reproduced here. |
| RD4 | 6 | 1.1, 1.5, 2.1, DOC-01, DOC-02; section 6 introduction | Incorporated optional hosting and registration of external or physical items, with references and version metadata identifying the official item. |
| RD5 | 6–7 | 1.4, 2.2 | Incorporated customisable labels and numeric mappings, an approved business case before changing the baseline, and migration/rebuild planning for changed stored numeric meanings. A label change alone does not inherently require a rebuild. |
| RD6 | 7 | 2.3 | Incorporated: PHP application derived from a fork, not a MantisBT plug-in. |
| RD7 | 7 | 2.4, OP-4 | Recorded wider engineering-project review/approval/release workflow as a possible future direction, without claiming it is delivered or adding an unspecified mandatory feature. |
| RD8 | 7 | 1.5 Licence, 2.4, LIC-01, LIC-04, OP-2 | Incorporated self-maintained informational licence records, assistance in choosing reviewers, and external enforcement for properly restricted content. Existing licence-related workflow checks are explicitly identified for reconciliation. |
| RD9 | 7 | Section 3 introduction, DOC-02 | Incorporated title as the only mandatory document-identifying input, optional document number, non-unique titles/numbers and a unique system-assigned database ID. The recovered continuation clarifies that Number is arbitrary item metadata, like Revision or Edition, rather than the database identity. Project context and access checks are not removed. |
| RD10 | 7 | DOC-04, DOC-05, OP-7 | Incorporated intended self-claiming of an already-owned document by an eligible user, without prior-owner approval or third-party intervention. Ownership records responsibility rather than an exclusive editing lock. Retained eligibility, audit and notifications; the exact claimant level remains open because current defaults distinguish unowned claims from takeovers. |
| RD11R10 | 7 | Ongoing review recommendations below | Recovered the full cited title: GUID-SYS-009, “Docs-as-Code — Concept and Business Case”. The docs-as-code rationale supports the review-process recommendations. The private deployment URL is omitted; the Word @-mention observation adds no software requirement. |
| RD12 | 7 | DOC-05, OP-13; ADM-04/05 cross-reference | Clarified bulk transfer for departures and organisational moves. The recovered text describes automatic reassignment to the registered manager/supervisor on disabling a user. Source inspection establishes a confirmation-based workflow instead, consistent with the earlier user-lifecycle policy. Recorded automatic transfer as proposed/open, with scope and fallback decisions; did not represent it as already implemented. |
| RD13 | 8 | DOC-06, OP-7 | Incorporated audit history and notification to the previous owner as well as the new owner, permitting an authorised reversal or challenge. Eligibility and the exact takeover threshold remain explicit. |
| RD14 | 8 | DOC-08 | Checked the questioned rule: a registered Git primary file has a system-managed Reference. Retained and clarified it; distinguished the independent Link URL. |
| RD15 | 8 | DOC-09, PUB-05 | Incorporated automatic population of the published URL by the publication pipeline; retained the existing unpublishing rule. |
| RD16 | 8 | DOC-11 | Replaced the claim that the edit lock prevents accidents with its actual purpose: making an ownership change deliberate. Server permission checks and history still apply. |
| RD17 | 8 | DOC-13 | Incorporated continued responsibility for archived records and the ability to hand over custody despite read-only status. |
| RD18 | 8 | DOC-17, OP-8 | Proposed / open: treated threaded replies as an enhancement, not an established existing capability. Site-wide note disablement remains. |
| RD19 | 9 | ISS-01 | Incorporated optional document association so generic project issues can be reported. |
| RD20 | 9 | FILE-03, DOC-32, OP-9 | Proposed / open: approval should promote the reviewed Draft. No automatic integration is claimed to exist. |
| RD21R20 | 9 | FILE-03, OP-9 | Proposed / open: assess whether Promote Draft also constitutes approval, including authorisation, workflow transitions and binding the decision to the reviewed commit. |
| RD22 | 9 | FILE-04 | Replaced mandatory re-upload of repository content with revision freshness and stale-confirmation checks. A stored Git file can be reviewed/promoted without uploading its bytes again; browser upload remains an alternative authoring route. |
| RD23 | 9 | FILE-05, OP-10 | Proposed / open: this comment targets **applying a Git tag**, not draft promotion. Recorded the suggestion to allow DEVELOPER while retaining the current MANAGER baseline pending a decision. |
| RD24 | 9 | FILE-07, OP-11 | Proposed / open: permit VIEWER downloads where the record is visible, retaining private-project membership and document visibility. The current REPORTER default is not silently represented as already changed. |
| RD25 | 10 | PUB-01, PUB-04 | Incorporated rendering Markdown into read-only HTML, not merely changing its filename, and a linked generated PDF when PDF generation is enabled. |
| RD26 | 10 | LIC-01, OP-12 | Incorporated the intended external-authority application email and personal applied/held tracking workflow. Identified the feature as incomplete; a Doctis administrator does not itself grant the external licence. |
| RD27 | 10 | LIC-04, 2.4, OP-2 | Clarified the informational register and external restricted-content boundary. Existing ownership, publication and Topic-assessment rules are not silently removed by an editorial change. |
| RD28 | 11 | Review-basis note, section 4 checkpoint | Recorded the exact review stopping point. Later requirements remain draft/unreviewed. |

### Additional text recovered from the DOCX

The four previously incomplete comments are now accounted for in full:

- **RD9:** Number is optional metadata, comparable to Revision or Edition.
  It does not replace the unique system-assigned record ID (DOC-02).
- **RD10:** eligible users should be able to agree a handover and claim the
  document directly, without extra approval steps or third-party intervention.
  Ownership should not act as an exclusive lock (DOC-04 and OP-7).
- **RD11R10:** the full guidance title is “Docs-as-Code — Concept and Business
  Case”, GUID-SYS-009. The comment also reports a Word @-mention difficulty;
  this is context for the review-tool recommendations, not a Doctis defect.
- **RD12:** the additional sentence reads: “Disabling a user with document
  ownership automatically reassigns all records to their registered
  manager/supervisor.” This differs from the implemented confirmation flow.
  OP-13 preserves the proposed behaviour and the need to reconcile it with the
  earlier policy, including the meaning of “all records”. Historical authorship
  must not be transferred along with current responsibility.

These are dispositions of reviewer feedback, not invented author responses.
Private deployment URLs in the original comments have not been copied here.

## Source checks behind the open points

Read-only inspection used application source at commit `155e62119`.
These are findings about that source, not a runtime audit of every deployment.
No application code, settings, database or access permissions were changed.

| Area | Source finding | Follow-up |
| --- | --- | --- |
| Self-claiming and takeover | [Ownership configuration](../config_defaults_inc.php), [access helpers](../core/access_dwg_api.php) and [update handler](../dwg_update.php) distinguish a DEVELOPER unowned claim from a MANAGER takeover under the shipped defaults. | OP-7: confirm the intended eligible claimant level without unintentionally widening assignment-to-others and bulk rights. |
| Ownership notification | [email_dwg_ownership_changed()](../core/email_dwg_api.php) includes the previous owner through the ownership notification flag and the generic recipient machinery. | DOC-06 is a requirement on the notification workflow; actual delivery remains subject to notification settings. No test mail was sent. |
| Disabling and responsibility transfer | [User update handler](../manage_user_update.php) redirects to [Transfer Responsibilities](../manage_user_transfer_page.php) after disabling an account with holdings. The [transfer API](../core/user_transfer_api.php) suggests a successor but requires confirmation; it preserves historical attribution. The earlier [user-lifecycle policy](dwg/USER_LIFECYCLE.md) explicitly makes Reports To a suggestion, not authority to transfer. | OP-13: reconcile RD12 with that existing policy and ADM-04/05. No automatic reassignment was implemented as part of this document revision. |
| Registered-file Reference | [Update handler](../dwg_update.php) identifies the registered-file Reference as system-managed. | RD14 is clarified rather than treated as an unimplemented feature. |
| Notes | [Note model/API](../core/dwgnote_api.php), [add command](../core/commands/DwgNoteAddCommand.php) and [schema](../admin/schema.php) do not establish a document-note parent/reply relation. | OP-8: specify threading before claiming it as an existing feature. |
| Promotion | [Promotion handler](../dwg_primary_file_sync_head.php) and [file API](../core/file_dwg_api.php) retain the current MANAGER rule for ordinary documents and reject stale/changed Drafts. Meeting minutes have separate role rules. | OP-9: define the ordinary-document approval integration; do not infer it from the meeting-specific path. |
| Named tags | [Tag action](../dwg_primary_file_tag_page.php) currently checks MANAGER directly. | OP-10: the proposed DEVELOPER level would need an implementation change. |
| Primary-file viewing | [Default settings](../config_defaults_inc.php) specify REPORTER for primary-document access. | OP-11: decide the VIEWER proposal separately from ordinary project/document visibility. |
| Licence-related checks | [Owner eligibility](../core/access_dwg_api.php) checks held licences and [publication eligibility](../core/dwg_publish_api.php) refuses documents with licence requirements. TOP-24 also states an assessor-licence rule. | OP-2: distinguish informational records from these existing workflow restrictions and decide their future deliberately. |

The original requirement IDs are preserved. The broken Word-export contents
field was converted into a plain Markdown contents list, and spacing around
headings/tables was repaired. Version 1.1 is still a draft; sign-off fields
remain blank. Complete DOCX comments now replace the earlier reliance on
shortened PDF balloons. Later requirement rows remain unchanged; OP-13
explicitly records the conflict with the unreviewed ADM-04/05 baseline.

## Recommended ongoing review approach

Keep **Markdown as the authoritative source**, with Git history and a small
review/disposition record like this one. Generate HTML/PDF for reading.
For the tester's familiar Word-style editing experience, trial a Markdown
review extension on a copy of the SRS before adopting it for the team.
This is a proposed working convention, not a newly approved company procedure.
Doctis remains the document-control system; it need not become a document editor.

| Approach | Word review equivalent | Main trade-off |
| --- | --- | --- |
| Markdown + Git + a companion review log | Compare revisions; record comments, replies, decisions and the commit that addresses each comment | Works with the existing storage and ordinary text editors; applying changes and recording dispositions are manual |
| Git pull-request / merge-request review | Line comments, discussions, replacement suggestions, approval/request-changes decisions and resolution of conversations | Needs a review-capable forge; discussion metadata must be retained as well as the Git repository |
| CriticMarkup + a supporting editor extension | Inline additions, deletions, substitutions and comments; a suitable extension supplies review controls | Review text travels inside the Markdown file, but rendering and accept/reject controls require compatible tooling |
| LibreOffice Writer with OpenDocument Text (`.odt`) | A conventional document editor with tracked edits and accept/reject review | Avoids a Word dependency but retains a rich-document workflow; conversion back to canonical Markdown still needs checking |

GitHub supports line/file comments and suggested replacements, with review
decisions and conversation resolution. GitLab offers comparable change
suggestions that can be applied as commits. These mechanisms work on Markdown
files as well as program source. They are options if the team wants browser
review, not a requirement to host company documents in this public source
repository. Keep corporate review material in an appropriately controlled
repository or service. See [GitHub review guidance](https://docs.github.com/en/pull-requests/concepts/giving-reviews),
[GitHub comment resolution](https://docs.github.com/en/pull-requests/how-tos/review-pull-requests/commenting-on-a-pull-request)
and [GitLab suggestions](https://docs.gitlab.com/user/project/merge_requests/reviews/suggestions/).

A Git clone contains file history, not automatically the forge's review
threads, approval records or issue database. If those are part of the formal
review record, preserve them through the service's backup/export process or
summarise the accepted dispositions in a versioned Markdown review log.
Git merging and review approval must also remain distinct from a document's
formal approval/On Record action in Doctis; no automatic integration is
assumed here.

### A practical convention using the current tools

1. Identify the review baseline by document revision and full Git commit when
   available. Keep the canonical filename stable; use version control rather
   than filenames such as `final-v2-revised-final`.
2. Cite a stable requirement ID, a short quotation and the reviewed revision
   in each comment. Page and line numbers alone move when the document changes.
   Give each review item its own ID; do not reuse an old requirement ID for a
   different requirement.
3. Make proposed edits on a review branch. Keep one sentence per source line
   for prose where practical, and one requirement per table row. This makes
   the textual differences easier to review without changing the rendered
   paragraphs.
4. Record reviewer, date, target requirement, comment, author response,
   disposition and the implementing commit. Suggested states are **Open**,
   **Accepted**, **Rejected with reason**, **Deferred** and **Addressed**.
   Do not erase resolved feedback. Existing Doctis notes or linked issues can
   hold discussions; reference the document revision and review ID explicitly.
5. Review the final differences and resolve outstanding decisions. Produce a
   clean source and generated reading copy. Apply the normal Doctis document
   approval and recorded-version workflow separately; do not treat a Git merge
   alone as document approval.

For example, a portable review item can be ordinary Markdown:

```markdown
### R029 — DOC-08
- Reviewer/date: reviewer initials, YYYY-MM-DD
- Baseline: document revision and full commit SHA
- Quoted text: "the Reference follows the On Record commit"
- Comment: Clarify that Link URL is independent of this managed reference.
- Response: Added the distinction to DOC-08 and DOC-09.
- Disposition: Addressed; awaiting reviewer confirmation
- Change: implementing commit SHA
```

### Inline tracked edits in Markdown

[CriticMarkup](https://github.com/CriticMarkup/CriticMarkup-toolkit) defines
plain-text marks for insertions, deletions, replacements, comments and
highlights. For example:

```text
Only {--Title and Number are--}{++Title is++} required.
{>>RD: Keep Number optional; the system ID identifies the record.<<}
```

A specific candidate for the current VS Code workflow is
[CriticMarkup VSC-plus](https://marketplace.visualstudio.com/items?itemName=juancastillov.criticmarkup-vsc-plus).
Its publisher documents automatic tracking of typing/deletion in Reviewer
Mode, reviewer initials, a change sidebar and per-change accept/reject controls.
That makes it a closer user-interface match to Word than asking reviewers to
write markup by hand. This is a candidate to evaluate, not an extension that
has been installed or tested in this task. Check it with the team's other
Markdown extensions and a representative SRS table before standardising it.

CriticMarkup is an additional convention, not universal Markdown behaviour.
Ordinary renderers may show its marks literally. The publisher's supplied
rendering filter is for Quarto HTML, not a ready-made Doctis HTML/PDF solution.
Initially resolve all marks before publication and retain the review version
in Git. If an annotated review rendition becomes necessary, evaluate a
separate renderer/filter and keep it distinct from the approved clean output.
Do not silently discard unresolved comments during publishing.

### An open-format alternative for reviewers who prefer a document editor

LibreOffice Writer provides tracked edits, review comments and individual or
bulk acceptance/rejection. Using `.odt` provides an OpenDocument-format
alternative to a Word-based source workflow. It does not make ODT and
Markdown losslessly interchangeable; designate one authoritative source and
reconcile review changes deliberately. See the official instructions for
[recording edits](https://help.libreoffice.org/latest/en-US/text/shared/guide/redlining_enter.html)
and [accepting/rejecting edits](https://help.libreoffice.org/latest/en-US/text/shared/guide/redlining_accept.html).

### Recovering existing Word reviews without losing the comments

For future imports, retain the original DOCX, not just a PDF of displayed
balloons. Pandoc's default `--track-changes=accept` ignores comments, as does
`reject`; `--track-changes=all` retains changes and comments as marked spans,
including change metadata. See the [Pandoc option documentation](https://pandoc.org/MANUAL.html#option--track-changes).
An example import is:

```bash
pandoc review.docx --from=docx --to=markdown --track-changes=all \
  --wrap=none --output=review-import.md
```

Keep this as a review import and inspect it before applying changes to the
canonical Markdown. It is not an automatic accept/reject or approval process,
and conversion of all Word layout and review constructs is not guaranteed.
For this SRS, Pandoc 3.1.11.1 was run with these options into a temporary
review import. The comment text, anchors and thread relationships were also
checked directly in the DOCX XML. The import was not used to overwrite the
revised Markdown, and neither original source file was modified.
