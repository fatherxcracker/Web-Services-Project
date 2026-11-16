#!/usr/bin/env python3
# Representation matrix (issue #78): every route, in JSON, XML and YAML, for success AND error.
#
#   pip install -r tests/requirements.txt          (once)
#   php bin/db-reset.php                           (a fresh database)
#   composer start                                 (in another terminal)
#   python tests/format_matrix.py                  (or: --base http://localhost:8081 --spec docs/openapi.yaml)
#
# For every case it sends the SAME request three times (Accept: json / xml / yaml) and records the status,
# Content-Type and body. Then it checks:
#   1. the status is the expected one, and the same for all three formats
#   2. Content-Type is exactly the requested format (406 errors are always JSON), plus Vary: Accept and X-Request-Id
#   3. the XML and the YAML body decode, and carry the same data as the JSON body
#      (ignoring what is unique per request: ids of new rows, tokens, timestamps, request ids)
#   4. the JSON body matches the schema in docs/openapi.yaml (the same check as tests/contract_check.py);
#      since XML and YAML hold the same data, they match that schema too
#   5. docs/openapi.yaml DECLARES that format for that route and status (so the docs say what really happens)
# Then: request bodies (JSON and XML give the same result, YAML gives 415), the Accept rules and the
# Content-Type rules of docs/FORMATS.md.
#
# Output: a table on screen, docs/evidence/format_matrix.md (summary) and
# docs/evidence/format_matrix_responses.jsonl (every response: status, Content-Type, body).
# Exit code 0 = everything matches, 1 = something does not, 2 = the API is not running.
import argparse
import json
import os
import re
import secrets
import sys
import xml.etree.ElementTree as ET

import requests
import yaml
from openapi_core import OpenAPI
from openapi_core.contrib.requests import RequestsOpenAPIRequest, RequestsOpenAPIResponse

ap = argparse.ArgumentParser()
ap.add_argument('--base', default='http://localhost:8080')
ap.add_argument('--spec', default='docs/openapi.yaml')
ap.add_argument('--out', default='docs/evidence')
args = ap.parse_args()

B = args.base.rstrip('/')
SPEC = yaml.safe_load(open(args.spec, encoding='utf-8'))
API = OpenAPI.from_file_path(args.spec)

FORMATS = [('json', 'application/json'), ('xml', 'application/xml'), ('yaml', 'application/yaml')]
# unique per request or per new row: never compared between formats
VOLATILE = {'requestId', 'token', 'expiresAt', 'createdAt', 'updatedAt'}

rows = []       # one per case, for the report
raw = []        # every response, for the .jsonl
failures = []   # (case, what)


# ---------------------------------------------------------------------------------------
# HTTP
# ---------------------------------------------------------------------------------------
def send(method, path, token=None, accept='application/json', body=None, ctype='application/json'):
    """body: dict (sent as JSON), str/bytes (sent as is) or None."""
    headers = {}
    if accept is not None:
        headers['Accept'] = accept
    if token:
        headers['Authorization'] = 'Bearer ' + token
    data = None
    if body is not None:
        data = json.dumps(body) if isinstance(body, (dict, list)) else body
        if ctype:
            headers['Content-Type'] = ctype
    req = requests.Request(method, B + path, headers=headers, data=data).prepare()
    return requests.Session().send(req, timeout=15), req


def api_json(method, path, token=None, body=None, expect=None):
    """Plain JSON call for setting up and cleaning up test data."""
    r, _ = send(method, path, token, body=body)
    if expect and r.status_code != expect:
        sys.exit(f'setup failed: {method} {path} -> {r.status_code} {r.text[:200]}')
    return r


def login(email, pw):
    return api_json('POST', '/v1/auth/login', body={'email': email, 'password': pw}, expect=200).json()['token']


try:
    requests.get(B + '/v1/movies/1', timeout=5)
except requests.ConnectionError:
    sys.exit(f'The API is not running at {B}. Start it with: composer start')

rita, pat, sam, admin = (login(e + '@example.com', e + '-demo-2026') for e in ('rita', 'pat', 'sam', 'admin'))


def mk_movie():
    return api_json('POST', '/v1/movies', rita, {'title': 'Matrix ' + secrets.token_hex(3), 'type': 'movie', 'releaseYear': 2001}, 201).json()['id']


def rm_movie(mid):          # also removes its reviews and watchlist entries
    api_json('DELETE', f'/v1/movies/{mid}', admin)


# ---------------------------------------------------------------------------------------
# decoding and comparing
# ---------------------------------------------------------------------------------------
def item_name(list_name):
    """The element name src/Http/XmlEncoder.php gives the entries of a list: 'genres' -> 'genre', 'details' -> 'detail'; 'data', 'cast', 'latest' -> 'item'."""
    if list_name != 'data' and len(list_name) > 1 and list_name.endswith('s'):
        return list_name[:-1]
    return 'item'


