<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('nullable_column_articles', function (Blueprint $table): void {
            $table->string('name', 120)->nullable();
            $table->string('tags', 60)->nullable();
            $table->string('labels', 60)->nullable();
            $table->json('payload')->nullable();
            $table->enum('tier', ['free', 'paid'])->nullable();
            $table->enum('plan', ['monthly', 'yearly'])->nullable()->default('monthly');
            $table->enum('size', ['small', 'large']);
        });
    }
};
