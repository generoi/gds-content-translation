<?php

namespace GeneroWP\ContentTranslation;

if (! defined('ABSPATH')) {
    exit;
}

class Settings
{
    public const optionKey = 'gds_content_translation_hidden_post_types';

    private const pageSlug = 'mlang_content_translation_settings';

    /** @var list<string> */
    private const defaultHiddenPostTypes = [
        'nav_menu_item',
        'wp_navigation',
    ];

    public static function init(): void
    {
        $settings = new self;
        $settings->registerHooks();
    }

    private function registerHooks(): void
    {
        add_action('admin_menu', [$this, 'registerMenu'], 21);
        add_action('admin_init', [$this, 'handleSave']);
        add_action('admin_init', [$this, 'handleBlockRulesCheck']);
        add_action('admin_init', [self::class, 'ensureOption']);
    }

    /**
     * Store the default once, autoloaded. While the option does not exist,
     * every get_option() for it is its own query, and the admin bar asks for
     * it on every page an administrator sees, front end included.
     */
    public static function ensureOption(): void
    {
        if (get_option(self::optionKey, null) === null) {
            add_option(self::optionKey, self::defaultHiddenPostTypes, '', 'yes');
        }
    }

    public function registerMenu(): void
    {
        if (! function_exists('PLL') || ! PLL()->model->has_languages()) {
            return;
        }

        add_submenu_page(
            'mlang',
            __('Content translation settings', 'gds-content-translation'),
            __('Content translation settings', 'gds-content-translation'),
            'manage_options',
            self::pageSlug,
            [$this, 'renderPage']
        );
    }

    /**
     * One form for the whole page: the post types on the status screen, how
     * AI translations are created, and the AI review.
     */
    public function handleSave(): void
    {
        if (! isset($_POST['gds_ct_settings_submit'])) {
            return;
        }

        if (! current_user_can('manage_options')) {
            return;
        }

        check_admin_referer('gds_content_translation_settings');

        $allSlugs = self::getPolylangPostTypeSlugs();
        $visibleSlugs = isset($_POST['gds_ct_visible_post_types']) && is_array($_POST['gds_ct_visible_post_types'])
            ? array_map('sanitize_key', wp_unslash($_POST['gds_ct_visible_post_types']))
            : [];

        $visibleSlugs = array_values(array_intersect($visibleSlugs, $allSlugs));
        update_option(self::optionKey, array_values(array_diff($allSlugs, $visibleSlugs)));

        ClaudeTranslation::save(Request::key($_POST, 'gds_ct_engine'), Request::key($_POST, 'gds_ct_engine_model'));
        update_option(MachineTranslation::publishOption, isset($_POST['gds_ct_publish']));
        // '1' or '0': false on an option not saved yet would not be saved, and
        // these are on by default.
        update_option(SvgTranslation::autoOption, isset($_POST['gds_ct_svg_auto']) ? '1' : '0');
        update_option(Hyphenation::optionKey, isset($_POST['gds_ct_hyphenation']) ? '1' : '0');
        update_option(DocumentTranslation::optionKey, isset($_POST['gds_ct_documents']));

        $model = Request::key($_POST, 'gds_ct_audit_model');
        $language = Request::key($_POST, 'gds_ct_audit_language');
        $followup = Request::key($_POST, 'gds_ct_audit_followup');

        update_option(TranslationAudit::optionKey, [
            'enabled' => isset($_POST['gds_ct_audit_enabled']),
            'model' => isset(TranslationAudit::models()[$model]) ? $model : TranslationAudit::defaultModel,
            'language' => isset(TranslationAudit::remarkLanguages()[$language]) ? $language : 'target',
            'notes' => isset($_POST['gds_ct_audit_notes']),
            'followup' => in_array($followup, TranslationAudit::followups, true) ? $followup : 'manual',
            'instructions' => TranslationAudit::cleanInstructions(wp_unslash($_POST['gds_ct_audit_instructions'] ?? '')),
        ]);

        add_settings_error('gds_content_translation', 'settings_updated', __('Settings saved.', 'gds-content-translation'), 'success');
    }

