<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Without a server it is a further bot of the panel. The first one stays where it is, in the settings.
        Schema::table('zrzurbot_bots', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->nullable()->change();
            $table->string('label', 60)->default('')->after('name');
            $table->boolean('enabled')->default(true)->after('label');
            // What the panel keeps in its settings for the first bot.
            $table->json('settings')->nullable()->after('commands');
        });
        // Which bot was asked. Empty: the first one.
        Schema::table('zrzurbot_log', fn (Blueprint $table) => $table->unsignedBigInteger('own_id')->nullable()->index());
    }

    public function down(): void
    {
        DB::table('zrzurbot_bots')->whereNull('server_id')->delete();
        Schema::table('zrzurbot_log', fn (Blueprint $table) => $table->dropColumn('own_id'));
        Schema::table('zrzurbot_bots', function (Blueprint $table): void {
            $table->dropColumn(['label', 'enabled', 'settings']);
            $table->unsignedInteger('server_id')->nullable(false)->change();
        });
    }
};
