<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hofmatic_ai_registrations', function (Blueprint $table) {
            $table->char('scope', 64)->primary();
            $table->char('credential', 64)->unique();
            $table->string('name', 80);
            $table->string('status', 16);
            $table->string('registration_id', 26)->nullable();
            $table->text('identity');
            $table->text('private_key');
            $table->text('worker_token')->nullable();
            $table->unsignedBigInteger('worker_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hofmatic_ai_registrations');
    }
};
