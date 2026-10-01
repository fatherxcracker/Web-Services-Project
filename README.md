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
- **Apache / Nginx** — Web server
- **Docker** — Application containerization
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
├── docs/
│   └── openapi.yaml
├── src/
│   └── ...
├── public/
│   └── ...
├── tests/
│   └── ...
├── .gitignore
├── Dockerfile
└── README.md
```

## Getting Started

### Prerequisites

- PHP
- MariaDB
- Git
- Docker

### Installation

1. Clone the repository:

   ```bash
   git clone <repository-url>
   cd <project-directory>
   ```

2. Install dependencies if applicable:

   ```bash
   composer install
   ```

3. Configure the MariaDB database connection using the project's environment configuration.

4. If using Docker, start the development environment with:

   ```bash
   docker compose up --build
   ```

The API can then be accessed through the configured local server address.

## API

The service provides RESTful endpoints that allow clients to interact with the application's data.

For detailed endpoint definitions, parameters, request bodies, responses, and status codes, see:

[OpenAPI Specification](docs/openapi.yaml)

## License

This project was created for educational purposes.
