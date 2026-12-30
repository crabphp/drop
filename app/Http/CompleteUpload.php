<?php

declare(strict_types=1);

namespace App\Http;

use App\Storage\Parts;
use Crab\Validation\Length;
use Crab\Validation\ListOf;
use Crab\Validation\RejectUnknown;

#[RejectUnknown]
final readonly class CompleteUpload
{
    /** @param list<string> $etags Of an upload in parts: one for each part, in order. */
    public function __construct(
        #[Length(min: 64, max: 64)] #[\SensitiveParameter] public string $token,
        #[ListOf('string')] #[Length(max: Parts::MOST)] public array $etags = [],
    ) {}
}
