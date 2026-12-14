<?php

namespace Tests\Support\Concurrency;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

class AdvisoryLockBarrier
{
    public static function waitForBlockedWorker(
        Process $process,
        int $blockingPid,
        int $lockKey,
        int $timeout = 10,
    ): int {
        $deadline = hrtime(true) + ($timeout * 1_000_000_000);

        while (hrtime(true) < $deadline) {
            if (! $process->isRunning()) {
                Assert::fail(
                    'Worker terminated before waiting for the advisory lock. Exit code: '.$process->getExitCode(),
                );
            }

            $process->checkTimeout();

            if (preg_match(
                '/^WORKER_BACKEND_PID=(\d+)\r?$/m',
                $process->getErrorOutput(),
                $matches,
            ) === 1) {
                $workerPid = (int) $matches[1];

                $waiting = DB::scalar(
                    <<<'SQL'
                    SELECT EXISTS (
                        SELECT 1
                        FROM pg_locks
                        WHERE pid = ?
                          AND locktype = 'advisory'
                          AND classid::bigint = (
                              (CAST(? AS bigint) >> 32) & 4294967295
                          )
                          AND objid::bigint = (
                              CAST(? AS bigint) & 4294967295
                          )
                          AND objsubid = 1
                          AND NOT granted
                          AND CAST(? AS integer) = ANY(pg_blocking_pids(pid))
                    )
                    SQL,
                    [
                        $workerPid,
                        $lockKey,
                        $lockKey,
                        $blockingPid,
                    ],
                    useReadPdo: false,
                );

                if ($waiting === true) {
                    return $workerPid;
                }
            }

            usleep(50_000);
        }

        Assert::fail(
            'Worker did not wait for the expected advisory lock.',
        );
    }
}
