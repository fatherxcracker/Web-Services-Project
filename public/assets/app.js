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

async function getJson(url) {
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    const body = await res.json();
    return { status: res.status, body };
}

// lists of them all
async function loadMovieList() {
    const status = document.getElementById('status');
    const table = document.getElementById('movie-table');
    try {
        // limit=50 = the most per page, so the whole list fits on one page for now
        // (filter/sort controls and Prev/Next buttons come with the list page issue)
        const { status: code, body } = await getJson(`${API}/movies?limit=50`);
        if (code !== 200) throw new Error(body.error?.message || `HTTP ${code}`);

        if (body.metadata.totalItems === 0) {
            status.textContent = 'No movies found.';
            return;
        }
        table.querySelector('tbody').innerHTML = body.data.map(m => `
            <tr>
                <td>${m.id}</td>
                <td><a class="movie-link" href="movie.html?id=${m.id}">${esc(m.title)}</a></td>
                <td><span class="badge text-bg-secondary">${esc(m.type)}</span></td>
                <td>${m.releaseYear ?? ''}</td>
                <td>${esc(m.genre)}</td>
                <td>${ratingText(m)}</td>
            </tr>`).join('');
        status.textContent = `${body.metadata.totalItems} titles`;
        table.classList.remove('d-none');
    } catch (err) {
        status.innerHTML = `<div class="alert alert-danger">Could not load movies: ${esc(err.message)}</div>`;
    }
}

// details
async function loadMovie(id) {
    const result = document.getElementById('result');
    result.innerHTML = '<p class="text-secondary">Loading…</p>';
    try {
        const { status, body } = await getJson(`${API}/movies/${encodeURIComponent(id)}`);
        if (status === 404) {
            result.innerHTML = `<div class="alert alert-warning">404 — ${esc(body.error.message)}</div>`;
            return;
        }
        if (status !== 200) throw new Error(body.error?.message || `HTTP ${status}`);

        const m = body;
        result.innerHTML = `
            <div class="card bg-dark border-secondary">
                <div class="card-body">
                    <h2 class="card-title h4 mb-1">${esc(m.title)} <span class="text-secondary fw-normal">(${m.releaseYear ?? '?'})</span></h2>
                    <p class="text-secondary small mb-3">
                        <span class="badge text-bg-secondary">${esc(m.type)}</span>
                        · ${esc(m.genre)} · ${m.runtimeMinutes ?? '?'} min${m.type === 'series' ? ' / episode' : ''} · ID ${m.id}
                    </p>
                    <p class="mb-3">${ratingText(m)}</p>
                    <p class="card-text">${esc(m.synopsis)}</p>
                </div>
            </div>`;
    } catch (err) {
        result.innerHTML = `<div class="alert alert-danger">Request failed: ${esc(err.message)}</div>`;
    }
}
