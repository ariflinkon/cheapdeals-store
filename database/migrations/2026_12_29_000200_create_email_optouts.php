<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Addresses that unsubscribed from marketing e-mail, with or without an account. No automation may write to them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_optouts', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_optouts');
    }
};
