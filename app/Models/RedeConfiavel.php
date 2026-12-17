<?php

namespace App\Models;

use App\Models\Concerns\Auditavel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Uma rede de onde o acesso é esperado: um IP ou uma faixa CIDR. Mexer na
 * lista também entra na trilha, porque tirar uma rede daqui desliga alertas.
 */
#[Fillable(['nome', 'faixa', 'criada_por'])]
class RedeConfiavel extends Model
{
    use Auditavel;

    protected $table = 'redes_confiaveis';

    /** Há alguma rede cadastrada? Sem nenhuma, o IP não gera alerta. */
    public static function existeAlguma(): bool
    {
        return self::query()->exists();
    }

    /** O IP pertence a alguma das redes cadastradas? */
    public static function contem(?string $ip): bool
    {
        if ($ip === null || $ip === '') {
            return false;
        }

        return IpUtils::checkIp($ip, self::query()->pluck('faixa')->all());
    }
}
