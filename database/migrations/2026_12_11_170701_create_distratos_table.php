<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saída de um cliente da carteira: quando saiu, por quê e o que a HC aprendeu.
 * O status da empresa continua vindo do automacao-2-hc; o motivo e o
 * aprendizado só existem aqui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('distratos', function (Blueprint $table) {
            $table->id();
            $table->string('empresa_id')->unique();
            $table->date('data');
            $table->string('motivo');
            $table->text('detalhe')->nullable();
            $table->text('aprendizado')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('empresa_id')->references('id')->on('empresas')->cascadeOnDelete();
            $table->index('data');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distratos');
    }
};
