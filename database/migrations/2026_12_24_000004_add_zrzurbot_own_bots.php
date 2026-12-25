<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A bot of its own for one server. The token is encrypted; its hash finds the same one a second time.
        Schema::create('zrzurbot_bots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('api', 200);
            $table->string('app', 200)->default('');
            $table->text('token');
            $table->string('token_hash', 64)->unique();
            $table->string('bot_id', 40)->unique();
            $table->string('name', 80)->default('');
            $table->string('avatar', 400)->default('');
            $table->string('chat_id', 40)->nullable();
            $table->string('chat_name', 100)->default('');
            $table->string('language', 10)->default('');
            $table->json('channels')->nullable();
            $table->json('roles')->nullable();
            $table->json('commands')->nullable();
            $table->string('mark', 64)->default('');
            $table->string('problem', 20)->nullable();
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
        // Through which bot a message goes: empty is the bot of the panel.
        Schema::table('zrzurbot_rules', fn (Blueprint $table) => $table->unsignedBigInteger('own_id')->nullable()->index());
        Schema::table('zrzurbot_posts', fn (Blueprint $table) => $table->unsignedBigInteger('own_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_bots');
        Schema::table('zrzurbot_rules', fn (Blueprint $table) => $table->dropColumn('own_id'));
        Schema::table('zrzurbot_posts', fn (Blueprint $table) => $table->dropColumn('own_id'));
    }
};
