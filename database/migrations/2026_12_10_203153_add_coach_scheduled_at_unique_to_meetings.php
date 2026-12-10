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
        Schema::table('meetings', function (Blueprint $table) {
            $table->unique(['coach_id', 'scheduled_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            // UNIQUE は coach_id の外部キーの索引を兼ねるため、外部キーを外してから消し、付け直す
            $table->dropForeign(['coach_id']);
            $table->dropUnique(['coach_id', 'scheduled_at']);
            $table->foreign('coach_id')->references('id')->on('users')->restrictOnDelete();
        });
    }
};
