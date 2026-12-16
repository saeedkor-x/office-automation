# Services Module — Phases 1–4 Design

This document records the inspection findings and the design decisions for the
Services module before implementation. It is intentionally written for a junior
Laravel developer: every non-obvious rule explains why it exists.

## 1. Existing project baseline

- Laravel `13.45`, PHP `>= 8.4.1`, Laravel Sanctum `^4`, PHPUnit `12`.
- API routes live in `routes/api.php`; middleware aliases are registered in
  `bootstrap/app.php`.
- Authentication is already complete:
  - session-based Sanctum SPA authentication (`statefulApi()`);
  - `auth:sanctum` protects authenticated routes;
  - `active` (`EnsureUserIsActive`) blocks deactivated accounts;
  - `admin` (`AdminMiddleware`) checks `User::isAdmin()`.
- Models already present: `User`, `Service`, `Announcement`, `Ticket`,
  `TicketAttachment`.
- Existing `services` table columns: `id`, `title`, `description`,
  `required_docs` (JSON), `price`, `is_active`, timestamps.
- Existing public routes: `GET /api/services`, `GET /api/services/{service}`.
- Existing admin service routes: `POST/PUT/DELETE /api/services...`. These will
  be replaced by the new `/api/admin/services` endpoints so there is only one
  service-management contract.
- Responses are JSON. `JsonResource::withoutWrapping()` is enabled. Paginated
  admin lists return `data`, `meta`, `links`; single resources are returned
  directly.
- Uploads for tickets currently use the `public` disk. That is existing
  behaviour and is left untouched. New sensitive submission files will use the
  private `local` disk.
- Tests use PHPUnit + `RefreshDatabase` against in-memory SQLite (`phpunit.xml`).
  This is safe and does not touch the MariaDB development database.
- The MariaDB server was not running during inspection, so no migration was
  applied to it. No destructive command was executed.
- Authentication and user management are treated as complete and will not be
  redesigned.

## 2. Scope decisions

Implemented now: categories, services, dynamic form builder, submissions.

Not implemented now: tickets/workflow, submission status tracking, staff
assignment, admin responses, notifications, complete file-management UI,
retention jobs.

Existing `price` and `required_docs` columns are preserved as legacy catalog
metadata so existing data and functionality are not lost.

## 3. Database design

### `categories`

Represents a public service category.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `title` | string(255) | required |
| `description` | text nullable | |
| `is_active` | boolean, default true, indexed | public visibility |
| timestamps | | |

### `category_service`

Many-to-many pivot. A service can belong to many categories; a category can
contain many services.

| Column | Type | Notes |
|---|---|---|
| `category_id` | FK -> categories, cascade delete | pivot row only |
| `service_id` | FK -> services, cascade delete | pivot row only |
| timestamps | | |

Primary key: (`category_id`, `service_id`).

Deleting a category deletes only pivot rows. The application refuses to delete
a category while any service (including an archived service) still references
it. This protects catalog history and prevents accidental classification loss.

### Changes to `services`

Add:

| Column | Type | Notes |
|---|---|---|
| `image_path` | string nullable | public display image path |
| `conditions` | text nullable | conditions/instructions shown to users |
| `deleted_at` | timestamp nullable, indexed | Laravel SoftDeletes archive marker |

Existing columns are not removed or altered. Services are archived with soft
deletion: public queries exclude them, admin queries include them with
`withTrashed()`, and `tickets`/submissions keep their foreign keys.

A service is publicly visible only when it is active, not archived, and at
least one of its categories is active. Deactivating a category does not modify
the service, its status, or its archived state; it only removes the service
from the public catalog when no other active category keeps it visible.

### `service_form_versions`

An immutable snapshot of a service form. A service always starts at version 1.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `service_id` | FK -> services, cascade on delete | |
| `version_number` | unsigned int | starts at 1 |
| timestamps | | |

Unique: (`service_id`, `version_number`).

Old versions are never edited once a submission references them. If the current
version already has submissions, the next admin change clones the current
version into a new version first (copy-on-write). The current version is derived
with Eloquent `latestOfMany('version_number')`, so no circular
`services.current_form_version_id` column is needed.

### `service_form_fields`

Field definitions belonging to one form version.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `form_version_id` | FK -> service_form_versions, cascade | |
| `key` | string(64) | stable machine key used in submissions |
| `label` | string(255) | human label |
| `type` | string(20) | `text`, `number`, `textarea`, `select`, `radio`, `checkbox`, `file` |
| `is_required` | boolean, default false | |
| `placeholder` | string(255) nullable | |
| `help_text` | text nullable | |
| `options` | JSON nullable | list of `{value, label}` for selectable types |
| `validation` | JSON nullable | type-specific server-side constraints |
| `sort_order` | unsigned int | deterministic order |
| timestamps | | |

Unique: (`form_version_id`, `key`). Index: (`form_version_id`, `sort_order`).

Validation configuration by type:

- `text`, `textarea`: `min_length`, `max_length`
- `number`: `min`, `max`
- `file`: `max_size_mb` (per file, in MB), `min_files`, `max_files`,
  `allowed_mimes`
