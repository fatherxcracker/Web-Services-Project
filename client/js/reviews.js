// Reviews section of the client dashboard (Deven's resource):
//   (a) paginated + filtered list with Previous/Next   GET    /v1/movies/{id}/reviews?page=&limit=&minRating=&userId=
//   (b) create / edit form with client-side checks     POST   /v1/movies/{id}/reviews, PUT /v1/reviews/{id}
//       and the API's 422 field errors shown on the form
//   (c) a Delete button for each review id             DELETE /v1/reviews/{id}
// Uses api(), esc(), showError() and showSuccess() from js/api.js.

const REVIEW_PAGE_SIZE = 5;

// same limits as the API (ReviewController)
const REVIEW_RULES = { ratingMin: 1, ratingMax: 10, bodyMax: 500 };

const reviews = {
    movieId: null,        // movie whose reviews are on screen
    page: 1,              // current page
    totalPages: 0,
    pageReviews: {},      // id -> review, for filling the edit form
};

// ---------------------------------------------------------------------------------------
// movie selector (reviews belong to one movie)
// ---------------------------------------------------------------------------------------

async function loadMovieSelector() {
    const select = document.getElementById('rv-movie');
    const box = document.getElementById('rv-list-status');
    try {
        const { data: body } = await api('GET', '/v1/movies?limit=50&sort=id&order=asc');
        select.innerHTML = body.data.map(m => `<option value="${m.id}">${esc(m.title)} (#${m.id})</option>`).join('');
        if (body.data.length > 0) {
            reviews.movieId = Number(select.value);
            loadReviews(1);
        } else {
            box.innerHTML = '<p class="text-secondary mb-0">No movies in the database.</p>';
        }
    } catch (err) {
        showError(box, err);
    }
}

// ---------------------------------------------------------------------------------------
// (a) list
// ---------------------------------------------------------------------------------------

// builds /v1/movies/{id}/reviews?page=..&limit=..&minRating=..&userId=..
function reviewUrl(page) {
    const f = document.getElementById('rv-filters');
    const params = new URLSearchParams({ page: String(page), limit: String(REVIEW_PAGE_SIZE) });
    if (f.minRating.value) params.set('minRating', f.minRating.value);
    if (f.userId.value.trim()) params.set('userId', f.userId.value.trim());
    return `/v1/movies/${reviews.movieId}/reviews?` + params.toString();
}

async function loadReviews(page) {
    const box = document.getElementById('rv-list-status');
    const tbody = document.querySelector('#rv-table tbody');
    box.innerHTML = '<p class="text-secondary small mb-0">Loading…</p>';

    try {
        const { data: body } = await api('GET', reviewUrl(page));
        const meta = body.metadata;

        // deleted the last review of the last page: step back one page
        if (body.data.length === 0 && meta.page > 1 && meta.totalPages > 0) {
            return loadReviews(meta.totalPages);
        }

        reviews.page = meta.page;
        reviews.totalPages = meta.totalPages;
        reviews.pageReviews = {};
        body.data.forEach(r => { reviews.pageReviews[r.id] = r; });

        tbody.innerHTML = body.data.map(r => `
            <tr>
                <td>${r.id}</td>
                <td>user #${r.userId}</td>
                <td><span class="text-cc">★</span> ${r.rating}/10</td>
                <td>${esc(r.body)}</td>
                <td class="text-end text-nowrap">
                    <button class="btn btn-sm btn-outline-light" data-rv-edit="${r.id}">Edit</button>
                    <button class="btn btn-sm btn-outline-danger" data-rv-delete="${r.id}">Delete</button>
                </td>
            </tr>`).join('');

        box.innerHTML = meta.totalItems === 0
            ? '<p class="text-secondary mb-0">No reviews match these filters.</p>'
            : `<p class="text-secondary small mb-0">Page ${meta.page} of ${meta.totalPages} · ${meta.totalItems} reviews</p>`;

        // the reviews API sends page numbers (no links), so Previous/Next work from them
        document.getElementById('rv-prev').disabled = meta.page <= 1;
        document.getElementById('rv-next').disabled = meta.page >= meta.totalPages;
    } catch (err) {
        tbody.innerHTML = '';
        document.getElementById('rv-prev').disabled = true;
        document.getElementById('rv-next').disabled = true;
        showError(box, err);
    }
}

// ---------------------------------------------------------------------------------------
// (b) create / edit form
// ---------------------------------------------------------------------------------------

function readReviewForm() {
    const f = document.getElementById('rv-form');
    const number = name => (f[name].value.trim() === '' ? null : Number(f[name].value));
    return {
        rating: number('rating'),
        body: f.body.value.trim(),
    };
}

// returns errors in the SAME shape as the API's 422 details: [{field, message}]
// the author is not a form field any more: the API takes it from the login token
function validateReview(r) {
    const errors = [];
    const add = (field, message) => errors.push({ field, message });

    if (!Number.isInteger(r.rating) || r.rating < REVIEW_RULES.ratingMin || r.rating > REVIEW_RULES.ratingMax) {
        add('rating', `is required and must be a whole number from ${REVIEW_RULES.ratingMin} to ${REVIEW_RULES.ratingMax}`);
    }
    if (r.body === '') add('body', 'is required and must be a non-empty string');
    else if (r.body.length > REVIEW_RULES.bodyMax) add('body', `must be at most ${REVIEW_RULES.bodyMax} characters`);

    return errors;
}

