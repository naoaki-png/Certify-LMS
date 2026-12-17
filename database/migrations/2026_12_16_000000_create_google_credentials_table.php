<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('google_credentials', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // 連携情報はコーチ 1 人につき 1 件
            $table->foreignUlid('user_id')->unique()->constrained('users')->restrictOnDelete();
            // トークンの長さは Google 側で決まっておらず、最大 2048 バイトまで想定する
            $table->text('access_token');
            $table->text('refresh_token');
            $table->dateTime('expires_at');
            $table->string('calendar_id');
            $table->dateTime('connected_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('google_credentials');
    }
};
