<?php
declare(strict_types=1);

namespace Security;

/**
 * Mapa de origem em SVG puro (projeção equirretangular), sem serviço de mapas externo.
 * Os pontos são agregados por grau inteiro: o mapa mostra regiões, não a posição exata.
 */
final class MapRenderer
{
    private const RANK = ['baixa' => 1, 'media' => 2, 'alta' => 3];
    private const COR  = ['baixa' => '#fdcc8a', 'media' => '#fc8d59', 'alta' => '#d7301f'];

    /**
     * Agrega eventos (com lat, lon e severidade) em pontos por grau.
     *
     * @param iterable<array{lat?: ?float, lon?: ?float, severidade?: string}> $eventos
     * @return list<array{lat: float, lon: float, total: int, severidade: string}>
     */
    public static function agregar(iterable $eventos): array
    {
        $grupos = [];
        foreach ($eventos as $e) {
            if (($e['lat'] ?? null) === null || ($e['lon'] ?? null) === null) {
                continue;
            }
            $latBruta = (float) $e['lat'];
            $lonBruta = (float) $e['lon'];
            if ($latBruta < -90 || $latBruta > 90 || $lonBruta < -180 || $lonBruta > 180) {
                continue; // coordenada impossível não entra no mapa
            }
            $lat = round($latBruta) + 0.0; // +0.0 desfaz o -0, que viraria outro grupo
            $lon = round($lonBruta) + 0.0;
            $chave = $lat . ',' . $lon;

            $g = $grupos[$chave] ?? ['lat' => $lat, 'lon' => $lon, 'total' => 0, 'severidade' => 'baixa'];
            $g['total']++;

            $sev = $e['severidade'] ?? 'baixa';
            if ((self::RANK[$sev] ?? 0) > (self::RANK[$g['severidade']] ?? 0)) {
                $g['severidade'] = $sev;
            }
            $grupos[$chave] = $g;
        }

        return array_values($grupos);
    }

    /** @param list<array{lat: float, lon: float, total: int, severidade: string}> $pontos */
    public static function svg(array $pontos, int $largura = 960, int $altura = 480): string
    {
        $s = sprintf(
            '<svg viewBox="0 0 %d %d" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Mapa de origem das tentativas">',
            $largura,
            $altura
        );
        $s .= sprintf('<rect width="%d" height="%d" fill="#0f1720"/>', $largura, $altura);

        for ($lon = -150; $lon <= 180; $lon += 30) {
            $x = self::x($lon, $largura);
            $s .= sprintf('<line x1="%.1f" y1="0" x2="%.1f" y2="%d" stroke="#1e2a38"/>', $x, $x, $altura);
        }
        for ($lat = -60; $lat <= 60; $lat += 30) {
            $y = self::y($lat, $altura);
            $s .= sprintf('<line x1="0" y1="%.1f" x2="%d" y2="%.1f" stroke="#1e2a38"/>', $y, $largura, $y);
        }

        foreach ($pontos as $p) {
            $raio = min(12.0, 3.0 + log(max(1, $p['total'])) * 2.0);
            $s .= sprintf(
                '<circle cx="%.1f" cy="%.1f" r="%.1f" fill="%s" fill-opacity="0.8"><title>%d tentativas</title></circle>',
                self::x($p['lon'], $largura),
                self::y($p['lat'], $altura),
                $raio,
                self::COR[$p['severidade']] ?? '#999999',
                $p['total']
            );
        }

        return $s . '</svg>';
    }

    private static function x(float $lon, int $largura): float
    {
        return ($lon + 180) / 360 * $largura;
    }

    private static function y(float $lat, int $altura): float
    {
        return (90 - $lat) / 180 * $altura;
    }
}
