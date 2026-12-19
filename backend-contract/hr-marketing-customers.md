# HRM, Payroll, Marketing, Growth, Customers & Work Inbox — Backend Contract

- **Scope:** HRM (dashboard, self-service attendance/breaks/leaves, departments, SOPs, shifts, holidays, HR settings), Payroll (monthly build, adjustments, payout), Marketing Automation & SMS Campaigns (+ SMS provider webhooks), Growth AI Tasks, Customer CRM (index, detail, blacklist, CSV upload), and Work Inbox (control room, my work, task rules).
- **Total routes:** 65 (27 HRM/Payroll + 17 Marketing/Growth + 11 Customers + 10 Work Inbox + 2 public SMS webhooks — note: 63 authenticated + 2 public).
- **Inertia pages (15):**
  - HRM (5): `Hrm/Dashboard`, `Hrm/Attendance`, `Hrm/Departments`, `Hrm/Settings`, `Hrm/Payroll`.
  - Marketing (4): `Marketing/Automation`, `Marketing/Sms`, `Marketing/Report`, `Marketing/Growth`.
  - Customers (3): `Customers/Index`, `Customers/Show`, `Customers/Upload`.
  - Work Inbox (3): `WorkInbox/Control`, `WorkInbox/MyWork`, `WorkInbox/Settings`.
- **JSON endpoints (9):** 7 `/marketing/growth/*` endpoints + 2 public SMS webhooks (`/api/webhooks/sms/amarsms`, `/api/webhooks/sms/nishchit`).
- **Controllers:** `HrmController`, `PayrollController`, `MarketingController`, `GrowthController`, `CustomersController`, `WorkInboxController`, `SmsWebhookController`.

---

## 1. Routes & Permissions

### HRM & Payroll (27 routes)
| Method | URI | Route Name | Registry (`context · key · tick · flags`) | Response |
|---|---|---|---|---|
| GET | `/hrm` | `hrm.dashboard` | `shop · hrm · view` | Inertia `Hrm/Dashboard` |
| GET | `/hrm/attendance` | `hrm.attendance` | `shop · hrm · view · selfService` | Inertia `Hrm/Attendance` |
| GET | `/hrm/attendance/export` | `hrm.attendance.export` | `shop · hrm · export` | CSV stream |
| POST | `/hrm/attendance/check-in` | `hrm.checkin` | `shop · hrm · edit · selfService` | Redirect |
| POST | `/hrm/attendance/check-out` | `hrm.checkout` | `shop · hrm · edit · selfService` | Redirect |
| POST | `/hrm/attendance/break` | `hrm.break` | `shop · hrm · edit · selfService` | Redirect |
| POST | `/hrm/leaves` | `hrm.leaves.apply` | `shop · hrm · edit · selfService` | Redirect |
| POST | `/hrm/leaves/{leave}/decide` | `hrm.leaves.decide` | `shop · hrm · edit` | Redirect |
| GET | `/hrm/departments` | `hrm.departments` | `shop · hrm · view` | Inertia `Hrm/Departments` |
| POST/PATCH/DELETE | `/hrm/departments[/{department}]` | `hrm.departments.{store\|update\|destroy}` | `shop · hrm · edit/delete` | Redirect |
| POST/PATCH/DELETE | `/hrm/sops[/{sop}]` | `hrm.sops.{store\|update\|destroy}` | `shop · hrm · edit/delete` | Redirect |
| POST/PATCH/DELETE | `/hrm/shifts[/{shift}]` | `hrm.shifts.{store\|update\|destroy}` | `shop · hrm · edit/delete` | Redirect |
| POST | `/hrm/shifts/{shift}/assign` | `hrm.shifts.assign` | `shop · hrm · edit` | Redirect |
| GET/POST | `/hrm/settings` | `hrm.settings` / `hrm.settings.update` | `shop · hrm · view/edit` | Inertia `Hrm/Settings` / Redirect |
| POST/DELETE | `/hrm/holidays[/{holiday}]` | `hrm.holidays.{store\|destroy}` | `shop · hrm · edit/delete` | Redirect |
| GET | `/hrm/payroll` | `hrm.payroll` | `shop · hrm · view` | Inertia `Hrm/Payroll` |
| POST | `/hrm/payroll/build` | `hrm.payroll.build` | `shop · hrm · edit` | Redirect |
| PATCH | `/hrm/payroll/items/{item}` | `hrm.payroll.items.update` | `shop · hrm · edit` | Redirect |
| POST | `/hrm/payroll/{run}/pay` | `hrm.payroll.pay` | `shop · hrm · edit` | Redirect |

