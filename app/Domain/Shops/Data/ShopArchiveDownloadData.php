<?php

namespace App\Domain\Shops\Data;

/** Metadane zweryfikowanego pobrania gotowego archiwum ZIP sklepu. */
final readonly class ShopArchiveDownloadData
{
    public function __construct(
        public int $archiveId,
        public string $filePath,
        public string $downloadName,
    ) {}
}
