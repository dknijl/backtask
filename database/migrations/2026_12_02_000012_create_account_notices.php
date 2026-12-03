<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laravel_mail_deliveries', function (Blueprint $table) {
            $table->timestampTz('expires_at')->nullable()->change();
        });
        Schema::create('laravel_account_notices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 20);
            $table->string('recipient');
            $table->text('site')->nullable();
            $table->timestampTz('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_account_notices');
        DB::table('laravel_mail_deliveries')->whereNull('expires_at')->update(['expires_at' => now()->addDay()]);
        Schema::table('laravel_mail_deliveries', function (Blueprint $table) {
            $table->timestampTz('expires_at')->nullable(false)->change();
        });
    }
};
