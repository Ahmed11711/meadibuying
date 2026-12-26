<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preferences', function (Blueprint $t) {
            $t->string('key', 40)->primary();
            $t->json('value');
        });
        Schema::create('saved_views', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->json('config');
            $t->timestamps();
            $t->unique(['user_id', 'name']);
        });
        Schema::create('ad_tags', function (Blueprint $t) {
            $t->id();
            $t->string('ad_id', 32);
            $t->string('kind', 10);
            $t->string('value', 60);
            $t->unique(['ad_id', 'kind']);
        });
        Schema::create('ad_notes', function (Blueprint $t) {
            $t->id();
            $t->string('entity_id', 32)->index();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->date('date');
            $t->string('body', 1000);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ad_notes', 'ad_tags', 'saved_views', 'preferences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
