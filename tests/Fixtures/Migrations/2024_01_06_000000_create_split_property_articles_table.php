<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('split_property_articles', function (Blueprint $table): void {
            $table->string('author', 255)->comment('Who wrote it.');
            $table->json('labels')->nullable()->default('[]');
            $table->json('settings')->nullable();
        });
    }
};
