<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 管理者お知らせの配信履歴。
 *
 * 配信件数と配信日時は配信した時点の値を持ち、後から受講生の状態が変わっても変えない。
 * 資格は下書きに戻して物理削除できるため、削除時は参照だけを外して履歴を残す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 200);
            $table->text('body');
            $table->string('target_type', 20);
            $table->foreignUlid('target_certification_id')
                ->nullable()
                ->constrained('certifications')
                ->nullOnDelete();
            $table->foreignUlid('target_user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignUlid('created_by_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->unsignedInteger('dispatched_count')->default(0);
            $table->timestamp('dispatched_at');
            $table->timestamps();

            $table->index('dispatched_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
