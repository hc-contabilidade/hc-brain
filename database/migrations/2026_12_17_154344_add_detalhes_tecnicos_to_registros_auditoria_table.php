<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Os detalhes técnicos de cada linha da trilha: a rota e a função do sistema
 * que foram chamadas, o navegador e o dispositivo de onde veio o pedido, e o
 * alerta de acesso suspeito (IP fora da rede do escritório, dispositivo novo,
 * senha errada repetida) com quem o conferiu.
 *
 * O endereço MAC não está aqui de propósito: ele não sai da rede local e o
 * navegador não o informa a nenhum site. O "dispositivo" é um identificador
 * aleatório gravado num cookie do navegador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registros_auditoria', function (Blueprint $table) {
            $table->string('metodo', 10)->nullable();
            $table->string('rota')->nullable();
            $table->string('funcao')->nullable();
            $table->string('navegador', 500)->nullable();
            $table->string('dispositivo', 64)->nullable()->index();
            $table->string('alerta')->nullable();
            $table->timestamp('alerta_conferido_em')->nullable();
            $table->string('alerta_conferido_por')->nullable();

            $table->index('ip');
            $table->index(['alerta', 'alerta_conferido_em']);
        });
    }

    public function down(): void
    {
        Schema::table('registros_auditoria', function (Blueprint $table) {
            $table->dropIndex(['alerta', 'alerta_conferido_em']);
            $table->dropIndex(['ip']);
            $table->dropIndex(['dispositivo']);
            $table->dropColumn([
                'metodo', 'rota', 'funcao', 'navegador', 'dispositivo',
                'alerta', 'alerta_conferido_em', 'alerta_conferido_por',
            ]);
        });
    }
};
