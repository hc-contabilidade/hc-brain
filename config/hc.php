<?php

/*
|--------------------------------------------------------------------------
| HC Brain
|--------------------------------------------------------------------------
| As decisões do produto que mudam entre ambientes. O que é regra de negócio
| fica no código; o que depende de onde o sistema está rodando mora aqui.
*/

return [

    /*
    | Senha de quem o `UsuarioSeeder` e o `hc:importar-colaboradores` criam.
    | Fora de produção o padrão é `123456`, para a base de demonstração abrir.
    | Em produção não há padrão: sem a variável, cada acesso novo ganha uma
    | senha aleatória (veja `User::senhaInicial`), porque uma senha conhecida
    | por todo mundo que lê o repositório abre a conta de qualquer um.
    */
    'senha_semeada' => env('HC_SENHA_SEMEADA') ?: (env('APP_ENV') === 'production' ? null : '123456'),

    /*
    | A planilha da carteira guarda o CNPJ que o usuário de leitura da
    | automação não consegue ver. A sincronização completa o que ficou vazio.
    | Os testes da automação desligam isto para não depender da planilha real.
    */
    'completar_cnpj_planilha' => true,

    /*
    | A lista do financeiro lê código e CNPJ direto da automação quando a
    | cópia local ainda está vazia. Os testes desligam isto: lá não há o
    | banco do automacao-2-hc.
    */
    'completar_pela_automacao' => true,

    /*
    | O acesso que abre um ambiente recém-publicado. Lá o seeder dá senhas
    | aleatórias de propósito, e num servidor sem terminal — o Render é um —
    | o ambiente é o único caminho para a primeira entrada. Enquanto estas
    | variáveis existirem, elas mandam na senha desse acesso: trocá-las é
    | como se recupera a entrada quando ninguém mais consegue entrar.
    */
    'acesso_inicial' => [
        'email' => env('HC_ACESSO_EMAIL'),
        'senha' => env('HC_ACESSO_SENHA'),
        'nome' => env('HC_ACESSO_NOME', 'Administrador'),
    ],

    /*
    | Portal HC Academy (DigitalOcean). Os Treinamentos do Brain apontam
    | para cá via `hc:sincronizar-academy` — o conteúdo (vídeo/PDF) continua
    | no Academy; o Brain só guarda o link de acesso.
    */
    'academy' => [
        'url' => rtrim((string) env('HC_ACADEMY_URL', 'https://stingray-app-fb2jl.ondigitalocean.app'), '/'),
    ],

    /*
    | Omie (ERP). Credenciais ficam na tabela omie_apps (a HC tem vários apps).
    | Cada empresa aponta para um app + código de cliente.
    | AUTOMACAO_APP_KEY descriptografa app_secret vindo de omie_bases.
    */
    'omie' => [
        'base_url' => rtrim((string) env('OMIE_BASE_URL', 'https://app.omie.com.br/api/v1'), '/'),
        'automacao_app_key' => env('AUTOMACAO_APP_KEY'),
    ],

    /*
    | Token do endpoint /interno/agendar/{token}. No plano free do Render o
    | Web dorme e o schedule:work morre — um cron externo (cron-job.org)
    | acorda o site e dispara php artisan schedule:run por este URL.
    */
    'schedule_token' => env('HC_SCHEDULE_TOKEN'),

    /*
    | Canais oficiais da HC nas redes. A tela Marketing só consulta e
    | aponta para estes links; a produção do conteúdo fica fora do Brain.
    */
    'marketing' => [
        'youtube_url' => env(
            'HC_MARKETING_YOUTUBE_URL',
            'https://youtube.com/@healthcarecontabilidade/videos',
        ),
        'instagram_url' => env(
            'HC_MARKETING_INSTAGRAM_URL',
            'https://instagram.com/healthcarecontabilidade/',
        ),

        /* YouTube Data API v3 — métricas públicas do canal. */
        'youtube_api_key' => env('HC_YOUTUBE_API_KEY'),
        'youtube_channel_id' => env('HC_YOUTUBE_CHANNEL_ID'),

        /* Instagram Graph API — ainda depende de token Meta. */
        'instagram_access_token' => env('HC_INSTAGRAM_ACCESS_TOKEN'),
        'instagram_user_id' => env('HC_INSTAGRAM_USER_ID'),
    ],

    /*
    | PDFs de conversa (Hyperflow) no Google Drive — histórico de conhecimento
    | por empresa. A pasta é organizada por atendente; o nome do arquivo traz
    | empresa_{automacao_id}. Sem API key, a sync lê a pasta pública compartilhada.
    */
    'historicos_drive' => [
        'pasta_id' => env(
            'HC_DRIVE_HISTORICOS_FOLDER_ID',
            '15oXcPuHQhOUDah-6xlpOM2uzG2comqMz',
        ),
        /* Opcional: Drive API v3. Sem chave, usa listagem pública da pasta. */
        'api_key' => env('HC_DRIVE_API_KEY'),
    ],

    'documentos' => [

        /*
        | Onde o arquivo enviado é guardado. Em produção com mais de uma
        | instância isto precisa ser um disco compartilhado (s3), senão cada
        | servidor enxerga só o que ele mesmo recebeu.
        */
        'disco' => env('HC_DISCO_DOCUMENTOS', 'local'),

        /* Teto por arquivo, em kilobytes. */
        'tamanho_maximo' => (int) env('HC_TAMANHO_MAXIMO_DOCUMENTO', 20480),

        /*
        | Extensões aceitas no envio. A lista é curta de propósito: documento
        | é o que a HC arquiva, não qualquer binário que alguém suba.
        */
        'extensoes' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'png', 'jpg', 'jpeg'],

    ],

    /*
    | A Sofia conversa por Chat Completions no formato OpenAI-compatível
    | (ChatGPT, Gemini, Claude via OpenRouter, DeepSeek, Grok, Mistral,
    | Llama/Groq…) e transcreve áudio com a chave OpenAI. Sem nenhuma
    | chave de chat, a tela e a API avisam. O navegador que reconhece voz
    | transcreve sozinho; arquivo anexado passa pela transcrição daqui.
    */
    'sofia' => [
        'chave' => env('OPENAI_API_KEY'),

        /* Teto por áudio, em kilobytes. */
        'audio_kb' => 10240,

        'extensoes' => ['webm', 'mp3', 'mpeg', 'mpga', 'm4a', 'mp4', 'wav', 'ogg', 'oga'],

        'transcricao' => [
            'url' => env('OPENAI_TRANSCRIPTION_URL', 'https://api.openai.com/v1/audio/transcriptions'),
            'modelo' => env('OPENAI_TRANSCRIPTION_MODEL', 'whisper-1'),
        ],

        /*
        | Voz da Sofia pelo ElevenLabs. Sem chave e sem voz, o navegador fala
        | com a voz dele, como antes. O Flash gasta metade dos créditos por
        | caractere; o teto corta respostas longas para o plano não acabar
        | numa leitura só.
        */
        'voz' => [
            'chave' => env('ELEVENLABS_API_KEY'),
            'voz_id' => env('ELEVENLABS_VOICE_ID'),
            'modelo' => env('ELEVENLABS_MODEL', 'eleven_flash_v2_5'),
            'url' => env('ELEVENLABS_URL', 'https://api.elevenlabs.io/v1/text-to-speech'),
            'limite_caracteres' => (int) env('ELEVENLABS_LIMITE_CARACTERES', 1500),
        ],

        'chat' => [
            /* Id do catálogo abaixo. Continua aceitando OPENAI_CHAT_MODEL. */
            'modelo' => env('SOFIA_CHAT_MODEL', env('OPENAI_CHAT_MODEL', 'gpt-4o-mini')),
        ],

        /* Geração de imagem (OpenAI Images). Usa a mesma OPENAI_API_KEY. */
        'imagem' => [
            'url' => env('OPENAI_IMAGE_URL', 'https://api.openai.com/v1/images/generations'),
            'modelo' => env('OPENAI_IMAGE_MODEL', 'dall-e-2'),
            'tamanho' => env('OPENAI_IMAGE_SIZE', '1024x1024'),
        ],

        'provedores' => [
            'openai' => [
                'nome' => 'OpenAI',
                'chave' => env('OPENAI_API_KEY'),
                'url' => env('OPENAI_CHAT_URL', 'https://api.openai.com/v1/chat/completions'),
            ],
            'gemini' => [
                'nome' => 'Google',
                'chave' => env('GEMINI_API_KEY'),
                'url' => env(
                    'GEMINI_CHAT_URL',
                    'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
                ),
            ],
            'openrouter' => [
                'nome' => 'OpenRouter',
                'chave' => env('OPENROUTER_API_KEY'),
                'url' => env('OPENROUTER_CHAT_URL', 'https://openrouter.ai/api/v1/chat/completions'),
            ],
            'deepseek' => [
                'nome' => 'DeepSeek',
                'chave' => env('DEEPSEEK_API_KEY'),
                'url' => env('DEEPSEEK_CHAT_URL', 'https://api.deepseek.com/chat/completions'),
            ],
            'xai' => [
                'nome' => 'xAI',
                'chave' => env('XAI_API_KEY'),
                'url' => env('XAI_CHAT_URL', 'https://api.x.ai/v1/chat/completions'),
            ],
            'mistral' => [
                'nome' => 'Mistral',
                'chave' => env('MISTRAL_API_KEY'),
                'url' => env('MISTRAL_CHAT_URL', 'https://api.mistral.ai/v1/chat/completions'),
            ],
            'groq' => [
                'nome' => 'Groq',
                'chave' => env('GROQ_API_KEY'),
                'url' => env('GROQ_CHAT_URL', 'https://api.groq.com/openai/v1/chat/completions'),
            ],
        ],

        /*
        | Opções do seletor na tela. `api` é o nome que o provedor espera;
        | só entram na lista se a chave do provedor estiver no ambiente.
        */
        'modelos' => [
            'gpt-4o-mini' => [
                'rotulo' => 'ChatGPT',
                'subtitulo' => 'Rápido',
                'provedor' => 'openai',
                'api' => 'gpt-4o-mini',
            ],
            'gpt-4o' => [
                'rotulo' => 'ChatGPT',
                'subtitulo' => 'Avançado',
                'provedor' => 'openai',
                'api' => 'gpt-4o',
            ],
            'gemini-2.0-flash' => [
                'rotulo' => 'Gemini',
                'subtitulo' => 'Rápido',
                'provedor' => 'gemini',
                'api' => 'gemini-2.0-flash',
            ],
            'gemini-2.5-pro' => [
                'rotulo' => 'Gemini',
                'subtitulo' => 'Avançado',
                'provedor' => 'gemini',
                'api' => 'gemini-2.5-pro',
            ],
            'claude-sonnet' => [
                'rotulo' => 'Claude',
                'subtitulo' => 'Sonnet',
                'provedor' => 'openrouter',
                'api' => 'anthropic/claude-sonnet-4',
            ],
            'claude-haiku' => [
                'rotulo' => 'Claude',
                'subtitulo' => 'Haiku',
                'provedor' => 'openrouter',
                'api' => 'anthropic/claude-3.5-haiku',
            ],
            'deepseek-chat' => [
                'rotulo' => 'DeepSeek',
                'subtitulo' => 'Chat',
                'provedor' => 'deepseek',
                'api' => 'deepseek-chat',
            ],
            'deepseek-reasoner' => [
                'rotulo' => 'DeepSeek',
                'subtitulo' => 'Reasoner',
                'provedor' => 'deepseek',
                'api' => 'deepseek-reasoner',
            ],
            'grok-3-mini' => [
                'rotulo' => 'Grok',
                'subtitulo' => 'Rápido',
                'provedor' => 'xai',
                'api' => 'grok-3-mini',
            ],
            'grok-3' => [
                'rotulo' => 'Grok',
                'subtitulo' => 'Avançado',
                'provedor' => 'xai',
                'api' => 'grok-3',
            ],
            'mistral-small' => [
                'rotulo' => 'Mistral',
                'subtitulo' => 'Small',
                'provedor' => 'mistral',
                'api' => 'mistral-small-latest',
            ],
            'mistral-large' => [
                'rotulo' => 'Mistral',
                'subtitulo' => 'Large',
                'provedor' => 'mistral',
                'api' => 'mistral-large-latest',
            ],
            'llama-70b' => [
                'rotulo' => 'Llama',
                'subtitulo' => '70B',
                'provedor' => 'groq',
                'api' => 'llama-3.3-70b-versatile',
            ],
            'llama-8b' => [
                'rotulo' => 'Llama',
                'subtitulo' => '8B',
                'provedor' => 'groq',
                'api' => 'llama-3.1-8b-instant',
            ],
        ],
    ],

];
