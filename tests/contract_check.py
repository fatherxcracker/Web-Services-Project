# Contract check: sends real requests to the running API and checks every response
# (status code, headers and JSON body) against docs/openapi.yaml.
#
#   pip install openapi-core requests            (once)
#   composer start                               (in another terminal; reseed the database first)
#   python tests/contract_check.py               (or: python tests/contract_check.py docs/openapi.yaml)
#
# Exit code 0 = every response matches the contract, 1 = at least one does not.
# It logs in with the demo accounts, creates a test movie, review and watchlist item, then deletes them.
# It also makes 5 failed logins for sam@example.com (to test 429): sam is blocked for 15 minutes,
# or run "DELETE FROM login_attempts;" to unblock him.
import sys, requests
from openapi_core import OpenAPI
from openapi_core.contrib.requests import RequestsOpenAPIRequest, RequestsOpenAPIResponse

api = OpenAPI.from_file_path(sys.argv[1] if len(sys.argv) > 1 else 'docs/openapi.yaml')
B = 'http://localhost:8080'
ok = bad = 0

def call(label, method, path, token=None, json=None, data=None, headers=None, expect=None):
    global ok, bad
    h = {'Accept': 'application/json', **(headers or {})}
    if token: h['Authorization'] = 'Bearer ' + token
    req = requests.Request(method, B + path, headers=h, json=json, data=data).prepare()
    res = requests.Session().send(req)
    problems = []
    if expect and res.status_code != expect:
        problems.append(f'expected {expect}')
    try:
        api.validate_response(RequestsOpenAPIRequest(req), RequestsOpenAPIResponse(res))
    except Exception as e:
        problems.append(type(e).__name__ + ': ' + (str(getattr(e, '__cause__', '') or e)).split('\n')[0][:150])
    tag = 'OK  ' if not problems else 'FAIL'
    ok += not problems; bad += bool(problems)
    print(f'{tag} {res.status_code} {method:6} {path:42} {label}' + ('   <- ' + '; '.join(problems) if problems else ''))
    return res

def login(email, pw):
    return call('login ' + email, 'POST', '/v1/auth/login', json={'email': email, 'password': pw}, expect=200).json()['token']

try:
    requests.get(B + '/v1/movies/1', timeout=5)
except requests.ConnectionError:
    sys.exit(f'The API is not running at {B}. Start it with: composer start')

rita = login('rita@example.com', 'rita-demo-2026'); pat = login('pat@example.com', 'pat-demo-2026')
admin = login('admin@example.com', 'admin-demo-2026')

# auth
call('register', 'POST', '/v1/auth/register', json={'username': 'contract_user', 'email': 'c@example.com', 'password': 'long-enough-pw'}, expect=201)
call('register duplicate', 'POST', '/v1/auth/register', json={'username': 'contract_user', 'email': 'c@example.com', 'password': 'long-enough-pw'}, expect=409)
call('register invalid', 'POST', '/v1/auth/register', json={'username': 'a b', 'email': 'x', 'password': 'short'}, expect=422)
call('login wrong password', 'POST', '/v1/auth/login', json={'email': 'sam@example.com', 'password': 'nope'}, expect=401)
call('login missing fields', 'POST', '/v1/auth/login', json={}, expect=422)
call('login broken JSON', 'POST', '/v1/auth/login', data='{"email":', headers={'Content-Type': 'application/json'}, expect=400)
call('login text body', 'POST', '/v1/auth/login', data='x', headers={'Content-Type': 'text/plain'}, expect=415)
call('me', 'GET', '/v1/auth/me', token=pat, expect=200)
call('me no token', 'GET', '/v1/auth/me', expect=401)
for i in range(4): requests.post(B + '/v1/auth/login', json={'email': 'sam@example.com', 'password': 'nope'})
call('login rate limited', 'POST', '/v1/auth/login', json={'email': 'sam@example.com', 'password': 'nope'}, expect=429)

