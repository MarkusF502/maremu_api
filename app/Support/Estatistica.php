<?php

namespace App\Support;

/**
 * Estatística compartilhada pela camada 3 (Camada3MercadoService) e pela
 * comparação por peça (ComparacaoPecaService): as duas faixas usam a mesma
 * conta, que o lojista confere no Excel.
 */
final class Estatistica
{
    /**
     * Percentil por interpolação linear entre os dois valores vizinhos — o
     * mesmo resultado do PERCENTILE.INC do Excel, para o lojista poder
     * conferir a conta na planilha.
     *
     * @param  float[] $ordenados  valores já em ordem crescente, não vazio
     */
    public static function percentil(array $ordenados, float $p): float
    {
        $posicao = $p * (count($ordenados) - 1);
        $inferior = (int) floor($posicao);
        $fracao = $posicao - $inferior;

        if ($fracao === 0.0) {
            return $ordenados[$inferior];
        }

        return $ordenados[$inferior] + $fracao * ($ordenados[$inferior + 1] - $ordenados[$inferior]);
    }
}
