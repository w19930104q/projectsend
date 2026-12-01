<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_selections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->string('filter_hash', 64);
            $table->json('file_ids');
            $table->json('folder_ids');
            $table->json('deletable_file_ids');
            $table->timestamp('snapshot_at');
            $table->timestamp('used_at')->nullable();
            $table->string('used_for', 255)->nullable();
            $table->timestamps();

            $table->index('user_id');
            $table->index('filter_hash');
            $table->index('used_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_selections');
    }
};
