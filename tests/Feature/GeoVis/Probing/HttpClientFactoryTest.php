<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Services\GeoVis\Probing\HttpClientFactory;
use App\Services\GeoVis\Probing\SafeHttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpClientFactoryTest extends TestCase
{
    public function test_json_request_returns_a_safe_request(): void
    {
        $factory = app(HttpClientFactory::class);

        $this->assertInstanceOf(SafeHttpRequest::class, $factory->jsonRequest('test-key'));
        $this->assertInstanceOf(SafeHttpRequest::class, $factory->singleAttemptJsonRequest('test-key', 30));
    }

    public function test_single_attempt_request_posts_through_the_safe_client(): void
    {
        Http::fake(['*' => Http::response(['id' => 'resp_1'], 200)]);

        $response = app(HttpClientFactory::class)
            ->singleAttemptJsonRequest('test-key', 30)
            ->post('https://api.openai.com/v1/responses', ['model' => 'gpt-5']);

        $this->assertTrue($response->successful());
        $this->assertSame('resp_1', $response->json('id'));

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && $request->data()['model'] === 'gpt-5';
        });
    }
}
