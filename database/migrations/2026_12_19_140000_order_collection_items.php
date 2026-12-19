<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->json('tags')->nullable();
        });
        Schema::table('artwork_collection', function (Blueprint $table) {
            $table->unsignedBigInteger('position')->nullable();
            $table->index(['collection_id', 'position']);
        });
        // The legacy composite primary key has no insertion timestamp.
        DB::table('artwork_collection')->update(['position' => DB::raw('artwork_id')]);
        Schema::create('collection_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_key');
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('collection_id');
            $table->timestamp('created_at');
            $table->unique(['user_id', 'request_key']);
        });
    }

    public function down(): void
    {
        // InnoDB may have replaced the implicit foreign-key index with our composite one.
        if (DB::getDriverName() === 'mysql' && ! Schema::hasIndex('artwork_collection', ['collection_id'])) {
            Schema::table('artwork_collection', fn (Blueprint $table) => $table->index('collection_id'));
        }
        Schema::dropIfExists('collection_confirmations');
        Schema::table('artwork_collection', function (Blueprint $table) {
            $table->dropIndex(['collection_id', 'position']);
            $table->dropColumn('position');
        });
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn(['description', 'tags']));
    }
};
