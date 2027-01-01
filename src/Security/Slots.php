<?php
declare(strict_types=1);

namespace Security;

/**
 * Limita quantos atrasos (sleep das iscas) podem estar em andamento ao mesmo tempo,
 * para que o atraso não esgote os workers do PHP-FPM.
 * Usa um arquivo com os instantes de cada atraso em andamento, com trava (flock).
 * Instantes velhos são descartados: se um processo morrer durante o atraso, a vaga
 * volta sozinha em vez de vazar para sempre. Se a trava falhar, não atrasa.
 */
final class Slots
{
    public function __construct(
        private string $arquivo,
        private int $max,
    ) {
    }

    /** Atraso dura 0,8 s; 10 s é margem folgada para considerar a vaga abandonada. */
    private const VALIDADE_S = 10.0;

    public function adquirir(): bool
    {
        return $this->ajustar(true);
    }

    public function liberar(): void
    {
        $this->ajustar(false);
    }

    private function ajustar(bool $adquirir): bool
    {
        $fp = @fopen($this->arquivo, 'c+');
        if ($fp === false) {
            return false;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                return false;
            }
            rewind($fp);
            $agora = microtime(true);
            $ativos = [];
            foreach (explode("\n", (string) stream_get_contents($fp)) as $linha) {
                $instante = (float) trim($linha);
                if ($instante > 0 && $agora - $instante < self::VALIDADE_S) {
                    $ativos[] = $instante;
                }
            }

            if ($adquirir) {
                if (count($ativos) >= $this->max) {
                    return false;
                }
                $ativos[] = $agora;
            } elseif ($ativos !== []) {
                array_shift($ativos); // libera a vaga mais antiga
            }

            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, implode("\n", array_map(
                static fn (float $t): string => sprintf('%.6F', $t),
                $ativos
            )));
            fflush($fp);
            return true;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
