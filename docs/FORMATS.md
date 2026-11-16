# CineCritique: formats and content negotiation

How the API chooses the response format and which request formats it accepts.
Implemented in `src/Middleware/ContentNegotiationMiddleware.php` (with `src/Http/Negotiator.php`,
`src/Http/XmlEncoder.php`, `src/Http/XmlDecoder.php` and `src/Http/YamlEncoder.php`). Errors use the same rules in `src/Errors/ErrorHandler.php`.

## Media types

| Media type | Output (responses) | Input (request bodies) |
|---|---|---|
| `application/json` | Yes (default) | Yes |
| `application/xml` | Yes | Yes |
| `text/xml` | Yes (sent as `application/xml`) | Yes |
| `application/yaml` (RFC 9512) | Yes | No |
| `text/yaml`, `application/x-yaml` | Yes (sent as `application/yaml`) | No |
| anything else | No, gives **406** | No, gives **415** |

## How the response format is chosen (`Accept`)

| `Accept` header | Response |
|---|---|
| missing | JSON |
| `application/json` | JSON |
| `application/xml` or `text/xml` | XML |
| `application/yaml`, `text/yaml` or `application/x-yaml` | YAML |
| `*/*` or `application/*` | JSON |
| a browser's address bar (contains `text/html`) | JSON |
| several types with `q` values, e.g. `application/json;q=0.5, application/yaml` | the type with the highest `q` (here YAML) |
| a type with `q=0` | never chosen |
| only unsupported types, e.g. `text/csv` | **406**, error body in JSON |

Every `/v1` response has `Vary: Accept` (and `X-Request-Id`).

## Request bodies (`Content-Type`)

| Method | `Content-Type` | Result |
|---|---|---|
| `GET`, `DELETE` | not checked | normal |
| `POST`, `PUT`, `PATCH` with a body | `application/json` | normal |
| `POST`, `PUT`, `PATCH` with a body | `application/xml` or `text/xml` | converted to JSON, then normal |
| `POST`, `PUT`, `PATCH` with a body | anything else (YAML included) or missing | **415** |
| `POST` with no body (e.g. `/v1/auth/logout`) | not checked | normal |

## Route and format matrix

"Yes" means tested. Output in all three formats comes from the middleware, so every route gets it.

| Route | JSON out | XML out | YAML out | JSON in | XML in |
|---|---|---|---|---|---|
| `POST /v1/auth/register` | Yes | Yes | Yes | Yes | Yes |
| `POST /v1/auth/login` | Yes | Yes | Yes | Yes | Yes |
| `POST /v1/auth/logout` | 204, no body | 204, no body | 204, no body | no body | n/a |
| `GET /v1/auth/me` | Yes | Yes | Yes | n/a | n/a |
| `GET /v1/movies` | Yes | Yes | Yes | n/a | n/a |
| `POST /v1/movies` | Yes | Yes | Yes | Yes | Yes |
| `GET /v1/movies/{id}` | Yes | Yes | Yes | n/a | n/a |
| `PUT /v1/movies/{id}` | Yes | Yes | Yes | Yes | Yes |
| `DELETE /v1/movies/{id}` | 204, no body | 204, no body | 204, no body | n/a | n/a |
| `GET /v1/movies/{id}/details` | Yes | Yes | Yes | n/a | n/a |
| `GET /v1/movies/{id}/reviews` | Yes | Yes | Yes | n/a | n/a |
| `POST /v1/movies/{id}/reviews` | Yes | Yes | Yes | Yes | Yes |
| `GET /v1/reviews/{id}` | Yes | Yes | Yes | n/a | n/a |
| `PUT /v1/reviews/{id}` | Yes | Yes | Yes | Yes | Yes |
| `DELETE /v1/reviews/{id}` | 204, no body | 204, no body | 204, no body | n/a | n/a |
| `GET /v1/users/{userId}/watchlist` and `/v1/me/watchlist` | Yes | Yes | Yes | n/a | n/a |
| `POST /v1/users/{userId}/watchlist` and `/v1/me/watchlist` | Yes | Yes | Yes | Yes | Yes |
| `GET /v1/users/{userId}/watchlist/{movieId}` and `/v1/me/...` | Yes | Yes | Yes | n/a | n/a |
| `PUT /v1/users/{userId}/watchlist/{movieId}` and `/v1/me/...` | Yes | Yes | Yes | Yes | Yes |
| `DELETE /v1/users/{userId}/watchlist/{movieId}` and `/v1/me/...` | 204, no body | 204, no body | 204, no body | n/a | n/a |
| Error responses (400-500) | Yes | Yes | Yes | n/a | n/a |

## Semantic consistency

XML and YAML carry exactly the same data as JSON.

**XML**
- The root element is `<response>`.
- Object keys become elements with the same names (`releaseYear` gives `<releaseYear>`).
- List entries are `<item>`; entries of `details` (422 field errors) are `<detail>`.
- `null` becomes an empty element with `nil="true"`, e.g. `<posterUrl nil="true"/>`.
- Numbers and booleans are written as text (`1977`, `8.5`, `true`).

**YAML**
- Block style, starting with `---`; nested objects and lists are indented 2 spaces.
- Every string is double-quoted, so text such as `"yes"`, `"null"`, `"12:30"` or `"8.5"` stays text
  and is never read back as a boolean, null, time or number.
- `null`, `true`, `false` and numbers are written unquoted; an empty list is `[]`.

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
```yaml
---
id: 1
title: "Star Wars"
releaseYear: 1977
posterUrl: null
```

**How it was checked:** each route was requested as JSON and as YAML and the decoded data compared
(YAML read back with a standard YAML parser): identical for 23 responses, including the list, the
composite, reviews, `/v1/me/watchlist`, `/v1/auth/me`, 404/422 errors, and 11 test movies whose titles
were `yes`, `null`, `12:30`, `8.5`, `~`, `0x1F`, quotes, accents and line breaks. Error responses
differ only in `requestId`, which is unique per request. XML was checked the same way in Build 2.

## XML request bodies

`ContentNegotiationMiddleware` turns an XML body into the same JSON a client would have sent
(`src/Http/XmlDecoder.php`), so the controllers and their validation are the same for both formats.

```xml
<request>
  <title>Heat</title>
  <type>movie</type>
  <releaseYear>1995</releaseYear>
  <posterUrl nil="true"/>
</request>
```

is read exactly like `{"title":"Heat","type":"movie","releaseYear":1995,"posterUrl":null}`.

| Rule | Why |
|---|---|
| Any root name works; the docs use `<request>` | matches `<response>` on the way out |
| Flat fields only: `<field>text</field>` | every input in this API is a flat object |
| `nil="true"` means `null` | same as XML output |
| Only `releaseYear`, `runtimeMinutes`, `rating`, `movieId` become numbers (when the text is a whole number) | XML has no number type; a movie titled `1984` must stay text |
| Anything else stays text, so `<releaseYear>abc</releaseYear>` gives the normal **422** | same validation as JSON |
| Broken XML, nested or repeated fields, text outside fields | **400** |
| A `DOCTYPE` or `<!ENTITY` | **400** (blocks XXE and entity bombs); the parser also never uses the network |
| More than 64 KB | **400** |

**How it was checked:** the same movie was created once with JSON and once with XML, and the two
database rows were identical (title `1984` stayed text, `posterUrl` null). Login, register, reviews
and watchlist add/update were also sent as XML. YAML request bodies are not supported: **415**.
