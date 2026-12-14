<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Passport 7 시절의 oauth_* 테이블을 제거 (이후 Passport 13 마이그레이션에서 재생성)
        Schema::disableForeignKeyConstraints();

        Schema::dropIfExists('oauth_access_token_providers');
        Schema::dropIfExists('oauth_auth_codes');
        Schema::dropIfExists('oauth_access_tokens');
        Schema::dropIfExists('oauth_refresh_tokens');
        Schema::dropIfExists('oauth_clients');
        Schema::dropIfExists('oauth_personal_access_clients');
        Schema::dropIfExists('oauth_device_codes');

        Schema::enableForeignKeyConstraints();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // 삭제된 레거시 oauth_* 테이블은 복구하지 않음
    }
};
