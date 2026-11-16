// Shared helpers for the client dashboard: every section (movies, reviews...) uses these.
//
// The client runs on its own origin (e.g. http://localhost:5500) and calls the API on another one,
// so every request is a cross-origin request and depends on the API's CORS headers.

// Where the API runs. Override with ?api=http://localhost:8081 in the address bar.
const API_BASE = (() => {
    const fromUrl = new URLSearchParams(location.search).get('api');
    return fromUrl && /^https?:\/\/[^/\s]+$/.test(fromUrl) ? fromUrl : 'http://localhost:8080';
})();

// ---------------------------------------------------------------------------------------
// login session (#73). The token is kept in sessionStorage: it is gone when the tab closes, and
// it is only ever sent to the API. This page is on its own origin (port 5500), so it has its own
// storage and its own login: logging in on the main site (port 8080) does not log in here.
// ---------------------------------------------------------------------------------------
const SESSION_KEY = 'cc.client.session';

function getSession() {
    try {
        const s = JSON.parse(sessionStorage.getItem(SESSION_KEY));
        if (s && typeof s.token === 'string' && s.user && Number.isInteger(s.user.id)) return s;
    } catch { /* nothing stored, or storage blocked */ }
    return null;
}

function currentUser() {
    return getSession()?.user ?? null;
}

function clearSession() {
    try { sessionStorage.removeItem(SESSION_KEY); } catch { /* ignore */ }
    document.dispatchEvent(new Event('auth:change'));
}

// thrown for any non-2xx answer; carries the API's structured error
class ApiError extends Error {
    constructor(status, error) {
        super(error?.message || `HTTP ${status}`);
        this.status = status;
        this.code = error?.code || 'HTTP_' + status;
        this.details = Array.isArray(error?.details) ? error.details : [];
        this.requestId = error?.requestId || null;
    }
}

// fetch wrapper: JSON in, JSON out, logs every call in the request log panel.
// path may be "/v1/movies?page=2" (as given by the API's links) or a full URL on API_BASE.
async function api(method, path, body) {
    const url = path.startsWith('http') ? path : API_BASE + path;
    const options = { method, headers: { Accept: 'application/json' } };
    const session = getSession();
    if (session) options.headers.Authorization = `Bearer ${session.token}`;   // makes every call a preflighted CORS call
    if (body !== undefined) {
        options.headers['Content-Type'] = 'application/json';   // makes the browser send a CORS preflight first
        options.body = JSON.stringify(body);
    }

    let res;
    try {
        res = await fetch(url, options);
    } catch (err) {
        // network error OR blocked by CORS: the browser hides which one
        logRequest(method, url, 'failed', null);
        throw new ApiError(0, {
            code: 'NETWORK',
            message: `Could not reach the API at ${API_BASE}. Is it running, and is this page's origin (${location.origin}) allowed by CORS?`,
        });
    }

    const requestId = res.headers.get('X-Request-Id');   // readable thanks to Access-Control-Expose-Headers
    logRequest(method, url, res.status, requestId);

    if (res.status === 204) return { status: 204, data: null, headers: res.headers };

    let data = null;
    try { data = await res.json(); } catch { /* empty or not JSON */ }

    if (!res.ok) {
        // we sent a token and the API refused it (expired or revoked): forget it, the caller shows the 401
        if (res.status === 401 && session) clearSession();
        throw new ApiError(res.status, data?.error);
    }
    return { status: res.status, data, headers: res.headers };
}

// escape text before putting it into HTML (API data is never trusted)
function esc(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

// one line per request in the "Request log" panel: method, URL, status, request id
function logRequest(method, url, status, requestId) {
    const list = document.getElementById('request-log');
    if (!list) return;
    const ok = typeof status === 'number' && status < 400;
    const li = document.createElement('li');
    li.className = 'small font-monospace';
    li.innerHTML = `<span class="${ok ? 'text-success' : 'text-cc'}">${esc(String(status))}</span>
        ${esc(method)} ${esc(url.replace(API_BASE, ''))}
        ${requestId ? `<span class="text-secondary">[${esc(requestId)}]</span>` : ''}`;
    list.prepend(li);
    while (list.children.length > 15) list.lastChild.remove();
}

// shows an ApiError in an alert box: message, field list for 422, request id for support
function showError(box, err) {
    const fields = err.details.length
        ? `<ul class="mb-0 mt-1">${err.details.map(d => `<li><b>${esc(d.field)}</b> ${esc(d.message)}</li>`).join('')}</ul>`
        : '';
    box.innerHTML = `<div class="alert alert-danger py-2 mb-0">
        <b>${err.status ? esc(String(err.status)) + ' ' : ''}${esc(err.code)}</b>: ${esc(err.message)}${fields}
        ${err.requestId ? `<div class="small text-secondary mt-1">Request ID ${esc(err.requestId)} (search logs/app.log)</div>` : ''}
    </div>`;
}

function showSuccess(box, text) {
    box.innerHTML = `<div class="alert alert-success py-2 mb-0">${esc(text)}</div>`;
}
