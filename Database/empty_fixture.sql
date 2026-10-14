/** This database is just to check empty check for build 1 **/

DROP DATABASE IF EXISTS cinecritique_test;
CREATE DATABASE cinecritique_test;
USE cinecritique_test;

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
    rating    INT NOT NULL
);
