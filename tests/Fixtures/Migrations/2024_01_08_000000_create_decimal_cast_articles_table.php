<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('decimal_cast_articles', function (Blueprint $table): void {
            $table->decimal('rate', 10, 4);
            $table->decimal('discount', 8, 2)->nullable();
            $table->decimal('weight', 8, 3);
        });
    }
};
