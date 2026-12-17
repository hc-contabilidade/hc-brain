<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redes de onde o acesso é esperado (o IP público do escritório, por
 * exemplo). Entrar no HC Brain a partir de um IP fora delas gera um alerta na
 * Auditoria. Sem nenhuma rede cadastrada, ninguém é alertado por IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('redes_confiaveis', function (Blueprint $table) {
            $table->id();
            $table->string('nome');
            /** Um IP (189.10.20.30) ou uma faixa CIDR (189.10.20.0/24). */
            $table->string('faixa', 64)->unique();
            $table->string('criada_por')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('redes_confiaveis');
    }
};