    /**
     * Check the block texts when asked: it renders blocks of the site's
     * pages, so not on every visit of the page.
     */
    public function handleBlockRulesCheck(): void
    {
        if (! isset($_POST['gds_ct_block_rules_check']) || ! current_user_can('manage_options')) {
            return;
        }

        check_admin_referer('gds_content_translation_block_rules');
        BlockRulesCheck::run();

        add_settings_error('gds_content_translation', 'block_rules_checked', __('Block texts checked.', 'gds-content-translation'), 'success');
    }

    /**
     * The block texts Polylang does not translate, from the last check.
     */
    private function renderBlockRules(): void
    {
        $check = BlockRulesCheck::cached();

        ?>
        <h2><?php echo esc_html__('Block texts', 'gds-content-translation'); ?></h2>
        <p><?php echo esc_html__('Texts that the theme’s and plugins’ blocks keep in their settings are translated only when they have a translation rule. Without one, the translation shows them in the original language.', 'gds-content-translation'); ?></p>
        <?php if ($check === null) { ?>
            <p class="description"><?php echo esc_html__('Not checked yet. The check renders blocks of the site’s pages and takes a moment.', 'gds-content-translation'); ?></p>
        <?php } elseif ($check['missing'] === []) { ?>
            <p><?php echo esc_html__('Every block text found on the site’s pages has a translation rule.', 'gds-content-translation'); ?></p>
        <?php } else { ?>
            <p><strong><?php echo esc_html__('These block texts are not translated:', 'gds-content-translation'); ?></strong></p>
            <ul class="gds-content-translation-settings__block-rules">
                <?php foreach ($check['missing'] as $missing) { ?>
                    <li>
                        <code><?php echo esc_html($missing['block']); ?></code> → <code><?php echo esc_html($missing['attribute']); ?></code>
                        <?php echo esc_html(sprintf(
                            /* translators: 1: number of pages, 2: example text */
                            _n('(on %1$d page, for example “%2$s”)', '(on %1$d pages, for example “%2$s”)', $missing['pages'], 'gds-content-translation'),
                            $missing['pages'],
                            $missing['example']
                        )); ?>
                    </li>
                <?php } ?>
            </ul>
            <p class="description"><?php
                echo wp_kses(sprintf(
                    /* translators: %s: filter name */
                    __('A developer adds the rules with the %s filter.', 'gds-content-translation'),
                    '<code>gds_content_translation_pll_blocks_rules_for_attributes</code>'
                ), ['code' => []]);
            ?></p>
        <?php } ?>
        <form method="post" action="">
            <?php wp_nonce_field('gds_content_translation_block_rules'); ?>
            <p>
                <button type="submit" name="gds_ct_block_rules_check" value="1" class="button"><?php echo esc_html($check === null ? __('Check block texts', 'gds-content-translation') : __('Check again', 'gds-content-translation')); ?></button>
                <?php if ($check !== null) { ?>
                    <span class="description"><?php echo esc_html(sprintf(
                        /* translators: %s: date and time */
                        __('Last checked %s.', 'gds-content-translation'),
                        wp_date((string) get_option('date_format').' '.(string) get_option('time_format'), $check['checkedAt'])
                    )); ?></span>
                <?php } ?>
            </p>
        </form>
        <?php
    }

