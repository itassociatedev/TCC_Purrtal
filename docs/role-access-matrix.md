# TCC Purrtal: who can see what, by role

Generated 2026-12-16 from the live `admin_acl` table (role + module + level). **Full** = create, edit, delete. **Edit** = create, approve, reject. **View** = read-only. **-** = no access.

**Global access:** the `admin` role and `Executive Vice President` bypass the table and see everything (`admin` has no stored rows because it needs none; EVP's stored rows are narrower, but the portal grants it everything).

## Admin & HR

| Role (people) | Admin Overview | Employees | Announcements | Company Content | Org Chart | Resource Links | System Logs | Access Control | HR Overview | Documents | Form 2316 | Manpower Requests | HR Approval Board | Feedback Form |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| admin (8) | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* |
| employee (125) | - | - | - | - | - | - | - | - | - | Edit | - | - | - | Edit |
| duty meal custodian (7) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| HR (1) | - | - | Full | Full | Full | - | - | - | Full | Full | Full | Full | Full | Full |
| Chief Vet (3) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Operations Manager (3) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Vet Tech TL (2) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Director of Corporate Services and Operations (0) | Full | Full | Full | Full | Full | Full | Full | Full | Full | Full | Full | Full | Full | Full |
| HRBP (2) | - | - | Full | Full | Full | - | - | - | Full | Full | Full | Full | Full | Full |
| Marketing Manager (1) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Cashier TL (2) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Housekeeping TL (0) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Inventory TL (2) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Clinic Assistant TL (0) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Procurement TL (1) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Auditor TL (2) | - | - | - | - | - | - | - | - | - | Edit | - | Edit | View | Edit |
| Inventory Assist (7) | - | - | - | - | - | - | - | - | - | Edit | - | - | - | Edit |
| Procurement Assist (1) | - | - | - | - | - | - | - | - | - | Edit | - | - | - | Edit |
| General Accounting (0) | - | - | - | - | - | - | - | - | - | Edit | Full | Edit | View | Edit |
| HR Assistant (0) | - | - | Full | Full | Full | - | - | - | Full | Full | Full | Full | Full | Full |
| Audit Assistant (0) | - | - | - | - | - | - | - | - | - | Edit | - | - | - | Edit |
| Executive Vice President (0) | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* |

## Purchasing

| Role (people) | Products | Purchase Requests | PR/PO Approval Board | Purchase Orders |
|---|---|---|---|---|
| admin (8) | Full* | Full* | Full* | Full* |
| employee (125) | - | - | View | - |
| duty meal custodian (7) | - | - | View | - |
| HR (1) | - | - | View | - |
| Chief Vet (3) | - | - | View | - |
| Operations Manager (3) | - | - | Full | - |
| Vet Tech TL (2) | - | - | View | - |
| Director of Corporate Services and Operations (0) | Full | Full | Full | Full |
| HRBP (2) | - | - | View | - |
| Marketing Manager (1) | - | - | View | - |
| Cashier TL (2) | - | - | View | - |
| Housekeeping TL (0) | - | - | View | - |
| Inventory TL (2) | View | Full | Full | View |
| Clinic Assistant TL (0) | - | - | View | - |
| Procurement TL (1) | Full | - | View | Full |
| Auditor TL (2) | View | - | View | View |
| Inventory Assist (7) | View | Edit | View | View |
| Procurement Assist (1) | Full | - | View | Full |
| General Accounting (0) | - | - | View | - |
| HR Assistant (0) | - | - | View | - |
| Audit Assistant (0) | - | - | View | View |
| Executive Vice President (0) | Full* | Full* | Full* | Full* |

## Duty Meal & Attendance

| Role (people) | Duty Meal | Setup Roster | Duty Meal Archive | My Duty Meal | Attendance Overview | Attendance Setup | Attendance Calendar | Attendance Settings |
|---|---|---|---|---|---|---|---|---|
| admin (8) | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* |
| employee (125) | - | - | - | Edit | - | - | View | - |
| duty meal custodian (7) | Edit | Edit | Edit | Edit | - | - | - | - |
| HR (1) | Edit | - | - | Edit | - | - | - | - |
| Chief Vet (3) | - | - | - | Edit | - | - | - | - |
| Operations Manager (3) | - | - | - | Edit | Full | Full | Full | - |
| Vet Tech TL (2) | - | - | - | Edit | - | - | - | - |
| Director of Corporate Services and Operations (0) | Full | Full | Full | Full | Full | Full | Full | Full |
| HRBP (2) | Edit | - | - | Edit | - | - | - | - |
| Marketing Manager (1) | - | - | - | Edit | - | - | - | - |
| Cashier TL (2) | - | - | - | Edit | - | - | - | - |
| Housekeeping TL (0) | Full | Full | Full | Edit | - | - | - | - |
| Inventory TL (2) | - | - | - | Edit | - | - | - | - |
| Clinic Assistant TL (0) | - | - | - | Edit | - | - | - | - |
| Procurement TL (1) | - | - | - | Edit | - | - | - | - |
| Auditor TL (2) | - | - | View | Edit | - | - | - | - |
| Inventory Assist (7) | - | - | - | Edit | - | - | - | - |
| Procurement Assist (1) | - | - | View | Edit | - | - | View | - |
| General Accounting (0) | - | - | - | Edit | - | - | View | - |
| HR Assistant (0) | Edit | - | - | Edit | - | - | - | - |
| Audit Assistant (0) | - | - | - | Edit | - | - | - | - |
| Executive Vice President (0) | Full* | Full* | Full* | Full* | Full* | Full* | Full* | Full* |

`Full*` = global access (not from stored rows).


## Asset Management (decided by position, not by the tables above)

Tier comes from the user's **position**. Everyone else (regular staff) only sees **My Assets** in their Profile.

| Tier (positions) | Asset list & export | Add / edit / archive | Assign & import | Approve requests | Sees which assets |
|---|---|---|---|---|---|
| Executives (President, Chairman, EVP, Executive Assistant, Director of Corporate Services and Operations) | Yes | Direct | Direct | EVP only | All branches |
| IT Supervisor (IT Team Leader / IT Supervisor) | Yes | Direct | Direct | Yes (+ hands tasks to IT staff) | All branches |
| IT Associate, IT Intern, IT Admin | Yes | Request, supervisor approves | Request, supervisor approves | Only tasks handed to them | All branches |
| Inventory (TL, Supervisor, Assistant) | Yes | Request, supervisor approves | No | No | Own branch |
| Procurement (TL, Supervisor, Assistant) | Yes | Request, supervisor approves | No | No | Own branch |
| Finance, Accounting, Audit | View and export only | No | No | No | All branches |
| Operations Managers | View and export only | No | No | No | Own branch |
| Clinic team leaders (Chief Vet, Vet Tech TL, Clinic Assistant TL, Cashier TL, Housekeeping TL, Senior Vet Asst. TL) | View and export only | No | No | No | Own branch and own team |
| Department heads (Marketing, HR) | View and export only | No | No | No | Their department, every branch |
| Everyone else | My Assets only | No | No | No | Only assets assigned to them |

Also: Asset History is visible to Executives, IT, Inventory and Procurement. Archived assets and Asset Settings are IT/Executive only. Restoring an archived asset is direct for the IT Supervisor and EVP, and a request for IT staff and Inventory.
