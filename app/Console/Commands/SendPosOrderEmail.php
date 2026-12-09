<?php

namespace App\Console\Commands;

use App\Http\Controllers\PosController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendPosOrderEmail extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'pos:send-order-email {jobFile : Path to the JSON email job payload}';

    /**
     * The console command description.
     */
    protected $description = 'Generate missing AI product images, render order PDF, and send POS confirmation emails';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        ini_set('max_execution_time', 300);
        set_time_limit(300);

        $jobFile = (string) $this->argument('jobFile');

        if (!is_file($jobFile)) {
            Log::warning('POS email job file not found.', ['job_file' => $jobFile]);
            return self::FAILURE;
        }

        try {
            $raw = file_get_contents($jobFile);
            $payload = is_string($raw) ? json_decode($raw, true) : null;

            if (!is_array($payload)) {
                Log::warning('Invalid POS email job payload.', ['job_file' => $jobFile]);
                return self::FAILURE;
            }

            PosController::processAndSendOrderEmail($payload);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Background POS order email command failed.', [
                'job_file' => $jobFile,
                'error' => $e->getMessage(),
            ]);

            return self::FAILURE;
        } finally {
            if (is_file($jobFile)) {
                @unlink($jobFile);
            }
        }
    }
}
