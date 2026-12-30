<?php

declare(strict_types=1);

namespace App\Actions;

use App\Files;
use App\Http\AbortUpload;
use App\Http\CompleteUpload;
use App\Http\NewUpload;
use App\Http\PartUrls;
use Crab\Http\Response;

final readonly class Uploads
{
    public function __construct(private Files $files) {}

    public function initiate(NewUpload $input): Response
    {
        return Response::json($this->files->initiate($input->name, $input->size), 201);
    }

    /** @return array<string, mixed> */
    public function parts(string $id, PartUrls $input): array
    {
        return $this->files->parts($id, $input->token, $input->parts);
    }

    /** @return array<string, mixed> */
    public function complete(string $id, CompleteUpload $input): array
    {
        return $this->files->complete($id, $input->token, $input->etags);
    }

    /** @return array<string, mixed> */
    public function abort(string $id, AbortUpload $input): array
    {
        $this->files->abort($id, $input->token);
        return ['aborted' => true];
    }
}
