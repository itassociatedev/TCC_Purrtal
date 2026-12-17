# TCC Purrtal ticketing — current system guide

Last audited against repository code: **19 November 2026**.
This guide describes the current implementation, rather than earlier designs. Changes in this documentation update do not deploy code or change data.

## Documentation index

| Document | Purpose |
| --- | --- |
| [TICKETING.md](TICKETING.md) | Start here: current screens, roles, workflow, data, routes, filters, XLSX, operations and verification |
| [SLA_IMPLEMENTATION.md](SLA_IMPLEMENTATION.md) | Exact timing rules, clock behavior, milestones, alerts and reporting definitions |
| [TICKETING_CODE_MAP.md](TICKETING_CODE_MAP.md) | Frontend/backend file inventory, entry points, migrations and test responsibilities |
| [TICKETING_CHANGELOG.md](TICKETING_CHANGELOG.md) | Implemented changes, superseded behavior and local data-maintenance history |

The code map links directly to repository files. The documentation must be updated in the same change as any affected implementation; see the maintenance checklist below.

## Architecture and entry points

The module uses the project's existing Laravel + React + Inertia stack. It reuses authenticated application navigation, the Select Module header, profile controls and separate regular/IT notification bells. XLSX support uses the already installed Laravel Excel/PhpSpreadsheet dependencies; charts, medals, sidebar icons and star controls use inline SVG without another frontend framework.

Open **IT Ticketing Module** from the header's module selector or visit `/tickets/dashboard`. Every workflow role lands on its dashboard. Creation is a separate URL, `/tickets/create`; tables and the creation form are never shown side by side. React's `Index.jsx` renders the requested screen from server props, including `creationPage`, `filters.view` and `ticketRole`.

## Roles and access

Ticket workflow access is derived from the account position by `TicketAccess::role`, after trimming and lowercasing. Shared portal roles remain responsible for permissions outside ticketing.

| Workflow role | Position | Access |
| --- | --- | --- |
| Employee | Missing or non-IT position | Create tickets; dashboard and lists for own creator ID only; reply; confirm resolved service; optional feedback after closure |
| IT member | Any position named IT or beginning with IT followed by a space, except IT Team Leader (e.g. IT Associate, IT Admin, IT Intern) | Dashboard for current assignments; Assigned to me and All tickets; manage only own assignments; create an IT-reported ticket |
| IT supervisor | IT Team Leader | Team dashboard, all/open/closed/own-assignment tables, reports, staff workload, leaderboard; priority changes, assignment/reassignment, management, closure, Critical workaround approval, XLSX import |

An account with the Executive Vice President position retains the employee workflow with the extra `TicketAccess::canViewLeaderboard` capability, configured by `ticketing.leaderboard_viewer_positions`. The ticketing sidebar adds Leaderboard. EVP can view rankings, period filters, resolved/overdue ticket details and ratings/comments, but cannot export or gain IT administration, assignment, priority, status or closure rights. Its normal ticket lists and notification deep links remain creator-scoped. Leaderboard entries can be inspected read-only through the existing dialog; action permissions are unchanged.

IT leaders are valid ticket assignees. On an unassigned ticket, substantive IT action can establish the acting worker as owner; changing priority alone can leave it unassigned. Members cannot claim arbitrary unassigned tickets through a crafted update, because current assignment is checked under a row lock.

Employees can choose their primary or linked branches. Executive Vice President, Executive Assistant, IT, IT Admin and position-classified IT staff can choose any existing branch. Employees whose account department is Information Technology may also select any existing branch, regardless of workflow role. Branch exceptions do not grant management rights. Clinic branches come from the branch directory. Active ticket-only locations are available to all requesters.

**All tickets** means all tickets authorized for that role and environment: an employee still sees only their own tickets. An admin role, IT department, or legacy IT role name alone does not grant IT workflow access; an IT position is required.

### Local role testing

Sign in with a local test account to exercise that account’s ticket permissions. Run `php artisan db:seed --class=LocalRoleAccountsSeeder` in the local `tcc_purrtal_local` database, then run `php artisan db:seed --class=LocalRoleTicketsSeeder` to create one sample in each ticket status per role. Legacy preview records stay outside the normal ticket views.

## Frontend screens and navigation

### Dedicated Admin dashboard

The supervisor sidebar's **Admin** page (`/tickets/admin`) is a dedicated landing dashboard, not the locations editor. Three colored, responsive navigation cards open **Locations** (`/tickets/admin/locations`), **Handover** (`/tickets/admin/handover`) and **SLA & Priorities** (`/tickets/admin/sla`). Subpages link back to the Admin dashboard; the Admin sidebar item stays active throughout. Location add/remove redirects stay on the locations subpage. The legacy `/tickets/locations` bookmark redirects to the new locations URL. All pages remain supervisor-only and do not poll in the background.

### Assignment handover

IT Supervisors can open **Admin → Handover**, select an active IT member, and set the start and end dates. Both dates are inclusive in clinic time. Leaders can revoke a scheduled or active grant. Access expires automatically at the end of the final day.

During an active grant, the member can choose **Assign / priority / status** in ticket details. They can assign/reassign eligible tickets to active IT members, change priority with a required reason, and move a ticket to In progress. Reopening a resolved ticket through that status change requires a note. Closed, rejected and revision-pending tickets are excluded. The server rechecks and locks the grant and ticket on every write, applies the normal SLA/history/notification pipeline, and rejects expired or revoked access. Handover does not grant closure, review approval or global SLA administration permissions.

IT Supervisors can **Reject** a ticket submitted by an IT member or **Send back for revision** with a required comment. Rejected tickets stay in the ticket list and are excluded from leaderboard counts. The creator receives a notification linking to **Pending revisions**, where they can edit their intake details and resubmit. Resubmission preserves the ticket ID, category, and location, returns it to In progress, and resumes the resolution timer with its accumulated support time.

IT Supervisors can open **Admin → Locations** to view the clinic branch codes and add ticket locations with unique names and codes. New codes require exactly three ASCII letters (A-Z; no digits or symbols) and are saved in uppercase. Extra locations are stored separately from the branch directory and are available to everyone on the Create ticket page. The existing branch rules still apply to clinic branches.

Use **Remove** to retire a custom location from new ticket requests. Existing tickets retain that location and can still be filtered by it. Retired names and codes remain reserved for ticket history.

Use the sidebar to switch ticket pages. Ticket lists do not repeat the sidebar links as tabs; search, filters, sorting and pagination remain on the list.

Dashboards group ticket widgets under **All Tickets** (total, closed, leader closure periods, and staff priority counts across all statuses) and **Open Tickets** (open total, not started, in progress, resolved awaiting closure, and leader active queues). Percentages continue to use the role's full ticket total. Clicking a card opens the matching scope; unrelated date, priority or closure filters are cleared for the all-time status totals. Quick actions and personal ratings remain separate.

Displayed percentages use exactly two decimal places, including zero and whole-number percentages. This also applies to SLA compliance/reopen percentages, leaderboard shares and XLSX percentage values; counts and star ratings keep their own formats.

### SLA and priority administration

Open **Admin → SLA & priorities** (`/tickets/admin/sla`). Only IT Supervisors can view or change global settings. Enter response and resolution targets and the optional progress-update interval **in support hours**, including fractions such as `0.25` or `0.5`. Values must be positive, no more than 8,760 hours, and resolve to at least one whole second; resolution cannot be shorter than response. Blank update interval disables periodic update reminders. Urgency order 1 is highest and acts as an insertion position. Adding/moving a priority shifts other rows automatically; oversized positions append. Every priority, including archived ones, has a unique consecutive position. Permanent deletion closes the gap; archiving/restoring retains the position. This controls dropdown order and priority sorting. Stored values remain seconds, so existing timers need no unit migration.

| New-priority behavior | Current implementation |
| --- | --- |
| Creation | A unique name produces a stable key; label edits preserve that key. Archived names and keys remain reserved; deleted unused names/keys may be reused. Global settings are stored in `ticket_priorities`. |
| Ticket creation and management | Automatically appears in creation, supervisor and active-handover selectors. |
| Filters and reports | Automatically appears in priority filters, dashboard cards and SLA breach rows; sorting uses configured urgency order. |
| XLSX | Active labels are accepted by import validation and displayed by export/template data. |
| Ticket table/tile color | Custom priorities inherit ordinary text styling; **no automatic unique color** or color-picker setting exists. Built-in CSS remains keyed to original priorities. |
| Dashboard color | Custom priorities default to **blue**. New priorities do not receive a distinct palette automatically. |
| Removal | **Remove priority** asks for confirmation. Unused priorities are permanently deleted. A priority referenced by a current ticket or priority-change history is archived instead. Archived choices remain on existing tickets, historical filters, dashboard counts and reports, but cannot be selected for new tickets/imports or newly assigned. **Restore priority** reactivates the same key. The last active priority cannot be removed. |
| SLA targets | New tickets snapshot current settings. Editing global values does not rewrite existing policies. Explicitly changing a ticket's priority adopts the latest selected target without resetting elapsed time. Completed response/resolution results stay preserved. |
| Critical exception | Only the existing `critical` key supports supervisor-approved workaround acceptance; naming or ordering a custom priority does not grant that behavior. |

New settings are effective on the next request. The config file supplies the support calendar and 20% warning threshold, and is a pre-migration fallback for targets. Once the table is installed, changing a local test-mode environment flag alone does not override its stored values.

### Submission acknowledgement

