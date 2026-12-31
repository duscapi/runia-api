<?php
namespace App\Exceptions;
use Illuminate\Http\JsonResponse;
/** A refusal the app can explain: a stable code plus a message for the person. */
final class AppRejected extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, private int $status, private array $extra = []) { parent::__construct($message); }
    public function report(): bool { return true; }
    public function render(): JsonResponse
    {
        return response()->json(['code' => $this->reason, 'message' => $this->getMessage()] + ($this->reason === 'clock' ? ['server_time' => time()] : []) + $this->extra, $this->status)
            ->header('Cache-Control', 'no-store');
    }
}
