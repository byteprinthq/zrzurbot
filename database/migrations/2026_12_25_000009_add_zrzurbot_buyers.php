<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who got the role for buyers from the bot, so that it takes back only what it gave.
        Schema::create('zrzurbot_buyers', function (Blueprint $table): void {
            $table->id();
            $table->string('zrzur_id', 26)->unique();
            $table->unsignedInteger('user_id')->index();
            $table->string('role', 26)->nullable();
            $table->unsignedBigInteger('checked_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_buyers');
    }
};
