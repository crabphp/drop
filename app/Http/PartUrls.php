<?php

declare(strict_types=1);

namespace App\Http;

use Crab\Validation\Length;
use Crab\Validation\ListOf;
use Crab\Validation\RejectUnknown;

#[RejectUnknown]
final readonly class PartUrls
{
    /** @param list<int> $parts */
    public function __construct(
        #[Length(min: 64, max: 64)] #[\SensitiveParameter] public string $token,
        #[ListOf('int')] #[Length(min: 1, max: 8)] public array $parts,
    ) {}
}
