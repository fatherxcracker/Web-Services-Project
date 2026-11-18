const API = '/v1';

function esc(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

function ratingText(movie) {
    return movie.averageRating === null
        ? '<span class="text-secondary">No ratings</span>'
        : `<span class="text-cc">★</span> ${movie.averageRating}/10 <span class="text-secondary small">(${movie.reviewCount})</span>`;
}

// ---------------------------------------------------------------------------------------
// login session (#73). The token the API gave us at login lives in sessionStorage:
// it is gone when the tab closes, and it is never sent anywhere except to our own API.
// (SECURITY_PLAN.md section 4)
// ---------------------------------------------------------------------------------------
const SESSION_KEY = 'cc.session';
const FLASH_KEY = 'cc.flash';   // a one-time message to show on the login page

// {token, expiresAt, user} or null. We don't check expiresAt here: the API is the judge, and it answers 401.
function getSession() {
    try {
        const s = JSON.parse(sessionStorage.getItem(SESSION_KEY));
        if (s && typeof s.token === 'string' && s.user && Number.isInteger(s.user.id)) return s;
    } catch { /* nothing stored, or storage blocked */ }
    return null;
}

function saveSession(login) {
    try {
        sessionStorage.setItem(SESSION_KEY, JSON.stringify({ token: login.token, expiresAt: login.expiresAt, user: login.user }));
    } catch { /* storage blocked: the user stays logged out */ }
}

function clearSession() {
    try { sessionStorage.removeItem(SESSION_KEY); } catch { /* ignore */ }
}

function currentUser() {
    return getSession()?.user ?? null;
}

// the page we are on, e.g. "movie.html?id=3": the login page sends the user back here afterwards
function thisPage() {
    return location.pathname.split('/').pop() + location.search;
}

function goToLogin(message) {
    try { if (message) sessionStorage.setItem(FLASH_KEY, message); } catch { /* ignore */ }
    location.href = 'login.html?next=' + encodeURIComponent(thisPage());
}

// the API rejected our token (expired or revoked): forget it and ask for a new login
function endSession(message) {
    clearSession();
    goToLogin(message);
}

// Every API call goes through here: it adds "Authorization: Bearer <token>" when someone is logged in,
// and it deals with an expired session in ONE place instead of in every page function.
async function callApi(url, options = {}) {
    const session = getSession();
    const headers = { Accept: 'application/json', ...(options.headers || {}) };
    if (session) headers.Authorization = `Bearer ${session.token}`;

    const res = await fetch(url, { ...options, headers });
    if (res.status === 401 && session) {   // we sent a token and it was refused (a guest's 401 is just shown)
        endSession('Your session expired. Please log in again.');
    }
    let body = null;
    try { body = await res.json(); } catch { /* 204 or empty */ }
    return { status: res.status, body, retryAfter: res.headers.get('Retry-After') };
}

async function getJson(url) {
    return callApi(url);
}

// ---------------------------------------------------------------------------------------
// movie list: filters, sort, pagination (#37)
// The page URL holds the query (movies.html?type=movie&sort=year&page=2), so a reload,
// the Back button and a shared link all show the same list. The API's own links.prev / links.next
// already carry every filter and the sort, so Previous/Next just follow them.
// ---------------------------------------------------------------------------------------
const LIST_PAGE_SIZE = 10;
const LIST_FIELDS = ['q', 'type', 'genre', 'yearFrom', 'yearTo', 'sort', 'order'];

// what is in the form -> a query string
function listQueryFromForm() {
    const f = document.getElementById('list-filters');
    const params = new URLSearchParams({ page: '1', limit: String(LIST_PAGE_SIZE) });
    for (const name of LIST_FIELDS) {
        const value = f.elements[name].value.trim();
        if (value) params.set(name, value);
    }
    return '?' + params.toString();
}

// a query string -> back into the form (after a reload or the Back button)
function fillListForm(search) {
    const f = document.getElementById('list-filters');
    const params = new URLSearchParams(search);
    for (const name of LIST_FIELDS) {
        const input = f.elements[name];
        // not in the URL -> the field's starting value (first option of a menu, empty for text)
        input.value = params.get(name) ?? (input.tagName === 'SELECT' ? input.options[0].value : '');
    }
}

async function loadMovieList(search) {
    const status = document.getElementById('status');
    const table = document.getElementById('movie-table');
    const prev = document.getElementById('list-prev');
    const next = document.getElementById('list-next');
    status.innerHTML = '<span class="text-secondary">Loading…</span>';

    try {
        const params = new URLSearchParams(search);
        if (!params.has('limit')) params.set('limit', String(LIST_PAGE_SIZE));
        const { status: code, body } = await getJson(`${API}/movies?${params}`);
        // invalid filter or sort -> the API answers 422 with the field list; show it as it is
        if (code !== 200) {
            const fields = (body.error?.details || []).map(d => `<li><b>${esc(d.field)}</b> ${esc(d.message)}</li>`).join('');
            throw new Error(esc(body.error?.message || `HTTP ${code}`) + (fields ? `<ul class="mb-0">${fields}</ul>` : ''), { cause: 'html' });
        }

        const meta = body.metadata;
        table.querySelector('tbody').innerHTML = body.data.map(m => `
            <tr>
                <td>${m.id}</td>
                <td><a class="movie-link" href="movie.html?id=${m.id}">${esc(m.title)}</a></td>
                <td><span class="badge text-bg-secondary">${esc(m.type)}</span></td>
                <td>${m.releaseYear ?? ''}</td>
                <td>${esc(m.genre)}</td>
                <td>${ratingText(m)}</td>
            </tr>`).join('');
        table.classList.toggle('d-none', body.data.length === 0);

        // empty result and page-past-the-end both come back as 200 with an empty list
        status.innerHTML = meta.totalItems === 0
            ? '<span class="text-secondary">No movies match these filters.</span>'
            : body.data.length === 0
                ? `<span class="text-secondary">Page ${meta.page} is past the end (${meta.totalPages} pages). Use Previous.</span>`
                : `<span class="text-secondary">Page ${meta.page} of ${meta.totalPages} · ${meta.totalItems} titles</span>`;

        setListPager(prev, body.links?.prev);
        setListPager(next, body.links?.next);
    } catch (err) {
        table.classList.add('d-none');
        setListPager(prev, null);
        setListPager(next, null);
        status.innerHTML = `<div class="alert alert-danger mb-0">Could not load movies: ${err.cause === 'html' ? err.message : esc(err.message)}</div>`;
    }
}

// the API link looks like "/v1/movies?page=2&limit=10&type=movie"; we keep only its query string
function setListPager(button, link) {
    button.disabled = !link;
    button.dataset.search = link ? new URL(link, location.origin).search : '';
}

function goToList(search) {
    history.pushState(null, '', search);   // the address bar always shows the current query
    loadMovieList(search);
}

function initMovieList() {
    const f = document.getElementById('list-filters');
    f.addEventListener('submit', e => { e.preventDefault(); goToList(listQueryFromForm()); });
    f.addEventListener('reset', () => setTimeout(() => goToList(listQueryFromForm())));   // after the inputs clear
    for (const id of ['list-prev', 'list-next']) {
        document.getElementById(id).addEventListener('click', e => {
            if (e.currentTarget.dataset.search) goToList(e.currentTarget.dataset.search);
        });
    }
    window.addEventListener('popstate', () => { fillListForm(location.search); loadMovieList(location.search); });

    fillListForm(location.search);
    loadMovieList(location.search || listQueryFromForm());
}

// details: one call to the composite endpoint (our movie + latest reviews + TMDB)
const TMDB_REASONS = {
    not_configured: 'no TMDB key is set up',
    no_tmdb_id: 'this title is not linked to TMDB',
    not_found: 'TMDB does not know this title',
    timeout: 'TMDB took too long to answer',
    rate_limited: 'TMDB asked us to slow down',
    unreachable: 'TMDB could not be reached',
    unauthorized: 'TMDB refused our key',
    upstream_error: 'TMDB had an error',
    bad_response: 'TMDB sent data we could not use',
};

async function loadMovie(id) {
    const result = document.getElementById('result');
    result.innerHTML = '<p class="text-secondary">Loading…</p>';
    try {
        const { status, body } = await getJson(`${API}/movies/${encodeURIComponent(id)}/details`);
        if (status === 404) {
            result.innerHTML = `<div class="alert alert-warning">404 — ${esc(body.error.message)}</div>`;
            return;
        }
        if (status !== 200) throw new Error(body.error?.message || `HTTP ${status}`);

        const m = body.movie;
        const t = body.tmdb.status === 'ok' ? body.tmdb.data : null;
        const poster = m.posterUrl || t?.posterUrl;

        const cast = t && t.cast.length
            ? `<p class="small mb-3"><span class="text-secondary">Starring</span> ${t.cast.map(c =>
                esc(c.name) + (c.character ? ` <span class="text-secondary">as ${esc(c.character)}</span>` : '')).join(', ')}</p>`
            : '';

        const tmdbLine = t
            ? `<span class="text-secondary">TMDB</span> ${t.voteAverage ?? '?'}/10
               ${t.voteCount !== null ? `<span class="text-secondary small">(${t.voteCount} votes)</span>` : ''}`
            : `<span class="text-secondary small">TMDB details unavailable: ${esc(TMDB_REASONS[body.tmdb.reason] || body.tmdb.reason)}</span>`;

        result.innerHTML = `
            <div class="card bg-dark border-secondary">
                <div class="card-body">
                    <div class="d-flex gap-3">
                        ${poster ? `<img src="${esc(poster)}" alt="" class="rounded" style="width: 120px; height: auto; align-self: flex-start">` : ''}
                        <div>
                            <h2 class="card-title h4 mb-1">${esc(m.title)} <span class="text-secondary fw-normal">(${m.releaseYear ?? '?'})</span></h2>
                            <p class="text-secondary small mb-3">
                                <span class="badge text-bg-secondary">${esc(m.type)}</span>
                                · ${esc(m.genre)} · ${m.runtimeMinutes ?? '?'} min${m.type === 'series' ? ' / episode' : ''} · ID ${m.id}
                            </p>
                            <p class="mb-1" id="movie-rating">${ratingText(m)}</p>
                            <p class="mb-3">${tmdbLine}</p>
                            ${currentUser() ? `
                            <div class="d-flex gap-2 align-items-center mb-1">
                                <select id="wl-add-status" class="form-select form-select-sm w-auto">
                                    <option value="planned">planned</option>
                                    <option value="watching">watching</option>
                                    <option value="watched">watched</option>
                                </select>
                                <button class="btn btn-cc btn-sm" id="wl-add-button" type="button">+ Add to my watchlist</button>
                            </div>
                            <div id="wl-add-message" class="mb-2"></div>`
                            : `<p class="small text-secondary mb-2"><a href="login.html?next=${encodeURIComponent(thisPage())}">Log in</a> to add this to your watchlist.</p>`}
                        </div>
                    </div>
                    <p class="card-text">${esc(m.synopsis || t?.overview)}</p>
                    ${cast}
                    <div id="reviews-panel"></div>
                    ${t ? '<p class="text-secondary small mt-3 mb-0">This product uses the TMDB API but is not endorsed or certified by TMDB.</p>' : ''}
                </div>
            </div>`;
        document.getElementById('wl-add-button')?.addEventListener('click', () => addToWatchlist(m.id));   // guests have no button
        initReviewsPanel(m.id);
    } catch (err) {
        result.innerHTML = `<div class="alert alert-danger">Request failed: ${esc(err.message)}</div>`;
    }
}

// ---------------------------------------------------------------------------------------
// the navbar: "Log in" for guests, "Logged in as ... [Log out]" for users.
// (It replaces the temporary "Acting as" selector of #39.)
// ---------------------------------------------------------------------------------------
function initAuthNav() {
    const box = document.getElementById('auth-nav');
    if (!box) return;
    const user = currentUser();
    if (!user) {
        box.innerHTML = `<a class="btn btn-cc btn-sm" href="login.html?next=${encodeURIComponent(thisPage())}">Log in</a>`;
        return;
    }
    box.innerHTML = `
        <span class="small text-secondary">Logged in as <b class="text-light">${esc(user.username)}</b>${user.role === 'admin' ? ' <span class="badge text-bg-warning">admin</span>' : ''}</span>
        <button class="btn btn-outline-light btn-sm" id="logout-button" type="button">Log out</button>`;
    document.getElementById('logout-button').addEventListener('click', logout);
}

// POST /v1/auth/logout deletes the token on the server. Whatever the answer is (even "already expired"
// or "API not reachable"), this browser forgets the token too.
async function logout() {
    const session = getSession();
    document.getElementById('logout-button').disabled = true;
    try {
        if (session) {
            await fetch(`${API}/auth/logout`, { method: 'POST', headers: { Authorization: `Bearer ${session.token}` } });
        }
    } catch { /* offline: still log out here */ }
    clearSession();
    location.href = 'movies.html';
}

// ---------------------------------------------------------------------------------------
// login page (login.html)
// ---------------------------------------------------------------------------------------
// where to go after login: only a page of this site ("movie.html?id=3"), never a full address,
// so a crafted link can't send people to another site
function nextPage() {
    const next = new URLSearchParams(location.search).get('next') || '';
    return /^[A-Za-z0-9_-]+\.html(\?[A-Za-z0-9_=&%.-]*)?$/.test(next) ? next : 'movies.html';
}

function initLoginPage() {
    if (getSession()) { location.replace(nextPage()); return; }   // already logged in

    const box = document.getElementById('login-message');
    try {
        const flash = sessionStorage.getItem(FLASH_KEY);
        if (flash) {
            box.innerHTML = `<div class="alert alert-warning py-2">${esc(flash)}</div>`;
            sessionStorage.removeItem(FLASH_KEY);
        }
    } catch { /* ignore */ }

    const form = document.getElementById('login-form');
    form.addEventListener('submit', async e => {
        e.preventDefault();
        const email = form.email.value.trim();
        const password = form.password.value;

        // same rules as the API: both fields are required (nothing is sent otherwise)
        const errors = [];
        if (email === '') errors.push({ field: 'email', message: 'is required' });
        if (password === '') errors.push({ field: 'password', message: 'is required' });
        for (const name of ['email', 'password']) {
            const bad = errors.some(x => x.field === name);
            form.elements[name].classList.toggle('is-invalid', bad);
            form.querySelector(`[data-feedback="${name}"]`).textContent = bad ? 'is required' : '';
        }
        if (errors.length) { box.innerHTML = ''; return; }

        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const res = await sendJson('POST', `${API}/auth/login`, { email, password });
            if (res.status === 200) {
                saveSession(res.body);
                location.href = nextPage();
                return;
            }
            if (res.status === 429) {   // too many failed logins (#72): Retry-After says how long to wait
                const seconds = Number(res.retryAfter);
                const wait = seconds > 0 ? `${Math.ceil(seconds / 60)} minute(s)` : 'a few minutes';
                box.innerHTML = `<div class="alert alert-warning py-2">Too many failed attempts. Try again in ${wait}.</div>`;
            } else {
                box.innerHTML = apiErrorHtml(res.status, res.body).replace(` <span class="text-secondary">${esc(STATUS_HINTS[res.status] || '')}</span>`, '');   // 401 "Invalid email or password", 422 field list (no "Please log in" hint: they are on the login page)
            }
            form.password.value = '';
        } catch (err) {
            box.innerHTML = `<div class="alert alert-danger py-2">Request failed: ${esc(err.message)}</div>`;
        } finally {
            button.disabled = false;
        }
    });
}

