<?php

return [
    'cron_secret' => env('BACKUP_CRON_SECRET'),

    // backups:nightly-copy: a copy of the whole database each night (docs/deployment.md, "The nightly copy").
    'nightly' => [
        'enabled' => (bool) env('BACKUP_NIGHTLY', env('APP_ENV') === 'production'),
        'keep' => (int) env('BACKUP_NIGHTLY_KEEP', 7),
        // Opens the copy again. Keep it somewhere else too: without it a protected copy cannot be opened.
        'password' => env('BACKUP_NIGHTLY_PASSWORD'),
        // Only when mariadb-dump or mysqldump is not in the usual place.
        'program' => env('BACKUP_DUMP_PROGRAM'),
        // Storage outside this server (Oracle Cloud, or any other with an S3 address). Off until all five are set.
        'offsite' => [
            'endpoint' => env('BACKUP_OFFSITE_ENDPOINT'),
            'region' => env('BACKUP_OFFSITE_REGION'),
            'bucket' => env('BACKUP_OFFSITE_BUCKET'),
            'key' => env('BACKUP_OFFSITE_KEY'),
            'secret' => env('BACKUP_OFFSITE_SECRET'),
            'keep' => (int) env('BACKUP_OFFSITE_KEEP', 30),
        ],
    ],
];
