# CineCritique

## 1. Project Title & Description

**CineCritique** is a web-based movie platform inspired by services such as IMDb, designed to give users an interactive way to discover, rate, and discuss movies. Users will be able to create accounts, write and rate movie reviews, create and manage personal watchlists, and explore information about different films.

The platform will also include a user progression system where users can gain privileges and unlock additional features as they become more active, particularly by contributing reviews and ratings. The project aims to create an engaging community-driven experience while providing a reliable and centralized system for storing and managing movie and user information. The backend will be connected to a relational database and designed with maintainability, scalability, and ease of use in mind.

## 2. Team Members

| Team Member | Role & Responsibilities |
|---|---|
| James Luciano | Backend Developer — Develops the PHP API, implements business logic, and handles server-side functionality. |
| Deven Shah-Phan | Database & Frontend Developer — Designs and manages the MariaDB database, develops the user interface, and integrates the frontend with the API. |

## 3. Tech Stack

- **PHP** — Backend programming language
- **MariaDB** — Relational database management system
- **REST API** — Communication between clients and the web service
- **JSON** — Data format for API requests and responses
- **HTML5** — Web page structure
- **CSS3** — Styling and layout
- **JavaScript** — Client-side functionality and API integration
- **Slim 4 + Composer** — PHP micro-framework (routing, PSR-7) and dependency manager
- **Bootstrap 5** — Basic page styling (CDN)
- **PHP built-in server / Apache (WAMPoon)** — Web server
- **Git** — Version control
- **GitHub** — Source code hosting and collaboration
- **OpenAPI** — API specification and documentation

## 4. API Documentation

