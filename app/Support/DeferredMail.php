<?php

namespace App\Support;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

use function Illuminate\Support\defer;

class DeferredMail
{
    /** @param array<string, mixed> $logContext */
    public static function send(string $to, Mailable $mailable, string $errorLogMessage, array $logContext = []): void
    {
        $task = static function () use ($to, $mailable, $errorLogMessage, $logContext): void {
            try {
                Mail::to($to)->send($mailable);
            } catch (Throwable $exception) {
                Log::error($errorLogMessage, [
                    ...$logContext,
                    'exception' => $exception->getMessage(),
                ]);
            }
        };

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            $task();

            return;
        }

        defer($task);
    }
}