### Marketing, Growth & SMS Webhooks (19 routes)
| Method | URI | Route Name | Registry | Response |
|---|---|---|---|---|
| GET | `/marketing` | `marketing.automation` | `shop · marketing · view` | Inertia `Marketing/Automation` |
| POST | `/marketing/flows/{key}` | `marketing.flows.save` | `shop · marketing · edit` | Redirect |
| POST/PATCH/DELETE | `/marketing/templates[/{template}]` | `marketing.templates.{store\|update\|delete}` | `shop · marketing · edit/delete` | Redirect |
| GET | `/marketing/sms` | `marketing.sms` | `shop · marketing · view` | Inertia `Marketing/Sms` |
| POST | `/marketing/sms/send` | `marketing.sms.send` | `shop · marketing · edit` | Redirect |
| GET | `/marketing/report` | `marketing.report` | `shop · marketing · view` | Inertia `Marketing/Report` |
| POST | `/marketing/report/window` | `marketing.report.window` | `shop · marketing · edit` | Redirect |
| GET | `/marketing/growth` | `marketing.growth` | `shop · marketing · view` | Inertia `Marketing/Growth` |
| GET | `/marketing/growth/summary` | `marketing.growth.summary` | `shop · marketing · view` | JSON |
| GET | `/marketing/growth/tasks` | `marketing.growth.tasks` | `shop · marketing · view` | JSON |
| POST | `/marketing/growth/tasks/{task}/status` | `marketing.growth.tasks.status` | `shop · marketing · edit` | JSON |
| GET | `/marketing/growth/tasks/{task}/customers` | `marketing.growth.tasks.customers` | `shop · marketing · view` | JSON |
| POST | `/marketing/growth/tasks/{task}/drafts` | `marketing.growth.tasks.drafts` | `shop · marketing · edit` | JSON |
| POST | `/marketing/growth/tasks/{task}/calls` | `marketing.growth.tasks.calls` | `shop · marketing · edit` | JSON |
| GET | `/marketing/growth/conversations/{conversation}/why` | `marketing.growth.why` | `shop · marketing · view` | JSON |
| POST | `/api/webhooks/sms/amarsms` | `api.webhooks.sms.amarsms` | `public` (`throttle:60,1`, CSRF exempt) | JSON |
| POST | `/api/webhooks/sms/nishchit` | `api.webhooks.sms.nishchit` | `public` (CSRF exempt) | JSON |

### Customers (9 routes)
| Method | URI | Route Name | Registry | Response |
|---|---|---|---|---|
| GET | `/customers` | `customers.index` | `shop · customers · view` | Inertia `Customers/Index` |
| POST | `/customers` | `customers.store` | `shop · customers · edit` | Redirect |
| GET | `/customers/upload` | `customers.upload` | `shop · customers · view` | Inertia `Customers/Upload` |
| POST | `/customers/upload` | `customers.upload.store` | `shop · customers · edit` | Redirect |
| GET | `/customers/sample-csv` | `customers.sample` | `shop · customers · export` | CSV download |
| GET | `/customers/{customer}` | `customers.show` | `shop · customers · view` | Inertia `Customers/Show` |
| PATCH | `/customers/{customer}` | `customers.update` | `shop · customers · edit` | Redirect |
| DELETE | `/customers/{customer}` | `customers.destroy` | `shop · customers · delete` | Redirect |
| POST | `/customers/{customer}/blacklist` | `customers.blacklist` | `shop · customers · edit` | Redirect |

> **Corrections vs old `frontend-contract.md`:** Clicking a customer row in `Customers/Index` visits `GET /customers/{customer}` (`customers.show`, NOT `customers.upload`). Clicking an order row in `Customers/Show` visits `GET /orders/{order}` (`orders.show`, NOT `orders.pos`).

### Work Inbox (10 routes)
| Method | URI | Route Name | Registry | Response |
|---|---|---|---|---|
| GET | `/work-inbox` | `workinbox.home` | `shop · workinbox · view` | Redirect (to `/work-inbox/control` or `/work-inbox/my`) |
| GET | `/work-inbox/control` | `workinbox.control` | `shop · workinbox · view` | Inertia `WorkInbox/Control` |
| GET | `/work-inbox/my` | `workinbox.my` | `shop · workinbox · view` | Inertia `WorkInbox/MyWork` |
| GET | `/work-inbox/settings` | `workinbox.settings` | `shop · workinbox · view` | Inertia `WorkInbox/Settings` |
| POST | `/work-inbox/settings` | `workinbox.settings.save` | `shop · workinbox · edit` | Redirect |
| POST | `/work-inbox/tasks` | `workinbox.tasks.store` | `shop · workinbox · edit` | Redirect |
| POST | `/work-inbox/tasks/bulk-done` | `workinbox.tasks.bulkDone` | `shop · workinbox · edit` | Redirect |
| POST | `/work-inbox/tasks/{task}/start` | `workinbox.tasks.start` | `shop · workinbox · edit` | Redirect |
| POST | `/work-inbox/tasks/{task}/done` | `workinbox.tasks.done` | `shop · workinbox · edit` | Redirect |
| POST | `/work-inbox/tasks/{task}/reassign` | `workinbox.tasks.reassign` | `shop · workinbox · edit` | Redirect |

---

## 2. Query Params, Validation Rules, Flash Keys & Side Effects

