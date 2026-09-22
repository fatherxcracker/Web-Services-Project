Web Service Project
1. Project Title & Description

Web Service Project is a web-based service designed to provide users with a simple and reliable way to interact with and manage application data through a RESTful API. The project aims to solve the problem of efficiently storing, retrieving, and managing information by providing a centralized backend service connected to a relational database. The service is designed with maintainability, scalability, and ease of use in mind.

2. Team Members
Team Member	Role & Responsibilities
James Luciano	Backend Developer — Develops the PHP API, implements business logic, and handles server-side functionality.
Deven Shah-Phan	Database & Frontend Developer — Designs and manages the MariaDB database, develops the user interface, and integrates the frontend with the API.
3. Tech Stack

PHP — Backend programming language

MariaDB — Relational database management system

REST API — Communication between clients and the web service

JSON — Data format for API requests and responses

HTML5 — Web page structure

CSS3 — Styling and layout

JavaScript — Client-side functionality and API integration

Apache / Nginx — Web server

Docker — Application containerization

Git — Version control

GitHub — Source code hosting and collaboration

OpenAPI — API specification and documentation

4. API Documentation

The API is documented using the OpenAPI Specification.

The complete API specification can be found here:

OpenAPI Documentation

The docs/ directory contains the project's API specification:

docs/
└── openapi.yaml


The OpenAPI file describes the available endpoints, request parameters, request and response formats, and HTTP status codes.

Project Structure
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

Getting Started
Prerequisites

PHP

MariaDB

Git

Docker

Installation

Clone the repository:

git clone <repository-url>
cd <project-directory>


Install dependencies if applicable:

composer install


Configure the MariaDB database connection using the project's environment configuration.

If using Docker, start the development environment with:

docker compose up --build


The API can then be accessed through the configured local server address.

API

The service provides RESTful endpoints that allow clients to interact with the application's data.

For detailed endpoint definitions, parameters, request bodies, responses, and status codes, see:

OpenAPI Specification

License

This project was created for educational purposes.
