<?php

namespace App\Services;

use RuntimeException;

/**
 * ComparacaoPecaIaInterface
 *
 * Contrato dos provedores de IA da comparação por peça. Mesmo padrão de
 * PrecificacaoIaInterface e OnboardingIaInterface: o provedor ativo vem de
 * IA_PROVIDER (config('services.ia_provider')), com o mesmo modelo e os
 * mesmos parâmetros da precificação.
 *
 * A IA só escolhe identificadores da lista anônima e justifica cada um.
 * Nunca devolve preço: a faixa é calculada pelo sistema
 * (ComparacaoPecaService), que também valida a resposta.
 */
interface ComparacaoPecaIaInterface
{
    /**
     * @param  array{
     *   categoria: string,
     *   peca_da_loja: array{descricao: string, sub_categoria: string},
     *   maximo_escolhas: int,
     *   candidatas: array<int, array{id: string, descricao: string, sub_categoria: string, preco: float}>,
     * }  $payload  saída de ComparacaoPecaService (já anonimizada)
     * @return array resposta decodificada, no formato {comparaveis: [{id, justificativa}]};
     *               a validação de conteúdo é do ComparacaoPecaService
     *
     * @throws RuntimeException erro de API, resposta vazia ou JSON inválido
     */
    public function selecionarComparaveis(array $payload): array;

    /** Identificador curto do provedor (ex: 'anthropic', 'gemini', 'simulado'). */
    public function identificador(): string;
}