Successful non-IT submissions redirect to the dashboard with a one-time, dismissible thank-you popup containing the subject and ticket code. It displays configured **7:30 AM–7:00 PM daily** support hours, explains after-hours requests will be reviewed when support resumes, and directs users to **All my tickets**. This is a submission receipt, not an IT acknowledgement or SLA response milestone. Failed submissions and IT submissions do not trigger it. Optional feedback waits until the receipt closes. The shared page header no longer shows the role badge.

### Employee dashboard

- Employee dashboard cards show Total, Open, Not started, In progress and Resolved. Each shows a count and percentage of the employee’s total. The Resolved card opens the employee’s resolved tickets awaiting closure.
- **Need IT support?**, Create ticket and View my tickets are at the top.
- Sidebar: Dashboard, Create ticket, All my tickets. Use the status filter for open or closed tickets.
- Cards open the corresponding status-filtered ticket list.

### IT member dashboard

- Same status counts/percentages, using currently assigned tickets rather than team-wide tickets.
- Support-workload quick actions link to creation, own assignments and all tickets.
- Own resolver rating: average out of five and number of rated tickets; missing feedback shows Not rated yet.
- Priority cards: Critical, High, Medium and Low. Counts include all currently assigned statuses. Clicking clears incompatible status/date/closure filters and opens the matching assignments.
- Sidebar includes Dashboard, Create ticket, Assigned to me and All tickets, with thin outline icons and selected-state styling.

### IT leader dashboard and reports

- **Manage team support** is at the top.
- Dashboard categories match Ticket reports: Total, Not started, In progress, Resolved, Closed, Unassigned active. Counts include the selected live/preview environment, independently of table filters.
- Dashboard percentages divide by total environment tickets. Active unassigned/unclassified queues overlap status counts and should not be added to them.
- Clickable closure totals: Today, This week, This month, This year, using `closed_at` in Asia/Manila. Periods overlap.
- Priority cards include all team tickets and open the corresponding priority-filtered All tickets table.
- Ticket reports cards and closure totals on list pages are keyboard-accessible links that filter the destination table; matching selections are highlighted.
- Staff workload includes assignable members **and leaders**, including zero-assignment accounts. Assignment counts follow the current assignee; resolved counts follow the recorded resolver and include closed tickets. The displayed percentage is resolver-completed tickets ÷ current assigned tickets × 100 (zero when there are no assignments); reassignment can make this exceed 100%, so it is not a resolution success rate. Ratings also follow the recorded resolver. Click the member name or Assigned tickets to select the assignee; click Resolved tickets to select the resolver and clear status/closure-period restrictions. Other table filters remain in effect, so filtered row totals may be lower than the environment-wide panel totals.
- The leader dashboard shows the SLA performance panel with grouped metrics, branch backlog and expandable definitions. The ticket lists, including **Assigned to me**, do not display this panel.
- Sidebar includes Dashboard, Leaderboard, Create ticket, All tickets and Assigned to me. Open and closed tickets are status filters.

### Leaderboard

Leaderboard rank and podium order now use frozen **resolution points**, separate from resolved-ticket counts. Priority values: Critical 7, High 4, Medium 2, Low 0, plus up to 3 Time Completion points. IT Supervisors configure each priority's integer Priority points (0-7), Time Completion points (0-3), and optional description (up to 500 characters) under Admin > SLA & priorities. New custom priorities have an explicit score field, defaulting to 0; archived priority scores never rewrite existing awards. Descriptions appear as `Priority - Description` only in the Create Ticket priority selector, with normal labels when blank.

`TicketSla::apply` captures current priority, label, configured Priority/Time points, effective resolution deadline, calendar lateness, resolver and resolution instant in `tickets.sla_state.resolution_score` when permanent resolution is recorded, including a supervisor correction in the same save. This uses live score settings at resolution and the saved SLA resolution target/support calendar to establish a deadline; lateness after that deadline is elapsed calendar time. The resolved activity retains the same score evidence. Later priority/label/score edits and ticket closure cannot rewrite the snapshot. Workaround acceptance alone does not award resolution points. Resolved and closed tickets contribute one award each; reopening removes completion credit and clears the current tracked score, and re-resolution replaces it. Rejected and revision-held tickets are excluded. Resubmission clears prior resolution evidence. Actual resolver, not current assignee, receives points.

The 2026_11_24_000001_add_ticket_priority_scoring migration adds `ticket_priorities.score_points` and `description`, seeds the four initial scores, and backfills existing resolved/closed tickets once. `TicketResolutionScore::backfill` recovers the priority at the latest resolution by reversing later recorded priority changes, records the award and a `resolution_score_backfilled` activity, and never overwrites an existing snapshot. A ticket without a recorded resolver/resolution instant remains unscored; records with no resolvable owner remain outside attribution. Historical awards use the initial configured points at migration time because older tickets did not have scoring settings. Unknown historical priority keys receive 0 points.

Leaderboard points open the existing resolved-ticket drill-down, now showing the captured priority and points for each ticket. Main and drill-down XLSX exports include points; the summary also identifies counted resolutions missing score evidence. Date filters still use resolution date. The pie and Share column remain explicitly based on resolved-ticket counts, not points, so counts, points and ratings are not conflated. Validation is in `tests/Feature/TicketPriorityScoringTest.php` (isolated SQLite); existing priority-setting/order regression fixtures include the points field.


The main table includes average response and resolution **support minutes**, to two decimals, with eligible sample counts. These are calculated from the same resolved/closed-ticket cohort and selected resolution-date range as the ranking, credited to the recorded resolver. Response times describe that cohort, even if another person acknowledged the tickets. Missing milestones are excluded separately per metric and display N/A when there are no samples. Reopened and review-held tickets are excluded. XLSX includes the averages/counts. The chart uses exact-count filled SVG sectors, including shares above 50% and the full-circle case.

Leaderboard viewing is position-based: IT Supervisor and Executive Vice President positions may view it; only authorized IT staff may use the existing export actions.

Each employee drill-down has an XLSX export for the selected date range and view: resolved tickets, overdue tickets, or ratings and comments. The export includes all matching rows across pages.

IT supervisors and Executive Vice Presidents can view `/tickets/leaderboard`, implemented by `TicketLeaderboard.php` and `TicketLeaderboard.jsx`.

- Podium cards have a common baseline and stationary heights in rank order. Only the cat icons bob, and reduced-motion preferences suppress that animation. The pie legend footer shows total resolutions and total share (100.00% with resolutions, 0.00% without).
- Click a member’s resolved count, overdue text or rating to open a detail view for that member and calendar period. All three drill-downs open full ticket details from the subject, including ratings rows. Ratings show the latest counted score per ticket and its comment. The views paginate at 15 entries. Clickable leaderboard values have no underline and retain keyboard focus styling.

- Top cats podium: second left/silver, first center/gold, third right/bronze, with cat medals. Only positive-point members occupy podium slots; missing places show an empty state.
- Pie chart and legend: member names, resolved counts and contribution percentages, using exact counts for segment sizes.
- Ranking table: rank, employee name/role/branches, leaderboard points, tickets resolved, contribution share, average resolver rating out of five with rated-ticket count, and attention/overdue work. Top-three cards also show average rating. Members without feedback show Not rated yet (0 rated tickets).
- The leaderboard includes the current IT member, IT intern and IT team leader roster, including staff with zero resolutions.
- Selected-period resolved/closed tickets count once for `sla_state.resolved_by`, falling back to the latest resolved activity actor. Current assignee is never substituted for resolver.
- Reopened tickets are excluded until resolved again. Historical events are not counted as separate resolutions.
- Leaderboard ratings use the latest feedback per ticket in the selected live/preview environment, attributed to frozen resolved_by or the preceding resolved activity actor. Half-star values are retained in averages, displayed to one decimal. Reassignment does not move ratings. Existing feedback remains attributed even if its ticket is reopened; completion counts still exclude reopened work. Ratings do not affect ranking, podium order or pie shares.
- Contribution = each person's resolutions ÷ all ranked staff resolutions. Zero denominator yields 0%.
- Equal point totals share competition rank; names then IDs break display ties. The podium displays at most three members, even if more tie.
- Overdue = current open assignments with an enabled, incomplete, breached resolution SLA. Accepted workarounds are not outstanding overdue work. Historical breaches on completed tickets are not this column's definition.
- Ranking explanations are expandable. The page matches the supplied white-card/pale-blue-table reference and adapts to narrow screens. A Day/Week/Month/Year/All time selector uses current calendar periods in Asia/Manila (All time is default). Resolution counts use latest resolution date; ratings use feedback-submission date; overdue counts use ticket creation date and current overdue state. Top three, ranking and pie shares recalculate. Export leaderboard XLSX downloads the same selected-period member rows with a Scope sheet.

## Ticket creation form and storage mapping

| Display order / field | Source or stored field | Rules |
| --- | --- | --- |
| Employee name | `creator_id`, `employee_name` | Server identity and name snapshot; read-only |
| Department | `employee_department` | Automatically displays the account department as read-only; server replaces submitted department with the account relationship name. Missing account department blocks creation and asks the user to contact an administrator. |
| Branch affected | `branch_id` | Required; shared branch-permission scope |
| Ticket subject | `subject` | Required, max 180 characters |
| Affected system, equipment, application or service | `affected_asset` | Required, max 255 |
| Ticket category | `category` | Hardware, Software, Network, Account & Access, Other; UI adds examples but stores canonical category only |
| Initial priority | `priority` | Required on the create-ticket form. Choose a configured priority from `ticket_priorities`; the initial defaults are Critical, High, Medium and Low. Custom priorities are also accepted. |
| Details of issue | `description` | Required, max 10,000 |
| Business or clinical operational impact | `operational_impact` | Required, max 5,000 |
| Screenshot or supporting-file links (optional) | `supporting_links` JSON array | Up to 10 HTTP/HTTPS URLs, max 2,048 characters each, one per line; no images/files uploaded or fetched |

