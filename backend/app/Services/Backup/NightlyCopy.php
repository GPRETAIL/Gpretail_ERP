<?php

namespace App\Services\Backup;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * One file a night with the whole database (every store, every table), as a password-protected zip with database.sql in
 * it. It is what brings a lost database back as it was. The Backup Center's own backups are per store and are for
 * getting one store's records back. How to restore: docs/deployment.md, "The nightly copy".
 */
class NightlyCopy
{
    private const PROGRAMS = ['/usr/bin/mariadb-dump', '/usr/bin/mysqldump', 'C:/xampp/mysql/bin/mysqldump.exe'];

    /** @return array{file: string, bytes: int, offsite: bool} */
    public function run(): array
    {
        $state = ['at' => now()->toIso8601String()] + $this->state();
        try {
            $file = $this->make();
            $state = ['copied_at' => now()->toIso8601String(), 'file' => basename($file), 'bytes' => filesize($file) ?: 0, 'error' => null] + $state;
            $this->keepNewest(glob($this->folder().'/vynerix-*.zip') ?: [], (int) config('backup.nightly.keep'), fn ($old) => unlink($old));
            if ($this->offsiteConfigured()) {
                $this->sendOffsite($file);
                $state['offsite_at'] = now()->toIso8601String();
            }

            return ['file' => $file, 'bytes' => $state['bytes'], 'offsite' => $this->offsiteConfigured()];
        } catch (Throwable $e) {
            $state['error'] = mb_substr($e->getMessage(), 0, 300);
            throw $e;
        } finally {
            file_put_contents($this->folder().'/state.json', json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    /** For the Backup Center page. @return array{enabled: bool, protected: bool, offsite: bool, copied_at: ?string, offsite_at: ?string, size_label: ?string, failed: bool} */
    public function status(): array
    {
        $state = $this->state();

        return [
            'enabled' => (bool) config('backup.nightly.enabled'),
            'protected' => (string) config('backup.nightly.password') !== '',
            'offsite' => $this->offsiteConfigured(),
            'copied_at' => $state['copied_at'] ?? null,
            'offsite_at' => $state['offsite_at'] ?? null,
            'size_label' => isset($state['bytes']) ? app(BackupService::class)->formatBytes((int) $state['bytes']) : null,
            'failed' => ! empty($state['error']),
        ];
    }

    public function offsiteConfigured(): bool
    {
        $offsite = (array) config('backup.nightly.offsite');

        return ! array_filter(['endpoint', 'region', 'bucket', 'key', 'secret'], fn ($name) => empty($offsite[$name]));
    }

    private function make(): string
    {
        $name = 'vynerix-'.$this->site().'-'.now()->setTimezone(config('app.business_timezone'))->format('Y-m-d');
        $sql = $this->folder().'/'.$name.'.sql';
        $zip = $this->folder().'/'.$name.'.zip';
        $unfinished = $zip.'.part';
        try {
            $this->dump($sql);
            $archive = new ZipArchive;
            if ($archive->open($unfinished, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true || ! $archive->addFile($sql, 'database.sql')) {
                throw new RuntimeException('The nightly copy could not be written. Check the free disk space.');
            }
            $password = (string) config('backup.nightly.password');
            if ($password !== '' && ! $archive->setEncryptionName('database.sql', ZipArchive::EM_AES_256, $password)) {
                throw new RuntimeException('The nightly copy could not be protected with its password.');
            }
            if (! $archive->close()) {
                throw new RuntimeException('The nightly copy could not be written. Check the free disk space.');
            }
            chmod($unfinished, 0600);
            if (! rename($unfinished, $zip)) {
                throw new RuntimeException('The nightly copy could not be saved.');
            }

            return $zip;
        } finally {
            foreach ([$sql, $unfinished] as $left) {
                if (is_file($left)) {
                    unlink($left);
                }
            }
        }
    }

    protected function dump(string $sql): void
    {
        $connection = DB::connection()->getConfig();
        if (! in_array($connection['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('The nightly copy needs a MariaDB or MySQL database.');
        }
        // The password goes in a private file: on the command line every user of the server could read it.
        $login = $this->folder().'/login-'.bin2hex(random_bytes(8)).'.cnf';
        $lines = "[client]\n";
        foreach (['host' => 'host', 'port' => 'port', 'user' => 'username', 'password' => 'password'] as $option => $name) {
            $lines .= $option.'="'.addcslashes((string) ($connection[$name] ?? ''), "\\\"\r\n")."\"\n";
        }
        if (! empty($connection['unix_socket'])) {
            $lines .= 'socket="'.addcslashes($connection['unix_socket'], '\\"')."\"\n";
        }
        try {
            touch($login);
            chmod($login, 0600);
            touch($sql);
            chmod($sql, 0600);
            file_put_contents($login, $lines);
            $process = new Process([...$this->calmly(), $this->program(), '--defaults-extra-file='.$login, '--single-transaction', '--quick',
                '--skip-lock-tables', '--hex-blob', '--no-tablespaces', '--result-file='.$sql, '--', $connection['database']]);
            $process->setTimeout(3600);
            $process->run();
            if (! $process->isSuccessful() || ! str_contains($this->end($sql), '-- Dump completed')) {
                throw new RuntimeException('The database could not be copied: '.(trim(mb_substr($process->getErrorOutput(), 0, 200)) ?: 'the copy is not complete').'.');
            }
        } finally {
            if (is_file($login)) {
                unlink($login);
            }
        }
    }

    private function end(string $file): string
    {
        $handle = fopen($file, 'rb');
        if (! $handle) {
            return '';
        }
        fseek($handle, -min(200, filesize($file) ?: 0), SEEK_END);
        $end = (string) stream_get_contents($handle);
        fclose($handle);

        return $end;
    }

    private function program(): string
    {
        $programs = array_filter([config('backup.nightly.program'), ...self::PROGRAMS, dirname(PHP_BINARY, 2).'/mysql/bin/mysqldump.exe']);
        foreach ($programs as $program) {
            if (is_file($program) && is_executable($program)) {
                return $program;
            }
        }
        throw new RuntimeException('mariadb-dump was not found on this server. Set BACKUP_DUMP_PROGRAM to its full path.');
    }

    /** Lowest priority, so bills are not slowed down while the copy is made. */
    private function calmly(): array
    {
        return is_executable('/usr/bin/nice') ? ['/usr/bin/nice', '-n', '19'] : [];
    }

    private function sendOffsite(string $file): void
    {
        if ((string) config('backup.nightly.password') === '') {
            throw new RuntimeException('The nightly copy was not sent to the outside storage. Set BACKUP_NIGHTLY_PASSWORD first: customer data must not leave the server unprotected.');
        }
        $disk = $this->offsiteDisk();
        $folder = 'nightly/'.$this->site();
        $stream = fopen($file, 'rb');
        if (! $stream) {
            throw new RuntimeException('The nightly copy could not be read.');
        }
        try {
            $disk->writeStream($folder.'/'.basename($file), $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if ($disk->size($folder.'/'.basename($file)) !== filesize($file)) {
            throw new RuntimeException('The nightly copy did not arrive complete at the outside storage.');
        }
        $this->keepNewest($disk->files($folder), (int) config('backup.nightly.offsite.keep'), fn ($old) => $disk->delete($old));
    }

    protected function offsiteDisk(): Filesystem
    {
        $offsite = config('backup.nightly.offsite');
        if (! str_starts_with((string) $offsite['endpoint'], 'https://')) {
            throw new RuntimeException('BACKUP_OFFSITE_ENDPOINT must start with https://.');
        }

        return Storage::build(['driver' => 's3', 'endpoint' => $offsite['endpoint'], 'region' => $offsite['region'], 'bucket' => $offsite['bucket'],
            'key' => $offsite['key'], 'secret' => $offsite['secret'], 'use_path_style_endpoint' => true, 'throw' => true, 'http' => ['verify' => true]]);
    }

    /** The date is in the name, so the names sort by age. At least one is always kept. */
    private function keepNewest(array $files, int $keep, callable $remove): void
    {
        rsort($files);
        foreach (array_slice($files, max(1, $keep)) as $old) {
            $remove($old);
        }
    }

    private function site(): string
    {
        return preg_replace('/[^a-zA-Z0-9.-]/', '_', parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'server');
    }

    private function folder(): string
    {
        $folder = storage_path('app/private/nightly');
        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        return $folder;
    }

    private function state(): array
    {
        $file = $this->folder().'/state.json';

        return is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }
}
