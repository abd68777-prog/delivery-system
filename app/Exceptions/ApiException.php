<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An API error rendered as { code, message }.
 *
 * The message is the Arabic text from lang/{locale}/errors.php keyed by the code,
 * so the frontend can show it directly.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $replace
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        array $replace = [],
    ) {
        parent::__construct(__("errors.{$errorCode}", $replace));
    }

    public static function forbidden(string $errorCode): self
    {
        return new self(403, $errorCode);
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function conflict(string $errorCode, array $replace = []): self
    {
        return new self(409, $errorCode, $replace);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
        ], $this->status);
    }
}
