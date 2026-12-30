<?php
declare(strict_types=1);

/**
 * Atualiza a lista de saídas do Tor usada pelo GeoResolver.
 * Cron (exemplo, todo dia às 4h):
 *   0 4 * * * php -d allow_url_fopen=1 /var/www/app/bin/update-intel.php
 * Só o CLI precisa de allow_url_fopen; o php.ini do site continua com ele desligado.
 */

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

$tmp = "$dados/tor-exits.tmp";
file_put_contents($tmp, implode("\n", array_unique($ips)) . "\n", LOCK_EX);
rename($tmp, "$dados/tor-exits.txt"); // troca atômica
echo count($ips), " saídas do Tor atualizadas\n";
