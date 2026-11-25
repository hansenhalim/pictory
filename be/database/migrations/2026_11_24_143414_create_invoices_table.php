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
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number')->unique();
            $table->date('quoted_on');
            $table->string('invoice_number')->nullable()->unique();
            $table->date('invoiced_on')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('client_name');
            $table->string('client_subtitle')->nullable();
            $table->string('client_whatsapp')->nullable();
            $table->string('client_code')->nullable()->index();
            $table->string('event_name');
            $table->date('event_date');
            $table->time('event_starts_at')->nullable();
            $table->time('event_ends_at')->nullable();
            $table->string('venue')->nullable();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('moment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
