-- Migration 002: Build 1 database -> Build 2 database, WITHOUT losing data.
--
-- What changed between Build 1 and Build 2:
--   1. watchlist_items.status  (new column: planned / watching / watched)
--   2. movies.tmdb_id          (the column existed already; the seed titles 1-11 now get their TMDB ids)
--
-- How to run it: phpMyAdmin -> select the cinecritique database -> Import -> this file.
--   or: mysql -u root -p cinecritique < Database/migrations/002_watchlist_status_and_tmdb_ids.sql
-- It is safe to run twice: the column is only added when it is missing, and the UPDATE only fills empty ids.
-- (schema.sql + seed.sql still rebuild everything from scratch, but they DELETE all data.)

-- 1. add watchlist_items.status when it is not there yet (works on MariaDB and MySQL)
SET @has_status := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'watchlist_items' AND COLUMN_NAME = 'status'
);
SET @sql := IF(@has_status = 0,
    'ALTER TABLE watchlist_items ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT ''planned'' AFTER movie_id',
    'SELECT ''watchlist_items.status already exists, nothing to do'' AS migration_002');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- every existing watchlist row starts as "planned" (the column default)

-- 2. TMDB ids for the seed titles (movies use /movie/{id}, series use /tv/{id}); only fills empty ids
UPDATE movies SET tmdb_id = CASE movie_id
    WHEN 1  THEN 11      -- Star Wars
    WHEN 2  THEN 769     -- Goodfellas
    WHEN 3  THEN 1422    -- The Departed
    WHEN 4  THEN 73      -- American History X
    WHEN 5  THEN 238     -- The Godfather
    WHEN 6  THEN 98      -- Gladiator
    WHEN 7  THEN 429200  -- Good Time
    WHEN 8  THEN 9614    -- Happy Gilmore
    WHEN 9  THEN 38365   -- Grown Ups
    WHEN 10 THEN 1396    -- Breaking Bad (tv)
    WHEN 11 THEN 1398    -- The Sopranos (tv)
END
WHERE movie_id BETWEEN 1 AND 11 AND tmdb_id IS NULL;