Priority and ticket status are separate fields. Reporting time uses the server's ticket creation timestamp. SLA has its own UTC receipt field.

The button is **Create ticket** for all roles. Reporting channel and inability-to-create reason fields have been removed for every role; the issue description supplies the explanation. They are assigned to the creating IT worker and use current creation/receipt time. Employee submissions start unassigned. All form submissions require an initial priority. Every new ticket starts `not_started`; clients cannot set creator, initial status or arbitrary assignment.

Historical ticket names, department snapshots and retained descriptions are not rewritten to invent missing information.

## Workflow and management dialog

```mermaid
flowchart TD
    A[Create or confirm XLSX import] --> B[Not started]
    B --> C[Acknowledge with assessment and next steps]
    C --> D[In progress]
    D --> E[Pause for approved waiting reason]
    E -->|Resume with explanation| D
    D --> F[Restore service temporarily]
    F --> D
    F --> G[Leader accepts Critical workaround]
    G -->|Corrective work completed| H[Resolved]
    G -->|Workaround fails| R[Reopen with reason]
    D --> H
    H -->|Leader closes with explanation| I[Closed]
    H --> R
    I --> R
    R --> D
    I --> J[Optional queued star feedback]
```

| Action | Behavior / required information |
| --- | --- |
| Assignment / priority / status | Leader may assign/reassign and revise priority with a reason. Staff may move assigned work to In progress; this alone is not acknowledgment. |
| Acknowledge | Assessment and next steps required. Records actual responder; starts In progress when Not started; requester is notified. Required before resolving an SLA ticket. |
| Send progress update | Message required. Optional vendor/reference/notification time, next-update estimate and related ticket ID in the same environment. |
| Document SLA risk / delay | Message, reason, actions taken, assistance/approval required and next-update estimate. Does not automatically extend or pause SLA. |
| Restore service temporarily | Workaround details required; remaining work/next steps optional. Ticket stays open and timer continues. |
| Accept Critical workaround and recovery plan | Leader-only, Critical ticket, already acknowledged. Details + plan required. Satisfies resolution target while corrective work remains open. |
| Resolve ticket | Issue found + Fix applied and verification required for tracked tickets. Records resolver, stops resolution work, notifies requester. Older detailed resolution payloads remain accepted for compatibility. |
| Confirm service is working | Requester-only, resolved ticket. Confirmation is optional; does not close the ticket. |
| Close ticket | Leader-only, must already be resolved; tracked tickets require resolution documentation and closure/follow-up explanation. Records `closed_at`. Requester confirmation is not enforced as a prerequisite. |
| Reopen | Leader or current assigned member, reason required for tracked tickets. Closed/resolved or accepted-workaround ticket returns to In progress, clears closure/confirmation, resumes original remaining allowance. |
| Reply / continuing issue | Requester-only, message required. Does not automatically reopen, resume a pause or close a ticket. |

Closed tickets must be reopened before further IT management. Employees cannot directly close, reopen, reassign or change priority after creation. No automatic closure exists. **Open tickets** includes Not started, In progress, Resolved and Pending revision. Rejected and Closed are excluded from Open. Resolved tickets await a separate closure action.

History is displayed oldest first, using creation timestamp then ID to break ties. Backend activity relationship remains newest-ID-first for latest-event attribution. Important actions, status transitions, assignments, warnings, replies, imports, ratings and dismissals are stored as activity entries.

### Review of IT member submissions

- Only an IT leader may reject or return tickets created by an IT member, including interns. The server reloads the ticket under a row lock and checks the creator’s role and current status. Not started, In progress and Resolved are eligible. A pending revision can still be rejected.
- Send back requires a comment, sets `revision_requested`, records the comment in activity history and sends the creator a database notification that links to Pending revisions.
- Reject sets `rejected`, records an optional reason, notifies the creator and keeps the ticket and history. Both review statuses are excluded from leaderboard resolutions, overdue totals and rating calculations.
- The revision queue selects only pending tickets created by the signed-in member. Resubmission validates the editable subject, issue details, affected system, impact, links and reporting details. It preserves the original ID, category, location and priority, records an activity, returns the ticket to In progress and notifies the leader who requested the revision.
- Normal management and requester actions are blocked while a ticket is pending revision or rejected. The resolution clock stops during the hold and resumes accumulated time after resubmission. Prior resolution and workaround state are cleared on resubmission so the work can be resolved again.

## Optional half-star feedback

The old Rate the resolving IT staff dropdown option is removed from the visible management actions. `TicketFeedbackQueue.jsx` displays a modal in the ticket module when the requester has eligible closed tickets and is not creating/editing a ticket.

- Text: **How was our service?**, followed by subject and resolver attribution explanation.
- Five initially blank stars; ten radio hit targets support 0.5–5 stars in 0.5 increments, with hover preview, half fill, native keyboard selection and focus styling.
- Optional comment appears only for ratings **3 or below**. Higher ratings submit an empty comment.
- Submit requires a deliberate nonzero rating; supplying feedback itself is optional. Close, Escape, overlay dismissal or Skip advances the queue.
- Rating eligibility uses the actual resolver and configured ticket workflow roles. Nobody can rate themselves. IT members cannot rate another IT member. An IT team leader may rate an IT member who resolved a ticket that leader requested; this does not grant rating access to tickets requested by someone else. Ordinary employee feedback remains available. The queue excludes ineligible tickets, and direct submissions are rejected under the same policy. Existing ratings are not rewritten.
- Queue is independent of table filtering/pagination, scoped to creator + live/preview environment, ordered by closure time then ID. A known recorded resolver is required.
- Skip persists `feedback_dismissed` without fabricating a rating or consuming the review opportunity. Eligible requesters can later choose **Leave A Review** beside **View** in the closed ticket row or mobile tile. This reuses the half-star popup; comments remain optional and appear for three stars or lower. A submitted rating stores `rating` and frozen `resolved_by` in activity JSON; no rating column/migration is required for half stars.
- Closed-state, ownership and duplicate guards are rechecked under a row lock. Repeated submits cannot create additional ratings. Only an actual `feedback` event blocks future reviews; dismissal alone does not. Rated or dismissed tickets are not automatically prompted again after a later reopen/closure cycle. The manual review button is absent after submission, including after reopening and closing again. Only the ticket creator can review, with the existing self/IT-peer restrictions.
- Member averages and leader workload use latest feedback per ticket for historical compatibility and actual resolver attribution. Older feedback can fall back to the preceding resolved activity, never current assignee.
- Existing Modal/Headless UI handles focus, dismissal and scroll locking. Queue refresh happens through ticket-module polling, not a global popup on every unrelated application page or a websocket push.

## Tables, filters and scope

On phones, ticket lists, leaderboard tables, location administration, handover records, and workbook previews use labeled cards. Filters and action buttons wrap within the page, form fields stack, and ticket dialogs stay inside the visible viewport with an accessible close control. Mobile inputs use a 16-pixel font and form controls have at least 44 pixels of height.

Nine sortable data columns: Subject, Description, Category, Status, Timeline, Priority, Branch, Ticket creator, Assigned to. Clicking the subject opens the full record with intake details, category, location, dates, SLA and history. The role-appropriate View/Manage/Reopen button remains below it. In Pending revisions, the subject opens the revision form. Timeline shows Created, Responded Time, and Resolution Time as plain text. The last two lines show completed SLA durations or Pending. Timeline sorting uses creation time. There are no separate Action or SLA columns. A request-details disclosure shows current intake fields. The table wraps within its panel; below 850 px of panel width, rows switch to labeled ticket blocks with a separate sort control so all fields remain visible without sideways scrolling. This responsive layout is specific to ticket lists, not the leaderboard or workbook preview tables.

| Parameter | Accepted values / interpretation |
| --- | --- |
| `view` | Legacy bookmark/export parameter. The screen is normally selected by its path, which takes precedence over this query parameter.  Employee: dashboard/all/open/closed, plus leaderboard for Executive Vice President. Member: dashboard/assigned/all. Leader: dashboard/leaderboard/all/open/closed/assigned; legacy reports bookmark normalizes to open. |
| `status_filter` | all/open/closed/not_started/in_progress/resolved/unassigned/revision_requested/rejected. Unassigned means active Not started/In progress with no owner. |
| `branch_filter`, `location_filter` | Directory branch ID or custom location ID. The selector sends one at a time. Historical custom locations remain filterable. |
| `selected_ticket` | Numeric ticket ID to open in the details/manage dialog, independent of pagination and table filters. Employees can open only their own live tickets; unavailable or unauthorized IDs return 404. |
| `resolver_filter` | Supervisor-only resolver ID on All Tickets; currently resolved/closed tickets only. Uses `sla_state.resolved_by`, falling back to the latest resolved activity. Combines with other filters and filtered XLSX exports. |
| `assignee_filter` | Assigned user ID on the IT All tickets view. Combines with status, priority, location, dates, and search. |
| `priority_filter` | `all` or any stored priority key from `ticket_priorities`. All ticket lists expose it; applies in the backend to the authorized query. |
| `search` | Subject or description, max 180 characters; OR conditions grouped inside the role scope. |
| `date_from`, `date_to` | Optional creation dates, YYYY-MM-DD, inclusive Asia/Manila days. Either bound alone is accepted; end must not precede start. SQL uses start of day through exclusive next-day boundary. |
| `closed_period` | day/week/month/year, using closed_at and current Closed status. Removable active filter. |
| `sort`, `direction` | subject/description/category/status/created_at/priority/branch/creator/assignee and asc/desc. Defaults created_at desc. Explicit whitelist; related names use subqueries; ID breaks ties. Priority ascending is Critical→High→Medium→Low. |
| `per_page` | 5/10/15/all, defaults 10 and remembered in session `tickets.per_page`. All still enforces identity and filters. |
| `leaderboard_period` | all/day/week/month/year; leader-only leaderboard calendar range, separate from ticket-date and SLA report filters. |
| `leaderboard_member`, `leaderboard_detail`, `leaderboard_page` | Member ID from the current roster, detail type (resolved/overdue/ratings), and optional page. Applied together on the leader-only leaderboard. |
| `report_period` | all/day/week/month/quarter; applies to SLA received date, not ordinary ticket summaries. |

