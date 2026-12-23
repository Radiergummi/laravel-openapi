<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('raw_value_articles', function (Blueprint $table): void {
            // A default the integer cast rejects, above a fitting `$attributes` entry.
            $table->string('quota')->default('many');
            $table->enum('level', ['low', 'high'])->default('extreme');
            $table->enum('mode', ['auto', 'manual'])->default('auto');
            $table->enum('plan', ['free', 'paid'])->default('trial');
            $table->enum('tier', ['free', 'paid'])->default('paid');
            $table->dateTime('retired_at')->nullable();
        });
    }
};
