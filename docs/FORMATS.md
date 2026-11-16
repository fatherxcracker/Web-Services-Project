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
| `POST`, `PUT` with a body (also `application/json; charset=utf-8`) | `application/json` | normal |
| `POST`, `PUT` with a body | `application/xml` or `text/xml` | converted to JSON, then normal |
| `POST`, `PUT` with a body | anything else (YAML included) or missing | **415** |
| `POST` with no body (e.g. `/v1/auth/logout`) | not checked | normal |

## Route and format matrix

Every "Yes" below is checked by `tests/format_matrix.py`: it sends each route as JSON, XML and YAML and
records status, Content-Type and body (`docs/evidence/format_matrix.md` and
`docs/evidence/format_matrix_responses.jsonl`). See "How it is verified" at the end of this file.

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
| Error responses 400, 401, 403, 404, 409, 415, 422, 429 | Yes | Yes | Yes | n/a | n/a |
| Error response 406 (nothing the client accepts) | Yes | **no: always JSON** | **no: always JSON** | n/a | n/a |

Notes on the table:
- A `204` has no body in any format. The PHP development server may label that empty body `Content-Type: text/html`; ignore it.
- A 406 is always JSON because there is no format the client said it accepts.
- A 500 uses the same error handler and so the same formats, but the matrix cannot trigger one on purpose, so it is not listed as tested.
- There are no `PATCH` routes.

## Semantic consistency

XML and YAML carry exactly the same data as JSON.

**XML**
- The root element is `<response>`.
- Object keys become elements with the same names (`releaseYear` gives `<releaseYear>`).
- List entries are `<item>`. A list whose name ends in `s` names its entries in the singular instead: `details` (422 field errors)
  gives `<detail>`, `genres` (TMDB data) gives `<genre>`. The exception is `data` (list pages), which gives `<item>`;
  `cast` and `latest` end in other letters, so they give `<item>` too.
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

**Pitfalls the tests cover for YAML and XML:** sixteen awkward titles (`yes`, `null`, `true`, `12:30`, `8.5`,
`~`, `0x1F`, `- dash`, `: colon`, `#hash`, quotes, accents, a line break, `1e3`) are stored, read back as JSON,
YAML and XML, and compared. YAML gives back exactly the same text as JSON; XML does too.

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

YAML request bodies are not supported: **415**.

## How it is verified

```
php bin/db-reset.php
composer start
pip install -r tests/requirements.txt
python tests/format_matrix.py
```

The script writes `docs/evidence/format_matrix.md` (one line per case) and
`docs/evidence/format_matrix_responses.jsonl` (every response: status, Content-Type, body). It checks:

| Check | What it proves |
|---|---|
| Same status in JSON, XML and YAML | negotiation never changes the outcome |
| `Content-Type` is the requested format | the header matches the body |
| `Vary: Accept` and `X-Request-Id` on every response | caches and logs work for all formats |
| XML and YAML decode and carry the same data as JSON | no data lost or changed (ids, tokens, timestamps and request ids are ignored: they are unique per request) |
| The JSON body matches the schema in `docs/openapi.yaml` | the contract is true; XML and YAML hold the same data, so they match it too |
| `docs/openapi.yaml` declares that format for that route and status | the docs say what really happens (every response lists JSON, XML and YAML except 406: JSON only) |
| A request body as JSON and as XML gives the same result; as YAML gives **415** | input formats work as listed |
| Every `Accept` and `Content-Type` rule in the tables above | the rules are real |
| The XML body rules (flat fields, `nil`, numbers, nested, repeated, broken, `DOCTYPE`, 64 KB) | the XML section above is real |
