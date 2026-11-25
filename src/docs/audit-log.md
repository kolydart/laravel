# Audit entries written by controllers

`Auditable` records `create`, `update` and `delete` from model events. A page view or a file download has no event, so a controller says so itself, with one call:

```php
use Kolydart\Laravel\App\Support\AuditLogger;

AuditLogger::record(
    string $description,             // view | bitstream | export
    ?Model $subject = null,
    ?string $subjectType = null,     // only when $subject is null
    array $properties = [],          // the key, when there is no model
    bool $oncePerDay = true,
): void
```

`Auditable` is unchanged. It still writes without a user (console, seeders, an explicit `$user_id`); `AuditLogger` never does.

## When to call it

Last, after the 403/404/`is_file` checks and just before the `return`: a refused request, or one that finds nothing, leaves no trace. There is no middleware and no route list; the call is explicit, so the entry is where the code that decided to serve is.

## What is written

| | With a model | Without a model |
|---|---|---|
| `subject_type` | the model's class | `$subjectType`, the class that stands for the subject (e.g. `GuidePage::class`) |
| `subject_id` | the model's key | `null` |
| `properties` | `file_name` for a `Spatie\MediaLibrary\MediaCollections\Models\Media` or any subclass; `[]` for any other model | `$properties` as given, e.g. `['slug' => 'intro']` |
| `user_id` | `auth()->id()` | same |
| `host` | the client IP, unless `audit-log.store_ip` is `false` | same |

**Nothing is written without a signed-in user**, or when no audit log model is found.

## Once a day

With `$oncePerDay` (the default) a second call the same day is ignored when `description`, `subject_type`, `user_id` and the day match, plus `subject_id` with a model. Without a model, the entries of that day are compared on `properties` in PHP, because the column is `text` in some projects and `json` in others. The day comes from `now()`, so `Carbon::setTestNow()` works. Use `oncePerDay: false` where every occurrence counts, such as an export.

There is no lock. Two requests that arrive together (two pages of one book, say) can both pass the check and write two entries. That is accepted.

## Configuration

```php
// config/kolydart.php
'audit_log' => [
    'model' => null,   // null => App\Models\AuditLog, else App\AuditLog
],
'guide' => [
    'audit' => false,  // `view` of a page, in GuideController::show()
],
'media' => [
    'audit' => false,  // `bitstream` of an original file, in MediaController::media()
],
```

**A configured model is used on its own.** If `audit_log.model` names a class that does not exist or is not an Eloquent model, `record()` throws `InvalidArgumentException` naming the key, instead of quietly writing to `App\Models\AuditLog`: a typo must not send entries to a table nobody chose. With `null`, the first Eloquent model of `App\Models\AuditLog` and `App\AuditLog` is used; if neither exists nothing is written and a warning is logged, once per request. The throw happens only for a signed-in user, after the guest check.

`mergeConfigFrom()` merges only the top level, so an application with a published `config/kolydart.php` does not get the new keys. The package reads them with an explicit default (`config('kolydart.guide.audit', false)`), so nothing changes until the application adds them.

### `guide.audit`

`GuideController::show()` calls `record('view', null, GuidePage::class, ['slug' => $page->slug])` once the page is found and visible. The index and the images are not recorded.

### `media.audit`

`MediaController::media()` calls `record('bitstream', $media)` once the file exists. Conversions (thumbnails, previews) are never recorded. A `<video>` or `<audio>` element asks for the file's metadata as soon as the page opens, so playback records a `bitstream` without a download, the same as a download does.

## Tests

`tests/App/Support/AuditLoggerTest.php` runs against an in-memory sqlite table with a fixture model outside `App\` (`tests/Support/AuditLogFixture.php`) set through `kolydart.audit_log.model`. The two tests that look up `App\Models\AuditLog` and `App\AuditLog` run in a separate process, since other tests assert that the first does not exist.
