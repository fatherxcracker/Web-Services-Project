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

// details: one call to the composite endpoint (our movie + latest reviews + TMDB)
const TMDB_REASONS = {
    not_configured: 'no TMDB key is set up',
    no_tmdb_id: 'this title is not linked to TMDB',
    not_found: 'TMDB does not know this title',
    timeout: 'TMDB took too long to answer',
    rate_limited: 'TMDB asked us to slow down',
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
               ${t.voteCount !== null ? `<span class="text-secondary small">(${t.voteCount} votes)</span>` : ''}
               · <a class="movie-link small" href="${esc(t.tmdbUrl)}" target="_blank" rel="noopener">View on TMDB</a>`
            : `<span class="text-secondary small">TMDB details unavailable: ${esc(TMDB_REASONS[body.tmdb.reason] || body.tmdb.reason)}</span>`;

        const reviews = body.reviews.latest.length
            ? body.reviews.latest.map(r => `
                <li class="list-group-item bg-transparent text-light border-secondary px-0">
                    <span class="text-cc">★</span> ${r.rating}/10
                    <span class="text-secondary small">· user ${r.userId}</span>
                    <div>${esc(r.body)}</div>
                </li>`).join('')
            : '<li class="list-group-item bg-transparent text-secondary border-secondary px-0">No reviews yet.</li>';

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
                            <p class="mb-1">${ratingText(m)}</p>
                            <p class="mb-3">${tmdbLine}</p>
                        </div>
                    </div>
                    <p class="card-text">${esc(m.synopsis || t?.overview)}</p>
                    ${cast}
                    <h3 class="h6 mt-4 mb-1">Latest reviews <span class="text-secondary fw-normal small">(${body.reviews.totalItems} total)</span></h3>
                    <ul class="list-group list-group-flush">${reviews}</ul>
                    ${t ? '<p class="text-secondary small mt-3 mb-0">This product uses the TMDB API but is not endorsed or certified by TMDB.</p>' : ''}
                </div>
            </div>`;
    } catch (err) {
        result.innerHTML = `<div class="alert alert-danger">Request failed: ${esc(err.message)}</div>`;
    }
}
