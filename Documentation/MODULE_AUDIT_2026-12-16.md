# Task and Ticketing audit and fixes — 16 December 2026

## Final verification

All failures identified in the initial module audit have been addressed. Current results:

- JavaScript: 227 passed, zero failures (`node --test tests/*.test.mjs`).
- Backend class-based module tests: 81 passed, 648 assertions. This includes Task score calculation, Task feature suites, Ticket feature suites excluding the closure-based workflow file, and migration compatibility tests.
- Pest ticket workflow and support-clock tests: 11 passed, 81 assertions.
- Combined backend coverage: 92 tests, 729 assertions.
- Production frontend build: passed (`vite build`).

Tests used SQLite in memory, fake notifications, and local mail logging. No application database records were changed. No Git commit or push was performed. Real browser interactions, real SMTP delivery, and production MySQL deployment were not verified.

## Application fixes and logic

### Designated Task reviewers

EVP task visibility previously included ordinary direct reports and handover recipients but omitted tasks explicitly assigned to the EVP for review. Those tasks could be returned as forbidden even though the reviewer was correctly recorded.

`TaskModuleAccess::visible()` now additionally includes records whose `reviewer_id` matches the EVP. Unrelated employee tasks remain excluded. The existing reviewer checks still govern approval, denial and revision; reading a task does not grant permission to perform its work.

Task documents expose `_serverReviewerId` derived from the database record. Frontend department/direct-report filters retain these designated reviews. The writer discards the incoming marker, so a client cannot modify reviewer assignment or persist this metadata. Regression coverage checks both visibility isolation and forged-marker rejection.

### Collaborative final owners

The frontend previously treated everyone who could create a collaboration as eligible to own its final approval. Chief Vets can create collaborations, but the backend final-owner list excludes them. The frontend now matches that list: EVP, Operations Manager, Corporate Services, and Team Leader. This avoids presenting a final-owner choice that the server rejects without broadening permissions.

### Node JSON loading

The company-directory JSON import now includes `with {type:'json'}` so Node 24 can load it during tests. The production Vite build supports the same syntax.

### Migration compatibility

The historical purchase-request product-name backfill now uses a correlated lookup rather than a joined UPDATE that SQLite cannot resolve. Column-based foreign-key removal works with SQLite and preserves the conventional MySQL constraint name. A regression verifies existing product names are copied and retained when the product is deleted.

Password-reset status normalization retains MySQL's exact-case BINARY comparison and uses ordinary case-sensitive equality for SQLite. A regression verifies both reset spellings converge, other statuses remain unchanged, and re-running the normalization is harmless.

These edits affect historical migration code for fresh installations/tests. Already-applied MySQL migrations were not rerun; no new migration is needed for these fixes.

## Test maintenance

Older fixtures were reconciled with the existing rules rather than restoring obsolete behavior:

- Freeze task email fixture time so hard-coded deadlines do not expire as the real calendar advances.
- Directly assigned work starts without initial request approval; self-created requests still exercise higher-up approval, denial feedback, stale versions and duplicate-event protection.
- Start work before submission, including shared opening rounds, child tasks, and final collaborative output.
- Permit child deadlines equal to the parent's deadline and reject later deadlines.
- Keep developer email-test commands removed; verify removal and notification mailer/recipient behavior directly.
- Include the real system-log migration in the isolated email test schema.
- Give ticket test accounts valid positions, departments and active status. Exercise acknowledgement and resolution documentation before closure, and a reason when reopening.
- Supply identified actors and eligible employees for assignment/import tests. Preserve current department/branch restrictions, supported collaborative creators and non-destructive legacy cleanup.

## Files changed by the audit and follow-up

Application:
- `app/Models/TaskModuleRecord.php`
- `app/Services/TaskModuleAccess.php`
- `app/Services/TaskModuleWriter.php`
- `resources/js/Pages/Tasks/Index.jsx`
- `resources/js/Pages/Tasks/taskDirectory.mjs`
- `resources/js/Pages/Tasks/collaborativeTasks.mjs`
- `resources/js/Pages/Tasks/companyDirectory.mjs`

Migrations:
- `database/migrations/2026_09_14_113317_modify_purchase_request_items_for_historical_snapshot.php`
- `database/migrations/2026_10_27_000000_normalize_password_reset_status_on_users.php`

Tests:
- `tests/Feature/ModuleMigrationCompatibilityTest.php` (new)
- `tests/Feature/TaskModuleEmailTest.php`
- `tests/Feature/TicketWorkflowTest.php`
- `tests/assignmentDirectory.test.mjs`
- `tests/collaborativeTasks.test.mjs`
- `tests/taskEnhancements.test.mjs`

Documentation:
- `Documentation/MODULE_AUDIT_2026-12-16.md` (new)
- `Documentation/README.md`
- `Documentation/TICKETING_CHANGELOG.md`
- `docs/task-module-flowcharts.md`

Pre-existing launcher, credentials and machine-specific changes were left untouched.
