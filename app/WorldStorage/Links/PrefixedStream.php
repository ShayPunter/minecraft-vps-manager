<?php

namespace App\WorldStorage\Links;

/**
 * A read stream that gives back some bytes already read from another stream, then the rest
 * of that stream. A link import (#6094) reads the first bytes to tell a zip from a tar.gz
 * before it picks the stored file's name; this hands those bytes on to world storage too.
 */
final class PrefixedStream
{
    private const PROTOCOL = 'mvm-prefixed';

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $inner;

    private string $prefix = '';

    /**
     * @param  resource  $inner
     * @return resource
     */
    public static function wrap($inner, string $prefix)
    {
        if (! in_array(self::PROTOCOL, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::PROTOCOL, self::class);
        }

        $context = stream_context_create([self::PROTOCOL => ['inner' => $inner, 'prefix' => $prefix]]);
        $stream = fopen(self::PROTOCOL.'://download', 'rb', false, $context);

        if ($stream === false) {
            throw new LinkRefused('The download couldn\'t be read.');
        }

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $options = stream_context_get_options($this->context)[self::PROTOCOL] ?? [];

        if (! isset($options['inner']) || ! is_resource($options['inner'])) {
            return false;
        }

        $this->inner = $options['inner'];
        $this->prefix = (string) ($options['prefix'] ?? '');

        return true;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->prefix !== '') {
            $out = substr($this->prefix, 0, $count);
            $this->prefix = (string) substr($this->prefix, strlen($out));

            return $out;
        }

        if ($count < 1) {
            return '';
        }

        return fread($this->inner, $count);
    }

    public function stream_eof(): bool
    {
        return $this->prefix === '' && feof($this->inner);
    }

    /** No size to give: the download's length is unknown here (callers use Content-Length). */
    public function stream_stat(): false
    {
        return false;
    }

    public function stream_close(): void
    {
        if (is_resource($this->inner)) {
            fclose($this->inner);
        }
    }
}
