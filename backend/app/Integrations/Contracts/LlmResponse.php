<?php

namespace App\Integrations\Contracts;

final class LlmResponse
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly ?int $promptTokens = null,
        public readonly ?int $completionTokens = null,
        public readonly ?int $totalTokens = null,
    ) {
    }

    /** @return array{prompt_tokens:?int,completion_tokens:?int,total_tokens:?int} */
    public function usage(): array
    {
        return ['prompt_tokens' => $this->promptTokens, 'completion_tokens' => $this->completionTokens, 'total_tokens' => $this->totalTokens];
    }
}
