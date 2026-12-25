<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tracking\Feed;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A file the fetcher downloaded, as it came from the server; it is not parsed.
 * Austrian Post removes a file once it is downloaded, so this may be the only
 * copy.
 */
final readonly class DownloadedFeedFile
{
    public function __construct(
        private string $name,
        #[SensitiveParameter]
        private string $contents,
        private CarbonImmutable $downloadedAt,
    ) {}

    /** The file name on the server, such as POSTTRACK_0012345678_20251217110854_TE.xml. */
    public function name(): string
    {
        return $this->name;
    }

    /** The bytes of the file. They contain personal data, such as recipient names. */
    public function contents(): string
    {
        return $this->contents;
    }

    /** The size in bytes. */
    public function size(): int
    {
        return strlen($this->contents);
    }

    public function downloadedAt(): CarbonImmutable
    {
        return $this->downloadedAt;
    }
}
