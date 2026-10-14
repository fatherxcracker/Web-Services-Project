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

## API

The service provides RESTful endpoints that allow clients to interact with the application's data.

For detailed endpoint definitions, parameters, request bodies, responses, and status codes, see:

[OpenAPI Specification](docs/openapi.yaml)

## License

This project was created for educational purposes.
