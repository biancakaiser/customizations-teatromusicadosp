<?php
/**
 * TODO(tainacan-metadata-route): REMOVER este arquivo quando o Tainacan corrigir o bug.
 *
 * Contorno temporário para um bug do Tainacan 1.5.0 (não deste plugin).
 *
 * O bloco "Lista de itens" com o layout "Tainacan view modes" — usado pelos
 * itens relacionados das fichas de Pessoa e Companhia, em qualquer view mode
 * (person-viewmode, company-viewmode, Tabela...) — busca os metadados exibidos
 * em uma URL sem o "?" da query string:
 *
 *     /wp-json/tainacan/v2/collection/9566/metadata/&metakey=display&metavalue=yes
 *     /wp-json/tainacan/v2/collection/9566/metadata/&postin[0]=...   (quando há displayed_metadata)
 *
 * O WordPress põe tudo depois de "/metadata/" dentro da rota, nenhuma rota
 * casa e a resposta é 404 (rest_no_route); o JS do Tainacan então desiste e os
 * itens nunca são buscados (fica em "Carregando conteúdo…").
 *
 * Origem: commit e9e5e1ac4 do Tainacan (2026-09-25, "Removes `nopaging` and
 * `perpage=-1` remaining usages from the REST API"), que tirou o
 * "?nopaging=1" que abria a query string em fetchMetadata() de
 * src/views/gutenberg-blocks/blocks/dynamic-items-list/theme.vue. Em
 * 2026-11-25 o bug seguia em develop e master. Só esse endpoint, nesse
 * bundle, tem o problema (conferido em todos os assets/js do Tainacan 1.5.0).
 *
 * O contorno: antes de o servidor REST procurar a rota (filtro
 * `rest_pre_dispatch`), separa o que vem depois de "/metadata/&", devolve
 * como parâmetros de query e corrige a rota. A requisição segue o caminho
 * normal (mesma rota, permissões e callback do Tainacan); qualquer outra
 * requisição passa intacta.
 *
 * COMO SABER QUE PODE REMOVER — depois de atualizar o Tainacan, este comando
 * não deve encontrar nada (a URL voltou a ter "?"):
 *
 *     grep -o 'metadata/";null!=this.displayedMetadata' \
 *         wp-content/plugins/tainacan/assets/js/tainacan-chunks-blocks-dynamic-items-list-theme.*.js
 *
 * e as fichas de Pessoa/Companhia devem carregar os relacionados com este
 * módulo desligado. Para remover: apagar este arquivo e os pontos marcados com
 * TODO(tainacan-metadata-route) (require em customizations-teatromusicadosp.php,
 * registro em classes/Plugin.php e a nota no CLAUDE.md).
 */

namespace TeatroMusicadoSP\Customizations\Compat;

use TeatroMusicadoSP\Customizations\Contracts\Module;
use TeatroMusicadoSP\Customizations\Traits\Singleton;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class TainacanMetadataRouteFix implements Module
{
    use Singleton;

    /**
     * Rota de metadados de coleção seguida de "&" (query string sem "?").
     * Grupo 1: a rota correta; grupo 2: a query string perdida.
     */
    const MALFORMED_ROUTE = '#^(/tainacan/v2/collection/\d+/metadata)/?&(.*)$#';

    public function register(): void {
        add_filter( 'rest_pre_dispatch', array( $this, 'fix_malformed_metadata_route' ), 10, 3 );
    }

    /**
     * Corrige a requisição no lugar e devolve `$result` sem mexer: o servidor
     * REST faz a busca de rota em seguida, já com a rota corrigida.
     *
     * @param mixed            $result  Resposta antecipada de outro filtro (null = nenhuma).
     * @param \WP_REST_Server  $server  Servidor REST.
     * @param \WP_REST_Request $request Requisição sendo despachada.
     * @return mixed
     */
    public function fix_malformed_metadata_route( $result, $server, $request ) {
        if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
            return $result;
        }

        if ( ! preg_match( self::MALFORMED_ROUTE, $request->get_route(), $matches ) ) {
            return $result;
        }

        $lost_params = array();
        parse_str( $matches[2], $lost_params );

        $request->set_route( $matches[1] );
        // Parâmetros que já vieram numa query string de verdade têm prioridade.
        $request->set_query_params( array_merge( $lost_params, $request->get_query_params() ) );

        return $result;
    }
}