// POST / PUT / DELETE with a JSON body; a 204 (no body) is fine
async function sendJson(method, url, payload) {
    const options = { method, headers: {} };
    if (payload !== undefined) {
        options.headers['Content-Type'] = 'application/json';
        options.body = JSON.stringify(payload);
    }
    return callApi(url, options);
}

// red alert with the API's message and its 422 field list
const STATUS_HINTS = {
    401: 'Please log in.',
    403: 'Your account is not allowed to do this.',
    429: 'Too many requests. Wait a moment and try again.',
};

function apiErrorHtml(status, body) {
    const e = body?.error;
    const fields = (e?.details || []).map(d => `<li><b>${esc(d.field)}</b> ${esc(d.message)}</li>`).join('');
    const hint = STATUS_HINTS[status] ? ` <span class="text-secondary">${esc(STATUS_HINTS[status])}</span>` : '';
    return `<div class="alert alert-danger py-2 mb-2"><b>${status}</b> ${esc(e?.message || 'Request failed')}${hint}${fields ? `<ul class="mb-0">${fields}</ul>` : ''}</div>`;
}

const WATCH_STATUSES = ['planned', 'watching', 'watched'];

// ---------------------------------------------------------------------------------------
// watchlist page (#39): the logged-in user's list, with status change and remove
// ---------------------------------------------------------------------------------------
const WATCHLIST_PAGE_SIZE = 10;
const watchlist = { page: 1 };

