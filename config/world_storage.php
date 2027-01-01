<?php

// Where worlds live between sessions (#5288): one SFTP or FTP(S) server. Admin → World
// storage is the normal place to set it; these env values are only used while nothing has
// been saved there. Tests and E2E always use a local folder instead (App\WorldStorage\WorldStorage).
// `?:`, not env()'s default: an empty `X=` line in .env would skip the fallback.
return [
    'env' => [
        'driver' => env('WORLD_STORAGE_DRIVER') ?: 'sftp',
        'host' => env('WORLD_STORAGE_HOST') ?: null,
        'port' => is_numeric(env('WORLD_STORAGE_PORT')) ? (int) env('WORLD_STORAGE_PORT') : null,
        'username' => env('WORLD_STORAGE_USERNAME') ?: null,
        'password' => env('WORLD_STORAGE_PASSWORD') ?: null,
        // A file holding the OpenSSH private key (an env value can't hold several lines well).
        'private_key_path' => env('WORLD_STORAGE_PRIVATE_KEY_PATH') ?: null,
        'root' => env('WORLD_STORAGE_ROOT') ?: 'minecraft-worlds',
        // FTP only: TLS unless turned off, since plain FTP sends the password in the clear.
        'ftps' => env('WORLD_STORAGE_FTPS') === null || filter_var(env('WORLD_STORAGE_FTPS'), FILTER_VALIDATE_BOOLEAN),
        // SFTP only: the server's public host key ("ssh-ed25519 AAAA…"). Without it the env
        // settings aren't used: save them once in Admin → World storage to pin the key.
        'host_key' => env('WORLD_STORAGE_HOST_KEY') ?: null,
        // S3 only (#5347, driver s3): USERNAME is the access key, PASSWORD the secret key,
        // ROOT the key prefix. No endpoint = AWS.
        'endpoint' => env('WORLD_STORAGE_ENDPOINT') ?: null,
        'region' => env('WORLD_STORAGE_REGION') ?: null,
        'bucket' => env('WORLD_STORAGE_BUCKET') ?: null,
        'path_style' => filter_var(env('WORLD_STORAGE_PATH_STYLE'), FILTER_VALIDATE_BOOLEAN),
    ],

    // S3 (#5347): a VPS uploads a world in parts of this size (S3's minimum is 5 MB), and
    // gets enough pre-signed part links for a world of up to s3_max_world_gb.
    's3_part_mb' => max(5, (int) (env('MVM_S3_PART_MB') ?: 128)),
    's3_max_world_gb' => max(1, (int) (env('MVM_S3_MAX_WORLD_GB') ?: 50)),

    // What a world or modpack may unpack to, all files together (#7221): uploads, imports and
    // links over it are refused. Far above any real world: a VPS's whole disk is smaller.
    'unpacked_max_gb' => max(1, (int) (env('MVM_WORLD_UNPACKED_MAX_GB') ?: 500)),

    // A local folder in place of the storage server (always in the testing and e2e environments).
    'fake' => (bool) env('WORLD_STORAGE_FAKE', false),
    // The e2e environment only: use the settings above after all, for world-s3-upload.spec.
    'real_in_e2e' => (bool) env('MVM_E2E_REAL_STORAGE', false),
    'fake_root' => env('WORLD_STORAGE_FAKE_ROOT') ?: storage_path('app/private/world-storage-fake'),

    // How many archives each server keeps (the current one is always among them).
    'keep' => 3,

    // Days a deleted server's newest world stays in storage (#6559).
    'keep_deleted_days' => 30,

    // Largest world or modpack zip an admin may upload, in MB. PHP's upload_max_filesize and
    // post_max_size (and nginx's client_max_body_size) must allow it too.
    'upload_max_mb' => (int) (env('MVM_WORLD_UPLOAD_MAX_MB') ?: 4096),

    // What a browser upload can carry to the app: Cloudflare (Free/Pro) refuses request
    // bodies over 100 MB, cutting the upload off. The upload form checks the file against
    // the smaller of this and upload_max_mb before sending it. Raise it on a paid plan.
    'browser_upload_max_mb' => max(1, (int) (env('MVM_BROWSER_UPLOAD_MAX_MB') ?: 100)),

    // The biggest single file the file manager sends to the browser (#6765). It passes through
    // the app's disk; a bigger one is in the whole world's download.
    'file_download_max_mb' => max(1, (int) (env('MVM_FILE_DOWNLOAD_MAX_MB') ?: 100)),

    // Direct uploads to an S3 bucket (#6093): how long the browser's part links last.
    'direct_upload_hours' => max(1, (int) (env('MVM_DIRECT_UPLOAD_HOURS') ?: 12)),

    // Imports from a download link (#6094): the biggest download, and how long the job may
    // run. Keep the timeout below the database queue's retry_after (config/queue.php).
    'link_max_gb' => max(1, (int) (env('MVM_LINK_IMPORT_MAX_GB') ?: 50)),
    'link_import_timeout' => max(60, (int) (env('MVM_LINK_IMPORT_TIMEOUT') ?: 14400)),
];
