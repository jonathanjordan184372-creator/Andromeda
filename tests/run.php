<?php
declare(strict_types=1);

/**
 * Suíte de testes do Andromeda, sem dependências: só PHP.
 * Rodar: php tests/run.php
 * Sai com código 1 se qualquer teste falhar (é o que o CI usa).
 */

require __DIR__ . '/../src/Security/Slots.php';
require __DIR__ . '/../src/Security/GeoResolver.php';
require __DIR__ . '/../src/Security/MapRenderer.php';
require __DIR__ . '/../src/Security/Decoy.php';

use Security\Decoy;
use Security\GeoResolver;
use Security\MapRenderer;
use Security\Slots;

$falhas = 0;
$total  = 0;

function teste(string $nome, callable $fn): void
{
    global $falhas, $total;
    $total++;
    try {
        $fn();
        echo "ok    $nome\n";
    } catch (Throwable $e) {
        $falhas++;
        echo "FALHA $nome: {$e->getMessage()}\n";
    }
}

function igual(mixed $esperado, mixed $obtido, string $msg = ''): void
{
    if ($esperado !== $obtido) {
        throw new RuntimeException(
            ($msg !== '' ? "$msg — " : '')
            . 'esperado ' . var_export($esperado, true)
            . ', obtido ' . var_export($obtido, true)
        );
    }
}

// ---------- GeoResolver ----------

teste('GeoResolver marca IP de datacenter dentro da faixa', function () {
    $g = new GeoResolver(null, [], ['10.0.0.0/8']);
    igual('datacenter', $g->lookup('10.1.2.3')['origem']);
    igual('outro', $g->lookup('192.168.0.1')['origem']);
});

teste('GeoResolver ignora faixa CIDR inválida em vez de casar com tudo', function () {
    // Regressão: "10.0.0.0/abc" virava /0 e marcava todo IPv4 como datacenter.
    $g = new GeoResolver(null, [], ['10.0.0.0/abc', '10.0.0.0/33', 'lixo']);
    igual('outro', $g->lookup('10.1.2.3')['origem']);
    igual('outro', $g->lookup('8.8.8.8')['origem']);
});

teste('GeoResolver reconhece saída do Tor mesmo com IPv6 não normalizado', function () {
    $g = new GeoResolver(null, ['2001:0db8:0000:0000:0000:0000:0000:0001'], []);
    igual('tor', $g->lookup('2001:db8::1')['origem']);
});

teste('GeoResolver sem base devolve valores neutros, sem falhar', function () {
    $g = new GeoResolver('/caminho/que/nao/existe.mmdb');
    $r = $g->lookup('8.8.8.8');
    igual('??', $r['country']);
    igual(null, $r['lat']);
    igual('outro', $r['origem']);
});

teste('GeoResolver lida com IP inválido sem falhar', function () {
    $g = new GeoResolver(null, [], ['10.0.0.0/8']);
    igual('outro', $g->lookup('não-é-ip')['origem']);
});

// ---------- Slots ----------

teste('Slots respeita o máximo e libera vaga', function () {
    $arq = tempnam(sys_get_temp_dir(), 'slots-');
    try {
        $s = new Slots($arq, 2);
        igual(true, $s->adquirir());
        igual(true, $s->adquirir());
        igual(false, $s->adquirir(), 'terceira vaga não existe');
        $s->liberar();
        igual(true, $s->adquirir(), 'depois de liberar, cabe de novo');
    } finally {
        @unlink($arq);
    }
});

teste('Slots descarta vaga abandonada de processo morto', function () {
    // Regressão: vaga de processo que morreu durante o atraso vazava para sempre.
    $arq = tempnam(sys_get_temp_dir(), 'slots-');
    try {
        file_put_contents($arq, sprintf('%.6F', microtime(true) - 3600)); // vaga de 1h atrás
        $s = new Slots($arq, 1);
        igual(true, $s->adquirir(), 'vaga velha não pode bloquear para sempre');
    } finally {
        @unlink($arq);
    }
});

teste('Slots com máximo zero nunca atrasa', function () {
    $arq = tempnam(sys_get_temp_dir(), 'slots-');
    try {
        igual(false, (new Slots($arq, 0))->adquirir());
    } finally {
        @unlink($arq);
    }
});

// ---------- MapRenderer ----------