function watchlistUrl(page) {
    const params = new URLSearchParams({ page: String(page), limit: String(WATCHLIST_PAGE_SIZE) });
    const status = document.getElementById('wl-f-status').value;
    if (status) params.set('status', status);
    return `${API}/me/watchlist?${params}`;
}

async function loadWatchlist(page = 1) {
    const status = document.getElementById('status');
    const table = document.getElementById('wl-table');
    const prev = document.getElementById('wl-prev');
    const next = document.getElementById('wl-next');
    document.getElementById('wl-title').textContent = `${currentUser().username}'s watchlist`;
    status.innerHTML = '<span class="text-secondary">Loading…</span>';

    try {
        const { status: code, body } = await getJson(watchlistUrl(page));
        if (code !== 200) throw { code, body };
        const meta = body.metadata;

        // removed the last item of the last page: step back one page
        if (body.data.length === 0 && meta.page > 1 && meta.totalPages > 0) return loadWatchlist(meta.totalPages);

        watchlist.page = meta.page;
        table.querySelector('tbody').innerHTML = body.data.map(w => `
            <tr>
                <td><a class="movie-link" href="movie.html?id=${w.movieId}">${esc(w.title)}</a></td>
                <td><span class="badge text-bg-secondary">${esc(w.type)}</span></td>
                <td>${w.releaseYear ?? ''}</td>
                <td>${esc(w.genre)}</td>
                <td>
                    <select class="form-select form-select-sm w-auto" data-status-for="${w.movieId}" data-current="${esc(w.status)}">
                        ${WATCH_STATUSES.map(s => `<option value="${s}"${s === w.status ? ' selected' : ''}>${s}</option>`).join('')}
                    </select>
                </td>
                <td class="text-end"><button class="btn btn-sm btn-outline-danger" data-remove="${w.movieId}">Remove</button></td>
            </tr>`).join('');
        table.classList.toggle('d-none', body.data.length === 0);

        status.innerHTML = meta.totalItems === 0
            ? '<span class="text-secondary">Nothing here yet. Open a movie and use "Add to my watchlist".</span>'
            : `<span class="text-secondary">Page ${meta.page} of ${meta.totalPages} · ${meta.totalItems} titles</span>`;
        prev.disabled = meta.page <= 1;
        next.disabled = meta.page >= meta.totalPages;
    } catch (err) {
        table.classList.add('d-none');
        prev.disabled = next.disabled = true;
        status.innerHTML = err.body ? apiErrorHtml(err.code, err.body) : `<div class="alert alert-danger mb-0">Request failed: ${esc(err.message)}</div>`;
    }
}

