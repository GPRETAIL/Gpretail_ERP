<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Papers added to a transport entry (LR copy, package slip) used to sit on the public disk, readable by anyone with the
 * URL. They now live on the private disk under the same relative path and are opened through the entry.
 *
 * The app kept no record of those files: the folder, transport-entries/{entry id}, is all that says whose they are. Each
 * one gets its record here, or the entry could not show it. The name it was uploaded with was never saved.
 * Safe to run again: a file that has its record is left alone.
 */
return new class extends Migration
{
    private const FOLDER = 'transport-entries';

    public function up(): void
    {
        // A new database has no papers. The files on this disk then belong to another one (a test run, a second install).
        if (! DB::table('stores')->exists()) {
            return;
        }
        [$public, $private] = [Storage::disk('public'), Storage::disk('local')];
        $uploaded = [];
        foreach ($public->allFiles(self::FOLDER) as $path) {
            $uploaded[$path] = $public->lastModified($path);
            // One of another size is half a copy, left by a run that was stopped.
            if (! $private->exists($path) || $private->size($path) !== $public->size($path)) {
                $private->writeStream($path, $public->readStream($path));
            }
            // The disks don't throw, so delete the original only once the copy is really there.
            if ($private->exists($path) && $private->size($path) === $public->size($path)) {
                $public->delete($path);
            }
        }

        $known = DB::table('transport_entry_attachments')->pluck('file_path')->flip();
        foreach ($private->allFiles(self::FOLDER) as $path) {
            $entry = (int) (explode('/', $path)[1] ?? 0);
            // A file of an entry that was deleted since has nothing to be shown on. It stays private.
            if ($known->has($path) || ! DB::table('transport_entries')->where('id', $entry)->exists()) {
                continue;
            }
            $number = DB::table('transport_entry_attachments')->where('transport_entry_id', $entry)->count() + 1;
            $added = Carbon::createFromTimestamp($uploaded[$path] ?? $private->lastModified($path), config('app.timezone'));
            DB::table('transport_entry_attachments')->insert([
                'transport_entry_id' => $entry,
                'file_name' => "File $number.".pathinfo($path, PATHINFO_EXTENSION),
                'file_type' => 'Other',
                'file_path' => $path,
                'mime' => $private->mimeType($path) ?: null,
                'size' => $private->size($path),
                'created_at' => $added,
                'updated_at' => $added,
            ]);
        }
    }

    /** The files stay private: the code before this never listed them, and newer ones were never public. */
    public function down(): void {}
};
