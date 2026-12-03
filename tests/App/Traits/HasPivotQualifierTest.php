<?php

namespace Kolydart\Laravel\Tests\App\Traits;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Kolydart\Laravel\App\Traits\HasAuditedRelations;
use Kolydart\Laravel\App\Traits\HasPivotQualifier;
use Kolydart\Laravel\Tests\Support\AuditLogFixture;
use Kolydart\Laravel\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Pivot rows of the same pair that differ only in their qualifier column, against
 * a real in-memory sqlite database: `HasPivotQualifier` on the pivot model and
 * `HasAuditedRelations::auditedSyncRoledPivot()` on the parent.
 */
class HasPivotQualifierTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        parent::setUp();

        Container::setInstance($this->app);

        $this->app->instance('config', new Repository([]));
        $this->app->instance('request', Request::create('/'));

        $auth = Mockery::mock(AuthFactory::class);
        $auth->shouldReceive('id')->andReturn(1);
        $this->app->instance(AuthFactory::class, $auth);

        // Models boot once per process: without this, the SoftDeletes hooks and
        // event dispatcher would be those of another test's container.
        Model::clearBootedModels();

        $this->capsule = new Capsule($this->app);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $schema = $this->capsule->schema();

        $schema->create('audit_logs', function ($table) {
            $table->increments('id');
            $table->string('description');
            $table->unsignedInteger('subject_id')->nullable();
            $table->string('subject_type')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->text('properties')->nullable();
            $table->string('host', 46)->nullable();
            $table->timestamps();
        });

        $schema->create('pq_books', function ($table) {
            $table->increments('id');
        });

        $schema->create('pq_people', function ($table) {
            $table->increments('id');
            $table->softDeletes();
        });

        // No id column: the two keys and the qualifier identify a row.
        $schema->create('pq_book_person', function ($table) {
            $table->unsignedInteger('book_id');
            $table->unsignedInteger('person_id');
            $table->string('role')->nullable();
            $table->string('relation')->nullable();
            $table->unsignedInteger('order')->default(0);
        });

        $schema->create('pq_personables', function ($table) {
            $table->unsignedInteger('person_id');
            $table->unsignedInteger('personable_id');
            $table->string('personable_type');
            $table->string('role')->nullable();
            $table->unsignedInteger('order')->default(0);
        });

        $this->capsule->table('pq_books')->insert([['id' => 1], ['id' => 2]]);
        $this->capsule->table('pq_people')->insert([['id' => 10], ['id' => 20], ['id' => 30], ['id' => 40]]);
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Model::clearBootedModels();
        Mockery::close();
        Container::setInstance(null);

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> relation, qualifier column */
    public static function qualifiedPivots(): array
    {
        return [
            'enum cast on role' => ['people', 'role'],
            'custom column without cast' => ['linkedPeople', 'relation'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function syncedRelations(): array
    {
        return [
            ...self::qualifiedPivots(),
            'no pivot model' => ['plainPeople', 'role'],
        ];
    }

    private function book(): PqBook
    {
        return PqBook::query()->findOrFail(1);
    }

    /** @param list<array{int, ?string, int}> $rows person id, qualifier, order */
    private function seedRows(string $column, array $rows): void
    {
        foreach ($rows as [$id, $value, $order]) {
            $this->capsule->table('pq_book_person')->insert([
                'book_id' => 1, 'person_id' => $id, $column => $value, 'order' => $order,
            ]);
        }
        // A row of another parent, which nothing may touch.
        $this->capsule->table('pq_book_person')->insert([
            'book_id' => 2, 'person_id' => 10, $column => 'author', 'order' => 7,
        ]);
    }

    /** @param list<array{int, ?string, int}> $expected */
    private function assertRows(string $column, array $expected): void
    {
        $rows = fn (int $book): array => $this->capsule->table('pq_book_person')->where('book_id', $book)
            ->orderBy('order')->orderBy('person_id')->get()
            ->map(fn (object $row): array => [(int) $row->person_id, $row->{$column}, (int) $row->order])
            ->all();

        $this->assertSame($expected, $rows(1));
        $this->assertSame([[10, 'author', 7]], $rows(2), 'The row of another parent changed.');
    }

    /** @param list<array{string, int, string}> $expected action, person id, qualifier */
    private function assertAudit(string $column, array $expected): void
    {
        $actual = AuditLogFixture::query()->orderBy('id')->get()
            ->map(fn (Model $entry): array => [
                $entry->properties['action'], $entry->properties['related_id'], $entry->properties['role'],
            ])->all();

        // The audit payload reads the qualifier only from a column named `role`.
        $this->assertSame(array_map(
            fn (array $row): array => [$row[0], $row[1], $column === 'role' ? $row[2] : null],
            $expected
        ), $actual);
    }

    /**
     * @param  list<array{int, string}>  $rows
     * @return array{attached: array<int>, detached: array<int>, updated: array}
     */
    private function sync(string $relation, string $column, array $rows): array
    {
        return $this->book()->auditedSyncRoledPivot(
            $relation,
            array_map(fn (array $row): array => ['id' => $row[0], $column => $row[1]], $rows),
            $column,
            'author'
        );
    }

    // ── HasPivotQualifier ──────────────────────────────────────────────────

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function detaching_one_value_keeps_the_other(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);

        $this->assertSame(1, $this->book()->{$relation}()->wherePivot($column, 'editor')->detach(10));

        $this->assertRows($column, [[10, 'author', 1]]);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function update_existing_pivot_changes_only_one_row(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);

        $this->book()->{$relation}()->wherePivot($column, 'editor')->updateExistingPivot(10, ['order' => 9]);
        $this->assertRows($column, [[10, 'author', 1], [10, 'editor', 9]]);

        $this->book()->{$relation}()->wherePivot($column, 'editor')->updateExistingPivot(10, [$column => 'translator']);
        $this->assertRows($column, [[10, 'author', 1], [10, 'translator', 9]]);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function saving_and_deleting_a_loaded_pivot_touch_only_its_row(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);
        $pivot = $this->book()->{$relation}()->wherePivot($column, 'editor')->first()->pivot;

        $pivot->order = 9;
        $pivot->save();
        $this->assertRows($column, [[10, 'author', 1], [10, 'editor', 9]]);

        // The WHERE uses the original value; after the save, the new one is the original.
        $pivot->{$column} = 'translator';
        $pivot->save();
        $this->assertRows($column, [[10, 'author', 1], [10, 'translator', 9]]);

        $pivot->{$column} = 'editor';
        $pivot->delete();
        $this->assertRows($column, [[10, 'author', 1]]);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function refreshing_a_loaded_pivot_reads_its_own_row(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);

        $pivot = $this->book()->{$relation}()->wherePivot($column, 'editor')->first()->pivot;

        $this->assertSame(2, (int) $pivot->refresh()->order);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function a_full_detach_removes_every_row_of_the_parent(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2], [20, 'author', 3]]);

        $this->assertSame(3, $this->book()->{$relation}()->detach());

        $this->assertRows($column, []);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function an_attached_pivot_can_be_deleted_before_it_is_loaded_again(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'editor', 2]]);
        $pivot = $this->book()->{$relation}()->newPivot(['book_id' => 1, 'person_id' => 10, $column => 'author', 'order' => 1]);
        $pivot->save();

        $pivot->delete();

        $this->assertRows($column, [[10, 'editor', 2]]);
    }

    #[Test]
    public function the_enum_cast_still_applies_to_the_qualifier(): void
    {
        $this->seedRows('role', [[10, 'author', 1], [10, 'editor', 2]]);

        $pivot = $this->book()->people()->wherePivot('role', 'editor')->first()->pivot;
        $this->assertSame(PqRole::Editor, $pivot->role);

        $pivot->role = PqRole::Translator;
        $pivot->save();
        $this->assertRows('role', [[10, 'author', 1], [10, 'translator', 2]]);

        $this->book()->people()->wherePivot('role', 'author')->updateExistingPivot(10, ['role' => PqRole::Editor]);
        $this->assertRows('role', [[10, 'editor', 1], [10, 'translator', 2]]);
    }

    #[Test]
    #[DataProvider('qualifiedPivots')]
    public function a_row_with_a_null_qualifier_is_a_row_of_its_own(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, null, 1], [10, 'editor', 2]]);
        $pivot = $this->book()->{$relation}()->wherePivotNull($column)->first()->pivot;

        $pivot->order = 0;
        $pivot->save();
        $this->assertRows($column, [[10, null, 0], [10, 'editor', 2]]);

        $pivot->delete();
        $this->assertRows($column, [[10, 'editor', 2]]);
    }

    #[Test]
    public function a_morph_pivot_keeps_the_other_value_and_the_other_type(): void
    {
        $row = ['person_id' => 10, 'personable_id' => 1, 'personable_type' => PqBook::class];
        $this->capsule->table('pq_personables')->insert([
            [...$row, 'role' => 'author', 'order' => 1],
            [...$row, 'role' => 'editor', 'order' => 2],
            [...$row, 'role' => 'editor', 'order' => 3, 'personable_type' => 'other'],
        ]);
        $orders = fn (): array => $this->capsule->table('pq_personables')->orderBy('order')->pluck('order')->map(fn ($order): int => (int) $order)->all();
        $pivot = $this->book()->morphPeople()->wherePivot('role', 'editor')->first()->pivot;

        $pivot->order = 9;
        $pivot->save();
        $this->assertSame([1, 3, 9], $orders());

        $pivot->delete();
        $this->assertSame([1, 3], $orders());
    }

    #[Test]
    public function a_row_with_an_id_is_found_by_its_id(): void
    {
        $this->capsule->schema()->create('pq_identified', function ($table) {
            $table->increments('id');
            $table->unsignedInteger('book_id');
            $table->unsignedInteger('person_id');
            $table->string('role');
            $table->unsignedInteger('order')->default(0);
        });
        $row = ['id' => 1, 'book_id' => 1, 'person_id' => 10, 'role' => 'author', 'order' => 1];
        $this->capsule->table('pq_identified')->insert([$row, [...$row, 'id' => 2]]);
        $pivot = PqRolePivot::fromRawAttributes($this->book(), $row, 'pq_identified', true)
            ->setPivotKeys('book_id', 'person_id');
        // The qualifier of the stored row changes elsewhere.
        $this->capsule->table('pq_identified')->where('id', 1)->update(['role' => 'editor']);

        $pivot->order = 9;
        $pivot->save();

        $this->assertSame([1 => 9, 2 => 1], $this->capsule->table('pq_identified')->pluck('order', 'id')->map(fn ($order): int => (int) $order)->all());
    }

    /** Loads the rows of the pair without their qualifier. */
    private function pivotWithoutQualifier(): Model
    {
        $this->seedRows('role', [[10, 'author', 1], [10, 'editor', 2]]);

        return $this->book()->belongsToMany(PqPerson::class, 'pq_book_person', 'book_id', 'person_id')
            ->using(PqRolePivot::class)->withPivot('order')->first()->pivot;
    }

    #[Test]
    public function setting_the_qualifier_of_a_pivot_loaded_without_it_throws(): void
    {
        $pivot = $this->pivotWithoutQualifier();
        $pivot->role = PqRole::Translator;

        foreach (['save', 'delete'] as $method) {
            try {
                $pivot->{$method}();
                $this->fail("{$method}() did not throw.");
            } catch (\LogicException $e) {
                $this->assertStringContainsString("withPivot('role')", $e->getMessage());
            }
        }

        $this->assertRows('role', [[10, 'author', 1], [10, 'editor', 2]]);
    }

    #[Test]
    public function a_pivot_loaded_without_the_qualifier_saves_other_columns_by_the_two_keys(): void
    {
        $pivot = $this->pivotWithoutQualifier();

        $pivot->order = 9;
        $pivot->save();
        $this->assertRows('role', [[10, 'author', 9], [10, 'editor', 9]]);

        $pivot->delete();
        $this->assertRows('role', []);
    }

    #[Test]
    public function detach_update_and_sync_work_on_a_relation_that_does_not_load_the_qualifier(): void
    {
        $this->seedRows('role', [[10, 'author', 1], [20, 'editor', 2], [30, 'author', 3]]);
        $relation = fn (): BelongsToMany => $this->book()
            ->belongsToMany(PqPerson::class, 'pq_book_person', 'book_id', 'person_id')->using(PqRolePivot::class);

        $relation()->updateExistingPivot(10, ['role' => 'translator']);
        $this->assertRows('role', [[10, 'translator', 1], [20, 'editor', 2], [30, 'author', 3]]);

        $relation()->detach(20);
        $this->assertRows('role', [[10, 'translator', 1], [30, 'author', 3]]);

        $relation()->sync([10 => ['role' => 'editor'], 40 => ['role' => 'author', 'order' => 4]]);
        $this->assertRows('role', [[10, 'editor', 1], [40, 'author', 4]]);
    }

    /** In a `created` event the pivot exists, but its original is not filled yet. */
    #[Test]
    public function a_created_pivot_can_be_refreshed_in_its_created_event(): void
    {
        $this->seedRows('role', [[10, 'editor', 2]]);
        $this->app->make('events')->listen('eloquent.created: '.PqRolePivot::class, fn (Model $pivot) => $pivot->refresh());
        Model::setEventDispatcher($this->app->make('events'));

        $pivot = (new PqRolePivot)->setPivotKeys('book_id', 'person_id')
            ->forceFill(['book_id' => 1, 'person_id' => 10, 'role' => 'author', 'order' => 1]);
        $pivot->save();

        $this->assertSame(1, (int) $pivot->order);
        $this->assertRows('role', [[10, 'author', 1], [10, 'editor', 2]]);
    }

    /**
     * Some Laravel versions run wherePivot()->detach() on a pivot model as direct SQL,
     * which keeps the other rows of the pair; the tests of that loss do not apply there.
     */
    private function skipUnlessDetachDeletesThroughThePivotModel(): void
    {
        $table = fn () => $this->capsule->table('pq_book_person')->where('book_id', 3);
        $row = ['book_id' => 3, 'person_id' => 10];
        $this->capsule->table('pq_books')->insert(['id' => 3]);
        $table()->insert([[...$row, 'role' => 'author'], [...$row, 'role' => 'editor']]);

        PqBook::query()->findOrFail(3)->barePeople()->wherePivot('role', 'editor')->detach(10);

        if ($table()->where('role', 'author')->exists()) {
            $this->markTestSkipped('This Laravel version keeps the other rows of the pair.');
        }
    }

    /** Why the trait exists: this is the behaviour of Laravel, where it has it. */
    #[Test]
    public function without_the_trait_a_pivot_model_removes_every_row_of_the_pair(): void
    {
        $this->skipUnlessDetachDeletesThroughThePivotModel();
        $this->seedRows('role', [[10, 'author', 1], [10, 'editor', 2]]);

        $this->book()->barePeople()->wherePivot('role', 'editor')->detach(10);

        $this->assertRows('role', []);
    }

    // ── auditedSyncRoledPivot ──────────────────────────────────────────────

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_removes_one_of_two_values(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);

        $result = $this->sync($relation, $column, [[10, 'editor']]);

        $this->assertSame(['attached' => [], 'detached' => [10], 'updated' => []], $result);
        $this->assertRows($column, [[10, 'editor', 1]]);
        $this->assertAudit($column, [['detach', 10, 'author']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_removes_rows_of_different_values(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [20, 'editor', 2], [30, 'translator', 3], [40, 'author', 4]]);

        $result = $this->sync($relation, $column, [[40, 'author']]);

        $this->assertSame(['attached' => [], 'detached' => [10, 20, 30], 'updated' => []], $result);
        $this->assertRows($column, [[40, 'author', 1]]);
        $this->assertAudit($column, [['detach', 10, 'author'], ['detach', 20, 'editor'], ['detach', 30, 'translator']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_removes_both_values_of_one_record(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2], [20, 'author', 3]]);

        $this->sync($relation, $column, [[20, 'author']]);

        $this->assertRows($column, [[20, 'author', 1]]);
        $this->assertAudit($column, [['detach', 10, 'author'], ['detach', 10, 'editor']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_keeps_another_value_of_a_removed_record(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [20, 'editor', 2], [20, 'author', 3]]);

        $this->sync($relation, $column, [[20, 'author']]);

        $this->assertRows($column, [[20, 'author', 1]]);
        $this->assertAudit($column, [['detach', 10, 'author'], ['detach', 20, 'editor']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_removes_adds_and_reorders_together(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [20, 'editor', 2], [10, 'editor', 3], [30, 'author', 4]]);

        $result = $this->sync($relation, $column, [[30, 'author'], [40, 'translator'], [10, 'editor']]);

        $this->assertSame(['attached' => [40], 'detached' => [10, 20], 'updated' => []], $result);
        $this->assertRows($column, [[30, 'author', 1], [40, 'translator', 2], [10, 'editor', 3]]);
        $this->assertAudit($column, [['detach', 10, 'author'], ['detach', 20, 'editor'], ['attach', 40, 'translator']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function the_sync_leaves_the_row_of_a_soft_deleted_record(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [20, 'author', 2], [30, 'editor', 5], [40, 'editor', 3]]);
        PqPerson::query()->findOrFail(30)->delete();

        $result = $this->sync($relation, $column, [[20, 'author'], [40, 'editor']]);

        $this->assertSame(['attached' => [], 'detached' => [10], 'updated' => []], $result);
        $this->assertRows($column, [[20, 'author', 1], [40, 'editor', 2], [30, 'editor', 5]]);
        $this->assertAudit($column, [['detach', 10, 'author']]);
    }

    #[Test]
    #[DataProvider('syncedRelations')]
    public function an_unchanged_sync_and_a_reorder_write_no_audit_entry(string $relation, string $column): void
    {
        $this->seedRows($column, [[10, 'author', 1], [10, 'editor', 2]]);

        $this->sync($relation, $column, [[10, 'author'], [10, 'editor']]);
        $this->sync($relation, $column, [[10, 'editor'], [10, 'author']]);

        $this->assertRows($column, [[10, 'editor', 1], [10, 'author', 2]]);
        $this->assertAudit($column, []);
    }

    /** Pivot models that have not adopted the trait: the first removal already deletes both rows. */
    #[Test]
    public function without_the_trait_the_sync_still_removes_both_values_of_one_record(): void
    {
        $this->seedRows('role', [[10, 'author', 1], [10, 'editor', 2], [20, 'author', 3]]);

        $this->sync('barePeople', 'role', [[20, 'author']]);

        $this->assertRows('role', [[20, 'author', 1]]);
        $this->assertAudit('role', [['detach', 10, 'author'], ['detach', 10, 'editor']]);
    }

    #[Test]
    public function without_the_trait_the_sync_removes_different_values_of_different_records(): void
    {
        $this->seedRows('role', [[10, 'author', 1], [20, 'editor', 2], [30, 'author', 3]]);

        $this->sync('barePeople', 'role', [[30, 'author']]);

        $this->assertRows('role', [[30, 'author', 1]]);
    }

    /**
     * UNWANTED behaviour, recorded as a known limit: the correct result is the row
     * [20, 'author', 1], which the trait gives (the_sync_keeps_another_value_of_a_removed_record).
     * If this test fails because the row is kept, the limit is gone: delete the test and
     * the warnings in README.md and CHANGELOG.md.
     */
    #[Test]
    public function known_limit_without_the_trait_the_sync_loses_the_kept_row_of_a_removed_value(): void
    {
        $this->skipUnlessDetachDeletesThroughThePivotModel();
        $this->seedRows('role', [[10, 'author', 1], [20, 'editor', 2], [20, 'author', 3]]);

        $this->sync('barePeople', 'role', [[20, 'author']]);

        $this->assertRows('role', []);
    }
}

enum PqRole: string
{
    case Author = 'author';
    case Editor = 'editor';
    case Translator = 'translator';
}

class PqBook extends Model
{
    use HasAuditedRelations;

    public $timestamps = false;

    protected $table = 'pq_books';

    public function people(): BelongsToMany
    {
        return $this->plainPeople()->using(PqRolePivot::class);
    }

    public function linkedPeople(): BelongsToMany
    {
        return $this->plainPeople()->using(PqRelationPivot::class);
    }

    public function barePeople(): BelongsToMany
    {
        return $this->plainPeople()->using(PqBarePivot::class);
    }

    public function plainPeople(): BelongsToMany
    {
        return $this->belongsToMany(PqPerson::class, 'pq_book_person', 'book_id', 'person_id')
            ->withPivot('role', 'relation', 'order')
            ->orderByPivot('order');
    }

    public function morphPeople(): MorphToMany
    {
        return $this->morphToMany(PqPerson::class, 'personable', 'pq_personables', 'personable_id', 'person_id')
            ->using(PqMorphPivot::class)
            ->withPivot('role', 'order');
    }

    protected function getAuditLogModelForRelations(): string
    {
        return AuditLogFixture::class;
    }
}

class PqPerson extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'pq_people';
}

class PqBarePivot extends Pivot
{
    public $timestamps = false;

    protected $table = 'pq_book_person';
}

class PqRolePivot extends PqBarePivot
{
    use HasPivotQualifier;

    protected $casts = ['role' => PqRole::class];
}

class PqRelationPivot extends PqBarePivot
{
    use HasPivotQualifier;

    protected function qualifierColumn(): string
    {
        return 'relation';
    }
}

class PqMorphPivot extends MorphPivot
{
    use HasPivotQualifier;

    public $timestamps = false;
}
