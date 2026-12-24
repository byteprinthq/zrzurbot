<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a person decided: that they disconnected the bot, and what should reach them how.
        Schema::create('zrzurbot_people', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->timestamp('left_at')->nullable();
            $table->timestamp('chosen_at')->nullable();
            $table->json('choices')->nullable();
        });
        Schema::table('zrzurbot_log', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->nullable()->index()->after('server_id');
            // "extension.kind" of another extension is longer than the bot's own events.
            $table->string('event', 80)->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_people');
    }
};
