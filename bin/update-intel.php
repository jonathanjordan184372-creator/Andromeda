<?php
declare(strict_types=1);

/**
 * Atualiza a lista de saídas do Tor usada pelo GeoResolver.
 * Cron (exemplo, todo dia às 4h):
 *   0 4 * * * php -d allow_url_fopen=1 /var/www/app/bin/update-intel.php
 * Só o CLI precisa de allow_url_fopen; o php.ini do site continua com ele desligado.
 */

// Só pela linha de comando: se bin/ cair dentro da raiz web, ninguém dispara isto pelo navegador.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$dados = dirname(__DIR__) . '/data';
$ctx   = stream_context_create(['http' => ['timeout' => 20, 'user_agent' => 'firewall-intel/4']]);
$bruto = @file_get_contents('https://check.torproject.org/torbulkexitlist', false, $ctx);

if ($bruto === false) {
    fwrite(STDERR, "Falha ao baixar a lista do Tor; mantendo a anterior.\n");
    exit(1);
}

$ips = [];
foreach (explode("\n", $bruto) as $linha) {
    $ip = trim($linha);
    if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
        $ips[] = $ip;
    }
}

// Sanidade: resposta vazia ou truncada não pode apagar a lista boa.
if (count($ips) < 100) {
    fwrite(STDERR, 'Lista suspeita (' . count($ips) . " IPs); não substituída.\n");
    exit(1);
}

$ips = array_values(array_unique($ips));
$tmp = @tempnam($dados, 'tor-exits-');
if ($tmp === false || file_put_contents($tmp, implode("\n", $ips) . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "Não consegui escrever em $dados; mantendo a lista anterior.\n");
    if ($tmp !== false) {
        @unlink($tmp);
    }
    exit(1);
}
if (!@rename($tmp, "$dados/tor-exits.txt")) { // troca atômica
    fwrite(STDERR, "Não consegui substituir a lista; mantendo a anterior.\n");
    @unlink($tmp);
    exit(1);
}
echo count($ips), " saídas do Tor atualizadas\n";
