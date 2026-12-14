<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_normal_response_has_all_cors_headers(): void
    {
        $response = $this->getJson('/api/notice?noti_url=zone&num_of_notice=5');

        $this->assertCorsHeaders($response);
    }

    public function test_unknown_route_response_has_all_cors_headers(): void
    {
        $response = $this->getJson('/api/unknown-route');

        $response->assertNotFound();
        $this->assertCorsHeaders($response);
    }

    public function test_preflight_request_returns_200_with_all_cors_headers(): void
    {
        $response = $this->options('/api/login/admin');

        $response->assertOk();
        $this->assertCorsHeaders($response);
    }

    private function assertCorsHeaders(TestResponse $response): void
    {
        $response->assertHeader('Access-Control-Allow-Origin', '*');
        $response->assertHeader('Access-Control-Allow-Methods', '*');
        $response->assertHeader('Access-Control-Allow-Headers', '*');
        $response->assertHeader('Access-Control-Expose-Headers', 'content-disposition');
    }
}
