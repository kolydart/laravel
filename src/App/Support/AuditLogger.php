<?php

namespace Kolydart\Laravel\App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The one place a controller records "a signed-in user looked at / downloaded
 * this" in the audit log, when there is no model event to hang it on.
 *
 * It is called explicitly, after the 403/404 checks, just before the response
 * is returned: a request that is refused or finds nothing leaves no trace.
 * `Auditable` stays as it is — it also writes without a user (console,
 * seeders), which this class never does. See src/docs/audit-log.md.
 */
class AuditLogger
{
    /** The request that already got the "no model" warning. */
    private static ?object $warnedRequest = null;

    /**
     * @param  string  $description  view | bitstream | export
     * @param  Model|null  $subject  The record, when there is one.
     * @param  string|null  $subjectType  FQCN standing for the subject; only used when `$subject` is null.
     * @param  array<string, mixed>  $properties  The key of the subject when there is no model.
     * @param  bool  $oncePerDay  One entry per user, subject and description per day.
     */
    public static function record(
        string $description,
        ?Model $subject = null,
        ?string $subjectType = null,
        array $properties = [],
        bool $oncePerDay = true,
    ): void {
        $user = auth()->user();

        if ($user === null) {
            return;
        }

        $auditLog = static::resolveModel();

        if ($auditLog === null) {
            return;
        }

        if ($subject !== null) {
            $subjectType = $subject::class;
            $subjectId = $subject->getKey();
            $properties = $subject instanceof Media ? ['file_name' => $subject->file_name] : [];
        } else {
            $subjectId = null;
        }

        $userId = auth()->id();

        if ($oncePerDay && static::alreadyRecordedToday($auditLog, $description, $subjectType, $subjectId, $userId, $properties)) {
            return;
        }

        $auditLog::create([
            'description' => $description,
            'subject_id' => $subjectId,
            'subject_type' => $subjectType,
            'user_id' => $userId,
            'properties' => $properties,
            'host' => config('audit-log.store_ip', true) ? request()->ip() : null,
        ]);
    }

    /**
     * A configured `kolydart.audit_log.model` is the only candidate: if it is
     * not an Eloquent model it throws, because falling back to another class
     * would write to a table nobody chose. Unset (null), the first Eloquent
     * model of `App\Models\AuditLog` and `App\AuditLog` is used; with neither,
     * nothing is written and a warning is logged (once per request).
     *
     * @return class-string<Model>|null
     *
     * @throws \InvalidArgumentException when the configured class is not a model
     */
    protected static function resolveModel(): ?string
    {
        $configured = config('kolydart.audit_log.model', null);

        if ($configured !== null && $configured !== '') {
            if (! is_string($configured) || ! class_exists($configured) || ! is_subclass_of($configured, Model::class)) {
                throw new \InvalidArgumentException(sprintf(
                    'kolydart.audit_log.model must be the class name of an Eloquent model, got %s.',
                    is_string($configured) ? "'{$configured}'" : get_debug_type($configured)
                ));
            }

            return $configured;
        }

        foreach (['App\Models\AuditLog', 'App\AuditLog'] as $class) {
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                return $class;
            }
        }

        $request = request();

        if (static::$warnedRequest !== $request) {
            static::$warnedRequest = $request;

            Log::warning('AuditLogger found no audit log model (kolydart.audit_log.model, App\Models\AuditLog, App\AuditLog); nothing is recorded.');
        }

        return null;
    }

    /**
     * Without a subject the key lives in `properties`, a `text` column in some
     * projects and `json` in others, so those rows are compared in PHP.
     *
     * @param  class-string<Model>  $auditLog
     * @param  array<string, mixed>  $properties
     */
    protected static function alreadyRecordedToday(
        string $auditLog,
        string $description,
        ?string $subjectType,
        mixed $subjectId,
        mixed $userId,
        array $properties,
    ): bool {
        $query = $auditLog::query()
            ->where('description', $description)
            ->where('subject_type', $subjectType)
            ->where('user_id', $userId)
            ->whereDate('created_at', Carbon::now()->toDateString());

        if ($subjectId !== null) {
            return $query->where('subject_id', $subjectId)->exists();
        }

        $query->whereNull('subject_id');

        foreach ($query->get() as $row) {
            $stored = $row->properties;

            if (is_string($stored)) {
                $stored = json_decode($stored, true);
            }

            if (is_object($stored) && method_exists($stored, 'toArray')) {
                $stored = $stored->toArray();
            }

            if (is_array($stored) && $stored == $properties) {
                return true;
            }
        }

        return false;
    }
}
