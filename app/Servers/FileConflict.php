<?php

namespace App\Servers;

/**
 * The file isn't the one the page showed any more (#6753), so nothing was written. Carries what
 * the page needs to offer "Load theirs" or "Overwrite", which sends back the version named here:
 * a change after that is a conflict again.
 */
final class FileConflict extends FileRefused
{
    /**
     * @param  string  $version  SHA-256 of what's there now, '' when the file is gone
     * @param  string|null  $by  who changed it last, when the app knows
     * @param  string|null  $at  when, ISO 8601
     */
    public function __construct(
        public readonly string $path,
        public readonly string $version,
        public readonly ?string $by = null,
        public readonly ?string $at = null,
    ) {
        parent::__construct(basename($path).($version === '' ? ' isn\'t there any more.' : ' was changed since it was opened.').' Nothing was saved.');
    }

    /**
     * @return array{path: string, version: string, by: string|null, at: string|null}
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'version' => $this->version, 'by' => $this->by, 'at' => $this->at];
    }
}