async function changeWatchStatus(select) {
    const box = document.getElementById('wl-message');
    const movieId = select.dataset.statusFor;
    select.disabled = true;
    try {
        const { status, body } = await sendJson('PUT', `${API}/me/watchlist/${movieId}`, { status: select.value });
        if (status !== 200) throw { code: status, body };
        select.dataset.current = select.value;
        box.innerHTML = `<div class="alert alert-success py-2 mb-2">Status changed to "${esc(body.status)}".</div>`;
    } catch (err) {
        select.value = select.dataset.current;   // put the old value back
        box.innerHTML = err.body ? apiErrorHtml(err.code, err.body) : `<div class="alert alert-danger py-2 mb-2">Request failed: ${esc(err.message)}</div>`;
    } finally {
        select.disabled = false;
    }
}

async function removeFromWatchlist(button) {
    const box = document.getElementById('wl-message');
    if (button.dataset.armed !== 'yes') {   // first click arms it, second click confirms
        button.dataset.armed = 'yes';
        button.textContent = 'Confirm?';
        button.classList.replace('btn-outline-danger', 'btn-danger');
        setTimeout(() => {
            if (!button.isConnected) return;
            button.dataset.armed = '';
            button.textContent = 'Remove';
            button.classList.replace('btn-danger', 'btn-outline-danger');
        }, 4000);
        return;
    }
    button.disabled = true;
    try {
        const { status, body } = await sendJson('DELETE', `${API}/me/watchlist/${button.dataset.remove}`);
        if (status !== 204) throw { code: status, body };
        await loadWatchlist(watchlist.page);
        box.innerHTML = '<div class="alert alert-success py-2 mb-2">Removed from your watchlist (204).</div>';
    } catch (err) {
        box.innerHTML = err.body ? apiErrorHtml(err.code, err.body) : `<div class="alert alert-danger py-2 mb-2">Request failed: ${esc(err.message)}</div>`;
        button.disabled = false;
    }
}

