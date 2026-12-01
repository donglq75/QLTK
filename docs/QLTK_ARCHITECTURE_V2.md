# QLTK – Architecture V2

## Product direction

QLTK is a project-centric design-document control and issue-management system. Microsoft Project (MPP/XML) is the source for project work breakdown and the project structure; OneDrive stores the actual files and mirrors the approved project folder structure; QLTK stores metadata, permissions, versions, approvals, issue records and audit history.

QLTK must not maintain a second manually curated document-catalog tree alongside OneDrive. The OneDrive folder tree is the storage taxonomy. QLTK metadata remains necessary for filtering, reporting, workflow and traceability.

## Agreed information architecture

### Project backbone

A Project owns its areas, buildings, design stages and disciplines. The MPP import is the primary source for the project WBS and its mapped area/building/stage/discipline structure. Import must preview changes and require confirmation; it must not silently overwrite confirmed mappings.

Areas and buildings remain structured Project metadata and are included in document file names. They do not need their own folder level under each discipline.

### OneDrive top-level structure

For each Project, QLTK creates and maintains:

- `1. HS thiết kế/<Giai đoạn>/<Bộ môn>/`
  - approved/current design PDFs and source/editable files, with PENDING_REVIEW, CURRENT and ARCHIVE lifecycle folders retained as agreed.
- `2. PHÁT HÀNH/<Giai đoạn>/<Đơn vị nhận>/<Đợt phát hành>/`
  - immutable issue copies of PDFs, each stamped for its recipient and purpose.
- A separate draft workspace may be used for unfinished upload compositions. Drafts are not official submissions and do not enter PENDING_REVIEW.

Folder names and ordering should remain human-readable in OneDrive. Avoid redundant area/building folder levels.

## Document and source-file model

- A design deliverable is normally a PDF and is the item reviewed and approved for release.
- Editable/source files (DWG, RVT, PSD, DOCX, XLSX, etc.) are related source assets, not substitutes for the PDF deliverable.
- The relationship is many-to-many: one source file may produce multiple PDFs (e.g. one DWG with multiple floor plans exported as separate PDFs); one PDF may also depend on multiple source files.
- Preserve source-file identity and version at the time each PDF version is created. Updating a source file must never silently alter the source relationship of an already approved or issued PDF.
- Upload composition supports one or many PDFs, metadata, descriptions and source-file links.
- File naming is assembled from a project-linked naming-rule definition, with configurable components such as project code, area, building, discipline, stage, design consultant, drawing/document title and version. The user can review/edit the proposed name before submission.
- Draft compositions must be saveable and resumable without creating an official version or changing CURRENT.

## Review and lifecycle

Keep the agreed workflow:

1. Specialist uploads a new version; it enters PENDING_REVIEW / pending lead review.
2. Project Lead approves or rejects.
3. If approved by Project Lead, it moves to Director review.
4. Director approves or rejects.
5. Only final Director approval promotes the new PDF version to CURRENT. The previous CURRENT version moves to ARCHIVE.
6. Rejection never changes CURRENT.

Do not change the existing project/discipline role-assignment semantics that have been tested:
- Specialist: assigned Project + discipline.
- Project Lead: assigned Project.
- Director: global.
- System Admin: account and system configuration; separate from Director.

## Issue / release model

Approval and issue are separate workflows. Director approval makes a design PDF eligible for issue; it does not automatically distribute it.

A Project Lead creates an issue batch by selecting approved PDF versions, recipient organization/team, purpose and whether source files are also made available. Every issue batch has its own immutable manifest of exact source document versions and issue outputs.

For each issue batch:
- Generate a separate PDF issue copy from the approved PDF.
- Apply a visible issue stamp containing at least project, issue number, recipient, purpose, issue date and issuer; include a verification reference.
- Store the stamped copy under `2. PHÁT HÀNH`.
- Preserve the exact approved source PDF version and linked editable source versions used for that issue.
- Record who issued it, when, to whom, for what purpose, the exact file versions and links/permissions supplied.
- A later issue to another recipient/purpose creates a separate issue record and separate stamped copy. Earlier issue records are never overwritten.
- Source-file access is optional per issue. Recipients do not automatically receive edit rights to the design source.
- A visible stamp is not a cryptographic digital signature. Qualified PDF digital signing can be integrated later if required.

## Role-oriented navigation

Use a responsive vertical hamburger navigation rather than a row of horizontal tabs. Show only the modules relevant to the signed-in user's effective roles:
- Specialist: upload and track own submissions.
- Project Lead: assigned Projects, MPP/WBS, review queue, document library and issue workflow.
- Director: cross-project overview and final review.
- System Admin: account/role administration and system/OneDrive configuration.

Menu visibility is not an authorization boundary. Every page and POST action must continue to enforce permissions server-side.

## Delivery sequence

### Phase 1 – Project-centric shell and structure
- Replace horizontal navigation with responsive hamburger/sidebar navigation.
- Render role-appropriate menu items.
- Make Project the landing context for CN and show only assigned project scope.
- Align OneDrive project folders to the agreed `1. HS thiết kế` and `2. PHÁT HÀNH` structure.
- Provide a Project workspace for CN, with assigned-project scope and direct MPP/WBS actions.
- Preserve tested role and approval behavior.

### Phase 2 – Upload composition and source relationships
- Replace manual document-catalog creation with upload-driven document metadata.
- Multi-file upload composition.
- Naming-rule assembly and editable preview.
- Description and many-to-many editable-source linking.
- Save/resume drafts.
- Preserve PENDING_REVIEW → CURRENT/ARCHIVE workflow.

### Phase 3 – Issue batches and stamped PDFs
- Recipient/purpose configuration.
- Immutable issue manifests and separate stamped PDF copies.
- Optional source-file access.
- Issue history, reissue and withdrawal tracking.

### Phase 4 – Notifications and reporting
- Google Workspace SMTP delivery.
- Project, stage, discipline, review and issue reports.

## Safety and deployment

- Keep the current working branch/PR intact; develop V2 on a separate branch.
- Do not merge to main without explicit approval.
- Keep hosting `config.php`, OneDrive tokens and secrets out of Git and out of deployment ZIPs.
- Back up the QLTK database before schema changes.
- Do not delete the existing OneDrive test data until the replacement folder tree has been created and verified. Archive or rename old test data first if it may be useful for comparison.
- The user may provide a cleaner MPP/XML sample; use it as the test Project source after Phase 1 structure/import review.
