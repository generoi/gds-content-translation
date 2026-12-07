<?php

namespace GeneroWP\ContentTranslation;

use PLL_Language;
use WP_Error;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Claude as the machine translation engine, instead of DeepL: chosen on the
 * settings page, with the AI review's API key.
 *
 * Texts go to Claude in batches, as JSON with an id each, and come back as
 * JSON. Like with DeepL, scripts, styles and Polylang's nested-block
 * stand-ins are swapped for placeholders that Claude keeps, soft hyphens are
 * taken out, and the glossary terms found in a batch go with it, as a table
 * of required translations.
 */
final class ClaudeTranslation
{
    public const optionKey = 'gds_content_translation_engine';

    public const engineDeepl = 'deepl';

    public const engineClaude = 'claude';

    public const defaultModel = 'claude-sonnet-5-5';

    /** Texts per call. */
    private const textsPerRequest = 40;

    /** Characters per call, so that the answer fits in the output tokens. */
    private const charactersPerRequest = 12_000;

    private const maxTokens = 32_000;

    private const placeholderPattern = '#<gds-keep i="\d+"\s*(?:/>|></gds-keep>)#';

    /**
     * @return array<string, string> Engine => label.
     */
    public static function engines(): array
    {
        return [
            self::engineDeepl => __('DeepL', 'gds-content-translation'),
            self::engineClaude => __('Claude', 'gds-content-translation'),
        ];
    }

    /**
     * @return array<string, string> Model ID => label.
     */
    public static function models(): array
    {
        return [
            'claude-sonnet-5-5' => 'Claude Sonnet 5.5',
            'claude-opus-5-5' => 'Claude Opus 5.5',
        ];
    }

    /**
     * @return array{engine: string, model: string}
     */
    public static function settings(): array
    {
        $saved = get_option(self::optionKey, []);
        $saved = is_array($saved) ? $saved : [];

        return [
            'engine' => is_string($saved['engine'] ?? null) && isset(self::engines()[$saved['engine']]) ? $saved['engine'] : self::engineDeepl,
            'model' => is_string($saved['model'] ?? null) && isset(self::models()[$saved['model']]) ? $saved['model'] : self::defaultModel,
        ];
    }

    public static function save(string $engine, string $model): void
    {
        update_option(self::optionKey, [
            'engine' => isset(self::engines()[$engine]) ? $engine : self::engineDeepl,
            'model' => isset(self::models()[$model]) ? $model : self::defaultModel,
        ]);
    }

    /**
     * The engine chosen, or what `gds_content_translation_engine` makes of it.
     */
    public static function engine(): string
    {
        return (string) apply_filters('gds_content_translation_engine', self::settings()['engine']);
    }

    public static function model(): string
    {
        return (string) apply_filters('gds_content_translation_claude_translation_model', self::settings()['model']);
    }

    /**
     * Whether texts are translated with Claude: it is chosen and has a key.
     */
    public static function isActive(): bool
    {
        return self::engine() === self::engineClaude && TranslationAudit::isConfigured();
    }

