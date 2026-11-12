-- Migration 003: Build 2 database -> Build 3 database, keeping your data.
-- (issue #68; the design is in docs/SECURITY_PLAN.md, section 5)
--
-- What changed between Build 2 and Build 3:
--   1. users.role                 new column: 'user' (default) or 'admin'
--   2. users.email / users.username   must now be unique
--   3. reviews                    one review per user per movie (UNIQUE), rating CHECK 1-10, created_at
--   4. api_tokens                 new table: login tokens (only the SHA-256 hash is stored)
--   5. login_attempts             new table: failed logins, used by the rate limit (429)
--   6. demo accounts              real password hashes for the 3 seed users, plus one admin
--
-- How to run it: phpMyAdmin -> select the cinecritique database -> Import -> this file.
--   or: mysql -u root -p cinecritique < Database/migrations/003_build3.sql
-- It is safe to run twice: every change is skipped when it is already there.
--
-- ONE THING IT DELETES: if a user wrote the same movie more than once (the UNIQUE key does not allow it),
-- only the oldest review of each user + movie pair is kept (step 4). A fresh seed has no such duplicates.
-- (schema.sql + seed.sql still rebuild everything from scratch, but they DELETE all data.)

-- 1. users.role (works on MariaDB and MySQL; the same pattern as migration 002)
SET @has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE users ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT ''user'' AFTER level',
    'SELECT ''users.role already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2a. unique email
SET @has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uq_users_email'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE users ADD UNIQUE KEY uq_users_email (email)',
    'SELECT ''uq_users_email already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2b. unique username
SET @has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uq_users_username'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE users ADD UNIQUE KEY uq_users_username (username)',
    'SELECT ''uq_users_username already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. reviews.created_at (existing reviews get the time the migration runs)
SET @has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reviews' AND COLUMN_NAME = 'created_at'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE reviews ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER body',
    'SELECT ''reviews.created_at already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. remove duplicate reviews so the UNIQUE key in step 5 can be added:
--    keep the oldest review (lowest review_id) of each user + movie pair. Does nothing when there are none.
DELETE r FROM reviews r
JOIN reviews older ON older.user_id = r.user_id
                  AND older.movie_id = r.movie_id
                  AND older.review_id < r.review_id;

-- 5. one review per user per movie
SET @has := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reviews' AND INDEX_NAME = 'uq_reviews_user_movie'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE reviews ADD UNIQUE KEY uq_reviews_user_movie (user_id, movie_id)',
    'SELECT ''uq_reviews_user_movie already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. rating must be 1-10 (MariaDB 10.2+ and MySQL 8.0.16+ enforce it; older MySQL accepts the line but ignores it,
--    and the API validates the rating anyway)
SET @has := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reviews' AND CONSTRAINT_NAME = 'chk_reviews_rating'
);
SET @sql := IF(@has = 0,
    'ALTER TABLE reviews ADD CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 10)',
    'SELECT ''chk_reviews_rating already exists, nothing to do'' AS migration_003');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 7. login tokens: only the SHA-256 hash of a token is stored, never the token itself
CREATE TABLE IF NOT EXISTS api_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id    INT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- 8. failed logins, for the rate limit (5 failures in 15 minutes -> 429)
CREATE TABLE IF NOT EXISTS login_attempts (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(255) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_attempts_email (email, attempted_at),
    INDEX idx_login_attempts_ip (ip, attempted_at)
);

-- 9. demo accounts. Passwords are in the README. The UPDATEs only replace the old 'placeholder' value,
--    so a password someone already changed is never overwritten.
UPDATE users SET password_hash = '$2y$10$Ao1xwCkCg9gxKovSLtIACuoZFihozjF9LZw/b6XFNXkWi8fVMiNqO'   WHERE username = 'reelrita'   AND password_hash = 'placeholder';
UPDATE users SET password_hash = '$2y$10$POXwqx73Nou.v2W.71U58OnRG0uFb6V0bwkqU/O8DanxVFF.SOeO6' WHERE username = 'popcornpat' AND password_hash = 'placeholder';
UPDATE users SET password_hash = '$2y$10$ITfnzJZCij2w0OHcRFdbVODdqB0S6fFTrawhh4fn6nWZ36IFzo5YS'    WHERE username = 'cinesam'    AND password_hash = 'placeholder';

-- the admin account (added only when no admin user or admin email exists yet)
INSERT INTO users (username, email, password_hash, level, role)
SELECT 'admin', 'admin@example.com', '$2y$10$TP.O9vhQntQucP5RY4IOn.6HCoY1AYQix7DUcW1S4MS5V9oLqAkva', 3, 'admin' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'admin' OR email = 'admin@example.com');
