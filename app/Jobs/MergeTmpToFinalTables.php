<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\Process;

class MergeTmpToFinalTables implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->onQueue('imports');
    }

    public function handle(): void
    {
        Log::info('Merge TMP: job iniciado', [
            'queue' => $this->queue ?? 'imports',
        ]);

        $process = Process::fromShellCommandline('php artisan import:merge', base_path());

        $process->setTimeout(null);

        $process->run(function (string $type, string $buffer): void {

            if ($type === Process::ERR) {
                fwrite(STDERR, $buffer);
            } else {
                fwrite(STDOUT, $buffer);
            }
        });

        if (! $process->isSuccessful()) {
            $exitCode = $process->getExitCode();

            fwrite(STDERR, "[ERROR] Merge KO (exitCode={$exitCode})\n");

            Log::error('Merge TMP: job KO', [
                'exitCode' => $exitCode,
                'errorOutput' => $process->getErrorOutput(),
                'output' => $process->getOutput(),
            ]);

            throw new RuntimeException('Merge fallido');
        }

        Log::info('Merge TMP: job finalizado OK');
    }
}
