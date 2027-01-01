<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * A queue hands a reserved job to another worker once retry_after has passed. When a job may run longer than that (package
 * import and imaging hashing allow 3600 s), the second worker marks it failed ("attempted too many times") while the first
 * is still working, so retry_after must be longer than every job's timeout.
 */
class QueueRetryAfterTest extends TestCase
{
    public function test_retry_after_is_longer_than_every_job_timeout(): void
    {
        $longest = 120; // the workers' --timeout
        foreach (glob(app_path('Jobs/*.php')) ?: [] as $file) {
            if (preg_match('/public\s+int\s+\$timeout\s*=\s*(\d+)\s*;/', (string) file_get_contents($file), $m)) {
                $longest = max($longest, (int) $m[1]);
            }
        }
        $this->assertGreaterThanOrEqual(3600, $longest, 'The scan must find the long-running jobs.');

        foreach (['redis', 'database'] as $connection) {
            $retryAfter = (int) config("queue.connections.{$connection}.retry_after");
            $this->assertGreaterThan($longest, $retryAfter, "queue.connections.{$connection}.retry_after must exceed the longest job timeout ({$longest} s).");
        }
    }
}