- `select`, `radio`: no validation config; `options` are required
- `checkbox`: `min_selections`, `max_selections`; `options` are required and
  the response stores an array of selected option values
- The admin configuration is validated: `min_files <= max_files`, required
  file fields need `min_files >= 1`, `min_selections <= max_selections <=`
  option count, and duplicate/invalid option values or allowed MIME types are
  rejected.
- Optional file fields accept zero files; when files are supplied, the
  configured minimum count still applies.
- One file field may store multiple files; each file is validated
  individually for MIME type and `max_size_mb`.

`key` is immutable after creation. Renaming the human `label` later does not
affect old submissions, because old submissions point at immutable old version
fields.

### `service_submissions`

One submitted form. Multiple submissions per user/service are allowed; the
requirements do not justify a unique constraint.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `service_id` | FK -> services, restrict delete | denormalised for filtering and history |
| `user_id` | FK -> users, cascade on delete, indexed | deleting a user deletes their submission data; do not use `nullOnDelete` |
| `form_version_id` | FK -> service_form_versions, restrict delete | exact form used |
| timestamps | | `created_at` is the submission time |

Indexes: (`user_id`, `created_at`), (`service_id`, `created_at`),
`form_version_id`.

No status column, assignment, or workflow fields: those belong to Tickets.

### `service_submission_answers`

One answer row per answered field.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `submission_id` | FK -> service_submissions, cascade | |
| `field_id` | FK -> service_form_fields, restrict delete | old version field |
| `value` | JSON nullable | scalar or array depending on type |
| timestamps | | |

Unique: (`submission_id`, `field_id`).

Because `field_id` points into the immutable form version, the original label,
type, options, and order remain available forever.

### `service_submission_files`

Metadata for files uploaded through `file` fields.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `submission_id` | FK -> service_submissions, cascade | |
| `field_id` | FK -> service_form_fields, restrict delete | |
| `disk` | string(50), default `local` | private disk |
| `path` | string | internal private storage path |
| `original_name` | string | display name |
| `mime_type` | string nullable | detected type |
| `size_bytes` | unsigned bigint | |
| timestamps | | |

Index: (`submission_id`, `field_id`) is non-unique so one file field can hold
multiple files.

File paths are never returned directly and the private disk never exposes a
public URL. API responses expose metadata plus an authenticated `download_url`.
Downloads are served by `ServiceSubmissionFileController`, which checks the
submission policy (owner or admin) and that the file belongs to the submission.
Admin downloads use the admin route; user downloads use the user route.

## 4. Form versioning strategy

**Selected strategy: immutable, versioned form snapshots + copy-on-write.**

- Every service has one or more `service_form_versions`.
- A version owns its `service_form_fields`.
- Field CRUD endpoints operate on the service's current version.
- If the current version has no submissions, edits happen in place.
- If the current version has at least one submission, the manager clones the
  current version to a new `version_number`, then applies the change to the new
  version.
- A submission stores `form_version_id`; answers reference field IDs from that
  exact version.
- Old versions and their fields are never mutated by later edits.

Why this approach:

- It directly satisfies “old submissions must display the original field
  definition”.
- It keeps submissions normalised and queryable.
- A JSON snapshot alone would preserve history but lose relational integrity;
  mutable field references alone would corrupt history.
- The copy-on-write rule avoids creating a new version on every trivial edit
  before any submission exists.

Trade-off: after a submission exists, a field edit returns a new field ID
because the new version owns new field rows. The API response includes the new
`form_version_id` and `id`; clients should reload the form after edits.

## 5. Authorization rules

- Public categories/services/forms: no authentication; only active
  categories and active, non-archived services with at least one active
  category are visible. Public service payloads include only active
  categories.
- Submitting and “my submissions”: `auth:sanctum` + `active`.
- Admin catalog operations: `auth:sanctum` + `active` + `admin`.
- Submission ownership: `ServiceSubmissionPolicy::view` allows the owner or an
  admin. Other users receive `403`.
- Submission file downloads use the same policy plus a check that the file
  belongs to the requested submission. Archived/inactive services do not hide
  submissions or files from the admin endpoints.
- Admin routes already enforce the admin role through the existing `admin`
  middleware; the policy adds defence in depth for submission detail.
- Account deletion: `UserAccountDeleter` removes the user's session rows and
  deletes the user inside a database transaction. Foreign keys cascade to
  submissions, answers, and file metadata. Stored private files are deleted
  from their disk only after the transaction commits; filesystem failures are
  logged/reported without rolling back or failing the account deletion, so
  database rows never point at files that were removed early. Other users'
  submissions, services, and form versions are untouched.

## 6. API contract (Phases 1–4)

All errors are JSON. Validation errors return `422` with `errors`.
Authentication failures return `401`; admin-only failures return `403`;
missing/inactive/archived public resources return `404`; unsafe conflicts
return `409`.

### Categories — admin