The API is documented using the [OpenAPI Specification](https://swagger.io/specification/).

The complete API specification can be found here:

[OpenAPI Documentation](docs/openapi.yaml)

The `docs/` directory contains the project's API specification:

```
docs/
└── openapi.yaml
```

The OpenAPI file describes the available endpoints, request parameters, request and response formats, and HTTP status codes.

## Project Structure

```
.
├── Database/
│   ├── config.example.php   # copy to config.local.php (git-ignored)
│   ├── config.local.php     # your local DB credentials
│   ├── db.php               # PDO connection (db_connect)
│   ├── schema.sql           # tables, keys, relationships
│   ├── seed.sql             # seed data (real movies, sample reviews)
│   └── empty_fixture.sql    # empty test database for the empty-list check
├── docs/
│   ├── openapi.yaml         # API specification
│   └── BUILD1_HANDOFF.md    # Build 1 checks, endpoint status, next tasks
├── public/                  # web root
│   ├── index.php            # Slim entry point + routes
│   ├── movies.html          # movie list page
│   ├── movie.html           # single movie page
│   └── assets/              # app.js, app.css
├── src/
│   ├── Controllers/MovieController.php
│   └── Repositories/MovieRepository.php
├── composer.json
└── README.md
```

## Getting Started

### Prerequisites

- PHP 8.1+ with `pdo_mysql` enabled
- Composer
- MariaDB (e.g. via WAMPoon)
- Git

### Running the project

1. **Set up the database (first time only).** Start MariaDB in WAMPoon, open phpMyAdmin, and use **Import** to load `Database/schema.sql`, then `Database/seed.sql`.
2. **Install and start:**

   ```bat
   composer install
   composer start
   ```

3. Open http://localhost:8080/movies.html.

| Endpoint | Status |
|---|---|
| `GET /v1/movies` | Implemented (Build 1) |
| `GET /v1/movies/{id}` | Implemented (Build 1) |
| Reviews, watchlists, auth | Planned. See [docs/openapi.yaml](docs/openapi.yaml) |

Build 1 checks, the relational model and the Build 2/3 tasks are in [docs/BUILD1_HANDOFF.md](docs/BUILD1_HANDOFF.md).

## Logs

Every request writes one line to `logs/app.log` (the folder is created automatically and is not committed):

```
2026-10-30T15:18:36-04:00 INFO [1417927473efa27a] GET /v1/movies/1 200 1.2ms
2026-10-30T15:18:36-04:00 WARNING [dcda4aa084cc63f9] GET /v1/movies/9999 404 1.2ms
```

Every response has an `X-Request-Id` header, and error bodies include the same `requestId`. Search the log for that ID to find the request and, for a 500, the full error and stack trace.

## Testing

With `composer start` running, open each URL. To see the status code, press **F12**, open the **Network** tab and refresh.

| Check | URL | Expected | Status |
|---|---|---|---|
| Existing movie | http://localhost:8080/v1/movies/1 | Star Wars | 200 |
| Missing movie | http://localhost:8080/v1/movies/9999 | `"Movie with id 9999 not found"` | 404 |
| Movie list | http://localhost:8080/v1/movies | first 5 movies, `"totalItems":11`, `"totalPages":3` | 200 |
| Filtered page | http://localhost:8080/v1/movies?genre=Crime&limit=2&page=2 | 2 crime titles, `links` keep `genre=Crime` | 200 |
| Past the last page | http://localhost:8080/v1/movies?page=99 | empty `data`, `"totalItems":11` | 200 |
| Invalid filter | http://localhost:8080/v1/movies?type=cartoon | `VALIDATION_FAILED` with field details | 422 |
| Sorted | http://localhost:8080/v1/movies?sort=rating&order=desc | Breaking Bad (10) first, unrated titles last | 200 |
| Invalid sort | http://localhost:8080/v1/movies?sort=director | `sort must be one of: id, title, year, rating` | 422 |

Create and update need Postman (Body: raw, JSON):

| Check | Request | Body | Expected |
|---|---|---|---|
| Create movie | `POST /v1/movies` | `{"title":"Heat","type":"movie","releaseYear":1995}` | **201**, `Location: /v1/movies/12` |
| Invalid movie | `POST /v1/movies` | `{"title":"","type":"film"}` | **422**, both fields listed |
| Update movie | `PUT /v1/movies/12` | `{"title":"Heat","type":"movie","releaseYear":1995,"runtimeMinutes":170}` | **200**, updated movie |
| Update unknown | `PUT /v1/movies/9999` | `{"title":"X","type":"movie"}` | **404** |
| Delete movie | `DELETE /v1/movies/1` | none | **204**, its reviews and watchlist entries are gone too |
| Delete unknown | `DELETE /v1/movies/9999` | none | **404** |

Re-import `Database/seed.sql` afterwards to reset the data.

### Empty list

This checks that the list returns **200** with an empty list (not a 404) when there are no movies. It uses a separate, empty database, so the real movies are not touched.

1. **Create the empty database.** In phpMyAdmin, stay on the server home page (no database selected), click **Import**, choose `Database/empty_fixture.sql` and click **Import**. A database called `cinecritique_test` appears.
2. **Start a second server that uses it.** Keep `composer start` running and open a second terminal in the project folder:

   PowerShell:
   ```powershell
   $env:DB_NAME="cinecritique_test"; php -S localhost:8081 -t public
   ```

   Command Prompt:
   ```bat
   set DB_NAME=cinecritique_test
   php -S localhost:8081 -t public
   ```

3. **Check it.** Open http://localhost:8081/v1/movies. Expected: status **200** with `"data":[]` and `"totalItems":0` in `metadata`.
4. **Clean up.**
   - Press **Ctrl+C** in the second terminal.
   - In phpMyAdmin, click `cinecritique_test`, go to **Operations** and click **Drop the database**.
   - Open http://localhost:8080/v1/movies. It should still show `"totalItems":11`, which shows the real database was not changed.

## API

The service provides RESTful endpoints that allow clients to interact with the application's data.

For detailed endpoint definitions, parameters, request bodies, responses, and status codes, see:

[OpenAPI Specification](docs/openapi.yaml)

## License

This project was created for educational purposes.
