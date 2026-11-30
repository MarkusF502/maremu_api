<?php

namespace App\Services;

use RuntimeException;

/**
 * Comparação por peça SEM IA, para testes e verificação local
 * (IA_PROVIDER=simulado). Escolhe as candidatas que dividem ao menos uma
 * palavra significativa com a descrição da peça da loja, na ordem da lista,
 * até o máximo pedido. Recusa rodar em produção, como
 * PrecificacaoIaSimuladaService.
 */
class ComparacaoPecaSimuladaService implements ComparacaoPecaIaInterface
{
    public function __construct()
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'IA_PROVIDER=simulado recusou rodar: o ambiente é "production". '
                .'O provedor simulado serve só para testes e desenvolvimento.'
            );
        }
    }

    public function selecionarComparaveis(array $payload): array
    {
        $daLoja = $this->palavras((string) data_get($payload, 'peca_da_loja.descricao', ''));
        $maximo = (int) ($payload['maximo_escolhas'] ?? 20);
        $comparaveis = [];

        foreach ($payload['candidatas'] ?? [] as $candidata) {
            $comuns = array_intersect($daLoja, $this->palavras((string) $candidata['descricao']));

            if ($comuns !== []) {
                $comparaveis[] = [
                    'id' => $candidata['id'],
                    'justificativa' => '[simulado] em comum: '.implode(', ', array_slice(array_values($comuns), 0, 3)),
                ];
            }

            if (count($comparaveis) >= $maximo) {
                break;
            }
        }

        return ['comparaveis' => $comparaveis];
    }

    public function identificador(): string
    {
        return 'simulado';
    }

    /** @return string[] palavras com 4 letras ou mais, em minúsculas */
    private function palavras(string $texto): array
    {
        preg_match_all('/[\p{L}]{4,}/u', mb_strtolower($texto), $m);

        return array_values(array_unique($m[0]));
    }
}
