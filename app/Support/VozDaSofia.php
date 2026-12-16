<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * VOZ DA SOFIA
 * Transforma a resposta em MP3 pelo ElevenLabs. A chave fica só no servidor;
 * o navegador recebe o áudio pronto. Cada leitura gasta créditos do plano,
 * então o mesmo texto sai do cache em vez de ser gerado de novo.
 */
final class VozDaSofia
{
    /** Um dia basta para "ouvir de novo" a mesma resposta sem gastar crédito. */
    private const HORAS_NO_CACHE = 24;

    public static function configurada(): bool
    {
        return filled(config('hc.sofia.voz.chave')) && filled(config('hc.sofia.voz.voz_id'));
    }

    /** Até onde a resposta é lida: o resto da resposta fica só na tela. */
    public static function recortar(string $texto): string
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', $texto));
        $limite = max(1, (int) config('hc.sofia.voz.limite_caracteres'));

        return Str::limit($texto, $limite, '');
    }

    /**
     * Bytes do MP3 com a fala do texto.
     *
     * @throws RuntimeException quando o ElevenLabs recusa (chave, créditos esgotados ou fora do ar)
     */
    public static function sintetizar(string $texto): string
    {
        $texto = self::recortar($texto);
        $vozId = (string) config('hc.sofia.voz.voz_id');
        $modelo = (string) config('hc.sofia.voz.modelo');
        $chave = 'sofia.voz.'.hash('sha256', $vozId.'|'.$modelo.'|'.$texto);

        $guardado = Cache::get($chave);
        if (is_string($guardado)) {
            $bytes = base64_decode($guardado, true);
            if ($bytes !== false) {
                return $bytes;
            }
        }

        $resposta = Http::withHeaders(['xi-api-key' => (string) config('hc.sofia.voz.chave')])
            ->accept('audio/mpeg')
            ->timeout(30)
            ->post(rtrim((string) config('hc.sofia.voz.url'), '/').'/'.rawurlencode($vozId).'?output_format=mp3_44100_64', [
                'text' => $texto,
                'model_id' => $modelo,
                // Só os modelos Flash e Turbo aceitam fixar o idioma; os outros recusam o campo.
                ...(preg_match('/^eleven_(flash|turbo)_v2_5$/', $modelo) === 1 ? ['language_code' => 'pt'] : []),
            ]);

        if ($resposta->failed() || $resposta->body() === '') {
            throw new RuntimeException('O ElevenLabs recusou a fala (HTTP '.$resposta->status().'): '.Str::limit($resposta->body(), 300));
        }

        $bytes = $resposta->body();
        Cache::put($chave, base64_encode($bytes), now()->addHours(self::HORAS_NO_CACHE));

        return $bytes;
    }
}