| Method | URL | Body / notes |
|---|---|---|
| GET | `/api/admin/categories` | paginated; includes inactive |
| POST | `/api/admin/categories` | `title` required, `description` nullable, `is_active` boolean |
| GET | `/api/admin/categories/{category}` | includes `services_count` |
| PUT/PATCH | `/api/admin/categories/{category}` | `title`/`description` optional |
| PATCH | `/api/admin/categories/{category}/status` | `is_active` required boolean |
| DELETE | `/api/admin/categories/{category}` | `409` if any service (including archived) uses it |

### Categories — public

| Method | URL | Notes |
|---|---|---|
| GET | `/api/categories` | active categories only, array |
| GET | `/api/categories/{category}` | active only; includes active services |

### Services — admin

| Method | URL | Body / notes |
|---|---|---|
| GET | `/api/admin/services` | paginated; includes inactive and archived |
| POST | `/api/admin/services` | multipart; `title`, `description`, `conditions`, `category_ids` min 1, `is_active`, optional `image`, optional legacy `price`/`required_docs`, and `fields` min 1 |
| GET | `/api/admin/services/{service}` | includes categories and current form version/fields; archived allowed |
| PUT/PATCH | `/api/admin/services/{service}` | partial service info/categories/image; not archived |
| PATCH | `/api/admin/services/{service}/status` | `is_active` boolean |
| DELETE | `/api/admin/services/{service}` | soft-delete/archive; submissions untouched |
| GET | `/api/admin/services/{service}/fields` | current form version and ordered fields |
| POST | `/api/admin/services/{service}/fields` | full field definition; creates version 1 if legacy service has none |
| GET | `/api/admin/services/{service}/fields/{field}` | current version only |
| PUT/PATCH | `/api/admin/services/{service}/fields/{field}` | full definition; `key` immutable |
| DELETE | `/api/admin/services/{service}/fields/{field}` | `409` if it is the last field |
| PUT | `/api/admin/services/{service}/fields/reorder` | `field_ids` must list every current field exactly once |

### Services — public

| Method | URL | Notes |
|---|---|---|
| GET | `/api/services` | active, non-archived, with at least one active category; array |
| GET | `/api/services/{service}` | same visibility rules as the list; only active categories included; else 404 |
| GET | `/api/services/{service}/form` | current form version + ordered fields; same visibility rules; 404 if unavailable |

### Submissions — user

`POST /api/services/{service}/submissions` (auth + active, multipart when files):

```json
{
  "form_version_id": 3,
  "answers": {
    "full_name": "Jane Doe",
    "age": 21,
    "gender": "female",
    "interests": ["books", "music"]
  },
  "files": {
    "documents": ["<uploaded file>", "<uploaded file>"]
  }
}
```

Rules:

- service must be active, not archived, and have at least one active category;
- `form_version_id` must equal the service's current version (stale forms are
  rejected);
- unknown answer/file keys are rejected;
- required fields are enforced;
- values are validated against type and configuration, including checkbox
  selection count and uniqueness;
- file fields use `files[field_key]`, not `answers[field_key]`; the value may
  be one uploaded file or an array of files;
- one file field accepts multiple files subject to `min_files`/`max_files`;
  each file is validated server-side for MIME type and size and stored on the
  private `local` disk;
- optional file fields accept zero files;
- invalid upload shapes are rejected;
- multiple submissions per user/service are allowed.

| Method | URL | Notes |
|---|---|---|
| GET | `/api/me/service-submissions` | paginated own submissions |
| GET | `/api/me/service-submissions/{submission}` | owner only; detail with historical field definitions |
| GET | `/api/me/service-submissions/{submission}/files/{file}` | owner only; streams the private file |

### Submissions — admin

| Method | URL | Notes |
|---|---|---|
| GET | `/api/admin/service-submissions` | paginated office submissions (including archived/inactive services) |
| GET | `/api/admin/service-submissions/{submission}` | detail with historical definitions, user, service |
| GET | `/api/admin/service-submissions/{submission}/files/{file}` | admin only; streams the private file |

Submission detail shape (abridged):

```json
{
  "id": 10,
  "service": {"id": 2, "title": "Student service"},
  "user": {"id": 5, "name": "Jane", "phone": "0912..."},
  "form_version": {"id": 3, "version_number": 2},
  "submitted_at": "2026-12-13T10:00:00+00:00",
  "fields": [
    {"key": "student_number", "label": "Student Number", "type": "text", "value": "123"},
    {"key": "id_image", "label": "ID image", "type": "file", "value": null,
     "files": [{"id": 1, "original_name": "id.png", "mime_type": "image/png",
                "size_bytes": 1200,
                "download_url": "http://localhost/api/me/service-submissions/10/files/1"}]}
  ]
}
```

Private `path`/`disk` values are not exposed; only the authenticated
`download_url` is returned. Admin responses point at the admin download route.

## 7. Implementation order

1. Enums, migrations, models, factories.
2. Field-definition validation support + Form Requests.
3. Catalog/form/submission services (business logic).
4. API Resources.
5. Controllers and routes.
6. Feature tests, run with PHP 8.4 against in-memory SQLite.

No `migrate:fresh`, `db:wipe`, table drop, truncate, or MariaDB destructive
command will be run.
