<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which requests of Zrzur were here. Not in the cache: the panel empties that with every extension it installs.
        Schema::create('zrzurbot_requests', function (Blueprint $table): void {
            $table->string('id', 26)->primary();
            // Seconds since 1970, so that no time zone plays a part.
            $table->unsignedBigInteger('until')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zrzurbot_requests');
    }
};
