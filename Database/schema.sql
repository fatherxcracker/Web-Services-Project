CREATE DATABASE IF NOT EXISTS cinecritique;
USE cinecritique;

DROP TABLE IF EXISTS watchlist_items;
DROP TABLE IF EXISTS reviews;
DROP TABLE IF EXISTS movies;
DROP TABLE IF EXISTS users;

CREATE TABLE users (
    user_id       INT AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(50)  NOT NULL,
    email         VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    level         INT NOT NULL DEFAULT 1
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
    review_id INT AUTO_INCREMENT PRIMARY KEY,
    movie_id  INT NOT NULL,
    user_id   INT NOT NULL,
    rating    INT NOT NULL,
    body      VARCHAR(500) NULL,
    FOREIGN KEY (movie_id) REFERENCES movies(movie_id),
    FOREIGN KEY (user_id)  REFERENCES users(user_id)
);

CREATE TABLE watchlist_items (
    user_id  INT NOT NULL,
    movie_id INT NOT NULL,
    
    -- add status to watchlist_items table to indicate whether the movie is planned, watching, or completed
    status   VARCHAR(10) NOT NULL DEFAULT 'planned',
    
    PRIMARY KEY (user_id, movie_id),
    FOREIGN KEY (user_id)  REFERENCES users(user_id),
    FOREIGN KEY (movie_id) REFERENCES movies(movie_id)
);
