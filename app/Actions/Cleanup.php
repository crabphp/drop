<?php

declare(strict_types=1);

namespace App\Actions;

use App\Files;
use Crab\Contracts\Database\Database;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final readonly class Cleanup
{
    public function __construct(private Database $db, private Files $files, private ClockInterface $clock, private LoggerInterface $logger) {}

    /** @return array{deleted: int, failed: int} */
    public function handle(): array
    {
        $now = $this->clock->now()->getTimestamp();
        $deleted = 0;
        $failed = 0;
        $files = $this->db->table('files')->where('cleanup_after', '<=', $now)->orderBy('cleanup_after')->limit(200)->get();
        foreach ($files as $file) {
            try {
                $deleted += $this->files->discard($file);
            } catch (\Throwable) {
                $failed++;
                // Do not log signed URLs, credentials, filenames or SDK exception bodies.
                $this->logger->warning('Drop cleanup could not delete an expired object or upload; it will retry.');
            }
        }
        $this->db->table('admin_sessions')->where('expires_at', '<=', $now)->delete();
        $this->db->table('rate_limits')->where('expires_at', '<=', $now)->delete();
        return ['deleted' => $deleted, 'failed' => $failed];
    }
}
