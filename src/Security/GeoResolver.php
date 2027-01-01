<?php
declare(strict_types=1);

namespace Security;

/**
 * Descobre a origem de um IP sem chamar serviço externo a cada requisição.
 *  - Geolocalização: base GeoLite2-City (.mmdb), lida localmente pelo geoip2/geoip2.
 *  - Tipo de origem: listas locais de saídas do Tor e de faixas de datacenter,
 *    atualizadas fora da requisição (bin/update-intel.php).
 * Sem a base ou as listas, devolve valores neutros em vez de falhar.
 */
final class GeoResolver
{
    private ?object $leitor = null;
    /** @var array<string, true> */
    private array $tor;
    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /**
     * @param list<string> $torExits        IPs de saída do Tor
     * @param list<string> $datacenterCidrs faixas CIDR, IPv4 ou IPv6
     */
    public function __construct(
        ?string $mmdbPath,
        array $torExits = [],
        private array $datacenterCidrs = [],
    ) {
        if ($mmdbPath !== null && is_readable($mmdbPath) && class_exists(\GeoIp2\Database\Reader::class)) {
            try {
                $this->leitor = new \GeoIp2\Database\Reader($mmdbPath);
            } catch (\Throwable) {
                // Base corrompida/inválida não pode derrubar o firewall inteiro.
                $this->leitor = null;
            }
        }
        // Normaliza os IPs (ex.: IPv6 com zeros à esquerda) para a busca casar.
        $this->tor = [];
        foreach ($torExits as $exit) {
            $normalizado = self::normalizarIp(trim($exit));
            if ($normalizado !== null) {
                $this->tor[$normalizado] = true;
            }
        }
    }

    /** @return array{country: string, city: string, lat: ?float, lon: ?float, origem: string} */
    public function lookup(string $ip): array
    {
        if (isset($this->cache[$ip])) {
            return $this->cache[$ip];
        }

        $geo = ['country' => '??', 'city' => '', 'lat' => null, 'lon' => null];
        if ($this->leitor !== null) {
            try {
                $r = $this->leitor->city($ip);
                $geo = [
                    'country' => $r->country->isoCode ?? '??',
                    'city'    => $r->city->name ?? '',
                    'lat'     => $r->location->latitude,
                    'lon'     => $r->location->longitude,
                ];
            } catch (\Throwable) {
                // IP privado, não encontrado ou base inválida: segue sem geolocalização.
            }
        }

        $ipNormalizado = self::normalizarIp($ip);
        $geo['origem'] = match (true) {
            $ipNormalizado !== null && isset($this->tor[$ipNormalizado]) => 'tor',
            $this->contem($ip, $this->datacenterCidrs)   => 'datacenter',
            default                                      => 'outro',
        };

        // Teto simples: em processo longo, o cache não cresce sem limite.
        if (count($this->cache) >= 1024) {
            $this->cache = [];
        }
        return $this->cache[$ip] = $geo;
    }

    /** @param list<string> $cidrs */
    private function contem(string $ip, array $cidrs): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            if ($cidr === '') {
                continue;
            }
            [$rede, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
            $redeBin = @inet_pton((string) $rede);
            if ($redeBin === false || strlen($redeBin) !== strlen($bin)) {
                continue;
            }

            // Sem isto, "10.0.0.0/abc" viraria /0 e casaria com todo IPv4.
            if ($bits !== null && !ctype_digit(trim($bits))) {
                continue;
            }
            $bits = $bits === null ? strlen($bin) * 8 : (int) trim($bits);
            if ($bits < 0 || $bits > strlen($bin) * 8) {
                continue;
            }

            $bytes = intdiv($bits, 8);
            $resto = $bits % 8;
            if (substr($bin, 0, $bytes) !== substr($redeBin, 0, $bytes)) {
                continue;
            }
            if ($resto === 0) {
                return true;
            }

            $mascara = (0xFF << (8 - $resto)) & 0xFF;
            if ((ord($bin[$bytes]) & $mascara) === (ord($redeBin[$bytes]) & $mascara)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizarIp(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        $normalizado = inet_ntop(strlen($bin) === 4 ? AF_INET : AF_INET6, $bin);
        return $normalizado === false ? null : $normalizado;
    }
}
