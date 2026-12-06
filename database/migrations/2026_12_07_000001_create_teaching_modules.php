<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teaching_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('teaching_module_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teaching_module_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 25)->default('draft');
            $table->string('title', 200);
            $table->json('content');
            $table->json('original')->nullable();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->json('contributor_ids');
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_notes')->nullable();
            $table->text('review_evidence')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['teaching_module_id', 'version']);
            $table->index('status');
        });
        Schema::create('teaching_module_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teaching_module_id')->constrained()->restrictOnDelete();
            $table->foreignId('teaching_module_version_id')->constrained()->restrictOnDelete();
            $table->foreignId('class_id')->constrained('classes')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['teaching_module_id', 'class_id']);
        });
        Schema::create('teaching_module_imports', function (Blueprint $table) {
            $table->uuid('token')->primary();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->json('original');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teaching_module_imports');
        Schema::dropIfExists('teaching_module_assignments');
        Schema::dropIfExists('teaching_module_versions');
        Schema::dropIfExists('teaching_modules');
    }
};
