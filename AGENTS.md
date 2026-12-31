# AGENTS.md

Guidance for coding agents working in this repository. This is the single shared source of truth: tool-specific files such as `CLAUDE.md` point here, so add anything that applies to every agent to this file.

## Project

`wazza/laravel-db-encryption`: a Laravel 12 and 13 package (PHP ^8.2, namespace `Wazza\DbEncrypt`) that transparently encrypts Eloquent model attributes. Values live in a separate `encrypted_attributes` table, never on the model's own table.

This package protects sensitive data, and mistakes can permanently destroy it. Treat changes to the payload format, key derivation and search hash with particular care (see [Encryptor format](#encryptor-format)).

## Commands

```bash
composer install

composer test                                  # all tests (vendor/bin/pest)
composer test-coverage                         # needs a coverage driver
vendor/bin/pest tests/Unit/EncryptorTest.php   # one file
vendor/bin/pest --filter="updates encrypted"   # one test by name
composer validate --strict                     # also runs in CI
composer audit                                 # also runs in CI
```

- Don't run several Pest processes at once in one checkout: Testbench rewrites a shared package cache, which fails on Windows. Use separate copies.
- Tests use in-memory SQLite through Testbench (`tests/TestCase.php`), so they leave nothing behind.
- Set `DB_ENCRYPT_TEST_DRIVER` (`mysql`, `mariadb` or `pgsql`), plus `DB_ENCRYPT_TEST_HOST`, `_PORT`, `_DATABASE`, `_USERNAME` and `_PASSWORD`, to test against a server. **Every test drops all tables in that database.** CI does this for all three. SQLite hides collation and type differences, so do it when changing queries.
- Test env vars, including `DB_ENCRYPT_KEY`, are set in `phpunit.xml`. CI overrides the key, so a test relying on a specific key must set it with `config()`.
- There is no linter or static analyser. Follow the style of the surrounding code.
- `composer.lock` is generated on PHP 8.5 and needs PHP 8.4 or higher to install, because of Pest 5. To test an older stack, use `composer update` with narrower constraints in a copy of the repo. CI covers PHP 8.2 to 8.5 on Laravel 12 and 13, excluding PHP 8.2 on Laravel 13.

## Architecture

### Request flow

`Traits/HasEncryptedAttributes` hooks Eloquent events and delegates to `Http/Controllers/DbEncryptController`, which reads and writes `Models/EncryptedAttributes` using `Helper/Encryptor` for the crypto. Despite its namespace, the controller is not an HTTP controller and the package has no routes. It's the service layer, and it's bound with `bind()` so every resolve gets a new instance.

Models opt in with the trait plus `public array $encryptedProperties = [...]`. The event lifecycle:

| Event | What happens |
| --- | --- |
| `saving` | Throws `InvalidAttributeException` if an encrypted property is also a real column. Moves encrypted values out of `$attributes` into `$_encryptedAttributesBuffer`, recording whether each is dirty (on an insert, every non-null value is), so Eloquent doesn't write them to the model's table. A buffer left by an unfinished save is merged in, never discarded. |
| `created`, `updated` | Restores values from the buffer so later listeners see them, including over old ones a listener loaded with `refresh()`, but keeps the buffer, because nothing is stored yet. |
| `saved` | Restores any value still missing, then upserts the dirty ones in one transaction. If that fails, the buffer is kept for the next save. It runs after the insert because a new model needs its primary key. If the primary key changed, the rows are first re-encrypted under the new one. `null` or `''` deletes the row instead. |
| `retrieved` | Runs one query per model, sets decrypted values as raw attributes, and syncs them as original so the model isn't dirty. Missing rows become `null`. Skipped when the primary key wasn't selected, or inside `withoutDecryption()`. |
| `deleted` | Deletes the model's rows, by its stored key rather than an unsaved new one, unless it's a soft delete. A `forceDelete()` deletes them. |

`Database/EncryptedBuilder` is an opt-in Eloquent builder that overrides `hydrate()` to fetch a result set's rows up front. They are held in a static property only while hydrating, and `loadEncryptedAttributes()` falls back to a query for any model it can't match. It's opt-in because a trait method named `newEloquentBuilder()` would be a fatal collision with other packages' traits.

### Storage and search

- Rows are keyed by `(object_type, object_id, attribute)`, and `object_type` is the model's **table name** (`getTable()`), not its class or morph alias. Values are cryptographically bound to these three columns, so changing one directly makes the value undecryptable. `db-encrypt:rename-table` handles table renames.
- The `object_id` column type is chosen at migration time from `db-encrypt.db.primary_key_format` (`int` or `uuid`), and applies to all models.
- `whereEncrypted()`, `orWhereEncrypted()` and `whereEncryptedIn()` match on `hash_index`, using `Encryptor::hashCandidates()`: the current key's hash, each previous key's and, with legacy support on, the v1.0 hash. Search is exact-match and case-sensitive, ignoring surrounding whitespace.
- The scopes join `encrypted_attributes` in the same query, so the model must share its connection. They use `whereHas`, except where `DbEncryptController::objectIdExpression()` says `object_id` must be converted first: always on PostgreSQL, and for `utf8mb4` keys on MySQL and MariaDB.
- MySQL, MariaDB and SQL Server ignore case when matching `object_id`, but the payload is bound to the exact key. Always write `object_id` together with the payload.

### Encryptor format

Two payload formats exist, told apart by the `v2:` prefix, since `:` isn't in the base64 alphabet:

| | Current (v2) | Legacy (v1.0.x, read-only) |
| --- | --- | --- |
| Layout | `"v2:" . base64(iv . tag . ciphertext)` | `base64(iv . ciphertext)` |
| Cipher | AES-256-GCM, with context as AAD | AES-256-CBC, unauthenticated |
| Key | HKDF-SHA256 of the base key, per purpose | SHA-512 hex digest, truncated by OpenSSL to 32 bytes |
| Search hash | HMAC-SHA256 of `context . "\0" . trim(value)` | SHA-256 of `trim(value)` |

Decryption tries `db-encrypt.key`, then each of `db-encrypt.previous_keys`. Encryption always uses `db-encrypt.key`. Legacy payloads and hashes are accepted only while `db-encrypt.legacy_support` is on.

A wrong key opens about 1 in 256 legacy payloads and returns garbage, because CBC has no authentication. Always pass the row's `hash_index` as `decrypt()`'s `$legacyHash`, as `decryptValue()` does, so the result is checked. Otherwise `db-encrypt:re-encrypt` can store the garbage for good.

**Changing a format breaks existing data unless a migration path is included.** To add a format, give it a new prefix, keep reading the old ones, and let `db-encrypt:re-encrypt` upgrade them. Never alter how legacy payloads are read: `tests/Unit/EncryptorTest.php` holds a frozen vector from the real v1.0.0 code, and `legacyEncrypt()` in `tests/Pest.php` is a deliberately frozen copy.

The context and hash scope come from `Encryptor::attributeContext()` and `searchContext()`. Build stored values with `EncryptedAttributes::payloadFor()` and read them with `decryptValue()`, so the two can't drift apart.

The `DbEncrypt` facade resolves to an `Encryptor` instance (container key `db-encrypt`), though `Encryptor`'s methods are static and the package's internal code calls them statically.

### Logging

`LogController` provides level-gated logging (`infoLow()`, `errorHigh()`, and so on) controlled by `db-encrypt.logging.level`, where `0` is off. The trait also logs failures directly with `Log::error()`, whatever the level.

## Rules

- **Never log, or put in an exception message, plaintext values or keys.** Name the attribute instead. `CONTRIBUTING.md` calls this out, and a test checks it at the most verbose log level.
- **Read and write raw attributes** (`getAttributes()`, `setRawAttributes()`), never `$model->{$prop}`. Going through the magic accessors runs mutators twice and encrypts accessor output.
- **Keep decrypted values synced as original** when loading, or every retrieved model becomes dirty.
- **Rewrite stored rows with `EncryptedAttributes::rewriteFor()`, on rows read with `lockForUpdate()` inside a transaction.** Otherwise a value saved meanwhile is replaced by an old one.
- **Mark parameters holding plaintext or keys `#[\SensitiveParameter]`.**
- **Don't add state to `Encryptor`.** It's all static and reads config on each call, so tests and rotation can change keys at runtime.

## Behaviour to keep in mind

These come from the current code and are easy to get wrong when changing it:

- **Anything that skips model events skips encryption**: `saveQuietly()`, `withoutEvents()`, and query builder `insert()`, `upsert()` and `update()`. Writing an encrypted attribute that way hits a missing column and fails with a database error. Bulk deletes leave orphans for `db-encrypt:prune`.
- **Decrypted values are normal attributes after retrieval.** They appear in `toArray()` and JSON unless the model hides them.
- **Retrieving N models runs N queries** against `encrypted_attributes`, because `retrieved` fires per model before the collection exists. `EncryptedBuilder` batches them and `withoutDecryption()` skips them.
- **A single undecryptable row fails the whole query that loaded it**, by throwing `DecryptionException`.
- **Column conflict checks are cached per table per process** in `DbEncryptController::$validatedSchemas`. Call `flushSchemaCache()` if a schema changes in a running process.
- **`save()` isn't atomic across the two tables.** The model is written first, then the encrypted values in their own transaction. `saveOrFail()` covers both.
- **If a save fails before the model is written, or another listener cancels it**, the encrypted values stay in the buffer and read as `null` until the next `save()`, which restores and stores them.
- **Changing only encrypted attributes doesn't fire `updating` or `updated`, or touch `updated_at`**, because the model is no longer dirty once they're buffered.
- **Listeners registered before the model boots run before the trait's**, for example `User::created()` called from a service provider. They see `null`, though a nested save there still keeps the values.
- **`db-encrypt:prune` assumes the parent key column is `id`** unless given `--model` or `--key`. A table it can't read is skipped, and its rows are kept.
- **MySQL and MariaDB limit `encrypted_value` to 65,535 bytes**, enforced before writing because a non-strict server would truncate it.

## Conventions

- Include a test with code changes (`CONTRIBUTING.md`). Tests use Pest; `tests/Pest.php` binds the Testbench `TestCase` to both `Unit` and `Feature`. Test models are global classes at the bottom of each test file, so their names must be unique across files.
- Prefix PR titles with `Feat` or `Fix` (`CONTRIBUTING.md`).
- CI runs on `main` and `develop/**`. Release work uses `develop/vX.Y.Z` branches, with commit messages prefixed by the branch name.
- Record user-facing changes in `CHANGELOG.md` under the release version, and keep `README.md` and `SECURITY.md` accurate when behaviour changes.
