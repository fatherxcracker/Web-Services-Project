// Login box of the client dashboard (#73): POST /v1/auth/login, POST /v1/auth/logout.
// The token itself is stored and sent by js/api.js; this file is only the box on the page.
// The forms below stay visible for guests on purpose: the demo can then show the API's 401 and 403.

function renderAuthBox() {
    const box = document.getElementById('auth-box');
    const user = currentUser();

    if (user) {
        box.innerHTML = `
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span>Logged in as <b>${esc(user.username)}</b>
                    <span class="badge text-bg-secondary">${esc(user.role)}, level ${esc(String(user.level))}</span></span>
                <button class="btn btn-outline-light btn-sm" id="logout-button" type="button">Log out</button>
            </div>
            <div id="auth-status" class="mt-2"></div>`;
        document.getElementById('logout-button').addEventListener('click', logout);
        return;
    }

    box.innerHTML = `
        <form id="login-form" class="row g-2 align-items-end" novalidate>
            <div class="col-sm-4">
                <label class="form-label small mb-1" for="login-email">Email</label>
                <input class="form-control form-control-sm" id="login-email" name="email" type="email" autocomplete="username">
            </div>
            <div class="col-sm-4">
                <label class="form-label small mb-1" for="login-password">Password</label>
                <input class="form-control form-control-sm" id="login-password" name="password" type="password" autocomplete="current-password">
            </div>
            <div class="col-sm-4">
                <button class="btn btn-cc btn-sm px-3" type="submit">Log in</button>
                <span class="small text-secondary ms-2">Not logged in (guest)</span>
            </div>
        </form>
        <div class="small text-secondary mt-2">Demo: rita@example.com / rita-demo-2026 &middot; pat@example.com / pat-demo-2026 &middot; admin@example.com / admin-demo-2026</div>
        <div id="auth-status" class="mt-2"></div>`;
    document.getElementById('login-form').addEventListener('submit', login);
}

async function login(event) {
    event.preventDefault();
    const f = event.target;
    const status = document.getElementById('auth-status');
    const email = f.email.value.trim();
    const password = f.password.value;

    if (email === '' || password === '') {
        status.innerHTML = '<div class="alert alert-warning py-2 mb-0">Enter your email and password. Nothing was sent.</div>';
        return;
    }

    const button = f.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        const { data } = await api('POST', '/v1/auth/login', { email, password });
        sessionStorage.setItem(SESSION_KEY, JSON.stringify({ token: data.token, expiresAt: data.expiresAt, user: data.user }));
        document.dispatchEvent(new Event('auth:change'));
    } catch (err) {
        showError(status, err);   // 401 "Invalid email or password", 422, or 429 with the wait time in the message
        f.password.value = '';
        button.disabled = false;
    }
}

// the server deletes the token; whatever it answers, this page forgets it too
async function logout() {
    const button = document.getElementById('logout-button');
    button.disabled = true;
    try {
        await api('POST', '/v1/auth/logout');
    } catch { /* already expired, or API down: still log out here */ }
    clearSession();
}

document.addEventListener('auth:change', renderAuthBox);
renderAuthBox();
