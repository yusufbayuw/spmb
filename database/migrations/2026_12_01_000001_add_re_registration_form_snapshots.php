<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->foreignId('re_registration_configuration_id')->nullable()->constrained('unit_configurations')->restrictOnDelete();
            $table->json('re_registration_snapshot')->nullable();
            $table->timestamp('re_registration_submitted_at')->nullable();
        });

        Schema::table('re_registration_items', function (Blueprint $table): void {
            $table->json('definition')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('drafted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('generated_path')->nullable();
            $table->string('generated_sha256', 64)->nullable();
            $table->timestamp('generated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('re_registration_items', function (Blueprint $table): void {
            $table->dropColumn(['definition', 'sort_order', 'drafted_at', 'submitted_at', 'generated_path', 'generated_sha256', 'generated_at']);
        });

        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('re_registration_configuration_id');
            $table->dropColumn(['re_registration_snapshot', 're_registration_submitted_at']);
        });
    }
};
