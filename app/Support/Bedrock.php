<?php

namespace App\Support;

use Aws\BedrockRuntime\BedrockRuntimeClient;

/**
 * AWS Bedrock (instance role) for structured answers: the model is asked to call one tool whose input is the answer.
 * Current Claude models on Bedrock refuse a forced toolChoice and the temperature parameter, so neither is sent; a JSON
 * object in the text reply is accepted as a fallback. Callers validate the result.
 */
final class Bedrock
{
    public static function client(): BedrockRuntimeClient
    {
        return new BedrockRuntimeClient(['region' => config('legacy.asset_valuation.region'), 'version' => 'latest',
            'http' => ['timeout' => (int) config('legacy.asset_valuation.timeout'), 'connect_timeout' => 10]]);
    }

    /** @return array<string, mixed> the tool input (or JSON reply) */
    public static function tool(BedrockRuntimeClient $client, string $system, string $user, string $tool, array $schema, int $maxTokens = 1500): array
    {
        $res = $client->converse([
            'modelId' => config('legacy.asset_valuation.model'),
            'system' => [['text' => $system.' Always answer by calling the '.$tool.' tool (if you cannot call tools, reply with only a JSON object with the same fields).']],
            'messages' => [['role' => 'user', 'content' => [['text' => $user]]]],
            'inferenceConfig' => ['maxTokens' => $maxTokens],
            'toolConfig' => ['tools' => [['toolSpec' => ['name' => $tool, 'description' => 'Record the answer.', 'inputSchema' => ['json' => $schema]]]]],
        ]);

        return self::answer((array) ($res['output']['message']['content'] ?? []), $tool);
    }

    /** The named tool call's input, else the first JSON object in the text. */
    public static function answer(array $content, string $tool): array
    {
        foreach ($content as $part) {
            if (($part['toolUse']['name'] ?? null) === $tool) {
                return (array) $part['toolUse']['input'];
            }
        }
        foreach ($content as $part) {
            $text = (string) ($part['text'] ?? '');
            if (($a = strpos($text, '{')) !== false && ($b = strrpos($text, '}')) > $a && is_array($j = json_decode(substr($text, $a, $b - $a + 1), true))) {
                return $j;
            }
        }

        throw new \RuntimeException('The model did not return a structured answer.');
    }
}
