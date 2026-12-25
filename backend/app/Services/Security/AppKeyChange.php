<?php

namespace App\Services\Security;

use App\Services\Platform\PlatformPushClient;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Changes this server's app key while the site stays open, and keeps the passwords that were saved with the old key.
 *
 *   start    a new key goes into .env and the old one stays beside it (APP_PREVIOUS_KEYS): the app reads values made
 *            with either key and writes with the new one. The ids that devices get notifications by are kept.
 *   convert  every saved value is written again with the new key and read back
 *   finish   converts what was saved in the meantime, then removes the old key
 *
 * The config cache has to be rebuilt after start and after finish: deploy/replace-app-key.sh runs it all in order.
 * No key or password is ever printed.
 */
class AppKeyChange
{
    /**
     * Every column that holds a value made with Crypt::encryptString. After "->" is the key inside a JSON column; with
     * nothing after it the whole JSON value is the encrypted text (App\Casts\EncryptedJson).
     */
    private const COLUMNS = [
        'stores' => ['einvoice_password', 'gst_access_key', 'backup_settings->encryption_password_encrypted'],
        'system_configurations' => ['value'],
        'sync_outbox' => ['payload->'],
    ];

    /** Private folders with encrypted copies (*.enc), made by security:purge-plaintext-snapshots and the owner link. */
    private const FOLDERS = ['config-backups', 'deployment-upgrades'];

