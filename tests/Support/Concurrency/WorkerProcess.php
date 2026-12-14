<?php

namespace Tests\Support\Concurrency;

use Symfony\Component\Process\Process;

class WorkerProcess
{
    /**
     * @param  list<string>  $arguments
     */
    public static function create(
        string $script,
        array $arguments = [],
        int $timeout = 20,
    ): Process {
        return new Process(
            [
                PHP_BINARY,
                base_path('tests/Support/Workers/'.$script),
                ...$arguments,
            ],
            base_path(),
            [
                'APP_ENV' => 'testing',
            ],
            timeout: $timeout,
        );
    }
}
