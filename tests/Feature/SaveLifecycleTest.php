<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Wazza\DbEncrypt\Models\EncryptedAttributes;
use Wazza\DbEncrypt\Traits\HasEncryptedAttributes;

beforeEach(function () {
    Schema::create('life_people', function ($table) {
        $table->id();
        $table->string('name')->unique();
        $table->string('code')->nullable();
    });
});

afterEach(function () {
    LifePerson::flushEventListeners();
    LifePerson::clearBootedModels();
    Schema::dropIfExists('life_people');
});

it('keeps values when a listener saves the model again', function (string $event) {
    LifePerson::{$event}(function ($model) {
        if ($model->code === null) {
            $model->code = 'P' . $model->id;
            $model->save();
        }
    });

    $person = LifePerson::create(['name' => 'Ann', 'secret' => 'first']);
    $person->fill(['name' => 'Beth', 'secret' => 'a-secret'])->save();

    $stored = LifePerson::find($person->id);
    expect($person->secret)->toBe('a-secret');
    expect($stored->secret)->toBe('a-secret');
    expect($stored->code)->toBe('P' . $person->id);
})->with(['created', 'updated', 'saved']);

it('keeps values of a new model when a created listener saves it again', function () {
    LifePerson::created(function ($model) {
        $model->code = 'P' . $model->id;
        $model->save();
    });

    $id = LifePerson::create(['name' => 'Ann', 'secret' => 'a-secret'])->id;

    expect(LifePerson::find($id)->secret)->toBe('a-secret');
});

it('shows values to created and updated listeners', function () {
    // boots the trait first, as observe() and booted() do
    new LifePerson();

    $seen = [];
    LifePerson::created(function ($model) use (&$seen) {
        $seen[] = $model->secret;
    });
    LifePerson::updated(function ($model) use (&$seen) {
        $seen[] = $model->secret;
    });

    LifePerson::create(['name' => 'Ann', 'secret' => 'one'])->update(['name' => 'Beth', 'secret' => 'two']);

    expect($seen)->toBe(['one', 'two']);
});

it('stores a value set by a created listener', function () {
    LifePerson::created(function ($model) {
        $model->secret = 'from-listener';
    });

    $id = LifePerson::create(['name' => 'Ann', 'secret' => 'original'])->id;

    expect(LifePerson::find($id)->secret)->toBe('from-listener');
});

it('stores values when a failed save is tried again', function () {
    LifePerson::create(['name' => 'taken']);
    $person = new LifePerson(['name' => 'taken', 'secret' => 'a-secret']);

    expect(fn () => $person->save())->toThrow(QueryException::class);

    $person->name = 'free';
    $person->save();

    expect($person->secret)->toBe('a-secret');
    expect(LifePerson::find($person->id)->secret)->toBe('a-secret');
});

it('stores values when a cancelled save is tried again', function () {
    $cancel = true;
    LifePerson::creating(function () use (&$cancel) {
        return $cancel ? false : null;
    });

    $person = new LifePerson(['name' => 'Ann', 'secret' => 'a-secret']);
    expect($person->save())->toBeFalse();

    $cancel = false;
    $person->save();

    expect(LifePerson::find($person->id)->secret)->toBe('a-secret');
});

it('prefers a value set after a failed save over the earlier one', function () {
    LifePerson::create(['name' => 'taken']);
    $person = new LifePerson(['name' => 'taken', 'secret' => 'first']);
    expect(fn () => $person->save())->toThrow(QueryException::class);

    $person->fill(['name' => 'free', 'secret' => 'second'])->save();

    expect(LifePerson::find($person->id)->secret)->toBe('second');
});

it('stores unchanged values again when a deleted model is saved', function () {
    $person = LifePerson::create(['name' => 'Ann', 'secret' => 'a-secret']);
    $person->delete();
    $person->save();

    expect(LifePerson::find($person->id)->secret)->toBe('a-secret');
});

it('copies values when a retrieved model is inserted as a new one', function () {
    $id = LifePerson::create(['name' => 'Ann', 'secret' => 'a-secret'])->id;

    $copy = LifePerson::find($id);
    $copy->exists = false;
    unset($copy->id); // PostgreSQL refuses an explicit null
    $copy->name = 'Copy';
    $copy->save();

    expect(LifePerson::find($copy->id)->secret)->toBe('a-secret');
    expect(LifePerson::find($id)->secret)->toBe('a-secret');
});

it('moves values when the primary key changes', function (bool $decrypted) {
    $id = LifePerson::create(['name' => 'Ann', 'secret' => 'a-secret', 'note' => 'a-note'])->id;
    // an orphan left by a bulk delete must not become this model's value
    EncryptedAttributes::factory()->create(['object_type' => 'life_people', 'object_id' => 50, 'attribute' => 'note']);

    $find = fn () => LifePerson::find($id);
    $person = $decrypted ? $find() : LifePerson::withoutDecryption($find);
    $person->id = 50;
    $person->save();

    $moved = LifePerson::find(50);
    expect($moved->secret)->toBe('a-secret');
    expect($moved->note)->toBe('a-note');
    expect(LifePerson::whereEncrypted('secret', 'a-secret')->first()?->id)->toBe(50);
    expect(EncryptedAttributes::where('object_id', $id)->count())->toBe(0);
})->with(['decrypted' => true, 'not decrypted' => false]);

it('applies a new value saved together with a new primary key', function () {
    $person = LifePerson::create(['name' => 'Ann', 'secret' => 'old', 'note' => 'a-note']);
    $person->id = 50;
    $person->secret = 'new';
    $person->save();

    expect(LifePerson::find(50)->only(['secret', 'note']))->toBe(['secret' => 'new', 'note' => 'a-note']);
});

// Test model classes
class LifePerson extends Model
{
    use HasEncryptedAttributes;

    public $timestamps = false;
    protected $table = 'life_people';
    protected $fillable = ['name', 'code', 'secret', 'note'];
    public array $encryptedProperties = ['secret', 'note'];
}
