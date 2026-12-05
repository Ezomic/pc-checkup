<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->text('script_version')->nullable();
            $table->text('free_disk')->nullable();
            $table->string('verdict')->nullable();
            $table->json('attention')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['script_version', 'free_disk', 'verdict', 'attention']);
        });
    }
};