function initWatchlistPage() {
    if (!currentUser()) { goToLogin('Log in to see your watchlist.'); return; }   // the watchlist is private
    const filters = document.getElementById('wl-filters');
    filters.addEventListener('submit', e => { e.preventDefault(); loadWatchlist(1); });
    filters.addEventListener('reset', () => setTimeout(() => loadWatchlist(1)));
    document.getElementById('wl-prev').addEventListener('click', () => loadWatchlist(watchlist.page - 1));
    document.getElementById('wl-next').addEventListener('click', () => loadWatchlist(watchlist.page + 1));
    document.getElementById('wl-table').addEventListener('change', e => {
        if (e.target.matches('[data-status-for]')) changeWatchStatus(e.target);
    });
    document.getElementById('wl-table').addEventListener('click', e => {
        const b = e.target.closest('[data-remove]');
        if (b) removeFromWatchlist(b);
    });
    loadWatchlist(1);
}

// "Add to my watchlist" on the movie page
async function addToWatchlist(movieId) {
    const box = document.getElementById('wl-add-message');
    const status = document.getElementById('wl-add-status').value;
    try {
        const res = await sendJson('POST', `${API}/me/watchlist`, { movieId, status });
        if (res.status === 201) {
            box.innerHTML = `<div class="alert alert-success py-2 mb-0">Added to your watchlist as "${esc(res.body.status)}". <a href="watchlist.html">Open the watchlist</a></div>`;
        } else if (res.status === 409) {
            box.innerHTML = `<div class="alert alert-warning py-2 mb-0">Already on your watchlist. <a href="watchlist.html">Change its status there</a>.</div>`;
        } else {
            box.innerHTML = apiErrorHtml(res.status, res.body);
        }
    } catch (err) {
        box.innerHTML = `<div class="alert alert-danger py-2 mb-0">Request failed: ${esc(err.message)}</div>`;
    }
}

