<?php

namespace Wazza\DbEncrypt\Traits;

use Wazza\DbEncrypt\Http\Controllers\DbEncryptController;
use Wazza\DbEncrypt\Models\EncryptedAttributes;
use Wazza\DbEncrypt\Helper\Encryptor;
use Wazza\DbEncrypt\Exceptions\DecryptionException;
use Wazza\DbEncrypt\Exceptions\EncryptionException;
use Wazza\DbEncrypt\Exceptions\InvalidAttributeException;
use Illuminate\Support\Facades\Log;

/**
 * Include this trait in your model to enable database encryption functionality.
 *
 * Note: You do NOT need to override the save() method or manually call encryptAttributes().
 * Encryption and decryption are handled automatically via model events by this trait.
 * Be sure to add the `encryptedProperties` array to your model to specify which attributes should be encrypted.
 * If `encryptedProperties` is not defined, no attributes will be encrypted.
 *
 * Anything that skips model events skips this trait too: saveQuietly(), withoutEvents(),
 * and query builder writes such as insert(), upsert() and update().
 */
trait HasEncryptedAttributes
{
    /**
     * Buffer for temporarily holding encrypted attributes during save.
     *
     * @var array<string, array{value: mixed, dirty: bool}>
     */
    protected array $_encryptedAttributesBuffer = [];

    /**
     * The stored primary key when the save in progress changes it, otherwise null.
     *
     * @var int|string|null
     */
    protected int|string|null $_encryptedAttributesPreviousKey = null;

    /**
     * When true, retrieved models are not decrypted.
     *
     * @var bool
     */
    protected static bool $encryptedAttributesLoadingDisabled = false;

    /**
     * Rows already fetched for the result set being hydrated, keyed by object ID.
     *
     * @var array{table: string, records: array<int|string, array<int, EncryptedAttributes>>}|null
     */
    protected static ?array $encryptedAttributesPrefetched = null;

    /**
     * Boot the HasEncryptedAttributes trait for a model.
     *
     * @return void
     * @throws InvalidAttributeException
     */
    public static function bootHasEncryptedAttributes(): void
    {
        static::retrieved(function ($model) {
            $model->loadEncryptedAttributes();
        });
        static::saving(function ($model) {
            $model->extractEncryptedAttributesForSave();
        });
        // the write is done by now, so let created and updated listeners see the values
        static::created(function ($model) {
            $model->restoreEncryptedAttributes();
        });
        static::updated(function ($model) {
            $model->restoreEncryptedAttributes();
        });
        static::saved(function ($model) {
            $model->saveEncryptedAttributes();
        });
        static::deleted(function ($model) {
            // a soft delete can be restored, so its encrypted values have to stay
            if (!method_exists($model, 'isForceDeleting') || $model->isForceDeleting()) {
                $model->deleteEncryptedAttributes();
            }
        });
    }

    /**
     * Run a callback without decrypting the models it retrieves, avoiding the query per model
     * when the encrypted values aren't needed. Saving such a model leaves its encrypted rows alone.
     *
     * @param callable $callback
     * @return mixed The callback's return value
     */
    public static function withoutDecryption(callable $callback): mixed
    {
        $previous = static::$encryptedAttributesLoadingDisabled;
        static::$encryptedAttributesLoadingDisabled = true;

        try {
            return $callback();
        } finally {
            static::$encryptedAttributesLoadingDisabled = $previous;
        }
    }

    /**
     * Run a callback that hydrates models with these keys, fetching all their encrypted rows
     * up front. Used by EncryptedBuilder. Models it can't match fall back to their own query.
     *
     * @param array $ids
     * @param callable $callback
     * @return mixed The callback's return value
     * @throws DecryptionException
     */
    public function withPrefetchedEncryptedAttributes(array $ids, callable $callback): mixed
    {
        // always replaced, so a query nested in a listener never reads the outer result set
        $previous = static::$encryptedAttributesPrefetched;
        static::$encryptedAttributesPrefetched = $this->prefetchEncryptedAttributes($ids);

        try {
            return $callback();
        } finally {
            static::$encryptedAttributesPrefetched = $previous;
        }
    }

    /**
     * Fetch the encrypted rows of several models.
     *
     * @param array $ids
     * @return array{table: string, records: array<int|string, array<int, EncryptedAttributes>>}|null
     * @throws DecryptionException
     */
    private function prefetchEncryptedAttributes(array $ids): ?array
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_scalar')));

        if (count($ids) < 2 || empty($this->encryptedProperties ?? []) || static::$encryptedAttributesLoadingDisabled) {
            return null;
        }

        $records = array_fill_keys(array_map('strval', $ids), []);
        $expected = count($records);

