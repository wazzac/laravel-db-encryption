<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Wazza\DbEncrypt\Database\EncryptedBuilder;
use Wazza\DbEncrypt\Exceptions\DecryptionException;
use Wazza\DbEncrypt\Models\EncryptedAttributes;
use Wazza\DbEncrypt\Traits\HasEncryptedAttributes;

beforeEach(function () {
    Schema::create('batch_people', function ($table) {
        $table->id();
        $table->unsignedBigInteger('team_id')->nullable();
        $table->string('name');
    });

    foreach (range(1, 3) as $i) {
        BatchPerson::create(['name' => "Person {$i}", 'team_id' => 1, 'secret' => "secret-{$i}"]);
    }
});

afterEach(function () {
    BatchPerson::flushEventListeners();
    BatchPerson::clearBootedModels();
    Schema::dropIfExists('batch_people');
});

function attributeQueries(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'encrypted_attributes'))->count();
}

it('loads every value of a result set with one query', function () {
    BatchPerson::create(['name' => 'No secret']);

    $queries = attributeQueries(function () use (&$people) {
        $people = BatchPerson::orderBy('id')->get();
    });

    expect($queries)->toBe(1);
    expect($people->pluck('secret')->all())->toBe(['secret-1', 'secret-2', 'secret-3', null]);
    expect($people->filter->isDirty())->toBeEmpty();
});

it('batches relations, and still works for single models and cursors', function () {
    $team = new BatchTeam(['id' => 1]);

    expect(attributeQueries(fn () => $team->people()->get()))->toBe(1);
    expect(BatchPerson::find(2)->secret)->toBe('secret-2');
    expect(BatchPerson::cursor()->map->secret->all())->toBe(['secret-1', 'secret-2', 'secret-3']);
});

it('respects withoutDecryption and queries without the primary key', function () {
    expect(attributeQueries(fn () => BatchPerson::withoutDecryption(fn () => BatchPerson::all())))->toBe(0);
    expect(attributeQueries(fn () => BatchPerson::select('name')->get()))->toBe(0);
});

it('fails when a row in the batch cannot be decrypted', function () {
    EncryptedAttributes::where('object_id', 2)->update(['encrypted_value' => 'v2:broken']);

    BatchPerson::all();
})->throws(DecryptionException::class);

it('does not serve batched rows that a listener has since changed', function () {
    $done = false;
    BatchPerson::retrieved(function () use (&$done) {
        if (!$done) {
            $done = true;
            BatchPerson::find(3)->update(['secret' => 'changed']);
        }
    });

    expect(BatchPerson::orderBy('id')->get()->pluck('secret')->all())->toBe(['secret-1', 'secret-2', 'changed']);
});

// Test model classes
class BatchPerson extends Model
{
    use HasEncryptedAttributes;

    public $timestamps = false;
    protected static string $builder = EncryptedBuilder::class;
    protected $table = 'batch_people';
    protected $fillable = ['name', 'team_id', 'secret'];
    public array $encryptedProperties = ['secret'];
}

class BatchTeam extends Model
{
    protected $guarded = [];

    public function people()
    {
        return $this->hasMany(BatchPerson::class, 'team_id');
    }
}
