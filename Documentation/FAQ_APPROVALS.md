# FAQ editing, approval and deletion — 17 December 2026

## Access and workflow

Ticketing access follows the account position. IT Team Leader is the supervisor; other IT positions use member access. Disabled, inactive and terminated accounts cannot manage FAQs.

| Action | Other employees / EVP | IT staff (including interns) | IT Supervisor |
| --- | --- | --- | --- |
| Read published FAQ answers | Yes | Yes | Yes |
| Browse Manage FAQs, including drafts | No | Yes | Yes |
| Submit edits to existing FAQs | No | Request approval | Save directly |
| Propose new FAQ | No | Yes, approval required | Create directly |
| Publish / unpublish | No | No | Yes |
| Approve or reject proposed edits | No | No | Yes |
| Delete FAQ | No | No | Yes, after confirmation |

Manage FAQs is available in the IT ticket sidebar. The supervisor also has an FAQ Edit Approvals card in the Admin dashboard and a link from Manage FAQs.

An IT member selects an FAQ and edits category, question, answer, affected equipment/service, ticket-prefill description, or the optional troubleshooting checklist. Submit Edit For Approval saves a proposed change in a separate request; it does not change the current FAQ, its publication status, employee help menu, answer page or ticket prefill. The member sees their latest 20 request statuses and review notes. Only one pending request per member per FAQ is accepted.

The supervisor approval page defaults to pending requests and offers approved, rejected, superseded and all filters with 10 requests per page. It compares current content with the proposal and highlights changed fields. Approve Edit writes content to the FAQ. Reject Edit requires a review note and leaves the FAQ unchanged. A rejected member can submit again. Approval never changes publication: published answers remain published and drafts remain drafts. Supervisors publish/unpublish only through the existing checkbox in their editor. Supervisors retain direct saving and FAQ creation.

No new notification category or sound was introduced. Members check their request history; supervisors check the approval page.

## Concurrency and authorization

Each FAQ has an integer version. Edit and delete requests must carry the version loaded by the client. Stale versions receive a validation error rather than overwriting newer content. The server validates the full proposal and rejects any member-supplied published field. Actor identity, request status, reviewer identity and review timestamps come from the authenticated account/server, never the client.

Transactions lock the FAQ before edit-request rows in submission, approval and deletion paths. A supervisor save or approved edit increments the FAQ version and marks competing pending requests superseded. Repeated decisions and attempts to approve superseded requests return 409. Approved writes are restricted to the content-field allowlist, preserving publication. Independent server checks protect every mutation, not just hidden buttons.

## Deletion

Delete FAQ is supervisor-only and asks for confirmation. It soft-deletes the record: the FAQ disappears from management lists, published help menus, answer URLs and ticket-prefill selection. Pending edits become superseded. Audit records retain the FAQ and request snapshots; existing tickets and their saved descriptions are unchanged. There is no restore UI in this change. Re-running the FAQ seeder does not recreate a deleted seeded answer.

## Database and audit

Migration: `database/migrations/2026_12_17_000001_add_ticket_faq_edit_approvals.php`.

- Adds `version` (default 1) and `deleted_at` to `ticket_faqs`.
- Creates `ticket_faq_edit_requests` with FAQ, submitter, base version, original/proposed content JSON, status, reviewer, review note, review date and timestamps.
- Request statuses: pending, approved, rejected, superseded.
- User references become null on account deletion; request snapshots remain. FAQ references restrict physical deletion; normal deletion is soft.
- Create, direct edit, submission, review and deletion write to `system_logs` inside the same transaction.

The migration was applied only to the configured local `tcc_purrtal_local` database. All 64 existing FAQs remained intact; no test accounts or sample FAQ requests were created there. Apply the migration in other environments before deploying the updated code:

```powershell
php artisan migrate
```

## Routes

- `GET /tickets/admin/faqs`: IT FAQ management and own request history.
- `POST /tickets/admin/faqs`: supervisor creation.
- `PATCH /tickets/admin/faqs/{faq}`: supervisor direct save or member proposal.
- `DELETE /tickets/admin/faqs/{faq}`: supervisor deletion.
- `GET /tickets/admin/faqs/approvals`: supervisor approval queue/history.
- `PATCH /tickets/admin/faqs/approvals/{edit}`: supervisor decision (`approve` or `reject`, optional note except required for rejection).
- `GET /tickets/faq/{faq}`: published, non-deleted employee-facing answer.

## Files

Checklist follow-up: `2026_12_17_000002_add_ticket_faq_checklists.php` and `Components/TicketFaqTroubleshooting.jsx` add optional checklist storage and answer-page button gating.

Backend: `TicketFaqController.php`, `TicketFaq.php`, new `TicketFaqEditRequest.php`, new approval migration, `TicketFaqSeeder.php`, `routes/web.php`.

Frontend: `Tickets/FaqAdmin.jsx`, new `Tickets/FaqApprovals.jsx`, new `Components/ticketFaqNavigation.mjs`, `Components/TicketAdminDashboard.jsx`, ticket `Index.jsx` sidebar, and `resources/css/ticketing.css`.

Tests: `tests/Feature/TicketFaqTest.php` and new `tests/ticket-faq-approval-ui.test.mjs`. Documentation: this reference plus README, ticketing guide, code map and changelog.

## Verification

