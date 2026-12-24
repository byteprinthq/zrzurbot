<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One person of the panel and one person of Zrzur.
        Schema::create('zrzurbot_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->unique();
            $table->string('zrzur_id', 40)->unique();
            $table->string('name', 80);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        // What the bot writes by itself: one server in one channel.
        Schema::create('zrzurbot_posts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->string('channel_id', 40);
            $table->boolean('card')->default(true);
            $table->boolean('address')->default(false);
            $table->json('alerts');
            $table->string('message_id', 40)->nullable();
            $table->string('state', 20)->nullable();
            $table->string('shown', 64)->nullable();
            $table->timestamp('shown_at')->nullable();
            $table->smallInteger('off_count')->default(0);
            $table->timestamp('off_since')->nullable();
            $table->boolean('told_down')->default(false);
            $table->boolean('told_disk')->default(false);
            $table->timestamp('backups_after')->nullable();
            $table->string('problem', 40)->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamps();
            $table->unique(['server_id', 'channel_id']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_posts');
        Schema::dropIfExists('zrzurbot_links');
    }
};
