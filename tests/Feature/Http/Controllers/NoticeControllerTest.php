<?php

namespace Tests\Feature\Http\Controllers;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NoticeControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_model_dates_in_y_m_d_h_i_s_format(): void
    {
        DB::table('notices')->insert([
            'noti_url' => 'zone',
            'noti_title' => 'Notice Title',
            'noti_content' => 'Notice Content',
            'noti_views' => 0,
            'created_at' => '2026-12-01 09:30:15',
            'updated_at' => '2026-12-01 09:30:15',
        ]);

        $response = $this->getJson('/api/notice?noti_url=zone&num_of_notice=5');

        $response->assertCreated();
        $this->assertSame('2026-12-01 09:30:15', $response->json('data.data.0.created_at'));
    }

    /**
     * 페이지네이션 응답에 라라벨 6 에 없던 links 키가 포함되지 않아야 하고, per_page 는 요청 값 그대로여야 한다.
     */
    public function test_paginated_list_has_no_links_and_per_page_is_raw_input(): void
    {
        $response = $this->getJson('/api/notice?noti_url=zone&num_of_notice=5');

        $response->assertCreated();
        $this->assertArrayNotHasKey('links', $response->json('data'));
        $this->assertSame('5', $response->json('data.per_page'));
    }

    /**
     * 모델 바인딩 실패 시 메시지의 App\Models\ 네임스페이스가 App\ 로 응답되어야 한다.
     */
    public function test_model_not_found_message_uses_legacy_app_namespace(): void
    {
        $response = $this->getJson('/api/notice/999');

        $response->assertNotFound();
        $response->assertExactJson([
            'message' => 'No query results for model [App\Notice] 999',
        ]);
    }

    /**
     * 존재하지 않는 라우트의 404 는 라라벨 6 과 동일하게 빈 메시지를 pretty-print JSON 으로 응답해야 한다.
     */
    public function test_unknown_route_returns_empty_message_as_pretty_json(): void
    {
        $response = $this->getJson('/api/unknown-route');

        $response->assertNotFound();
        $this->assertSame(
            json_encode(['message' => ''], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            $response->getContent()
        );
    }

    /**
     * 허용되지 않은 메서드의 405 는 라라벨 6 의 메시지와 Allow 헤더로 응답해야 한다.
     */
    public function test_method_not_allowed_returns_legacy_message_and_allow_header(): void
    {
        $response = $this->getJson('/api/password/update');

        $response->assertStatus(405);
        $response->assertHeader('Allow', 'POST');
        $response->assertExactJson([
            'message' => 'The GET method is not supported for this route. Supported methods: POST.',
        ]);
    }
}