def decode_xml(text):
    root = ET.fromstring(text)
    if root.tag != 'response':
        raise ValueError(f'root element is <{root.tag}>, not <response>')

    def walk(el):
        if el.get('nil') == 'true':
            return None
        kids = list(el)
        if not kids:
            return el.text or ''
        if all(k.tag == item_name(el.tag) for k in kids):
            return [walk(k) for k in kids]
        return {k.tag: walk(k) for k in kids}
    return walk(root)


def decode(fmt, text):
    if fmt == 'json':
        return json.loads(text)
    if fmt == 'xml':
        return decode_xml(text)
    return yaml.safe_load(text)


def strip(obj, extra=()):
    drop = VOLATILE | set(extra)
    if isinstance(obj, dict):
        return {k: strip(v, extra) for k, v in obj.items() if k not in drop}
    if isinstance(obj, list):
        return [strip(v, extra) for v in obj]
    return obj


def diff_xml(j, x, path='$'):
    """XML has no types: every leaf is text. Returns the first difference, or None."""
    if isinstance(j, dict):
        if not isinstance(x, dict):
            return f'{path}: JSON has an object, XML has {x!r}'
        if set(j) != set(x):
            return f'{path}: keys differ: JSON {sorted(j)} / XML {sorted(x)}'
        for k in j:
            d = diff_xml(j[k], x[k], f'{path}.{k}')
            if d:
                return d
        return None
    if isinstance(j, list):
        if j == [] and x in ('', [], None):
            return None
        if not isinstance(x, list) or len(x) != len(j):
            return f'{path}: JSON list of {len(j)}, XML has {x!r}'
        for i, (a, b) in enumerate(zip(j, x)):
            d = diff_xml(a, b, f'{path}[{i}]')
            if d:
                return d
        return None
    if j is None:
        return None if x is None else f'{path}: JSON null, XML {x!r}'
    if isinstance(j, bool):
        return None if x == ('true' if j else 'false') else f'{path}: JSON {j}, XML {x!r}'
    if isinstance(j, (int, float)):
        try:
            return None if float(x) == float(j) else f'{path}: JSON {j}, XML {x!r}'
        except (TypeError, ValueError):
            return f'{path}: JSON {j}, XML {x!r}'
    return None if x == j else f'{path}: JSON {j!r}, XML {x!r}'


def declared(route, method, status):
    """The media types docs/openapi.yaml lists for this route, method and status (None = status not documented)."""
    op = SPEC['paths'].get(route, {}).get(method.lower())
    if not op:
        return None
    r = op['responses'].get(str(status))
    if r is None:
        return None
    if '$ref' in r:
        r = SPEC['components']['responses'][r['$ref'].split('/')[-1]]
    return set((r.get('content') or {}).keys())


# ---------------------------------------------------------------------------------------
# one case = one request, three formats
# ---------------------------------------------------------------------------------------
def case(label, route, expect, make, volatile=(), cleanup=None, group='success'):
    """make(fmt) -> dict(method, path, token?, body?, ctype?); it may create fresh data."""
    problems = []
    out = {}
    method = None
    for fmt, accept in FORMATS:
        spec = make(fmt)
        method = spec['method']
        r, req = send(spec['method'], spec['path'], spec.get('token'), accept, spec.get('body'), spec.get('ctype', 'application/json'))
        out[fmt] = (r, req, spec)
        raw.append({'case': label, 'format': fmt, 'method': spec['method'], 'path': spec['path'], 'accept': accept,
                    'status': r.status_code, 'contentType': r.headers.get('Content-Type'), 'body': r.text})
        if cleanup:
            cleanup(spec, r)

    notes = {}
    for fmt, accept in FORMATS:
        r, req, spec = out[fmt]
        want_ct = 'application/json' if expect == 406 else accept
        ct = (r.headers.get('Content-Type') or '').split(';')[0].strip()
        notes[fmt] = ct or '(no body)'
        if r.status_code != expect:
            problems.append(f'{fmt}: status {r.status_code}, expected {expect}')
            continue
        if 'Accept' not in r.headers.get('Vary', ''):
            problems.append(f'{fmt}: no "Vary: Accept"')
        if not r.headers.get('X-Request-Id'):
            problems.append(f'{fmt}: no X-Request-Id')
        if expect == 204:
            if r.content:
                problems.append(f'{fmt}: a 204 must have an empty body')
            continue
        if ct != want_ct:
            problems.append(f'{fmt}: Content-Type {ct!r}, expected {want_ct!r}')
        types = declared(route, method, expect)
        if types is None:
            problems.append(f'openapi: {method} {route} has no {expect} response')
        elif want_ct not in types:
            problems.append(f'openapi: {method} {route} {expect} does not declare {want_ct}')
    notes_ok = not problems

    # decoded data, JSON first
    data = {}
    for fmt, accept in FORMATS:
        r = out[fmt][0]
        if r.status_code != expect or expect == 204:
            continue
        try:
            data[fmt] = decode(fmt, r.text)
        except Exception as e:
            problems.append(f'{fmt}: body does not parse ({str(e)[:80]})')
        if fmt != 'json' and fmt in data and isinstance(data[fmt], dict) and 'error' in data[fmt]:
            rid = str((data[fmt]['error'] or {}).get('requestId'))
            if rid != r.headers.get('X-Request-Id'):
                problems.append(f'{fmt}: error.requestId differs from the X-Request-Id header')
    if 'json' in data:
        j = strip(data['json'], volatile)
        if 'xml' in data:
            d = diff_xml(j, strip(data['xml'], volatile))
            if d:
                problems.append('xml != json at ' + d)
        if 'yaml' in data and strip(data['yaml'], volatile) != j:
            problems.append('yaml != json')
        # the JSON body against the schema in docs/openapi.yaml
        r, req, _ = out['json']
        try:
            API.validate_response(RequestsOpenAPIRequest(req), RequestsOpenAPIResponse(r))
        except Exception as e:
            problems.append('openapi schema: ' + type(e).__name__ + ': ' + (str(getattr(e, '__cause__', '') or e)).split('\n')[0][:120])

    rows.append({'group': group, 'label': label, 'method': method, 'route': route, 'status': expect, 'cts': notes,
                 'ok': not problems, 'problems': problems})
    tag = 'OK  ' if not problems else 'FAIL'
    print(f'{tag} {expect} {method:6} {route:38} {label}' + ('' if not problems else '\n       <- ' + '\n       <- '.join(problems)))
    return out