// ---------------------------------------------------------------------------------------
// reviews on the movie page (#38): list with Previous/Next, write, edit and delete.
// Written as the logged-in user. Guests see the reviews but get a "Log in" link instead of the form.
// Edit shows on your own reviews, Delete on your own (and on every review for an admin).
// This only hides buttons: the API enforces who may do what (#70, #71).
// ---------------------------------------------------------------------------------------
const REVIEW_PAGE_SIZE = 5;
const reviewState = { movieId: null, page: 1, total: 0, editId: null, byId: {} };

function initReviewsPanel(movieId) {
    reviewState.movieId = movieId;
    reviewState.page = 1;
    reviewState.editId = null;
    document.getElementById('reviews-panel').innerHTML = `
        <h3 class="h6 mt-4 mb-2">Reviews <span id="rv-count" class="text-secondary fw-normal small"></span></h3>
        <div id="rv-list-message"></div>
        <ul class="list-group list-group-flush mb-2" id="rv-list"></ul>
        <div class="d-flex justify-content-between mb-3">
            <button class="btn btn-outline-light btn-sm" id="rv-prev" type="button" disabled>&larr; Previous</button>
            <button class="btn btn-outline-light btn-sm" id="rv-next" type="button" disabled>Next &rarr;</button>
        </div>
        ${currentUser() ? `<form id="rv-form" novalidate class="border-top border-secondary pt-3">
            <h4 class="h6" id="rv-form-title"></h4>
            <div class="mb-2">
                <label class="form-label small mb-1" for="rv-rating">Rating (1-10) *</label>
                <input class="form-control form-control-sm w-auto" id="rv-rating" name="rating" type="number" step="1">
                <div class="invalid-feedback" data-feedback="rating"></div>
            </div>
            <div class="mb-2">
                <label class="form-label small mb-1" for="rv-body">Review *</label>
                <textarea class="form-control form-control-sm" id="rv-body" name="body" rows="3" maxlength="600"></textarea>
                <div class="invalid-feedback" data-feedback="body"></div>
            </div>
            <div class="d-flex gap-2">
                <button class="btn btn-cc btn-sm px-3" type="submit">Save</button>
                <button class="btn btn-outline-light btn-sm d-none" type="button" id="rv-cancel">Cancel edit</button>
            </div>
            <div id="rv-form-message" class="mt-2"></div>
        </form>`
        : `<p class="border-top border-secondary pt-3 mb-0"><a href="login.html?next=${encodeURIComponent(thisPage())}">Log in</a> to write a review.</p>`}`;

    document.getElementById('rv-prev').addEventListener('click', () => loadReviewList(reviewState.page - 1));
    document.getElementById('rv-next').addEventListener('click', () => loadReviewList(reviewState.page + 1));
    document.getElementById('rv-form')?.addEventListener('submit', submitReview);   // guests have no form
    document.getElementById('rv-cancel')?.addEventListener('click', () => resetReviewForm());
    document.getElementById('rv-list').addEventListener('click', e => {
        const edit = e.target.closest('[data-rv-edit]');
        const del = e.target.closest('[data-rv-delete]');
        if (edit) editReview(Number(edit.dataset.rvEdit));
        if (del) deleteReview(del);
    });
    resetReviewForm();
    loadReviewList(1);
}

