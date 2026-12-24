<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "These events, of these servers, told there." With a server_id: the rule of the owner of that server.
        Schema::create('zrzurbot_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->nullable()->index();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('name', 60);
            $table->boolean('enabled')->default(true);
            $table->json('events');
            $table->json('scope')->nullable();
            $table->string('channel_id', 40)->nullable();
            $table->text('webhook')->nullable();
            $table->string('mention', 40)->default('');
            $table->string('quiet_from', 5)->nullable();
            $table->string('quiet_to', 5)->nullable();
            $table->string('timezone', 64)->default('UTC');
            $table->boolean('bundle')->default(true);
            $table->string('text', 500)->nullable();
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });

        // The queue of messages and, afterwards, what became of them. Commands of the chat are written here too.
        Schema::create('zrzurbot_log', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10);
            $table->unsignedBigInteger('rule_id')->nullable()->index();
            $table->unsignedInteger('server_id')->nullable()->index();
            $table->string('event', 40);
            $table->json('data')->nullable();
            $table->string('who', 80)->nullable();
            $table->string('state', 10)->default('waiting');
            $table->string('reason', 40)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('due_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['state', 'due_at']);
        });

        // What was seen last, so that a change is told once.
        Schema::create('zrzurbot_seen', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->string('state', 10)->default('');
            $table->unsignedBigInteger('count')->default(0);
            $table->boolean('disk')->default(false);
            $table->boolean('memory')->default(false);
        });

        Schema::table('zrzurbot_posts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('every')->default(5)->after('address');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_rules');
        Schema::dropIfExists('zrzurbot_log');
        Schema::dropIfExists('zrzurbot_seen');
        Schema::table('zrzurbot_posts', fn (Blueprint $table) => $table->dropColumn('every'));
    }
};
