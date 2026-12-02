<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * The domain exception: every business rejection is thrown as this, with a
 * fixed ErrorCode. Rendered as { message, code, context? } with the Arabic
 * message from lang/ar/errors.php; the HTTP status comes from the code.
 *
 *     throw new ApiException(ErrorCode::CaptainLimitReached, context: [
 *         'captain_id' => 4, 'open_orders' => 2, 'max_open_orders' => 2,
 *     ]);
 */
final class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context  Extra data for the frontend (openapi: Error.context).
     * @param  array<string, mixed>  $replace  Placeholders for the message, e.g. ['name' => ...] for :name.
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        public readonly array $context = [],
        array $replace = [],
    ) {
        parent::__construct($errorCode->message($replace));
    }

    public function status(): int
    {
        return $this->errorCode->status();
    }

    public function render(): JsonResponse
    {
        return self::response($this->errorCode, $this->getMessage(), $this->context);
    }

    /**
     * The single place that builds the error body.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, list<string>>  $errors
     */
    public static function response(ErrorCode $code, ?string $message = null, array $context = [], array $errors = []): JsonResponse
    {
        $body = [
            'message' => $message ?? $code->message(),
            'code' => $code->value,
        ];

        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        if ($context !== []) {
            $body['context'] = $context;
        }

        return response()->json($body, $code->status());
    }
}
