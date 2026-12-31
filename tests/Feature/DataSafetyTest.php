<?php

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Wazza\DbEncrypt\Exceptions\EncryptionException;
use Wazza\DbEncrypt\Http\Controllers\DbEncryptController;
use Wazza\DbEncrypt\Models\EncryptedAttributes;
use Wazza\DbEncrypt\Traits\HasEncryptedAttributes;

beforeEach(function () {
    DbEncryptController::flushSchemaCache();

    Schema::create('safe_items', function ($table) {
        $table->id();
        $table->string('name')->nullable();
    });
});

afterEach(function () {
    foreach ([SafeItem::class, SafeRefreshingItem::class, SafeKeyedItem::class, EncryptedAttributes::class] as $class) {
        $class::flushEventListeners();
    }
    Model::clearBootedModels();
    Schema::dropIfExists('safe_items');
    Schema::dropIfExists('safe_keyed_items');
});

/**
 * Migrate again for string keys, then create a parent table keyed by the given column.
 */
function useStringKeys(callable $keyColumn): void
{
    config(['db-encrypt.db.primary_key_format' => 'uuid']);
    $migration = require __DIR__ . '/../../database/migrations/2025_06_08_211522_create_encrypted_attributes_table.php';
    $migration->down();
    $migration->up();

    Schema::create('safe_keyed_items', function ($table) use ($keyColumn) {
        $keyColumn($table)->primary();
        $table->string('name')->nullable();
    });
}

/**
 * Compare keys without regard to case, as MySQL, MariaDB and SQL Server do by default.
 */
function useCaseInsensitiveKeys(): void
{
    $driver = DB::connection()->getDriverName();
    if ($driver === 'pgsql') {
        test()->markTestSkipped('PostgreSQL compares strings by case.');
    }

    useStringKeys(fn ($table) => $driver === 'sqlite'
        ? $table->string('id', 36)->collation('nocase')
        : $table->string('id', 36)->collation('utf8mb4_unicode_ci'));

    if ($driver === 'sqlite') {
        Schema::table('encrypted_attributes', function ($table) {
            $table->string('object_id', 36)->nullable()->collation('nocase')->change();
        });
    }
}

it('does not delete the rows of another record when a changed key was never saved', function () {
    $first = SafeItem::create(['name' => 'first', 'secret' => 'one']);
    $second = SafeItem::create(['name' => 'second', 'secret' => 'two']);

    $first->id = $second->id;
    $first->delete();

    expect(SafeItem::sole()->secret)->toBe('two');
    expect(EncryptedAttributes::sole()->object_id)->toEqual($second->id);
});

it('keeps values when only the case of the primary key changes', function () {
    useCaseInsensitiveKeys();
    $item = SafeKeyedItem::create(['id' => 'ab1', 'secret' => 'a-secret']);

    $item->id = 'AB1';
    $item->save();

    expect(SafeKeyedItem::sole()->secret)->toBe('a-secret');
});

it('keeps values readable when the database returns the key in a different case', function () {
    useCaseInsensitiveKeys();
    SafeKeyedItem::create(['id' => 'ab1', 'secret' => 'first']);
    DB::table('safe_keyed_items')->update(['id' => 'AB1']);

    SafeKeyedItem::sole()->update(['secret' => 'second']);

    expect(SafeKeyedItem::sole()->secret)->toBe('second');
});

it('keeps values when a listener refreshes the model', function (string $event) {
    $item = SafeItem::create(['name' => 'old', 'secret' => 'old-secret']);
    SafeItem::{$event}(fn ($model) => $model->refresh());

    $item->update(['name' => 'new', 'secret' => 'new-secret']);
    $created = SafeItem::create(['name' => 'other', 'secret' => 'other-secret']);

    expect($item->secret)->toBe('new-secret');
    expect(SafeItem::find($item->id)->secret)->toBe('new-secret');
    expect($created->secret)->toBe('other-secret');
    expect(SafeItem::find($created->id)->secret)->toBe('other-secret');
})->with(['created', 'updated', 'saved']);

it('keeps values when a listener refreshes the model and saves it again', function () {
    new SafeItem();
    SafeItem::created(function ($model) {
        $model->refresh();
        $model->name = 'renamed';
        $model->save();
    });

    SafeItem::create(['name' => 'a', 'secret' => 'a-secret']);

    expect(SafeItem::sole()->only('name', 'secret'))->toBe(['name' => 'renamed', 'secret' => 'a-secret']);
});

it('keeps a cast value when a listener reads the old one after a refresh', function () {
    $item = SafeItem::create(['name' => 'a', 'options' => ['v' => 1]]);
    SafeItem::updated(function ($model) {
        $model->refresh();
        $model->options['v'];
    });

    $item->update(['name' => 'b', 'options' => ['v' => 2]]);

    expect(SafeItem::find($item->id)->options['v'])->toBe(2);
});

it('stores a value a listener sets after refreshing the model', function () {
    SafeItem::created(function ($model) {
        $model->refresh();
        $model->secret = 'from-listener';
    });

    SafeItem::create(['name' => 'a', 'secret' => 'original']);

    expect(SafeItem::sole()->secret)->toBe('from-listener');
});

