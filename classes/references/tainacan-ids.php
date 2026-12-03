<?php
/**
 * Referência única dos IDs do Tainacan usados por este plugin.
 *
 * Coleções, taxonomias e metadados são posts do WordPress: seus IDs mudam de
 * um ambiente para outro (uma reimportação gera IDs novos). Por isso nenhum
 * outro arquivo do plugin deve escrever um desses IDs como literal — PHP usa
 * as constantes abaixo, e o JS (bundles Vue em components/) as recebe via
 * `window.TMSP_TAINACAN_IDS` (ver `enqueue_for_js()` e
 * components/src/tainacan-ids.js).
 *
 * Os valores refletem o ambiente atual (fonte da verdade). Ao migrar para
 * outro banco, atualize apenas este arquivo.
 */

namespace TeatroMusicadoSP\Customizations\References;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class TainacanIds
{
    // Coleções.
    const ESPETACULOS = 9500;
    const PECA        = 9438;
    const COMPANHIA   = 9354;
    const TEATRO      = 9392;
    const PESSOA      = 9289;
    const MEMBROS     = 9566;
    const FUNCOES     = 9596;
    const MONTAGEM    = 44383;
    const GENERO      = 60295;

    // Taxonomias.
    const TAX_IDIOMA        = 9202;
    const TAX_NACIONALIDADE = 9217;
    const TAX_ESPECIALIDADE = 9348;
    const TAX_TIPO          = 101608; // Tipo de Espetáculo

    // Metadados de Espetáculos.
    const META_ESPETACULO_MONTAGEM = 44408; // Relacionamento → Montagem
    const META_ESPETACULO_TEATRO   = 9554; // Relacionamento → Teatro
    const META_ESPETACULO_DATA     = 9560; // Data (Y-m-d)
    const META_ESPETACULO_SESSOES  = 9563; // Numérico

    // Metadados de Montagens.
    const META_MONTAGEM_PECA        = 44390; // Relacionamento → Peça
    const META_MONTAGEM_COMPANHIA   = 44393; // Relacionamento → Companhia
    const META_MONTAGEM_IDIOMA      = 44403; // Taxonomia Idioma
    const META_MONTAGEM_TIPO        = 101609; // Taxonomia Tipo de Espetáculo
    const META_MONTAGEM_TRADUTORES  = 44396; // Relacionamento → Pessoa (múltiplo)
    const META_MONTAGEM_ADAPTADORES = 44399; // Relacionamento → Pessoa (múltiplo)

    // Metadados de Peça e Companhia.
    const META_PECA_GENERO             = 60334; // Relacionamento → Gênero (coleção)
    const META_PECA_NACIONALIDADE      = 9464; // Taxonomia Nacionalidade
    const META_PECA_AUTORES_MUSICA     = 9469; // Relacionamento → Pessoa (múltiplo)
    const META_PECA_AUTORES_TEXTO      = 10863; // Relacionamento → Pessoa (múltiplo)
    const META_PECA_ARRANJADORES       = 9476; // Relacionamento → Pessoa (múltiplo)
    const META_COMPANHIA_NACIONALIDADE = 9388; // Taxonomia Nacionalidade

    // Metadados de Membros (filhos do composto "Elenco").
    const META_MEMBROS_ELENCO_PESSOA = 9592;
    const META_MEMBROS_ELENCO_FUNCAO = 9603;

    // Metadado de repositório (todas as coleções): ID numérico legado.
    const META_SLUG_ID = 9610;

    /**
     * Slug (singular, minúsculo) das coleções cujas fichas são linkadas; é o
     * 1º segmento da URL do item (`/{slug da coleção}/{post_name do item}/`).
     */
    const COLLECTION_SLUGS = [
        self::PECA      => 'peca',
        self::COMPANHIA => 'companhia',
        self::TEATRO    => 'teatro',
        self::PESSOA    => 'pessoa',
    ];

    /** Handle do script inline que expõe os IDs ao JS. */
    const JS_HANDLE = 'tmsp-tainacan-ids';

    /**
     * Post type dos itens de uma coleção (ex.: `tnc_col_9500_item`).
     */
    public static function item_post_type( int $collection_id ): string {
        return "tnc_col_{$collection_id}_item";
    }

    /**
     * Nome da taxonomia do WordPress de uma taxonomia Tainacan (ex.: `tnc_tax_9202`).
     */
    public static function taxonomy( int $taxonomy_id ): string {
        return "tnc_tax_{$taxonomy_id}";
    }

    /**
     * URL da ficha de um item: `/{slug da coleção}/{post_name do item}/` (o
     * `post_name` dos itens é o Slug ID). '' se a coleção não tem slug mapeado
     * em `COLLECTION_SLUGS` ou o item não tem `post_name`.
     */
    public static function item_url( int $collection_id, string $item_slug ): string {
        $collection = self::COLLECTION_SLUGS[ $collection_id ] ?? '';
        $item_slug  = trim( $item_slug );
        if ( '' === $collection || '' === $item_slug ) {
            return '';
        }
        return home_url( '/' . $collection . '/' . rawurlencode( $item_slug ) . '/' );
    }

    /**
     * IDs (e slugs de URL) usados pelos componentes Vue.
     *
     * @return array<string,array<string,int|string>>
     */
    public static function for_js(): array {
        return [
            'collections' => [
                'espetaculos' => self::ESPETACULOS,
                'peca'        => self::PECA,
                'companhia'   => self::COMPANHIA,
                'teatro'      => self::TEATRO,
                'pessoa'      => self::PESSOA,
                'membros'     => self::MEMBROS,
                'funcoes'     => self::FUNCOES,
                'montagem'    => self::MONTAGEM,
            ],
            'metadata'    => [
                'membrosElencoPessoa' => self::META_MEMBROS_ELENCO_PESSOA,
                'membrosElencoFuncao' => self::META_MEMBROS_ELENCO_FUNCAO,
                // View mode Peça (play-viewmode): Montagens agrupadas por
                // Companhia, com Idioma e Tipo de Espetáculo.
                'montagemCompanhia'   => self::META_MONTAGEM_COMPANHIA,
                'montagemIdioma'      => self::META_MONTAGEM_IDIOMA,
                'montagemTipo'        => self::META_MONTAGEM_TIPO,
            ],
            // 1º segmento da URL das fichas (ver COLLECTION_SLUGS), usado
            // pelos view modes para achar a Pessoa da página atual e as
            // Pessoas linkadas em value_as_html.
            'slugs'       => [
                'pessoa' => self::COLLECTION_SLUGS[ self::PESSOA ],
            ],
        ];
    }

    /**
     * Enfileira um script sem arquivo que define `window.TMSP_TAINACAN_IDS`.
     * Chamado em `wp_enqueue_scripts` e `admin_enqueue_scripts`; os bundles
     * leem o objeto só na hora do uso, então a ordem de carregamento entre
     * este handle e os bundles do Tainacan não importa.
     */
    public static function enqueue_for_js(): void {
        if ( ! wp_script_is( self::JS_HANDLE, 'registered' ) ) {
            wp_register_script( self::JS_HANDLE, false, [], TMSP_CUSTOMIZATIONS_VERSION, false );
            wp_add_inline_script(
                self::JS_HANDLE,
                'window.TMSP_TAINACAN_IDS = ' . wp_json_encode( self::for_js() ) . ';'
            );
        }
        wp_enqueue_script( self::JS_HANDLE );
    }
}
