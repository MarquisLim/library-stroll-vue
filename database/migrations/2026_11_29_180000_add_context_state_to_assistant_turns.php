<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turns', function (Blueprint $table): void {
            $table->longText('context_state')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_turns', function (Blueprint $table): void {
            $table->dropColumn('context_state');
        });
    }
};
