<?php

namespace App\Integrations\Contracts;

/**
 * Capability "llm_provider": a chat-completion model DMS may ask for text (summaries, explanations, drafts).
 *
 * A provider is advisory only: nothing it returns is executed, approved or published by DMS. Core code reaches providers through
 * App\Ai\LlmGateway, never directly, and works without any provider ("Rule-based mode").
 */
interface LlmProvider
{
    /**
     * @param  list<array{role:string,content:string}>  $messages
     * @param  array{json?:bool,max_tokens?:int,temperature?:float}  $options
     *
     * @throws \App\Integrations\Support\LlmException when the model could not be reached or answered badly
     */
    public function chat(ConnectorContext $context, array $messages, array $options = []): LlmResponse;
}
