<?php

namespace App\Http\Middleware;

use App\Support\Auditoria;
use App\Support\Telas;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A parte da auditoria que não depende de um registro do banco:
 *
 * - dá a cada navegador um identificador aleatório (o "dispositivo"), num
 *   cookie de longa duração — é o mais perto de "qual computador" que um
 *   site consegue chegar, já que o navegador não revela o endereço MAC;
 * - registra cada tela aberta e cada tentativa barrada por falta de
 *   permissão (403), com rota, função e IP.
 *
 * As chamadas GET da API não entram: elas são o carregamento das próprias
 * telas e só encheriam a trilha. O que elas gravam entra pelos modelos.
 */
class RegistrarRequisicao
{
    /** Cinco anos: o identificador só muda quando a pessoa limpa o navegador. */
    private const MINUTOS_DO_COOKIE = 5 * 365 * 24 * 60;

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $dispositivo = Auditoria::dispositivo($request);
        if ($dispositivo === null || ! Str::isUuid($dispositivo)) {
            $dispositivo = (string) Str::uuid();
            Cookie::queue(Auditoria::COOKIE_DISPOSITIVO, $dispositivo, self::MINUTOS_DO_COOKIE, null, null, null, true, false, 'lax');
        }
        $request->attributes->set(Auditoria::ATRIBUTO_DISPOSITIVO, $dispositivo);

        $resposta = $next($request);

        if ($request->user() !== null) {
            $this->registrar($request, $resposta);
        }

        return $resposta;
    }

    private function registrar(Request $request, Response $resposta): void
    {
        $nomeDaRota = $request->route()?->getName();
        $tela = is_string($nomeDaRota) ? Telas::porId($nomeDaRota) : null;

        if ($resposta->getStatusCode() === Response::HTTP_FORBIDDEN) {
            Auditoria::registrarTela('negado', $tela['titulo'] ?? '/'.ltrim($request->path(), '/'));

            return;
        }

        if ($tela !== null && $request->isMethod('GET') && $resposta->isSuccessful() && ! $request->expectsJson()) {
            Auditoria::registrarTela('acessou', $tela['titulo']);
        }
    }
}
