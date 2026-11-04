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
            throw new Error((body.error?.message || `HTTP ${code}`) + (fields ? `<ul class="mb-0">${fields}</ul>` : ''), { cause: 'html' });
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