teste('MapRenderer agrupa por grau e fica com a maior severidade', function () {
    $pontos = MapRenderer::agregar([
        ['lat' => -3.1, 'lon' => -60.0, 'severidade' => 'baixa'],
        ['lat' => -3.4, 'lon' => -60.2, 'severidade' => 'alta'],
        ['lat' => 40.0, 'lon' => -74.0, 'severidade' => 'media'],
    ]);
    igual(2, count($pontos));
    $manaus = array_values(array_filter($pontos, fn ($p) => $p['total'] === 2))[0];
    igual('alta', $manaus['severidade']);
});

teste('MapRenderer ignora coordenada impossível e sem coordenada', function () {
    $pontos = MapRenderer::agregar([
        ['lat' => 999.0, 'lon' => 0.0, 'severidade' => 'alta'],
        ['lat' => null, 'lon' => null, 'severidade' => 'alta'],
        ['lat' => -0.2, 'lon' => -0.2, 'severidade' => 'baixa'],
        ['lat' => 0.2, 'lon' => 0.2, 'severidade' => 'baixa'],
    ]);
    igual(1, count($pontos), '-0 e 0 são o mesmo grupo');
    igual(2, $pontos[0]['total']);
});

teste('MapRenderer gera SVG com um círculo por ponto', function () {
    $svg = MapRenderer::svg([['lat' => -3.0, 'lon' => -60.0, 'total' => 5, 'severidade' => 'alta']]);
    igual(true, str_starts_with($svg, '<svg'));
    igual(1, substr_count($svg, '<circle'));
    igual(true, str_contains($svg, '#d7301f'));
});

// ---------- Decoy ----------

function decoyDeTeste(array &$eventos, ?Closure $registrar = null): Decoy
{
    // Slots com máximo 0: sem atraso, o teste não dorme 0,8 s por isca.
    $slots = new Slots(tempnam(sys_get_temp_dir(), 'slots-'), 0);
    $registrar ??= function (string $tipo, array $dados) use (&$eventos) {
        $eventos[] = [$tipo, $dados];
    };
    return new Decoy('canario-de-teste', $slots, $registrar);
}

teste('Decoy ignora caminho normal', function () {
    $eventos = [];
    igual(false, decoyDeTeste($eventos)->interceptar('GET', '/produtos', '1.2.3.4', 'ua'));
    igual(0, count($eventos));
});

teste('Decoy serve arquivo-isca com segredo fictício e registra sem isolar', function () {
    $eventos = [];
    ob_start();
    $pegou = decoyDeTeste($eventos)->interceptar('GET', '/.env', '1.2.3.4', 'scanner');
    $corpo = ob_get_clean();
    igual(true, $pegou);
    igual(true, str_contains($corpo, 'canario-de-teste'));
    igual('arquivo-isca', $eventos[0][0]);
    igual(false, $eventos[0][1]['isolar'], 'varredura não pode derrubar o site');
});

teste('Decoy não grava a senha digitada, só tamanho e canário', function () {
    $eventos = [];
    ob_start();
    decoyDeTeste($eventos)->interceptar('POST', '/wp-login.php', '1.2.3.4', 'ua', [
        'log' => 'admin', 'pwd' => 'senha-super-secreta',
    ]);
    ob_get_clean();
    $login = array_values(array_filter($eventos, fn ($e) => $e[0] === 'login-isca'))[0];
    igual(19, $login[1]['senha_tamanho']);
    igual(false, $login[1]['usou_canario']);
    igual(false, str_contains(json_encode($eventos), 'senha-super-secreta'));
});

teste('Decoy marca severidade alta quando usam o canário', function () {
    $eventos = [];
    ob_start();
    decoyDeTeste($eventos)->interceptar('POST', '/admin', '1.2.3.4', 'ua', [
        'username' => 'root', 'password' => 'canario-de-teste',
    ]);
    ob_get_clean();
    $login = array_values(array_filter($eventos, fn ($e) => $e[0] === 'login-isca'))[0];
    igual(true, $login[1]['usou_canario']);
    igual('alta', $login[1]['severidade']);
});

teste('Decoy responde mesmo se o registro de evento falhar', function () {
    // Regressão: disco cheio/banco fora derrubava a isca junto.
    $eventos = [];
    $decoy = decoyDeTeste($eventos, function () {
        throw new RuntimeException('disco cheio');
    });
    ob_start();
    $pegou = $decoy->interceptar('GET', '/.git/config', '1.2.3.4', 'ua');
    $corpo = ob_get_clean();
    igual(true, $pegou);
    igual(true, str_contains($corpo, 'exemplo.invalid'));
});

echo "\n$total testes, $falhas falha(s)\n";
exit($falhas === 0 ? 0 : 1);