def xml_body(d):
    parts = []
    for k, v in d.items():
        if v is None:
            parts.append(f'<{k} nil="true"/>')
        else:
            t = str(v).replace('&', '&amp;').replace('<', '&lt;')
            parts.append(f'<{k}>{t}</{k}>')
    return '<request>' + ''.join(parts) + '</request>'


def input_case(label, route, expect, make, volatile=(), cleanup=None):
    """A request BODY in JSON and in XML must give the same status and data; YAML must give 415."""
    problems = []
    got = {}
    for fmt, ctype in [('json', 'application/json'), ('xml', 'application/xml'), ('yaml', 'application/yaml')]:
        spec = make(fmt)
        body = spec['body']
        if fmt == 'xml':
            body = xml_body(body)
        elif fmt == 'yaml':
            body = '\n'.join(f'{k}: {json.dumps(v)}' for k, v in body.items())
        r, req = send(spec['method'], spec['path'], spec.get('token'), 'application/json', body, ctype)
        got[fmt] = r
        raw.append({'case': 'input: ' + label, 'format': fmt + ' body', 'method': spec['method'], 'path': spec['path'], 'accept': 'application/json',
                    'status': r.status_code, 'contentType': r.headers.get('Content-Type'), 'body': r.text})
        if cleanup and r.status_code < 300:
            cleanup(spec, r)
    for fmt in ('json', 'xml'):
        if got[fmt].status_code != expect:
            problems.append(f'{fmt} body: status {got[fmt].status_code}, expected {expect}')
    if got['yaml'].status_code != 415:
        problems.append(f'yaml body: status {got["yaml"].status_code}, expected 415')
    elif got['yaml'].json().get('error', {}).get('code') != 'UNSUPPORTED_MEDIA_TYPE':
        problems.append('yaml body: error code is not UNSUPPORTED_MEDIA_TYPE')
    if not problems and expect != 204:
        a, b = strip(got['json'].json(), volatile), strip(got['xml'].json(), volatile)
        if a != b:
            problems.append(f'XML body gave different data than the JSON body: {json.dumps(a)[:100]} / {json.dumps(b)[:100]}')
    rows.append({'group': 'input', 'label': label, 'method': make('json')['method'] if False else '', 'route': route, 'status': expect,
                 'cts': {}, 'ok': not problems, 'problems': problems})
    print(('OK  ' if not problems else 'FAIL') + f' {expect} in     {route:38} {label}' + ('' if not problems else '\n       <- ' + '\n       <- '.join(problems)))


# ---------------------------------------------------------------------------------------
# shared data
# ---------------------------------------------------------------------------------------
MID = mk_movie()                                                        # a movie to read, edit and attack
REV = api_json('POST', f'/v1/movies/{MID}/reviews', pat, {'rating': 7, 'body': 'Matrix review'}, 201).json()['id']
api_json('POST', '/v1/me/watchlist', pat, {'movieId': MID, 'status': 'planned'}, 201)
ghost = 'ghost-' + secrets.token_hex(4) + '@example.com'
newmovie = lambda: {'title': 'Matrix ' + secrets.token_hex(3), 'type': 'movie', 'releaseYear': 2002, 'genre': 'Drama'}
ID = {'id', 'movieId', 'reviewId'}
LINKS = {'links', 'location'}

