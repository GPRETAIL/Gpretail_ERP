<?php

namespace App\Console\Commands;

use App\Services\Backup\ScheduledBackupRunner;
use App\Services\Security\AppKeyChange;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** One step of a key change. deploy/replace-app-key.sh runs the steps in order; docs/deployment.md explains them. */
class ReplaceAppKey extends Command
{
    protected $signature = 'security:replace-app-key {step : check, start, convert or finish}';

    protected $description = 'Replace this server\'s app key and keep the passwords saved with the old one';

    public function handle(AppKeyChange $change): int
    {
        $lock = Cache::lock('security:replace-app-key', 600);
        if (! $lock->get()) {
            $this->error('Another key change step is running. Wait until it ends. If one was stopped by force, wait 10 minutes.');

            return self::FAILURE;
        }
        // A scheduled backup writes back the settings it read at its start, with the password made with the old key.
        $backups = Cache::lock(ScheduledBackupRunner::LOCK, 600);
        $noBackup = in_array($this->argument('step'), ['convert', 'finish'], true) && $backups->get();
        try {
            return match ($this->argument('step')) {
                'check' => $this->check($change),
                'start' => $this->start($change),
                'convert' => $this->afterBackup($noBackup, fn () => $change->convert(), ':count saved values now use the new key.'),
                'finish' => $this->afterBackup($noBackup, fn () => $change->finish(), 'The old key is removed. :count values were saved in the meantime and now use the new key.'),
                default => throw new RuntimeException('Use check, start, convert or finish.'),
            };
        } catch (QueryException $error) {
            // Its own message repeats the whole query, saved passwords included. The one inside names only the cause.
            $this->error('The database refused the change, and no saved value was changed: '.$error->getPrevious()?->getMessage());

            return self::FAILURE;
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            if ($noBackup) {
                $backups->release();
            }
            $lock->release();
        }
    }

    private function start(AppKeyChange $change): int
    {
        $this->info($change->start()
            ? 'New key saved. The old key still works until the last step.'
            : 'The change had already started. It goes on with the same new key.');

        return self::SUCCESS;
    }

    private function afterBackup(bool $noBackup, callable $step, string $text): int
    {
        if (! $noBackup) {
            throw new RuntimeException('A scheduled backup is running. Wait until it ends (an hour at most), then run this again.');
        }
        $this->info(str_replace(':count', (string) $step(), $text));

        return self::SUCCESS;
    }

    private function check(AppKeyChange $change): int
    {
        $found = $change->check();
        $this->info(match (true) {
            $found['started'] => "A key change is in progress: {$found['new']} saved values use the new key, {$found['old']} still use the old one.",
            $found['old'] > 0 => "{$found['new']} saved values use the current key, {$found['old']} use an earlier key that is still allowed.",
            default => "{$found['new']} saved values use the current key.",
        });
        if ($found['leftover']) {
            $this->warn('An earlier change was stopped before it removed its safety copies (storage/key-change). The next change removes them.');
        }
        foreach ($found['unreadable'] as $place) {
            $this->warn("Cannot be read with any key, enter it again on its settings page: {$place}");
        }
        foreach ($found['unknown'] as $place) {
            $this->error("Encrypted values in a place this command does not know: {$place}");
        }

        return $found['unknown'] ? self::FAILURE : self::SUCCESS;
    }
}
