<?php

/*
| Comparação por peça (App\Services\ComparacaoPecaService).
|
| Dada uma peça do lojista, a IA escolhe, numa lista anônima de peças reais
| de catálogo (database/data/catalogos_mapeados), as realmente comparáveis;
| o sistema calcula a faixa de preço. A IA nunca devolve preço.
|
| Usa o mesmo provedor, modelo e parâmetros da precificação
| (services.ia_provider, services.anthropic.model, ...).
*/
return [
    // Desligada, o endpoint responde { disponivel: false, motivo: "desativado" }
    // sem chamar a IA. Ligar em produção só depois do teste de estabilidade.
    'enabled' => (bool) env('COMPARACAO_PECA_ENABLED', false),

    // Cache do resultado por produto, descrição e versão dos catálogos.
    // Desligar só para medir a estabilidade da seleção.
    'cache' => (bool) env('COMPARACAO_PECA_CACHE', true),
    'cache_ttl_dias' => 30,

    // Pasta dos JSON anonimizados, relativa a database/.
    'pasta' => 'data/catalogos_mapeados',

    // Candidatas enviadas à IA: no máximo tantas, da mesma categoria-pai,
    // as de sub-categoria igual primeiro.
    'maximo_candidatas' => 60,

    // Mínimos para mostrar a faixa.
    'minimo_pecas' => 5,
    'minimo_lojas' => 3,

    // Teto de escolhas pedido à IA (cabe no max_tokens da precificação).
    'maximo_escolhas' => 20,

    // Muda quando o prompt ou o contrato mudam: invalida o cache.
    'versao_prompt' => 'v1',

    /*
    | Termos removidos das descrições antes de irem à IA, além de links,
    | domínios, e-mails e @perfis (removidos por padrão no AnonimizadorPecas).
    |
    | NUNCA ponha aqui nome de loja ou marca real: o repositório é público.
    | Nomes reais, se for preciso bloqueá-los em produção, vão na variável
    | COMPARACAO_PECA_TERMOS_BLOQUEADOS (separados por vírgula), fora do
    | repositório. O teste de anonimização confere a lista contra a tabela
    | privada da pesquisa (~/maremu-pesquisa/fontes.md) quando ela existe.
    */
    'termos_bloqueados' => [
        'loja oficial',
        'site oficial',
        'oficial',
        'exclusivo da loja',
        'exclusiva da loja',
        'marca própria',
        'by',
        'store',
        'shop',
        'outlet',
        'atelier',
        'ateliê',
    ],
    'termos_bloqueados_extra' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('COMPARACAO_PECA_TERMOS_BLOQUEADOS', ''))
    ))),
];