try:
    print('\n== reads: success ==')
    case('list', '/v1/movies', 200, lambda f: dict(method='GET', path='/v1/movies?limit=2&sort=rating&order=desc'))
    case('item', '/v1/movies/{id}', 200, lambda f: dict(method='GET', path='/v1/movies/1'))
    case('details (composite)', '/v1/movies/{id}/details', 200, lambda f: dict(method='GET', path='/v1/movies/1/details'),
         volatile={'voteAverage', 'voteCount'})   # live TMDB numbers can change between the three requests
    case('reviews list', '/v1/movies/{id}/reviews', 200, lambda f: dict(method='GET', path='/v1/movies/1/reviews?limit=2'))
    case('review item', '/v1/reviews/{reviewId}', 200, lambda f: dict(method='GET', path=f'/v1/reviews/{REV}'))
    case('me', '/v1/auth/me', 200, lambda f: dict(method='GET', path='/v1/auth/me', token=pat))
    case('watchlist (users)', '/v1/users/{userId}/watchlist', 200, lambda f: dict(method='GET', path='/v1/users/2/watchlist', token=pat))
    case('watchlist (me)', '/v1/me/watchlist', 200, lambda f: dict(method='GET', path='/v1/me/watchlist', token=pat))
    case('watchlist item (users)', '/v1/users/{userId}/watchlist/{movieId}', 200, lambda f: dict(method='GET', path=f'/v1/users/2/watchlist/{MID}', token=pat))
    case('watchlist item (me)', '/v1/me/watchlist/{movieId}', 200, lambda f: dict(method='GET', path=f'/v1/me/watchlist/{MID}', token=pat))

    print('\n== writes: success ==')
    case('register', '/v1/auth/register', 201, lambda f: dict(method='POST', path='/v1/auth/register', body={
        'username': 'm_' + secrets.token_hex(4), 'email': secrets.token_hex(4) + '@example.com', 'password': 'long-enough-pw'}),
        volatile={'id', 'username', 'email'})
    case('login', '/v1/auth/login', 200, lambda f: dict(method='POST', path='/v1/auth/login', body={'email': 'sam@example.com', 'password': 'sam-demo-2026'}))
    case('logout', '/v1/auth/logout', 204, lambda f: dict(method='POST', path='/v1/auth/logout', token=login('sam@example.com', 'sam-demo-2026')))
    case('movie create', '/v1/movies', 201, lambda f: dict(method='POST', path='/v1/movies', token=rita, body=newmovie()),
         volatile={'id', 'title'}, cleanup=lambda s, r: r.status_code == 201 and rm_movie(r.json().get('id') if r.headers['Content-Type'].startswith('application/json') else 0))
    case('movie update', '/v1/movies/{id}', 200, lambda f: dict(method='PUT', path=f'/v1/movies/{MID}', token=rita,
         body={'title': 'Matrix edited', 'type': 'movie', 'releaseYear': 2003, 'genre': 'Drama'}))
    tmp = {}
    case('movie delete', '/v1/movies/{id}', 204, lambda f: dict(method='DELETE', path=f'/v1/movies/{tmp.setdefault(f, mk_movie())}', token=admin))
    rtmp = {}

    def fresh_review(f):
        m = mk_movie(); rtmp[f] = m
        return m
    case('review create', '/v1/movies/{id}/reviews', 201, lambda f: dict(method='POST', path=f'/v1/movies/{fresh_review(f)}/reviews', token=pat,
         body={'rating': 8, 'body': 'Matrix review'}), volatile=ID | {'userId'} | LINKS,
         cleanup=lambda s, r: rm_movie(int(s['path'].split('/')[3])))
    case('review update', '/v1/reviews/{reviewId}', 200, lambda f: dict(method='PUT', path=f'/v1/reviews/{REV}', token=pat, body={'rating': 9, 'body': 'Matrix edited'}))
    revs = {}

    def fresh_rev(f):
        m = mk_movie()
        revs[f] = api_json('POST', f'/v1/movies/{m}/reviews', pat, {'rating': 5, 'body': 'tmp'}, 201).json()['id']
        return revs[f]
    case('review delete', '/v1/reviews/{reviewId}', 204, lambda f: dict(method='DELETE', path=f'/v1/reviews/{fresh_rev(f)}', token=pat))
    wl = {}

    def fresh_wl(f):
        wl[f] = mk_movie()
        return wl[f]
    case('watchlist add (me)', '/v1/me/watchlist', 201, lambda f: dict(method='POST', path='/v1/me/watchlist', token=pat, body={'movieId': fresh_wl(f), 'status': 'planned'}),
         volatile=ID | LINKS | {'title', 'releaseYear'}, cleanup=lambda s, r: rm_movie(s['body']['movieId']))
    case('watchlist add (users)', '/v1/users/{userId}/watchlist', 201, lambda f: dict(method='POST', path='/v1/users/2/watchlist', token=pat, body={'movieId': fresh_wl(f), 'status': 'planned'}),
         volatile=ID | LINKS | {'title', 'releaseYear'}, cleanup=lambda s, r: rm_movie(s['body']['movieId']))
    case('watchlist update (me)', '/v1/me/watchlist/{movieId}', 200, lambda f: dict(method='PUT', path=f'/v1/me/watchlist/{MID}', token=pat, body={'status': 'watching'}))
    case('watchlist update (users)', '/v1/users/{userId}/watchlist/{movieId}', 200, lambda f: dict(method='PUT', path=f'/v1/users/2/watchlist/{MID}', token=pat, body={'status': 'watched'}))

    def fresh_item(f):
        m = mk_movie(); wl[f] = m
        api_json('POST', '/v1/me/watchlist', pat, {'movieId': m, 'status': 'planned'}, 201)
        return m
    case('watchlist remove (me)', '/v1/me/watchlist/{movieId}', 204, lambda f: dict(method='DELETE', path=f'/v1/me/watchlist/{fresh_item(f)}', token=pat),
         cleanup=lambda s, r: rm_movie(int(s['path'].split('/')[-1])))
    case('watchlist remove (users)', '/v1/users/{userId}/watchlist/{movieId}', 204, lambda f: dict(method='DELETE', path=f'/v1/users/2/watchlist/{fresh_item(f)}', token=pat),
         cleanup=lambda s, r: rm_movie(int(s['path'].split('/')[-1])))

    print('\n== errors ==')
    E = 'error'
    case('400 broken JSON', '/v1/movies', 400, lambda f: dict(method='POST', path='/v1/movies', token=rita, body='{broken'), group=E)
    case('401 no token', '/v1/auth/me', 401, lambda f: dict(method='GET', path='/v1/auth/me'), group=E)
    case('401 wrong password', '/v1/auth/login', 401, lambda f: dict(method='POST', path='/v1/auth/login', body={'email': ghost, 'password': 'wrong-password'}), group=E)
    case('403 normal user adds a movie', '/v1/movies', 403, lambda f: dict(method='POST', path='/v1/movies', token=pat, body=newmovie()), group=E)
    case('403 other user\'s review', '/v1/reviews/{reviewId}', 403, lambda f: dict(method='PUT', path=f'/v1/reviews/{REV}', token=sam, body={'rating': 1, 'body': 'x'}), group=E)
    case('403 other user\'s watchlist', '/v1/users/{userId}/watchlist', 403, lambda f: dict(method='GET', path='/v1/users/3/watchlist', token=pat), group=E)
    case('404 movie', '/v1/movies/{id}', 404, lambda f: dict(method='GET', path='/v1/movies/99999'), group=E)
    case('404 details', '/v1/movies/{id}/details', 404, lambda f: dict(method='GET', path='/v1/movies/99999/details'), group=E)
    case('404 review', '/v1/reviews/{reviewId}', 404, lambda f: dict(method='GET', path='/v1/reviews/99999'), group=E)
    case('404 watchlist item', '/v1/me/watchlist/{movieId}', 404, lambda f: dict(method='GET', path='/v1/me/watchlist/99999', token=pat), group=E)
    case('409 review twice', '/v1/movies/{id}/reviews', 409, lambda f: dict(method='POST', path=f'/v1/movies/{MID}/reviews', token=pat, body={'rating': 8, 'body': 'again'}), group=E)
    case('409 on the watchlist twice', '/v1/me/watchlist', 409, lambda f: dict(method='POST', path='/v1/me/watchlist', token=pat, body={'movieId': MID}), group=E)
    case('409 register duplicate', '/v1/auth/register', 409, lambda f: dict(method='POST', path='/v1/auth/register', body={'username': 'new_one_x', 'email': 'rita@example.com', 'password': 'long-enough-pw'}), group=E)
    case('415 wrong Content-Type', '/v1/movies', 415, lambda f: dict(method='POST', path='/v1/movies', token=rita, body='title: x', ctype='application/yaml'), group=E)
    case('422 invalid movie', '/v1/movies', 422, lambda f: dict(method='POST', path='/v1/movies', token=rita, body={'title': '', 'type': 'film'}), group=E)
    case('422 invalid query', '/v1/movies', 422, lambda f: dict(method='GET', path='/v1/movies?sort=director'), group=E)
    case('422 invalid register', '/v1/auth/register', 422, lambda f: dict(method='POST', path='/v1/auth/register', body={'username': 'a b', 'email': 'x', 'password': 'short'}), group=E)
    for _ in range(2):   # 5 failed logins in total for the ghost email (3 above + 2 here)
        api_json('POST', '/v1/auth/login', body={'email': ghost, 'password': 'wrong-password'})
    r429 = case('429 too many logins', '/v1/auth/login', 429, lambda f: dict(method='POST', path='/v1/auth/login', body={'email': ghost, 'password': 'wrong-password'}), group=E)
    if any(not o[0].headers.get('Retry-After', '').isdigit() for o in r429.values()):
        failures.append(('429', 'Retry-After missing'))
        print('FAIL 429: Retry-After is missing')
    for fmt, o in r429.items():
        pass
    # 406: nothing the client accepts, so the answer is JSON
    (lambda: None)()
    out406 = []
    for acc in ('text/csv', 'application/xml;q=0, text/csv'):
        r, _ = send('GET', '/v1/movies/1', accept=acc)
        ok = r.status_code == 406 and r.headers.get('Content-Type', '').startswith('application/json') and r.json()['error']['code'] == 'NOT_ACCEPTABLE'
        out406.append(ok)
        raw.append({'case': '406', 'format': 'json', 'method': 'GET', 'path': '/v1/movies/1', 'accept': acc, 'status': r.status_code, 'contentType': r.headers.get('Content-Type'), 'body': r.text})
        rows.append({'group': 'error', 'label': f'406 Accept: {acc}', 'method': 'GET', 'route': '/v1/movies/{id}', 'status': 406, 'cts': {'json': 'application/json'}, 'ok': ok,
                     'problems': [] if ok else [f'got {r.status_code} {r.headers.get("Content-Type")}']})
        print(('OK  ' if ok else 'FAIL') + f' 406 GET    /v1/movies/{{id}}                      Accept: {acc}')

    print('\n== request bodies: JSON and XML give the same result, YAML gives 415 ==')
    inputs = []

    def reg(f): return dict(method='POST', path='/v1/auth/register', body={'username': 'i_' + secrets.token_hex(4), 'email': secrets.token_hex(4) + '@example.com', 'password': 'long-enough-pw'})
    input_case('register', '/v1/auth/register', 201, reg, volatile={'id', 'username', 'email'})
    input_case('login', '/v1/auth/login', 200, lambda f: dict(method='POST', path='/v1/auth/login', body={'email': 'sam@example.com', 'password': 'sam-demo-2026'}))
    input_case('movie create', '/v1/movies', 201, lambda f: dict(method='POST', path='/v1/movies', token=rita, body=newmovie()), volatile={'id', 'title'},
               cleanup=lambda s, r: rm_movie(r.json()['id']))
    input_case('movie update', '/v1/movies/{id}', 200, lambda f: dict(method='PUT', path=f'/v1/movies/{MID}', token=rita, body={'title': 'Matrix edited', 'type': 'movie', 'releaseYear': 2003}))

    def rv(f):
        return dict(method='POST', path=f'/v1/movies/{mk_movie()}/reviews', token=pat, body={'rating': 8, 'body': 'Matrix review'})
    input_case('review create', '/v1/movies/{id}/reviews', 201, rv, volatile=ID | {'userId'} | LINKS, cleanup=lambda s, r: rm_movie(int(s['path'].split('/')[3])))
    input_case('review update', '/v1/reviews/{reviewId}', 200, lambda f: dict(method='PUT', path=f'/v1/reviews/{REV}', token=pat, body={'rating': 6, 'body': 'Matrix edited'}))

    def wadd(f):
        return dict(method='POST', path='/v1/me/watchlist', token=pat, body={'movieId': mk_movie(), 'status': 'planned'})
    input_case('watchlist add (me)', '/v1/me/watchlist', 201, wadd, volatile=ID | LINKS | {'title', 'releaseYear'}, cleanup=lambda s, r: rm_movie(s['body']['movieId']))
    input_case('watchlist add (users)', '/v1/users/{userId}/watchlist', 201, lambda f: dict(method='POST', path='/v1/users/2/watchlist', token=pat, body={'movieId': mk_movie(), 'status': 'planned'}),
               volatile=ID | LINKS | {'title', 'releaseYear'}, cleanup=lambda s, r: rm_movie(s['body']['movieId']))
    input_case('watchlist update (me)', '/v1/me/watchlist/{movieId}', 200, lambda f: dict(method='PUT', path=f'/v1/me/watchlist/{MID}', token=pat, body={'status': 'watching'}))
    input_case('watchlist update (users)', '/v1/users/{userId}/watchlist/{movieId}', 200, lambda f: dict(method='PUT', path=f'/v1/users/2/watchlist/{MID}', token=pat, body={'status': 'watched'}))

    print('\n== Accept header rules (docs/FORMATS.md) ==')
    accept_rules = [
        (None, 'application/json'), ('application/json', 'application/json'), ('application/xml', 'application/xml'), ('text/xml', 'application/xml'),
        ('application/yaml', 'application/yaml'), ('text/yaml', 'application/yaml'), ('application/x-yaml', 'application/yaml'),
        ('*/*', 'application/json'), ('application/*', 'application/json'),
        ('text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'application/json'),
        ('application/json;q=0.5, application/yaml', 'application/yaml'), ('application/json;q=0, application/xml', 'application/xml'),
    ]
    for acc, want in accept_rules:
        r, _ = send('GET', '/v1/movies/1', accept=acc)
        got = (r.headers.get('Content-Type') or '').split(';')[0]
        ok = r.status_code == 200 and got == want
        raw.append({'case': 'accept rule', 'format': '-', 'method': 'GET', 'path': '/v1/movies/1', 'accept': acc, 'status': r.status_code, 'contentType': r.headers.get('Content-Type'), 'body': r.text[:300]})
        rows.append({'group': 'accept', 'label': f'Accept: {acc}', 'method': 'GET', 'route': '/v1/movies/{id}', 'status': 200, 'cts': {'got': got}, 'ok': ok,
                     'problems': [] if ok else [f'got {r.status_code} {got}, expected {want}']})
        print(('OK  ' if ok else 'FAIL') + f' {r.status_code} Accept: {acc!s:62} -> {got}')

    print('\n== Content-Type rules for request bodies (docs/FORMATS.md) ==')
    body = '{"title":"","type":"film"}'
    xmlb = '<request><title></title><type>film</type></request>'
    ct_rules = [
        ('application/json', body, 422), ('application/json; charset=utf-8', body, 422), ('application/xml', xmlb, 422), ('text/xml', xmlb, 422),
        ('application/yaml', 'title: x', 415), ('text/plain', body, 415), (None, body, 415),
    ]
    for ct, b, want in ct_rules:
        r, _ = send('POST', '/v1/movies', rita, 'application/json', b, ct)
        ok = r.status_code == want
        raw.append({'case': 'content-type rule', 'format': '-', 'method': 'POST', 'path': '/v1/movies', 'accept': 'application/json', 'status': r.status_code, 'contentType': ct, 'body': r.text[:300]})
        rows.append({'group': 'content-type', 'label': f'Content-Type: {ct}', 'method': 'POST', 'route': '/v1/movies', 'status': want, 'cts': {}, 'ok': ok,
                     'problems': [] if ok else [f'got {r.status_code}, expected {want}']})
        print(('OK  ' if ok else 'FAIL') + f' {r.status_code} Content-Type: {ct!s:34} -> expected {want}')
    r, _ = send('GET', '/v1/movies/1', accept='application/json', body='ignored', ctype='text/plain')
    ok = r.status_code == 200
    rows.append({'group': 'content-type', 'label': 'GET with a Content-Type is not checked', 'method': 'GET', 'route': '/v1/movies/{id}', 'status': 200, 'cts': {}, 'ok': ok, 'problems': [] if ok else [str(r.status_code)]})
    print(('OK  ' if ok else 'FAIL') + f' {r.status_code} GET with Content-Type text/plain is not checked')

    print('\n== XML request body rules (docs/FORMATS.md) ==')
    def xml_rule(label, xml, want, check=None):
        r, _ = send('POST', '/v1/movies', rita, 'application/json', xml, 'application/xml')
        ok = r.status_code == want
        note = []
        if r.status_code == 201:
            got = api_json('GET', f"/v1/movies/{r.json()['id']}").json()
            if check and not check(got):
                ok = False; note.append('saved data is not what the rule says')
            rm_movie(r.json()['id'])
        raw.append({'case': 'xml body rule', 'format': 'xml body', 'method': 'POST', 'path': '/v1/movies', 'accept': 'application/json', 'status': r.status_code,
                    'contentType': 'application/xml', 'body': r.text[:300]})
        rows.append({'group': 'xml-rules', 'label': label, 'method': 'POST', 'route': '/v1/movies', 'status': want, 'cts': {}, 'ok': ok,
                     'problems': [] if ok else [f'got {r.status_code}, expected {want}'] + note})
        print(('OK  ' if ok else 'FAIL') + f' {r.status_code} {label}' + ('' if ok else f'  (expected {want}) {note}'))
    xml_rule('flat fields, nil="true" is null', '<request><title>Plain</title><type>movie</type><posterUrl nil="true"/></request>', 201,
             lambda g: g['title'] == 'Plain' and g['posterUrl'] is None)
    xml_rule('title "1984" stays text, releaseYear becomes a number', '<request><title>1984</title><type>movie</type><releaseYear>1984</releaseYear></request>', 201,
             lambda g: g['title'] == '1984' and g['releaseYear'] == 1984)
    xml_rule('any root name works', '<movie><title>Root</title><type>movie</type></movie>', 201, lambda g: g['title'] == 'Root')
    xml_rule('releaseYear "abc" gives the normal 422', '<request><title>x</title><type>movie</type><releaseYear>abc</releaseYear></request>', 422)
    xml_rule('nested fields: 400', '<request><title><b>x</b></title><type>movie</type></request>', 400)
    xml_rule('repeated fields: 400', '<request><title>a</title><title>b</title><type>movie</type></request>', 400)
    xml_rule('broken XML: 400', '<request><title>x</title', 400)
    xml_rule('DOCTYPE / entity (XXE): 400', '<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><request><title>&x;</title><type>movie</type></request>', 400)
    xml_rule('more than 64 KB: 400', '<request><title>' + 'a' * 70000 + '</title><type>movie</type></request>', 400)

    print('\n== tricky text: YAML and XML must give back exactly what JSON gives ==')
    tricky = ['yes', 'null', 'true', '12:30', '8.5', '~', '0x1F', '- dash', ': colon', '#hash', '"quoted"', "it's", 'é à ü', 'line\nbreak', 'two  spaces', '1e3']
    probs = []
    for t in tricky:
        mid = api_json('POST', '/v1/movies', rita, {'title': t, 'type': 'movie', 'synopsis': t}, 201).json()['id']
        got = {}
        for fmt, accept in FORMATS:
            r, _ = send('GET', f'/v1/movies/{mid}', accept=accept)
            raw.append({'case': 'tricky text', 'format': fmt, 'method': 'GET', 'path': f'/v1/movies/{mid}', 'accept': accept, 'status': r.status_code,
                        'contentType': r.headers.get('Content-Type'), 'body': r.text})
            got[fmt] = decode(fmt, r.text)
        if got['json']['title'] != t:
            probs.append(f'JSON changed {t!r}')
        if got['yaml'] != got['json']:
            probs.append(f'YAML gives {got["yaml"]["title"]!r} for {t!r}')
        d = diff_xml(got['json'], got['xml'])
        if d and t.strip() == t:
            probs.append(f'XML for {t!r}: {d}')
        rm_movie(mid)
    ok = not probs
    rows.append({'group': 'tricky', 'label': f'{len(tricky)} awkward titles ({", ".join(repr(x) for x in tricky[:6])}, ...)', 'method': 'GET', 'route': '/v1/movies/{id}', 'status': 200,
                 'cts': {}, 'ok': ok, 'problems': probs})
    print(('OK  ' if ok else 'FAIL') + f' {len(tricky)} awkward titles round-trip in YAML and XML' + ('' if ok else '\n       <- ' + '\n       <- '.join(probs)))
finally:
    rm_movie(MID)

# ---------------------------------------------------------------------------------------
# report
# ---------------------------------------------------------------------------------------
bad = [r for r in rows if not r['ok']]
total = len(rows)
print(f'\n{total - len(bad)} of {total} checks pass, {len(bad)} do not')

os.makedirs(args.out, exist_ok=True)
with open(os.path.join(args.out, 'format_matrix_responses.jsonl'), 'w', encoding='utf-8') as f:
    for item in raw:
        f.write(json.dumps(item, ensure_ascii=False) + '\n')

by = {}
for r in rows:
    by.setdefault(r['group'], []).append(r)
names = {'success': 'Success responses (every route, three formats)', 'error': 'Error responses',
         'input': 'Request bodies (JSON and XML equal, YAML gives 415)', 'accept': 'Accept header rules', 'content-type': 'Content-Type rules',
         'xml-rules': 'XML request body rules', 'tricky': 'Awkward text (YAML quoting, XML escaping)'}
with open(os.path.join(args.out, 'format_matrix.md'), 'w', encoding='utf-8') as f:
    f.write('# Representation matrix (generated by tests/format_matrix.py)\n\n')
    f.write(f'Run against `{B}` with `{args.spec}`. **{total - len(bad)} of {total} checks pass.**\n')
    f.write('Every response (status, Content-Type, body) is in `format_matrix_responses.jsonl`.\n\n')
    for g in ('success', 'error'):
        f.write(f'## {names[g]}\n\n| Case | Method | Route | Status | JSON | XML | YAML | Result |\n|---|---|---|---|---|---|---|---|\n')
        for r in by.get(g, []):
            c = r['cts']
            f.write(f"| {r['label']} | {r['method']} | `{r['route']}` | {r['status']} | {c.get('json', '')} | {c.get('xml', '')} | {c.get('yaml', '')} | {'ok' if r['ok'] else 'FAIL: ' + '; '.join(r['problems'])} |\n")
        f.write('\n')
    for g in ('input', 'accept', 'content-type', 'xml-rules', 'tricky'):
        f.write(f'## {names[g]}\n\n| Case | Result |\n|---|---|\n')
        for r in by.get(g, []):
            f.write(f"| {r['label']} {'(`' + r['route'] + '`)' if g == 'input' else ''} | {'ok' if r['ok'] else 'FAIL: ' + '; '.join(r['problems'])} |\n")
        f.write('\n')
    f.write('"ok" in the tables means: the status is the expected one in all three formats; Content-Type is the requested format\n'
            '(406 errors are always JSON); `Vary: Accept` and `X-Request-Id` are present; XML and YAML carry the same data as JSON;\n'
            'the JSON body matches `docs/openapi.yaml`; and `docs/openapi.yaml` declares that format for that route and status.\n')
print(f'Wrote {args.out}/format_matrix.md and {args.out}/format_matrix_responses.jsonl')
sys.exit(1 if bad else 0)
