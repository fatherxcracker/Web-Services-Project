// Movies section of the client dashboard (James's resource):
//   (a) paginated + filtered list with Previous/Next      GET    /v1/movies?...
//   (b) create / edit form with client-side validation     POST   /v1/movies, PUT /v1/movies/{id}
//       and the API's 422 field errors shown on the form
//   (c) a Delete button for each movie id                  DELETE /v1/movies/{id}

const PAGE_SIZE = 10;

// same limits as the API (MovieController::validateMovie), so most mistakes are caught before sending
const MOVIE_RULES = {
    title:          { max: 255 },
    genre:          { max: 100 },
    synopsis:       { max: 500 },
    posterUrl:      { max: 500 },
    releaseYear:    { min: 1870, max: 2100 },
    runtimeMinutes: { min: 1, max: 1000 },
};

const movies = {
    currentUrl: null,   // the list URL on screen (kept so we can reload after a change)
    pageMovies: {},     // id -> movie, for filling the edit form
};

// ---------------------------------------------------------------------------------------
// (a) list
// ---------------------------------------------------------------------------------------

function movieQueryFromFilters() {
    const f = document.getElementById('movie-filters');
    const params = new URLSearchParams({ page: '1', limit: String(PAGE_SIZE) });
    const q = f.q.value.trim();
    const genre = f.genre.value.trim();
    if (q) params.set('q', q);
    if (f.type.value) params.set('type', f.type.value);
    if (genre) params.set('genre', genre);
    params.set('sort', f.sort.value);
    params.set('order', f.order.value);
    return '/v1/movies?' + params.toString();
}

async function loadMovies(url) {
    const box = document.getElementById('movie-list-status');
    const tbody = document.querySelector('#movie-table tbody');
    box.innerHTML = '<p class="text-secondary small mb-0">Loading…</p>';

    try {
        const { data: body } = await api('GET', url);
        movies.currentUrl = url;

        // deleting the last movie of the last page: step back to the new last page
        if (body.data.length === 0 && body.metadata.page > 1 && body.metadata.totalPages > 0) {
            return loadMovies(body.links.last);
        }

        movies.pageMovies = {};
        body.data.forEach(m => { movies.pageMovies[m.id] = m; });

        tbody.innerHTML = body.data.map(m => `
            <tr>
                <td>${m.id}</td>
                <td>${esc(m.title)}</td>
                <td><span class="badge text-bg-secondary">${esc(m.type)}</span></td>
                <td>${m.releaseYear ?? ''}</td>
                <td>${esc(m.genre)}</td>
                <td>${m.averageRating === null ? '<span class="text-secondary">–</span>' : `<span class="text-cc">★</span> ${m.averageRating}`}</td>
                <td class="text-end text-nowrap">
                    <button class="btn btn-sm btn-outline-light" data-edit="${m.id}">Edit</button>
                    <button class="btn btn-sm btn-outline-danger" data-delete="${m.id}">Delete</button>
                </td>
            </tr>`).join('');

        const meta = body.metadata;
        box.innerHTML = meta.totalItems === 0
            ? '<p class="text-secondary mb-0">No movies match these filters.</p>'
            : `<p class="text-secondary small mb-0">Page ${meta.page} of ${meta.totalPages} · ${meta.totalItems} titles</p>`;

        // Previous/Next use the API's own links, which keep every filter and the sort
        setPager('movie-prev', body.links.prev);
        setPager('movie-next', body.links.next);
    } catch (err) {
        tbody.innerHTML = '';
        setPager('movie-prev', null);
        setPager('movie-next', null);
        showError(box, err);
    }
}

function setPager(id, link) {
    const button = document.getElementById(id);
    button.disabled = !link;
    button.dataset.link = link || '';
}

// ---------------------------------------------------------------------------------------
// (b) create / edit form
// ---------------------------------------------------------------------------------------

function readMovieForm() {
    const f = document.getElementById('movie-form');
    const text = name => (f[name].value.trim() === '' ? null : f[name].value.trim());
    const number = name => (f[name].value.trim() === '' ? null : Number(f[name].value));
    return {
        title: f.title.value.trim(),
        type: f.type.value,
        releaseYear: number('releaseYear'),
        runtimeMinutes: number('runtimeMinutes'),
        genre: text('genre'),
        synopsis: text('synopsis'),
        posterUrl: text('posterUrl'),
    };
}

// returns errors in the SAME shape as the API's 422 details: [{field, message}]
function validateMovie(m) {
    const errors = [];
    const add = (field, message) => errors.push({ field, message });

    if (m.title === '') add('title', 'is required');
    else if (m.title.length > MOVIE_RULES.title.max) add('title', `must be at most ${MOVIE_RULES.title.max} characters`);

    if (!['movie', 'series'].includes(m.type)) add('type', 'must be movie or series');

    for (const field of ['releaseYear', 'runtimeMinutes']) {
        const { min, max } = MOVIE_RULES[field];
        if (m[field] !== null && (!Number.isInteger(m[field]) || m[field] < min || m[field] > max)) {
            add(field, `must be a whole number from ${min} to ${max}`);
        }
    }

    for (const field of ['genre', 'synopsis', 'posterUrl']) {
        if (m[field] !== null && m[field].length > MOVIE_RULES[field].max) {
            add(field, `must be at most ${MOVIE_RULES[field].max} characters`);
        }
    }
    if (m.posterUrl !== null && !/^https?:\/\/\S+$/i.test(m.posterUrl)) add('posterUrl', 'must be an http or https URL');

    return errors;
}

