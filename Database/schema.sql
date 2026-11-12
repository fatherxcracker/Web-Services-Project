CREATE DATABASE IF NOT EXISTS cinecritique;
USE cinecritique;

-- drop the tables that point at others first
DROP TABLE IF EXISTS api_tokens;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS watchlist_items;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS movies;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    user_id       INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50)  NOT NULL,
    email         VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    level         INT NOT NULL DEFAULT 1,
    -- Build 3: 'user' or 'admin'. Only changed directly in the database, never through the API.
    role          VARCHAR(10) NOT NULL DEFAULT 'user',
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_username (username)
);

CREATE TABLE movies (
    movie_id        INT AUTO_INCREMENT PRIMARY KEY,
    tmdb_id         INT NULL,
    type            VARCHAR(10)  NOT NULL DEFAULT 'movie',
    title           VARCHAR(255) NOT NULL,
    release_year    INT NULL,
    runtime_minutes INT NULL,
    genre           VARCHAR(100) NULL,
    synopsis        VARCHAR(500) NULL,
    poster_url      VARCHAR(500) NULL
);

CREATE TABLE reviews (
    review_id  INT AUTO_INCREMENT PRIMARY KEY,
    movie_id   INT NOT NULL,
    user_id    INT NOT NULL,
    rating     INT NOT NULL,
    body       VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- Build 3: one review per user per movie, rating from 1 to 10
    UNIQUE KEY uq_reviews_user_movie (user_id, movie_id),
    CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 10),
    FOREIGN KEY (movie_id) REFERENCES movies(movie_id),
    FOREIGN KEY (user_id)  REFERENCES users(user_id)
);

CREATE TABLE watchlist_items (
    user_id  INT NOT NULL,
    movie_id INT NOT NULL,

    -- add status to watchlist_items table to indicate whether the movie is planned, watching, or watched
    status   VARCHAR(10) NOT NULL DEFAULT 'planned',

    PRIMARY KEY (user_id, movie_id),
    FOREIGN KEY (user_id)  REFERENCES users(user_id),
    FOREIGN KEY (movie_id) REFERENCES movies(movie_id)
);

-- Build 3: login tokens. Only the SHA-256 hash of a token is stored, never the token itself.
CREATE TABLE api_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id    INT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- Build 3: failed logins, for the rate limit (5 failures in 15 minutes -> 429)
CREATE TABLE login_attempts (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    email        VARCHAR(255) NOT NULL,
    ip           VARCHAR(45)  NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_login_attempts_email (email, attempted_at),
    INDEX idx_login_attempts_ip (ip, attempted_at)
);