# movies
call('list', 'GET', '/v1/movies?genre=Crime&sort=rating&order=desc&limit=2', expect=200)
call('list bad sort', 'GET', '/v1/movies?sort=director', expect=422)
call('item', 'GET', '/v1/movies/1', expect=200)
call('item unknown', 'GET', '/v1/movies/9999', expect=404)
call('details', 'GET', '/v1/movies/1/details', expect=200)
call('create as guest', 'POST', '/v1/movies', json={'title': 'C', 'type': 'movie'}, expect=401)
call('create as pat', 'POST', '/v1/movies', token=pat, json={'title': 'C', 'type': 'movie'}, expect=403)
r = call('create as rita', 'POST', '/v1/movies', token=rita, json={'title': 'Contract', 'type': 'movie', 'releaseYear': 2001}, expect=201)
mid = r.json()['id']
call('create invalid', 'POST', '/v1/movies', token=rita, json={'title': '', 'type': 'film'}, expect=422)
call('update', 'PUT', f'/v1/movies/{mid}', token=rita, json={'title': 'Contract 2', 'type': 'movie'}, expect=200)
call('update unknown', 'PUT', '/v1/movies/9999', token=rita, json={'title': 'X', 'type': 'movie'}, expect=404)
call('delete as rita', 'DELETE', f'/v1/movies/{mid}', token=rita, expect=403)

# reviews
call('reviews list', 'GET', '/v1/movies/1/reviews?limit=2', expect=200)
r = call('review create', 'POST', f'/v1/movies/{mid}/reviews', token=pat, json={'rating': 8, 'body': 'ok', 'userId': 1}, expect=201)
rid = r.json()['id']
call('review duplicate', 'POST', f'/v1/movies/{mid}/reviews', token=pat, json={'rating': 8, 'body': 'ok'}, expect=409)
call('review guest', 'POST', f'/v1/movies/{mid}/reviews', json={'rating': 8, 'body': 'ok'}, expect=401)
call('review invalid', 'POST', f'/v1/movies/{mid}/reviews', token=rita, json={'rating': 42}, expect=422)
call('review get', 'GET', f'/v1/reviews/{rid}', expect=200)
call('review edit by rita', 'PUT', f'/v1/reviews/{rid}', token=rita, json={'rating': 1, 'body': 'x'}, expect=403)
call('review edit by pat', 'PUT', f'/v1/reviews/{rid}', token=pat, json={'rating': 9, 'body': 'better'}, expect=200)
call('review delete by admin', 'DELETE', f'/v1/reviews/{rid}', token=admin, expect=204)
call('review unknown', 'GET', '/v1/reviews/99999', expect=404)

# watchlist
call('watchlist own', 'GET', '/v1/users/1/watchlist', token=rita, expect=200)
call('watchlist other', 'GET', '/v1/users/1/watchlist', token=pat, expect=403)
call('watchlist guest', 'GET', '/v1/users/1/watchlist', expect=401)
call('me watchlist', 'GET', '/v1/me/watchlist', token=pat, expect=200)
call('me add', 'POST', '/v1/me/watchlist', token=pat, json={'movieId': mid}, expect=201)
call('me add again', 'POST', '/v1/me/watchlist', token=pat, json={'movieId': mid}, expect=409)
call('me add invalid', 'POST', '/v1/me/watchlist', token=pat, json={'movieId': 'x', 'status': 'done'}, expect=422)
call('me item', 'GET', f'/v1/me/watchlist/{mid}', token=pat, expect=200)
call('me update', 'PUT', f'/v1/me/watchlist/{mid}', token=pat, json={'status': 'watched'}, expect=200)
call('users item update', 'PUT', f'/v1/users/2/watchlist/{mid}', token=pat, json={'status': 'watching'}, expect=200)
call('me remove', 'DELETE', f'/v1/me/watchlist/{mid}', token=pat, expect=204)
call('me item gone', 'GET', f'/v1/me/watchlist/{mid}', token=pat, expect=404)

# cleanup + logout
call('delete as admin', 'DELETE', f'/v1/movies/{mid}', token=admin, expect=204)
call('logout', 'POST', '/v1/auth/logout', token=pat, expect=204)
call('me after logout', 'GET', '/v1/auth/me', token=pat, expect=401)

print(f'\n{ok} responses match the contract, {bad} do not')
sys.exit(1 if bad else 0)
