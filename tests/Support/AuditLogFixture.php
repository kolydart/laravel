<?php

namespace Kolydart\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * An audit log model that lives outside `App\`, so it never collides with the
 * `App\Models\AuditLog` stubs other tests define. Tests point
 * `kolydart.audit_log.model` at it.
 */
class AuditLogFixture extends Model
{
    protected $table = 'audit_logs';

    protected $guarded = [];

    protected $casts = ['properties' => 'array'];
}
