# ThatRank HR Software

Comprehensive HR and Attendance Management Platform for ThatRank Digital Marketing Solution.

## Technology Stack
- Backend: PHP 8.1+ (Vanilla OOP / MVC architecture)
- Database: MySQL 8.0+ / MariaDB 10.4+
- Frontend: Vanilla JavaScript (ES6+), HTML5, CSS3, SVG charts
- PWA: Web App Manifest, Service Worker caching
- Web Server: Apache with mod_rewrite enabled (compatible with XAMPP, cPanel, and Hostinger)

## Scheduled Background Jobs (Crons)

Configure these cron jobs in your server crontab or hosting control panel (such as Hostinger hPanel or cPanel):

| Cron Script | Recommended Schedule | Cron Expression | Purpose |
| :--- | :--- | :--- | :--- |
| `cron/dispatch_notifications.php` | Every minute | `* * * * *` | Dispatches queued notifications to n8n webhook and SMTP email with exponential backoff retry. |
| `cron/celebrations.php` | Daily at 08:00 AM | `0 8 * * *` | Automatically generates community celebration posts for birthdays and work anniversaries. |
| `cron/backup_db.php` | Daily at 03:00 AM | `0 3 * * *` | Creates compressed database dump in storage/backups/ and removes backups older than 14 days. |
| `cron/auto_clockout.php` | Daily at 11:00 PM | `0 23 * * *` | Automatically clocks out unclosed shifts at target hours or cutoff time. |
| `cron/purge_selfies.php` | Daily at 02:00 AM | `0 2 * * *` | Permanently deletes punch selfies older than 90 days per privacy policy. |
| `cron/digests.php` | Weekdays at 07:00 PM | `0 19 * * 1-5` | Aggregates and queues daily/weekly attendance digests for managers. |
| `cron/pm_reminders.php` | Every 15 minutes | `*/15 * * * *` | ThatRank Tasks: queues due-today, due-tomorrow and overdue alerts (09:00 to 20:00 only, once per task per day). |

### Crontab Examples (Hostinger / Linux Server)
```bash
* * * * * /usr/bin/php /home/username/public_html/cron/dispatch_notifications.php >> /dev/null 2>&1
0 8 * * * /usr/bin/php /home/username/public_html/cron/celebrations.php >> /dev/null 2>&1
0 3 * * * /usr/bin/php /home/username/public_html/cron/backup_db.php >> /dev/null 2>&1
0 23 * * * /usr/bin/php /home/username/public_html/cron/auto_clockout.php >> /dev/null 2>&1
0 2 * * * /usr/bin/php /home/username/public_html/cron/purge_selfies.php >> /dev/null 2>&1
0 19 * * 1-5 /usr/bin/php /home/username/public_html/cron/digests.php >> /dev/null 2>&1
*/15 * * * * /usr/bin/php /home/username/public_html/cron/pm_reminders.php >> /dev/null 2>&1
```

## Setup and Installation

1. Copy `.env.example` to `.env` and fill in database credentials and n8n webhook URL.
2. Import schema:
   ```bash
   mysql -u root -p thatrank_hr_software < database/schema.sql
   ```
3. Run migrations if updating an existing install:
   ```bash
   mysql -u root -p thatrank_hr_software < database/migration_002.sql
   mysql -u root -p thatrank_hr_software < database/migration_003.sql
   mysql -u root -p thatrank_hr_software < database/migration_005.sql
   ```
4. Configure Apache document root to point to the `public/` directory or place the project in the web root. Mod_rewrite must be enabled.

## Payroll and My Finances Modules