async function loadReviewList(page) {
    const list = document.getElementById('rv-list');
    const box = document.getElementById('rv-list-message');
    try {
        const { status, body } = await getJson(`${API}/movies/${reviewState.movieId}/reviews?page=${page}&limit=${REVIEW_PAGE_SIZE}`);
        if (status !== 200) throw { code: status, body };
        const meta = body.metadata;
        // deleted the last review of the last page: step back one page
        if (body.data.length === 0 && meta.page > 1 && meta.totalPages > 0) return loadReviewList(meta.totalPages);

        reviewState.page = meta.page;
        reviewState.total = meta.totalItems;
        reviewState.byId = {};
        body.data.forEach(r => { reviewState.byId[r.id] = r; });

        list.innerHTML = body.data.length === 0
            ? '<li class="list-group-item bg-transparent text-secondary border-secondary px-0">No reviews yet. Be the first.</li>'
            : body.data.map(r => {
                const me = currentUser();
                const mine = me !== null && r.userId === me.id;
                const canDelete = mine || me?.role === 'admin';
                return `
                <li class="list-group-item bg-transparent text-light border-secondary px-0">
                    <span class="text-cc">★</span> ${r.rating}/10
                    <span class="text-secondary small">· User ${r.userId}${mine ? ' (you)' : ''}</span>
                    ${mine || canDelete ? `<span class="float-end">
                        ${mine ? `<button class="btn btn-sm btn-outline-light py-0" type="button" data-rv-edit="${r.id}">Edit</button>` : ''}
                        ${canDelete ? `<button class="btn btn-sm btn-outline-danger py-0" type="button" data-rv-delete="${r.id}">Delete</button>` : ''}
                    </span>` : ''}
                    <div>${esc(r.body)}</div>
                </li>`;
            }).join('');
        document.getElementById('rv-count').textContent = `(${meta.totalItems} total · page ${meta.page} of ${Math.max(meta.totalPages, 1)})`;
        document.getElementById('rv-prev').disabled = meta.page <= 1;
        document.getElementById('rv-next').disabled = meta.page >= meta.totalPages;
    } catch (err) {
        list.innerHTML = '';
        box.innerHTML = err.body ? apiErrorHtml(err.code, err.body) : `<div class="alert alert-danger py-2 mb-2">Request failed: ${esc(err.message)}</div>`;
    }
}

// the average rating at the top of the card changes when reviews change
async function refreshMovieRating() {
    try {
        const { status, body } = await getJson(`${API}/movies/${reviewState.movieId}`);
        if (status === 200) document.getElementById('movie-rating').innerHTML = ratingText(body);
    } catch { /* the rating line just stays as it was */ }
}

// same rules as the API (ReviewController); errors use the API's {field, message} shape
function validateReviewForm(rating, body) {
    const errors = [];
    if (!Number.isInteger(rating) || rating < 1 || rating > 10) errors.push({ field: 'rating', message: 'is required and must be a whole number from 1 to 10' });
    if (body === '') errors.push({ field: 'body', message: 'is required and must be a non-empty string' });
    else if (body.length > 500) errors.push({ field: 'body', message: 'must be at most 500 characters' });
    return errors;
}

function showReviewFieldErrors(errors) {
    const f = document.getElementById('rv-form');
    f.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
    f.querySelectorAll('.invalid-feedback').forEach(el => { el.textContent = ''; });
    for (const { field, message } of errors) {
        const input = f.elements[field];
        if (!input) continue;
        input.classList.add('is-invalid');
        const fb = f.querySelector(`[data-feedback="${field}"]`);
        if (fb) fb.textContent = message;
    }
}