Creation-date filters apply as soon as either date is selected or removed. An inverted range is shown as invalid and is not sent until corrected. **Clear filters** clears date bounds, search, status, priority and closure period, while retaining the current page type, sorting and page size.

Navigation preserves relevant filters, sort and page size. The Branch filter combines directory branches and custom locations by name, including retired locations for historical tickets. IT staff can filter All tickets by assigned staff member. Filter controls size to fit their options and wrap on narrow screens. Clear filters resets these selections. Applying filters starts a new first page; pagination links retain query parameters. Summary cards deliberately clear incompatible dates/status/closure settings when opening all-time counts; several status/report links can retain the current priority filter. Combined filters intersect. Summary totals themselves do not shrink with table filters.

Ticket-module data polls every 60 seconds while the document is visible and no ticket editor is selected. Props include counts, workload, rating, leaderboard and pending feedback. This is polling, not realtime push; no guarantee of immediate closure popups while on another page.

## XLSX import and export

`TicketWorkbookControls.jsx` uses native download anchors and Inertia upload/confirmation forms. The workbook actions sit at the upper right of the ticket table, above the filters on All tickets and Assigned to me. IT members can export, and IT Team Leaders can import and export. The leaderboard provides its own export button.

**Export:** IT members and IT leaders only. Employee-workflow accounts see no export controls and receive HTTP 403 on direct live or preview export requests. Full authorized filtered/sorted Tickets sheet, not just the visible page, maximum 10,000 tickets. Narrow filters above that limit. Includes Export scope and Dashboard summary; leader workbooks add Ticket reports, SLA performance and Staff workload. Member summary includes own resolver rating/count. All cells are explicitly strings to prevent formula interpretation; header freeze, widths, wrapped text and autofilters are added.

Only the Tickets sheet uses table filters. Dashboard/report/workload sheets retain their normal environment/personal scope; SLA uses report_period. Export scope records this distinction. The leaderboard has its own selected-period XLSX export, separate from ordinary ticket/report export.

**Import:** IT leader only, creates new tickets only. Download template → upload → validate all rows → review employee/branch/subject preview → confirm or discard. It never updates old IDs/statuses/history/timestamps. Batch is transactional; tickets enter SLA and receive import audit entries. Live imports notify IT through the existing bell; preview imports suppress notifications.

Exact first-sheet headers, in order:

```text
employee_id, branch_affected, subject, category, priority, department, affected_system, details, impact, supporting_links
```

The template includes instructions and employee IDs/names/allowed branches. Employee ID must belong to the live/preview environment, branch must be a directory branch allowed for that employee, category/priority must match canonical values and supporting links use normal URL limits. Blank priority defaults to Low. The database also defaults to Low, and existing unset priorities were converted to Low. Department in the **form** is derived from the account and cannot be changed; current **XLSX importer** instead requires a department string and prefers the account department when available. These paths are not yet identical.

Limits: 5 MB upload; 1–100 data rows; 10 exact columns; up to 3 workbook sheets; 200 ZIP entries and 20 MB expanded size. First sheet is read; formulas there are rejected, not evaluated. Pending raw rows live server-side in session under actor/environment key for 30 minutes. Confirmation revalidates identities and permissions; session-blocked POST serializes confirmation and a consumed token cannot be reused. Expired previews must be uploaded again. Import has no automatic duplicate-subject detection: uploading the same workbook as a new preview can create another batch.

## Database and migrations

**Active ID counter:** `Ticket::withAllocatedTicketCode()` uses `ticket_annual_counters` only. `ticket_category_counters` and `ticket_location_category_counters` are legacy tables, referenced by historical migrations rather than current allocation code. They have not been removed by this documentation update. Any cleanup should use a new migration after backup and deployment-version verification; retain historical migrations. Do not remove `ticket_annual_counters`.

**Policy settings:** `ticket_priorities` stores stable key, unique label, response/resolution/update seconds, urgency order and timestamps. Migration `2026_11_12_000001_create_ticket_priorities_table.php` seeds the installed targets without rewriting tickets. Admin HTTP endpoints are `GET /tickets/admin/sla`, `POST /tickets/admin/priorities` and `PATCH /tickets/admin/priorities/{priority}`. Removal uses `DELETE /tickets/admin/priorities/{priority}`; restoration uses `POST /tickets/admin/priorities/{priority}/restore`. Both are supervisor-only. The removal transaction locks settings rows, preserves used keys and prevents removal of the final active choice.

Ticket IDs use `LOCATION-CATEGORY-YYNNNNN`, such as `ALB-HW-2600001`. Categories use **HW** (Hardware), **SW** (Software), **NW** (Network), **AC** (Account & Access), or **OT** (Other). Each location and category pair starts at `00001` each calendar year, based on the ticket creation date. The backfill assigns IDs to older tickets in creation order and advances the counters for future tickets.

The annual ID backfill processes legacy tickets in creation order, using numeric ID for ties. It preserves already issued annual codes and advances the counters in the same transaction. Ticket history keeps its numeric foreign keys, and linked ticket codes in structured activity details are updated. Historic notification messages can still contain old codes. Search accepts the current code. The related-ticket field currently resolves legacy compact codes or numeric IDs, so it does not yet resolve the new hyphenated codes. Apply migrations with ticket writes paused.

`tickets` retains identity snapshots, creator/assignee foreign keys and nullable branch/custom-location foreign keys, subject/description/category/status/priority, department, affected asset, operational impact, supporting-links JSON, timestamps/closed_at, preview flag and SLA policy/state/receipt. Reporting channel/emergency reason columns and copied receipt-history metadata were removed on 20 November 2026.

`ticket_activities`: ID, ticket FK (cascade delete), nullable actor FK (null on actor deletion), type, message, details JSON and created_at; indexed by ticket + creation time. `ticket_preview_users` registers test identities by role/slot. Existing users, roles, branches, departments, notification, cache and session infrastructure remain shared dependencies.

| Migration | Purpose |
| --- | --- |
| `2026_10_23_000001_create_tickets_table.php` | Base table, foreign keys, status/priority and closure indexes |
| `2026_10_23_000002_add_ticket_preview_support.php` | Preview separation and registered test users |
| `2026_10_23_000003_allow_multiple_ticket_preview_members.php` | Multiple preview users per role using slots |
| `2026_10_27_000001_add_ticket_intake_details.php` | Historical expanded intake columns |
| `2026_10_27_000002_add_ticket_sla_tracking.php` | SLA JSON/UTC receipt, channel/emergency metadata and activity table |
| `2026_10_29_000001_remove_obsolete_ticket_intake_fields.php` | Backup and removal of obsolete intake columns |

Cleanup removed `issue_at`, `issue_time_type`, `affected_users`, `affected_areas`, `error_messages`, `troubleshooting_steps`, `follow_up_contact`. The historical add migration remains so fresh installs migrate forward in order. The cleanup archives complete raw rows before dropping columns, aborts on backup failure, and preserves IDs/retained fields. Rollback recreates nullable columns only; archived values require deliberate recovery. SLA receipt is separate from removed issue time.

Local cleanup previously verified 99 retained tickets against `storage/app/private/ticket-backups/before-intake-cleanup-20261029-132122-516da179.jsonl`. That is a historical verification, not a permanent assertion that the live count remains 99. See changelog for the earlier demo reset archive. Backups are private sensitive data, not web downloads; do not commit them.

## HTTP endpoints and backend request flow

All endpoints are inside existing `auth` + `verified` middleware under `/tickets`, with route names prefixed by `tickets.`.

