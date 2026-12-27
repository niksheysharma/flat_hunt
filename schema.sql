-- FlatMate Finder — Complete MySQL 8.4 Schema, Triggers, Cursor Procedure & Seed Data
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP VIEW IF EXISTS v_flatmate_net_balances;
DROP VIEW IF EXISTS v_active_room_listings;
DROP PROCEDURE IF EXISTS sp_settle_between_flatmates;
DROP PROCEDURE IF EXISTS sp_process_room_cycles;
DROP TRIGGER IF EXISTS trg_chores_after_update;
DROP TRIGGER IF EXISTS trg_settlements_after_insert;
DROP TRIGGER IF EXISTS trg_leases_after_insert;
DROP TRIGGER IF EXISTS trg_rooms_after_update;

DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS chore_logs;
DROP TABLE IF EXISTS chores;
DROP TABLE IF EXISTS settlements;
DROP TABLE IF EXISTS expense_splits;
DROP TABLE IF EXISTS shared_expenses;
DROP TABLE IF EXISTS Reviews;
DROP TABLE IF EXISTS Listing_Audit_Log;
DROP TABLE IF EXISTS Leases;
DROP TABLE IF EXISTS Roommate_Requests;
DROP TABLE IF EXISTS Rooms;
DROP TABLE IF EXISTS Property_Amenities;
DROP TABLE IF EXISTS Amenities;
DROP TABLE IF EXISTS Properties;
DROP TABLE IF EXISTS User_Preferences;
DROP TABLE IF EXISTS Users;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. Users
CREATE TABLE Users (
    user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    phone VARCHAR(20) NULL,
    gender ENUM('Male', 'Female', 'Other') NOT NULL,
    role ENUM('seeker', 'host', 'both') NOT NULL DEFAULT 'seeker',
    verification_status ENUM('Verified', 'Unverified') NOT NULL DEFAULT 'Unverified',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. User_Preferences
CREATE TABLE User_Preferences (
    pref_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL UNIQUE,
    preferred_city VARCHAR(60) NULL,
    budget_min DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    budget_max DECIMAL(10, 2) NOT NULL,
    move_in_date DATE NULL,
    gender_pref ENUM('Any', 'Male', 'Female') NOT NULL DEFAULT 'Any',
    smoker TINYINT(1) NOT NULL DEFAULT 0,
    has_pets TINYINT(1) NOT NULL DEFAULT 0,
    food_pref ENUM('Any', 'Veg', 'Non-Veg') NOT NULL DEFAULT 'Any',
    sleep_schedule ENUM('Flexible', 'Early', 'Late') NOT NULL DEFAULT 'Flexible',
    cleanliness TINYINT UNSIGNED NOT NULL DEFAULT 3,
    CONSTRAINT fk_pref_user FOREIGN KEY (user_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_budget CHECK (budget_max >= budget_min),
    CONSTRAINT chk_cleanliness CHECK (cleanliness BETWEEN 1 AND 5)
) ENGINE=InnoDB;

-- 3. Properties
CREATE TABLE Properties (
    property_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_id INT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    address_line VARCHAR(200) NOT NULL,
    locality VARCHAR(80) NOT NULL,
    city VARCHAR(60) NOT NULL,
    property_type ENUM('Apartment', 'House', 'PG') NOT NULL DEFAULT 'Apartment',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_prop_host FOREIGN KEY (host_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 4. Amenities
CREATE TABLE Amenities (
    amenity_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL UNIQUE
) ENGINE=InnoDB;

-- 5. Property_Amenities (M:N)
CREATE TABLE Property_Amenities (
    property_id INT UNSIGNED NOT NULL,
    amenity_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (property_id, amenity_id),
    CONSTRAINT fk_pa_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT fk_pa_amen FOREIGN KEY (amenity_id) REFERENCES Amenities(amenity_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 6. Rooms
CREATE TABLE Rooms (
    room_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    room_label VARCHAR(60) NOT NULL,
    room_type ENUM('Private', 'Shared') NOT NULL DEFAULT 'Private',
    monthly_rent DECIMAL(10, 2) NOT NULL,
    deposit DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    total_slots INT UNSIGNED NOT NULL DEFAULT 1,
    available_slots INT UNSIGNED NOT NULL DEFAULT 1,
    available_from DATE NOT NULL,
    gender_pref ENUM('Any', 'Male', 'Female') NOT NULL DEFAULT 'Any',
    smoking_allowed TINYINT(1) NOT NULL DEFAULT 0,
    pets_allowed TINYINT(1) NOT NULL DEFAULT 0,
    food_pref ENUM('Any', 'Veg', 'Non-Veg') NOT NULL DEFAULT 'Any',
    description TEXT NULL,
    status ENUM('Open', 'Full', 'Inactive') NOT NULL DEFAULT 'Open',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_room_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT chk_rent CHECK (monthly_rent > 0),
    CONSTRAINT chk_slots CHECK (available_slots >= 0 AND available_slots <= total_slots AND total_slots >= 1)
) ENGINE=InnoDB;

-- 7. Roommate_Requests
CREATE TABLE Roommate_Requests (
    request_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    seeker_id INT UNSIGNED NOT NULL,
    move_in_date DATE NULL,
    message VARCHAR(500) NULL,
    status ENUM('Pending', 'Accepted', 'Rejected', 'Withdrawn') NOT NULL DEFAULT 'Pending',
    reject_reason VARCHAR(120) NULL,
    seeker_phone_shared TINYINT(1) NOT NULL DEFAULT 0,
    host_phone_shared TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at TIMESTAMP NULL,
    CONSTRAINT fk_req_room FOREIGN KEY (room_id) REFERENCES Rooms(room_id) ON DELETE CASCADE,
    CONSTRAINT fk_req_seeker FOREIGN KEY (seeker_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 8. Leases
CREATE TABLE Leases (
    lease_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    tenant_id INT UNSIGNED NOT NULL,
    request_id INT UNSIGNED NULL,
    start_date DATE NOT NULL,
    end_date DATE NULL,
    monthly_rent DECIMAL(10, 2) NOT NULL,
    lease_status ENUM('Active', 'Ended', 'Cancelled') NOT NULL DEFAULT 'Active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_lease_room FOREIGN KEY (room_id) REFERENCES Rooms(room_id) ON DELETE CASCADE,
    CONSTRAINT fk_lease_tenant FOREIGN KEY (tenant_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_lease_req FOREIGN KEY (request_id) REFERENCES Roommate_Requests(request_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 9. Listing_Audit_Log
CREATE TABLE Listing_Audit_Log (
    log_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id INT UNSIGNED NOT NULL,
    field_changed VARCHAR(40) NOT NULL,
    old_value VARCHAR(60) NOT NULL,
    new_value VARCHAR(60) NOT NULL,
    changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_room FOREIGN KEY (room_id) REFERENCES Rooms(room_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 10. Reviews
CREATE TABLE Reviews (
    review_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reviewer_id INT UNSIGNED NOT NULL,
    target_user_id INT UNSIGNED NOT NULL,
    property_id INT UNSIGNED NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    comment TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_review_user_prop (reviewer_id, property_id),
    CONSTRAINT fk_rev_reviewer FOREIGN KEY (reviewer_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_rev_target FOREIGN KEY (target_user_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_rev_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT chk_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB;

-- 11. Shared Expenses (Splitwise Module)
CREATE TABLE shared_expenses (
    expense_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    paid_by_user_id INT UNSIGNED NOT NULL,
    title VARCHAR(120) NOT NULL,
    category ENUM('Rent', 'Electricity', 'Wi-Fi', 'Groceries', 'Maid/Cook', 'Maintenance', 'Other') NOT NULL DEFAULT 'Other',
    total_amount DECIMAL(10, 2) NOT NULL,
    split_type ENUM('EQUAL', 'EXACT', 'PERCENTAGE') NOT NULL DEFAULT 'EQUAL',
    expense_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_exp_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT fk_exp_payer FOREIGN KEY (paid_by_user_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_exp_amount CHECK (total_amount > 0)
) ENGINE=InnoDB;

-- 12. Expense Splits
CREATE TABLE expense_splits (
    split_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    expense_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    owed_amount DECIMAL(10, 2) NOT NULL,
    is_settled TINYINT(1) NOT NULL DEFAULT 0,
    settled_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_expense_user (expense_id, user_id),
    CONSTRAINT fk_split_exp FOREIGN KEY (expense_id) REFERENCES shared_expenses(expense_id) ON DELETE CASCADE,
    CONSTRAINT fk_split_user FOREIGN KEY (user_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_split_owed CHECK (owed_amount >= 0)
) ENGINE=InnoDB;

-- 13. Settlements (Payment Ledger)
CREATE TABLE settlements (
    settlement_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    payer_id INT UNSIGNED NOT NULL,
    payee_id INT UNSIGNED NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    payment_method ENUM('UPI', 'Cash', 'Bank Transfer') NOT NULL DEFAULT 'UPI',
    settled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_settle_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT fk_settle_payer FOREIGN KEY (payer_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_settle_payee FOREIGN KEY (payee_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT chk_settle_amount CHECK (amount > 0)
) ENGINE=InnoDB;

-- 14. Chores (Shared Chore & Grocery Rotation)
CREATE TABLE chores (
    chore_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id INT UNSIGNED NOT NULL,
    title VARCHAR(100) NOT NULL,
    frequency ENUM('Daily', 'Every 3 Days', 'Weekly') NOT NULL DEFAULT 'Weekly',
    assigned_user_id INT UNSIGNED NOT NULL,
    due_date DATE NOT NULL,
    status ENUM('Pending', 'Completed') NOT NULL DEFAULT 'Pending',
    last_completed_at TIMESTAMP NULL DEFAULT NULL,
    CONSTRAINT fk_chore_prop FOREIGN KEY (property_id) REFERENCES Properties(property_id) ON DELETE CASCADE,
    CONSTRAINT fk_chore_user FOREIGN KEY (assigned_user_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 15. Chore Logs (Completion Accountability)
CREATE TABLE chore_logs (
    log_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    chore_id INT UNSIGNED NOT NULL,
    completed_by_user_id INT UNSIGNED NOT NULL,
    completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_clog_chore FOREIGN KEY (chore_id) REFERENCES chores(chore_id) ON DELETE CASCADE,
    CONSTRAINT fk_clog_user FOREIGN KEY (completed_by_user_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 16. Messages (Mutual-Consent In-App Chat)
CREATE TABLE messages (
    message_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id INT UNSIGNED NOT NULL,
    room_id INT UNSIGNED NOT NULL,
    sender_id INT UNSIGNED NOT NULL,
    receiver_id INT UNSIGNED NOT NULL,
    message_text TEXT NOT NULL,
    share_phone_consent TINYINT(1) NOT NULL DEFAULT 0,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_msg_req FOREIGN KEY (request_id) REFERENCES Roommate_Requests(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_room FOREIGN KEY (room_id) REFERENCES Rooms(room_id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_sender FOREIGN KEY (sender_id) REFERENCES Users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_msg_receiver FOREIGN KEY (receiver_id) REFERENCES Users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Reusable View for Browse Page
CREATE VIEW v_active_room_listings AS
SELECT
    r.room_id,
    r.property_id,
    r.room_label,
    r.room_type,
    r.monthly_rent,
    r.deposit,
    r.total_slots,
    r.available_slots,
    r.available_from,
    r.gender_pref,
    r.smoking_allowed,
    r.pets_allowed,
    r.food_pref,
    r.status,
    r.created_at,
    p.title AS property_title,
    p.locality,
    p.city,
    p.property_type,
    u.user_id AS host_id,
    u.full_name AS host_name,
    COALESCE((
        SELECT GROUP_CONCAT(a.name ORDER BY a.name SEPARATOR ', ')
        FROM Property_Amenities pa
        JOIN Amenities a ON a.amenity_id = pa.amenity_id
        WHERE pa.property_id = p.property_id
    ), '') AS amenities,
    ROUND(COALESCE((
        SELECT AVG(rv.rating)
        FROM Reviews rv
        WHERE rv.property_id = p.property_id
    ), 0), 1) AS avg_rating
FROM Rooms r
JOIN Properties p ON p.property_id = r.property_id
JOIN Users u ON u.user_id = p.host_id
WHERE r.status = 'Open' AND r.available_slots > 0;

-- Reusable View for Splitwise Net Balances per Flatmate & Property
CREATE VIEW v_flatmate_net_balances AS
SELECT
    m.property_id,
    m.user_id,
    u.full_name,
    u.email,
    ROUND(
        COALESCE((
            SELECT SUM(se.total_amount)
            FROM shared_expenses se
            WHERE se.property_id = m.property_id
              AND se.paid_by_user_id = m.user_id
        ), 0)
        + COALESCE((
            SELECT SUM(st.amount)
            FROM settlements st
            WHERE st.property_id = m.property_id
              AND st.payer_id = m.user_id
        ), 0),
        2
    ) AS total_paid,
    ROUND(
        COALESCE((
            SELECT SUM(es.owed_amount)
            FROM expense_splits es
            JOIN shared_expenses se ON se.expense_id = es.expense_id
            WHERE se.property_id = m.property_id
              AND es.user_id = m.user_id
        ), 0)
        + COALESCE((
            SELECT SUM(st.amount)
            FROM settlements st
            WHERE st.property_id = m.property_id
              AND st.payee_id = m.user_id
        ), 0),
        2
    ) AS total_owed,
    ROUND(
        (
            COALESCE((
                SELECT SUM(se.total_amount)
                FROM shared_expenses se
                WHERE se.property_id = m.property_id
                  AND se.paid_by_user_id = m.user_id
            ), 0)
            + COALESCE((
                SELECT SUM(st.amount)
                FROM settlements st
                WHERE st.property_id = m.property_id
                  AND st.payer_id = m.user_id
            ), 0)
        ) - (
            COALESCE((
                SELECT SUM(es.owed_amount)
                FROM expense_splits es
                JOIN shared_expenses se ON se.expense_id = es.expense_id
                WHERE se.property_id = m.property_id
                  AND es.user_id = m.user_id
            ), 0)
            + COALESCE((
                SELECT SUM(st.amount)
                FROM settlements st
                WHERE st.property_id = m.property_id
                  AND st.payee_id = m.user_id
            ), 0)
        ),
        2
    ) AS net_balance
FROM (
    SELECT p.property_id, p.host_id AS user_id
    FROM Properties p
    UNION
    SELECT r.property_id, l.tenant_id AS user_id
    FROM Leases l
    JOIN Rooms r ON r.room_id = l.room_id
    WHERE l.lease_status = 'Active'
) m
JOIN Users u ON u.user_id = m.user_id;

DELIMITER //

-- Trigger 1: Auto-decrement slots & mark Full on Active Lease insert
CREATE TRIGGER trg_leases_after_insert
AFTER INSERT ON Leases
FOR EACH ROW
BEGIN
    DECLARE v_slots INT UNSIGNED;

    IF NEW.lease_status = 'Active' THEN
        SELECT available_slots INTO v_slots
        FROM Rooms
        WHERE room_id = NEW.room_id
        FOR UPDATE;

        IF v_slots IS NULL OR v_slots <= 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'No available slots left in this room.';
        END IF;

        UPDATE Rooms
        SET available_slots = available_slots - 1,
            status = IF(available_slots - 1 = 0, 'Full', status)
        WHERE room_id = NEW.room_id;
    END IF;
END//

-- Trigger 2: Audit log on monthly_rent or status change
CREATE TRIGGER trg_rooms_after_update
AFTER UPDATE ON Rooms
FOR EACH ROW
BEGIN
    IF OLD.monthly_rent <> NEW.monthly_rent THEN
        INSERT INTO Listing_Audit_Log (room_id, field_changed, old_value, new_value)
        VALUES (NEW.room_id, 'monthly_rent', CAST(OLD.monthly_rent AS CHAR), CAST(NEW.monthly_rent AS CHAR));
    END IF;

    IF OLD.status <> NEW.status THEN
        INSERT INTO Listing_Audit_Log (room_id, field_changed, old_value, new_value)
        VALUES (NEW.room_id, 'status', OLD.status, NEW.status);
    END IF;
END//

-- Stored Procedure with Cursor: Expire stale pending requests on full/past-due rooms
CREATE PROCEDURE sp_process_room_cycles()
BEGIN
    DECLARE done INT DEFAULT 0;
    DECLARE v_room_id INT UNSIGNED;
    DECLARE v_total_affected INT DEFAULT 0;

    DECLARE cur_rooms CURSOR FOR
        SELECT room_id
        FROM Rooms
        WHERE available_slots = 0
           OR status <> 'Open'
           OR available_from < CURDATE();

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    OPEN cur_rooms;

    read_loop: LOOP
        FETCH cur_rooms INTO v_room_id;
        IF done = 1 THEN
            LEAVE read_loop;
        END IF;

        UPDATE Roommate_Requests
        SET status = 'Rejected',
            reject_reason = 'Slot unavailable / expired',
            responded_at = NOW()
        WHERE room_id = v_room_id
          AND status = 'Pending';

        SET v_total_affected = v_total_affected + ROW_COUNT();
    END LOOP;

    CLOSE cur_rooms;

    SELECT v_total_affected AS affected_rows;
END//

-- Trigger 3: Mark matching expense_splits as settled only when payment clears what is owed & log settlement
CREATE TRIGGER trg_settlements_after_insert
AFTER INSERT ON settlements
FOR EACH ROW
BEGIN
    DECLARE v_room_id INT UNSIGNED DEFAULT NULL;
    DECLARE v_total_owed DECIMAL(10, 2) DEFAULT 0.00;
    DECLARE v_total_settled DECIMAL(10, 2) DEFAULT 0.00;

    SELECT COALESCE(SUM(
        CASE
            WHEN es.user_id = NEW.payer_id AND se.paid_by_user_id = NEW.payee_id THEN es.owed_amount
            WHEN es.user_id = NEW.payee_id AND se.paid_by_user_id = NEW.payer_id THEN -es.owed_amount
            ELSE 0
        END
    ), 0.00)
    INTO v_total_owed
    FROM expense_splits es
    JOIN shared_expenses se ON se.expense_id = es.expense_id
    WHERE se.property_id = NEW.property_id;

    SELECT COALESCE(SUM(
        CASE
            WHEN st.payer_id = NEW.payer_id AND st.payee_id = NEW.payee_id THEN st.amount
            WHEN st.payer_id = NEW.payee_id AND st.payee_id = NEW.payer_id THEN -st.amount
            ELSE 0
        END
    ), 0.00)
    INTO v_total_settled
    FROM settlements st
    WHERE st.property_id = NEW.property_id;

    IF (v_total_owed - v_total_settled) <= 0.01 THEN
        UPDATE expense_splits es
        JOIN shared_expenses se ON se.expense_id = es.expense_id
        SET es.is_settled = 1,
            es.settled_at = NOW()
        WHERE se.property_id = NEW.property_id
          AND es.is_settled = 0
          AND (
              (es.user_id = NEW.payer_id AND se.paid_by_user_id = NEW.payee_id)
              OR
              (es.user_id = NEW.payee_id AND se.paid_by_user_id = NEW.payer_id)
          );
    END IF;

    SELECT room_id INTO v_room_id
    FROM Rooms
    WHERE property_id = NEW.property_id
    ORDER BY room_id ASC
    LIMIT 1;

    IF v_room_id IS NOT NULL THEN
        INSERT INTO Listing_Audit_Log (room_id, field_changed, old_value, new_value)
        VALUES (
            v_room_id,
            'settlement',
            CONCAT('user#', NEW.payer_id, ' -> user#', NEW.payee_id),
            CONCAT('₹', CAST(NEW.amount AS CHAR), ' (', NEW.payment_method, ')')
        );
    END IF;
END//

-- Stored Procedure: Atomic Splitwise settlement between two flatmates
CREATE PROCEDURE sp_settle_between_flatmates(
    IN p_property_id INT UNSIGNED,
    IN p_payer_id INT UNSIGNED,
    IN p_payee_id INT UNSIGNED,
    IN p_amount DECIMAL(10, 2),
    IN p_method VARCHAR(20)
)
BEGIN
    DECLARE v_method VARCHAR(20);
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF p_amount IS NULL OR p_amount <= 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Settlement amount must be greater than zero.';
    END IF;

    IF p_payer_id = p_payee_id THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Payer and payee cannot be the same flatmate.';
    END IF;

    SET v_method = IF(p_method IN ('UPI', 'Cash', 'Bank Transfer'), p_method, 'UPI');

    START TRANSACTION;
        INSERT INTO settlements (property_id, payer_id, payee_id, amount, payment_method)
        VALUES (p_property_id, p_payer_id, p_payee_id, p_amount, v_method);
    COMMIT;
END//

-- Trigger 4: Log chore completion into chore_logs & Listing_Audit_Log
CREATE TRIGGER trg_chores_after_update
AFTER UPDATE ON chores
FOR EACH ROW
BEGIN
    DECLARE v_room_id INT UNSIGNED DEFAULT NULL;

    IF NEW.status = 'Completed' AND OLD.status <> 'Completed' THEN
        INSERT INTO chore_logs (chore_id, completed_by_user_id)
        VALUES (NEW.chore_id, OLD.assigned_user_id);

        SELECT room_id INTO v_room_id
        FROM Rooms
        WHERE property_id = NEW.property_id
        ORDER BY room_id ASC
        LIMIT 1;

        IF v_room_id IS NOT NULL THEN
            INSERT INTO Listing_Audit_Log (room_id, field_changed, old_value, new_value)
            VALUES (
                v_room_id,
                'chore_completed',
                LEFT(NEW.title, 60),
                CONCAT('user#', OLD.assigned_user_id)
            );
        END IF;
    END IF;
END//

DELIMITER ;

-- Seed Data (password for all demo accounts: password123)
INSERT INTO Users (full_name, email, password_hash, phone, gender, role, verification_status) VALUES
('Aarav Mehta', 'aarav@demo.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '9876543210', 'Male', 'host', 'Verified'),
('Priya Nair', 'priya@demo.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '9876543211', 'Female', 'both', 'Verified'),
('Rohan Verma', 'rohan@demo.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '9876543212', 'Male', 'seeker', 'Verified'),
('Ananya Sharma', 'ananya@demo.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', '9876543213', 'Female', 'seeker', 'Unverified');

INSERT INTO User_Preferences (user_id, preferred_city, budget_min, budget_max, move_in_date, gender_pref, smoker, has_pets, food_pref, sleep_schedule, cleanliness) VALUES
(2, 'Noida', 8000, 16000, CURDATE() + INTERVAL 5 DAY, 'Female', 0, 0, 'Veg', 'Early', 4),
(3, 'Noida', 7000, 15000, CURDATE() + INTERVAL 3 DAY, 'Male', 0, 0, 'Any', 'Late', 4),
(4, 'Noida', 9000, 18000, CURDATE() + INTERVAL 7 DAY, 'Female', 0, 1, 'Veg', 'Flexible', 5);

INSERT INTO Amenities (name) VALUES
('Wi-Fi'), ('AC'), ('Power Backup'), ('Washing Machine'), ('Parking'), ('RO Water'), ('Gym');

INSERT INTO Properties (host_id, title, address_line, locality, city, property_type) VALUES
(1, 'Greenview 3BHK Apartment', 'Tower B-402, Supertech Capetown', 'Sector 74', 'Noida', 'Apartment'),
(2, 'Lotus Residency 2BHK', 'Plot 18, Block C', 'Sector 62', 'Noida', 'Apartment'),
(1, 'Scholar Nest PG', 'Lane 4, Viman Nagar', 'Viman Nagar', 'Pune', 'PG'),
(2, 'Banyan Tree 3BHK', '12th Main, Indiranagar', 'Indiranagar', 'Bengaluru', 'Apartment'),
(1, 'North Campus Flat', '24, Hudson Lane, GTB Nagar', 'GTB Nagar', 'Delhi', 'Apartment'),
(2, 'TechPark Residency', 'Street 3, Madhapur', 'Madhapur', 'Hyderabad', 'PG');

INSERT INTO Property_Amenities (property_id, amenity_id) VALUES
(1, 1), (1, 2), (1, 3), (1, 4), (1, 5),
(2, 1), (2, 2), (2, 4), (2, 6),
(3, 1), (3, 3), (3, 4), (3, 6),
(4, 1), (4, 2), (4, 4), (4, 5), (4, 7),
(5, 1), (5, 2), (5, 3), (5, 6),
(6, 1), (6, 2), (6, 3), (6, 4), (6, 6);

INSERT INTO Rooms (property_id, room_label, room_type, monthly_rent, deposit, total_slots, available_slots, available_from, gender_pref, smoking_allowed, pets_allowed, food_pref, description, status) VALUES
(1, 'Master Bedroom with Balcony', 'Private', 13500, 27000, 1, 1, CURDATE() + INTERVAL 2 DAY, 'Male', 0, 0, 'Any', 'Spacious attached washroom room near metro station.', 'Open'),
(1, 'Twin Sharing Room', 'Shared', 8500, 17000, 3, 3, CURDATE() + INTERVAL 1 DAY, 'Male', 0, 0, 'Veg', 'Well-ventilated sharing room with study desks.', 'Open'),
(2, 'Sunlit Private Room', 'Private', 12000, 24000, 1, 1, CURDATE() + INTERVAL 4 DAY, 'Female', 0, 1, 'Veg', 'Quiet corner room ideal for students or working professionals.', 'Open'),
(3, 'Student Twin Sharing', 'Shared', 7500, 10000, 2, 2, CURDATE() + INTERVAL 2 DAY, 'Any', 0, 0, 'Veg', 'Walking distance to colleges and cafes. Includes study table and cupboard.', 'Open'),
(4, 'Furnished Single Room', 'Private', 14500, 25000, 1, 1, CURDATE() + INTERVAL 5 DAY, 'Female', 0, 0, 'Any', 'Bright room with wardrobe, high-speed Wi-Fi, and easy metro access.', 'Open'),
(5, 'Campus View Shared Room', 'Shared', 7000, 7000, 2, 1, CURDATE() + INTERVAL 1 DAY, 'Male', 0, 0, 'Any', '5 minutes from North Campus colleges, quiet study-friendly flatmates.', 'Open'),
(6, 'Compact Private Room', 'Private', 11000, 15000, 1, 1, CURDATE() + INTERVAL 3 DAY, 'Any', 0, 0, 'Non-Veg', 'Close to HITEC City and bus stop, with RO water and power backup.', 'Open');

INSERT INTO Roommate_Requests (room_id, seeker_id, move_in_date, message, status) VALUES
(1, 3, CURDATE() + INTERVAL 3 DAY, 'Hi Aarav, I am a 2nd-year B.Tech student looking for a clean, quiet room.', 'Pending'),
(2, 3, CURDATE() - INTERVAL 10 DAY, 'Interested in the sharing room at Greenview.', 'Accepted'),
(2, 2, CURDATE() - INTERVAL 10 DAY, 'Looking for a room near Sector 74.', 'Accepted');

-- Active Leases on Property 1 (Greenview 3BHK Apartment) for Splitwise participants
INSERT INTO Leases (room_id, tenant_id, request_id, start_date, end_date, monthly_rent, lease_status) VALUES
(2, 3, 2, CURDATE() - INTERVAL 10 DAY, CURDATE() + INTERVAL 325 DAY, 8500, 'Active'),
(2, 2, 3, CURDATE() - INTERVAL 10 DAY, CURDATE() + INTERVAL 325 DAY, 8500, 'Active');

-- Seeded Shared Expenses & Splits on Property 1 (Aarav = 1, Priya = 2, Rohan = 3)
INSERT INTO shared_expenses (property_id, paid_by_user_id, title, category, total_amount, split_type, expense_date) VALUES
(1, 1, 'Previous Month Wi-Fi & Electricity', 'Electricity', 3900.00, 'EQUAL', CURDATE() - INTERVAL 34 DAY),
(1, 3, 'Previous Month Groceries', 'Groceries', 2100.00, 'EQUAL', CURDATE() - INTERVAL 32 DAY),
(1, 1, 'Monthly Fiber Wi-Fi Bill', 'Wi-Fi', 1200.00, 'EQUAL', CURDATE() - INTERVAL 6 DAY),
(1, 1, 'Electricity & Inverter Bill', 'Electricity', 3600.00, 'EQUAL', CURDATE() - INTERVAL 4 DAY),
(1, 2, 'Weekly Groceries & RO Water', 'Groceries', 1800.00, 'EQUAL', CURDATE() - INTERVAL 2 DAY),
(1, 3, 'Maid & Kitchen Cleaning', 'Maid/Cook', 2400.00, 'EQUAL', CURDATE() - INTERVAL 1 DAY);

INSERT INTO expense_splits (expense_id, user_id, owed_amount, is_settled) VALUES
(1, 1, 1300.00, 1), (1, 2, 1300.00, 1), (1, 3, 1300.00, 1),
(2, 1, 700.00, 1),  (2, 2, 700.00, 1),  (2, 3, 700.00, 1),
(3, 1, 400.00, 0),  (3, 2, 400.00, 0),  (3, 3, 400.00, 0),
(4, 1, 1200.00, 0), (4, 2, 1200.00, 0), (4, 3, 1200.00, 0),
(5, 1, 600.00, 0),  (5, 2, 600.00, 0),  (5, 3, 600.00, 0),
(6, 1, 800.00, 0),  (6, 2, 800.00, 0),  (6, 3, 800.00, 0);

-- Seeded Weekly Chores on Property 1
INSERT INTO chores (property_id, title, frequency, assigned_user_id, due_date, status) VALUES
(1, '20L Water Can Refill', 'Every 3 Days', 3, CURDATE() + INTERVAL 1 DAY, 'Pending'),
(1, 'Kitchen & Sink Cleanup', 'Daily', 1, CURDATE(), 'Pending'),
(1, 'Garbage & Recycling Drop', 'Weekly', 3, CURDATE() + INTERVAL 2 DAY, 'Pending'),
(1, 'Common Area Sweeping', 'Weekly', 1, CURDATE() + INTERVAL 4 DAY, 'Pending');

-- Seeded In-App Chat Message on Request 1 (Rohan -> Aarav for Room 1)
INSERT INTO messages (request_id, room_id, sender_id, receiver_id, message_text) VALUES
(1, 1, 3, 1, 'Hi Aarav! Could I visit Greenview 3BHK this weekend to check the balcony room?'),
(1, 1, 1, 3, 'Sure Rohan, Saturday around 4 PM works well. Let me know if that suits you.');

INSERT INTO Reviews (reviewer_id, target_user_id, property_id, rating, comment) VALUES
(3, 1, 1, 5, 'Very cooperative host, fast Wi-Fi, and clean apartment near the metro.');