- 13 FAQ HTTP tests: 193 assertions, using real route binding/session middleware and a migrated SQLite test database.
- Whole module backend verification: 90 class-based tests (811 assertions) plus 12 ticket workflow/support-clock tests (114 assertions): 102 tests passed.
- JavaScript suite: 229 tests passed, including actual FAQ form submission payloads, deletion confirmation, publishing restrictions and review buttons.
- Production frontend build passed. No commit or push performed.

Coverage includes IT Associate/Intern/future IT positions, non-IT denial, disabled staff, forged publication/identity, content validation, pending duplicate prevention, approving/rejecting, publication preservation, repeated decisions, competing/stale edits, deletion and seeder behavior. Browser visual inspection and production deployment were not performed.


## Optional troubleshooting checklists — 17 December 2026

In Manage FAQs, enable **Require Checklist Before FAQ Ticket Creation**, then enter troubleshooting steps one per line. Each FAQ can have up to 20 steps, each up to 1,000 characters. Enabling the checklist requires at least one nonblank step. The server rejects empty/oversized steps, non-list arrays, or enabling without steps. Disabled checklists may retain their instructions for later editing.

The employee answer page displays the approved checklist below the answer. The **Still not working? Create Ticket →** control is a native disabled button until every step is checked. Completing all steps replaces it with the normal FAQ-prefilled link. Unchecking any step disables it again. No checklist means the link works immediately as before.

Completion exists only in the current page state. It resets on reload or when the FAQ ID, version, enabled flag, or steps change. It is not stored as employee data or used to alter ticket records. This gates the specific FAQ support button; ordinary ticket creation remains available for unrelated concerns.

Checklist content and its enabled flag are part of `TicketFaq::CONTENT_FIELDS`: IT member changes use the same request snapshots, supervisor approval, conflict checks and publication restrictions as other FAQ content. The approval page shows both the enabled state and numbered steps alongside the current version. Approval never changes publication.

The additive checklist migration adds `checklist_enabled` (false by default) and JSON `troubleshooting_steps`, initializing existing FAQs with an empty list. It was applied locally: all 64 FAQs remain intact and all existing checklists are disabled until configured. No existing guidance was automatically changed or invented.

Regression coverage verifies content approval, enabling/disabling, missing/blank/oversized steps, preserved publication, locked/unlocked rendering, checkbox interaction, relocking and version/FAQ changes. The FAQ HTTP suite now has 15 tests (230 assertions); frontend action tests cover the actual checklist component handlers. See the changelog for whole-module verification results.

Checklist follow-up whole-module verification: 230 JavaScript tests and 104 backend tests passed (92 class tests with 848 assertions plus 12 workflow/support-clock tests with 114 assertions). Production build passed. Changes remain uncommitted and unpushed.


## Consistent FAQ sidebar (17 December 2026)

Ticket dashboards, FAQ management, approvals and FAQ answers now use one role-based `ticketSidebarNavigation.jsx` builder and the extracted `TicketSidebarIcon.jsx` component. IT members retain Dashboard, Create Ticket, Assigned To Me, Pending Revisions, All Tickets and Manage FAQs in the same order, with SVG icons on every link. Supervisors retain their leaderboard/admin links and FAQ Edit Approvals; ordinary employees keep their own ticket navigation and authorized EVP leaderboard visibility. Active states use the same mapping. The FAQ wrapper delegates to the common builder instead of maintaining a second list. The sorting regression selector was updated for the refactored navigation boundary; sorting behavior is unchanged. Frontend tests check list parity, SVG output and role restrictions. No database changes or push.


Approval navigation update: FAQ Edit Approvals remains a dedicated supervisor-only page, opened with Edit Approvals on Manage FAQs or the FAQ Edit Approvals card on the Admin dashboard. It no longer has a standalone sidebar entry; Manage FAQs stays highlighted while reviewing requests. Other admin destinations remain accessible through the Admin dashboard.

Navigation simplification: supervisors open Admin → FAQs → Edit Approvals. The separate approval card and supervisor Manage FAQs sidebar link were removed; Admin stays highlighted on both FAQ administration pages. IT members retain Manage FAQs in their sidebar because Admin is supervisor-only.

The approvals page includes a prominent Back To Manage FAQs button linking directly to `/tickets/admin/faqs`.

FAQ deletion uses the shared themed TicketRemovalConfirmation modal, with the selected question, explicit consequences, Cancel and Delete FAQ actions. Opening/cancelling sends no request; processing disables dismissal and duplicate confirmation. Validation errors remain visible in the dialog.


## IT member FAQ creation requests

IT members and interns can use Add FAQ and Submit FAQ For Approval. New content is saved as a `create` request with no FAQ ID and does not appear in the library/help until approved. Supervisors can approve or reject on the existing approval page; rejection requires a note. Approval creates exactly one unpublished draft and links the request to it. Only the supervisor can subsequently publish it. Repeated decisions are rejected. Request history and system logs retain the author and decision. The additive `2026_12_17_000003_allow_faq_creation_requests.php` migration adds request_type and permits a null FAQ reference until approval; it has been applied locally. No push.

Unified FAQ Approvals page: new FAQ creation requests and edits use the same queue and existing approval route. Each row identifies New FAQ or FAQ Edit, with common status filters and Approve Request/Reject Request actions. Manage FAQs links to FAQ Approvals with the combined pending count.