| Method / suffix | Handler | Purpose |
| --- | --- | --- |
| GET prefix | `index` | Compatibility entry point and legacy `?view=` bookmarks |
| GET `/dashboard`, `/all`, `/assigned`, `/leaderboard` | `index` | Named screen paths, with view set by route defaults; role restrictions still apply |
| GET `/open` or `/closed` | `index` | Legacy bookmark redirects to `/all` with the matching status filter after role checks. Legacy `?view=open/closed` also uses the main list. |
| GET `/admin`, POST `/locations`, DELETE `/locations/{ticketLocation}` | `index`, `storeLocation`, `destroyLocation` | IT leader only. List, add, or retire custom locations. |
| GET `/revisions`, PATCH `/revisions/{ticket}` | `index`, `resubmitRevision` | IT member only. List and resubmit the authenticated creator’s returned tickets. |
| GET `/create` | `index` | Form-only page |
| GET `/admin/handover`, POST `/handover`, DELETE `/handover/{handover}` | `index`, `storeHandover`, `revokeHandover` | IT leader only. View, schedule, or revoke assignment grants. |
| POST prefix | `store` | Validated single-ticket creation |
| PATCH `/{ticket}` | `update` | Authorized action, locked ticket, atomic activities/notifications |
| GET `/export` | `index` → `TicketWorkbook::export` | Filtered binary XLSX download |
| GET `/import-template` | `workbookTemplate` | Leader template download |
| POST `/import` | `workbookImport` | preview/confirm/cancel, leader-only, session lock 30 seconds |

`context()` resolves actor/environment first. The authenticated account supplies the actor; active routes use the non-preview scope. Index validates filters and role/view access before data assembly. Store validates branch/department/fields and derives server identity. Update checks environment and requester/staff boundaries, validates action-specific fields, locks and reloads the ticket inside a transaction, rechecks member assignment, checks SLA and applies the action. Notification writes use database notifications.

Core Inertia props: ticketRole, ticketUser, tickets paginator, filters, categories/departments/branches/filterBranches/ticketLocations/branchCodes/members, creationPage, employeeSummary/memberSummary/leaderSummary, prioritySummary, reports/memberWorkloads/memberRating, slaReport/slaPolicy, leaderboard, pendingImport and pendingFeedback.

## Local testing and operations

Use the local role account and sample ticket seeders described above. The previous preview routes were removed. Historical preview fixtures and supporting classes remain in the repository for maintenance and older checks.

Routine operational checks:

```text
php artisan route:list --path=tickets
php artisan migrate:status
php artisan schedule:list
```

Deployments need the ordered migrations, built assets and a running Laravel scheduler. `tickets:check-sla` runs every minute with overlap prevention; `php artisan schedule:work` can drive local testing. Running the checker may send real website notifications and is not a read-only check. No deployment or scheduler activation is performed by this documentation update.

Build with the configured Node/npm runtime. On this workstation the known fallback is:

```powershell
& 'C:/Users/s2010/AppData/Local/Author Software/nvm/installs/v24.22.0/node.exe' node_modules/vite/bin/vite.js build
```

Do not run demo reset during deployment. Use backups and staging acceptance for migration/data changes. Unrelated composer.lock/composer.phar changes were already present during original work; no dependency installation was required for XLSX.

## Tests and verification status

