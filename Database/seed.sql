USE cinecritique;

DELETE FROM login_attempts;
DELETE FROM api_tokens;
DELETE FROM watchlist_items;
DELETE FROM reviews;
DELETE FROM movies;
DELETE FROM users;

-- Real bcrypt hashes (password_hash). The demo passwords are listed in the README.
INSERT INTO users (user_id, username, email, password_hash, level, role) VALUES
(1, 'reelrita',   'rita@example.com',   '$2y$10$Ao1xwCkCg9gxKovSLtIACuoZFihozjF9LZw/b6XFNXkWi8fVMiNqO',   3, 'user'),
(2, 'popcornpat', 'pat@example.com',    '$2y$10$POXwqx73Nou.v2W.71U58OnRG0uFb6V0bwkqU/O8DanxVFF.SOeO6', 1, 'user'),
(3, 'cinesam',    'sam@example.com',    '$2y$10$ITfnzJZCij2w0OHcRFdbVODdqB0S6fFTrawhh4fn6nWZ36IFzo5YS',    2, 'user'),
(4, 'admin',      'admin@example.com',  '$2y$10$TP.O9vhQntQucP5RY4IOn.6HCoY1AYQix7DUcW1S4MS5V9oLqAkva',      3, 'admin');

INSERT INTO movies (movie_id, type, title, release_year, runtime_minutes, genre, synopsis) VALUES
(1,  'movie',  'Star Wars',          1977, 121, 'Sci-Fi',
    'A farm boy joins a smuggler, a princess and an old Jedi to take on the Empire and its planet-destroying battle station.'),
(2,  'movie',  'Goodfellas',         1990, 145, 'Crime',
    'Henry Hill''s rise and fall over three decades inside a New York mob family.'),
(3,  'movie',  'The Departed',       2006, 151, 'Crime',
    'In Boston, an undercover cop inside the mob and a mob mole inside the police race to expose each other.'),
(4,  'movie',  'American History X', 1998, 119, 'Drama',
    'A former neo-Nazi leaves prison determined to keep his younger brother from following the same path.'),
(5,  'movie',  'The Godfather',      1972, 175, 'Crime',
    'The aging head of a crime family hands control to his reluctant youngest son.'),
(6,  'movie',  'Gladiator',          2000, 155, 'Action',
    'A betrayed Roman general is sold into slavery and fights his way through the arena to face the emperor.'),
(7,  'movie',  'Good Time',          2017, 101, 'Thriller',
    'After a bank robbery goes wrong, a small-time crook spends one frantic night in New York trying to free his brother.'),
(8,  'movie',  'Happy Gilmore',      1996,  92, 'Comedy',
    'A hot-tempered failed hockey player joins the pro golf tour to save his grandmother''s house.'),
(9,  'movie',  'Grown Ups',          2010, 102, 'Comedy',
    'Five childhood friends and their families reunite for a Fourth of July weekend at a lake house.'),
(10, 'series', 'Breaking Bad',       2008,  47, 'Crime',
    'A high school chemistry teacher with a terminal diagnosis starts making meth to provide for his family.'),
(11, 'series', 'The Sopranos',       1999,  55, 'Crime',
    'A New Jersey mob boss tries to balance his family, his crew and his therapy sessions.');

-- TMDB ids, used by the TMDB client / composite endpoint (movies use /movie/{id}, series use /tv/{id})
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
WHERE movie_id BETWEEN 1 AND 11;

INSERT INTO reviews (movie_id, user_id, rating, body) VALUES
(1,  1, 9,  'Still holds up. The trench run is perfect.'),
(1,  2, 8,  'Classic adventure, great score.'),
(2,  1, 10, 'Best mob movie ever made.'),
(2,  3, 9,  'The Copacabana shot alone is worth it.'),
(3,  2, 9,  'Twist after twist, great cast.'),
(4,  3, 9,  'Hard to watch but powerful.'),
(5,  1, 10, 'A masterpiece.'),
(5,  2, 10, 'Every scene is iconic.'),
(5,  3, 9,  'Slow start, unforgettable ending.'),
(6,  2, 8,  'Are you not entertained? I was.'),
(8,  2, 8,  'Endlessly quotable.'),
(8,  3, 7,  'Dumb fun in the best way.'),
(9,  3, 6,  'Not great, but a fun watch with friends.'),
(10, 1, 10, 'Perfect from start to finish.');

INSERT INTO watchlist_items (user_id, movie_id, status) VALUES
(1, 7, 'planned'), (2, 11, 'watching'), (3, 1, 'watched'), (3, 10, 'planned');
