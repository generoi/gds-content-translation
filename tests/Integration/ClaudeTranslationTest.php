<?php

namespace GeneroWP\ContentTranslation\Tests\Integration;

use GeneroWP\ContentTranslation\ClaudeClient;
use GeneroWP\ContentTranslation\ClaudeTranslation;
use GeneroWP\ContentTranslation\DeeplApi;
use GeneroWP\ContentTranslation\Glossary;
use GeneroWP\ContentTranslation\Tests\PolylangTestCase;
use GeneroWP\ContentTranslation\TranslationAudit;
use Translation_Entry;
use Translations;
use WP_Error;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Clients\Client_Interface;

/**
 * Claude as the translation engine, with the Claude API faked: an answer
 * that echoes each text with a marker, unless a test gives its own.
 */
class ClaudeTranslationTest extends PolylangTestCase
{
    /** @var list<array<string, mixed>> */
    private array $requests = [];

    /** @var list<array<string, mixed>|callable> Answers in turn; empty: echo. */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        putenv('ANTHROPIC_API_KEY=sk-ant-test');
        add_filter('pre_http_request', [$this, 'fakeHttp'], 10, 3);
        ClaudeTranslation::save(ClaudeTranslation::engineClaude, 'claude-opus-5-5');
    }

    protected function tearDown(): void
    {
        putenv('ANTHROPIC_API_KEY');
        remove_filter('pre_http_request', [$this, 'fakeHttp'], 10);
        delete_option(ClaudeTranslation::optionKey);

        parent::tearDown();
    }

    /**
     * @param  false|array<string, mixed>  $pre
     * @param  array<string, mixed>  $args
     * @return false|array<string, mixed>
     */
    public function fakeHttp($pre, array $args, string $url)
    {
        if (! str_contains($url, 'api.anthropic.com')) {
            return $pre;
        }

        $body = json_decode($args['body'], true);
        $this->requests[] = $body;

        $answer = array_shift($this->answers);

        if (is_callable($answer)) {
            return $answer($body);
        }

        return $answer ?? $this->reply($this->echo($body));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<array{id: int, text: string}>
     */
    private function echo(array $body): array
    {
        $prompt = (string) $body['messages'][0]['content'];
        $texts = json_decode(substr($prompt, strpos($prompt, "Texts:\n") + 7), true)['texts'];

        return array_map(static fn (array $item): array => ['id' => $item['id'], 'text' => 'DE:'.$item['text']], $texts);
    }

    /**
     * @param  list<array{id: int, text: string}>  $translations
     * @return array<string, mixed>
     */
    private function reply(array $translations, int $code = 200, string $stop = 'end_turn'): array
    {
        $message = $code === 200
            ? ['stop_reason' => $stop, 'content' => [['type' => 'text', 'text' => wp_json_encode(['translations' => $translations])]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
            : ['error' => ['message' => 'busy']];

        return ['headers' => [], 'body' => (string) wp_json_encode($message), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    }

    public function test_the_engine_is_chosen_in_the_settings_and_needs_a_key(): void
    {
        $this->assertTrue(ClaudeTranslation::isActive());
        $this->assertSame('claude-opus-5-5', ClaudeTranslation::model());

        putenv('ANTHROPIC_API_KEY');
        $this->assertFalse(ClaudeTranslation::isActive());

        putenv('ANTHROPIC_API_KEY=sk-ant-test');
        ClaudeTranslation::save('nonsense', 'nonsense');
        $this->assertSame(['engine' => 'deepl', 'model' => ClaudeTranslation::defaultModel], ClaudeTranslation::settings());
        $this->assertFalse(ClaudeTranslation::isActive());
    }

    public function test_texts_are_translated_in_order_with_their_code_kept(): void
    {
        $script = '<script>var a = "x";</script>';
        $texts = [' <p>Hello</p>'.$script."\n", '42', 'Hello', 'pilari&shy;perustus', 'Hello', 'Before'.TranslationAudit::blockPlaceholder.'after'];
        $result = DeeplApi::translate($texts, PLL()->model->get_language('en'), PLL()->model->get_language('fi'), true);

        $this->assertSame([' DE:<p>Hello</p>'.$script."\n", '42', 'DE:Hello', 'DE:pilariperustus', 'DE:Hello', 'DE:Before'.TranslationAudit::blockPlaceholder.'after'], $result);
        $this->assertCount(1, $this->requests);
        $this->assertSame('claude-opus-5-5', $this->requests[0]['model']);
        // The code went as a placeholder, a text twice and the number not at all.
        $prompt = (string) $this->requests[0]['messages'][0]['content'];
        $this->assertStringContainsString('<gds-keep i=\"0\"></gds-keep>', $prompt);
        $this->assertStringNotContainsString('var a', $prompt);
        $this->assertSame(1, substr_count($prompt, '"Hello"'));
    }

    public function test_only_the_glossary_terms_in_the_texts_are_sent(): void
    {
        Glossary::add(['sourceLang' => 'EN', 'targetLang' => 'FI', 'source' => 'beam clamp', 'target' => 'palkkikiinnike', 'status' => 'approved']);
        Glossary::add(['sourceLang' => 'EN', 'targetLang' => 'FI', 'source' => 'ladder', 'target' => 'tikkaat', 'status' => 'approved']);

        DeeplApi::translate(['Our Beam Clamp holds.'], PLL()->model->get_language('en'), PLL()->model->get_language('fi'));
        $prompt = (string) $this->requests[0]['messages'][0]['content'];

        $this->assertStringContainsString('| beam clamp | palkkikiinnike |', $prompt);
        $this->assertStringNotContainsString('tikkaat', $prompt);
    }

    public function test_a_busy_api_is_asked_again_and_a_lost_text_on_its_own(): void
    {
        $this->answers = [
            $this->reply([], 429),
            // The second text lost its placeholder: asked again alone.
            fn (array $body): array => $this->reply([['id' => 0, 'text' => 'Yksi'], ['id' => 1, 'text' => 'Kaksi']]),
            fn (array $body): array => $this->reply([['id' => 1, 'text' => 'Kaksi<gds-keep i="0"></gds-keep>']]),
        ];

        $result = ClaudeTranslation::translate(['One', 'Two<script>x()</script>'], PLL()->model->get_language('en'), PLL()->model->get_language('fi'));

        $this->assertSame(['Yksi', 'Kaksi<script>x()</script>'], $result);
        $this->assertCount(3, $this->requests);
    }

    public function test_an_answer_that_never_comes_whole_is_an_error(): void
    {
        $this->answers = [$this->reply([]), $this->reply([])];

        $this->assertInstanceOf(WP_Error::class, ClaudeTranslation::translate(['One'], null, PLL()->model->get_language('fi')));
    }

    public function test_the_answer_is_read_from_around_a_code_fence(): void
    {
        $this->assertSame([0 => 'Yksi'], ClaudeTranslation::parse("```json\n{\"translations\":[{\"id\":0,\"text\":\"Yksi\"},{\"id\":5,\"text\":\"x\"}]}\n```", [0 => 'One']));
    }

    public function test_many_texts_go_in_several_calls(): void
    {
        $chunks = ClaudeTranslation::chunks(array_fill(0, 90, 'Text'));
        $this->assertCount(3, $chunks);
        $this->assertSame(80, array_key_first($chunks[2]));
        $this->assertCount(2, ClaudeTranslation::chunks([str_repeat('a', 10_000), str_repeat('b', 10_000)]));
    }

    public function test_the_polylang_client_fills_the_entries(): void
    {
        if (! interface_exists(Client_Interface::class)) {
            $this->markTestSkipped('Polylang Pro is not available.');
        }

        $translations = new Translations;
        $translations->add_entry(new Translation_Entry(['singular' => '<p>Hello</p>', 'context' => 'a']));
        $translations->add_entry(new Translation_Entry(['singular' => 'World', 'context' => 'b']));

        $result = (new ClaudeClient)->translate($translations, PLL()->model->get_language('fi'), PLL()->model->get_language('en'));

        $this->assertSame(['DE:<p>Hello</p>', 'DE:World'], array_map(static fn ($entry) => $entry->translations[0], array_values($result->entries)));
    }
}