    public function renderPage(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $postTypes = self::getAllPostTypes();
        $visibleSlugs = self::getVisiblePostTypeSlugs();
        $audit = TranslationAudit::settings();
        $keySource = TranslationAudit::keySource();
        $keyMessages = [
            'environment' => __('The Claude API key is read from the ANTHROPIC_API_KEY environment variable.', 'gds-content-translation'),
            'constant' => __('The Claude API key is read from the ANTHROPIC_API_KEY constant.', 'gds-content-translation'),
            'option' => __('The Claude API key is read from the WordPress Connectors setting.', 'gds-content-translation'),
        ];

        ?>
        <div class="wrap gds-content-translation">
            <h1><?php echo esc_html__('Content translation settings', 'gds-content-translation'); ?></h1>

            <?php settings_errors('gds_content_translation'); ?>

            <form method="post" action="">
                <?php wp_nonce_field('gds_content_translation_settings'); ?>

                <h2><?php echo esc_html__('Status screen', 'gds-content-translation'); ?></h2>
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Post types', 'gds-content-translation'); ?></th>
                            <td>
                                <?php if ($postTypes === []) { ?>
                                    <p><?php echo esc_html__('No translatable post types are configured in Polylang.', 'gds-content-translation'); ?></p>
                                <?php } else { ?>
                                    <fieldset>
                                        <legend class="screen-reader-text"><?php echo esc_html__('Post types', 'gds-content-translation'); ?></legend>
                                        <?php foreach ($postTypes as $slug => $postType) { ?>
                                            <label style="display: block; margin-bottom: 0.5rem;">
                                                <input type="checkbox" name="gds_ct_visible_post_types[]" value="<?php echo esc_attr($slug); ?>" <?php checked(in_array($slug, $visibleSlugs, true)); ?>>
                                                <?php echo esc_html($postType['label']); ?>
                                                <code><?php echo esc_html($slug); ?></code>
                                            </label>
                                        <?php } ?>
                                        <p class="description"><?php echo esc_html__('Each checked post type gets a tab on the Content translation status screen.', 'gds-content-translation'); ?></p>
                                    </fieldset>
                                <?php } ?>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <h2><?php echo esc_html__('AI translation', 'gds-content-translation'); ?></h2>
                <table class="form-table" role="presentation">
                    <tbody>
                        <?php $engine = ClaudeTranslation::settings(); ?>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Translation engine', 'gds-content-translation'); ?></th>
                            <td>
                                <fieldset>
                                    <legend class="screen-reader-text"><?php echo esc_html__('Translation engine', 'gds-content-translation'); ?></legend>
                                    <label style="display: block; margin-bottom: 0.5rem;">
                                        <input type="radio" name="gds_ct_engine" value="<?php echo esc_attr(ClaudeTranslation::engineDeepl); ?>" <?php checked($engine['engine'], ClaudeTranslation::engineDeepl); ?>>
                                        <?php echo esc_html__('DeepL, as set up in Polylang’s machine translation settings', 'gds-content-translation'); ?>
                                    </label>
                                    <label style="display: block;">
                                        <input type="radio" name="gds_ct_engine" value="<?php echo esc_attr(ClaudeTranslation::engineClaude); ?>" <?php checked($engine['engine'], ClaudeTranslation::engineClaude); ?> <?php disabled($keySource === '' && $engine['engine'] !== ClaudeTranslation::engineClaude); ?>>
                                        <?php echo esc_html__('Claude, with the AI review’s API key', 'gds-content-translation'); ?>
                                    </label>
                                </fieldset>
                                <p>
                                    <label for="gds-ct-engine-model"><?php echo esc_html__('Claude model', 'gds-content-translation'); ?></label>
                                    <select id="gds-ct-engine-model" name="gds_ct_engine_model">
                                        <?php foreach (ClaudeTranslation::models() as $model => $label) { ?>
                                            <option value="<?php echo esc_attr($model); ?>" <?php selected($engine['model'], $model); ?>><?php echo esc_html($label); ?></option>
                                        <?php } ?>
                                    </select>
                                </p>
                                <p class="description"><?php echo esc_html__('Claude translates pages, strings, forms, image texts and SVG labels with the glossary terms each text contains and the instructions for the AI review. Sonnet is fast and suits most sites; Opus is more careful and costs about twice as much. Documents are always translated with DeepL, and Polylang’s own translate button in the editor keeps using DeepL.', 'gds-content-translation'); ?></p>
                                <?php if ($engine['engine'] === ClaudeTranslation::engineClaude && $keySource === '') { ?>
                                    <div class="notice notice-warning inline"><p><?php echo esc_html__('Claude is chosen but no Claude API key was found: DeepL is used until one is set.', 'gds-content-translation'); ?></p></div>
                                <?php } ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Publishing', 'gds-content-translation'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gds_ct_publish" value="1" <?php checked(MachineTranslation::publishesTranslations()); ?>>
                                    <?php echo esc_html__('Publish an AI translation when its original is published, and the patterns it uses', 'gds-content-translation'); ?>
                                </label>
                                <p class="description"><?php echo esc_html__('Unchecked, every new translation is a draft until someone publishes it. Copy original always creates a draft.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Illustrations', 'gds-content-translation'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gds_ct_svg_auto" value="1" <?php checked((bool) get_option(SvgTranslation::autoOption, true)); ?>>
                                    <?php echo esc_html__('Translate the labels of SVG images with the page', 'gds-content-translation'); ?>
                                </label>
                                <p class="description"><?php echo esc_html__('DeepL translates the text in an SVG, with the glossary, into a copy of the file in the translation’s language, which the translation then shows. Labels can be corrected afterwards. Costs about as much as a sentence of the page.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                        <?php if (Hyphenation::isAvailable()) { ?>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Soft hyphens', 'gds-content-translation'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gds_ct_hyphenation" value="1" <?php checked((bool) get_option(Hyphenation::optionKey, true)); ?>>
                                    <?php echo esc_html__('Add soft hyphens to the long words of headings and buttons', 'gds-content-translation'); ?>
                                </label>
                                <p class="description"><?php echo esc_html(sprintf(
                                    /* translators: %d: number of letters */
                                    __('Words of %d letters or more get a few places where a narrow screen may break them, by the language’s hyphenation rules, when a translation is created and when a suggestion is used. They show in the editor as soft hyphens to move or remove; a word that has one is left as it is. For originals and older translations: “Add soft hyphens…” on the status screen.', 'gds-content-translation'),
                                    Hyphenation::minLength()
                                )); ?></p>
                            </td>
                        </tr>
                        <?php } ?>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Documents', 'gds-content-translation'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gds_ct_documents" value="1" <?php checked((bool) get_option(DocumentTranslation::optionKey, false)); ?>>
                                    <?php echo esc_html__('Offer to translate PDF, Word, PowerPoint and Excel files with DeepL', 'gds-content-translation'); ?>
                                </label>
                                <p class="description"><?php echo esc_html(sprintf(
                                    /* translators: %s: number of characters */
                                    __('One file at a time, when someone asks for it. DeepL bills every file as at least %s characters, about the cost of translating 20 pages, and the layout of a designed PDF can break: the result is a draft to check before it is used.', 'gds-content-translation'),
                                    number_format_i18n(DeeplApi::documentMinimumCharacters)
                                )); ?></p>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <h2><?php echo esc_html__('AI review', 'gds-content-translation'); ?></h2>
                <p><?php echo esc_html__('After an AI translation, Claude compares its content and ACF text fields with the original, in the background. Its remarks show on the status screen, on the review page and as notes in the editor; the translation only changes when someone uses a suggestion, or when the suggestions are set to be applied automatically (below).', 'gds-content-translation'); ?></p>
                <?php if ($keySource === '') { ?>
                    <div class="notice notice-warning inline"><p><?php echo esc_html__('No Claude API key found. Set ANTHROPIC_API_KEY in the site environment (.env) to turn on the AI review.', 'gds-content-translation'); ?></p></div>
                <?php } else { ?>
                    <p class="description"><?php echo esc_html($keyMessages[$keySource]); ?></p>
                <?php } ?>
                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row"><?php echo esc_html__('AI review', 'gds-content-translation'); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="gds_ct_audit_enabled" value="1" <?php checked($audit['enabled']); ?>>
                                    <?php echo esc_html__('Review AI translations', 'gds-content-translation'); ?>
                                </label>
                                <br>
                                <label>
                                    <input type="checkbox" name="gds_ct_audit_notes" value="1" <?php checked($audit['notes']); ?>>
                                    <?php echo esc_html__('Add each remark as a note on its block in the editor', 'gds-content-translation'); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="gds-ct-audit-model"><?php echo esc_html__('Model', 'gds-content-translation'); ?></label></th>
                            <td>
                                <select id="gds-ct-audit-model" name="gds_ct_audit_model">
                                    <?php foreach (TranslationAudit::models() as $model => $label) { ?>
                                        <option value="<?php echo esc_attr($model); ?>" <?php selected($audit['model'], $model); ?>><?php echo esc_html($label); ?></option>
                                    <?php } ?>
                                </select>
                                <p class="description"><?php echo esc_html__('Sonnet suits most sites; Opus is more thorough and costs about twice as much, Haiku is cheaper and misses more.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="gds-ct-audit-language"><?php echo esc_html__('Language of the remarks', 'gds-content-translation'); ?></label></th>
                            <td>
                                <select id="gds-ct-audit-language" name="gds_ct_audit_language">
                                    <?php foreach (TranslationAudit::remarkLanguages() as $language => $label) { ?>
                                        <option value="<?php echo esc_attr($language); ?>" <?php selected($audit['language'], $language); ?>><?php echo esc_html($label); ?></option>
                                    <?php } ?>
                                </select>
                                <p class="description"><?php echo esc_html__('The translation’s language suits a translator working into it.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><?php echo esc_html__('Default way to AI translate', 'gds-content-translation'); ?></th>
                            <td>
                                <fieldset>
                                    <legend class="screen-reader-text"><?php echo esc_html__('Default way to AI translate', 'gds-content-translation'); ?></legend>
                                    <?php foreach (TranslationAudit::followupOptions() as $value => $option) { ?>
                                        <div style="margin-bottom: 10px;">
                                            <label style="margin-bottom: 0;">
                                                <input type="radio" name="gds_ct_audit_followup" value="<?php echo esc_attr($value); ?>" aria-describedby="gds-ct-followup-<?php echo esc_attr($value); ?>" <?php checked($audit['followup'], $value); ?>>
                                                <strong><?php echo esc_html($option['label']); ?></strong>
                                            </label>
                                            <p id="gds-ct-followup-<?php echo esc_attr($value); ?>" class="description" style="margin: 2px 0 0 24px;"><?php echo esc_html($option['description']); ?></p>
                                        </div>
                                    <?php } ?>
                                </fieldset>
                                <p class="description"><?php echo esc_html__('What happens with the AI review’s suggestions. It can be chosen each time on the status screen.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="gds-ct-audit-instructions"><?php echo esc_html__('Instructions for the AI review', 'gds-content-translation'); ?></label></th>
                            <td>
                                <textarea id="gds-ct-audit-instructions" name="gds_ct_audit_instructions" class="large-text" rows="6" maxlength="<?php echo esc_attr((string) TranslationAudit::instructionsMax); ?>" placeholder="<?php echo esc_attr__('For example: “Read more” is always “Läs mer” in Swedish. Brand and product names stay as they are. Use a formal tone.', 'gds-content-translation'); ?>"><?php echo esc_textarea($audit['instructions']); ?></textarea>
                                <p class="description"><?php echo esc_html__('Sent with every review: required terms, names that stay untranslated, tone. The review reports a translation that does not follow them, and its suggestions follow them. Instructions for one translation can be added when starting it.', 'gds-content-translation'); ?></p>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <?php submit_button(__('Save settings', 'gds-content-translation'), 'primary', 'gds_ct_settings_submit'); ?>
            </form>

            <?php $this->renderBlockRules(); ?>

            <p>
                <a href="<?php echo esc_url(Admin::getPageUrl()); ?>"><?php echo esc_html__('← Back to Content translation status', 'gds-content-translation'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * @return list<string>
     */
    public static function getHiddenPostTypes(): array
    {
        $hidden = get_option(self::optionKey, null);

        if (! is_array($hidden)) {
            $hidden = self::defaultHiddenPostTypes;
        }

        $hidden = array_map('sanitize_key', $hidden);

        $filterExcluded = apply_filters('gds_content_translation_excluded_post_types', []);

        if (is_array($filterExcluded) && $filterExcluded !== []) {
            $hidden = array_merge($hidden, array_map('sanitize_key', $filterExcluded));
        }

        return array_values(array_unique(array_filter($hidden)));
    }

    /**
     * @return list<string>
     */
    public static function getVisiblePostTypeSlugs(): array
    {
        $allSlugs = self::getPolylangPostTypeSlugs();
        $hiddenSlugs = self::getHiddenPostTypes();

        return array_values(array_diff($allSlugs, $hiddenSlugs));
    }

    public static function isPostTypeVisible(string $postType): bool
    {
        return in_array($postType, self::getVisiblePostTypeSlugs(), true);
    }

    /**
     * @return array<string, array{label: string, icon: string}>
     */
    public static function getAllPostTypes(): array
    {
        if (! function_exists('PLL')) {
            return [];
        }

        $postTypes = [];

        foreach (self::getPolylangPostTypeSlugs() as $slug) {
            $object = get_post_type_object($slug);

            if (! $object) {
                continue;
            }

            $postTypes[$slug] = [
                'label' => $object->labels->name,
                'icon' => is_string($object->menu_icon) ? $object->menu_icon : 'dashicons-admin-post',
            ];
        }

        uasort($postTypes, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $postTypes;
    }

    /**
     * @return list<string>
     */
    private static function getPolylangPostTypeSlugs(): array
    {
        if (! function_exists('PLL')) {
            return [];
        }

        $slugs = PLL()->model->get_translated_post_types();

        return is_array($slugs) ? array_values(array_map('sanitize_key', $slugs)) : [];
    }
}
