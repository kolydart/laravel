<?php

namespace Kolydart\Laravel\Tests\App\Support;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kolydart\Laravel\App\Support\AuditLogger;
use Kolydart\Laravel\Tests\Support\AuditLogFixture;
use Kolydart\Laravel\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * `AuditLogger::record()` against a real in-memory sqlite `audit_logs` table,
 * with a stand-in for `auth()` and the request, and a model outside `App\`.
 */
class AuditLoggerTest extends TestCase
{
    private Capsule $capsule;

    /** The signed-in user's id; null => guest. */
    private ?int $userId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        Container::setInstance($this->app);

        $this->app->instance('config', new Repository([
            'kolydart' => ['audit_log' => ['model' => AuditLogFixture::class]],
        ]));
        $this->app->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.1.2.3']));
        // `auth()` without a guard name returns the manager, which forwards
        // `user()` and `id()` to the default guard: stand in for it.
        $auth = Mockery::mock(AuthFactory::class);
        $auth->shouldReceive('user')->andReturnUsing(fn () => $this->userId === null ? null : new \stdClass);
        $auth->shouldReceive('id')->andReturnUsing(fn () => $this->userId);
        $this->app->instance(AuthFactory::class, $auth);
        $this->app->instance('auth', $auth);

        $this->capsule = new Capsule($this->app);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $this->capsule->schema()->create('audit_logs', function ($table) {
            $table->increments('id');
            $table->string('description');
            $table->unsignedInteger('subject_id')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->text('properties')->nullable();
            $table->string('host', 46)->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Model::unsetConnectionResolver();
        Mockery::close();
        Container::setInstance(null);

        parent::tearDown();
    }

    private function thing(int $id = 5): Model
    {
        return (new AuditedThing)->forceFill(['id' => $id]);
    }

    private function media(string $class = Media::class, int $id = 7): Media
    {
        return (new $class)->forceFill(['id' => $id, 'file_name' => 'book.pdf', 'name' => 'book', 'mime_type' => 'application/pdf']);
    }

    #[Test]
    public function it_writes_one_entry_for_a_signed_in_user(): void
    {
        AuditLogger::record('view', $this->thing());

        $this->assertSame(1, AuditLogFixture::count());

        $row = AuditLogFixture::first();

        $this->assertSame('view', $row->description);
        $this->assertSame(5, (int) $row->subject_id);
        $this->assertSame(AuditedThing::class, $row->subject_type);
        $this->assertSame(1, (int) $row->user_id);
        $this->assertSame('10.1.2.3', $row->host);
        $this->assertSame([], $row->properties);
    }

    #[Test]
    public function it_writes_nothing_for_a_guest(): void
    {
        $this->userId = null;

        AuditLogger::record('view', $this->thing());
        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);

        $this->assertSame(0, AuditLogFixture::count());
    }

    #[Test]
    public function the_same_entry_is_written_once_a_day_and_again_the_next_day(): void
    {
        Carbon::setTestNow('2026-03-01 10:00:00');
        AuditLogger::record('view', $this->thing());
        AuditLogger::record('view', $this->thing());

        $this->assertSame(1, AuditLogFixture::count());

        Carbon::setTestNow('2026-03-02 09:00:00');
        AuditLogger::record('view', $this->thing());

        $this->assertSame(2, AuditLogFixture::count());
    }

    #[Test]
    public function another_user_another_subject_or_another_description_is_a_new_entry(): void
    {
        AuditLogger::record('view', $this->thing());

        $this->userId = 2;
        AuditLogger::record('view', $this->thing());
        AuditLogger::record('view', $this->thing(6));
        AuditLogger::record('bitstream', $this->thing());

        $this->assertSame(4, AuditLogFixture::count());
    }

    #[Test]
    public function once_per_day_can_be_turned_off(): void
    {
        AuditLogger::record('export', null, 'Some\Job', ['filename' => 'a.xlsx'], oncePerDay: false);
        AuditLogger::record('export', null, 'Some\Job', ['filename' => 'a.xlsx'], oncePerDay: false);

        $this->assertSame(2, AuditLogFixture::count());
    }

    #[Test]
    public function the_ip_is_left_out_when_store_ip_is_off(): void
    {
        config(['audit-log.store_ip' => false]);

        AuditLogger::record('view', $this->thing());

        $this->assertNull(AuditLogFixture::first()->host);
    }

    #[Test]
    public function a_media_keeps_only_its_file_name(): void
    {
        AuditLogger::record('bitstream', $this->media());

        $this->assertSame(['file_name' => 'book.pdf'], AuditLogFixture::first()->properties);
        $this->assertSame(Media::class, AuditLogFixture::first()->subject_type);
    }

    #[Test]
    public function a_media_subclass_keeps_only_its_file_name_too(): void
    {
        AuditLogger::record('bitstream', $this->media(CustomMedia::class));

        $this->assertSame(['file_name' => 'book.pdf'], AuditLogFixture::first()->properties);
        $this->assertSame(CustomMedia::class, AuditLogFixture::first()->subject_type);
    }

    #[Test]
    public function without_a_model_the_given_key_is_stored_as_properties(): void
    {
        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);

        $row = AuditLogFixture::first();

        $this->assertNull($row->subject_id);
        $this->assertSame('Some\Page', $row->subject_type);
        $this->assertSame(['slug' => 'a'], $row->properties);
    }

    #[Test]
    public function without_a_model_another_slug_is_a_new_entry_and_the_same_slug_is_not(): void
    {
        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);
        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);

        $this->assertSame(1, AuditLogFixture::count());

        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'b']);

        $this->assertSame(2, AuditLogFixture::count());
    }

    #[Test]
    public function without_a_model_a_properties_column_that_is_a_plain_string_is_compared_too(): void
    {
        // The l_orion column is `text` with no cast: the row yields a JSON string.
        $this->app['config']->set('kolydart.audit_log.model', UncastAuditLog::class);

        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);
        AuditLogger::record('view', null, 'Some\Page', ['slug' => 'a']);

        $this->assertSame(1, UncastAuditLog::count());
        $this->assertSame('{"slug":"a"}', UncastAuditLog::first()->getRawOriginal('properties'));
    }

    #[Test]
    public function a_configured_class_that_is_not_a_model_throws(): void
    {
        $this->app['config']->set('kolydart.audit_log.model', \stdClass::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kolydart.audit_log.model');

        AuditLogger::record('view', $this->thing());
    }

    #[Test]
    public function a_configured_class_that_does_not_exist_throws(): void
    {
        $this->app['config']->set('kolydart.audit_log.model', 'App\Models\AuditLgo');

        $this->expectException(\InvalidArgumentException::class);

        AuditLogger::record('view', $this->thing());
    }

    #[Test]
    public function a_guest_never_reaches_the_model_lookup(): void
    {
        $this->userId = null;
        $this->app['config']->set('kolydart.audit_log.model', \stdClass::class);

        AuditLogger::record('view', $this->thing());

        $this->assertSame(0, AuditLogFixture::count());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function with_no_model_anywhere_nothing_is_written_and_one_warning_is_logged_per_request(): void
    {
        $this->app['config']->set('kolydart.audit_log.model', null);

        $log = Mockery::mock();
        $log->shouldReceive('warning')->once();
        $this->app->instance('log', $log);

        AuditLogger::record('view', $this->thing());
        AuditLogger::record('view', $this->thing(6));

        $this->assertSame(0, AuditLogFixture::count());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function a_configured_model_wins_over_an_existing_app_models_audit_log(): void
    {
        $this->capsule->schema()->create('other_logs', function ($table) {
            $table->increments('id');
            $table->string('description');
            $table->unsignedInteger('subject_id')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->text('properties')->nullable();
            $table->string('host', 46)->nullable();
            $table->timestamps();
        });

        eval('namespace App\Models; class AuditLog extends \Kolydart\Laravel\Tests\Support\AuditLogFixture { protected $table = "other_logs"; }');

        AuditLogger::record('view', $this->thing());

        $this->assertSame(1, AuditLogFixture::count());
        $this->assertSame(0, \App\Models\AuditLog::count());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function it_finds_app_models_audit_log_when_nothing_is_configured(): void
    {
        $this->app['config']->set('kolydart.audit_log.model', null);

        eval('namespace App\Models; class AuditLog extends \Kolydart\Laravel\Tests\Support\AuditLogFixture {}');

        AuditLogger::record('view', $this->thing());

        $this->assertSame(1, \App\Models\AuditLog::count());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function it_finds_app_audit_log_when_app_models_has_none(): void
    {
        $this->app['config']->set('kolydart.audit_log.model', null);

        eval('namespace App; class AuditLog extends \Kolydart\Laravel\Tests\Support\AuditLogFixture {}');

        AuditLogger::record('view', $this->thing());

        $this->assertSame(1, \App\AuditLog::count());
    }
}

class AuditedThing extends Model
{
    protected $guarded = [];
}

class CustomMedia extends Media
{
}

class UncastAuditLog extends Model
{
    protected $table = 'audit_logs';

    protected $guarded = [];

    // A string for `properties` is what a `text` column without a cast takes.
    public function setPropertiesAttribute(mixed $value): void
    {
        $this->attributes['properties'] = json_encode($value);
    }
}