// marks each listed field red with its message (used for browser AND server errors)
function showFieldErrors(errors) {
    const f = document.getElementById('movie-form');
    f.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
    f.querySelectorAll('.invalid-feedback').forEach(el => { el.textContent = ''; });

    for (const { field, message } of errors) {
        const input = f.elements[field];
        if (!input) continue;
        input.classList.add('is-invalid');
        const feedback = f.querySelector(`[data-feedback="${field}"]`);
        if (feedback) feedback.textContent = message;
    }
}

async function submitMovie(event) {
    event.preventDefault();
    const f = event.target;
    const box = document.getElementById('movie-form-status');
    const movie = readMovieForm();
    const id = f.dataset.editId;

    // 1. browser checks first (unless the demo box is ticked, to show the API's own 422)
    if (!document.getElementById('skip-client-checks').checked) {
        const errors = validateMovie(movie);
        showFieldErrors(errors);
        if (errors.length) {
            box.innerHTML = `<div class="alert alert-warning py-2 mb-0">Fix the ${errors.length} highlighted field(s). Nothing was sent.</div>`;
            return;
        }
    } else {
        showFieldErrors([]);
    }

    // 2. send it: POST for a new movie, PUT (full replacement) when editing
    const button = f.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        if (id) {
            const { data } = await api('PUT', `/v1/movies/${id}`, movie);
            showSuccess(box, `Updated movie #${data.id} "${data.title}".`);
        } else {
            const { data, headers } = await api('POST', '/v1/movies', movie);
            showSuccess(box, `Created movie #${data.id} "${data.title}" (Location: ${headers.get('Location')}).`);
        }
        resetMovieForm(false);
        loadMovies(movies.currentUrl ?? movieQueryFromFilters());
    } catch (err) {
        // 3. the API's 422: same field markers as the browser checks, plus the full error box
        showFieldErrors(err.details);
        showError(box, err);
    } finally {
        button.disabled = false;
    }
}

function editMovie(id) {
    const m = movies.pageMovies[id];
    if (!m) return;
    const f = document.getElementById('movie-form');
    f.dataset.editId = String(id);
    f.title.value = m.title ?? '';
    f.type.value = m.type;
    f.releaseYear.value = m.releaseYear ?? '';
    f.runtimeMinutes.value = m.runtimeMinutes ?? '';
    f.genre.value = m.genre ?? '';
    f.synopsis.value = m.synopsis ?? '';
    f.posterUrl.value = m.posterUrl ?? '';
    document.getElementById('movie-form-title').textContent = `Edit movie #${id} (PUT)`;
    document.getElementById('movie-cancel-edit').classList.remove('d-none');
    showFieldErrors([]);
    document.getElementById('movie-form-status').innerHTML = '';
    f.scrollIntoView({ behavior: 'smooth', block: 'start' });
    f.title.focus();
}

function resetMovieForm(clearStatus = true) {
    const f = document.getElementById('movie-form');
    f.reset();
    delete f.dataset.editId;
    document.getElementById('movie-form-title').textContent = 'Add a movie (POST)';
    document.getElementById('movie-cancel-edit').classList.add('d-none');
    showFieldErrors([]);
    if (clearStatus) document.getElementById('movie-form-status').innerHTML = '';
}

// ---------------------------------------------------------------------------------------
// (c) delete, with an inline "Confirm?" step instead of a browser pop-up
// ---------------------------------------------------------------------------------------

async function deleteMovie(button) {
    const id = button.dataset.delete;
    const box = document.getElementById('movie-list-status');

    if (button.dataset.armed !== 'yes') {
        button.dataset.armed = 'yes';
        button.textContent = 'Confirm?';
        button.classList.replace('btn-outline-danger', 'btn-danger');
        setTimeout(() => {   // disarm after 4 seconds
            if (!button.isConnected) return;
            button.dataset.armed = '';
            button.textContent = 'Delete';
            button.classList.replace('btn-danger', 'btn-outline-danger');
        }, 4000);
        return;
    }

    button.disabled = true;
    try {
        await api('DELETE', `/v1/movies/${id}`);
        if (document.getElementById('movie-form').dataset.editId === id) resetMovieForm();
        await loadMovies(movies.currentUrl);
        box.insertAdjacentHTML('afterbegin', `<div class="alert alert-success py-2 mb-2">Deleted movie #${esc(id)} (204), with its reviews and watchlist entries.</div>`);
    } catch (err) {
        showError(box, err);
        button.disabled = false;
    }
}

// ---------------------------------------------------------------------------------------
// wiring
// ---------------------------------------------------------------------------------------

document.getElementById('movie-filters').addEventListener('submit', e => {
    e.preventDefault();
    loadMovies(movieQueryFromFilters());
});
document.getElementById('movie-filters').addEventListener('reset', () => {
    setTimeout(() => loadMovies(movieQueryFromFilters()));   // after the browser clears the inputs
});

for (const id of ['movie-prev', 'movie-next']) {
    document.getElementById(id).addEventListener('click', e => {
        if (e.currentTarget.dataset.link) loadMovies(e.currentTarget.dataset.link);
    });
}

document.querySelector('#movie-table tbody').addEventListener('click', e => {
    const edit = e.target.closest('[data-edit]');
    const del = e.target.closest('[data-delete]');
    if (edit) editMovie(Number(edit.dataset.edit));
    if (del) deleteMovie(del);
});

document.getElementById('movie-form').addEventListener('submit', submitMovie);
document.getElementById('movie-cancel-edit').addEventListener('click', () => resetMovieForm());

loadMovies(movieQueryFromFilters());
