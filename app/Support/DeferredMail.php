<?php

namespace App\Support;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class DeferredMail
{
    /** @param array<string, mixed> $logContext */
    public static function send(string $to, Mailable $mailable, string $errorLogMessage, array $logContext = []): void
    {
        try {
            Mail::to($to)->queue($mailable);
        } catch (Throwable $exception) {
            Log::error($errorLogMessage, [
                ...$logContext,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
