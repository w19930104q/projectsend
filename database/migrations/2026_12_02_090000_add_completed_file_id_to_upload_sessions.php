<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Makes chunked-upload completion idempotent: once a session's parts have
 * been assembled into a File row, the session records which file it
 * produced. A retry of the same completion (lost response, proxy timeout)
 * returns the existing file instead of creating a duplicate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->foreignId('completed_file_id')->nullable()->after('previous_file_id')
                ->constrained('files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('upload_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('completed_file_id');
        });
    }
};
