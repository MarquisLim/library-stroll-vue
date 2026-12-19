<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artworks', fn (Blueprint $table) => $table->unsignedBigInteger('draft_version')->default(0));
    }

    public function down(): void
    {
        Schema::table('artworks', fn (Blueprint $table) => $table->dropColumn('draft_version'));
    }
};
