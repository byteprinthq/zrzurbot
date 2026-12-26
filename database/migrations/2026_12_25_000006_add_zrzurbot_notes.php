<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the administrator wrote into a channel through a bot, with its own buttons.
        Schema::create('zrzurbot_notes', function (Blueprint $table): void {
            $table->id();
            // Empty: the first bot of the panel.
            $table->unsignedBigInteger('own_id')->nullable()->index();
            $table->string('channel_id', 26);
            $table->string('message_id', 26)->nullable();
            $table->string('title')->default('');
            $table->text('text')->nullable();
            $table->string('colour', 7)->default('');
            $table->text('image')->nullable();
            $table->json('buttons');
            $table->json('roles');
            // It may also be the answer of a command the administrator made. Then it stands in no channel.
            $table->string('command', 32)->nullable();
            $table->string('about', 100)->default('');
            $table->boolean('public')->default(false);
            $table->json('channels')->nullable();
            $table->string('problem', 20)->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_notes');
    }
};
