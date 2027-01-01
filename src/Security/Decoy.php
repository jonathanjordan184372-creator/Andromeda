<?php
declare(strict_types=1);

namespace Security;

/**
 * Iscas: rotas e arquivos falsos que varreduras costumam procurar.
 *
 * Regras de projeto:
 *  - nenhuma isca expõe dado real; os segredos são fictícios e únicos por instalação (canário);
 *  - todo evento de isca tem isolar=false, para que varreduras da internet não derrubem
 *    o site;
 *  - a senha digitada numa isca nunca é gravada: guarda-se só o tamanho e se é o canário.
 *
 * Recebe o caminho JÁ NORMALIZADO (decodificado, sem ../ nem barras duplas).
 */
final class Decoy
{
    private const ATRASO_US = 800_000; // 0,8 s no máximo

    private const ARQUIVOS = ['/.env', '/.env.local', '/backup.sql', '/db.sql', '/.git/config', '/config.php.bak'];
    private const ADMIN    = ['/wp-admin', '/wp-login.php', '/phpmyadmin', '/admin', '/administrator'];

    /**
     * @param \Closure $registrar function (string $tipo, array $dados): void
     */
    public function __construct(
        private string $canario,
        private Slots $slots,
        private \Closure $registrar,
    ) {
    }

    /**
     * Responde a isca e devolve true. Devolve false se o caminho não é isca.
     * @param array<string, mixed> $post
     */
    public function interceptar(string $metodo, string $caminho, string $ip, string $ua, array $post = []): bool
    {
        $caminho = strtolower(rtrim($caminho, '/')) ?: '/';
        $metodo  = strtoupper($metodo);

        if (in_array($caminho, self::ARQUIVOS, true)) {
            $tipo = 'arquivo-isca';
        } elseif ($this->casa($caminho, self::ADMIN)) {
            $tipo = 'admin-isca';
        } else {
            return false;
        }

        $this->registrarSeguro($tipo, [
            'ip'         => $ip,
            'metodo'     => $metodo,
            'caminho'    => $caminho,
            'ua'         => substr($ua, 0, 200),
            'severidade' => 'baixa',
            'isolar'     => false,
        ]);

        $this->atrasar();

        if ($tipo === 'arquivo-isca') {
            $this->enviar($this->arquivo($caminho));
        } elseif ($metodo === 'POST') {
            $this->tentativaDeLogin($ip, $caminho, $post);
            $this->enviar($this->paginaLogin(true));
        } else {
            $this->enviar($this->paginaLogin(false));
        }

        return true;
    }

    /** @param array<string, mixed> $post */
    private function tentativaDeLogin(string $ip, string $caminho, array $post): void
    {
        $usuario     = self::campo($post, ['log', 'username', 'user']);
        $senha       = self::campo($post, ['pwd', 'password', 'pass']);
        $usouCanario = $senha !== '' && hash_equals($this->canario, $senha);

        $this->registrarSeguro('login-isca', [
            'ip'            => $ip,
            'caminho'       => $caminho,
            'usuario'       => substr($usuario, 0, 80),
            'senha_tamanho' => strlen($senha),
            'usou_canario'  => $usouCanario,
            'severidade'    => $usouCanario ? 'alta' : 'baixa',
            'isolar'        => false,
        ]);
    }

    /** Falha no registro (disco cheio, banco fora) não pode derrubar a resposta da isca. */
    private function registrarSeguro(string $tipo, array $dados): void
    {
        try {
            ($this->registrar)($tipo, $dados);
        } catch (\Throwable) {
        }
    }

    private function atrasar(): void
    {
        if (!$this->slots->adquirir()) {
            return; // já há muitos atrasos em andamento: responde logo
        }
        try {
            usleep(self::ATRASO_US);
        } finally {
            $this->slots->liberar();
        }
    }

    private function enviar(string $corpo): void
    {
        http_response_code(200);
        header('Content-Type: ' . (str_starts_with($corpo, '<') ? 'text/html; charset=utf-8' : 'text/plain; charset=utf-8'));
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store');
        echo $corpo;
    }

    private function arquivo(string $caminho): string
    {
        $c = str_replace(['\\', "'"], ['\\\\', "\\'"], $this->canario);

        return match ($caminho) {
            '/.env', '/.env.local' => "APP_ENV=production\nAPP_DEBUG=false\nDB_HOST=10.0.4.12\nDB_USER=app_user\nDB_PASSWORD={$c}\n",
            '/backup.sql', '/db.sql' => "-- dump fictício\nCREATE TABLE `usuarios_tmp` (`id` INT, `email` VARCHAR(120));\n",
            '/.git/config' => "[core]\n\trepositoryformatversion = 0\n[remote \"origin\"]\n\turl = git@git.exemplo.invalid:equipe/app.git\n",
            default => "<?php\nreturn ['db' => ['senha' => '{$c}']];\n",
        };
    }

    private function paginaLogin(bool $erro): string
    {
        $aviso = $erro ? '<p style="color:#b00">Usuário ou senha inválidos.</p>' : '';

        return '<!doctype html><meta charset="utf-8"><title>Entrar</title>'
            . '<body style="font-family:sans-serif;max-width:320px;margin:4em auto">'
            . '<h1>Entrar</h1>' . $aviso
            . '<form method="post">'
            . '<p><input name="log" placeholder="Usuário"></p>'
            . '<p><input name="pwd" type="password" placeholder="Senha"></p>'
            . '<p><button>Entrar</button></p>'
            . '</form></body>';
    }

    /** @param list<string> $rotas */
    private function casa(string $caminho, array $rotas): bool
    {
        foreach ($rotas as $rota) {
            if ($caminho === $rota || str_starts_with($caminho, $rota . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $dados
     * @param list<string> $chaves
     */
    private static function campo(array $dados, array $chaves): string
    {
        foreach ($chaves as $chave) {
            if (isset($dados[$chave]) && is_string($dados[$chave])) {
                return $dados[$chave];
            }
        }
        return '';
    }
}
