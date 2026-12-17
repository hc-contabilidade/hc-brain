<?php

use App\Http\Middleware\AcessarTela;
use App\Http\Middleware\EncerrarAcessoInativo;
use App\Http\Middleware\RegistrarRequisicao;
use App\Http\Middleware\RegistrarUltimoAcesso;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Confia nos proxies do Render para carregar CSS e assets em HTTPS
        $middleware->trustProxies(at: '*');
        // Quem ficou Inativo sai na hora; quem navega logado atualiza o
        // "último acesso" da tela de Usuários.
        // A auditoria marca o navegador (dispositivo) e registra telas abertas e acessos negados.
        $middleware->web(append: [
            EncerrarAcessoInativo::class,
            RegistrarUltimoAcesso::class,
            RegistrarRequisicao::class,
        ]);
        // `tela:financeiro` barra a rota para quem o mapa de Telas não deixa abrir.
        $middleware->alias([
            'tela' => AcessarTela::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
