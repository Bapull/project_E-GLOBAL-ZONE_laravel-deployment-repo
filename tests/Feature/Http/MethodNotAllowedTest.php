<?php

namespace Tests\Feature\Http;

use Tests\TestCase;

class MethodNotAllowedTest extends TestCase
{
    public function test_returns_405_html_page_without_a_title_to_non_json_requests(): void
    {
        $response = $this->put('/api/department');

        $response->assertMethodNotAllowed();
        $response->assertHeader('Allow');
        $response->assertSee('Whoops, looks like something went wrong.');
        $response->assertDontSee('<title', false);
    }
}