        try {
            // chunked, because databases limit the number of bindings in a query
            foreach (array_chunk($ids, 1000) as $chunk) {
                $rows = EncryptedAttributes::where('object_type', $this->getTable())
                    ->whereIn('object_id', $chunk)
                    ->get();

                foreach ($rows as $row) {
                    $records[(string) $row->object_id][] = $row;
                }
            }
        } catch (\Throwable $e) {
            $this->logEncryptedAttributesFailure('decrypt', $e);

            throw DecryptionException::attributeFailed(static::class, $e);
        }

        // the database matched a key PHP sees as different (e.g. by case), so don't match in PHP
        if (count($records) !== $expected) {
            return null;
        }

        return ['table' => $this->getTable(), 'records' => $records];
    }

    /**
     * Get a controller bound to this model.
     *
     * @return DbEncryptController
     * @throws InvalidAttributeException
     */
    protected function encryptedAttributesController(): DbEncryptController
    {
        return app(DbEncryptController::class)->setModel($this);
    }

    /**
     * Load and decrypt encrypted attributes from the encrypted_attributes table.
     *
     * @return void
     * @throws InvalidAttributeException
     * @throws DecryptionException
     */
    public function loadEncryptedAttributes(): void
    {
        if (empty($this->encryptedProperties ?? []) || static::$encryptedAttributesLoadingDisabled) {
            return;
        }

        // a query that didn't select the primary key can't be matched to any rows
        if ($this->getKey() === null) {
            return;
        }

        $prefetched = static::$encryptedAttributesPrefetched;
        $records = $prefetched !== null && $prefetched['table'] === $this->getTable()
            ? ($prefetched['records'][(string) $this->getKey()] ?? null)
            : null;

        try {
            $this->encryptedAttributesController()->decrypt(null, $records);
        } catch (InvalidAttributeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logEncryptedAttributesFailure('decrypt', $e);

            throw DecryptionException::attributeFailed(static::class, $e);
        }
    }

    /**
     * Remove encrypted attributes from the model's attributes before saving.
     * Also rejects a misconfigured model before anything is written.
     *
     * @return void
     * @throws InvalidAttributeException
     */
    public function extractEncryptedAttributesForSave(): void
    {
        if (empty($this->encryptedProperties ?? [])) {
            return;
        }

        $this->encryptedAttributesController();

        // An earlier save may not have finished: it failed, a listener cancelled it, or this save
        // was started by one of its listeners. Its values still have to be stored.
        $this->restoreEncryptedAttributes();
        $unfinished = $this->_encryptedAttributesBuffer;
        $this->_encryptedAttributesBuffer = [];

        // rows are bound to the primary key, so they have to follow it when it changes
        $previousKey = $this->exists && $this->isDirty($this->getKeyName())
            ? $this->getOriginal($this->getKeyName())
            : null;
        $this->_encryptedAttributesPreviousKey = is_object($previousKey) ? (string) $previousKey : $previousKey;

        // getAttributes() first, so values held by class casts have been written back
        $attributes = $this->getAttributes();

        foreach ($this->encryptedProperties as $prop) {
            if (array_key_exists($prop, $attributes)) {
                $this->_encryptedAttributesBuffer[$prop] = [
                    'value' => $attributes[$prop],
                    // an insert stores every value, as Eloquent does for the model's own columns
                    'dirty' => ($unfinished[$prop]['dirty'] ?? false)
                        || (!$this->exists && $attributes[$prop] !== null)
                        || !$this->originalIsEquivalent($prop),
                ];

                // a cached cast would write the value straight back into the attributes
                unset($this->attributes[$prop], $this->classCastCache[$prop], $this->attributeCastCache[$prop]);
            }
        }
    }

    /**
     * Put back the attributes removed before saving, keeping any set since.
     *
     * @return void
     */
    public function restoreEncryptedAttributes(): void
    {
        foreach ($this->_encryptedAttributesBuffer as $prop => $entry) {
            if (!array_key_exists($prop, $this->attributes)) {
                $this->attributes[$prop] = $entry['value'];
            }
        }
    }

    /**
     * Restore the attributes removed before saving, and store any that changed.
     * All the writes for one save happen in a single transaction.
     *
     * @return void
     * @throws InvalidAttributeException
     * @throws EncryptionException
     */
    public function saveEncryptedAttributes(): void
    {
        if (empty($this->encryptedProperties ?? [])) {
            return;
        }

        $this->restoreEncryptedAttributes();

        $buffer = $this->_encryptedAttributesBuffer;
        $previousKey = $this->_encryptedAttributesPreviousKey;
        $this->_encryptedAttributesBuffer = [];
        $this->_encryptedAttributesPreviousKey = null;

        $attributes = $this->getAttributes();

        $changed = [];
        foreach ($buffer as $prop => $entry) {
            // a created or updated listener may have set a new value
            if ($entry['dirty'] || $attributes[$prop] !== $entry['value']) {
                $changed[$prop] = $attributes[$prop];
            }
        }

        if ($changed === [] && $previousKey === null) {
            return;
        }

        // rows fetched for a result set still being hydrated may be out of date from here on
        static::$encryptedAttributesPrefetched = null;

        try {
            $controller = $this->encryptedAttributesController();

            (new EncryptedAttributes())->getConnection()->transaction(function () use ($controller, $changed, $previousKey) {
                if ($previousKey !== null) {
                    $controller->rebindFrom($previousKey);
                }

                foreach (array_keys($changed) as $prop) {
                    $controller->encryptProperty($prop);
                }
            });
        } catch (InvalidAttributeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logEncryptedAttributesFailure('encrypt', $e);

            throw EncryptionException::attributeFailed(static::class, $e);
        }

        // Eloquent synced its changes before this event, without these attributes
        $this->changes = array_merge($this->changes, $changed);
    }

    /**
     * Delete this model's rows from the encrypted_attributes table.
     *
     * @return void
     */
    public function deleteEncryptedAttributes(): void
    {
        if ($this->getKey() === null) {
            return;
        }

        app(DbEncryptController::class)->setModel($this)->deleteAll();
    }

    /**
     * Log a failure with its context. The exception messages raised here never hold plaintext.
     *
     * @param string $action
     * @param \Throwable $e
     * @return void
     */
    private function logEncryptedAttributesFailure(string $action, \Throwable $e): void
    {
        Log::error('DB Encrypt: Failed to ' . $action . ' attributes for model ' . static::class . ' (ID: ' . ($this->getKey() ?? 'n/a') . '): ' . $e->getMessage());
    }

    /**
     * Scope a query to filter by an encrypted property.
     * Example: $users = User::whereEncrypted('social_security_number', '123-45-6789')->get();
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $attribute
     * @param string $value
     * @return \Illuminate\Database\Eloquent\Builder
     * @throws InvalidAttributeException
     */
    public function scopeWhereEncrypted($query, string $attribute, #[\SensitiveParameter] string $value)
    {
        return $this->applyEncryptedSearch($query, $attribute, [$value], 'whereHas');
    }

    /**
     * Scope a query to also include rows matching an encrypted property.
     * Example: $users = User::where('active', true)->orWhereEncrypted('ssn', '123-45-6789')->get();
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $attribute
     * @param string $value
     * @return \Illuminate\Database\Eloquent\Builder
     * @throws InvalidAttributeException
     */
    public function scopeOrWhereEncrypted($query, string $attribute, #[\SensitiveParameter] string $value)
    {
        return $this->applyEncryptedSearch($query, $attribute, [$value], 'orWhereHas');
    }

    /**
     * Scope a query to filter by any of several values of an encrypted property.
     * Example: $users = User::whereEncryptedIn('ssn', ['123-45-6789', '987-65-4321'])->get();
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $attribute
     * @param array<int, string> $values
     * @return \Illuminate\Database\Eloquent\Builder
     * @throws InvalidAttributeException
     */
    public function scopeWhereEncryptedIn($query, string $attribute, #[\SensitiveParameter] array $values)
    {
        return $this->applyEncryptedSearch($query, $attribute, $values, 'whereHas');
    }

    /**
     * Apply a search on the hash index.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param string $attribute
     * @param array<int, string> $values
     * @param string $method whereHas or orWhereHas
     * @return \Illuminate\Database\Eloquent\Builder
     * @throws InvalidAttributeException
     */
    private function applyEncryptedSearch($query, string $attribute, #[\SensitiveParameter] array $values, string $method)
    {
        if (!in_array($attribute, $this->encryptedProperties ?? [], true)) {
            throw InvalidAttributeException::undefinedProperty($attribute);
        }

        $context = Encryptor::searchContext($this->getTable(), $attribute);

        $hashes = [];
        foreach ($values as $value) {
            array_push($hashes, ...Encryptor::hashCandidates((string) $value, $context));
        }

        return $query->{$method}('encryptedAttributesRelation', function ($q) use ($attribute, $hashes) {
            $q->where('attribute', $attribute)
                ->whereIn('hash_index', $hashes);
        });
    }

    /**
     * Define a relationship to the encrypted_attributes table.
     */
    public function encryptedAttributesRelation()
    {
        return $this->hasMany(
            EncryptedAttributes::class,
            'object_id',
            $this->getKeyName()
        )->where('object_type', $this->getTable());
    }
}
