<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a bot says in other words than those it came with. Bot 0 is the first one of the panel.
        Schema::create('zrzurbot_texts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('bot')->default(0);
            $table->string('language', 10);
            $table->string('name', 64);
            $table->text('text');
            $table->unique(['bot', 'language', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_texts');
    }
};
