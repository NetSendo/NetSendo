<?php

namespace App\Services\AI;

/** Pictures that go with a text prompt, in $options['images']. */
final class PromptImages
{
    /** @return list<array{mime: string, data: string}> data is base64 without a prefix */
    public static function from(array $options): array
    {
        return array_values($options['images'] ?? []);
    }

    /** @param  array{mime: string, data: string}  $image */
    public static function dataUrl(array $image): string
    {
        return "data:{$image['mime']};base64,{$image['data']}";
    }

    /**
     * The message content of the OpenAI chat format. Without pictures it stays the bare prompt,
     * which some compatible servers insist on.
     *
     * @return string|list<array<string, mixed>>
     */
    public static function chatContent(string $prompt, array $options): string|array
    {
        $images = self::from($options);

        return $images === [] ? $prompt : [
            ['type' => 'text', 'text' => $prompt],
            ...array_map(fn (array $image) => ['type' => 'image_url', 'image_url' => ['url' => self::dataUrl($image)]], $images),
        ];
    }

    /**
     * Reading pictures takes a model longer than reading text.
     *
     * @param  'plain'|'stream'  $kind
     */
    public static function timeout(array $options, int $default, string $kind): int
    {
        return self::from($options) === [] ? $default : max($default, (int) config("netsendo.brain_attachments.timeout_{$kind}"));
    }
}