it('does not bring back a value discarded with refresh after a failed save', function () {
    $item = SafeItem::create(['name' => 'a', 'secret' => 'stored']);
    SafeItem::updating(fn () => throw new RuntimeException('failed'));

    expect(fn () => $item->update(['name' => 'b', 'secret' => 'discarded']))->toThrow(RuntimeException::class);
    SafeItem::flushEventListeners();
    Model::clearBootedModels();

    $item->refresh()->update(['name' => 'c']);

    expect(SafeItem::sole()->secret)->toBe('stored');
});

it('keeps values on a model that uses the refreshes property', function () {
    $item = SafeRefreshingItem::create(['name' => 'a', 'secret' => 'first']);
    expect(SafeRefreshingItem::sole()->secret)->toBe('first');

    $item->update(['name' => 'b', 'secret' => 'second']);
    expect($item->secret)->toBe('second');
    expect(SafeRefreshingItem::sole()->secret)->toBe('second');
});

it('stores values on the next save when storing them failed', function () {
    $item = SafeItem::create(['name' => 'a', 'secret' => 'a-secret']);
    $item = SafeItem::find($item->id);
    $item->delete();

    // saving a deleted model inserts it again, with values that match the original ones
    $failures = 0;
    EncryptedAttributes::creating(function () use (&$failures) {
        if ($failures++ === 0) {
            throw new RuntimeException('failed');
        }
    });

    expect(fn () => $item->save())->toThrow(EncryptionException::class);
    $item->save();

    expect(SafeItem::sole()->secret)->toBe('a-secret');
});

it('searches models by string keys', function (string $type) {
    useStringKeys(fn ($table) => $table->{$type}('id'));
    [$first, $second] = [(string) Str::{$type}(), (string) Str::{$type}()];
    SafeKeyedItem::create(['id' => $first, 'name' => 'first', 'secret' => 'one']);
    SafeKeyedItem::create(['id' => $second, 'name' => 'second', 'secret' => 'two']);

    expect(SafeKeyedItem::whereEncrypted('secret', 'one')->sole()->id)->toBe($first);
    expect(SafeKeyedItem::where('name', 'first')->orWhereEncrypted('secret', 'two')->count())->toBe(2);
    expect(SafeKeyedItem::whereEncryptedIn('secret', ['two', 'three'])->sole()->id)->toBe($second);
    expect(SafeKeyedItem::where('name', 'first')->whereEncrypted('secret', 'two')->count())->toBe(0);
})->with(['uuid', 'ulid']);

it('searches integer keys when the table is set up for string keys', function () {
    useStringKeys(fn ($table) => $table->string('id', 36));
    SafeItem::create(['name' => 'a', 'secret' => 'one']);
    SafeItem::create(['name' => 'b', 'secret' => 'two']);

    expect(SafeItem::whereEncrypted('secret', 'two')->sole()->name)->toBe('b');
});

it('moves a plaintext column into encrypted storage as the README describes', function () {
    DB::table('safe_items')->insert([['name' => 'one'], ['name' => 'two'], ['name' => null]]);

    DB::table('safe_items')->whereNotNull('name')->where('name', '!=', '')->chunkById(500, function ($items) {
        foreach ($items as $item) {
            EncryptedAttributes::updateOrCreate(
                ['object_type' => 'safe_items', 'object_id' => $item->id, 'attribute' => 'secret'],
                EncryptedAttributes::payloadFor('safe_items', $item->id, 'secret', (string) $item->name)
            );
        }
    });

    $this->artisan('db-encrypt:re-encrypt', ['--table' => 'safe_items', '--dry-run' => true])->assertSuccessful();
    expect(SafeItem::orderBy('id')->get()->pluck('secret')->all())->toBe(['one', 'two', null]);
    expect(SafeItem::whereEncrypted('secret', 'two')->sole()->name)->toBe('two');
});

it('fails rather than storing plaintext when model events are off', function () {
    // the README warns that this message holds the value
    expect(fn () => (new SafeItem(['name' => 'a', 'secret' => 'a-secret']))->saveQuietly())
        ->toThrow(QueryException::class, 'a-secret');

    expect(SafeItem::count())->toBe(0);
});

class SafeItem extends Model
{
    use HasEncryptedAttributes;

    protected $table = 'safe_items';
    protected $fillable = ['name', 'secret', 'options'];
    protected $casts = ['options' => AsArrayObject::class];

    public $timestamps = false;
    public array $encryptedProperties = ['secret', 'options'];
}

class SafeRefreshingItem extends SafeItem
{
    protected array $refreshes = ['id', 'name'];
}

class SafeKeyedItem extends Model
{
    use HasEncryptedAttributes;

    protected $table = 'safe_keyed_items';
    protected $fillable = ['id', 'name', 'secret'];
    protected $keyType = 'string';

    public $incrementing = false;
    public $timestamps = false;
    public array $encryptedProperties = ['secret'];
}