### Features
- **Admin Payroll (`data-screen="payroll"`)**:
  - **Run Payroll**: Pick month/year, generate draft payroll for active employees. Calculates real working days, paid days, and loss of pay (LOP) from actual attendance records and approved leave requests. Preview table allows per-employee LOP adjustments and one-off earnings/deductions.
  - **Finalize, Reopen & Paid**: Finalizing locks the payroll run and publishes payslips (enqueuing `payslip_published` in `notifications_queue`). Marking as paid sets `paid_on`. Reopening is allowed only before any payslip is marked as paid.
  - **Exports**: Bank transfer CSV (UTF-8 BOM), Payroll summary CSV (UTF-8 BOM), and a ZIP of all payslip PDFs generated on-demand.
  - **Salary Components**: Manage earning and deduction components with customizable calculation types (fixed, percent of basic, percent of gross), statutory flags (PF, ESI, PT, TDS), sort orders, and active toggles.
  - **Salary Structures**: Maintain employee CTC structures with effective date history. The latest effective structure on or before the payroll month is applied. Supports bulk assignment across multiple employees.
  - **Payroll Settings**: Every rate, ceiling, threshold, divisor, rounding mode, and label is stored in `company_settings` and editable via the UI.

- **My Finances (`data-screen="fin"`)**:
  - **Overview Cards**: Net pay for latest published month, Gross, Deductions, and Next payday with days remaining.
  - **Month Breakdown**: Dynamic earnings and deductions tables built from the payslip JSON, with month picker and on-demand Payslip PDF download.
  - **Payslips Archive**: Filtered by financial year according to the configured financial year start month setting.
  - **Tax Summary**: Tax deducted so far in the financial year and projected FY tax based on current monthly salary (labeled as an estimate).

- **Payslip PDF**:
  - Generated on-demand via Dompdf with company branding, legal address, employee metadata, itemized earnings and deductions, and net salary in words using Indian number grouping (Lakhs, Crores, and Paise).
  - Strict authorization: accessible by the payslip owner or admin only.

### Running Payroll Backend Tests
Run the isolated test runner (executes 10 suites in transactions without modifying real data):
```bash
php tests/payroll/run.php
```




## ThatRank Tasks (project management module)

A ClickUp-style task module inside ThatRank HR. Free to run: no paid services, libraries or APIs.

### Phase 1 features
- Spaces, folders (clients) and lists (services); members-only or company-wide spaces; private lists; archive and restore.
- Tasks with custom statuses per list, several assignees, watchers, priority, start and due dates, subtasks, checklists and file attachments (10 MB each).
- List view grouped by status with inline editing and bulk changes; Board view with drag and drop; Everything view across lists.
- My work (overdue, today, next 7 days) and Inbox with read and unread alerts.
- Comments with @mentions, comments assigned to a person, and a full activity log per task.
- Alerts in the Inbox at once, then email (Hostinger SMTP) and free browser push through the existing dispatcher cron. Each person chooses email and browser alerts per alert type.
- Screens refresh every 20 seconds, so changes by others appear without reloading.

### Install on Hostinger
1. Upload the code (or merge this branch) as usual.
2. Run the migration once in phpMyAdmin or MySQL: `database/migration_009_pm.sql` (safe to run twice).
3. Add the `cron/pm_reminders.php` cron above. `cron/dispatch_notifications.php` must already run every minute; it now also sends Tasks emails and browser alerts.
4. Make sure `storage/pm_files/` is writable by PHP (same as `storage/selfies/`). The browser-push key is created on first use in `storage/pm_vapid.json`; keep that file out of Git and in backups.
5. Optional: in Roles, the "Tasks" module can be switched off for managers or employees.

Browser alerts need HTTPS. On iPhone they work once the app is added to the Home Screen (iOS 16.4 or newer).

### Who can do what
| Capability | Employee | Space manager | Admin |
| :--- | :--- | :--- | :--- |
| See spaces | Member spaces and company-wide spaces | Same | All |
| Create tasks, subtasks, checklists, comments, files | Yes | Yes | Yes |
| Edit or archive a task | Created by them or assigned to them | Any task in their spaces | All |
| Create folders, lists, statuses; manage members | No | In their spaces | All |
| Create spaces | Managers and admins | Yes | Yes |
| Archive, restore or delete spaces | No | No | Yes |

### Tests
Run against a local copy (never production). It creates and removes its own users and data:
```bash
php -S 127.0.0.1:8080 -t public
php tests/pm/run.php http://127.0.0.1:8080
```
