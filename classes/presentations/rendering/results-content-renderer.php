<?php
/**
 * Fonte única de "linhas → HTML pronto para a área de resultados": a tabela
 * (plana ou agrupada) quando há linhas, ou a mensagem de "nada encontrado"
 * quando não há. Usada tanto pela renderização inicial do shortcode
 * (`PresentationsShortcode::render()`) quanto pelas duas rotas REST — assim
 * nem o PHP nem o `assets/presentations.js` precisam decidir esse estado em
 * mais de um lugar (o JS só troca `innerHTML` pelo que vier daqui).
 */

namespace TeatroMusicadoSP\Customizations\Presentations\Rendering;

use TeatroMusicadoSP\Customizations\Presentations\Grouping\GroupingMode;

defined( 'ABSPATH' ) or die( 'No script kiddies please!' );

final class ResultsContentRenderer
{
    /**
     * @param array<int,array<string,mixed>> $rows
     */
    public static function flat( array $rows ): string {
        return $rows ? self::compact( ( new FlatTableRenderer() )->render( $rows ) ) : self::empty_html();
    }

    /**
     * @param array<int,array<string,mixed>> $rows Linhas usadas só para decidir
     *                                              se há resultado — a árvore já
     *                                              vem pronta em `$tree`.
     * @param array<string,array<string,mixed>> $tree
     */
    public static function grouped( array $rows, array $tree, GroupingMode $mode ): string {
        return $rows ? self::compact( ( new GroupedTableRenderer() )->render( $tree, $mode ) ) : self::empty_html();
    }

    /**
     * Junta cada sequência de espaços/quebras de linha num espaço só. O recuo
     * dos templates PHP é ~65% do HTML da tabela (com "Sem Paginação" no
     * agrupado, ~22 MB → ~8 MB), e o WordPress copia a string inteira várias
     * vezes até a resposta (buffers, filtros de `the_content`, JSON da REST):
     * sem isso a página estoura os 256 MB do PHP. Seguro aqui porque o markup
     * da tabela não tem `<pre>`, `<textarea>`, `<script>` nem CSS
     * `white-space: pre` — o navegador já colapsa esses espaços ao exibir.
     */
    private static function compact( string $html ): string {
        return (string) preg_replace( '/[ \t\r\n]{2,}/', ' ', $html );
    }

    public static function empty_html(): string {
        return '<p class="teatro-apresentacoes__empty">'
            . esc_html__( 'Nenhuma apresentação encontrada.', 'customizations-teatromusicadosp' )
            . '</p>';
    }
}
