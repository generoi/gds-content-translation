<?php

namespace GeneroWP\ContentTranslation;

use PLL_Language;
use Translations;
use WP_Error;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Clients\Client_Interface;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Polylang Pro machine translation client that translates with Claude
 * ({@see ClaudeTranslation}), so a page goes through Polylang Pro's
 * pipeline (blocks, post IDs, links, terms, metas) as with DeepL.
 */
class ClaudeClient implements Client_Interface
{
    public function translate(Translations $translations, PLL_Language $target_language, $source_language = null)
    {
        $entries = array_values($translations->entries);

        if ($entries === []) {
            return $translations;
        }

        $translated = ClaudeTranslation::translate(
            array_map(static fn ($entry): string => (string) $entry->singular, $entries),
            $source_language instanceof PLL_Language ? $source_language : null,
            $target_language
        );

        if ($translated instanceof WP_Error) {
            return $translated;
        }

        foreach ($entries as $index => $entry) {
            $entry->translations = [$translated[$index]];
        }

        return $translations;
    }

    public function is_api_key_valid(): WP_Error
    {
        return TranslationAudit::isConfigured()
            ? new WP_Error
            : new WP_Error('gds_ct_claude_key', __('No Claude API key found.', 'gds-content-translation'));
    }

    public function get_usage()
    {
        return [];
    }
}
