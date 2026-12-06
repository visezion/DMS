<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Domain error of the Workstation Protection module. It renders itself as the module's consistent
 * JSON error envelope: {"message": "...", "code": "snake_case", "errors"?: {...}, "details"?: {...}}.
 */
class ProtectionException extends \RuntimeException
{
    /**
     * @param  array<string,mixed>  $errors  field => messages (validation style)
     * @param  array<string,mixed>  $details  extra machine-readable context
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $errors = [],
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string,mixed>  $errors
     */
    public static function validation(array $errors, string $message = 'The given data was invalid.'): self
    {
        return new self($message, 'validation_failed', 422, $errors);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.'): self
    {
        return new self($message, 'forbidden', 403);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self($message, 'not_found', 404);
    }

    public static function conflict(string $code, string $message, array $details = []): self
    {
        return new self($message, $code, 409, [], $details);
    }

    public static function rule(string $code, string $message, int $status = 422, array $details = []): self
    {
        return new self($message, $code, $status, [], $details);
    }

    /**
     * Expected domain errors are part of normal operation and must not be logged as application errors.
     */
    public function report(): bool
    {
        return false;
    }

    public function render(Request $request): JsonResponse
    {
        $body = ['message' => $this->getMessage(), 'code' => $this->errorCode];
        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }
        if ($this->details !== []) {
            $body['details'] = $this->details;
        }

        return response()->json($body, $this->status);
    }
}
