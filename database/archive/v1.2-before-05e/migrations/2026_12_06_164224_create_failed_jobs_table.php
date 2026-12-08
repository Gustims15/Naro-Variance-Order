<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dbo.failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid');
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();

            $table->primary('id', 'PK_failed_jobs');
            $table->unique('uuid', 'UX_failed_jobs_uuid');
            $table->index(['connection', 'queue', 'failed_at'], 'IX_failed_jobs_connection_queue_failed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.failed_jobs');
    }
};
