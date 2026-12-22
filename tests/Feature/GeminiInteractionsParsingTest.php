<?php

namespace Tests\Feature;

use App\Services\Ai\Clients\GeminiClient;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\PlatformDynamicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression: live Interactions API returns steps[].content[].text, not
 * outputs[].text. Phase 3 GeminiClient only read outputs, so simulation
 * ai_runs recorded empty_response (understanding null, tokens 0) even
 * though the AI Integration connection test answered.
 */
class GeminiInteractionsParsingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.key' => 'test-key']);
        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-3.5-flash-lite',
            'usd_to_bdt' => 122.0,
        ]);
    }

    public function test_steps_model_output_shape_parses_json_and_tokens(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'id' => 'int_123',
                'status' => 'completed',
                'steps' => [
                    ['type' => 'user_input', 'content' => [['type' => 'text', 'text' => 'dam koto']]],
                    ['type' => 'model_output', 'content' => [
                        ['type' => 'text', 'text' => '{"intent":"price_query","language":"banglish"}'],
                    ]],
                ],
                'usage' => ['total_input_tokens' => 321, 'total_output_tokens' => 45, 'total_tokens' => 366],
            ], 200),
        ]);

        $res = app(GeminiClient::class)->generate(
            new LLMRequest(taskType: 'light', prompt: 'dam koto', expectJson: true),
            'gemini-3.5-flash-lite',
        );

        $this->assertTrue($res->ok, 'failure: '.($res->errorReason ?? 'none'));
        $this->assertSame('price_query', $res->json['intent'] ?? null);
        $this->assertSame(321, $res->inputTokens);
        $this->assertSame(45, $res->outputTokens);
    }

    public function test_outputs_shape_still_parses(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'outputs' => [['type' => 'text', 'text' => 'hello']],
                'usage' => ['total_input_tokens' => 10, 'total_output_tokens' => 2],
            ], 200),
        ]);

        $res = app(GeminiClient::class)->generate(
            new LLMRequest(taskType: 'light', prompt: 'hi'),
            'gemini-3.5-flash-lite',
        );

        $this->assertTrue($res->ok);
        $this->assertSame('hello', $res->text);
    }
}