async function submitReview(event) {
    event.preventDefault();
    const f = event.target;
    const box = document.getElementById('rv-form-message');
    const rating = f.rating.value.trim() === '' ? null : Number(f.rating.value);
    const body = f.body.value.trim();

    // 1. browser checks: nothing is sent when something is wrong
    const errors = validateReviewForm(rating, body);
    showReviewFieldErrors(errors);
    if (errors.length) {
        box.innerHTML = `<div class="alert alert-warning py-2 mb-0">Fix the ${errors.length} highlighted field(s). Nothing was sent.</div>`;
        return;
    }

    // 2. POST a new review as the logged-in user, or PUT (rating + body) when editing
    const button = f.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        const editing = reviewState.editId;
        const res = editing
            ? await sendJson('PUT', `${API}/reviews/${editing}`, { rating, body })
            : await sendJson('POST', `${API}/movies/${reviewState.movieId}/reviews`, { rating, body });   // the API takes the author from the token
        if (res.status !== 200 && res.status !== 201) {
            showReviewFieldErrors(res.body?.error?.details || []);   // the API's 422, shown on the same fields
            box.innerHTML = apiErrorHtml(res.status, res.body);
            return;
        }
        const message = editing ? 'Review updated.' : 'Review added.';
        // a new review goes to the end of the list, so show the page it lands on
        const page = editing ? reviewState.page : Math.max(1, Math.ceil((reviewState.total + 1) / REVIEW_PAGE_SIZE));
        resetReviewForm(false);
        await loadReviewList(page);
        box.innerHTML = `<div class="alert alert-success py-2 mb-0">${message}</div>`;
        refreshMovieRating();
    } catch (err) {
        box.innerHTML = `<div class="alert alert-danger py-2 mb-0">Request failed: ${esc(err.message)}</div>`;
    } finally {
        button.disabled = false;
    }
}

function editReview(id) {
    const r = reviewState.byId[id];
    if (!r) return;
    const f = document.getElementById('rv-form');
    reviewState.editId = id;
    f.rating.value = r.rating;
    f.body.value = r.body ?? '';
    document.getElementById('rv-form-title').textContent = `Edit your review #${id}`;
    document.getElementById('rv-cancel').classList.remove('d-none');
    showReviewFieldErrors([]);
    document.getElementById('rv-form-message').innerHTML = '';
    f.scrollIntoView({ behavior: 'smooth', block: 'center' });
    f.rating.focus();
}

function resetReviewForm(clearMessage = true) {
    const f = document.getElementById('rv-form');
    if (!f) return;   // a guest has no form
    f.reset();
    reviewState.editId = null;
    document.getElementById('rv-form-title').textContent = `Write a review as ${currentUser().username}`;
    document.getElementById('rv-cancel').classList.add('d-none');
    showReviewFieldErrors([]);
    if (clearMessage) document.getElementById('rv-form-message').innerHTML = '';
}

async function deleteReview(button) {
    const box = document.getElementById('rv-list-message');
    if (button.dataset.armed !== 'yes') {   // first click arms it, second click confirms
        button.dataset.armed = 'yes';
        button.textContent = 'Confirm?';
        button.classList.replace('btn-outline-danger', 'btn-danger');
        setTimeout(() => {
            if (!button.isConnected) return;
            button.dataset.armed = '';
            button.textContent = 'Delete';
            button.classList.replace('btn-danger', 'btn-outline-danger');
        }, 4000);
        return;
    }
    button.disabled = true;
    try {
        const { status, body } = await sendJson('DELETE', `${API}/reviews/${button.dataset.rvDelete}`);
        if (status !== 204) throw { code: status, body };
        if (reviewState.editId === Number(button.dataset.rvDelete)) resetReviewForm();
        await loadReviewList(reviewState.page);
        box.innerHTML = '<div class="alert alert-success py-2 mb-2">Review deleted (204).</div>';
        refreshMovieRating();
    } catch (err) {
        box.innerHTML = err.body ? apiErrorHtml(err.code, err.body) : `<div class="alert alert-danger py-2 mb-2">Request failed: ${esc(err.message)}</div>`;
        button.disabled = false;
    }
}

initAuthNav();