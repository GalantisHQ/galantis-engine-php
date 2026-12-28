<?php

declare(strict_types=1);

namespace Galantis;

use Galantis\Internal\Failure;

/** A file to upload: its bytes, its name and its kind. It is held whole, so a retry sends the same bytes. */
final readonly class File
{
    public function __construct(
        #[\SensitiveParameter] public string $bytes,
        #[\SensitiveParameter] public string $name,
        #[\SensitiveParameter] public string $type = 'application/octet-stream',
    ) {
        if ($name === '') {
            throw Failure::requestInvalid('The file has no name.');
        }
        if (preg_match('~^[\w.+-]+/[\w.+-]+(?:; ?[\w.+-]+=[\w.+-]+)*$~D', $type) !== 1) {
            throw Failure::requestInvalid('The kind of the file has not the form of one, such as `application/pdf`.');
        }
    }

    /** The file at an address of this machine, read now. */
    public static function open(#[\SensitiveParameter] string $path): self
    {
        $bytes = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($bytes === false) {
            throw Failure::requestInvalid('The file could not be read.');
        }

        return new self($bytes, basename($path));
    }
}