// marks each listed field red with its message (used for browser AND server errors)
function showReviewFieldErrors(errors) {
    const f = document.getElementById('rv-form');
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

async function submitReview(event) {
    event.preventDefault();
    const f = event.target;
    const box = document.getElementById('rv-form-status');
    const review = readReviewForm();
    const id = f.dataset.editId;

    // 1. browser checks first (unless the demo box is ticked, to show the API's own 422)
    if (!document.getElementById('rv-skip-checks').checked) {
        const errors = validateReview(review);
        showReviewFieldErrors(errors);
        if (errors.length) {
            box.innerHTML = `<div class="alert alert-warning py-2 mb-0">Fix the ${errors.length} highlighted field(s). Nothing was sent.</div>`;
            return;
        }
    } else {
        showReviewFieldErrors([]);
    }

    // 2. send it: POST for a new review, PUT (rating + body) when editing
    const button = f.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        if (id) {
            const { data } = await api('PUT', `/v1/reviews/${id}`, { rating: review.rating, body: review.body });
            showSuccess(box, `Updated review #${data.id}.`);
        } else {
            const { data, headers } = await api('POST', `/v1/movies/${reviews.movieId}/reviews`, review);
            showSuccess(box, `Created review #${data.id} (Location: ${headers.get('Location')}).`);
        }
        resetReviewForm(false);
        loadReviews(reviews.page);
    } catch (err) {
        // 3. the API's 422: same field markers as the browser checks, plus the full error box
        showReviewFieldErrors(err.details);
        showError(box, err);
    } finally {
        button.disabled = false;
    }
}

function editReview(id) {
    const r = reviews.pageReviews[id];
    if (!r) return;
    const f = document.getElementById('rv-form');
    f.dataset.editId = String(id);
    f.rating.value = r.rating;
    f.body.value = r.body ?? '';
    document.getElementById('rv-form-title').textContent = `Edit review #${id} (PUT)`;
    document.getElementById('rv-cancel-edit').classList.remove('d-none');
    showReviewFieldErrors([]);
    document.getElementById('rv-form-status').innerHTML = '';
    f.scrollIntoView({ behavior: 'smooth', block: 'start' });
    f.rating.focus();
}

function resetReviewForm(clearStatus = true) {
    const f = document.getElementById('rv-form');
    f.reset();
    delete f.dataset.editId;
    document.getElementById('rv-form-title').textContent = 'Add a review (POST)';
    document.getElementById('rv-cancel-edit').classList.add('d-none');
    showReviewFieldErrors([]);
    if (clearStatus) document.getElementById('rv-form-status').innerHTML = '';
}

// ---------------------------------------------------------------------------------------
// (c) delete, with an inline "Confirm?" step instead of a browser pop-up
// ---------------------------------------------------------------------------------------

async function deleteReview(button) {
    const id = button.dataset.rvDelete;
    const box = document.getElementById('rv-list-status');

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
        await api('DELETE', `/v1/reviews/${id}`);   // 204: no body
        if (document.getElementById('rv-form').dataset.editId === id) resetReviewForm();
        await loadReviews(reviews.page);
        box.insertAdjacentHTML('afterbegin', `<div class="alert alert-success py-2 mb-2">Deleted review #${esc(id)} (204).</div>`);
    } catch (err) {
        showError(box, err);
        button.disabled = false;
    }
}

// ---------------------------------------------------------------------------------------
// wiring
// ---------------------------------------------------------------------------------------

document.getElementById('rv-movie').addEventListener('change', e => {
    reviews.movieId = Number(e.target.value);
    resetReviewForm();
    loadReviews(1);
});

document.getElementById('rv-filters').addEventListener('submit', e => {
    e.preventDefault();
    loadReviews(1);
});
document.getElementById('rv-filters').addEventListener('reset', () => {
    setTimeout(() => loadReviews(1));   // after the browser clears the inputs
});

document.getElementById('rv-prev').addEventListener('click', () => loadReviews(reviews.page - 1));
document.getElementById('rv-next').addEventListener('click', () => loadReviews(reviews.page + 1));

document.querySelector('#rv-table tbody').addEventListener('click', e => {
    const edit = e.target.closest('[data-rv-edit]');
    const del = e.target.closest('[data-rv-delete]');
    if (edit) editReview(Number(edit.dataset.rvEdit));
    if (del) deleteReview(del);
});

// who the review will be written as (the API reads this from the token, not from the form)
function showReviewAuthor() {
    const user = currentUser();
    document.getElementById('rv-author').innerHTML = user
        ? `Author: <b>${esc(user.username)}</b> (from your login)`
        : 'Not logged in: saving will be refused with 401. Log in above.';
}
document.addEventListener('auth:change', showReviewAuthor);
showReviewAuthor();

document.getElementById('rv-form').addEventListener('submit', submitReview);
document.getElementById('rv-cancel-edit').addEventListener('click', () => resetReviewForm());

loadMovieSelector();