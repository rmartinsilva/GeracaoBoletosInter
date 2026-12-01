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
        Schema::table('configuracao_cobranca', function (Blueprint $table) {
            $table->date('ultima_geracao_automatica')->nullable()->after('email_copia');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('configuracao_cobranca', function (Blueprint $table) {
            $table->dropColumn('ultima_geracao_automatica');
        });
    }
};
