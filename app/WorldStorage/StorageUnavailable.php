<?php

namespace App\WorldStorage;

use RuntimeException;

/**
 * World storage can't be used. The message is safe to show an admin (no secrets).
 */
class StorageUnavailable extends RuntimeException
{
    /** The same for Admin → World storage itself (#6752), which needn't send anyone there. */
    public readonly string $here;

    public function __construct(string $message, ?string $here = null)
    {
        parent::__construct($message);
        $this->here = $here ?? $message;
    }

    public static function notSetUp(): self
    {
        return new self('World storage isn\'t set up yet: fill it in under Admin → World storage.', 'World storage isn\'t set up yet: fill in the form below.');
    }

    public static function secretsUnreadable(): self
    {
        return new self('The saved world storage password or key can\'t be read, because APP_KEY has changed since they were saved. Enter them again under Admin → World storage.',
            'The saved password or key can\'t be read, because APP_KEY has changed since they were saved. Enter them again below.');
    }

    public static function incomplete(StorageSettings $settings): self
    {
        if ($settings->driver === 'sftp' && $settings->hostKey === null) {
            return new self('The storage server\'s host key isn\'t pinned yet: save the settings under Admin → World storage (that tests the connection and pins it).',
                'The storage server\'s host key isn\'t pinned yet: "Test and save" below tests the connection and pins it.');
        }

        $needs = $settings->driver === 'sftp'
            ? 'World storage needs a password or a private key: add one'
            : 'FTP world storage needs a password: add one';

        return new self("{$needs} under Admin → World storage.", "{$needs} below.");
    }
}
