<?php

namespace App\Http\Requests\Admin;

use App\Models\WorldStorageSetting;
use App\WorldStorage\StorageSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use phpseclib3\Crypt\Common\PrivateKey;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

/**
 * Admin → World storage (#5288): test or save the settings. An empty password or key field
 * keeps the saved one (they are never sent to the browser); the "remove" boxes drop it. A saved
 * one is only kept for the server and user it was saved for (#7198).
 * S3 (#5347) sends the access key as `username` and the secret key as `password`, and has
 * no host or port of its own (they come from the endpoint).
 */
class WorldStorageRequest extends FormRequest
{
    /** There is a saved secret, but it isn't for the server or user in the form. */
    private bool $withheld = false;

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $privateKey = $this->input('private_key');

        $this->merge([
            'host' => is_string($this->input('host')) ? trim($this->input('host')) : $this->input('host'),
            'username' => is_string($this->input('username')) ? trim($this->input('username')) : $this->input('username'),
            'root' => is_string($this->input('root')) ? trim(trim($this->input('root')), '/') : $this->input('root'),
            'password' => filled($this->input('password')) ? $this->input('password') : null,
            'private_key' => is_string($privateKey) && trim($privateKey) !== '' ? str_replace("\r\n", "\n", trim($privateKey))."\n" : null,
            'ftps' => $this->boolean('ftps'),
            'endpoint' => is_string($this->input('endpoint')) && trim($this->input('endpoint')) !== '' ? rtrim(trim($this->input('endpoint')), '/') : null,
            'region' => is_string($this->input('region')) ? strtolower(trim($this->input('region'))) : $this->input('region'),
            'bucket' => is_string($this->input('bucket')) ? trim($this->input('bucket')) : $this->input('bucket'),
            'path_style' => $this->boolean('path_style'),
            'remove_password' => $this->boolean('remove_password'),
            'remove_private_key' => $this->boolean('remove_private_key'),
            'trust_new_host_key' => $this->boolean('trust_new_host_key'),
        ]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $s3 = $this->input('driver') === 's3';

        return [
            'driver' => ['required', Rule::in(StorageSettings::DRIVERS)],
            'host' => $s3 ? ['exclude'] : ['required', 'string', 'max:253', 'regex:'.StorageSettings::HOST_PATTERN],
            'port' => $s3 ? ['exclude'] : ['required', 'integer', 'min:1', 'max:65535'],
            'username' => ['required', 'string', 'regex:'.StorageSettings::USERNAME_PATTERN],
            'password' => ['nullable', 'string', 'max:500', 'not_regex:/[\r\n\0]/'],
            'private_key' => ['nullable', 'string', 'max:20000'],
            // S3's prefix may be empty (worlds at the top of the bucket).
            'root' => [$s3 ? 'nullable' : 'required', 'string', 'max:200', 'regex:'.StorageSettings::ROOT_PATTERN, 'not_regex:/(^|\/)\.{1,2}(\/|$)/'],
            'ftps' => ['boolean'],
            'endpoint' => $s3 ? ['nullable', 'string', 'max:255', 'regex:'.(app()->isProduction() ? StorageSettings::HTTPS_ENDPOINT_PATTERN : StorageSettings::ENDPOINT_PATTERN)] : ['exclude'],
            'region' => $s3 ? ['required', 'string', 'regex:'.StorageSettings::REGION_PATTERN] : ['exclude'],
            'bucket' => $s3 ? ['required', 'string', 'regex:'.StorageSettings::BUCKET_PATTERN, 'not_regex:/\.\./'] : ['exclude'],
            'path_style' => ['boolean'],
            'remove_password' => ['boolean'],
            'remove_private_key' => ['boolean'],
            'trust_new_host_key' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'host.regex' => 'Enter a host name or IPv4 address, like u123456.your-storagebox.de.',
            'username.regex' => 'Use letters, digits, dots, dashes and underscores only.',
            'root.regex' => 'A folder path like minecraft-worlds or backups/minecraft: letters, digits, dots, dashes and underscores.',
            'root.not_regex' => 'The base folder can\'t contain "." or ".." parts.',
            'endpoint.regex' => 'Enter just the https address, like https://fsn1.your-objectstorage.com (no bucket, path or query).',
            'region.regex' => 'A region like eu-central-1, fsn1 or auto: lowercase letters, digits and dashes.',
            'bucket.regex' => 'A bucket name: 3 to 63 lowercase letters, digits, dots and dashes.',
            'bucket.not_regex' => 'A bucket name can\'t contain "..".',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $key = $this->input('private_key');

                if (is_string($key)) {
                    if ($this->input('driver') !== 'sftp') {
                        $validator->errors()->add('private_key', 'A private key only works with SFTP.');

                        return;
                    }

                    try {
                        $loaded = PublicKeyLoader::load($key);
                    } catch (Throwable) {
                        $loaded = null;
                    }

                    if (! $loaded instanceof PrivateKey) {
                        $validator->errors()->add('private_key', 'That isn\'t an unencrypted OpenSSH or PEM private key.');

                        return;
                    }
                }

                $settings = $this->settings();

                if ($settings->password === null && $settings->privateKey === null && $this->withheld) {
                    $validator->errors()->add('password', 'The server, its encryption or the user has changed, so enter the '
                        .($settings->isS3() ? 'secret key' : 'password').($settings->driver === 'sftp' ? ' or private key' : '')
                        .' again. The saved one only goes where it was saved for.');

                    return;
                }

                if ($settings->driver === 'sftp' && $settings->password === null && $settings->privateKey === null) {
                    $validator->errors()->add('password', 'SFTP needs a password or a private key.');
                }

                if ($settings->driver === 'ftp' && $settings->password === null) {
                    $validator->errors()->add('password', 'FTP needs a password.');
                }

                if ($settings->isS3() && $settings->password === null) {
                    $validator->errors()->add('password', 'S3 needs the secret key.');
                }
            },
        ];
    }

    /**
     * The submitted settings, with the saved secrets filled in where a field was left empty.
     * The host key is left out: the connection test supplies it.
     */
    public function settings(): StorageSettings
    {
        $driver = (string) $this->input('driver');
        $s3 = $driver === 's3';
        $endpoint = $s3 ? $this->stringOrNull('endpoint') : null;
        $region = $s3 ? (string) $this->input('region') : null;
        [$host, $port] = $s3
            ? StorageSettings::endpointHostAndPort($endpoint, $region)
            : [(string) $this->input('host'), (int) $this->input('port')];

        $form = fn (?string $password, ?string $privateKey): StorageSettings => new StorageSettings(
            driver: $driver,
            host: $host,
            port: $port,
            username: (string) $this->input('username'),
            password: $password,
            privateKey: $privateKey,
            root: (string) $this->input('root'),
            ftps: ! $s3 && $this->boolean('ftps'),
            hostKey: null,
            endpoint: $endpoint,
            region: $region,
            bucket: $s3 ? (string) $this->input('bucket') : null,
            pathStyle: $s3 && $this->boolean('path_style'),
        );

        $password = $this->stringOrNull('password');
        $privateKey = $driver === 'sftp' ? $this->stringOrNull('private_key') : null;
        $saved = $this->savedLogin();

        // A secret only fits the type it was saved for (#6752): an SFTP password is no S3 key.
        if ($saved !== null && $saved->driver === $driver) {
            $keepPassword = $this->boolean('remove_password') ? null : $saved->password;
            $keepKey = $driver !== 'sftp' || $this->boolean('remove_private_key') ? null : $saved->privateKey;

            // Nor does it go to another server or user, or lose its encryption (#7198): the test
            // would hand it over.
            if ($saved->sameLogin($form(null, null))) {
                $password ??= $keepPassword;
                $privateKey ??= $keepKey;
            } else {
                $this->withheld = $keepPassword !== null || $keepKey !== null;
            }
        }

        return $form(
            $this->boolean('remove_password') ? null : $password,
            $this->boolean('remove_private_key') ? null : $privateKey,
        );
    }

    private function stringOrNull(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) ? $value : null;
    }

    /**
     * What's saved, or the env's when nothing is.
     */
    private function savedLogin(): ?StorageSettings
    {
        $saved = WorldStorageSetting::query()->first();

        if ($saved === null) {
            /** @var array<string, mixed> $env */
            $env = config('world_storage.env');

            return StorageSettings::fromEnv($env);
        }

        try {
            return StorageSettings::fromModel($saved);
        } catch (DecryptException) {
            // APP_KEY changed since it was saved: as good as not set, so it has to be entered again.
            return null;
        }
    }
}
