# CineCritique: formats and content negotiation

How the API chooses the response format and which request formats it accepts.
Implemented in `src/Middleware/ContentNegotiationMiddleware.php` (with `src/Http/Negotiator.php`
and `src/Http/XmlEncoder.php`). Errors use the same rules in `src/Errors/ErrorHandler.php`.

## Media types

| Media type | Output (responses) | Input (request bodies) |
|---|---|---|
| `application/json` | Yes (default) | Yes |
| `application/xml` | Yes | No (Build 3) |
| `text/xml` | Yes (sent as `application/xml`) | No (Build 3) |
| anything else | No, gives **406** | No, gives **415** |

## How the response format is chosen (`Accept`)

| `Accept` header | Response |
|---|---|
| missing | JSON |
| `application/json` | JSON |
| `application/xml` or `text/xml` | XML |
| `*/*` or `application/*` | JSON |
| a browser's address bar (contains `text/html`) | JSON |
| several types with `q` values, e.g. `application/json;q=0.5, application/xml` | the type with the highest `q` (here XML) |
| a type with `q=0` | never chosen |
| only unsupported types, e.g. `text/csv` | **406**, error body in JSON |

Every `/v1` response has `Vary: Accept` (and `X-Request-Id`).

## Request bodies (`Content-Type`)

| Method | `Content-Type` | Result |
|---|---|---|
| `GET`, `DELETE` | not checked | normal |
| `POST`, `PUT`, `PATCH` | `application/json` | normal |
| `POST`, `PUT`, `PATCH` | anything else or missing | **415** |

## Route and format matrix

| Route | JSON out | XML out | JSON in | XML in |
|---|---|---|---|---|
| `GET /v1/movies` | Yes | Yes | n/a | n/a |
| `POST /v1/movies` | Yes | Yes | Yes | Build 3 |
| `GET /v1/movies/{id}` | Yes | Yes | n/a | n/a |
| `PUT /v1/movies/{id}` | Yes | Yes | Yes | Build 3 |
| `DELETE /v1/movies/{id}` | 204, no body | 204, no body | n/a | n/a |
| `GET /v1/movies/{id}/details` | Yes | Yes | n/a | n/a |
| `GET /v1/movies/{id}/reviews` | Yes | Yes | n/a | n/a |
| `POST /v1/movies/{id}/reviews` | Yes | Yes | Yes | Build 3 |
| `GET /v1/reviews/{id}` | Yes | Yes | n/a | n/a |
| `PUT /v1/reviews/{id}` | Yes | Yes | Yes | Build 3 |
| `DELETE /v1/reviews/{id}` | 204, no body | 204, no body | n/a | n/a |
| `GET /v1/users/{userId}/watchlist` | Yes | Yes | n/a | n/a |
| `POST /v1/users/{userId}/watchlist` | Yes | Yes | Yes | Build 3 |
| `GET /v1/users/{userId}/watchlist/{movieId}` | Yes | Yes | n/a | n/a |
| `PUT /v1/users/{userId}/watchlist/{movieId}` | Yes | Yes | Yes | Build 3 |
| `DELETE /v1/users/{userId}/watchlist/{movieId}` | 204, no body | 204, no body | n/a | n/a |
| Error responses (400-500) | Yes | Yes | n/a | n/a |

YAML (`application/yaml`) is not produced on any route yet; asking for it gives **406**. It is scheduled for Build 3 (see below).

New routes get JSON and XML output automatically, because the middleware converts any JSON response.

## Semantic consistency

XML carries exactly the same data as JSON:

- The root element is `<response>`.
- Object keys become elements with the same names (`releaseYear` gives `<releaseYear>`).
- List entries are `<item>`; entries of `details` (422 field errors) are `<detail>`.
- `null` becomes an empty element with `nil="true"`, e.g. `<posterUrl nil="true"/>`.
- Numbers and booleans are written as text (`1977`, `8.5`, `true`).

```json
{"id":1,"title":"Star Wars","releaseYear":1977,"posterUrl":null}
```
```xml
<response>
  <id>1</id>
  <title>Star Wars</title>
  <releaseYear>1977</releaseYear>
  <posterUrl nil="true"/>
</response>
```

Checked by requesting each GET route in both formats and comparing the decoded data:
identical for every success response; error responses differ only in `requestId`, which is
unique per request.

## Deferred to Build 3

- XML request bodies (`Content-Type: application/xml`) for `POST`/`PUT`/`PATCH`.
- YAML output (`application/yaml`) for every GET route and for error responses (owner: James). Until then `Accept: application/yaml` gives 406.
