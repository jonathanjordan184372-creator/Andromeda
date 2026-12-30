<?php
declare(strict_types=1);

namespace Security;

/**
 * Limita quantos atrasos (sleep das iscas) podem estar em andamento ao mesmo tempo,
 * para que o atraso não esgote os workers do PHP-FPM.
 * Usa um arquivo contador com trava (flock). Se a trava falhar, não atrasa.
 */
final class Slots
{
    public function __construct(
        private string $arquivo,
        private int $max,
    ) {
    }

    public function adquirir(): bool
    {
        return $this->ajustar(+1);
    }

    public function liberar(): void
    {
        $this->ajustar(-1);
    }

    private function ajustar(int $delta): bool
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
            $atual = (int) trim((string) stream_get_contents($fp));

            if ($delta > 0 && $atual >= $this->max) {
                return false;
            }

            $novo = max(0, $atual + $delta);
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, (string) $novo);
            fflush($fp);
            return true;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