See [code map](TICKETING_CODE_MAP.md#verification-files) for every test's purpose. Typical targeted checks:

```text
node tests/ticket-form-submission.test.mjs
node tests/ticket-rating-dialog.test.mjs
php tests/verify-ticket-department.php
php tests/verify-ticket-sla.php
php tests/verify-ticket-feedback.php
php tests/verify-employee-ticket-dashboard.php
php tests/verify-ticket-leaderboard.php
php tests/verify-ticket-workbook.php
php tests/verify-ticket-codes.php
```

The standalone PHP checks use the configured local database and real code. Most write-producing checks roll back and fake notifications; review each script before using it against any other environment. Read-only dashboard checks require existing preview accounts. No broad production test authorization is implied.

Historical targeted builds/checks passed after their corresponding changes; this documentation audit does not rerun them or claim all scripts are currently green. `verify-ticket-schema.php` compares current rows against an old cleanup archive and will legitimately fail after those retained values are edited. Some older fixtures still use department strings that may not exist after the validated department dropdown; fixture maintenance may be needed before running older preview/feature checks. The full fresh-database feature suite was previously blocked by an unrelated procurement migration referencing purchase_orders before creation; it has not been reconfirmed or fixed here. Automated module checks do not replace an authenticated browser walkthrough, which has not been recorded as completed.

Known implementation distinctions: SLA/view labels may still use internal P1/P2 terminology in some explanatory controls/configuration; visible priorities use database-backed labels, initially Critical/High/Medium/Low. Branch/department names are dynamic. The account department is snapshotted into new tickets; ticket creation cannot change it or the user account. UI time formatting in some table/history cells uses browser timezone, while date filters and reports use Asia/Manila; SLA instants use explicit UTC casts. The standard creation code and import paths should be checked together when changing timestamp storage.

## Documentation maintenance checklist

For every ticketing change:

1. Update this guide's affected role/screen/workflow/filter/import/data section.
2. Update SLA_IMPLEMENTATION.md when targets, timers, warnings or reporting formulas change.
3. Update TICKETING_CODE_MAP.md when adding/removing/renaming code, props, routes, migrations or tests.
4. Add a dated changelog entry describing behavior, replaced behavior, schema/data effects and validation actually performed.
5. Update regression fixtures alongside field/permission changes; distinguish tests executed from historical results.
6. Record local migration/backups and deployment status without publishing sensitive rows or credentials.

This is a repository maintenance convention, not an automation that silently watches or edits future code.


## Dated implementation notes

These entries record earlier implementation steps. The current reference sections above take precedence where later changes supersede earlier wording (especially minutes versus hours and pause permissions).

## 2026-11-12 - Correct leaderboard pie sectors

Replaced thick dashed circles with filled SVG sectors in the locally served merged project. Exact counts determine angular spans, shares over 50% use the large-arc flag, and a sole contributor renders a full circle. Empty totals retain the neutral circle. Counts, date filters and percentages are unchanged.


## 2026-11-12 - Per-member SLA times in leaderboard

Added average response and resolution support minutes (two decimals) and eligible sample counts per IT staff member, including supervisors. Uses the same currently resolved/closed tickets and resolution-date period as the ranking, credited to recorded resolver rather than current assignee. Response averages describe the resolver's completed-ticket cohort, not necessarily acknowledgments performed by that person. Legacy/untracked tickets and missing milestones are excluded separately per metric; no samples displays N/A, while actual zero remains zero. Reopened, denied and revision-held tickets are excluded as in existing rankings. XLSX summary export includes averages and sample counts. Rankings, SLA targets and timer logic are unchanged.


## 2026-11-12 - Expanded temporary handover action

Active handover members now receive Assign / priority / status instead of the assignment-only action. They can assign an active IT member in the same live/test scope, change Low/Medium/High/Critical priority with a required reason, and move eligible tickets to In progress (or keep current status). Reopening resolved tickets requires a note. SLA checks, activity history and notifications use the existing pipeline. Grant dates, active account status, revocation and ticket eligibility are rechecked server-side under locks. Closed/denied/revision-held tickets remain excluded; closure, review approvals and administrative permissions remain supervisor-only.


## 2026-11-12 - Non-IT submission receipt popup

After a non-IT employee successfully creates a ticket, the dashboard shows a dismissible thank-you receipt with subject and ticket code. It uses a one-time session flash set only after commit; failed validation and IT submissions do not trigger it. The popup closes with Got it, the close button, Escape or outside click through the shared Modal component. Feedback popups wait until the receipt closes. Partial refreshes do not reopen a dismissed receipt. This confirms receipt only and does not record IT acknowledgement, change status or stop response/resolution SLA timers.


## 2026-11-12 - Supervisor-managed SLA priorities

Open Ticketing Admin > SLA & priorities (`/tickets/admin/sla`). Only the IT Supervisor/leader role can read this screen or use its POST/PATCH endpoints; handover members, employees and EVP do not inherit policy administration. Each priority has an editable label, positive whole-number response/resolution support minutes, optional progress-update minutes, and urgency order (1 highest). Resolution must be at least the response target. Blank update interval disables periodic progress reminders for that priority. The 20% resolution warning and support calendar remain unchanged.

The `ticket_priorities` table stores stable unique keys, unique display labels, response/resolution/update seconds, urgency order and timestamps. The new migration seeds the four installed priorities from the current configuration, including explicitly enabled local test targets. It does not rewrite tickets. Labels can change without changing keys or breaking historical ticket references; deletion is not provided. New priority names produce stable slug keys and appear automatically in creation, management/handover selectors, filters, priority dashboard cards, priority sorting, SLA performance rows, workbook templates/import validation and exports. Critical retains its special supervisor-approved workaround workflow; adding or reordering a priority does not give it that exception.

New tickets snapshot the latest database-backed policy. Editing admin settings does not silently change targets or elapsed time on existing tickets. Explicitly changing a ticket's priority copies the latest target for the newly selected priority into that ticket's policy without restarting its accumulated clock. Completed response/resolution milestones retain their saved completion targets and elapsed time, including on-time completion following a later priority upgrade. Configuration remains the fallback before migration; the database becomes authoritative afterward. Settings are global to the ticketing module, not per employee or branch.

Local setup: the specific `2026_11_12_000001_create_ticket_priorities_table.php` migration was applied successfully. Integration checks for authorization, validation, duplicate names, custom creation/import/filter/sort and policy preservation passed. Handover, submission receipt and leaderboard SLA regression scripts also passed. Fixtures/settings from verification were rolled back and notifications were faked. PHP syntax checks and the frontend build passed. Browser testing remains with the requester.


### 2026-11-12 - Operating hours in submission acknowledgement

TicketSubmissionAcknowledgement.jsx now shows that IT reviews/responds during operating hours and that after-hours tickets are reviewed when support resumes. Tickets/Index.jsx passes the configured SLA opens/closes values to the popup, currently 7:30 AM-7:00 PM daily. Hours use wall-clock formatting without browser timezone conversion; no SLA timer or ticket status changes.


### 2026-11-12 - Remove ticketing role badge

Removed the upper-right role badge from the shared ticketing page header in resources/js/Pages/Tickets/Index.jsx. Role-based permissions and navigation are unchanged.


### 2026-11-13 - Hour-based SLA customization and acknowledgement wording

TicketSlaSettings.jsx and TicketPriorityController now accept response_hours, resolution_hours and optional update_hours in support hours only, allowing fractional values such as 0.5. The server validates positive durations up to 8760 hours and converts them to rounded whole seconds (minimum one second). Existing stored targets are displayed in hours and retain their whole-second values when saved; no database or historical ticket conversion is needed. This supersedes previous minute-input documentation. The acknowledgement popup now explicitly directs requesters to the “All my tickets” page while retaining operating-hours guidance. Updated verify-ticket-priority-settings.php for fractional-hour conversion and invalid-value coverage.


### 2026-11-13 - Remove SLA pause permission for all roles

Removed the Pause resolution timer action and pause-reason form from Tickets/Index.jsx. TicketController rejects pause actions and pause_reason payloads; TicketSla::apply independently rejects pause for every role and no longer implements pausing. Historical behavior at this date: existing paused tickets retained Resume resolution timer. This compatibility feature was subsequently removed on 16 December 2026 after the last paused local ticket was deleted. Automatic resolution completion and review-hold/revision behavior are unchanged. No ticket data or elapsed time was rewritten. Tests: tests/verify-ticket-no-pause.php covers server rejection for supervisor/member/employee, unchanged state/history and legacy resume. Recent ticket feature changes are committed to taskmodule-ticketing-merge; local launcher/process files are excluded.


## 2026-11-19 - Priority removal, archiving and restoration

Admin > SLA & priorities now supports confirmed removal: never-used priorities are deleted, while current-ticket or priority-change-history references cause archiving. The additive migration `2026_11_19_000001_add_archived_at_to_ticket_priorities.php` adds nullable indexed archived_at and was applied locally. It archives/deletes no existing priorities by itself. Archived cards are labeled and read-only with a Restore priority action. At least one active priority is required.

Historical `priorityLabels` and target lists retain archived rows for display/filter/report/sort; `selectablePriorityLabels` and active-only policy targets drive creation, supervisor/handover selections and XLSX imports. A ticket already on an archived priority can keep it during unrelated edits; changing away does not permit changing back until restoration. New tickets and priority-change writes acquire the same priority-row lock used by removal and reject archived/deleted keys, including stale submission/import attempts. Existing saved SLA policy/state and completion results remain unchanged. Blank-priority imports use Low when active, otherwise the first active configured priority.

Verification: the removal integration script passed deletion, archival, restore, authorization, historical filter/timer preservation, new-use rejection, historical-reference protection, fallback-default and last-active checks. Priority-settings, handover and submission-receipt regression scripts passed; fixtures/settings were rolled back and notifications faked. PHP syntax and Vite build passed. No GitHub push was performed for this feature.


### 2026-11-19 - Matching removal confirmation popups

Priority and custom-location removal now use the shared TicketRemovalConfirmation.jsx modal. This replaces the priority inline confirmation and the location browser-native confirm. The popup names the selected item, explains priority delete/archive or location retirement, and provides Cancel and Confirm removal. No request is sent on opening/cancelling; the dialog disables controls and dismissal during submission, closes after success and shows server errors on failure. The shared Modal supplies focus containment and Escape/outside dismissal when idle, with Cancel initially focused. Tickets/Index.jsx and TicketSlaSettings.jsx call their existing removal endpoints; server permissions, history preservation and archive/delete rules are unchanged.


### 2026-11-19 - Automatic unique urgency ordering

Priority order is now a position, not an independent number. TicketPriorityOrdering.php locks the roster in a transaction, removes the edited row from its old position, inserts it at the requested position, and assigns consecutive positions to all rows (including archived priorities). Values beyond the list append to its end. The service writes through unused temporary positions before final positions to avoid collisions during swaps; transaction retries handle concurrent edits. Unused-priority deletion compacts positions; archive/restore retain positions. Priority keys, SLA targets, ticket policy/state and history are unchanged.

Migration 2026_11_19_000002_make_ticket_priority_order_unique.php normalizes existing ties/gaps by prior sort_order then ID and adds a unique database constraint; applied locally. TicketPriorityController.php delegates saves/compaction to the new service. TicketSlaSettings.jsx refreshes shifted server-owned positions on other cards and explains insertion behavior. tests/verify-ticket-priority-order.php verifies insertion, moving, append, archived/restored positions, deletion gaps, uniqueness and unchanged keys/targets using rolled-back fixtures. Ordering/settings/removal checks, PHP syntax and frontend build passed. No push performed.


### 2026-11-19 - Prevent stale priority-admin success notification replay

The shared FlashMessage.jsx previously reran its success handler whenever the flash/errors object identities changed, even if the success text came from an older action. Ticket admin pages also inherited the ticket list's one-minute partial refresh. HandleInertiaRequests.php now assigns each server flash event an ID; flashEvents.mjs remembers displayed event IDs across SPA page remounts. FlashMessage.jsx reacts to primitive message/event values, handles validation feedback separately, and retains the existing flash-toast custom event. New saves with identical success text still display because they receive different event IDs. Tickets/Index.jsx skips polling on creation and admin/location/handover/SLA-settings views; ordinary ticket views retain polling. No priority data, ordering or SLA targets were changed. tests/flash-notification-events.test.mjs verifies clone/poll/remount deduplication and independent same-text saves; both checks, PHP syntax and the frontend build passed. No browser tests or push performed.


### 2026-11-19 - Ticketing notification replay audit

Reviewed shared success/error toasts, location/handover/priority inline banners, creation receipts, feedback queue, lifecycle bell notifications and SLA scheduler deduplication. Removed duplicate persistent success banners on admin screens in favor of the shared one-event toast. Validation errors now carry event IDs and do not replay from retained polling props; genuine subsequent failures still notify. Submission receipts use ticket-event identity across SPA history remounts. Shared notification bell paging/refresh merges by notification ID, includes newly arrived alerts without dropping older pages, and accepts authoritative read state; marking a notification read now completes before destination navigation, with rollback/error feedback if it fails. Existing custom flash-toast events remain supported. No ticket/SLA/recipient rules were changed.

New notificationList.mjs helper and notification-list.test.mjs cover overlapping pages, refreshed alerts/read state and cleared lists. Extended flash-notification-events.test.mjs covers receipt and validation replay. verify-ticket-notification-replay.php uses fake notifications, a fixed clock and rolled-back fixtures to check one warning per cycle/recipient, one later breach, deduplicated progress reminders, a fresh reminder after a genuine new cycle, review-hold suppression, read-only ticket pages, and bell payload identity. Notification, receipt and handover checks passed. Build and PHP syntax passed. These are source and automated checks; no interactive browser audit was performed and no push was performed.


### 2026-11-19 - Sidebar page label capitalization

Ticketing sidebar page labels in Tickets/Index.jsx now capitalize every word: Create Ticket, All My Tickets, All Tickets, Assigned To Me and Pending Revisions. Dashboard, Leaderboard and Admin retain their existing capitalization. Routes and permissions are unchanged.


### 2026-11-19 - Unknown ticket page routes return 404

Added numeric route constraints to ticketing write endpoints for ticket, priority, handover and location IDs in routes/web.php. Previously GET /tickets/r matched the unconstrained PATCH /tickets/{ticket} path and returned 405. Unknown textual paths now match no record action and return Laravel's standard 404 response; /ticket/hello is also unknown. Valid named pages and numeric write routes are unchanged, including auth, binding and role checks. Genuine wrong-method requests on recognized numeric endpoints retain 405; this is not a global 405-to-404 exception conversion. tests/verify-ticket-route-404.php checks unknown paths and valid route names without database writes or controller dispatch.

## Ticket notifications and selected-ticket navigation

`TicketNotification` uses the database channel. The regular feed excludes this notification class in its rows, unread badge, total count, pagination, read-all and clear operations. Ticket notifications are shown only in the IT notifications bell, which is available to authenticated requesters as well as IT staff. Regular bulk actions leave ticket history/read state untouched; IT reads use their own recipient-scoped endpoint. Existing rows do not require a data migration.

New ticket alert URLs are `/tickets/all?selected_ticket=<ID>`. The shared sidebar also constructs this URL from `data.ticket_id` for older alerts. The controller returns `selectedTicket` with the same relationships and SLA snapshot as table records; the React screen opens its existing dialog. Read-only viewing does not grant management permission. The selected ticket can be outside the current table page/filter. Missing, preview-only and unauthorized records return not found. Mark all read does not navigate.

The IT feed polls every 10 seconds while visible and refreshes on window focus. Pending reads block polling; revision counters reject stale responses. Duplicate in-flight reads for the same notice are ignored. Successful reads seed the feed from shared props if its first poll has not completed, then update only the matching feed. Failed reads preserve unread state, display an error and allow retry without navigating. A preview-recipient change clears the loaded feed rather than displaying the real account's fallback alerts.

Tracked closure sends the requester a `Closed: <closure note>` notification after supervisor-only, resolved-first and documentation checks. The rating queue remains driven by eligible closed-ticket props rather than browser push delivery.

### Focused regression coverage added 19 November 2026

- `tests/verify-ticket-bugfixes.php`: current/numeric related IDs, invalid/self links, inactive assignee rejection and tracked closure notification.
- `tests/verify-ticket-workload-filters.php`: current owner versus resolver, legacy resolution history, closed inclusion, combined filters, role restrictions and selected-ticket authorization/URLs.
- `tests/verify-ticket-notification-separation.php`: regular-feed exclusion and ticket history/unread preservation under regular bulk actions.
- `tests/ticket-notification-actions.test.mjs`: separate-feed bulk handlers and failure retry state.
- `tests/ticket-notification-read.test.mjs`: initial-load badge updates, duplicate clicks, failed reads and old-alert selected-ticket navigation.

The PHP integration scripts use the configured local database with rolled-back fixtures and suppressed notifications. Review environment configuration before running them; they are not database initialization commands. Frontend handler checks execute extracted handlers with deterministic doubles and do not replace browser interaction testing.

### Ticket action labels and delay documentation

Action choices use title capitalization without changing the submitted action keys. Document SLA Risk / Delay And Revised Estimate asks for a single required Reason For Anticipated Delay / SLA Risk (`delay_reason`), actions already taken, assistance/approval needed (or none), and revised estimate/next-update time. No second generic message is required. The service uses the delay explanation as the activity and notification message, while retaining optional separate notes from older clients for compatibility. Existing activity records are not rewritten.

### Removed reporting metadata (20 November 2026)

Creation, revision, details, XLSX import defaults, demo generation and SLA receipt events no longer collect or write `reporting_channel` or `emergency_reason`. The migration `2026_11_20_000001_remove_ticket_emergency_reporting_fields.php` drops both columns for all existing tickets and removes these JSON keys (plus `channel` on receipt events) from history. Ticket records and their other fields remain. Rollback restores empty/default columns only; removed values are not recoverable through migration rollback. Descriptions remain the place to explain the issue. IT-created tickets still use creation time, auto-assign to their creator, and follow normal SLA rules.

### Default sorting and partial updates (20 November 2026)

Ticket column headers cycle ascending, descending, then default order (creation time descending, with descending ID as the stable tie-breaker). A different column starts ascending. `filters.sort_active` distinguishes default order from an explicitly selected creation-date sort. Clear filters resets sorting as well as table filters. Sort requests preserve React page state and scroll position and use Inertia partial props (`tickets`, `filters`), so header/sidebar/dashboard props are retained rather than replaced. The server still queries and sorts the authorized ticket dataset. Mobile sort controls can explicitly select a direction. Blank sort/direction parameters restore defaults.

### Position-based ticketing access and account migration (20 November 2026)

The workflow classifier and SQL staff roster use the same rule: IT Team Leader is the supervisor; IT and other IT-prefixed position names are members; missing/non-IT positions are employees. Only the exact trimmed, case-insensitive IT Team Leader position grants supervisor authority. An IT Supervisor position, if later added, is an ordinary IT member under this rule. Database role names do not grant ticket assignment, priority/status management, administration or closure permissions. EVP's explicit leaderboard-viewing exception is retained.

This governs dashboards, table access, assigned-ticket writes, ticket review, rating restrictions, assignable/hand-over rosters, workload and leaderboard membership, and notification recipients. The shared sidebar consumes `auth.user.ticketing_role`, and leaderboard staff labels use position names. Existing actual IT employees appear even when their portal role is admin or employee. IT Staff Workload excludes accounts whose status is Disabled. Historical leaderboard and staff filters retain their own roster scope; active-account checks still govern new assignment and handover choices/validation.

Applied migration `2026_11_20_000002_use_positions_for_ticket_access.php` moves users of obsolete IT TL/IT Member/IT Intern roles to the existing employee role and maps their positions. It removes those three role rows and their obsolete admin ACL entries without copying ACL grants to all employees. Legacy preview registrations are retained under unique employee slots so their data remains isolated. User IDs, passwords, statuses, departments, branches, tickets, histories and existing assignments are preserved. Actual admin users keep their portal roles. This is a forward-only data migration; it does not recreate obsolete roles on rollback.

| Local test login | Portal role | Position | Ticket workflow |
| --- | --- | --- | --- |
| it-tl@tcc.local | employee | IT Team Leader | IT Supervisor |
| it-member@tcc.local | employee | IT Associate | IT Member |
| it-intern@tcc.local | employee | IT Intern | IT Member |

`LocalItPositionAccountsSeeder` supports repeatable local-only creation/correction of these test identities, preserving existing passwords. General local-role seeding calls it after seeding ordinary portal roles. Legacy test seeders no longer create IT-specific portal roles. `verify-ticket-position-access.php` checks actual/test users, old-role-only denial, roster parity, member-submission controls and supervisor-only administration. EVP, handover, no-pause, ticket lifecycle and frontend regressions cover the unchanged permission boundaries. These installed-database checks roll back fixtures and suppress outgoing notifications.

Disabled accounts are omitted from IT Staff Workload panels and the matching Staff workload export sheet. Their accounts, tickets, assignments and history remain stored; disabling an account does not delete or reassign its tickets. Other account statuses retain their existing behavior.

Leaderboard styling matches the Task Module: muted chart/legend palette, gold/silver/bronze podiums and shared light/dark theme tokens for surfaces, text and table headers. This changes presentation only; ticket ranking, counts and filter logic remain unchanged.

### Switching between Task and Ticketing modules (20 November 2026)

IT users now switch using a single destination button beside the current module heading: Switch To IT Ticketing beside Task Module, and Switch To Task Module beside IT Ticketing Module. Ticketing Admin headings also provide the switch. The older Tasks / IT Tickets tab row is removed. The shared ITWorkspaceSwitcher uses existing Inertia routes (`tickets.dashboard` and `tasks.index`), a swap icon, 44px touch target, keyboard focus indication and a wrapping title row for mobile. Task switching is available on every Task screen where the current IT user sees the module heading, rather than only the dashboard. Position-based access and server authorization are unchanged; task previews keep their existing IT department context.

The dedicated Locations admin screen excludes soft-deleted locations after removal. Retired locations remain in historical ticket relationships and table filters, but not creation or admin removal lists. Removal redirects back to the dedicated Locations page; no account or clinic branch is deleted.

### EVP position rather than portal role (21 November 2026)

The Executive Vice President exception now checks the existing HR position, independently of portal role. Employee 377 (admin role, Executive Vice President position) can view the leaderboard. An EVP database role alone with no matching position grants neither this viewing exception nor the EVP all-branch exception. EVP position holders retain all-branch ticket selection; ticket administration, export, assignment and closure remain restricted to IT workflows. The local evp@tcc.local dummy was assigned the existing EVP position without changing its role/password; local account seeders use that position as well. No roles or positions were created.


24 November 2026: IT Supervisor/member dashboard priority cards are grouped into Active Priorities and Archived Priorities using active-choice keys from the server. Archived cards use gray styling, retain counts and historical filters, and the archived group is hidden when empty. Active cards retain priority colors. Automatic refresh updates group membership after archive/restore.


24 November 2026: The IT Supervisor dashboard Open Tickets group includes a Pending revision widget. Its count uses revision_requested tickets in the same live/test environment as other supervisor statistics, shows a two-decimal percentage of all tickets, refreshes with leaderSummary, and opens All Tickets with the Pending revision status filter. Member and employee dashboards are unchanged.


24 November 2026: Added manual recovery of dismissed reviews from the ticket list, beside View. `TicketAccess::canLeaveFeedback` supplies server-owned eligibility on ticket list/deep-link records, and the screen-level review action reuses `TicketRatingDialog`. Dismissal remains idempotent and suppresses only the automatic queue. `TicketController::update` locks the ticket and blocks a second feedback record regardless of dismissal or reopen history. Review submission closes the popup and refreshes row eligibility; the automatic queue is suppressed while manual review is open. No schema migration or removal of existing reviews is required. Tests: TicketFeedbackRecoveryTest.php, ticket-form-submission.test.mjs and ticket-rating-dialog.test.mjs.


24 November 2026: Moved Leave A Review out of ticket details and beside View in desktop rows/mobile tiles. Shared TicketRowActions renders both buttons, with server-owned eligibility unchanged. Manual dismissal advances local queue suppression before persisting the dismissal, preventing an immediate duplicate automatic prompt.


## 24 November 2026 - Priority plus Time Completion scoring

Ticket points now equal Priority points + Time Completion points, maximum 10, with no division by 100. Built-in Priority defaults are Critical 7, High 4, Medium 2 and Low 0. The new per-priority `time_completion_points` field defaults to 3. At that default: on time/early earns 3; any positive lateness up to and including 24 calendar hours earns 2; over 24 through 48 hours earns 1; over 48 earns 0. Nights/non-support hours count after the deadline. Low can earn up to 3 completion points. Supervisors may set Priority points 0-7 and on-time Completion points 0-3, including custom priorities. When an on-time cap is lowered, late bands subtract 1 or 2 from that cap, minimum zero; later than 48 hours always earns zero.

The scoring deadline is calculated with the ticket's saved resolution target and support calendar, reconstructing recorded active SLA segments. Revision holds, historical pauses and resolved/reopened gaps do not consume the remaining support allowance; if the deadline already passed before such a hold, it stays passed. The SLA clock and compliance result themselves are unchanged. Priority correction before permanent resolution adopts the corrected priority's allowance for scoring. Workaround acceptance alone awards no permanent-resolution points. After permanent resolution, priority, point components, deadline, late seconds and total are frozen in `sla_state.resolution_score` with model `priority_time_v2`; later priority, score or closure changes cannot rewrite them. Reopening clears the award and re-resolution replaces it, rather than accumulating another award. Ratings remain independent.

Migration `2026_11_24_000002_add_ticket_completion_scoring.php` adds the new field, changes built-in Priority defaults, bounds existing custom Priority points to 7, and upgrades existing resolved/closed awards once. Existing score priority/resolver/time are retained, and historic SLA targets/activity are used for the deadline. Every upgrade records `resolution_score_recalculated` with before/after JSON. Missing resolver/resolution evidence remains unscored. Missing/unusable deadline evidence receives zero time points rather than an assumed on-time result, with `time_evidence=missing_deadline`; known Priority points can still count. The migration does not change task records, ticket status, SLA targets or ratings.

The resolved-ticket leaderboard detail displays Time Completion points, deadline, Priority points and total. XLSX detail exports include both components, captured deadline, calendar hours late and total; the summary continues to rank exact total points while retaining separate resolved-ticket counts and count-based shares. Tests cover boundary seconds at 24/48 hours, overnight calendar lateness, supervisor priority corrections, frozen awards, revision holds, custom time caps, invalid settings, backfill idempotence, reopening and closure. No role/permission changes and no push.


24 November 2026: Fixed resolved-ticket leaderboard detail header spacing for the seven-column score breakdown. Columns have explicit desktop widths totaling 100%, long headings wrap inside their cells, and existing mobile labeled cards remain in place.

## Guided FAQs (26 November 2026)
- All signed-in ticketing users can open the floating **Need IT Help?** menu, choose a category, and choose a published question. Back returns to categories; answer pages provide related-question navigation and dashboard return.
- Answers are plain text, preserving line breaks without executing HTML. **Still not working?** opens `/tickets/create?faq=ID` with the published question/category, affected asset and configured issue description. Employee identity, department, allowed locations, priority and impact keep their existing validation. Employees review and finish the form before submitting.
- `/tickets/admin/faqs` is available to active IT positions. IT members submit content edits for supervisor approval; only the IT Supervisor may create, publish/unpublish, delete, or approve/reject requests. See [FAQ approvals](FAQ_APPROVALS.md) for the current workflow, concurrency guards, routes and audit trail. Unpublished/deleted answer URLs return 404; historical tickets remain unchanged.
- `ticket_faqs` stores category, question, answer, affected_asset, ticket_description, published, version, deleted_at and timestamps. Proposed edits are stored separately in `ticket_faq_edit_requests`. Categories use `config/ticketing.php`. New published records automatically appear in the category menu. No external chatbot or AI service is used.
- Install: `php artisan migrate`; optionally run `php artisan db:seed --class=TicketFaqSeeder` for 50 workbook-based questions with editable answer drafts. The seeder does not overwrite existing answers or restore deleted seeded FAQs. Review starter guidance before production use.
- Code: TicketFaq model, TicketFaqController, 2026_11_26_000001 migration, TicketFaqSeeder, TicketFaqChat, Tickets/FaqAnswer, Tickets/FaqAdmin, Tickets/FaqApprovals, TicketFaqEditRequest and the 2026-12-17 approval migration. Existing TicketController/Index handle safe prefills; TicketAdminDashboard links management; ticketing.css includes responsive/dark styles.
- Tests: `tests/Feature/TicketFaqTest.php` covers position authorization, category validation and unpublished/missing answer access.

### Workbook FAQ reference
`Antonelli FAQ Feature.xlsx` supplies 50 questions (10 per category), not answers. `database/seeders/data/ticket-faqs.json` preserves those questions and source cell references, with drafted answers and relevant ticket prefills. Account/Access maps to Account & Access; Others maps to Other. The FAQ seeder retires only unchanged original starter records, leaves them in the database, and never overwrites supervisor-edited answers or publication choices. Review drafted guidance before production deployment. Tests verify counts, category mapping and repeatable seeding that preserves edits.

### FAQ usability improvements
Manage FAQs now includes question/answer search, category and visibility filters, publication counts, selectable question cards, grouped editing fields, inline validation and an answer preview. Preview and answer pages share TicketFaqAnswerText, which renders plain text paragraphs and preserves line breaks without HTML. Answer pages use a readable content width, category label, related-question navigation, and a separate support panel with the prefilled ticket action. Mobile layouts stack the library/editor and bound the library scroll; dark mode uses existing ticket theme variables. Saved FAQ content, permissions and ticket prefill rules are unchanged.

### Ticket notification audio
The dedicated IT notification feed plays the shared notification sound profile for newly received unread ticket alerts after its initial silent baseline. Mapping: new/imported ticket → created; revision resubmitted → submitted; returned → revision; rejected → denied; SLA overdue/breached → overdue; 20% warnings, update-due, progress/delay and requester replies → follow-up; acknowledgement, restoration, resolution, closure and requester confirmation → approved; assignment, priority updates, reopen, ratings and other notices → ping. Prefix matching avoids treating words in ticket subjects or user comments as event types. Read-state changes and repeated polling do not replay the same ID; switching identities resets a silent baseline. Browser-interaction unlock, shared mute/volume/custom sounds and Best Interns Special Mode apply. Database delivery and recipient permissions remain unchanged. Sound settings remain browser-local, configured in Admin Task Workspace Setup → Sounds. Helper tests cover event mapping and duplicate/read suppression.

### Rating notification recipients
New requester rating/feedback notifications go only to active IT Supervisors (position-based leader access). Assigned IT members and recorded resolvers receive no rating notification and therefore no associated notification audio. Ratings remain recorded against the resolver. Requester replies/confirmations retain their existing assigned-member and supervisor recipients; existing historical notifications are unchanged. Regression coverage is in TicketFeedbackRecoveryTest.

## Live-preparation cleanup — 11 December 2026
User-approved code cleanup applies to Task and Ticketing. Task role impersonation UI, preview activity endpoint and shared preview header/notification identity are removed. The authenticated account supplies navigation and workflow identity. Legacy `preview_person` requests are rejected in every environment, even if an old TASK_PREVIEW_ENABLED setting remains. Simulated leaderboard controls/completions, browser sample generation and sample reset UI are removed. Genuine approvals, reviews, reports, handovers, filters, scoring, audio previews and FAQ answer previews remain.

Best Interns Special Mode and bundled audio remain enabled by default, with a fixed 1/1000 trigger probability. The 50/50 test control is removed, and previously saved `testMode=true` values cannot change live playback probability. Existing mute/volume/enable controls remain.

Developer email-preview/test and demo-reset Artisan commands and dummy-account/ticket seeders are removed. Default DatabaseSeeder no longer creates Test User or hard-coded demonstration accounts. Fixtures needed by automated tests live under tests/Fixtures with development-only autoloading. Automated regression tests remain.

No database, account, ticket, task, migration history or existing test records were deleted or changed by this cleanup. Before live use, the owner must choose an approved production dataset, verify account access and credentials, set production environment/secrets and TASK_SERVER_ENABLED=true, run reviewed migrations, build assets and configure the scheduler/queues/mail. The beta push is code publication, not a production deployment.

Validation note: 33 focused PHP tests (144 assertions) and 41 JavaScript checks passed during cleanup. The legacy TicketWorkflowTest integration suite is blocked before assertions by the unrelated SQLite purchase_request_items/products migration (`no such column: products.name`). Its former preview scenarios now assert that legacy routes are unavailable. Resolve that existing test schema issue before treating the full portal regression suite as green.

FAQ category ordering follows the shared ticket category configuration: Hardware, Software, Network, Account & Access, Other. The help menu, answer-page question data and admin library use TicketFaq::inCategoryOrder(); questions remain alphabetical within each category.

The selected FAQ library card in light mode uses a light gray surface (#f3f4f6) with dark text. A FAQ-scoped selector overrides the shared black pressed-button appearance; other buttons and dark mode retain their existing styles.

Opening an existing FAQ explicitly initializes Publish This FAQ from its saved boolean publication status. Published entries are checked; drafts and new entries are unchecked. The checkbox uses native checked rendering so shared text-input styles cannot hide its checkmark.

FAQ selection correction: the shared updated-design selected-button rule used !important, which defeated the earlier local gray style. FAQ library cards are now excluded from that black-button rule, and their light-mode selected/hover colors explicitly override shared button styling.

The Ticketing leaderboard includes only accounts with status Active and an eligible IT position. Inactive/disabled accounts are excluded from rows, podiums, chart shares, totals and exports. Active IT staff with zero resolutions remain listed. Ticket/history records are not modified; reactivated accounts can participate again.


## FAQ approval and deletion update (17 December 2026)

See [FAQ editing, approvals and deletion](FAQ_APPROVALS.md) for the full position-based workflow and reviewed file list. Active IT staff can submit proposed content without changing live answers. Supervisors approve/reject requests, retain publishing authority and can delete with confirmation. Version checks prevent stale writes; deletion preserves audit history.


### Optional FAQ troubleshooting checklist (17 December 2026)

FAQ editors can enable a checklist and enter up to 20 troubleshooting steps (1,000 characters per step). Enabled checklists gate the answer page’s FAQ-prefilled ticket button until all boxes are checked; unchecking relocks it. Checklist changes from IT members require supervisor approval. Existing FAQs remain unlocked until a checklist is enabled. Completion is temporary to that FAQ version/page visit. See [FAQ workflow](FAQ_APPROVALS.md#optional-troubleshooting-checklists--17-december-2026) for storage, validation and behavior.