### HRM & Payroll
- **Query params:** `Hrm/Attendance` (`tab: 'today'`, `month: current Y-m`); `Hrm/Payroll` (`month: current Y-m`).
- **Attendance (`hrm.checkin` / `checkout` / `break`)**: Self-service; records timestamp in `Asia/Dhaka`, calculates late minutes vs shift + `late_grace`. Flash: `success` | `error`.
- **Leaves (`hrm.leaves.apply` / `decide`)**: Apply: `from_date: required|date`, `to_date: required|date|after_or_equal:from_date`, `reason: nullable|max:500`. Decide: `decision: required|in:approved,rejected`. Flash: `success` | `error`.
- **Departments (`hrm.departments.store/update`)**: `name: required|max:120`, `head_user_id: nullable|exists:users (scoped)`, `member_ids.*: integer|exists:users (scoped)`. Flash: `success`.
- **SOPs (`hrm.sops.store/update`)**: `title: required|max:200`, `department_id: nullable|exists:departments (scoped)`, `steps_text: required|string`. Flash: `success`.
- **Shifts (`hrm.shifts.store/update/assign`)**: `name: required|max:120`, `start_time|end_time: required|date_format:H:i`; assign: `member_ids.*: integer|exists:users (scoped)`. Flash: `success`.
- **HR Settings (`hrm.settings.update`)**: `late_grace: int 0..120`, `max_break: int 0..480`, `weekly_off: in:Saturday..Friday`, `require_checkin|auto_checkout|payroll_enabled: boolean`. Flash: `success`.
- **Holidays (`hrm.holidays.store`)**: `date: required|date`, `name: required|max:120`. Flash: `success`.
- **Payroll (`hrm.payroll.build` / `items.update` / `pay`)**: Build: `month: required|date_format:Y-m`. Item update: `advance_cut: nullable|numeric|min:0`, `other_adjust: nullable|numeric`. Pay: `account_id: required|integer` (posts salary expense to `FinanceService` and marks run `paid`). Flash: `success` | `error`.

### Marketing & Growth
- **Query params:** `Marketing/Growth` & `summary` (`period: '30d'`); `Marketing/Report` (`preset: 'month'`, `from: ?date`, `to: ?date`).
- **`marketing.flows.save`**: `enabled: required|boolean`, `timing: nullable|array`, `timing.*: nullable|integer|min:0|max:10000`. Flash: `success`.
- **`marketing.templates.store/update`**: `name: required|max:120`, `body: required|max:1000`. Flash: `success`.
- **`marketing.sms.send`**: `audience_key: required|string`, `message: required|string|max:1000`, `coupon: nullable|string|max:40`. Flash: `success` | `error`. Dispatches bulk SMS campaign & logs delivery.
- **`marketing.report.window`**: `days: required|integer|min:1|max:90`. Flash: `success`.
- **Growth JSON endpoints**: `taskStatus` (`status: required|in:open,done,snoozed`), `taskDrafts` (`conversation_id: nullable|integer`), `taskCalls` (`conversation_id: required|integer`, `outcome: nullable|max:120`).

### Customers
- **Query params:** `Customers/Index`: `q: string=''`.
- **`customers.store`**: `name: required|max:120`, `phone: required|max:30`, `address: nullable|max:400`, `district: nullable|max:80`. Flash: `success` | `error`.
- **`customers.update`**: `name: required|max:120`, `address: nullable|max:400`, `district|area: nullable|max:80`, `email: nullable|max:120`. Flash: `success`.
- **`customers.upload.store`**: `file: required|file|max:5120`. Flash: `success`.
- **`customers.blacklist`**: Toggles `is_blacklisted` flag. Flash: `success`.

### Work Inbox
- **Query params (`WorkInbox/Control`):** `status: 'open'`, `source: ''`, `assignee: ''`, `due: ''`, `q: ''`, `rule: ''`.
- **`workinbox.settings.save`**: `rules: array`, `toggles: array`. Flash: `success`.
- **`workinbox.tasks.store`**: `title: required|max:255`, `assign: nullable|in:self,pool,user`, `assign_user: nullable|integer`, `priority: nullable|in:normal,urgent,critical`, `due_at: nullable|date`. Flash: `success`.
- **`workinbox.tasks.done`**: `note: nullable|max:1000`; **`bulkDone`**: `ids: required|array`, `ids.*: integer`; **`reassign`**: `user_id: nullable|integer`. Flash: `success`.

---

## 3. Database Tables & Enums

- **HRM/Payroll:** `attendances`, `attendance_breaks`, `leave_requests` (`status`: `pending`, `approved`, `rejected`), `departments`, `sops`, `shifts`, `holidays`, `payroll_runs` (`status`: `draft`, `paid`), `payroll_items`.
- **Marketing/Growth:** `marketing_flows`, `sms_templates`, `sms_campaigns`, `sms_logs` (`status`: `queued`, `sent`, `delivered`, `failed`), `growth_tasks` (`status`: `open`, `done`, `snoozed`).
- **Customers:** `customers` (`phone`, `is_blacklisted`, `order_count`, `total_spent`).
- **Work Inbox:** `work_tasks` (`status`: `open`, `in_progress`, `done`; `priority`: `normal`, `urgent`, `critical`; `assign`: `self`, `pool`, `user`).