    /** Short-lived rows. Nothing in them has to outlive a key. */
    private const SKIPPED_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'migrations'];

    /** How every value made by Laravel's encrypter begins: {"iv": in base64. */
    private const MARK = 'eyJpdiI6';

    /**
     * What the change can be undone from while it runs: the settings file and the saved values as they were. Not on the
     * "local" disk: links to its files are signed with the app key, and the old key is the one that may be known.
     */
    private const COPIES = ['env' => 'key-change/env-before', 'values' => 'key-change/values-before.json'];

    public function __construct(private readonly PlatformPushClient $push) {}

    /** @return array{new: int, old: int, unreadable: list<string>, unknown: list<string>, started: bool, leftover: bool} */
    public function check(): array
    {
        $found = ['new' => 0, 'old' => 0, 'unreadable' => []];
        $count = function (string $value, string $where) use (&$found): ?string {
            $state = $this->state($value);
            $state === 'unreadable' ? $found['unreadable'][] = $where : $found[$state]++;

            return null;
        };
        $this->eachRow($count);
        $this->eachFile($count);

        return [...$found, 'unknown' => $this->unknownColumns(), 'started' => $this->started(), 'leftover' => ! $this->started() && is_file($this->copy('env'))];
    }

    /** @return bool false when the change had already started, so nothing was done */
    public function start(): bool
    {
        if ($this->started()) {
            return false;
        }
        if ($this->keyInFile() === '' || $this->keyInFile() !== (string) config('app.key')) {
            throw new RuntimeException('The app key in the settings file is not the one the site is using. Run "php artisan config:cache" and try again. Nothing was changed.');
        }
        if ($unknown = $this->unknownColumns()) {
            throw new RuntimeException('Encrypted values were found in places this command does not know: '.implode(', ', $unknown).'. Nothing was changed.');
        }

        $file = app()->environmentFilePath();
        $text = (string) file_get_contents($file);
        $this->push->keepUserKeys();
        $this->write($this->copy('env'), $text, 0600);
        $this->write($this->copy('values'), $this->savedValues(...), 0600);

        $old = (string) config('app.key');
        $new = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        $lines = preg_split('/\r?\n/', $this->withoutPrevious($text)) ?: [];
        $last = array_key_last(preg_grep('/^\s*APP_KEY\s*=/', $lines) ?: []);
        // Keys that were already allowed beside the old one stay readable until the end, and go with it.
        array_splice($lines, (int) $last, 1, ['APP_KEY='.$new, 'APP_PREVIOUS_KEYS='.implode(',', [$old, ...$this->previousInFile()])]);
        $this->write($file, implode($this->lineEnd($text), $lines), fileperms($file) & 0777);

        return true;
    }

    /** @return int how many values were written again */
    public function convert(): int
    {
        if (! $this->started()) {
            throw new RuntimeException('There is no key change in progress. Run the start step first.');
        }
        if ($this->keyInFile() !== (string) config('app.key') || config('app.previous_keys') === []) {
            throw new RuntimeException('The site does not use the new key yet. Run "php artisan config:cache", then this step again.');
        }

        $converted = 0;
        $rewrite = function (string $value) use (&$converted): ?string {
            if ($this->state($value) !== 'old') {
                return null;
            }
            $plain = $this->readWithOld($value);
            $again = $this->newKey()->encryptString($plain);
            if ($this->newKey()->decryptString($again) !== $plain) {
                throw new RuntimeException('A saved value could not be read back with the new key. Nothing was changed in the database.');
            }
            $converted++;

            return $again;
        };
        DB::transaction(fn () => $this->eachRow($rewrite, true));
        $this->eachFile($rewrite);

        return $converted;
    }

    public function finish(): int
    {
        $late = $this->convert();
        if (($left = $this->check()['old']) > 0) {
            throw new RuntimeException("{$left} saved values still use the old key. The old key was kept. Run the convert step again.");
        }

        $file = app()->environmentFilePath();
        $text = $this->withoutPrevious((string) file_get_contents($file));
        $this->write($file, $text, fileperms($file) & 0777);

        // Every value was read back with the new key, so the copies go: they hold the old key and the database login.
        foreach (array_keys(self::COPIES) as $name) {
            @unlink($this->copy($name));
        }

        return $late;
    }

    /** The key in the copy made at the start is now one of the earlier keys, and another key took its place. */
    private function started(): bool
    {
        $before = is_file($this->copy('env')) ? $this->lastValue('APP_KEY', (string) file_get_contents($this->copy('env'))) : '';

        return $before !== '' && $before !== $this->keyInFile() && in_array($before, $this->previousInFile(), true);
    }

    /**
     * Each saved value as it is stored (encrypted), by its place, as one JSON object. Written one by one: the queue for
     * the other server can be larger than the memory a command may use.
     *
     * @param  resource  $file
     */
    private function savedValues($file): bool
    {
        $good = fwrite($file, '{') === 1;
        $before = '';
        $keep = function (string $value, string $where) use ($file, &$good, &$before): ?string {
            $entry = $before.json_encode($where).':'.json_encode($value);
            $good = fwrite($file, $entry) === strlen($entry) && $good;
            $before = ',';

            return null;
        };
        $this->eachRow($keep);
        $this->eachFile($keep);

        return fwrite($file, '}') === 1 && $good;
    }

    private function copy(string $name): string
    {
        return storage_path(self::COPIES[$name]);
    }

    /** Calls $use(value, where) for each saved value, and stores what it returns. Null leaves the value as it is. */
    private function eachRow(Closure $use, bool $lock = false): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $names = array_unique(array_map(fn (string $column) => explode('->', $column)[0], $columns));
            $names = array_values(array_filter($names, fn (string $name) => Schema::hasColumn($table, $name)));
            $ids = DB::table($table)->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $row = DB::table($table)->where('id', $id)->when($lock, fn ($query) => $query->lockForUpdate())->first($names);
                $changes = [];
                foreach ($row ? $columns : [] as $column) {
                    [$name, $key] = array_pad(explode('->', $column, 2), 2, null);
                    $stored = $row->{$name} ?? null;
                    $json = $key !== null ? json_decode((string) $stored, true) : null;
                    $value = match (true) {
                        $key === null => $stored,
                        $key === '' => $json,
                        default => $json[$key] ?? null,
                    };
                    if (! is_string($value) || ! $this->isEncrypted($value)) {
                        continue;
                    }
                    $new = $use($value, "{$table} {$id} {$column}");
                    if ($new !== null) {
                        $changes[$name] = match (true) {
                            $key === null => $new,
                            $key === '' => json_encode($new),
                            default => json_encode([...$json, $key => $new]),
                        };
                    }
                }
                if ($changes) {
                    DB::table($table)->where('id', $id)->update($changes);
                }
            }
        }
    }

    private function eachFile(Closure $use): void
    {
        $disk = Storage::disk('local');
        foreach (self::FOLDERS as $folder) {
            foreach ($disk->allFiles($folder) as $file) {
                $value = str_ends_with($file, '.enc') ? (string) $disk->get($file) : '';
                if (! $this->isEncrypted($value)) {
                    continue;
                }
                $new = $use($value, $file);
                if ($new !== null) {
                    $this->write($disk->path($file), $new, 0600);
                }
            }
        }
    }

    /** Columns outside the list above that hold a value made with the encrypter. @return list<string> */
    private function unknownColumns(): array
    {
        $unknown = [];
        foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
            $name = $table['name'];
            if (in_array($name, self::SKIPPED_TABLES, true)) {
                continue;
            }
            $known = array_map(fn (string $column) => explode('->', $column)[0], self::COLUMNS[$name] ?? []);
            $texts = array_filter(Schema::getColumns($name), fn (array $column) => preg_match('/char|text|json|blob/i', $column['type_name']) === 1);
            $names = array_diff(array_column($texts, 'name'), $known);
            if ($names === [] || ! DB::table($name)->where(fn ($query) => array_map(fn ($column) => $query->orWhere($column, 'like', '%'.self::MARK.'%'), $names))->exists()) {
                continue;
            }
            foreach ($names as $column) {
                if (DB::table($name)->where($column, 'like', '%'.self::MARK.'%')->exists()) {
                    $unknown[] = $name.'.'.$column;
                }
            }
        }

        return $unknown;
    }

    private function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::MARK) && Encrypter::appearsEncrypted($value);
    }

    private function state(string $value): string
    {
        try {
            $this->newKey()->decryptString($value);

            return 'new';
        } catch (DecryptException) {
            return $this->readWithOld($value) === null ? 'unreadable' : 'old';
        }
    }

    private function newKey(): Encrypter
    {
        return $this->encrypter($this->keyInFile());
    }

    private function readWithOld(string $value): ?string
    {
        foreach ($this->previousInFile() as $key) {
            try {
                return $this->encrypter($key)->decryptString($value);
            } catch (DecryptException) {
                // Not made with this key.
            }
        }

        return null;
    }

    private function encrypter(string $key): Encrypter
    {
        return new Encrypter((string) (str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key), (string) config('app.cipher'));
    }

    private function keyInFile(): string
    {
        return $this->lastValue('APP_KEY');
    }

    /** @return list<string> */
    private function previousInFile(): array
    {
        return array_values(array_filter(explode(',', $this->lastValue('APP_PREVIOUS_KEYS'))));
    }

    /** The last line with this name counts, as it does when Laravel reads the file. */
    private function lastValue(string $name, ?string $text = null): string
    {
        preg_match_all('/^\s*'.$name.'\s*=[ \t]*(.*?)[ \t]*\r?$/m', $text ?? (string) file_get_contents(app()->environmentFilePath()), $found);

        return trim((string) end($found[1]), '"\'');
    }

    private function withoutPrevious(string $text): string
    {
        return (string) preg_replace('/^[ \t]*APP_PREVIOUS_KEYS[ \t]*=.*(?:\r?\n|\z)/m', '', $text);
    }

    private function lineEnd(string $text): string
    {
        return str_contains($text, "\r\n") ? "\r\n" : "\n";
    }

    /**
     * Writes a new file beside the old one and swaps them, so a stop halfway never leaves half a file.
     *
     * @param  string|Closure(resource): bool  $text  the text, or what writes it and says whether all of it was written
     */
    private function write(string $path, string|Closure $text, int $mode): void
    {
        $path = realpath($path) ?: $path; // A linked file is written where it really is; the link stays.
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $new = $path.'.new';
        $made = touch($new) && chmod($new, $mode);
        if ($made && is_string($text)) {
            $made = file_put_contents($new, $text) === strlen($text);
        } elseif ($made) {
            $made = ($file = fopen($new, 'wb')) && $text($file);
            $made = $file && fclose($file) && $made;
        }
        if (! $made || ! rename($new, $path)) {
            @unlink($new);
            throw new RuntimeException('Could not write '.basename($path).'. It was left as it was.');
        }
    }
}
