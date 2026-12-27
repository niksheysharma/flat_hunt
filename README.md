# FlatMate Finder (`flat_hunt`)

A PHP (PDO) + MySQL + vanilla JS web application for finding flatmates, managing room requests and leases, splitting shared household expenses, rotating chores, and messaging with mutual phone-sharing consent.

## Purpose

FlatMate Finder helps hosts list available rooms and evaluate prospective flatmates, while helping seekers find compatible rooms and manage shared living (bills, chores, and reviews) after moving in.

## Features

- **Room Listings & Search (`index.php`):** Browse open rooms backed by the `v_active_room_listings` view.
- **Room Details & Compatibility (`room.php`, `compat.php`):** View room details, amenities, estimated monthly cost split, and a 0–100 lifestyle compatibility score.
- **Roommate Requests & Leases (`room.php`, `my_requests.php`, `host_dashboard.php`):** Seekers submit move-in requests; hosts accept or reject requests and manage active leases.
- **Mutual-Consent In-App Chat (`room.php`):** Request-scoped messaging between seeker and host, with masked phone numbers until both parties toggle phone-sharing consent.
- **Splitwise-Style Shared Expenses (`expenses.php`):** Record `EQUAL` or `EXACT` expense splits, view net balances (`v_flatmate_net_balances`), see minimum-transaction debt simplification, record settlements (`sp_settle_between_flatmates`), and inspect monthly spend analytics.
- **Chore Rotation (`chores.php`):** Track recurring household chores (`Daily`, `Every 3 Days`, `Weekly`) and completion logs (`chore_logs`).
- **Post-Lease Reviews (`room.php`):** Tenants with an `Active` or `Ended` lease can submit one review per property (`uq_review_user_prop`).

## Database Concepts Used (`schema.sql`)

- **Normalized Relational Schema (16 tables, InnoDB, `utf8mb4`):** `Users`, `User_Preferences`, `Properties`, `Amenities`, `Property_Amenities`, `Rooms`, `Roommate_Requests`, `Leases`, `Listing_Audit_Log`, `Reviews`, `shared_expenses`, `expense_splits`, `settlements`, `chores`, `chore_logs`, `messages`.
- **Integrity Constraints:** Foreign keys with `ON DELETE CASCADE` / `SET NULL`, `CHECK` constraints (`chk_budget`, `chk_cleanliness`, `chk_rent`, `chk_slots`, `chk_rating`, `chk_exp_amount`, `chk_split_owed`, `chk_settle_amount`), and `UNIQUE` keys (`uq_expense_user`, `uq_review_user_prop`).
- **Views:** `v_active_room_listings`, `v_flatmate_net_balances`.
- **Triggers:** `trg_leases_after_insert` (decrements `available_slots` with `FOR UPDATE` row locking and `SIGNAL` guard), `trg_rooms_after_update` (logs rent/status changes), `trg_settlements_after_insert` (marks splits settled once net owed is cleared and logs settlements), `trg_chores_after_update` (logs chore completions).
- **Stored Procedures & Cursors:** `sp_process_room_cycles()` (cursor loop expiring stale pending requests) and `sp_settle_between_flatmates(...)` (ACID transaction with `EXIT HANDLER` rollback + `RESIGNAL`).
- **CTEs & Window Functions (`expenses.php`):** `WITH` CTEs, `SUM() OVER (PARTITION BY ...)`, `LAG() OVER (ORDER BY ...)`, and `RANK() OVER (ORDER BY ...)`.

## Laragon Setup

1. Place this folder inside Laragon's web root (for example, `C:\laragon\www\flat_hunt`).
2. Start **Apache** and **MySQL** (MySQL 8.0+) in Laragon.
3. Create the database `flatmate_finder` and import `schema.sql` (via HeidiSQL, phpMyAdmin, or `mysql`):
   ```sql
   CREATE DATABASE IF NOT EXISTS flatmate_finder CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
   ```bash
   mysql -u root flatmate_finder < schema.sql
   ```
4. Check `db.php` if your MySQL credentials differ from Laragon's defaults (`127.0.0.1:3306`, user `root`, empty password).
5. Open `http://localhost/flat_hunt/` in your browser.

## Demo Mode

- Demo quick-login is **disabled by default** (`const DEMO_MODE = false;` in `db.php`).
- To enable the quick-switch panel on `login.php` for local testing with the seeded `@demo.com` accounts (password: `password123`), set `const DEMO_MODE = true;` in `db.php`.
- Keep `DEMO_MODE = false` outside local demos.

## Team

- `[Add team member names and who built what]`
