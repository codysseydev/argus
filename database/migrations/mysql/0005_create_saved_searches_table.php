<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('argus.stores.mysql.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('saved_searches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->json('filter');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('saved_searches');
    }
};
