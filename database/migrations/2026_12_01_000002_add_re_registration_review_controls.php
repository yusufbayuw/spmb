<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->unsignedInteger('re_registration_revision')->default(0);
            $table->boolean('post_announcement_enabled_override')->nullable();
        });

        Schema::table('re_registration_items', function (Blueprint $table): void {
            $table->string('downloaded_source_sha256', 64)->nullable();
            $table->timestamp('source_downloaded_at')->nullable();
            $table->string('uploaded_source_sha256', 64)->nullable();
            $table->string('uploaded_file_sha256', 64)->nullable();
            $table->json('upload_source_history')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('re_registration_items', function (Blueprint $table): void {
            $table->dropColumn(['downloaded_source_sha256', 'source_downloaded_at', 'uploaded_source_sha256', 'uploaded_file_sha256', 'upload_source_history']);
        });
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn(['re_registration_revision', 'post_announcement_enabled_override']);
        });
    }
};
