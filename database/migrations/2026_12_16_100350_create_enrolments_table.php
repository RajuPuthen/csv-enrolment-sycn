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
        Schema::create('enrolments', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('course_code');
            $table->string('role');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->string('status');
            $table->timestampTz('source_updated_at');
            $table->text('sync_rev')->default('80bf0e70');
            $table->boolean('source_present')->default(true);
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['email', 'course_code', 'role'], 'enrolments_person_course_role_unique');
            $table->index(['source_present', 'course_code']);
            $table->index('source_updated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enrolments');
    }
};