    /**
     * Translate texts, in order. A text with nothing to translate (no
     * letters) comes back as it is, and a text that appears twice is sent
     * once.
     *
     * @param  list<string>  $texts
     * @return list<string>|WP_Error
     */
    public static function translate(array $texts, ?PLL_Language $source, PLL_Language $target): array|WP_Error
    {
        $texts = array_values($texts);
        $results = [];
        $unique = [];

        foreach ($texts as $index => $text) {
            if (! preg_match('/\p{L}/u', wp_strip_all_tags((string) $text))) {
                $results[$index] = (string) $text;

                continue;
            }

            $unique[(string) $text][] = $index;
        }

        if ($unique !== []) {
            $translated = self::translateUnique(array_map('strval', array_keys($unique)), $source, $target);

            if ($translated instanceof WP_Error) {
                return $translated;
            }

            foreach (array_values($unique) as $i => $indexes) {
                foreach ($indexes as $index) {
                    $results[$index] = $translated[$i];
                }
            }
        }

        ksort($results);

        return array_values($results);
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>|WP_Error
     */
    private static function translateUnique(array $texts, ?PLL_Language $source, PLL_Language $target): array|WP_Error
    {
        $prepared = array_map([self::class, 'prepare'], $texts);
        $translations = [];

        foreach (self::chunks(array_column($prepared, 'text')) as $chunk) {
            $result = self::translateChunk($chunk, $source, $target);

            if ($result instanceof WP_Error) {
                return $result;
            }

            $translations += $result;
        }

        $out = [];

        foreach ($prepared as $index => $item) {
            $out[] = self::finish($item, (string) ($translations[$index] ?? ''));
        }

        return $out;
    }

    /**
     * A text as it is sent: without soft hyphens, its code and nested blocks
     * as placeholders, without the white space around it.
     *
     * @return array{text: string, kept: list<string>, before: string, after: string}
     */
    public static function prepare(string $text): array
    {
        [$text, $kept] = DeeplCode::protect(SoftHyphens::strip($text));

        foreach ([TranslationAudit::blockPlaceholder, '<pre>Polylang placeholder do not modify</pre>'] as $placeholder) {
            while (($at = strpos($text, $placeholder)) !== false) {
                $kept[] = $placeholder;
                $text = substr_replace($text, '<gds-keep i="'.(count($kept) - 1).'"></gds-keep>', $at, strlen($placeholder));
            }
        }

        preg_match('/^\s*/u', $text, $before);
        preg_match('/\s*$/u', $text, $after);

        return [
            'text' => trim($text),
            'kept' => $kept,
            'before' => $before[0] ?? '',
            'after' => $after[0] ?? '',
        ];
    }

    /**
     * The translation as it is saved: its placeholders back to what they
     * stood for, with the original's white space around it.
     *
     * @param  array{text: string, kept: list<string>, before: string, after: string}  $item
     */
    public static function finish(array $item, string $translation): string
    {
        return $item['before'].DeeplCode::restore(trim($translation), $item['kept']).$item['after'];
    }

    /**
     * Groups of texts to send together, by count and by length; the keys are
     * kept.
     *
     * @param  array<int, string>  $texts
     * @return list<array<int, string>>
     */
    public static function chunks(array $texts): array
    {
        $chunks = [];
        $chunk = [];
        $size = 0;

        foreach ($texts as $index => $text) {
            $length = mb_strlen($text);

            if ($chunk !== [] && (count($chunk) >= self::textsPerRequest || $size + $length > self::charactersPerRequest)) {
                $chunks[] = $chunk;
                $chunk = [];
                $size = 0;
            }

            $chunk[$index] = $text;
            $size += $length;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }

    /**
     * One call for some of the texts. Texts missing from the answer, or
     * with placeholders lost, are asked again on their own once; an answer
     * cut short is asked again in halves.
     *
     * @param  array<int, string>  $texts
     * @return array<int, string>|WP_Error
     */
    private static function translateChunk(array $texts, ?PLL_Language $source, PLL_Language $target, bool $retry = true): array|WP_Error
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(300);
        }

        $message = (new TranslationAudit)->message([
            'model' => self::model(),
            'max_tokens' => self::maxTokens,
            'system' => self::systemPrompt(),
            'messages' => [
                ['role' => 'user', 'content' => self::userPrompt($texts, $source, $target)],
            ],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => self::schema()]],
        ]);

        if ($message instanceof WP_Error) {
            return new WP_Error('gds_ct_claude_translation', $message->get_error_message(), $message->get_error_data());
        }

        if (($message['stop_reason'] ?? '') === 'max_tokens' && count($texts) > 1) {
            $halves = array_chunk($texts, (int) ceil(count($texts) / 2), true);
            $result = [];

            foreach ($halves as $half) {
                $translated = self::translateChunk($half, $source, $target, $retry);

                if ($translated instanceof WP_Error) {
                    return $translated;
                }

                $result += $translated;
            }

            return $result;
        }

        $text = '';

        foreach ((array) ($message['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        $parsed = self::parse($text, $texts);
        $missing = array_diff_key($texts, $parsed);

        if ($missing !== [] && $retry) {
            foreach ($missing as $index => $one) {
                $again = self::translateChunk([$index => $one], $source, $target, false);

                if ($again instanceof WP_Error) {
                    return $again;
                }

                $parsed += $again;
            }

            $missing = [];
        }

        if ($missing !== []) {
            return new WP_Error('gds_ct_claude_incomplete', __('Claude did not translate every text.', 'gds-content-translation'));
        }

        return $parsed;
    }

    /**
     * The translations in an answer, by the id of their text. One that
     * lost or gained a placeholder is left out, to be asked again.
     *
     * @param  array<int, string>  $texts
     * @return array<int, string>
     */
    public static function parse(string $answer, array $texts): array
    {
        $answer = trim($answer);
        $data = json_decode($answer, true);

        if (! is_array($data)) {
            // Text around the JSON, or a code fence.
            $start = strpos($answer, '{');
            $end = strrpos($answer, '}');
            $data = $start !== false && $end > $start ? json_decode(substr($answer, $start, $end - $start + 1), true) : null;
        }

        $items = is_array($data) ? ($data['translations'] ?? (array_is_list($data) ? $data : [])) : [];
        $result = [];

        foreach ((array) $items as $item) {
            if (! is_array($item) || ! isset($item['id'], $item['text']) || ! is_string($item['text'])) {
                continue;
            }

            $id = (int) $item['id'];

            if (! isset($texts[$id]) || $item['text'] === '' && trim($texts[$id]) !== '') {
                continue;
            }

            if (self::placeholders($texts[$id]) !== self::placeholders($item['text'])) {
                continue;
            }

            $result[$id] = $item['text'];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $text): array
    {
        preg_match_all(self::placeholderPattern, $text, $matches);
        $found = array_map(static fn (string $match): string => (string) preg_replace('/\D/', '', $match), $matches[0]);
        sort($found);

        return $found;
    }

    public static function systemPrompt(): string
    {
        return <<<'PROMPT'
You are a professional translator of website content. You translate the texts of a website, given as a JSON list with an id each, into the target language, for publishing as they are.

Rules:
- Translate the meaning naturally and idiomatically for a native reader of the target language, in the tone of the original. Keep the length close to the original's; headings and buttons stay short.
- The texts are HTML fragments or plain text. Keep every HTML tag, attribute and entity exactly as it is and where it belongs in the sentence; translate only the human-readable text, and the values of alt, title, aria-label and placeholder attributes. Never translate URLs, email addresses, class names or other attribute values.
- Elements such as <gds-keep i="0"></gds-keep> are placeholders for code. Keep each one exactly as it is, once, in the matching place.
- Keep the content of elements with translate="no" exactly as it is.
- Keep shortcodes ([like this]), variables (%s, %1$s, {name}, {{name}}, ##name##), numbers, units, prices, product codes and model numbers as they are.
- Brand, company and product names stay as they are unless the glossary gives a translation.
- The glossary lists the site's required translations of terms in these texts. Use them, inflected and compounded as the target language's grammar needs.
- Follow the site's instructions when they are given.
- A text that needs no translation (a name, a code) comes back unchanged.
- Translate every text. Answer only with JSON: {"translations": [{"id": <id>, "text": "<translation>"}]}, one entry for each id.
PROMPT;
    }

    /**
     * @param  array<int, string>  $texts
     */
    public static function userPrompt(array $texts, ?PLL_Language $source, PLL_Language $target): string
    {
        $glossary = $source ? Glossary::termsIn(implode("\n", $texts), Glossary::code($source), Glossary::code($target)) : [];
        $instructions = trim((string) (TranslationAudit::settings()['instructions'] ?? ''));
        $prompt = sprintf("Source language: %s\nTarget language: %s\n", $source ? self::languageName($source) : 'detect it from the texts', self::languageName($target));
        $formality = self::formality($target);

        if ($formality !== '') {
            $prompt .= "Form of address: {$formality}\n";
        }

        if ($glossary !== []) {
            $prompt .= "\nGlossary (required translations):\n| Source term | Translation | Note |\n|---|---|---|\n";

            foreach ($glossary as $term) {
                $prompt .= sprintf("| %s | %s | %s |\n", self::cell($term['source']), self::cell($term['target']), self::cell($term['note'] ?? ''));
            }
        }

        if ($instructions !== '') {
            $prompt .= "\nThe site's instructions:\n{$instructions}\n";
        }

        $items = [];

        foreach ($texts as $id => $text) {
            $items[] = ['id' => $id, 'text' => $text];
        }

        return $prompt."\nTexts:\n".wp_json_encode(['texts' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'translations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'text' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'text'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['translations'],
            'additionalProperties' => false,
        ];
    }

    private static function languageName(PLL_Language $language): string
    {
        return sprintf('%s (%s)', $language->name, $language->locale);
    }

    /**
     * The form of address of a locale (`de_DE_formal`) or of Polylang Pro's
     * DeepL setting, as the instruction says it.
     */
    private static function formality(PLL_Language $language): string
    {
        $options = PLL()->model->options;
        $services = isset($options['machine_translation_services']) ? (array) $options['machine_translation_services'] : [];
        $setting = str_ends_with($language->locale, '_formal') ? 'more' : (str_ends_with($language->locale, '_informal') ? 'less' : (string) ($services['deepl']['formality'] ?? ''));

        return match (true) {
            str_contains($setting, 'more') => 'formal',
            str_contains($setting, 'less') => 'informal',
            default => '',
        };
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}
