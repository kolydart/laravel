<?php

namespace Kolydart\Laravel\App\Traits;

use Illuminate\Database\Eloquent\Builder;

/**
 * For custom pivot models: makes a qualifier column (a role, a relation type) part of
 * the identity of a pivot row.
 *
 * Laravel saves and deletes a pivot model without an id by its two foreign keys only.
 * When the same pair has several rows with different qualifiers, updating or deleting
 * one of them changes or deletes all of them. (Some Laravel versions run detach() after
 * wherePivot() as direct SQL, which keeps the others; see README.md.) With this trait the qualifier, with its
 * original value, is also in the WHERE clause.
 *
 * Use it on a class that extends Pivot or MorphPivot. The column is `role`; override
 * `qualifierColumn()` for another one. The relation must load it with `withPivot()`:
 * a pivot loaded without the column falls back to the two foreign keys, so saving another
 * column or deleting it affects every row of the pair. Setting the qualifier on such a
 * pivot and then saving, deleting or refreshing it throws a LogicException.
 *
 * Order of adoption: update the package first, so that `auditedSyncRoledPivot()` uses a
 * new relation object for each removal, and then add the trait to the pivot models. With
 * the trait and the older sync, removing both roles of a record in one call leaves one of
 * them in the table, while the audit log says that both were removed.
 *
 * @see README.md → Pivot rows with a qualifier
 */
trait HasPivotQualifier
{
    protected function qualifierColumn(): string
    {
        return 'role';
    }

    /**
     * Also used by the save query, refresh() and fresh().
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSelectQuery($query)
    {
        return $this->whereOwnQualifier(parent::setKeysForSelectQuery($query));
    }

    /**
     * @return Builder<static>
     */
    protected function getDeleteQuery()
    {
        return $this->whereOwnQualifier(parent::getDeleteQuery());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    private function whereOwnQualifier(Builder $query): Builder
    {
        // A row with its own id is already identified by it.
        if (isset($this->attributes[$this->getKeyName()])) {
            return $query;
        }

        $column = $this->qualifierColumn();

        // Raw values, so that a cast (e.g. to an enum) never reaches the query.
        $original = $this->getRawOriginal();
        $values = array_key_exists($column, $original) ? $original : $this->getAttributes();

        if (! array_key_exists($column, $values)) {
            return $query;
        }

        // The attribute alone identifies a row only if the model was not read from the
        // database. (In a `created` event it exists, but has no original yet.) For a
        // stored row it is a new value, which no row may have.
        if ($values !== $original && $this->exists && $original !== []) {
            throw new \LogicException(sprintf(
                '%s: "%s" was set on a pivot that was loaded without it, so its row is unknown. Load the column with withPivot(\'%s\').',
                static::class, $column, $column
            ));
        }

        return $values[$column] === null
            ? $query->whereNull($column)
            : $query->where($column, $values[$column]);
    }
}
